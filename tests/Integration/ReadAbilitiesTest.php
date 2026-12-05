<?php
/**
 * Read abilities: site info, list posts, get post.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Posts;

class ReadAbilitiesTest extends WP_UnitTestCase {

	private const NAMES = array( 'ai-with-me/site-info', 'ai-with-me/list-posts', 'ai-with-me/get-post' );

	private function user( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	public function test_site_info_lists_categories_and_tags(): void {
		$cat = self::factory()->category->create( array( 'name' => 'News' ) );
		self::factory()->tag->create( array( 'name' => 'alpha' ) );
		$id = $this->user( 'editor' );

		$info = wp_get_ability( 'ai-with-me/site-info' )->execute( array() );

		$this->assertNotWPError( $info );
		$this->assertContains( $cat, array_column( $info['categories'], 'id' ) );
		$this->assertContains( 'alpha', array_column( $info['tags'], 'name' ) );
		$this->assertSame( $id, $info['you']['id'] );
		$this->assertSame( home_url( '/' ), $info['url'] );
	}

	public function test_term_lists_that_cannot_be_read_are_left_out_not_empty(): void {
		$this->user( 'editor' );
		$post = self::factory()->post->create();
		$fail = static fn() => new WP_Error( 'db', 'down' );
		add_filter( 'get_terms', $fail );
		$info = wp_get_ability( 'ai-with-me/site-info' )->execute( array() );
		remove_filter( 'get_terms', $fail );
		// Only the post's own lookups fail: its categories by id and its tags by name.
		$fail_post = static fn( $terms, $ids, $taxonomies, $args ) => in_array( $args['fields'] ?? '', array( 'ids', 'names' ), true ) ? new WP_Error( 'db', 'down' ) : $terms;
		add_filter( 'wp_get_object_terms', $fail_post, 10, 4 );
		$got = wp_get_ability( 'ai-with-me/get-post' )->execute( array( 'post_id' => $post ) );
		remove_filter( 'wp_get_object_terms', $fail_post, 10 );

		$this->assertNotWPError( $info );
		$this->assertArrayNotHasKey( 'categories', $info );
		$this->assertArrayNotHasKey( 'tags', $info );
		$this->assertNotWPError( $got );
		$this->assertArrayNotHasKey( 'categories', $got );
		$this->assertArrayNotHasKey( 'tags', $got );
	}

	public function test_a_site_and_post_with_no_tags_still_answer_an_empty_list(): void {
		$this->user( 'editor' );
		$post = self::factory()->post->create();
		$info = wp_get_ability( 'ai-with-me/site-info' )->execute( array() );
		$got  = wp_get_ability( 'ai-with-me/get-post' )->execute( array( 'post_id' => $post ) );

		$this->assertSame( array(), $info['tags'] );
		$this->assertSame( array(), $got['tags'] );
		$this->assertSame( array( (int) get_option( 'default_category' ) ), $got['categories'] );
	}

	public function test_site_info_reports_version_contract_and_switched_on_features(): void {
		$this->user( 'editor' );
		$info = wp_get_ability( 'ai-with-me/site-info' )->execute( array() );
		$this->assertSame(
			array(
				'version'  => \AIWithMe\Plugin::VERSION,
				'contract' => \AIWithMe\Features::CONTRACT,
				'features' => array( 'read', 'drafts', 'images', 'terms', 'publish' ),
			),
			$info['plugin']
		);

		update_option( \AIWithMe\Features::OPTION, array( \AIWithMe\Features::switch_key( 'images' ) => false ) );
		$info = wp_get_ability( 'ai-with-me/site-info' )->execute( array() );
		$this->assertSame( array( 'read', 'drafts', 'terms', 'publish' ), $info['plugin']['features'] );
	}

	public function test_subscriber_cannot_run_any_read_ability(): void {
		$this->user( 'subscriber' );
		$post = self::factory()->post->create();
		$args = array(
			'ai-with-me/site-info'  => array(),
			'ai-with-me/list-posts' => array(),
			'ai-with-me/get-post'   => array( 'post_id' => $post ),
		);
		foreach ( $args as $name => $input ) {
			$result = wp_get_ability( $name )->execute( $input );
			$this->assertWPError( $result, $name );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), $name );
		}
	}

	public function test_no_ability_is_flagged_mcp_public(): void {
		foreach ( self::NAMES as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertArrayNotHasKey( 'public', $ability->get_meta()['mcp'] ?? array(), $name );
		}
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_category(), 'ai-with-me-' ) ) {
				$this->assertArrayNotHasKey( 'public', $ability->get_meta()['mcp'] ?? array(), $ability->get_name() );
			}
		}
	}

	public function test_served_schemas_are_objects_after_php_decoding(): void {
		$autoload = WP_PLUGIN_DIR . '/mcp-adapter/vendor/autoload.php';
		if ( ! is_readable( $autoload ) ) {
			$this->markTestSkipped( 'MCP Adapter is not installed at ' . $autoload );
		}
		require_once $autoload;
		$build = array( '\WP\MCP\Domain\Tools\RegisterAbilityAsMcpTool', 'build' );
		if ( ! is_callable( $build ) ) {
			$this->markTestSkipped( 'MCP Adapter 0.7.2 tool builder is not loadable.' );
		}
		foreach ( self::NAMES as $name ) {
			$built = $build( wp_get_ability( $name ) );
			$this->assertNotWPError( $built, $name );
			$tool = json_decode( wp_json_encode( $built['tool_data'] ), false );
			foreach ( array( 'inputSchema', 'outputSchema' ) as $key ) {
				$this->assertIsObject( $tool->$key, "$name $key" );
				$this->assertSame( 'object', $tool->$key->type, "$name $key" );
				$this->assertIsObject( $tool->$key->properties, "$name $key" );
			}
		}
	}

	public function test_abilities_are_not_exposed_in_rest(): void {
		$this->user( 'administrator' );
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' );
		$request->set_param( 'per_page', 100 );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$names = array_column( $response->get_data(), 'name' );
		foreach ( self::NAMES as $name ) {
			$this->assertNotContains( $name, $names, $name );
			$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) )->get_status(), $name );
		}
	}

	public function test_site_info_with_an_unknown_input_key_returns_a_result_or_an_error(): void {
		$this->user( 'editor' );
		$result = wp_get_ability( 'ai-with-me/site-info' )->execute( array( 'x' => 1 ) );
		$this->assertTrue( is_array( $result ) || is_wp_error( $result ) );
	}

	public function test_list_posts_hides_other_authors_drafts_from_an_author(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$me    = $this->user( 'author' );
		self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $other,
				'post_title'  => 'Theirs',
			)
		);
		$mine = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $me,
			)
		);

		foreach ( array( 'any', 'draft' ) as $status ) {
			$out = Posts::list( array( 'status' => $status ) );
			$this->assertSame( array( $mine ), array_column( $out['items'], 'id' ), $status );
		}
	}

	public function test_list_scoping_does_not_restrict_a_nested_query(): void {
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$theirs = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $other,
			)
		);
		$this->user( 'author' );

		$nested = null;
		$hook   = static function () use ( &$hook, &$nested ): void {
			remove_action( 'pre_get_posts', $hook );
			$inner  = new WP_Query(
				array(
					'post_type'   => 'post',
					'post_status' => 'draft',
					'fields'      => 'ids',
				)
			);
			$nested = $inner->posts;
		};
		add_action( 'pre_get_posts', $hook );
		Posts::list();
		remove_action( 'pre_get_posts', $hook );

		$this->assertSame( array( $theirs ), $nested );
	}

	public function test_get_post_refuses_another_authors_draft_to_an_author(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->user( 'author' );
		$draft = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $other,
			)
		);
		$this->assertWPError( Posts::get( array( 'post_id' => $draft ) ) );
	}

	public function test_password_protected_content_is_withheld_from_non_editors(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = self::factory()->post->create(
			array(
				'post_author'   => $author,
				'post_content'  => 'Secret body',
				'post_password' => 'pw',
			)
		);
		$this->user( 'subscriber' );
		$out = Posts::get( array( 'post_id' => $post ) );
		$this->assertSame( '', $out['content'] );
		$this->assertTrue( $out['password_protected'] );

		wp_set_current_user( $author );
		$this->assertSame( 'Secret body', Posts::get( array( 'post_id' => $post ) )['content'] );
	}

	public function test_list_posts_caps_per_page_at_50(): void {
		$this->user( 'editor' );
		self::factory()->post->create_many( 55 );
		$out = Posts::list( array( 'per_page' => 100 ) );
		$this->assertCount( 50, $out['items'] );
		$this->assertGreaterThanOrEqual( 55, $out['total'] );
	}

	public function test_get_post_refuses_pages_and_attachments(): void {
		$this->user( 'editor' );
		$page   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$attach = self::factory()->attachment->create();
		$this->assertWPError( Posts::get( array( 'post_id' => $page ) ) );
		$this->assertWPError( Posts::get( array( 'post_id' => $attach ) ) );
	}

	public function test_get_post_refuses_a_private_post_the_user_cannot_read(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$priv  = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $other,
			)
		);
		$this->user( 'author' );
		$denied  = Posts::get( array( 'post_id' => $priv ) );
		$missing = Posts::get( array( 'post_id' => 999999 ) );
		$this->assertWPError( $denied );
		$this->assertSame( 'not_found', $denied->get_error_code() );
		$this->assertSame( $missing->get_error_message(), $denied->get_error_message() );
	}

	public function test_shape_marks_live_statuses(): void {
		$this->user( 'editor' );
		$expect = array(
			'publish' => true,
			'future'  => true,
			'private' => true,
			'draft'   => false,
			'pending' => false,
		);
		foreach ( $expect as $status => $live ) {
			$args = array( 'post_status' => $status );
			if ( 'future' === $status ) {
				$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
			}
			$shape = Posts::shape( get_post( self::factory()->post->create( $args ) ), false );
			$this->assertSame( $live, $shape['live'], $status );
			$this->assertSame( in_array( $status, array( 'draft', 'pending' ), true ), null !== $shape['preview_link'], $status );
			$this->assertArrayNotHasKey( 'content', $shape );
		}
	}

	public function test_list_total_matches_readable_items_for_an_author(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$me    = $this->user( 'author' );
		self::factory()->post->create_many(
			3,
			array(
				'post_status' => 'draft',
				'post_author' => $other,
			)
		);
		self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $other,
			)
		);
		$mine = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $me,
			)
		);
		$pub = self::factory()->post->create( array( 'post_author' => $other ) );

		$out = Posts::list( array( 'per_page' => 1 ) );
		$this->assertSame( 2, $out['total'] );
		$all = Posts::list();
		$this->assertEqualSets( array( $mine, $pub ), array_column( $all['items'], 'id' ) );
		$this->assertSame( 2, $all['total'] );
	}

	public function test_trash_and_auto_draft_are_not_found_even_for_an_editor(): void {
		$this->user( 'editor' );
		$trash = self::factory()->post->create( array( 'post_status' => 'trash' ) );
		$auto  = self::factory()->post->create( array( 'post_status' => 'auto-draft' ) );
		$live  = self::factory()->post->create();

		foreach ( array( $trash, $auto ) as $id ) {
			$err = Posts::get( array( 'post_id' => $id ) );
			$this->assertWPError( $err );
			$this->assertSame( 'not_found', $err->get_error_code() );
		}
		$ids = array_column( Posts::list( array( 'status' => 'any' ) )['items'], 'id' );
		$this->assertContains( $live, $ids );
		$this->assertNotContains( $trash, $ids );
		$this->assertNotContains( $auto, $ids );
	}

	public function test_page_is_capped(): void {
		$this->user( 'editor' );
		$out = Posts::list( array( 'page' => PHP_INT_MAX ) );
		$this->assertSame( Posts::MAX_PAGE, $out['page'] );
		$this->assertSame( array(), $out['items'] );
	}

	public function test_non_string_search_is_ignored(): void {
		$this->user( 'editor' );
		$post = self::factory()->post->create();
		$out  = Posts::list( array( 'search' => array( 'x' ) ) );
		$this->assertContains( $post, array_column( $out['items'], 'id' ) );
		$out = Posts::list( array( 'search' => 5 ) );
		$this->assertContains( $post, array_column( $out['items'], 'id' ) );
	}

	public function test_shape_has_gmt_dates_and_null_for_a_zero_date_draft(): void {
		$this->user( 'editor' );
		$pub   = self::factory()->post->create(
			array(
				'post_date'     => '2026-01-02 03:04:05',
				'post_date_gmt' => '2026-01-02 08:04:05',
			)
		);
		$shape = Posts::shape( get_post( $pub ), false );
		$this->assertSame( '2026-01-02T08:04:05Z', $shape['date_gmt'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $shape['modified_gmt'] );

		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $draft ) );
		clean_post_cache( $draft );
		$this->assertNull( Posts::shape( get_post( $draft ), false )['date_gmt'] );
	}

	public function test_read_private_without_edit_others_sees_others_private_posts_only(): void {
		add_role( 'private_reader', 'Private reader', array( 'read' => true, 'edit_posts' => true, 'read_private_posts' => true ) );
		$other   = self::factory()->user->create( array( 'role' => 'author' ) );
		$me      = $this->user( 'private_reader' );
		$private = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $other,
			)
		);
		$pub     = self::factory()->post->create( array( 'post_author' => $other ) );
		self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $other,
			)
		);
		$mine = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $me,
			)
		);

		$any = Posts::list( array( 'per_page' => 1 ) );
		$this->assertSame( 3, $any['total'] );
		$this->assertEqualSets( array( $private, $pub, $mine ), array_column( Posts::list()['items'], 'id' ) );

		$out = Posts::list( array( 'status' => 'private' ) );
		$this->assertSame( array( $private ), array_column( $out['items'], 'id' ) );
		$this->assertSame( 1, $out['total'] );

		$out = Posts::list( array( 'status' => 'draft' ) );
		$this->assertSame( array( $mine ), array_column( $out['items'], 'id' ) );
		$this->assertSame( 1, $out['total'] );
		remove_role( 'private_reader' );
	}
}
