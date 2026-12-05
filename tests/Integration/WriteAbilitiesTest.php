<?php
/**
 * Write abilities: drafts only.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Terms;
use AIWithMe\Abilities\Write;

class WriteAbilitiesTest extends WP_UnitTestCase {

	private int $author;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author );
	}

	private function run_ability( string $name, array $input ) {
		return wp_get_ability( 'ai-with-me/' . $name )->execute( $input );
	}

	private function draft( array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_status' => 'draft',
				'post_author' => $this->author,
			)
		);
	}

	public function test_create_post_is_a_draft_with_blocks_author_and_links(): void {
		$r = $this->run_ability(
			'create-post',
			array(
				'title'    => 'Hi',
				'markdown' => "## Day\n\nWe went.",
			)
		);
		$this->assertNotWPError( $r );
		$this->assertSame( 'draft', get_post_status( $r['id'] ) );
		$this->assertSame( $this->author, (int) get_post( $r['id'] )->post_author );
		$this->assertStringContainsString( '<!-- wp:heading', get_post( $r['id'] )->post_content );
		$this->assertStringContainsString( 'post.php?post=' . $r['id'], $r['edit_link'] );
		$this->assertStringContainsString( 'preview=true', $r['preview_link'] );
		$this->assertSame( 'Open edit_link to review it in WordPress. It stays a draft until it is published.', $r['next_step'] );
	}

	public function test_create_post_rejects_status_or_author_in_input(): void {
		foreach ( array(
			'status'      => 'publish',
			'post_author' => 1,
			'post_date'   => '2001-01-01',
		) as $key => $value ) {
			$r = $this->run_ability(
				'create-post',
				array(
					'title'    => 'T',
					'markdown' => 'x',
					$key       => $value,
				)
			);
			$this->assertWPError( $r, $key );
		}
	}

	public function test_callbacks_ignore_status_author_and_date_when_called_directly(): void {
		$bad = array(
			'status'      => 'publish',
			'post_status' => 'publish',
			'post_author' => 1,
			'post_date'   => '2001-01-01 00:00:00',
		);
		$r   = Write::create(
			array(
				'title'    => 'T',
				'markdown' => 'x',
			) + $bad
		);
		$this->assertNotWPError( $r );
		$p = get_post( $r['id'] );
		$this->assertSame( 'draft', $p->post_status );
		$this->assertSame( $this->author, (int) $p->post_author );
		$this->assertStringStartsNotWith( '2001', $p->post_date );

		$id = $this->draft();
		$u  = Write::update(
			array(
				'post_id' => $id,
				'title'   => 'U',
			) + $bad
		);
		$this->assertNotWPError( $u );
		$p = get_post( $id );
		$this->assertSame( 'draft', $p->post_status );
		$this->assertSame( $this->author, (int) $p->post_author );
		$this->assertStringStartsNotWith( '2001', $p->post_date );
	}

	public function test_callbacks_coerce_types(): void {
		$id = $this->draft();
		$r  = Write::update(
			array(
				'post_id' => (string) $id,
				'title'   => 123,
			)
		);
		$this->assertNotWPError( $r );
		$this->assertSame( $id, $r['id'] );
		$this->assertSame( '123', get_post( $id )->post_title );
		foreach ( array( $id . 'abc', array(), null ) as $bad ) {
			$r = Write::update(
				array(
					'post_id' => $bad,
					'title'   => 'x',
				)
			);
			$this->assertWPError( $r );
			$this->assertSame( 'not_found', $r->get_error_code() );
		}
		$r = Terms::set(
			array(
				'post_id' => $id,
				'tags'    => 'x',
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_input', $r->get_error_code() );
	}

	public function test_kses_strips_script_even_for_an_admin_with_unfiltered_html(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$r = Write::create(
			array(
				'title'    => 'T',
				'markdown' => 'Hello <script>alert(1)</script> world',
				'excerpt'  => 'Short <script>alert(2)</script> <b>bold</b>',
			)
		);
		$this->assertNotWPError( $r );
		$p = get_post( $r['id'] );
		$this->assertStringNotContainsString( '<script', $p->post_content );
		$this->assertStringNotContainsString( '<script', $p->post_excerpt );
		$this->assertStringContainsString( '<b>bold</b>', $p->post_excerpt );
	}

	public function test_title_and_term_names_are_plain_text(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$r = Write::create(
			array(
				'title'    => 'A <b>bold</b> <script>x()</script>move',
				'markdown' => 'x',
			)
		);
		$this->assertStringNotContainsString( '<', get_post( $r['id'] )->post_title );
		$t = Terms::set(
			array(
				'post_id' => $r['id'],
				'tags'    => array( 'ta<i>g</i>' ),
			)
		);
		$this->assertNotWPError( $t );
		$this->assertSame( array( 'tag' ), $t['tags'] );
	}

	public function test_percent_signs_survive_in_titles_and_term_names(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( '100%added', '50% off', '1<2 and x', 'Q&A <3 tips' ) as $title ) {
			$r = Write::create(
				array(
					'title'    => $title,
					'markdown' => 'x',
				)
			);
			$this->assertSame( $title, wp_specialchars_decode( get_post( $r['id'] )->post_title, ENT_QUOTES ) ); // A stray < is stored as &lt;, as sanitize_text_field does, and decoded on read.
		}
		$r = Write::create(
			array(
				'title'    => "<b>x</b>\x07y\tz",
				'markdown' => 'x',
			)
		);
		$this->assertSame( 'xy z', get_post( $r['id'] )->post_title );

		$t = Terms::set(
			array(
				'post_id' => $r['id'],
				'tags'    => array( '100%added', '50% off', '<i>t</i>' ),
			)
		);
		$this->assertNotWPError( $t );
		$this->assertEqualSets( array( '100%added', '50% off', 't' ), $t['tags'] );
	}

	public function test_an_author_assigns_an_existing_percent_tag_without_matching_its_stripped_twin(): void {
		$ded = wp_insert_term( '100ded', 'post_tag' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin_post = Write::create(
			array(
				'title'    => 'A',
				'markdown' => 'x',
			)
		);
		Terms::set(
			array(
				'post_id' => $admin_post['id'],
				'tags'    => array( '100%added' ),
			)
		);
		$percent = get_term_by( 'name', '100ded', 'post_tag' );
		$this->assertSame( (int) $ded['term_id'], $percent->term_id, 'the twin is the 100ded tag' );
		$tags = wp_get_post_tags( $admin_post['id'] );
		$this->assertSame( array( '100%added' ), wp_list_pluck( $tags, 'name' ) );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$mine = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		$out  = Terms::set(
			array(
				'post_id' => $mine,
				'tags'    => array( '100%added' ),
			)
		);
		$this->assertNotWPError( $out );
		$this->assertSame( array( '100%added' ), $out['tags'] );
		$this->assertSame( array( $tags[0]->term_id ), wp_list_pluck( wp_get_post_tags( $mine ), 'term_id' ) );
	}

	public function test_a_nested_term_insert_during_the_window_is_still_sanitized(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post   = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$nested = false;
		$hook   = static function ( $term ) use ( &$hook, &$nested ) {
			if ( '100%added' === $term && ! $nested ) {
				$nested = true;
				remove_filter( 'pre_insert_term', $hook );
				wp_insert_term( 'nested%ab', 'post_tag' );
			}
			return $term;
		};
		add_filter( 'pre_insert_term', $hook );
		$out = Terms::set(
			array(
				'post_id' => $post,
				'tags'    => array( '100%added' ),
			)
		);
		remove_filter( 'pre_insert_term', $hook );
		$this->assertNotWPError( $out );
		$this->assertTrue( $nested );
		$this->assertInstanceOf( WP_Term::class, get_term_by( 'name', 'nested', 'post_tag' ) );
		$this->assertSame( 10, has_filter( 'pre_term_name', 'sanitize_text_field' ) );
	}

	public function test_backslashes_in_a_code_block_survive(): void {
		$r = Write::create(
			array(
				'title'    => 'T',
				'markdown' => "```\nC:\\temp\\new\n```",
			)
		);
		$this->assertNotWPError( $r );
		$this->assertStringContainsString( 'C:\temp\new', get_post( $r['id'] )->post_content );
	}

	public function test_empty_markdown_is_an_error_not_an_empty_post(): void {
		$before = wp_count_posts()->draft;
		$r      = Write::create(
			array(
				'title'    => 'T',
				'markdown' => "  \n",
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'empty_markdown', $r->get_error_code() );
		$this->assertSame( $before, wp_count_posts()->draft );
	}

	public function test_too_complex_markdown_is_an_error(): void {
		$r = Write::create(
			array(
				'title'    => 'T',
				'markdown' => str_repeat( 'a', 5 * 1024 * 1024 ),
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'markdown_too_complex', $r->get_error_code() );
	}

	public function test_create_refuses_no_author(): void {
		wp_set_current_user( 0 );
		$before = wp_count_posts()->draft;
		$r      = Write::create(
			array(
				'title'    => 'T',
				'markdown' => 'x',
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'no_author', $r->get_error_code() );

		add_filter(
			'user_has_cap',
			static function ( $allcaps ) {
				$allcaps['edit_posts'] = true;
				return $allcaps;
			}
		);
		$r = Write::create(
			array(
				'title'    => 'T',
				'markdown' => 'x',
			)
		);
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$this->assertWPError( $r );
		$this->assertSame( 'no_author', $r->get_error_code() );
		$this->assertSame( $before, wp_count_posts()->draft );
	}

	public function test_author_cannot_touch_someone_elses_draft_and_gets_not_found(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = $this->draft(
			array(
				'post_author' => $other,
				'post_title'  => 'Theirs',
			)
		);
		wp_set_object_terms( $id, array( 'theirs' ), 'post_tag' );
		self::factory()->tag->create( array( 'name' => 'mine' ) );

		$missing = $this->run_ability(
			'update-post',
			array(
				'post_id' => 999999,
				'title'   => 'x',
			)
		);
		$this->assertWPError( $missing );
		$this->assertSame( 'not_found', $missing->get_error_code() );

		$calls = array(
			$this->run_ability(
				'update-post',
				array(
					'post_id' => $id,
					'title'   => 'Mine',
				)
			),
			$this->run_ability(
				'set-terms',
				array(
					'post_id' => $id,
					'tags'    => array( 'mine' ),
				)
			),
			Write::update(
				array(
					'post_id' => $id,
					'title'   => 'Mine',
				)
			),
			Terms::set(
				array(
					'post_id' => $id,
					'tags'    => array( 'mine' ),
				)
			),
		);
		foreach ( $calls as $r ) {
			$this->assertWPError( $r );
			$this->assertSame( $missing->get_error_code(), $r->get_error_code() );
			$this->assertSame( $missing->get_error_message(), $r->get_error_message() );
		}
		$this->assertSame( 'Theirs', get_post( $id )->post_title );
		$this->assertSame( array( 'theirs' ), wp_get_post_tags( $id, array( 'fields' => 'names' ) ) );
	}

	public function test_update_on_draft_leaves_a_revision_and_returns_links(): void {
		$id = $this->draft(
			array(
				'post_title'   => 'Old',
				'post_content' => 'old body',
			)
		);
		$r  = $this->run_ability(
			'update-post',
			array(
				'post_id'  => $id,
				'title'    => 'New',
				'markdown' => 'New body',
			)
		);
		$this->assertNotWPError( $r );
		$this->assertSame( 'New', get_post( $id )->post_title );
		$this->assertNotEmpty( wp_get_post_revisions( $id ) );
		$this->assertStringContainsString( 'post.php?post=' . $id, $r['edit_link'] );
		$this->assertStringContainsString( 'preview=true', $r['preview_link'] );
	}

	/** @return array<string,array{string}> */
	public static function non_writable_targets(): array {
		return array(
			'published'            => array( 'publish' ),
			'scheduled'            => array( 'future' ),
			'private'              => array( 'private' ),
			'trashed'              => array( 'trash' ),
			'page'                 => array( 'page' ),
			'attachment'           => array( 'attachment' ),
			'custom public status' => array( 'showcase' ),
			'auto-draft'           => array( 'auto-draft' ),
		);
	}

	/** @dataProvider non_writable_targets */
	public function test_writes_refuse_every_non_writable_target( string $target ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_post_status( 'showcase', array( 'public' => true ) );
		$args = array(
			'post_title'  => 'Untouched',
			'post_author' => get_current_user_id(),
		);
		switch ( $target ) {
			case 'future':
				$args += array(
					'post_status' => 'future',
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				);
				break;
			case 'page':
				$args += array(
					'post_type'   => 'page',
					'post_status' => 'publish',
				);
				break;
			case 'attachment':
				$args += array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				);
				break;
			default:
				$args += array( 'post_status' => $target );
		}
		$id = self::factory()->post->create( $args );
		if ( 'showcase' === $target ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'showcase' ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		wp_set_object_terms( $id, array( 'keep' ), 'post_tag' );
		$terms_before = wp_get_object_terms( $id, 'post_tag', array( 'fields' => 'ids' ) );

		foreach ( array( 'update-post', 'set-terms', 'add-image' ) as $ability ) {
			if ( 'update-post' === $ability ) {
				$input = array(
					'post_id'  => $id,
					'title'    => 'Changed',
					'markdown' => 'changed',
				);
			} elseif ( 'set-terms' === $ability ) {
				$input = array(
					'post_id' => $id,
					'tags'    => array( 'other' ),
				);
			} else {
				$input = array(
					'post_id'     => $id,
					'data_base64' => base64_encode( (string) file_get_contents( __DIR__ . '/../fixtures/pixel.png' ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					'filename'    => 'x.png',
				);
			}
			$r     = $this->run_ability( $ability, $input );
			$this->assertWPError( $r, $ability );
			$this->assertSame( 'edit_in_wordpress', $r->get_error_code(), $ability );
			$this->assertSame( 'Untouched', get_post( $id )->post_title );
			$this->assertSame( $terms_before, wp_get_object_terms( $id, 'post_tag', array( 'fields' => 'ids' ) ) );
		}
	}

	public function test_update_cannot_change_status(): void {
		$id = $this->draft();
		$r  = $this->run_ability(
			'update-post',
			array(
				'post_id' => $id,
				'status'  => 'publish',
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_update_on_pending_keeps_it_pending_with_its_date(): void {
		$id = $this->draft(
			array(
				'post_status'   => 'pending',
				'post_date'     => '2030-01-02 09:00:00',
				'post_date_gmt' => '2030-01-02 09:00:00',
			)
		);
		$r  = $this->run_ability(
			'update-post',
			array(
				'post_id'  => $id,
				'title'    => 'T2',
				'markdown' => 'body',
			)
		);
		$this->assertNotWPError( $r );
		$p = get_post( $id );
		$this->assertSame( 'pending', $p->post_status );
		$this->assertSame( '2030-01-02 09:00:00', $p->post_date );
	}

	public function test_set_terms_creates_missing_terms_for_manage_categories(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->draft();
		$r  = $this->run_ability(
			'set-terms',
			array(
				'post_id'    => $id,
				'categories' => array( 'Fresh Cat' ),
				'tags'       => array( 'fresh-tag', 'second' ),
			)
		);
		$this->assertNotWPError( $r );
		$cat = get_term_by( 'name', 'Fresh Cat', 'category' );
		$this->assertSame( array( (int) $cat->term_id ), $r['categories'] );
		$this->assertEqualsCanonicalizing( array( 'fresh-tag', 'second' ), $r['tags'] );
		$this->assertContainsOnly( 'int', $r['categories'] );
	}

	public function test_set_terms_without_manage_categories_uses_existing_terms_only(): void {
		$id = $this->draft();
		wp_set_object_terms( $id, array( 'old' ), 'post_tag' );
		self::factory()->tag->create( array( 'name' => 'exists' ) );
		$count = wp_count_terms( array( 'hide_empty' => false ) );

		$r = $this->run_ability(
			'set-terms',
			array(
				'post_id' => $id,
				'tags'    => array( 'exists', 'missing-one' ),
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'cannot_create_term', $r->get_error_code() );
		$this->assertStringContainsString( 'missing-one', $r->get_error_message() );
		$this->assertSame( array( 'old' ), wp_get_post_tags( $id, array( 'fields' => 'names' ) ) );
		$this->assertFalse( get_term_by( 'name', 'missing-one', 'post_tag' ) );
		$this->assertEquals( $count, wp_count_terms( array( 'hide_empty' => false ) ) );

		$ok = $this->run_ability(
			'set-terms',
			array(
				'post_id' => $id,
				'tags'    => array( 'exists' ),
			)
		);
		$this->assertNotWPError( $ok );
		$this->assertSame( array( 'exists' ), $ok['tags'] );
	}

	private function publish_behind_the_scenes( int $id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
	}

	public function test_update_refuses_a_post_published_while_the_markdown_was_converted(): void {
		$id    = $this->draft(
			array(
				'post_title'   => 'Keep',
				'post_content' => 'live words',
			)
		);
		$fired = false;
		add_filter(
			'pre_kses',
			function ( $content ) use ( &$fired, $id ) {
				if ( ! $fired ) {
					$fired = true;
					$this->publish_behind_the_scenes( $id );
				}
				return $content;
			}
		);
		$r = Write::update(
			array(
				'post_id'  => $id,
				'title'    => 'AI',
				'markdown' => 'AI words',
			)
		);
		$this->assertTrue( $fired );
		$this->assertWPError( $r );
		$this->assertSame( 'edit_in_wordpress', $r->get_error_code() );
		$this->assertSame( 'Keep', get_post( $id )->post_title );
		$this->assertSame( 'live words', get_post( $id )->post_content );
	}

	public function test_set_terms_refuses_a_post_published_during_term_resolution(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->draft();
		wp_set_object_terms( $id, array( 'old' ), 'post_tag' );
		add_filter(
			'pre_insert_term',
			function ( $term ) use ( $id ) {
				$this->publish_behind_the_scenes( $id );
				return $term;
			}
		);
		$r = Terms::set(
			array(
				'post_id' => $id,
				'tags'    => array( 'brand-new' ),
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'edit_in_wordpress', $r->get_error_code() );
		$this->assertSame( array( 'old' ), wp_get_post_tags( $id, array( 'fields' => 'names' ) ) );
	}

	public function test_update_on_a_floating_dated_pending_post_keeps_it_pending(): void {
		global $wpdb;
		$id = $this->draft( array( 'post_status' => 'pending' ) );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => '2030-01-02 09:00:00',
				'post_date_gmt' => '0000-00-00 00:00:00',
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		$r = Write::update(
			array(
				'post_id' => $id,
				'title'   => 'T2',
			)
		);
		$this->assertNotWPError( $r );
		$p = get_post( $id );
		$this->assertSame( 'pending', $p->post_status );
		// wp_update_post resets a floating draft's local date to now; its GMT date stays unset.
		$this->assertNotSame( '2030-01-02 09:00:00', $p->post_date );
		$this->assertSame( '0000-00-00 00:00:00', $p->post_date_gmt );
	}

	public function test_term_names_keep_their_backslashes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->draft();
		$r  = Terms::set(
			array(
				'post_id'    => $id,
				'tags'       => array( 'C:\\temp' ),
				'categories' => array( 'A\\B' ),
			)
		);
		$this->assertNotWPError( $r );
		$this->assertSame( array( 'C:\\temp' ), $r['tags'] );
		$this->assertSame( 'A\\B', get_term( $r['categories'][0] )->name );
		$count = wp_count_terms( array( 'hide_empty' => false ) );
		$again = Terms::set(
			array(
				'post_id' => $id,
				'tags'    => array( 'C:\\temp' ),
			)
		);
		$this->assertNotWPError( $again );
		$this->assertEquals( $count, wp_count_terms( array( 'hide_empty' => false ) ) );
	}

	public function test_a_refused_tag_list_leaves_the_categories_alone(): void {
		$id  = $this->draft();
		$cat = self::factory()->category->create( array( 'name' => 'Existing' ) );
		$old = self::factory()->category->create( array( 'name' => 'Old' ) );
		wp_set_post_categories( $id, array( $old ) );
		$r = Terms::set(
			array(
				'post_id'    => $id,
				'categories' => array( 'Existing' ),
				'tags'       => array( 'not-there' ),
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( array( $old ), wp_get_post_categories( $id ) );
		$this->assertNotSame( $cat, $old );
	}

	public function test_oversize_term_lists_are_refused(): void {
		$id   = $this->draft();
		$many = array_map( static fn( $n ) => 't' . $n, range( 1, Terms::MAX_NAMES + 1 ) );
		$r    = $this->run_ability(
			'set-terms',
			array(
				'post_id' => $id,
				'tags'    => $many,
			)
		);
		$this->assertWPError( $r );
		$r = Terms::set(
			array(
				'post_id'    => $id,
				'categories' => $many,
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_input', $r->get_error_code() );
	}

	public function test_set_terms_checks_the_taxonomy_assign_cap(): void {
		$id = $this->draft();
		self::factory()->tag->create( array( 'name' => 'exists' ) );
		$tax                    = get_taxonomy( 'post_tag' );
		$original               = $tax->cap->assign_terms;
		$tax->cap->assign_terms = 'assign_ai_with_me_never';
		$r                      = Terms::set(
			array(
				'post_id' => $id,
				'tags'    => array( 'exists' ),
			)
		);
		$tax->cap->assign_terms = $original;
		$this->assertWPError( $r );
		$this->assertSame( 'cannot_assign_terms', $r->get_error_code() );
		$this->assertSame( array(), wp_get_post_tags( $id ) );
	}

	public function test_publishing_is_only_the_publish_feature_and_nothing_trashes(): void {
		foreach ( array( 'schedule-post', 'trash-post', 'delete-post' ) as $n ) {
			$this->assertFalse( wp_has_ability( 'ai-with-me/' . $n ) );
		}
		$this->assertSame( 'ai-with-me-publish', wp_get_ability( 'ai-with-me/publish-post' )->get_category() );
	}
}
