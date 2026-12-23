<?php
/**
 * Write abilities: drafts only.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\FeaturedImage;
use AIWithMe\Abilities\SiteAi;
use AIWithMe\Abilities\Terms;
use AIWithMe\OAuth\RateLimit;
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

	/** #457: an app that reads a draft and sends the same words back must not change them. */
	public function test_text_read_from_a_draft_and_sent_back_is_unchanged(): void {
		$text = "Tom & Ann's shop [open late], \"5 < 6\" & more.";
		$id   = $this->run_ability(
			'create-post',
			array(
				'title'    => 'T',
				'markdown' => $text,
			)
		)['id'];
		$first = get_post( $id )->post_content;
		foreach ( array( 'once', 'twice' ) as $time ) {
			$read = $this->run_ability( 'get-post', array( 'post_id' => $id ) )['content'];
			$sent = trim( wp_strip_all_tags( $read ) );
			$this->assertStringContainsString( '&amp;', $sent, 'It comes back with codes in it.' );
			$this->assertNotWPError(
				$this->run_ability(
					'update-post',
					array(
						'post_id'  => $id,
						'markdown' => $sent,
					)
				)
			);
			$this->assertSame( $first, get_post( $id )->post_content, $time );
		}
		$this->assertSame( $text, trim( html_entity_decode( wp_strip_all_tags( $first ), ENT_QUOTES | ENT_HTML5 ) ) );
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

	// #364: a new draft's featured image and alt text, from the site's own AI key (Settings → Connectors).

	public function tear_down(): void {
		delete_option( Aiwm_Test_Ai_Provider::SETTING );
		Aiwm_Test_Ai_Provider::$mode    = 'image';
		Aiwm_Test_Ai_Provider::$prompts = array();
		Aiwm_Test_Ai_Provider::$alt     = Aiwm_Test_Ai_Provider::ALT;
		Aiwm_Test_Ai_Provider::$status  = 401;
		delete_option( Aiwm_Test_Ai_Provider_Two::SETTING );
		Aiwm_Test_Ai_Provider_Two::$mode   = 'image';
		Aiwm_Test_Ai_Provider_Two::$status = 401;
		parent::tear_down();
	}

	public function test_with_two_providers_the_first_that_makes_the_image_is_the_only_one_asked(): void {
		update_option( Aiwm_Test_Ai_Provider_Two::SETTING, 'not-a-real-key-either' );
		$r = $this->create_with_ai( true );
		$this->assertSame( substr( Aiwm_Test_Ai_Provider::ALT, 1, 123 ), $r['featured_image_alt'], 'from the first' );
		$this->assertSame( array( 'aiwm-test text', 'aiwm-test image' ), array_map( static fn( $p ) => strstr( $p, ':', true ), Aiwm_Test_Ai_Provider::$prompts ), 'the second never asked' );
	}

	public function test_a_refusing_provider_hands_over_to_the_next_connected_one(): void {
		update_option( Aiwm_Test_Ai_Provider_Two::SETTING, 'not-a-real-key-either' );
		self::ai_images_used( 0 );
		list( Aiwm_Test_Ai_Provider::$mode, Aiwm_Test_Ai_Provider::$status ) = array( 'error', 429 ); // Its image refused: quota.
		$r = $this->create_with_ai( true );
		$this->assertSame( array( 'aiwm-test' => 'AIWM Test AI', 'aiwm-test-two' => 'AIWM Test AI Two' ), SiteAi::connected(), 'both, by the id using_provider() takes, in Connectors\' order' );
		$this->assertIsInt( $r['featured_image'], 'the second made it' );
		$this->assertNull( $r['featured_image_note'] );
		$this->assertSame( 'A blue garage door, from the second provider.', $r['featured_image_alt'], 'the alt text from the same provider as the image' );
		$this->assertSame( array( 'aiwm-test text', 'aiwm-test image', 'aiwm-test-two text', 'aiwm-test-two image' ), array_map( static fn( $p ) => strstr( $p, ':', true ), Aiwm_Test_Ai_Provider::$prompts ) );
		$this->assertSame( 1, self::ai_images_counted(), 'one attempt for the draft, however many providers it tried' );

		Aiwm_Test_Ai_Provider::$prompts = array();
		Aiwm_Test_Ai_Provider::$mode    = 'text-only'; // Listed first, and it cannot make images.
		$r                              = $this->create_with_ai( true );
		$this->assertSame( 'A blue garage door, from the second provider.', $r['featured_image_alt'], 'the second made it' );
		$this->assertSame( array( 'aiwm-test-two text', 'aiwm-test-two image' ), array_map( static fn( $p ) => strstr( $p, ':', true ), Aiwm_Test_Ai_Provider::$prompts ), 'skipped, with nothing sent to it' );
		list( Aiwm_Test_Ai_Provider::$mode, Aiwm_Test_Ai_Provider::$status ) = array( 'error', 429 );
		$this->assertSame( 2, self::ai_images_counted() );

		Aiwm_Test_Ai_Provider::$prompts = array();
		list( Aiwm_Test_Ai_Provider_Two::$mode, Aiwm_Test_Ai_Provider_Two::$status ) = array( 'text-error', 404 ); // Its alt text refused: model retired.
		$r = $this->create_with_ai( true );
		$this->assertNull( $r['featured_image'] );
		$this->assertSame( 'No featured image: your AI provider couldn\'t find the model it was asked to use.', $r['featured_image_note'], 'the last provider\'s reason' );
		$this->assertSame( array( 'aiwm-test text', 'aiwm-test image', 'aiwm-test-two text' ), array_map( static fn( $p ) => strstr( $p, ':', true ), Aiwm_Test_Ai_Provider::$prompts ) );
		$this->assertSame( 3, self::ai_images_counted() );

		Aiwm_Test_Ai_Provider_Two::$mode = 'text-only'; // Cannot make images: never asked.
		Aiwm_Test_Ai_Provider::$prompts  = array();
		$this->assertSame( 'No featured image: your AI provider says this key\'s quota or rate limit is used up.', $this->create_with_ai( true )['featured_image_note'] );
		$this->assertSame( array( 'aiwm-test text', 'aiwm-test image' ), array_map( static fn( $p ) => strstr( $p, ':', true ), Aiwm_Test_Ai_Provider::$prompts ) );
	}

	public function test_alt_text_is_cut_only_between_words(): void {
		$word125 = str_repeat( 'abcd ', 24 ) . 'abcd'; // 124 characters, ending on a word.
		foreach ( array(
			'fits as it is'          => array( 'Short alt.', 'Short alt.' ),
			'125 exactly'            => array( $word125 . 'e', $word125 . 'e' ),
			'a space at 126'         => array( $word125 . 'e more', $word125 . 'e' ),
			'mid-word at 125'        => array( $word125 . 'ef more', rtrim( str_repeat( 'abcd ', 24 ) ) ),
			'a comma before the cut' => array( str_repeat( 'abcd ', 24 ) . 'abc, defghij', str_repeat( 'abcd ', 24 ) . 'abc' ),
			'multibyte'              => array( str_repeat( 'éé ', 41 ) . 'éé more', rtrim( str_repeat( 'éé ', 41 ) ) . ' éé' ),
		) as $case => list( $said, $kept ) ) {
			Aiwm_Test_Ai_Provider::$alt = $said;
			$this->assertSame( $kept, $this->create_with_ai( true )['featured_image_alt'], $case );
		}
	}

	/** Creates a draft through the ability, with the test provider's key connected in Settings → Connectors or not. */
	private function create_with_ai( bool $connected, array $input = array() ) {
		$this->assertTrue( class_exists( 'Aiwm_Test_Ai_Provider' ), 'this WordPress has core\'s AI client' );
		if ( $connected ) {
			update_option( Aiwm_Test_Ai_Provider::SETTING, 'not-a-real-key' );
		}
		return $this->run_ability(
			'create-post',
			$input + array(
				'title'    => 'Our new garage door',
				'excerpt'  => 'Why we chose a red one.',
				'markdown' => 'It is red.',
			)
		);
	}

	public function test_a_connected_ai_makes_the_drafts_featured_image_and_alt_text(): void {
		$this->assertSame( array(), SiteAi::connected(), 'no key: none connected' );
		$r = $this->create_with_ai( true );
		$this->assertSame( array( 'aiwm-test' => 'AIWM Test AI' ), SiteAi::connected(), 'a key: Connectors names the provider, by its id' );
		$this->assertNotWPError( $r );
		$this->assertSame( 'draft', get_post_status( $r['id'] ), 'still a draft' );
		$img = $r['featured_image'];
		$this->assertIsInt( $img, 'the id, as every tool gives featured_image' );
		$this->assertNull( $r['featured_image_note'] );
		$this->assertSame( $img, get_post_thumbnail_id( $r['id'] ), 'set as the featured image' );
		$this->assertSame( $r['id'], wp_get_post_parent_id( $img ), 'attached to the draft' );
		$this->assertSame( 'A red garage door at dawn, seen from the driveway, with a long alt text that runs well past the one hundred and twenty five', $r['featured_image_alt'], 'one sentence, its quotes gone, cut at the last word within 125 characters' );
		$this->assertSame( $r['featured_image_alt'], get_post_meta( $img, '_wp_attachment_image_alt', true ) );
		$this->assertSame( (string) $img, get_post_meta( $r['id'], FeaturedImage::META, true ), 'recorded, so Undo knows the image it made' );
		$this->assertCount( 2, Aiwm_Test_Ai_Provider::$prompts, 'one alt text, one image' );
		$this->assertStringContainsString( 'titled "Our new garage door". The post: Why we chose a red one. No words, letters or logos', Aiwm_Test_Ai_Provider::$prompts[1] );
		$this->assertStringEndsWith( '(landscape)', Aiwm_Test_Ai_Provider::$prompts[1] );
	}

	/** @dataProvider no_image_cases */
	public function test_without_an_image_the_draft_is_saved_and_the_reply_says_why( string $case, string $note, int $prompts ): void {
		$connected = 'no key' !== $case;
		$input     = array();
		match ( $case ) {
			'no AI support'  => add_filter( 'wp_supports_ai', '__return_false' ),
			'text only'      => Aiwm_Test_Ai_Provider::$mode = 'text-only',
			'provider error' => Aiwm_Test_Ai_Provider::$mode = 'error',
			'quota'          => list( Aiwm_Test_Ai_Provider::$mode, Aiwm_Test_Ai_Provider::$status ) = array( 'error', 429 ), // The image refused: quota exceeded.
			'no model'       => list( Aiwm_Test_Ai_Provider::$mode, Aiwm_Test_Ai_Provider::$status ) = array( 'text-error', 404 ), // The alt text refused: model retired.
			'not asked'    => $input = array( 'featured_image' => false ),
			'no uploads'     => wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) ),
			'save fails'     => add_filter( 'update_post_metadata', $no_thumb = static fn( $skip, $id, $key ) => '_thumbnail_id' === $key ? false : $skip, 10, 3 ), // Stored, then the featured image cannot be set.
			default          => null,
		};
		$before = wp_count_posts( 'attachment' )->inherit;
		$r      = $this->create_with_ai( $connected, $input );
		remove_filter( 'wp_supports_ai', '__return_false' );
		remove_filter( 'update_post_metadata', $no_thumb ?? '__return_null' );
		$this->assertSame( array(), get_children( array( 'post_parent' => $r['id'], 'post_type' => 'attachment' ) ), 'no image left behind' );
		$this->assertNotWPError( $r );
		$this->assertSame( 'draft', get_post_status( $r['id'] ), 'the draft is never lost' );
		$this->assertNull( $r['featured_image'] );
		$this->assertNull( $r['featured_image_alt'] );
		$this->assertSame( $note, $r['featured_image_note'] );
		$this->assertStringNotContainsString( 'sk-test', wp_json_encode( $r ), 'never the provider\'s own words' );
		$this->assertSame( 0, get_post_thumbnail_id( $r['id'] ) );
		$this->assertSame( '', get_post_meta( $r['id'], FeaturedImage::META, true ) );
		$this->assertSame( $before, wp_count_posts( 'attachment' )->inherit, 'no image saved' );
		$this->assertCount( $prompts, Aiwm_Test_Ai_Provider::$prompts, 'nothing sent to the AI that the reason rules out' );
	}

	public static function no_image_cases(): array {
		return array(
			'no key'         => array( 'no key', 'No featured image: no AI provider is connected in Settings → Connectors.', 0 ),
			'no AI support'  => array( 'no AI support', 'No featured image: this WordPress has no AI support.', 0 ),
			'text only'      => array( 'text only', 'No featured image: the AI provider connected in Settings → Connectors cannot make images.', 0 ),
			'provider error' => array( 'provider error', 'No featured image: the AI provider refused the request.', 2 ),
			'quota'          => array( 'quota', 'No featured image: your AI provider says this key\'s quota or rate limit is used up.', 2 ),
			'no model'       => array( 'no model', 'No featured image: your AI provider couldn\'t find the model it was asked to use.', 1 ),
			'not asked'      => array( 'not asked', 'No featured image: none was asked for.', 0 ),
			'no uploads'     => array( 'no uploads', 'No featured image: you may not add images to the Media Library.', 0 ),
			'save fails'     => array( 'save fails', 'No featured image: it could not be saved.', 2 ),
		);
	}

	/**
	 * Sets the current person's AI image count to $n in this hour's window and the next one. RateLimit reads time() and
	 * offers no clock to pin, so both windows are seeded: a test that crosses the hour reads the same count either side.
	 */
	private static function ai_images_used( int $n ): void {
		foreach ( self::ai_image_windows() as $option ) {
			update_option( $option, (string) $n, false );
		}
	}

	/** The current person's AI image count, after ai_images_used() seeded both windows: the larger of the two. */
	private static function ai_images_counted(): int {
		global $wpdb;
		return max( array_map( static fn( $o ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $o ) ), self::ai_image_windows() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** The current person's ai_image counter rows, this hour's window and the next one's. */
	private static function ai_image_windows(): array {
		list( , $window ) = RateLimit::LIMITS['ai_image'];
		$now              = ( new ReflectionMethod( RateLimit::class, 'option' ) )->invoke( null, 'ai_image', (string) get_current_user_id(), $window );
		$cut              = strrpos( $now, '_' ) + 1;
		return array( $now, substr( $now, 0, $cut ) . ( (int) substr( $now, $cut ) + $window ) );
	}

	public function test_after_this_hours_ai_images_the_next_draft_has_none_and_says_so(): void {
		list( $max ) = RateLimit::LIMITS['ai_image'];
		$this->assertSame( 10, $max );
		self::ai_images_used( $max - 1 );
		$this->create_with_ai( true, array( 'featured_image' => false ) );
		Aiwm_Test_Ai_Provider::$mode = 'text-only';
		$this->create_with_ai( true );
		Aiwm_Test_Ai_Provider::$mode = 'image';
		$this->assertSame( array(), Aiwm_Test_Ai_Provider::$prompts );
		$this->assertIsInt( $this->create_with_ai( true )['featured_image'], 'the 10th gets one: the two refused before any AI call were not counted' );
		self::ai_images_used( $max );
		$r = $this->create_with_ai( true );
		$this->assertSame( 'draft', get_post_status( $r['id'] ), 'the 11th draft is still saved' );
		$this->assertNull( $r['featured_image'] );
		$this->assertSame( 'No featured image: this hour\'s limit of 10 AI images is used up. Try again later.', $r['featured_image_note'] );
		$this->assertCount( 2, Aiwm_Test_Ai_Provider::$prompts, 'nothing sent to the AI over the limit' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertIsInt( $this->create_with_ai( true )['featured_image'], 'per person: another person still gets one' );
	}

	public function test_featured_image_must_be_true_or_false_and_nothing_is_made(): void {
		$before = wp_count_posts()->draft;
		$r      = $this->create_with_ai( true, array( 'featured_image' => 'yes' ) );
		$this->assertWPError( $r );
		$this->assertSame( $before, wp_count_posts()->draft );
		$this->assertSame( array(), Aiwm_Test_Ai_Provider::$prompts );
	}
}
