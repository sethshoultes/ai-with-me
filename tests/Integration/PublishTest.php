<?php
/**
 * The publish feature (#82): the per-connection switch, the handler's own checks, the record and undo.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Publish;
use AIWithMe\Admin\Connections;
use AIWithMe\Features;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Schema;

class PublishTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private int $admin;
	private int $author;
	private int $other;
	private int $contributor;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		wp_get_abilities();
		$this->admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->other       = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new Aiwm_Redirected( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
	}

	public function tear_down(): void {
		self::sign_in( null );
		$this->restore_registry();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/** A grant for $user from app $app, approving $names (every shipped tool by default). */
	private function grant( int $user, ?array $names = null, string $app = 'Example App' ): int {
		$client = Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
		$all    = array_column( Features::approvals( Features::listed() ), 'name' );
		return Tokens::create_grant( $client['client_id'], $user, self::approve( $names ?? $all ) );
	}

	private function switched_on( int $user, string $app = 'Example App' ): int {
		$g = $this->grant( $user, null, $app );
		$this->assertSame( 0, Connections::set_publish( $g, $user, true ) );
		return $g;
	}

	/** Signs a connection in the way MCP sign-in does, or clears it. */
	private static function sign_in( ?int $grant_id, string $app = 'Example App' ): void {
		( new ReflectionProperty( BearerAuth::class, 'connection' ) )->setValue(
			null,
			null === $grant_id ? null : array(
				'grant_id'    => $grant_id,
				'client_name' => $app,
			)
		);
	}

	private function as_connection( int $user, int $grant ): void {
		wp_set_current_user( $user );
		self::sign_in( $grant );
	}

	private function draft( int $author, array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_status' => 'draft',
				'post_author' => $author,
			)
		);
	}

	private static function records( int $post_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d ORDER BY id', $wpdb->prefix . 'aiwm_publishes', $post_id ) );
	}

	private static function publish_on( int $grant ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( 'SELECT publish_on FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant ) );
	}

	private function post_as( int $user, string $handler, array $post, ?string $nonce = null ): string {
		wp_set_current_user( $user );
		if ( null !== $nonce ) {
			$post['_wpnonce'] = wp_create_nonce( $nonce );
		}
		$_POST    = $post;
		$_REQUEST = $post;
		try {
			Connections::$handler();
		} catch ( Aiwm_Redirected $r ) {
			return $r->getMessage();
		}
		$this->fail( 'The handler neither redirected nor died.' );
	}

	private function page_as( int $user ): string {
		wp_set_current_user( $user );
		ob_start();
		Connections::render();
		return (string) ob_get_clean();
	}

	// The switches and serving.

	public function test_a_new_grant_has_publish_off_and_is_not_served_its_tools(): void {
		$g = $this->grant( $this->author );
		$this->assertNull( self::publish_on( $g ) );
		$pair = Tokens::issue_pair( $g, null );
		$this->assertEmpty( array_intersect( Features::publish_tools(), Tokens::validate_access( $pair['access_token'] )->abilities ) );
		Connections::set_publish( $g, $this->author, true );
		$this->assertEqualSets( Features::publish_tools(), array_intersect( Features::publish_tools(), Tokens::validate_access( $pair['access_token'] )->abilities ) );
	}

	public function test_only_the_grants_own_user_switches_it_on_and_an_administrator_only_off(): void {
		$g = $this->grant( $this->author );
		$this->assertWPError( Connections::set_publish( $g, $this->other, true ), 'another author' );
		$this->assertWPError( Connections::set_publish( $g, $this->admin, true ), 'an administrator, for someone else' );
		$this->assertNull( self::publish_on( $g ) );
		$this->assertSame( 0, Connections::set_publish( $g, $this->author, true ) );
		$this->assertNotNull( self::publish_on( $g ) );
		$this->assertWPError( Connections::set_publish( $g, $this->other, false ), 'another author cannot switch it off' );
		$this->assertSame( 0, Connections::set_publish( $g, $this->admin, false ) );
		$this->assertNull( self::publish_on( $g ) );
	}

	public function test_switching_on_is_refused_site_wide_off_without_publish_posts_or_revoked(): void {
		$c = $this->grant( $this->contributor );
		$this->assertWPError( Connections::set_publish( $c, $this->contributor, true ), 'no publish_posts' );
		$g = $this->grant( $this->author );
		$this->switch_feature( 'publish', false );
		$this->assertWPError( Connections::set_publish( $g, $this->author, true ), 'site-wide off' );
		$this->switch_feature( 'publish', true );
		Tokens::revoke_grant( $g );
		$this->assertWPError( Connections::set_publish( $g, $this->author, true ), 'revoked' );
		$this->assertNull( self::publish_on( $c ) );
		$this->assertNull( self::publish_on( $g ) );
	}

	public function test_a_grant_without_the_publish_approval_cannot_switch_on_and_is_told_to_connect_again(): void {
		$g = $this->grant( $this->author, array( 'ai-with-me/site-info' ) );
		$this->assertWPError( Connections::set_publish( $g, $this->author, true ) );
		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( 'Connect this app again to use publishing.', $page );
		$this->assertStringNotContainsString( 'Publish post', $page, 'publish tools are not in the connect-again hint' );
	}

	public function test_a_grant_that_approved_publish_but_never_switched_is_offered_the_switch_only(): void {
		$this->grant( $this->author );
		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( 'value="aiwm_publish_on"', $page );
		$this->assertStringNotContainsString( 'Publish post', $page, 'not listed under Can use until switched on' );
		$this->assertStringNotContainsString( 'value="aiwm_publish_on"', $this->page_as( $this->admin ), 'an administrator is never offered someone else\'s switch on' );
	}

	public function test_the_switch_handlers_need_their_nonce(): void {
		$g = $this->grant( $this->author );
		try {
			$this->post_as( $this->author, 'handle_publish_on', array( 'grant_id' => $g ) );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( self::publish_on( $g ) );
		}
		$this->assertStringContainsString( 'aiwm_done=publish_on', $this->post_as( $this->author, 'handle_publish_on', array( 'grant_id' => $g ), 'aiwm_publish_on_' . $g ) );
		$this->assertNotNull( self::publish_on( $g ) );
	}

	public function test_site_wide_off_clears_every_publish_on(): void {
		$a  = $this->switched_on( $this->author );
		$b  = $this->switched_on( $this->other );
		$on = array( 'aiwm_features' => array_fill_keys( array( 'read', 'drafts', 'images', 'terms' ), '1' ) );
		$this->post_as( $this->admin, 'handle_features', $on, 'aiwm_features' );
		$this->assertNull( self::publish_on( $a ) );
		$this->assertNull( self::publish_on( $b ) );
	}

	public function test_a_direct_option_change_clears_publish_on_like_the_screen(): void {
		$a = $this->switched_on( $this->author );
		// Another feature switched off, publishing still on: nothing is cleared.
		update_option( Features::OPTION, array( Features::switch_key( 'images' ) => false ) );
		$this->assertNotNull( self::publish_on( $a ), 'publishing still on' );
		// As WP-CLI does it: the option written directly.
		update_option( Features::OPTION, array( Features::switch_key( 'publish' ) => false ) );
		$this->assertNull( self::publish_on( $a ) );

		// A switch left set while publishing was off (0.3.0's WP-CLI path) does not revive when it comes back on.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $a ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( Features::OPTION, array( Features::switch_key( 'publish' ) => true ) );
		$this->assertNull( self::publish_on( $a ), 'off to on clears' );

		// Deleting the option resets publishing to its default, on, so it clears as an off would.
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $a ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( Features::OPTION );
		$this->assertNull( self::publish_on( $a ), 'delete clears' );

		// The first write of the option (add, not update) clears too.
		update_option( Features::OPTION, array() );
		$b = $this->switched_on( $this->other );
		delete_option( Features::OPTION );
		add_option( Features::OPTION, array( Features::switch_key( 'publish' ) => false ) );
		$this->assertNull( self::publish_on( $b ) );
	}

	public function test_the_daily_purge_keeps_live_rows_and_removes_the_rest(): void {
		global $wpdb;
		$t    = $wpdb->prefix . 'aiwm_publishes';
		$gone = self::factory()->user->create( array( 'role' => 'author' ) );
		$ago  = static fn( int $days ) => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$row  = function ( string $name, int $user, string $created, ?string $at = null, ?string $undone = null ) use ( $wpdb, $t ): array {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$t,
				array(
					'grant_id'    => 1,
					'client_name' => $name,
					'user_id'     => $user,
					'post_id'     => 1,
					'action'      => null === $at ? 'publish' : 'schedule',
					'from_status' => 'draft',
					'to_status'   => null === $at ? 'publish' : 'future',
					'at'          => $at,
					'created_at'  => $created,
					'done_at'     => $created,
					'undone_at'   => $undone,
				)
			);
			return array( $name => (int) $wpdb->insert_id );
		};
		$rows = $row( 'fresh', $this->author, $ago( 2 ) )
			+ $row( 'schedule-ahead', $this->author, $ago( 40 ), $ago( -5 ) )
			+ $row( 'schedule-recent', $this->author, $ago( 40 ), $ago( 10 ) )
			+ $row( 'old', $this->author, $ago( 31 ) )
			+ $row( 'schedule-old', $this->author, $ago( 50 ), $ago( 31 ) )
			+ $row( 'undone', $this->author, $ago( 1 ), null, $ago( 0 ) )
			+ $row( 'deleted-user', $gone, $ago( 1 ) );
		wp_delete_user( $gone );
		\AIWithMe\Plugin::daily();
		$left = $wpdb->get_col( $wpdb->prepare( 'SELECT client_name FROM %i ORDER BY id', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// A deleted user's recent row stays: the administrator keeps its record and undo until it ages out.
		$this->assertSame( array( 'fresh', 'schedule-ahead', 'schedule-recent', 'deleted-user' ), $left );
		$this->assertCount( 7, $rows );
	}

	public function test_switching_off_counts_posts_still_scheduled(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError(
			Publish::publish(
				array(
					'post_id' => $id,
					'at'      => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				)
			)
		);
		$this->assertSame( 1, Connections::set_publish( $g, $this->author, false ) );
	}

	public function test_publish_is_a_reserved_feature_id_and_uninstall_drops_its_table(): void {
		$this->assertContains( 'publish', Features::RESERVED_IDS );
		$this->assertStringContainsString( "'publishes'", (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function test_an_upgrade_from_3_adds_the_column_and_records_4_only_with_it(): void {
		global $wpdb;
		$grants = $wpdb->prefix . 'aiwm_grants';
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN publish_on', $grants ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		update_option( 'aiwm_schema_version', 3 );
		delete_transient( 'aiwm_schema_retry' );
		Schema::maybe_upgrade();
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $grants, 'publish_on' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 4, (int) get_option( 'aiwm_schema_version' ) );

		// A column that could not be added leaves the version unrecorded, so it is tried again.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN publish_on', $grants ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		update_option( 'aiwm_schema_version', 3 );
		$block = static fn( $q ) => str_contains( $q, 'publish_on' ) && str_starts_with( ltrim( $q ), 'ALTER' ) ? 'SELECT 1' : $q;
		add_filter( 'query', $block );
		Schema::install();
		remove_filter( 'query', $block );
		$this->assertSame( 3, (int) get_option( 'aiwm_schema_version' ) );
		Schema::install();
		$this->assertSame( 4, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_switching_off_and_disconnecting_name_the_scheduled_posts_and_link_to_undo(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		Publish::publish(
			array(
				'post_id' => $id,
				'at'      => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		self::sign_in( null );
		$url = $this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => $g ), 'aiwm_disconnect_' . $g );
		$this->assertStringContainsString( 'aiwm_n=1', $url );
		$_GET = array(
			'aiwm_done' => 'disconnected',
			'aiwm_n'    => '1',
		);
		$page = $this->page_as( $this->author );
		$_GET = array();
		$this->assertStringContainsString( '1 post it scheduled is still set to go live. <a href="#aiwm-publishes">Undo them below.</a>', $page );
		$this->assertStringContainsString( 'id="aiwm-publishes"', $page );
		$this->assertStringContainsString( 'Undoing an unpublish publishes the post again', $page );
	}

	public function test_schema_4_adds_the_table_and_the_column(): void {
		global $wpdb;
		$this->assertSame( 4, (int) get_option( 'aiwm_schema_version' ) );
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'aiwm_grants', 'publish_on' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'aiwm_publishes' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// The tools.

	public function test_the_handler_refuses_without_a_connection_the_switch_or_the_site_wide_feature(): void {
		$id = $this->draft( $this->author );
		wp_set_current_user( $this->author );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'in-process, no connection' );
		$g = $this->grant( $this->author );
		$this->as_connection( $this->author, $g );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'switch off' );
		Connections::set_publish( $g, $this->author, true );
		$this->switch_feature( 'publish', false );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'site-wide off' );
		$this->switch_feature( 'publish', true );
		wp_set_current_user( $this->other );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'a grant of another user' );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( array(), self::records( $id ) );
	}

	public function test_an_authors_ai_publishes_the_authors_own_draft_and_it_is_recorded(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$r = wp_get_ability( Publish::PUBLISH_NAME )->execute( array( 'post_id' => $id ) );
		$this->assertNotWPError( $r );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'publish', $r['status'] );
		$rec = self::records( $id );
		$this->assertCount( 1, $rec );
		$this->assertSame( array( 'publish', 'draft', 'publish', (string) $g, (string) $this->author ), array( $rec[0]->action, $rec[0]->from_status, $rec[0]->to_status, $rec[0]->grant_id, $rec[0]->user_id ) );
		$this->assertNotNull( $rec[0]->done_at );
		$this->assertObjectNotHasProperty( 'post_content', $rec[0] );
	}

	public function test_a_contributors_ai_is_refused_with_a_plain_reason(): void {
		$g  = $this->grant( $this->contributor );
		$id = $this->draft( $this->contributor );
		global $wpdb;
		// Even with the switch forced on, WordPress's permission decides.
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->as_connection( $this->contributor, $g );
		$r = Publish::publish( array( 'post_id' => $id ) );
		$this->assertSame( 'cannot_publish', $r->get_error_code() );
		$this->assertStringContainsString( 'may not publish posts', $r->get_error_message() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_an_editors_ai_is_refused_on_another_users_post(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$g      = $this->switched_on( $editor );
		$id     = $this->draft( $this->author );
		$this->as_connection( $editor, $g );
		$this->assertSame( 'edit_in_wordpress', Publish::publish( array( 'post_id' => $id ) )->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_unpublish_only_what_this_connection_published(): void {
		$g    = $this->switched_on( $this->author );
		$live = $this->draft( $this->author, array( 'post_status' => 'publish' ) );
		$this->as_connection( $this->author, $g );
		$this->assertSame( 'edit_in_wordpress', Publish::unpublish( array( 'post_id' => $live ) )->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $live ) );

		$id = $this->draft( $this->author );
		$this->assertNotWPError( Publish::publish( array( 'post_id' => $id ) ) );
		$this->assertSame( 'draft', Publish::unpublish( array( 'post_id' => $id ) )['status'] );
		$this->assertSame( 'draft', get_post_status( $id ) );

		$later = $this->draft( $this->author );
		$this->assertNotWPError(
			Publish::publish(
				array(
					'post_id' => $later,
					'at'      => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				)
			)
		);
		$this->assertSame( 'draft', Publish::unpublish( array( 'post_id' => $later ) )['status'], 'a schedule counts as published by it' );
	}

	public function test_a_missing_or_uneditable_post_gets_not_found_first(): void {
		$g = $this->switched_on( $this->author );
		$this->as_connection( $this->author, $g );
		$this->assertSame( 'not_found', Publish::publish( array( 'post_id' => 999999 ) )->get_error_code() );
		$theirs = $this->draft( $this->other );
		$this->assertSame( 'not_found', Publish::publish( array( 'post_id' => $theirs ) )->get_error_code() );
	}

	public function test_private_password_protected_trashed_and_pages_are_refused_with_their_edit_link(): void {
		$g = $this->switched_on( $this->admin );
		$this->as_connection( $this->admin, $g );
		foreach ( array(
			'private'  => array( 'post_status' => 'private' ),
			'password' => array( 'post_password' => 'x' ),
			'trash'    => array( 'post_status' => 'trash' ),
			'page'     => array( 'post_type' => 'page' ),
		) as $why => $args ) {
			$id = $this->draft( $this->admin, $args );
			$r  = Publish::publish( array( 'post_id' => $id ) );
			$this->assertSame( 'edit_in_wordpress', $r->get_error_code(), $why );
			$this->assertStringContainsString( 'post.php?post=' . $id, $r->get_error_message(), $why );
			$this->assertSame( array(), self::records( $id ), $why );
		}
	}

	public function test_at_schedules_and_stores_the_date_and_a_past_or_near_time_is_refused(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		foreach ( array( gmdate( 'Y-m-d H:i:s', time() - 60 ), gmdate( 'Y-m-d H:i:s', time() + 60 ), 'tomorrow', '2030-02-30 10:00:00' ) as $bad ) {
			$this->assertSame(
				'invalid_input',
				Publish::publish(
					array(
						'post_id' => $id,
						'at'      => $bad,
					)
				)->get_error_code(),
				$bad
			);
		}
		$at = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$r  = Publish::publish(
			array(
				'post_id' => $id,
				'at'      => $at,
			)
		);
		$this->assertSame( 'future', $r['status'] );
		$this->assertSame( $at, get_post( $id )->post_date_gmt );
		$rec = self::records( $id );
		$this->assertSame( array( 'schedule', 'future', $at ), array( $rec[0]->action, $rec[0]->to_status, $rec[0]->at ) );
	}

	public function test_publish_now_on_a_draft_carrying_a_future_date_is_recorded_as_future(): void {
		$g    = $this->switched_on( $this->author );
		$when = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$id   = $this->draft(
			$this->author,
			array(
				'post_date_gmt' => $when,
				'post_date'     => get_date_from_gmt( $when ),
				'edit_date'     => true,
			)
		);
		$this->as_connection( $this->author, $g );
		$r = Publish::publish( array( 'post_id' => $id ) );
		$this->assertSame( get_post_status( $id ), $r['status'] );
		$this->assertSame( get_post_status( $id ), self::records( $id )[0]->to_status );
	}

	public function test_a_permission_lost_before_the_write_is_refused(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$drop = static function ( $caps, $cap ) {
			static $n = 0;
			return 'publish_posts' === $cap && ++$n > 1 ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $drop, 10, 2 );
		$r = Publish::publish( array( 'post_id' => $id ) );
		remove_filter( 'map_meta_cap', $drop );
		$this->assertWPError( $r );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( array(), self::records( $id ) );
	}

	public function test_a_failed_write_leaves_no_record_and_a_failed_record_changes_nothing(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertWPError( Publish::publish( array( 'post_id' => $id ) ) );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertSame( array(), self::records( $id ) );
		$this->assertSame( 'draft', get_post_status( $id ) );

		$block = static fn( $q ) => str_starts_with( $q, 'INSERT INTO' ) && str_contains( $q, 'aiwm_publishes' ) ? 'SELECT nothing FROM nowhere' : $q;
		global $wpdb;
		add_filter( 'query', $block );
		$quiet = $wpdb->suppress_errors( true );
		$r     = Publish::publish( array( 'post_id' => $id ) );
		$wpdb->suppress_errors( $quiet );
		remove_filter( 'query', $block );
		$this->assertSame( 'record_failed', $r->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	// The record and undo.

	public function test_the_screen_lists_publishes_and_each_user_sees_only_their_own(): void {
		$a  = $this->switched_on( $this->author );
		$b  = $this->switched_on( $this->other );
		$p1 = $this->draft( $this->author );
		$p2 = $this->draft( $this->other );
		$this->as_connection( $this->author, $a );
		Publish::publish( array( 'post_id' => $p1 ) );
		$this->as_connection( $this->other, $b );
		Publish::publish( array( 'post_id' => $p2 ) );
		self::sign_in( null );
		// The app chose its name: markup in it is shown as text.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aiwm_publishes', array( 'client_name' => '<b>Evil</b> App' ), array( 'post_id' => $p1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( (string) $p1 ), array_column( Publish::rows( $this->author ), 'post_id' ) );
		$this->assertEqualSets( array( (string) $p1, (string) $p2 ), array_column( Publish::rows( $this->admin ), 'post_id' ) );
		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( 'Published by AI apps', $page );
		$this->assertStringContainsString( '&lt;b&gt;Evil&lt;/b&gt; App', $page );
		$this->assertStringNotContainsString( '<b>Evil</b>', $page );
		$this->assertStringContainsString( 'cannot recall what publishing already sent out', $page );
	}

	public function test_a_pending_row_over_a_minute_old_is_listed_as_not_confirmed(): void {
		global $wpdb;
		$id = $this->draft( $this->author, array( 'post_status' => 'publish' ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'aiwm_publishes',
			array(
				'grant_id'    => 1,
				'client_name' => 'App',
				'user_id'     => $this->author,
				'post_id'     => $id,
				'action'      => 'publish',
				'from_status' => 'draft',
				'to_status'   => 'publish',
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - 120 ),
			)
		);
		$this->assertCount( 1, Publish::rows( $this->author ) );
		$this->assertStringContainsString( '(not confirmed)', $this->page_as( $this->author ) );
		$this->assertTrue( Publish::undo( (int) $wpdb->insert_id, $this->author ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_undo_puts_the_post_back_and_refuses_a_post_changed_since(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		Publish::publish( array( 'post_id' => $id ) );
		$row = (int) self::records( $id )[0]->id;
		$this->assertTrue( Publish::undo( $row, $this->author ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertNotNull( self::records( $id )[0]->undone_at );
		$this->assertWPError( Publish::undo( $row, $this->author ), 'once only' );

		Publish::publish( array( 'post_id' => $id ) );
		$row = (int) self::records( $id )[1]->id;
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'private',
			)
		);
		$this->assertSame( 'aiwm_changed', Publish::undo( $row, $this->author )->get_error_code() );
		$this->assertSame( 'private', get_post_status( $id ) );
	}

	public function test_undo_needs_its_nonce_edit_post_and_visibility(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		Publish::publish( array( 'post_id' => $id ) );
		self::sign_in( null );
		$row = (int) self::records( $id )[0]->id;
		$this->assertWPError( Publish::undo( $row, $this->other ), 'another author does not see it' );
		try {
			$this->post_as( $this->author, 'handle_undo', array( 'grant_id' => $row ) );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
		$this->assertStringContainsString( 'aiwm_done=undone', $this->post_as( $this->author, 'handle_undo', array( 'grant_id' => $row ), 'aiwm_publish_undo_' . $row ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_undoing_an_unpublish_needs_publish_posts_and_a_future_date(): void {
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$at = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		Publish::publish(
			array(
				'post_id' => $id,
				'at'      => $at,
			)
		);
		Publish::unpublish( array( 'post_id' => $id ) );
		self::sign_in( null );
		$row  = (int) self::records( $id )[1]->id;
		$deny = static fn( $caps, $cap ) => 'publish_posts' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$this->assertSame( 'aiwm_changed', Publish::undo( $row, $this->author )->get_error_code(), 'no publish_posts' );
		remove_filter( 'map_meta_cap', $deny );

		global $wpdb;
		$past = gmdate( 'Y-m-d H:i:s', time() - 60 );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $past ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$this->assertSame( 'aiwm_changed', Publish::undo( $row, $this->author )->get_error_code(), 'the post\'s own date has passed' );
		$this->assertSame( 'draft', get_post_status( $id ) );

		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date_gmt' => $at,
				'post_date'     => get_date_from_gmt( $at ),
			),
			array( 'ID' => $id )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$this->assertTrue( Publish::undo( $row, $this->author ) );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_a_schedule_that_went_live_can_be_undone_and_counts_its_days_from_its_time(): void {
		global $wpdb;
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$at = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		Publish::publish(
			array(
				'post_id' => $id,
				'at'      => $at,
			)
		);
		self::sign_in( null );
		wp_publish_post( $id );
		$this->assertSame( $at, get_post( $id )->post_date_gmt );
		$row = (int) self::records( $id )[0]->id;
		$old = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
		$wpdb->update( $wpdb->prefix . 'aiwm_publishes', array( 'created_at' => $old ), array( 'id' => $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertCount( 1, Publish::rows( $this->author ), 'still listed: its time is ahead' );
		$this->assertTrue( Publish::undo( $row, $this->author ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_a_disconnected_apps_records_still_show_its_name(): void {
		$g  = $this->switched_on( $this->author, 'Gone App' );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		Publish::publish( array( 'post_id' => $id ) );
		self::sign_in( null );
		Tokens::revoke_grant( $g );
		$this->assertStringContainsString( 'Gone App', $this->page_as( $this->author ) );
	}
}
