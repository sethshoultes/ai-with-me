<?php
/**
 * The publish feature (#82): the per-connection switch, the handler's own checks, the record and undo.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Media;
use AIWithMe\Abilities\Publish;
use AIWithMe\Abilities\Terms;
use AIWithMe\Abilities\Write;
use AIWithMe\Abilities\Writes;
use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Menu;
use AIWithMe\Features;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Levels;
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
		Aiwm_Test_Ai_Provider::$prompts = array();
		$this->restore_registry();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/** A grant for $user from app $app, approving $names (every shipped tool by default), with ceiling $role. */
	private function grant( int $user, ?array $names = null, string $app = 'Example App', ?string $role = null ): int {
		$client = Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
		$all    = array_column( Features::approvals( Features::listed() ), 'name' );
		return Tokens::create_grant( $client['client_id'], $user, self::approve( $names ?? $all ), $role ?? \AIWithMe\OAuth\Ceiling::highest( $user ) );
	}

	/** A grant whose May do may publish and whose person pressed Let it publish, so its publish gate is open. */
	private function switched_on( int $user, string $app = 'Example App' ): int {
		$g = $this->grant( $user, null, $app, 'author' );
		$this->assertNull( self::publish_on( $g ), 'a new grant starts closed (#288)' );
		$this->assertTrue( Connections::open_publishing( $g, $user ) );
		$this->assertNotNull( self::publish_on( $g ) );
		return $g;
	}

	/** Signs a connection in the way MCP sign-in does, or clears it. */
	private static function sign_in( ?int $grant_id, string $app = 'Example App' ): void {
		global $wpdb;
		( new ReflectionProperty( BearerAuth::class, 'connection' ) )->setValue(
			null,
			null === $grant_id ? null : array(
				'grant_id'    => $grant_id,
				'client_name' => $app,
				'client_id'   => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT client_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant_id ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the grant's own client id, as sign-in sets it.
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

	/** The page as $user, on $tab (?tab=), or the tab it opens on. */
	private function page_as( int $user, string $tab = '' ): string {
		wp_set_current_user( $user );
		$_GET['tab'] = $tab;
		ob_start();
		Menu::render();
		unset( $_GET['tab'] );
		return (string) ob_get_clean();
	}

	// The switches and serving.

	/**
	 * #288: Allow never opens publishing, whatever May do it picked. The Allow screen says publishing stays off until
	 * "Let it publish" under Your AI apps, and only that press opens it. A May do that may publish lists the tools from
	 * the start (#352); drafts only never does.
	 */
	public function test_a_new_grant_starts_with_the_publish_gate_closed_whatever_its_may_do(): void {
		$served = static fn( int $g ) => array_values( array_intersect( Features::publish_tools(), Tokens::validate_access( Tokens::issue_pair( $g, null )['access_token'] )->abilities ) );
		foreach ( array( 'drafts', 'author', 'editor', 'administrator' ) as $role ) {
			$g = $this->grant( $this->admin, null, 'Example App', $role );
			$this->assertNull( self::publish_on( $g ), $role );
			$this->assertSame( 'drafts' === $role ? array() : Features::publish_tools(), $served( $g ), $role );
		}
		// An Author grant on a fresh Allow publishes only once its person presses Let it publish.
		$g  = $this->grant( $this->author, null, 'Example App', 'author' );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$this->assertInstanceOf( WP_Error::class, Publish::publish( array( 'post_id' => $id ) ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertStringContainsString( 'aiwm_done=publishing_opened', $this->let_it_publish_as( $this->author, $g ) );
		$this->assertNotNull( self::publish_on( $g ) );
		$this->assertEqualSets( Features::publish_tools(), $served( $g ) );
		$this->as_connection( $this->author, $g );
		$this->assertNotInstanceOf( WP_Error::class, Publish::publish( array( 'post_id' => $id ) ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/** The old per-app switch is gone; an open row of yours has one way back, Stop publishing (#237), and nothing to open. */
	public function test_the_screen_shows_no_publish_control_in_the_normal_state(): void {
		$this->grant( $this->author, null, 'Example App', 'drafts' );
		$open = $this->switched_on( $this->author );
		$page = $this->page_as( $this->author );
		foreach ( array( 'aiwm_publish_on', 'aiwm_publish_off', '>Let it publish</button>', 'Connect this app again to use publishing' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $page );
		}
		$this->assertSame( 1, substr_count( $page, 'name="action" value="aiwm_close_publishing"' ), 'the open row: one Stop publishing' );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="aiwm_close_publishing"><input type="hidden" name="grant_id" value="' . $open . '">', $page, 'on that row\'s own grant' );
		$this->assertStringNotContainsString( 'value="aiwm_open_publishing"', $page, 'open: nothing to open' );
		$this->grant( $this->other, null, 'Example App', 'drafts' );
		$drafts = $this->page_as( $this->other );
		$this->assertStringContainsString( 'aiwm-publishing', $drafts, 'control: the row is shown' );
		$this->assertStringNotContainsString( 'aiwm_close_publishing', $drafts, 'a row that can\'t publish: nothing to stop' );
		$this->assertStringNotContainsString( 'aiwm_open_publishing', $drafts, 'and nothing to open' );
		$this->assertFalse( has_action( 'admin_post_aiwm_publish_off' ) );
		$this->assertFalse( has_action( 'admin_post_aiwm_publish_on' ) );
		$this->assertFalse( method_exists( Connections::class, 'set_publish' ) );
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

	public function test_publish_is_a_reserved_feature_id_and_uninstall_drops_its_table(): void {
		$this->assertContains( 'publish', Features::RESERVED_IDS );
		$this->assertStringContainsString( "'publishes'", (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function test_an_upgrade_from_3_adds_the_column_and_records_the_version_only_with_it(): void {
		global $wpdb;
		$grants = $wpdb->prefix . 'aiwm_grants';
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN publish_on', $grants ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		update_option( 'aiwm_schema_version', 3 );
		delete_transient( 'aiwm_schema_retry' );
		Schema::maybe_upgrade();
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $grants, 'publish_on' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );

		// A column that could not be added leaves the version unrecorded, so it is tried again.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN publish_on', $grants ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		update_option( 'aiwm_schema_version', 3 );
		$block = static fn( $q ) => str_contains( $q, 'publish_on' ) && str_starts_with( ltrim( $q ), 'ALTER' ) ? 'SELECT 1' : $q;
		add_filter( 'query', $block );
		Schema::install();
		remove_filter( 'query', $block );
		$this->assertSame( 3, (int) get_option( 'aiwm_schema_version' ) );
		Schema::install();
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_disconnecting_names_the_scheduled_posts_and_links_to_undo(): void {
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
		$this->assertStringContainsString( '1 post it scheduled is still set to go live. <a href="' . esc_url( Menu::url( 'more' ) . '#aiwm-publishes' ) . '">Undo them under More.</a>', $page, 'the undo list is on More (#176)' );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( 'id="aiwm-publishes"', $more );
		$this->assertStringContainsString( 'Undoing an unpublish publishes the post again', $more );
		$this->assertMatchesRegularExpression( '#<td data-label="When"><span class="aiwm-muted">[^<]+ UTC</span></td>#', $more, 'its When names the zone, as every date on the page does' );
	}

	public function test_schema_4_adds_the_table_and_the_column(): void {
		global $wpdb;
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'aiwm_grants', 'publish_on' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'aiwm_publishes' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// The tools.

	public function test_the_handler_refuses_without_a_connection_the_switch_or_the_site_wide_feature(): void {
		$id = $this->draft( $this->author );
		wp_set_current_user( $this->author );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'in-process, no connection' );
		$g = $this->grant( $this->author, null, 'Example App', 'drafts' );
		$this->as_connection( $this->author, $g );
		$closed = Publish::publish( array( 'post_id' => $id ) );
		$this->assertSame( 'publishing_off', $closed->get_error_code(), 'gate closed' );
		$this->assertStringContainsString( 'can press Let it publish on its row', $closed->get_error_message(), 'the gate: its own person, on its row (#352)' );
		self::sign_in( null );
		$this->set_role_as( $this->author, $g, 'author' );
		$this->as_connection( $this->author, $g );
		$this->switch_feature( 'publish', false );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'site-wide off' );
		$this->switch_feature( 'publish', true );
		wp_set_current_user( $this->other );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $id ) )->get_error_code(), 'a grant of another user' );

		// Demoted below Author with the gate closed: the tools are still listed (the grant's ceiling may publish), but
		// their row has no Let it publish, so the refusal says this person may not publish here (#352 follow-up).
		self::sign_in( null );
		( new \WP_User( $this->author ) )->set_role( 'contributor' );
		$this->as_connection( $this->author, $g );
		$demoted = Publish::publish( array( 'post_id' => $id ) );
		$this->assertSame( 'cannot_publish', $demoted->get_error_code(), 'demoted' );
		$this->assertSame( 'The person this app signs in as may not publish posts on this site.', $demoted->get_error_message() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( array(), self::records( $id ) );
	}

	/** Stop publishing stops the same connection's very next publish, with no record; Let it publish opens it again (#343). */
	public function test_stop_publishing_refuses_the_same_connections_very_next_publish(): void {
		$g      = $this->switched_on( $this->author );
		$first  = $this->draft( $this->author );
		$second = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError( Publish::publish( array( 'post_id' => $first ) ) );
		$this->assertSame( 'publish', get_post_status( $first ) );
		self::sign_in( null );
		$this->assertStringContainsString( 'aiwm_done=publishing_closed', $this->post_as( $this->author, 'handle_close_publishing', array( 'grant_id' => $g ), 'aiwm_close_publishing_' . $g ) );
		$this->as_connection( $this->author, $g );
		$this->assertSame( 'publishing_off', Publish::publish( array( 'post_id' => $second ) )->get_error_code(), 'the very next publish, same connection' );
		$this->assertSame( 'draft', get_post_status( $second ) );
		$this->assertSame( array(), self::records( $second ), 'a refused publish writes no record' );
		self::sign_in( null );
		$this->let_it_publish_as( $this->author, $g );
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError( Publish::publish( array( 'post_id' => $second ) ), 'opened again, it publishes' );
		$this->assertSame( 'publish', get_post_status( $second ) );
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

	// What AI apps change besides publishing (#344): one record per draft, edit, image and terms change.

	/** The rows of the writes record, oldest first. */
	private static function writes(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'aiwm_writes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** One ability run as the signed-in connection. */
	private static function ability( string $name, array $input ): mixed {
		return wp_get_ability( $name )->execute( $input );
	}

	public function test_each_ai_write_leaves_one_done_record_naming_its_app(): void {
		$g = $this->grant( $this->author, null, 'Example App', 'author' );
		$this->as_connection( $this->author, $g );
		$made = self::ability( Write::CREATE_NAME, array( 'title' => 'From the app', 'markdown' => 'Hello.' ) );
		$this->assertNotWPError( $made );
		$id = (int) $made['id'];
		$this->assertNotWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $id, 'title' => 'Changed by the app' ) ) );
		$img = self::ability( Media::NAME, array( 'data_base64' => base64_encode( (string) file_get_contents( __DIR__ . '/../fixtures/pixel.png' ) ), 'filename' => 'pixel.png' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertNotWPError( $img );
		self::factory()->term->create( array( 'taxonomy' => 'post_tag', 'name' => 'one' ) ); // An author may use a tag, not make one.
		$this->assertNotWPError( self::ability( Terms::NAME, array( 'post_id' => $id, 'tags' => array( 'one' ) ) ) );
		$rows = self::writes();
		$this->assertSame( array( 'create', 'edit', 'image', 'terms' ), array_column( $rows, 'action' ) );
		$this->assertSame( array( (string) $id, (string) $id, (string) $img['id'], (string) $id ), array_column( $rows, 'post_id' ), 'each names its post, an image its attachment' );
		$this->assertSame( array( (string) $g ), array_values( array_unique( array_column( $rows, 'grant_id' ) ) ) );
		$this->assertSame( array( 'Example App' ), array_values( array_unique( array_column( $rows, 'client_name' ) ) ) );
		$this->assertSame( array( (string) $this->author ), array_values( array_unique( array_column( $rows, 'user_id' ) ) ) );
		$this->assertNotContains( null, array_column( $rows, 'done_at' ), 'every write done' );
		$this->assertNull( $rows[0]->prior, 'a new draft has nothing before it' );
		$this->assertSame( 'From the app', get_post_field( 'post_title', (int) $rows[1]->prior ), 'an edit keeps the revision before it, which its undo restores' );
		$terms = json_decode( (string) $rows[3]->prior, true );
		$this->assertSame( array( 'before', 'after' ), array_keys( $terms ), 'a terms row keeps what was there and what the AI set, for its undo' );
		$this->assertSame( array( 'category', 'post_tag' ), array_keys( $terms['before'] ) );
		$this->assertSame( array(), $terms['before']['post_tag'], 'no tags before' );
		$this->assertSame( array( get_term_by( 'name', 'one', 'post_tag' )->term_id ), $terms['after']['post_tag'], 'the tag the AI set' );
	}

	/** The app chooses its own name, so the list escapes it (the lead on #347). */
	public function test_the_list_escapes_the_apps_own_name(): void {
		$g = $this->grant( $this->author, null, 'Example App', 'author' );
		wp_set_current_user( $this->author );
		self::sign_in( $g, '<i>Sly</i> App' );
		$id = (int) self::ability( Write::CREATE_NAME, array( 'title' => 'Plain', 'markdown' => 'x' ) )['id'];
		self::sign_in( null );
		$this->assertSame( '<i>Sly</i> App', self::writes()[0]->client_name, 'recorded as the app gave it' );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( '<td data-label="Post">Plain<span class="aiwm-muted">&lt;i&gt;Sly&lt;/i&gt; App, as ' . esc_html( get_userdata( $this->author )->display_name ) . '</span>', $more );
		$this->assertStringNotContainsString( '<i>Sly</i>', $more );
		$this->assertGreaterThan( 0, $id );
	}

	public function test_a_refused_write_and_an_in_process_one_leave_no_record(): void {
		$g    = $this->grant( $this->author, null, 'Example App', 'author' );
		$mine = $this->draft( $this->author );
		$live = $this->draft( $this->author, array( 'post_status' => 'publish' ) );
		$this->as_connection( $this->author, $g );
		$theirs = $this->draft( $this->other );
		$this->assertWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $theirs, 'title' => 'Not mine' ) ), 'another author\'s draft' );
		$this->assertWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $live, 'title' => 'Live' ) ), 'a live post' );
		$this->assertSame( array(), array_merge( wp_get_post_revisions( $theirs ), wp_get_post_revisions( $live ) ), 'a refused edit saves no revision (Fable)' );
		$this->assertWPError( self::ability( Terms::NAME, array( 'post_id' => $live, 'tags' => array( 'x' ) ) ) );
		$this->assertWPError( self::ability( Write::CREATE_NAME, array( 'title' => '', 'markdown' => 'x' ) ), 'an empty title' );
		$this->assertSame( array(), self::writes(), 'a refused write leaves no row' );
		self::sign_in( null );
		$this->assertNotWPError( Write::update( array( 'post_id' => $mine, 'title' => 'In-process' ) ) );
		$this->assertSame( array(), self::writes(), 'no connection, no app to record' );
	}

	public function test_a_record_that_cannot_be_written_refuses_the_write(): void {
		global $wpdb;
		$g = $this->grant( $this->author, null, 'Example App', 'author' );
		$this->as_connection( $this->author, $g );
		$block = static fn( $q ) => str_starts_with( $q, 'INSERT INTO' ) && str_contains( $q, 'aiwm_writes' ) ? 'SELECT nothing FROM nowhere' : $q;
		add_filter( 'query', $block );
		$quiet = $wpdb->suppress_errors( true );
		$r     = self::ability( Write::CREATE_NAME, array( 'title' => 'Unrecorded', 'markdown' => 'x' ) );
		$wpdb->suppress_errors( $quiet );
		remove_filter( 'query', $block );
		$this->assertSame( 'record_failed', $r->get_error_code() );
		$this->assertSame( 'Nothing was changed: this could not be recorded on the site.', $r->get_error_message(), 'publishing\'s own words' );
		$this->assertSame( array(), get_posts( array( 'title' => 'Unrecorded', 'post_status' => 'any' ) ), 'nothing was written' );
	}

	/** An image row names the draft it went to, with the file under it; one with no post says Media Library (the designer on #347). */
	public function test_an_image_row_names_its_post_or_the_media_library(): void {
		$g = $this->grant( $this->author, null, 'Example App', 'author' );
		$this->as_connection( $this->author, $g );
		$draft = $this->draft( $this->author, array( 'post_title' => 'The draft it went to' ) );
		$png   = base64_encode( (string) file_get_contents( __DIR__ . '/../fixtures/pixel.png' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$in    = self::ability( Media::NAME, array( 'data_base64' => $png, 'filename' => 'pixel.png', 'post_id' => $draft ) );
		$alone = self::ability( Media::NAME, array( 'data_base64' => $png, 'filename' => 'lonely.png' ) );
		$this->assertNotWPError( $in );
		$this->assertNotWPError( $alone );
		self::sign_in( null );
		$more = $this->page_as( $this->author, 'more' );
		$by   = 'Example App, as ' . esc_html( get_userdata( $this->author )->display_name );
		$this->assertStringContainsString( '<td data-label="Post">The draft it went to<span class="aiwm-muted">' . esc_html( get_the_title( $in['id'] ) ) . ' · ' . $by . '</span></td><td data-label="What">Added an image</td>', $more, 'the post first, the file under it' );
		$this->assertStringContainsString( '<td data-label="Post">' . esc_html( get_the_title( $alone['id'] ) ) . '<span class="aiwm-muted">Media Library · ' . $by . '</span></td><td data-label="What">Added an image</td>', $more, 'no post: the file, in the Media Library' );
		$this->assertSame( array( (string) $in['id'], (string) $alone['id'] ), array_column( self::writes(), 'post_id' ), 'the record keeps each image\'s own id, for its undo' );
	}

	public function test_more_lists_the_viewers_own_changes_escaped_and_the_purge_drops_old_ones(): void {
		global $wpdb;
		$g = $this->grant( $this->author, null, 'Example App', 'author' );
		$this->as_connection( $this->author, $g );
		$id = (int) self::ability( Write::CREATE_NAME, array( 'title' => 'Plain', 'markdown' => 'x' ) )['id'];
		self::sign_in( null );
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'A <b>bold</b> title' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- past kses, as a title from anywhere could be.
		clean_post_cache( $id );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( '<details id="aiwm-writes"><summary>What AI apps changed</summary><h2 id="aiwm-writes-h">Changes by AI apps (1)</h2>', $more );
		$this->assertStringContainsString( '<td data-label="Post">' . esc_html( get_the_title( $id ) ) . '<span class="aiwm-muted">Example App, as ' . esc_html( get_userdata( $this->author )->display_name ) . '</span></td><td data-label="What">Made a draft</td>', $more );
		$this->assertStringNotContainsString( '<b>bold</b>', $more );
		$this->assertStringContainsString( 'Nothing an AI app changed is listed yet.', $this->page_as( $this->other, 'more' ), 'only the viewer\'s own' );
		$this->assertStringContainsString( 'Changes by AI apps (1)', $this->page_as( $this->admin, 'more' ), 'an administrator sees every row' );
		$_GET['all'] = 'writes';
		$this->assertStringContainsString( '<details id="aiwm-writes" open>', $this->page_as( $this->author, 'more' ), 'Show all opens its fold' );
		unset( $_GET['all'] );
		$wpdb->update( $wpdb->prefix . 'aiwm_writes', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'post_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Writes::purge();
		$this->assertSame( array(), self::writes(), 'gone after 30 days' );
	}

	/** The four AI changes made in one go: a new draft, an edit to an existing one, a lone image and a tag; their rows. */
	private function four_changes(): array {
		$g = $this->grant( $this->author, null, 'Example App', 'author' );
		$this->as_connection( $this->author, $g );
		$made = (int) self::ability( Write::CREATE_NAME, array( 'title' => 'Made by the app', 'markdown' => 'x' ) )['id'];
		$old  = $this->draft( $this->author, array( 'post_title' => 'Before' ) );
		$this->assertNotWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $old, 'title' => 'After' ) ) );
		$img = (int) self::ability( Media::NAME, array( 'data_base64' => base64_encode( (string) file_get_contents( __DIR__ . '/../fixtures/pixel.png' ) ), 'filename' => 'pixel.png' ) )['id']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		self::factory()->term->create( array( 'taxonomy' => 'post_tag', 'name' => 'one' ) );
		$this->assertNotWPError( self::ability( Terms::NAME, array( 'post_id' => $old, 'tags' => array( 'one' ) ) ) );
		self::sign_in( null );
		$rows = self::writes();
		$this->assertSame( array( 'create', 'edit', 'image', 'terms' ), array_column( $rows, 'action' ) );
		$this->assertSame( 'Before', get_post_field( 'post_title', (int) $rows[1]->prior ), 'the revision before the edit, kept though WordPress keeps none of a first state' );
		return array( $made, $old, $img, array_map( static fn( $r ) => (int) $r->id, $rows ) );
	}

	/** Moves a post's last save past its row's done time: someone changed it since. */
	private static function saved_since( int $post ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $post );
	}

	public function test_each_ai_change_undoes_once_and_records_its_undo(): void {
		list( $made, $old, $img, $rows ) = $this->four_changes();
		$file = get_the_title( $img );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertSame( 4, substr_count( $more, 'value="aiwm_write_undo"' ), 'each row offers Undo' );
		$list = substr( $more, (int) strpos( $more, 'id="aiwm-writes-list"' ), (int) strpos( $more, '</table>', (int) strpos( $more, 'id="aiwm-writes-list"' ) ) - (int) strpos( $more, 'id="aiwm-writes-list"' ) );
		$this->assertStringContainsString( '<span class="aiwm-ask-text">If no post uses it, this deletes ' . esc_html( $file ) . ' from the Media Library for good.</span>', $list, 'asked before an image is deleted' );
		$this->assertStringContainsString( '<span class="aiwm-ask-text">This moves Made by the app to the trash.</span>', $list );
		$this->assertSame( 2, substr_count( $list, 'aiwm-ask-text' ), 'an edit and terms go back without asking' );
		$this->assertSame( $file, self::writes()[2]->prior, 'an image row keeps its name' );
		foreach ( $rows as $row ) {
			$this->assertTrue( Writes::undo( $row, $this->author ) );
		}
		$this->assertSame( 'trash', get_post_status( $made ), 'the new draft to the trash, never deleted' );
		$this->assertSame( 'Before', get_the_title( $old ), 'the edit back to the revision before it' );
		$this->assertNull( get_post( $img ), 'the unused image deleted' );
		$this->assertSame( array(), wp_get_object_terms( $old, 'post_tag', array( 'fields' => 'ids' ) ), 'the tags back to none' );
		$all = self::writes();
		$this->assertSame( array( 'undo', 'undo', 'undo', 'undo' ), array_column( array_slice( $all, 4 ), 'action' ), 'each undo is its own row' );
		$this->assertSame( array_map( 'strval', $rows ), array_column( array_slice( $all, 4 ), 'prior' ), 'naming the row it undid' );
		$this->assertSame( array( (string) $this->author ), array_values( array_unique( array_column( array_slice( $all, 4 ), 'user_id' ) ) ), 'and the person who undid it' );
		$this->assertNotContains( null, array_column( array_slice( $all, 0, 4 ), 'undone_at' ) );
		$this->assertSame( 'aiwm_changed', Writes::undo( $rows[0], $this->author )->get_error_code(), 'once only' );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertSame( 4, substr_count( $more, '<td data-label="">Undone</td>' ) );
		$this->assertStringContainsString( '<td data-label="What">Undid an AI change</td>', $more );
		$by = esc_html( get_userdata( $this->author )->display_name );
		$this->assertStringContainsString( '<span class="aiwm-muted">Undone by ' . $by . '</span>', $more, 'an undo row names who undid it' );
		$this->assertStringContainsString( '<td data-label="Post">' . esc_html( $file ) . '<span class="aiwm-muted">Example App, as ' . $by . '</span></td><td data-label="What">Added an image</td>', $more, 'a deleted image keeps its name on its row' );
		$this->assertStringContainsString( '<td data-label="Post">' . esc_html( $file ) . '<span class="aiwm-muted">Undone by ' . $by . '</span></td><td data-label="What">Undid an AI change</td>', $more, 'and on its undo row' );
		$this->assertStringNotContainsString( 'value="aiwm_write_undo"', $more );
	}

	public function test_an_undo_refuses_a_change_made_since_and_an_image_in_use(): void {
		list( $made, $old, $img, $rows ) = $this->four_changes();
		self::saved_since( $made );
		self::saved_since( $old );
		wp_set_object_terms( $old, 'two', 'post_tag' ); // A person's tag since.
		set_post_thumbnail( $made, $img );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertSame( 3, substr_count( $more, '<td data-label="">Changed since</td>' ) );
		$this->assertStringContainsString( '<td data-label="">In use</td>', $more, 'a featured image says so up front, from one lookup (the designer)' );
		$this->assertStringNotContainsString( 'value="aiwm_write_undo"', $more, 'no Undo that can only fail' );
		foreach ( $rows as $i => $row ) {
			$this->assertSame( 2 === $i ? 'aiwm_in_use' : 'aiwm_changed', Writes::undo( $row, $this->author )->get_error_code() );
		}
		$this->assertSame( 'This image is in use on a post; remove it there first.', Writes::undo( $rows[2], $this->author )->get_error_message() );
		$this->assertSame( array( 'draft', 'After' ), array( get_post_status( $made ), get_the_title( $old ) ), 'nothing changed' );
		$this->assertNotNull( get_post( $img ) );
		$this->assertCount( 4, self::writes(), 'a refused undo leaves no row' );
		delete_post_thumbnail( $made );
		$page = $this->draft( $this->other ); // Its own post, so $old stays changed since whatever second this runs in.
		wp_update_post( array( 'ID' => $page, 'post_content' => '<img src="' . wp_get_attachment_image_url( $img, 'thumbnail' ) . '">' ) );
		$this->assertSame( 'in-use', Writes::state( self::writes()[2], true ), 'in a post\'s content, at any size' );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringNotContainsString( 'In use', $more, 'only in content: found when Undo is pressed, not up front' );
		$this->assertStringContainsString( 'value="aiwm_write_undo"><input type="hidden" name="grant_id" value="' . $rows[2] . '">', $more, 'the image offers Undo' );
		$back = $this->post_as( $this->author, 'handle_write_undo', array( 'grant_id' => $rows[2] ), 'aiwm_write_undo_' . $rows[2] );
		$this->assertStringContainsString( 'aiwm_done=in_use', $back, 'not an error page: back on the list (the designer)' );
		$this->assertStringContainsString( 'aiwm_n=' . $img, $back );
		$this->assertStringContainsString( 'all=writes', $back, 'the list open' );
		$this->assertStringNotContainsString( '#', $back, 'no jump past the notice: it opens at the top (the designer)' );
		$this->assertNotNull( get_post( $img ), 'not deleted' );
		$_GET['aiwm_done'] = 'in_use';
		$_GET['aiwm_n']    = (string) $img;
		$this->assertStringContainsString( '<div class="notice notice-warning"><p>' . esc_html( get_the_title( $img ) ) . ' is in use on a post, so it was not deleted. Remove it there first.</p></div>', $this->page_as( $this->author, 'more' ), 'naming the image' );
		$_GET['aiwm_n'] = (string) $made;
		$this->assertStringContainsString( '<p>That image is in use on a post', $this->page_as( $this->author, 'more' ), 'an id that is no image names nothing' );
		unset( $_GET['aiwm_done'], $_GET['aiwm_n'] );
		wp_update_post( array( 'ID' => $page, 'post_content' => 'No image.' ) );
		$this->assertTrue( Writes::undo( $rows[2], $this->author ), 'unused again' );
	}

	/** #344, Fable's note on #351: More runs no "In use" scan per image row; Undo runs it once, when pressed. */
	public function test_more_runs_no_in_use_scan_and_undo_runs_it_when_pressed(): void {
		list( , , , $rows ) = $this->four_changes();
		$scans = 0;
		$count = static function ( $sql ) use ( &$scans ) {
			$scans += false !== stripos( $sql, ' REGEXP ' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertSame( 0, $scans, 'the page load scans nothing' );
		$this->assertSame( 4, substr_count( $more, 'value="aiwm_write_undo"' ), 'each row still offers Undo' );
		$this->assertTrue( Writes::undo( $rows[2], $this->author ), 'the unused image is deleted' );
		remove_filter( 'query', $count );
		$this->assertSame( 1, $scans, 'one scan, when its Undo was pressed' );
	}

	/** #364: a draft made with its featured image, by the site's own AI (the test provider in core's AI client). */
	private function draft_with_image( ?array $names = null ): array {
		update_option( Aiwm_Test_Ai_Provider::SETTING, 'not-a-real-key' );
		$this->as_connection( $this->author, $this->grant( $this->author, $names, 'Example App', 'author' ) );
		$r = self::ability( Write::CREATE_NAME, array( 'title' => 'Made with a picture', 'markdown' => 'x' ) );
		self::sign_in( null );
		delete_option( Aiwm_Test_Ai_Provider::SETTING );
		$this->assertSame( 'draft', get_post_status( $r['id'] ) );
		return array( (int) $r['id'], $r['featured_image'], (int) self::writes()[0]->id, $r['featured_image_note'] );
	}

	public function test_an_app_without_the_images_feature_gets_its_draft_with_no_image(): void {
		list( , $img, , $note ) = $this->draft_with_image( array( Write::CREATE_NAME ) );
		$this->assertNull( $img );
		$this->assertSame( 'No featured image: this app isn\'t allowed to add images.', $note );
		$this->assertSame( array(), Aiwm_Test_Ai_Provider::$prompts, 'nothing sent to the AI' );
		$this->assertStringContainsString( '<span class="aiwm-ask-text">This moves Made with a picture to the trash.</span>', $this->page_as( $this->author, 'more' ), 'no image: Undo asks as before' );
		list( , $img ) =$this->draft_with_image( array( Write::CREATE_NAME, Media::NAME ) );
		$this->assertIsInt( $img, 'with Images approved, it gets one' );
	}

	public function test_undo_of_a_draft_deletes_the_featured_image_made_for_it(): void {
		list( $made, $img, $row ) = $this->draft_with_image();
		$this->assertStringContainsString( '<span class="aiwm-ask-text">This moves Made with a picture to the trash, with the featured image made for it.</span>', $this->page_as( $this->author, 'more' ), 'Undo asks first, naming the image too' );
		$this->assertSame( array( 'create', 'undo', 'undo' ), array( self::writes()[0]->action, Writes::state( self::writes()[0] ), Writes::state( self::writes()[0], true ) ), 'one row; setting its image did not make the draft read as changed' );
		$this->assertTrue( Writes::undo( $row, $this->author ) );
		$this->assertSame( 'trash', get_post_status( $made ) );
		$this->assertNull( get_post( $img ), 'the image made for it is deleted too' );
	}

	public function test_undo_of_a_draft_leaves_its_image_when_another_post_uses_it(): void {
		list( $made, $img, $row ) = $this->draft_with_image();
		set_post_thumbnail( $this->draft( $this->author ), $img );
		$this->assertTrue( Writes::undo( $row, $this->author ), 'the draft\'s undo still goes ahead' );
		$this->assertSame( 'trash', get_post_status( $made ) );
		$this->assertNotNull( get_post( $img ), 'the image another post uses is kept' );
	}

	/**
	 * #344's last box: a person's save in the very second the row was marked done reads as changed, where the time, to
	 * the second, cannot tell; with no save since, a draft and an edit still read as unchanged.
	 */
	public function test_a_save_in_the_rows_own_second_reads_changed_and_no_save_reads_unchanged(): void {
		global $wpdb;
		list( $made, $old, , $rows ) = $this->four_changes();
		$same = static function ( int $row, int $post ) use ( $wpdb ): void { // The row done in the post's last-saved second.
			$wpdb->update( $wpdb->prefix . 'aiwm_writes', array( 'done_at' => get_post_field( 'post_modified_gmt', $post ) ), array( 'id' => $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		$state = static fn( int $i ) => Writes::state( self::writes()[ $i ] );
		$same( $rows[0], $made );
		$same( $rows[1], $old );
		$this->assertSame( array( 'undo', 'undo' ), array( $state( 0 ), $state( 1 ) ), 'no save since: unchanged' );
		foreach ( array( array( $made, $rows[0] ), array( $old, $rows[1] ) ) as $pair ) {
			$done = (string) self::writes()[ array_search( $pair[1], $rows, true ) ]->done_at;
			wp_update_post( array( 'ID' => $pair[0], 'post_title' => 'A person\'s own words' ) );
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $done ), array( 'ID' => $pair[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the same second as the row.
			clean_post_cache( $pair[0] );
		}
		$this->assertSame( array( 'changed', 'changed' ), array( $state( 0 ), $state( 1 ) ), 'a save in the row\'s own second: changed' );
		$this->assertWPError( Writes::undo( $rows[1], $this->author ), 'and Undo refuses it' );
		$this->assertSame( 'A person\'s own words', get_post_field( 'post_title', $old ), 'the person\'s save stays (raw: the title filter curls the apostrophe)' );
	}

	/**
	 * #361's review edge: an AI edit that changes no text writes no revision, so a person's
	 * save in the row's own second must still read changed. Undo needs the newest saved revision the row stored.
	 */
	public function test_after_an_ai_edit_of_no_text_a_same_second_save_reads_changed_and_keeps_the_words(): void {
		global $wpdb;
		$g   = $this->grant( $this->author, null, 'Example App', 'author' );
		$old = $this->draft( $this->author, array( 'post_title' => 'Before' ) );
		$rev = wp_save_post_revision( $old ); // It has a saved version already.
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $old, 'title' => 'Before' ) ), 'the same title again: no revision' );
		self::sign_in( null );
		$row = self::writes()[0];
		$this->assertSame( (string) $rev, $row->newest_rev, 'the newest saved revision at the AI\'s change' );
		wp_update_post( array( 'ID' => $old, 'post_title' => 'A person\'s own words' ) );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $row->done_at ), array( 'ID' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the row's own second.
		clean_post_cache( $old );
		$this->assertSame( 'changed', Writes::state( $row ) );
		$this->assertWPError( Writes::undo( (int) $row->id, $this->author ), 'Undo refuses it' );
		$this->assertSame( 'A person\'s own words', get_post_field( 'post_title', $old ), 'the person\'s words stay' );
	}

	/**
	 * #361: under a revision cap a person's save adds one revision and WordPress deletes the oldest, so a
	 * count stays the same. The newest revision still moves, so a same-second save reads changed and Undo refuses.
	 */
	public function test_under_a_revision_cap_a_same_second_save_reads_changed(): void {
		global $wpdb;
		$keep = static fn(): int => 3;
		add_filter( 'wp_revisions_to_keep', $keep );
		$g   = $this->grant( $this->author, null, 'Example App', 'author' );
		$old = $this->draft( $this->author, array( 'post_title' => 'One' ) );
		wp_save_post_revision( $old );
		wp_update_post( array( 'ID' => $old, 'post_title' => 'Two' ) );
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $old, 'title' => 'The AI\'s' ) ) );
		self::sign_in( null );
		$row = self::writes()[0];
		$this->assertCount( 3, wp_get_post_revisions( $old ), 'at the cap' );
		wp_update_post( array( 'ID' => $old, 'post_title' => 'A person\'s own words' ) );
		$this->assertCount( 3, wp_get_post_revisions( $old ), 'still at the cap (the oldest went, the edit\'s restore point stays): a count cannot tell' );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $row->done_at ), array( 'ID' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the row's own second.
		clean_post_cache( $old );
		$this->assertSame( 'changed', Writes::state( $row ) );
		$this->assertWPError( Writes::undo( (int) $row->id, $this->author ), 'Undo refuses it' );
		$this->assertSame( 'A person\'s own words', get_post_field( 'post_title', $old ), 'the person\'s words stay' );
		remove_filter( 'wp_revisions_to_keep', $keep );
	}

	/** The newest saved revision is stored for a draft's and an edit's row only, and a row without it offers no Undo (no backfill). */
	public function test_the_newest_revision_is_stored_for_drafts_and_edits_and_a_row_without_it_has_no_undo(): void {
		global $wpdb;
		list( , , , $rows ) = $this->four_changes();
		$edit = (string) array_key_first( wp_get_post_revisions( (int) self::writes()[1]->post_id ) );
		$this->assertNotSame( '', $edit, 'the edit saved a revision' );
		$this->assertSame( array( '0', $edit, null, null ), array_column( self::writes(), 'newest_rev' ), 'a new draft none; an edit its own revision; images and terms none stored' );
		$wpdb->update( $wpdb->prefix . 'aiwm_writes', array( 'newest_rev' => null ), array( 'id' => $rows[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a row from before the column.
		$this->assertSame( '', Writes::state( self::writes()[1] ), 'no count, no Undo' );
		$this->assertWPError( Writes::undo( $rows[1], $this->author ) );
	}

	/** An edit's undo restores the saved version before it, never an autosave newer than that (Fable). */
	public function test_an_edits_undo_never_restores_an_autosave(): void {
		$g   = $this->grant( $this->author, null, 'Example App', 'author' );
		$old = $this->draft( $this->author, array( 'post_title' => 'Saved' ) );
		wp_save_post_revision( $old ); // Its saved version has a revision already.
		_wp_put_post_revision( array_merge( get_post( $old, ARRAY_A ), array( 'post_title' => 'Typed, never saved' ) ), true ); // Then an autosave.
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $old, 'title' => 'By the app' ) ) );
		self::sign_in( null );
		$row = self::writes()[0];
		$this->assertFalse( wp_is_post_autosave( (int) $row->prior ), 'the prior is never the autosave' );
		$this->assertTrue( Writes::undo( (int) $row->id, $this->author ) );
		$this->assertSame( 'Saved', get_the_title( $old ) );
	}

	/** With revisions pruned to one, the edit's own save deletes the one before it, so no Undo is offered (Fable). */
	public function test_an_edit_whose_revision_is_gone_offers_no_undo(): void {
		add_filter( 'wp_revisions_to_keep', static fn() => 1 );
		$g   = $this->grant( $this->author, null, 'Example App', 'author' );
		$old = $this->draft( $this->author, array( 'post_title' => 'Before' ) );
		$this->as_connection( $this->author, $g );
		$this->assertNotWPError( self::ability( Write::UPDATE_NAME, array( 'post_id' => $old, 'title' => 'After' ) ) );
		self::sign_in( null );
		$row = self::writes()[0];
		$this->assertNull( get_post( (int) $row->prior ), 'pruned' );
		$this->assertSame( '', Writes::state( $row ) );
		$this->assertStringNotContainsString( 'value="aiwm_write_undo"', $this->page_as( $this->author, 'more' ) );
		$this->assertWPError( Writes::undo( (int) $row->id, $this->author ) );
		$this->assertSame( 'After', get_the_title( $old ) );
	}

	/** A case study's cover is stored as "poster":61, with no file name beside it: Undo must not delete it while it shows. */
	public function test_undo_keeps_an_image_that_is_a_case_studys_cover(): void {
		list( , , $img, $rows ) = $this->four_changes();
		$cover = static fn( int $id ) => '<!-- wp:ai-with-me-case-studies/video-case-study {"video":{"url":"https://www.youtube.com/watch?v=AbCdEfGhIjK"},"poster":' . $id . ',"location":"Sandy"} /-->';
		$post  = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => $cover( (int) ( $img . '1' ) ) ) );
		$this->assertSame( 'undo', Writes::state( self::writes()[2], true ), 'an id that only starts the same is another image' );
		wp_update_post( array( 'ID' => $post, 'post_content' => $cover( $img ) ) );
		$this->assertSame( 'aiwm_in_use', Writes::undo( $rows[2], $this->author )->get_error_code() );
		$this->assertFileExists( get_attached_file( $img ) );
	}

	/** "In use" sees any size's file, a gallery, a custom field and the site icon, and says in use when it can't tell (Fable). */
	public function test_in_use_sees_every_size_gallery_meta_and_option_and_fails_closed(): void {
		list( , , $img, $rows ) = $this->four_changes();
		$meta = wp_get_attachment_metadata( $img );
		$dir  = dirname( $meta['file'] );
		wp_update_attachment_metadata( $img, array_merge( $meta, array( 'file' => $dir . '/pixel-scaled.png', 'original_image' => 'pixel.png', 'sizes' => array( 'large' => array( 'file' => 'pixel-1024x683.png' ) ) ) ) );
		$page  = $this->draft( $this->other );
		$state = fn() => Writes::state( self::writes()[2], true ); // As Undo looks.
		$this->assertSame( 'undo', $state(), 'nothing uses it yet' );
		$uses = array(
			'a scaled size in content' => array( 'post_content', '<img src="/wp-content/uploads/' . $dir . '/pixel-1024x683.png">' ),
			'a gallery shortcode'      => array( 'post_content', '[gallery ids="7,' . $img . ',9"]' ),
			'a gallery block'          => array( 'post_content', '<!-- wp:gallery {"ids":[' . $img . ']} /-->' ),
		);
		foreach ( $uses as $why => $use ) {
			wp_update_post( array( 'ID' => $page, $use[0] => $use[1] ) );
			$this->assertSame( 'in-use', $state(), $why );
			wp_update_post( array( 'ID' => $page, 'post_content' => 'Nothing here.' ) );
		}
		$this->assertSame( 'undo', $state() );
		update_post_meta( $page, 'hero_image', (string) $img );
		$this->assertSame( 'in-use', $state(), 'a custom field' );
		delete_post_meta( $page, 'hero_image' );
		update_option( 'site_icon', $img );
		$this->assertSame( 'in-use', $state(), 'the site icon' );
		delete_option( 'site_icon' );
		update_option( 'site_logo', $img );
		$this->assertSame( 'in-use', $state(), 'a block theme\'s site logo (Fable)' );
		delete_option( 'site_logo' );
		delete_post_meta( $img, '_wp_attachment_metadata' );
		$this->assertSame( 'in-use', $state(), 'no metadata: it cannot tell, so in use' );
		$this->assertWPError( Writes::undo( $rows[2], $this->author ) );
		$this->assertNotNull( get_post( $img ) );
	}

	public function test_a_write_undo_needs_its_nonce_and_its_own_person_or_an_administrator(): void {
		list( $made, , , $rows ) = $this->four_changes();
		$this->assertSame( 'aiwm_changed', Writes::undo( $rows[0], $this->other )->get_error_code(), 'another author does not see it' );
		get_userdata( $this->author )->set_role( 'subscriber' ); // Its own person, who has since lost delete_post (Fable).
		$this->assertSame( 'aiwm_changed', Writes::undo( $rows[0], $this->author )->get_error_code(), 'no longer able to delete it' );
		$this->assertSame( 'draft', get_post_status( $made ) );
		get_userdata( $this->author )->set_role( 'author' );
		$this->assertStringContainsString( 'Nothing an AI app changed is listed yet.', $this->page_as( $this->other, 'more' ) );
		try {
			$this->post_as( $this->author, 'handle_write_undo', array( 'grant_id' => $rows[0] ) );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'draft', get_post_status( $made ) );
		}
		$back = $this->post_as( $this->admin, 'handle_write_undo', array( 'grant_id' => $rows[0] ), 'aiwm_write_undo_' . $rows[0] );
		$this->assertStringContainsString( 'aiwm_done=undone', $back );
		$this->assertStringContainsString( 'all=writes', $back, 'back on the list, shown in full' );
		$this->assertStringEndsWith( '#aiwm-writes-list', $back, 'at the row now Undone' );
		$this->assertSame( 'trash', get_post_status( $made ), 'an administrator may undo anyone\'s' );
		$all = self::writes();
		$this->assertSame( (string) $this->admin, end( $all )->user_id, 'its undo row names who undid it' );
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
		$page = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( 'Published by AI apps', $page );
		$this->assertStringContainsString( '&lt;b&gt;Evil&lt;/b&gt; App', $page );
		$this->assertStringNotContainsString( '<b>Evil</b>', $page );
		// #325, the designer's read: the post leads its row, with the app and the person it acts as in a muted line under it.
		$this->assertStringContainsString( '<td data-label="Post">' . esc_html( get_the_title( $p1 ) ) . '<span class="aiwm-muted">&lt;b&gt;Evil&lt;/b&gt; App, as ' . esc_html( get_userdata( $this->author )->display_name ) . '</span></td>', $page );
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
		$this->assertStringContainsString( '(not confirmed)', $this->page_as( $this->author, 'more' ) );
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
		// #335: its row says so, as the settings list does, and offers no Undo that can only fail.
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( '<td data-label="">Changed since</td>', $more );
		$this->assertStringNotContainsString( 'value="aiwm_publish_undo"', $more, 'the earlier row is Undone, this one changed since' );
		$this->assertStringContainsString( '<td data-label="">Undone</td>', $more );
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
		$this->assertStringContainsString( 'name="grant_id" value="' . $row . '"', $this->page_as( $this->author, 'more' ), 'went live at its time: unchanged, so its row still offers Undo (#335)' );
		$this->assertTrue( Publish::undo( $row, $this->author ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	/** A schedule that went live at another time than the one the app set has changed since: no Undo. (#338) */
	public function test_a_schedule_that_went_live_at_another_time_has_changed_since(): void {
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
		$now = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $now ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live, but not at the app's time.
		clean_post_cache( $id );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertNotSame( $at, get_post( $id )->post_date_gmt );
		$row  = (int) self::records( $id )[0]->id;
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( '<td data-label="">Changed since</td>', $more );
		$this->assertStringNotContainsString( 'name="grant_id" value="' . $row . '"', $more, 'no Undo that can only fail' );
		$this->assertSame( 'aiwm_changed', Publish::undo( $row, $this->author )->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $id ), 'left as it is' );
	}

	/** The post title leads its row, escaped: a title can carry markup. (#338) */
	public function test_a_rows_post_title_is_escaped(): void {
		global $wpdb;
		$g  = $this->switched_on( $this->author );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		Publish::publish( array( 'post_id' => $id ) );
		self::sign_in( null );
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'A <b>bold</b> <script>x()</script> title' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- past kses, as a title from anywhere could be.
		clean_post_cache( $id );
		$more = $this->page_as( $this->author, 'more' );
		$this->assertStringContainsString( '<td data-label="Post">' . esc_html( get_the_title( $id ) ) . '<span class="aiwm-muted">', $more );
		$this->assertStringContainsString( 'A &lt;b&gt;bold&lt;/b&gt; &lt;script&gt;x()&lt;/script&gt; title', $more );
		$this->assertStringNotContainsString( '<b>bold</b>', $more );
		$this->assertStringNotContainsString( '<script>x()</script>', $more );
	}

	public function test_a_disconnected_apps_records_still_show_its_name(): void {
		$g  = $this->switched_on( $this->author, 'Gone App' );
		$id = $this->draft( $this->author );
		$this->as_connection( $this->author, $g );
		Publish::publish( array( 'post_id' => $id ) );
		self::sign_in( null );
		Tokens::revoke_grant( $g );
		$this->assertStringContainsString( 'Gone App', $this->page_as( $this->author, 'more' ) );
	}

	// The role ceiling (#107): "May do" per app, and how it meets the publish switch.

	private static function role_of( int $grant ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT role FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant ) );
	}

	/** Posts the "May do" form as $user; returns where it redirected, or the wp_die message. */
	private function set_role_as( int $user, int $grant, mixed $role, bool $nonce = true ): string {
		$post = array( 'grant_id' => $grant );
		if ( null !== $role ) {
			$post['role'] = $role;
		}
		try {
			return $this->post_as( $user, 'handle_role', $post, $nonce ? 'aiwm_role_' . $grant : null );
		} catch ( WPDieException $e ) {
			return 'died: ' . $e->getMessage();
		}
	}

	public function test_may_do_is_set_by_the_owner_and_never_above_their_own_role(): void {
		$g = $this->grant( $this->author );
		$this->assertStringContainsString( 'aiwm_done=role', $this->set_role_as( $this->author, $g, 'drafts' ) );
		$this->assertSame( 'drafts', self::role_of( $g ) );
		$this->assertStringContainsString( 'aiwm_done=role', $this->set_role_as( $this->author, $g, 'author' ) );
		$this->assertSame( 'author', self::role_of( $g ) );
		foreach ( array( 'editor', 'administrator', 'superuser', 'Author', '', null, array( 'drafts' ) ) as $bad ) {
			$this->assertStringStartsWith( 'died: ', $this->set_role_as( $this->author, $g, $bad ), (string) wp_json_encode( $bad ) );
			$this->assertSame( 'author', self::role_of( $g ), 'nothing stored' );
		}
	}

	public function test_an_administrator_may_set_anyones_may_do_but_not_above_its_owner(): void {
		$g = $this->grant( $this->author );
		$this->assertStringStartsWith( 'died: ', $this->set_role_as( $this->admin, $g, 'editor' ) );
		$this->assertSame( 'author', self::role_of( $g ) );
		$this->assertStringContainsString( 'aiwm_done=role', $this->set_role_as( $this->admin, $g, 'drafts' ) );
		$this->assertSame( 'drafts', self::role_of( $g ) );
		// Another person who is not an administrator cannot touch it, and an admin's own grant may be anything.
		$this->assertStringStartsWith( 'died: ', $this->set_role_as( $this->other, $g, 'author' ) );
		$this->assertSame( 'drafts', self::role_of( $g ) );
		$mine = $this->grant( $this->admin, null, 'Example App', 'drafts' );
		$this->assertStringContainsString( 'aiwm_done=role', $this->set_role_as( $this->admin, $mine, 'administrator' ) );
		$this->assertSame( 'administrator', self::role_of( $mine ) );
	}

	public function test_may_do_needs_its_nonce_and_holds_from_the_next_request(): void {
		$g = $this->grant( $this->author );
		$this->assertStringStartsWith( 'died: ', $this->set_role_as( $this->author, $g, 'drafts', false ) );
		$this->assertSame( 'author', self::role_of( $g ) );
		$token = Tokens::issue_pair( $g, null )['access_token'];
		$this->assertSame( 'author', Tokens::validate_access( $token, false )->role );
		$this->set_role_as( $this->author, $g, 'drafts' );
		$this->assertSame( 'drafts', Tokens::validate_access( $token, false )->role, 'the same token, read again' );
	}

	/** #288: raising May do out of Drafts only never opens the gate, even by its own person; lowering it closes it. */
	public function test_may_do_never_opens_the_publish_gate_and_closes_it_in_the_same_save(): void {
		$g     = $this->grant( $this->author, null, 'Example App', 'drafts' );
		$token = Tokens::issue_pair( $g, null )['access_token'];
		$this->assertNull( self::publish_on( $g ) );
		$this->set_role_as( $this->author, $g, 'author' );
		$this->assertSame( 'author', self::role_of( $g ) );
		$this->assertNull( self::publish_on( $g ), 'a raise is not Let it publish' );
		$this->assertContains( Publish::PUBLISH_NAME, Tokens::validate_access( $token, false )->abilities, 'listed, refused at call time (#352)' );
		$this->assertStringContainsString( 'aiwm_done=publishing_opened', $this->let_it_publish_as( $this->author, $g ) );
		$this->assertContains( Publish::PUBLISH_NAME, Tokens::validate_access( $token, false )->abilities );
		$this->set_role_as( $this->author, $g, 'drafts' );
		$this->assertNull( self::publish_on( $g ) );
		$this->assertNotContains( Publish::PUBLISH_NAME, Tokens::validate_access( $token, false )->abilities );
	}

	public function test_an_administrator_raising_someone_elses_may_do_never_opens_their_gate(): void {
		$g = $this->grant( $this->author, null, 'Example App', 'drafts' );
		$this->assertStringContainsString( 'aiwm_done=role', $this->set_role_as( $this->admin, $g, 'author' ) );
		$this->assertSame( 'author', self::role_of( $g ) );
		$this->assertNull( self::publish_on( $g ), 'only the person opens it' );
		// An administrator lowering it still closes it. Another app, so it is its own row.
		$open = $this->switched_on( $this->author, 'Other App' );
		$this->set_role_as( $this->admin, $open, 'drafts' );
		$this->assertNull( self::publish_on( $open ) );
		// The person's own save between publishing roles does not open it either: Let it publish does.
		$this->set_role_as( $this->author, $g, 'author' );
		$this->assertNull( self::publish_on( $g ) );
	}

	// A gate opens only on "Let it publish" (#109 re-review; since #288, never on a raise into publishing).

	private function let_it_publish_as( int $user, int $grant, bool $nonce = true ): string {
		try {
			return $this->post_as( $user, 'handle_open_publishing', array( 'grant_id' => $grant ), $nonce ? 'aiwm_open_publishing_' . $grant : null );
		} catch ( WPDieException $e ) {
			return 'died: ' . $e->getMessage();
		}
	}

	private function closed( int $user, string $role ): int {
		$g = $this->grant( $user, null, 'Example App', $role );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_on = NULL WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $g;
	}

	public function test_a_save_between_publishing_roles_never_moves_the_gate(): void {
		$closed = $this->closed( $this->admin, 'administrator' );
		$this->set_role_as( $this->admin, $closed, 'editor' );
		$this->assertSame( 'editor', self::role_of( $closed ) );
		$this->assertNull( self::publish_on( $closed ), 'a lowering never starts publishing' );
		$this->set_role_as( $this->admin, $closed, 'administrator' );
		$this->assertNull( self::publish_on( $closed ), 'nor a raise between publishing roles' );

		$open = $this->switched_on( $this->admin );
		$this->set_role_as( $this->admin, $open, 'editor' );
		$this->assertNotNull( self::publish_on( $open ), 'an open gate stays open' );

		$drafts = $this->grant( $this->author, null, 'Example App', 'drafts' );
		$this->set_role_as( $this->author, $drafts, 'author' );
		$this->assertNull( self::publish_on( $drafts ), 'the owner raising out of drafts does not open it either (#288)' );
	}

	/**
	 * Every row says where publishing stands (#153): closed with Let it publish for its own person, closed with who can
	 * open it for anyone else, open, or why it cannot. Publishing switched off site-wide shows no line at all.
	 */
	public function test_every_row_says_where_publishing_stands_and_only_its_person_gets_let_it_publish(): void {
		$g    = $this->closed( $this->author, 'author' );
		$mine = $this->page_as( $this->author );
		$this->assertStringContainsString( '<span class="description aiwm-publishing">Publishing is off. <details class="aiwm-ask"><summary class="aiwm-text-button">Let it publish</summary><span class="aiwm-ask-text">It can then publish and schedule its own posts under your name, when you ask it to. Each post it publishes is listed under More, with Undo.</span>', $mine, 'asked on the page (#237)' );
		$this->assertStringContainsString( 'value="aiwm_open_publishing"', $mine );
		$this->assertMatchesRegularExpression( '#value="aiwm_open_publishing"(?:(?!</details>|<details).)*?<a class="aiwm-cancel" href="[^"]*app=[a-z]+[^"]*">Cancel</a></details>#s', $mine, 'Let it publish ends in Cancel back to its pill (#323)' );
		$theirs = $this->page_as( $this->admin );
		$this->assertStringContainsString( '<span class="description aiwm-publishing">Publishing is off. Only ' . esc_html( get_userdata( $this->author )->display_name ) . ' can let it publish.</span>', $theirs, 'someone else\'s app says who can (#208)' );
		$this->assertStringNotContainsString( 'value="aiwm_open_publishing"', $theirs );

		$this->let_it_publish_as( $this->author, $g );
		$open = $this->page_as( $this->author );
		$this->assertStringContainsString( '<span class="description aiwm-publishing">Can publish. <details class="aiwm-ask"><summary class="aiwm-text-button">Stop publishing</summary><span class="aiwm-ask-text">It goes back to leaving drafts. Posts it already published or scheduled stay as they are; undo them under More.</span>', $open, 'open: a way back, asked on the page (#237)' );
		$this->assertStringNotContainsString( 'value="aiwm_open_publishing"', $open, 'open: nothing to open' );
		$this->assertMatchesRegularExpression( '#value="aiwm_close_publishing"(?:(?!</details>|<details).)*?<a class="aiwm-cancel" href="[^"]*app=[a-z]+[^"]*">Cancel</a></details>#s', $open, 'Stop publishing ends in Cancel back to its pill (#323)' );
		// Stop publishing: its own person, or an administrator who sees the row; nobody else (#237).
		$stop = function ( int $user ) use ( $g ): string {
			try {
				return $this->post_as( $user, 'handle_close_publishing', array( 'grant_id' => $g ), 'aiwm_close_publishing_' . $g );
			} catch ( WPDieException $e ) {
				return 'died: ' . $e->getMessage();
			}
		};
		$this->assertStringContainsString( 'aiwm_done=publishing_closed', $stop( $this->author ) );
		$this->assertNull( self::publish_on( $g ), 'its own person closed it' );
		$this->assertStringContainsString( 'value="aiwm_open_publishing"', $this->page_as( $this->author ), 'closed: Let it publish again' );
		$this->let_it_publish_as( $this->author, $g );
		$this->assertStringNotContainsString( 'aiwm_done=publishing_closed', $stop( $this->other ), 'someone else who is not an administrator' );
		$this->assertNotNull( self::publish_on( $g ), 'still open' );
		$this->assertStringContainsString( 'value="aiwm_close_publishing"', $this->page_as( $this->admin ), 'an administrator sees Stop on another\'s row' );
		$this->assertStringContainsString( 'aiwm_done=publishing_closed', $stop( $this->admin ) );
		$this->assertNull( self::publish_on( $g ), 'an administrator closed it' );
		$this->let_it_publish_as( $this->author, $g );
		$this->set_role_as( $this->author, $g, 'drafts' );
		$this->assertStringContainsString( '<span class="description aiwm-publishing">Publishing is off.</span>', $this->page_as( $this->author ) );

		$this->closed( $this->other, 'author' );
		$this->switch_feature( 'publish', false );
		$this->assertStringNotContainsString( 'aiwm-publishing', $this->page_as( $this->other ) );
	}

	/**
	 * #153: a row explains itself. Someone else's row says how to have the app act as you, an option above its person's
	 * role says so, and a row without memory says why it has no Can see. Each only where it applies.
	 */
	public function test_a_row_says_why_it_differs_and_only_where_it_applies(): void {
		$this->grant( $this->author, null, 'Example App', 'author' );
		$name  = esc_html( get_userdata( $this->author )->display_name );
		$hint  = 'To have an app act as you, connect it again while signed in as yourself.';
		$admin = $this->page_as( $this->admin );
		$this->assertStringContainsString( '<p class="aiwm-muted">Acts as ' . $name . ' (' . esc_html( get_userdata( $this->author )->user_login ) . ', Author)</p>', $admin, 'someone else\'s row: the name and that account\'s role (#188)' );
		$this->assertSame( 1, substr_count( $admin, $hint ), 'the reconnect hint is said once, behind the Your AI apps disclosure, not per row (#175 designer)' );
		$this->assertStringNotContainsString( 'greyed out because', $admin, 'the greyed-role reason is said once, behind the Your AI apps disclosure, not per row (#175 designer)' );
		$this->assertSame( 1, substr_count( $admin, 'A greyed role under May do is above what the app&#039;s person can do.' ) );
		$this->assertStringContainsString( '<option value="editor" disabled=\'disabled\'>Editor</option>', $admin, 'the role above its person is still greyed' );
		$this->assertStringContainsString( '<option value="author" selected=\'selected\'>Author</option>', $admin, 'an allowed option is plain' );

		$no_memory = 'Can&#039;t use notes: it wasn&#039;t given memory when it connected. Connect it again to add it.';
		$this->assertStringNotContainsString( $no_memory, $this->page_as( $this->author ), 'memory off: nothing to explain' );
		$this->memory_feature();
		$this->assertStringContainsString( $no_memory, $this->page_as( $this->author ), 'a grant from before memory' );
		$this->memory_grant( $this->author );
		$this->assertSame( 1, substr_count( $this->page_as( $this->author ), $no_memory ), 'the new grant has Can see, not the line' );
	}

	/** Let it publish needs a person who may publish: a contributor on an Author ceiling is refused, an author is not. */
	public function test_let_it_publish_needs_a_person_who_may_publish_posts(): void {
		global $wpdb;
		$c = $this->closed( $this->contributor, 'drafts' );
		// As the upgrade leaves a row: a ceiling above what its person may do.
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'role' => 'author' ), array( 'id' => $c ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'aiwm_forbidden', Connections::open_publishing( $c, $this->contributor )->get_error_code() );
		$this->assertNull( self::publish_on( $c ) );
		$this->assertStringNotContainsString( '>Let it publish</button>', $this->page_as( $this->contributor ), 'not offered either' );
		$a = $this->closed( $this->author, 'author' );
		$this->assertStringContainsString( '>Let it publish</button>', $this->page_as( $this->author ) );
		$this->assertTrue( Connections::open_publishing( $a, $this->author ) );
		$this->assertNotNull( self::publish_on( $a ) );
	}

	public function test_let_it_publish_is_refused_for_an_admin_without_a_nonce_under_drafts_or_with_publishing_off(): void {
		$g = $this->closed( $this->author, 'author' );
		$this->assertStringStartsWith( 'died: ', $this->let_it_publish_as( $this->admin, $g ), 'someone else\'s grant' );
		$this->assertStringStartsWith( 'died: ', $this->let_it_publish_as( $this->author, $g, false ), 'no nonce' );
		$d = $this->grant( $this->author, null, 'Drafts App', 'drafts' ); // Its own row: in $g's row it would share $g's Author.
		$this->assertStringStartsWith( 'died: ', $this->let_it_publish_as( $this->author, $d ), 'drafts' );
		$this->switch_feature( 'publish', false );
		$this->assertStringStartsWith( 'died: ', $this->let_it_publish_as( $this->author, $g ), 'publishing off' );
		$this->assertNull( self::publish_on( $g ) );
		$this->assertNull( self::publish_on( $d ) );
		// The other direction: its own person, with the nonce, while it may publish.
		$this->switch_feature( 'publish', true );
		$this->assertStringContainsString( 'aiwm_done=publishing_opened', $this->let_it_publish_as( $this->author, $g ) );
		$this->assertNotNull( self::publish_on( $g ) );
	}

	public function test_the_may_do_select_shows_the_role_and_disables_those_above_the_owner(): void {
		$g    = $this->grant( $this->author, null, 'Example App', 'author' );
		$page = $this->page_as( $this->admin );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="aiwm_role"><input type="hidden" name="grant_id" value="' . $g . '">', $page );
		$this->assertStringContainsString( '<option value="drafts">Drafts only</option>', $page );
		$this->assertStringContainsString( "<option value=\"author\" selected='selected'>Author</option>", $page );
		$this->assertStringContainsString( "<option value=\"editor\" disabled='disabled'>Editor</option>", $page );
		$this->assertStringContainsString( "<option value=\"administrator\" disabled='disabled'>Administrator</option>", $page );
		$this->assertSame( Connections::row_controls( Connections::rows( $this->author )[0] ), Connections::row_controls( Connections::rows( $this->admin )[0] ) );
	}

	public function test_an_upgrade_from_4_gives_existing_connections_administrator_and_records_5_only_after(): void {
		global $wpdb;
		$grants = $wpdb->prefix . 'aiwm_grants';
		$g      = $this->grant( $this->author, null, 'Example App', 'drafts' ); // Its publish gate closed, as a switch left off.
		$on     = $this->switched_on( $this->other );
		// Let it publish pressed after Allow: the upgrade to 9 closes only a gate opened in the same second as its grant (#288).
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_on = created_at + INTERVAL 1 HOUR WHERE id = %d', $grants, $on ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$token  = Tokens::issue_pair( $g, null )['access_token'];
		$drop   = static fn() => $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN role', $grants ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$drop();
		update_option( 'aiwm_schema_version', 4 );
		delete_transient( 'aiwm_schema_retry' );

		// The column added but the update refused: the version stays at 4, and the row with no ceiling signs nobody in.
		$block = static fn( $q ) => str_starts_with( ltrim( $q ), 'UPDATE' ) && str_contains( $q, "role = 'administrator'" ) ? 'SELECT nope FROM nowhere' : $q;
		add_filter( 'query', $block );
		$wpdb->suppress_errors( true );
		Schema::install();
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $block );
		$this->assertSame( 4, (int) get_option( 'aiwm_schema_version' ) );
		$this->assertSame( '', self::role_of( $g ) );
		$this->assertNull( Tokens::validate_access( $token, false ) );

		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
		$this->assertSame( 'administrator', self::role_of( $g ) );
		$this->assertNull( self::publish_on( $g ), 'the migration never opens the publish gate' );
		$this->assertNotNull( self::publish_on( $on ), 'nor closes one' );
		$this->assertSame( 'administrator', Tokens::validate_access( $token, false )->role );

		// At 5 a row with no ceiling is not widened again: it stays refused.
		$wpdb->update( $grants, array( 'role' => '' ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Schema::install();
		$this->assertSame( '', self::role_of( $g ) );
	}

	/** #228: no role cards on Connect that look like a grant; the Allow screen is where an app's access is chosen. */
	public function test_connect_has_no_role_cards(): void {
		wp_set_current_user( $this->author );
		ob_start();
		do_action( 'aiwm_connect_card_roles' );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'aiwm_allow_default', $html );
		$this->assertStringNotContainsString( 'role="radio"', $html );
		$this->assertFalse( has_action( 'admin_post_aiwm_allow_default' ), 'and nothing saves from them' );
	}

	public function test_lowering_to_drafts_names_the_posts_that_will_still_publish_and_leaves_them_scheduled(): void {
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
		self::sign_in( null );
		$url = $this->set_role_as( $this->author, $g, 'drafts' );
		$this->assertStringContainsString( 'aiwm_n=1', $url );
		$this->assertSame( 'future', get_post_status( $id ), 'never unscheduled' );
		$_GET = array(
			'aiwm_done' => 'role',
			'aiwm_n'    => '1',
		);
		$page = $this->page_as( $this->author );
		$_GET = array();
		$this->assertStringContainsString( '1 post it scheduled will still publish. <a href="' . esc_url( Menu::url( 'more' ) . '#aiwm-publishes' ) . '">Undo them under More.</a>', $page );

		// The other direction: raising it again, or a ceiling that may publish, names nothing.
		$this->assertStringNotContainsString( 'aiwm_n=', $this->set_role_as( $this->author, $g, 'author' ) );
	}

	public function test_the_connections_screen_needs_edit_posts(): void {
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$g   = $this->grant( $sub, null, 'Example App', 'drafts' );
		$this->assertSame( array(), Connections::rows( $sub ) );
		$this->assertSame( 'aiwm_no_connection', Connections::set_role( $g, $sub, 'drafts' )->get_error_code() );
		// The other direction: the same person, once they may edit posts, sees and changes their own connection.
		( new WP_User( $sub ) )->add_cap( 'edit_posts' );
		$this->assertSame( array( $g ), array_column( Connections::rows( $sub ), 'grant_id' ) );
		$this->assertSame( 0, Connections::set_role( $g, $sub, 'drafts' ), 'saved; no scheduled posts to report' );
	}

	public function test_let_it_publish_keeps_the_gate_closed_when_a_lowering_to_drafts_lands_first(): void {
		global $wpdb;
		$g    = $this->closed( $this->author, 'author' );
		$race = static function ( $q ) use ( $wpdb, $g ) {
			if ( str_contains( $q, 'COALESCE(publish_on' ) ) {
				// The lowering lands between open_publishing()'s read and its write.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET role = 'drafts' WHERE id = %d", $wpdb->prefix . 'aiwm_grants', $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return $q;
		};
		add_filter( 'query', $race );
		try {
			$this->assertTrue( Connections::open_publishing( $g, $this->author ) );
		} finally {
			remove_filter( 'query', $race );
		}
		$this->assertSame( 0, $wpdb->rows_affected, 'the UPDATE matched nothing' );
		$this->assertSame( 'drafts', self::role_of( $g ) );
		$this->assertNull( self::publish_on( $g ) );
		// The control: with no lowering in between it opens.
		$h = $this->closed( $this->author, 'author' );
		$this->assertTrue( Connections::open_publishing( $h, $this->author ) );
		$this->assertNotNull( self::publish_on( $h ) );
	}

	// "Can see" on a Your AI apps row (#113 slice 1).

	private static function levels_of( int $grant ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT memory_levels FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant ) );
	}

	/** Posts the "Can see" form as $user; returns where it redirected, or the wp_die message. */
	private function set_levels_as( int $user, int $grant, mixed $levels, bool $nonce = true ): string {
		$post = array( 'grant_id' => $grant );
		if ( null !== $levels ) {
			$post['levels'] = $levels;
		}
		try {
			return $this->post_as( $user, 'handle_levels', $post, $nonce ? 'aiwm_levels_' . $grant : null );
		} catch ( WPDieException $e ) {
			return 'died: ' . $e->getMessage();
		}
	}

	private static function client_of( int $grant ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT client_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant ) );
	}

	/** A grant from a new client named $app, approving every tool listed now (the memory one too), Public only. */
	private function memory_grant( int $user, string $app = 'Example App', ?string $client_id = null ): int {
		$client_id = $client_id ?? Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		return Tokens::create_grant( $client_id, $user, Features::approvals( Features::listed() ), \AIWithMe\OAuth\Ceiling::highest( $user ), array( 'public' ) );
	}

	public function test_a_tasks_grant_on_a_site_without_memory_shows_its_can_see_ticks(): void {
		$this->tasks_feature();
		$this->memory_grant( $this->author ); // Its approvals are every listed tool: here, the tasks one only.
		wp_set_current_user( $this->author );
		$controls = Connections::row_controls( Connections::rows( $this->author )[0] );
		$this->assertStringContainsString( 'class="aiwm-levels"', $controls );
		$this->assertStringContainsString( 'Uses tasks. Can see', $controls );
		$this->assertStringNotContainsString( 'notes', $controls );
	}

	public function test_on_a_site_without_memory_a_row_never_says_connect_again_for_notes(): void {
		$this->tasks_feature();
		$client = Clients::register(
			array(
				'client_name'   => 'Read App',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$read   = array(
			array(
				'provider'    => 'ai-with-me/ai-with-me.php',
				'feature'     => 'read',
				'name'        => 'ai-with-me/get-post',
				'destructive' => false,
			),
		);
		Tokens::create_grant( $client, $this->author, $read, \AIWithMe\OAuth\Ceiling::highest( $this->author ), array( 'public' ) ); // No Levels::FEATURES tool.
		wp_set_current_user( $this->author );
		$row = Connections::rows( $this->author )[0];
		$this->assertFalse( $row['leveled'] );
		$this->assertStringNotContainsString( esc_html( "Can't use notes" ), Connections::row_controls( $row ), 'reconnecting cannot add Memory here' );
		$this->memory_feature();
		$this->assertStringContainsString( esc_html( "Can't use notes" ), Connections::row_controls( $row ), 'with Memory on, reconnecting can add it' );
	}

	public function test_a_tasks_only_row_offers_no_team_tick(): void {
		$this->tasks_feature();
		add_filter( Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
		$g = $this->memory_grant( $this->author );
		wp_set_current_user( $this->author );
		$this->assertStringNotContainsString( 'value="team"', Connections::row_controls( Connections::rows( $this->author )[0] ) );
		$this->assertWPError( Connections::set_levels( $g, $this->author, array( 'public', 'team' ) ), 'Team is refused for a grant without Memory' );
		$this->assertTrue( Connections::set_levels( $g, $this->author, array( 'public', 'private' ) ) );
		remove_all_filters( Levels::KNOWN_FILTER );
	}

	public function test_can_see_changes_only_its_own_client_in_either_order(): void {
		$this->memory_feature();
		$a_older = $this->memory_grant( $this->author );
		$a       = $this->memory_grant( $this->author, 'Example App', self::client_of( $a_older ) ); // The row's newest grant.
		$b       = $this->memory_grant( $this->author ); // Another client with the same name.
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->author, $a, array( 'public', 'private' ) ) );
		$this->assertSame( '["public","private"]', self::levels_of( $a ) );
		$this->assertSame( '["public"]', self::levels_of( $a_older ), 'not the same client\'s older grant: it has its own row' );
		$this->assertSame( '["public"]', self::levels_of( $b ), 'never another client' );
		// The other order: B changes, A stays as it was.
		$this->set_levels_as( $this->author, $b, array( 'private' ) );
		$this->assertSame( '["private"]', self::levels_of( $b ) );
		$this->assertSame( '["public","private"]', self::levels_of( $a ) );
	}

	// One row per live grant (#110 follow-up): two grants of one client_id are two rows, and each control reaches only its own.

	/** Two live grants of $user from one client_id, older then newer, with the given roles and gates (true: open). */
	private function sibling_grants( int $user, string $older_role, bool $older_open, string $newer_role, bool $newer_open ): array {
		$older = $this->memory_grant( $user );
		$newer = $this->memory_grant( $user, 'Example App', self::client_of( $older ) );
		global $wpdb;
		foreach ( array( $older => array( $older_role, $older_open ), $newer => array( $newer_role, $newer_open ) ) as $id => $state ) {
			$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'role' => $state[0], 'publish_on' => $state[1] ? '2026-12-01 00:00:00' : null ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return array( $older, $newer );
	}

	public function test_two_grants_of_one_client_are_two_rows_each_showing_its_own_role(): void {
		$this->memory_feature();
		list( $older, $newer ) = $this->sibling_grants( $this->admin, 'administrator', true, 'drafts', false );
		$row = Connections::rows( $this->admin )[0];
		$this->assertSame( $newer, $row['grant_id'], 'the newest grant is the top row' );
		$this->assertSame( 'drafts', $row['role'] );
		$this->assertSame( array( $newer, $older ), array_column( $row['grants'], 'grant_id' ), 'the older grant folds, not hidden' );
		$this->assertSame( array( 'drafts', 'administrator' ), array_column( $row['grants'], 'role' ) );
		$this->assertSame( array( false, true ), array_column( $row['grants'], 'gate' ), 'each its own gate' );
		$this->assertSame( array( 2, 1 ), array_column( $row['grants'], 'count' ), 'what each Disconnect revokes: the client up to that grant' );
		$page = $this->page_as( $this->admin );
		foreach ( array( $newer => 'drafts', $older => 'administrator' ) as $id => $role ) {
			$this->assertMatchesRegularExpression( '#<select id="aiwm-role-' . $id . '" name="role">(?:(?!</select>).)*<option value="' . $role . '" selected#s', $page );
			// Each its own item under Other; counted by its own grant, as the administrator's page lists every live grant.
			$this->assertMatchesRegularExpression( '#<li><p><strong>Example App</strong></p>(?:(?!</li>).)*<select id="aiwm-role-' . $id . '"#s', $page );
		}
		$this->assertSame( 1, substr_count( $page, '<span class="aiwm-ask-text">This ends 2 Example App connections: this one shares its app registration with the others. They stop at once. You can connect them again any time.</span>' ), 'the newer takes both' );
		$this->assertMatchesRegularExpression( '#<span class="aiwm-ask-text">This ends 2 Example App connections:[^<]*</span> <form [^>]*><input type="hidden" name="action" value="aiwm_disconnect"><input type="hidden" name="grant_id" value="' . $newer . '">#', $page );
		$this->assertMatchesRegularExpression( '#<span class="aiwm-ask-text">It stops at once\. You can connect it again any time\.</span> <form [^>]*><input type="hidden" name="action" value="aiwm_disconnect"><input type="hidden" name="grant_id" value="' . $older . '">#', $page, 'the older takes only itself, with no count' );
		// What the older one's confirm said is what its Disconnect does: the older grant goes, the newer stays live.
		$this->assertStringContainsString( 'aiwm_done=disconnected', $this->post_as( $this->admin, 'handle_disconnect', array( 'grant_id' => $older ), 'aiwm_disconnect_' . $older ) );
		global $wpdb;
		$live = static fn( int $id ) => null === $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertFalse( $live( $older ) );
		$this->assertTrue( $live( $newer ), 'the newer grant is still live' );
		// The other direction: a client with one live grant asks plainly.
		$this->memory_grant( $this->author );
		$page = $this->page_as( $this->author );
		// #228: asked on the page, never in a browser dialog an AI browser dismisses; the real button is inside the question.
		$this->assertMatchesRegularExpression( '#<details class="aiwm-confirm"><summary>Disconnect</summary><span class="aiwm-ask-text">It stops at once\. You can connect it again any time\.</span> <form [^>]*>.*?<button type="submit" class="aiwm-danger">Yes, disconnect</button></form> <a class="aiwm-cancel" href="[^"]+">Cancel</a></details>#s', $page );
		$this->assertStringNotContainsString( 'confirm(', (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' ) );
	}

	/** #237: every one of your own rows has Reconnect, asked on the page; someone else's row has none; each row says when it connected. */
	public function test_every_own_row_has_reconnect_and_says_when_it_connected(): void {
		$g    = $this->grant( $this->author, null, 'Example App', 'author' );
		$mine = $this->page_as( $this->author );
		$this->assertSame( 1, substr_count( $mine, '<summary class="aiwm-text-button">Reconnect</summary><span class="aiwm-ask-text">This ends this Example App connection.' ), 'a row with every tool still has Reconnect' );
		$this->assertMatchesRegularExpression( '#<summary class="aiwm-text-button">Reconnect</summary>.*?<input type="hidden" name="action" value="aiwm_reconnect"><input type="hidden" name="grant_id" value="' . $g . '">#s', $mine );
		$this->assertStringNotContainsString( 'Reconnect to add', $mine, 'nothing is missing, so the plain one' );
		$this->assertStringNotContainsString( '>Reconnect</summary>', $this->page_as( $this->admin ), 'never on someone else\'s row' );
		$this->assertMatchesRegularExpression( '#<p class="aiwm-muted">Not used yet · connected [A-Z][a-z]+ \d+, \d{4}</p>#u', $mine, 'it says the day it connected' );
	}

	/** A client whose name changed between grants shows two rows; each Disconnect's count is what it then revokes. */
	public function test_disconnect_counts_by_client_id_when_a_client_is_renamed(): void {
		$this->memory_feature();
		global $wpdb;
		$revoked = static fn( int $user ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND revoked_at IS NOT NULL', $wpdb->prefix . 'aiwm_grants', $user ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$confirm = static fn( string $page, int $id ) => preg_match( '#<span class="aiwm-ask-text">(?:This ends (\d+) [^<]*|[^<]*)</span> <form [^>]*><input type="hidden" name="action" value="aiwm_disconnect"><input type="hidden" name="grant_id" value="' . $id . '">#', $page, $m ) ? (int) ( '' === ( $m[1] ?? '' ) ? 1 : $m[1] ) : 0;
		foreach ( array( 'the newer row' => true, 'the older row' => false ) as $which => $newer_row ) {
			$user  = self::factory()->user->create( array( 'role' => 'author' ) );
			$older = $this->memory_grant( $user );
			$newer = $this->memory_grant( $user, 'Example App', self::client_of( $older ) );
			$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'client_name' => 'Old Name' ), array( 'id' => $older ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertSame( array( 'Example App', 'Old Name' ), array_column( Connections::rows( $user ), 'app' ), 'two rows, one per name' );
			$id    = $newer_row ? $newer : $older;
			$asked = $confirm( $this->page_as( $user ), $id );
			$this->assertSame( $newer_row ? 2 : 1, $asked, $which );
			$this->assertStringContainsString( 'aiwm_done=disconnected', $this->post_as( $user, 'handle_disconnect', array( 'grant_id' => $id ), 'aiwm_disconnect_' . $id ) );
			$this->assertSame( $asked, $revoked( $user ), "{$which}: the confirm's count is what went" );
		}
	}

	/** Two people on one client_id, in the admin view: each row counts only its own person's grants, and Disconnect takes only theirs. */
	public function test_disconnect_counts_only_its_own_persons_grants_of_a_shared_client(): void {
		$this->memory_feature();
		global $wpdb;
		$live    = static fn( int $id ) => null === $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$confirm = static fn( string $page, int $id ) => preg_match( '#<span class="aiwm-ask-text">(?:This ends (\d+) [^<]*|[^<]*)</span> <form [^>]*><input type="hidden" name="action" value="aiwm_disconnect"><input type="hidden" name="grant_id" value="' . $id . '">#', $page, $m ) ? (int) ( '' === ( $m[1] ?? '' ) ? 1 : $m[1] ) : 0;
		$a_older = $this->memory_grant( $this->author );
		$a_newer = $this->memory_grant( $this->author, 'Example App', self::client_of( $a_older ) );
		$b       = $this->memory_grant( $this->other, 'Example App', self::client_of( $a_older ) );
		$page    = $this->page_as( $this->admin );
		$this->assertSame( 1, $confirm( $page, $b ), 'the other person\'s row: their one grant, not the author\'s too' );
		$this->assertSame( 2, $confirm( $page, $a_newer ) );
		$this->assertSame( 1, $confirm( $page, $a_older ) );
		$this->assertStringContainsString( 'aiwm_done=disconnected', $this->post_as( $this->admin, 'handle_disconnect', array( 'grant_id' => $b ), 'aiwm_disconnect_' . $b ) );
		$this->assertFalse( $live( $b ) );
		$this->assertTrue( $live( $a_newer ), 'the author\'s grants stay live' );
		$this->assertTrue( $live( $a_older ) );
	}

	public function test_may_do_changes_only_the_posted_grant_top_or_folded(): void {
		$this->memory_feature();
		list( $older, $newer ) = $this->sibling_grants( $this->admin, 'administrator', true, 'drafts', false );
		$this->assertStringContainsString( 'aiwm_done=', $this->set_role_as( $this->admin, $newer, 'author' ) );
		$this->assertSame( 'author', self::role_of( $newer ) );
		$this->assertNull( self::publish_on( $newer ), 'the owner raised it out of drafts: still closed until Let it publish (#288)' );
		$this->assertSame( 'administrator', self::role_of( $older ), 'the older grant keeps its role' );
		$this->assertSame( '2026-12-01 00:00:00', self::publish_on( $older ), 'and its gate' );
		$this->let_it_publish_as( $this->admin, $newer );
		$this->assertNotNull( self::publish_on( $newer ) );
		// The folded grant: only it.
		$this->set_role_as( $this->admin, $older, 'drafts' );
		$this->assertSame( 'drafts', self::role_of( $older ) );
		$this->assertNull( self::publish_on( $older ) );
		$this->assertSame( 'author', self::role_of( $newer ) );
		$this->assertNotNull( self::publish_on( $newer ) );
	}

	public function test_let_it_publish_opens_only_the_posted_grant_top_or_folded(): void {
		$this->memory_feature();
		list( $older, $newer ) = $this->sibling_grants( $this->author, 'author', false, 'author', false );
		$this->assertStringContainsString( 'aiwm_done=publishing_opened', $this->let_it_publish_as( $this->author, $newer ) );
		$this->assertNotNull( self::publish_on( $newer ) );
		$this->assertNull( self::publish_on( $older ), 'the older grant stays closed' );
		list( $older, $newer ) = $this->sibling_grants( $this->other, 'author', false, 'author', false );
		$this->let_it_publish_as( $this->other, $older );
		$this->assertNotNull( self::publish_on( $older ) );
		$this->assertNull( self::publish_on( $newer ), 'the top row stays closed' );
	}

	public function test_can_see_changes_only_the_posted_grant_top_or_folded(): void {
		$this->memory_feature();
		list( $older, $newer ) = $this->sibling_grants( $this->author, 'author', false, 'author', false );
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->author, $newer, array( 'public', 'private' ) ) );
		$this->assertSame( '["public","private"]', self::levels_of( $newer ) );
		$this->assertSame( '["public"]', self::levels_of( $older ) );
		$this->set_levels_as( $this->author, $older, array( 'private' ) );
		$this->assertSame( '["private"]', self::levels_of( $older ) );
		$this->assertSame( '["public","private"]', self::levels_of( $newer ), 'the top row is untouched' );
	}

	/** A grant the client made after the page was drawn is never reached by a control on a row the page showed. */
	public function test_no_control_reaches_a_grant_newer_than_the_page(): void {
		$this->memory_feature();
		$shown = $this->memory_grant( $this->author );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => null ), array( 'id' => $shown ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( 'id="aiwm-role-' . $shown . '"', $page );
		$later = $this->memory_grant( $this->author, 'Example App', self::client_of( $shown ) );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => null ), array( 'id' => $later ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringNotContainsString( 'id="aiwm-role-' . $later . '"', $page );

		$this->assertStringContainsString( 'aiwm_done=publishing_opened', $this->let_it_publish_as( $this->author, $shown ) );
		$this->assertStringContainsString( 'aiwm_done=', $this->set_role_as( $this->author, $shown, 'drafts' ) );
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->author, $shown, array( 'public', 'private' ) ) );
		$this->assertSame( array( 'drafts', null, '["public","private"]' ), array( self::role_of( $shown ), self::publish_on( $shown ), self::levels_of( $shown ) ), 'the shown grant took all three' );
		$this->assertSame( array( 'author', null, '["public"]' ), array( self::role_of( $later ), self::publish_on( $later ), self::levels_of( $later ) ), 'the newer grant took none' );
	}

	public function test_can_see_is_for_the_owner_or_an_admin_with_its_nonce_and_known_levels_only(): void {
		$this->memory_feature();
		$g = $this->memory_grant( $this->author );
		$this->assertStringStartsWith( 'died: ', $this->set_levels_as( $this->other, $g, array( 'private' ) ), 'another author' );
		$this->assertStringStartsWith( 'died: ', $this->set_levels_as( $this->author, $g, array( 'private' ), false ), 'no nonce' );
		foreach ( array( array( 'team' ), array( 'public', 'shared' ), array( array( 'public' ) ), 'public' ) as $bad ) {
			$this->assertStringStartsWith( 'died: ', $this->set_levels_as( $this->author, $g, $bad ), (string) wp_json_encode( $bad ) );
		}
		$this->assertSame( '["public"]', self::levels_of( $g ), 'nothing stored' );
		// The other direction: the owner raises Private and lowers it again.
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->author, $g, array( 'public', 'private' ) ) );
		$this->assertSame( '["public","private"]', self::levels_of( $g ) );
		$this->set_levels_as( $this->author, $g, array( 'public' ) );
		$this->assertSame( '["public"]', self::levels_of( $g ) );
	}

	public function test_only_the_owner_adds_a_level_and_an_administrator_may_only_remove_one(): void {
		$this->memory_feature();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$g      = $this->memory_grant( $editor );
		$this->assertStringStartsWith( 'died: Only its own person can let this app see more.', $this->set_levels_as( $this->admin, $g, array( 'public', 'private' ) ) );
		$this->assertSame( '["public"]', self::levels_of( $g ), 'the editor\'s private notes stay out of reach' );
		$this->assertStringStartsWith( 'died: ', $this->set_levels_as( $this->admin, $g, array( 'private' ) ), 'a swap adds one too' );
		$this->assertSame( '["public"]', self::levels_of( $g ) );

		// The owner adds Private; an administrator may then take it away again.
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $editor, $g, array( 'public', 'private' ) ) );
		$this->assertSame( '["public","private"]', self::levels_of( $g ) );
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->admin, $g, array( 'public' ) ) );
		$this->assertSame( '["public"]', self::levels_of( $g ) );

		// On the row an administrator sees a level the grant lacks disabled, and a held one it can untick.
		$page = $this->page_as( $this->admin );
		$this->assertStringContainsString( "<input type=\"checkbox\" name=\"levels[]\" value=\"private\" disabled='disabled'> Private", $page );
		$this->assertStringContainsString( "<input type=\"checkbox\" name=\"levels[]\" value=\"public\" checked='checked'> Public", $page );
		$this->assertStringContainsString( '<input type="checkbox" name="levels[]" value="private"> Private', $this->page_as( $editor ), 'the owner can tick it' );
	}

	/**
	 * #146: on a phone a disabled box looked like one that ignores a tap, and unticking the last box landed on a refusal
	 * page. The row now says why a box is off, the form carries the last-box reason for admin.js, and a tick the form
	 * posts (its own action, grant and nonce) saves and shows ticked after a reload.
	 */
	public function test_can_see_says_why_a_box_is_off_and_a_tick_from_the_form_saves(): void {
		$this->memory_feature();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$g      = $this->memory_grant( $editor );
		$why    = '<span class="aiwm-levels-why">Only ' . esc_html( get_userdata( $editor )->display_name ) . ' can turn Private back on.</span>';
		$none   = 'data-aiwm-none="Pick at least one, or leave this app without memory by disconnecting it."';

		$admin = $this->page_as( $this->admin );
		$this->assertStringContainsString( $why, $admin, 'an administrator sees why Private is off' );
		$this->assertStringNotContainsString( 'You can untick', $admin, 'one box ticked: the server refuses unticking it, so no hint (#175)' );
		$this->assertStringContainsString( $none, $admin );
		$owner = $this->page_as( $editor );
		$this->assertStringNotContainsString( 'aiwm-levels-why', $owner, 'its own person has nothing off, so no line' );
		$this->assertStringContainsString( $none, $owner );

		// The form admin.js posts on change: its action and grant are the handler's, and its tick saves.
		$this->assertMatchesRegularExpression( '~<form method="post" action="[^"]*admin-post\.php" class="aiwm-levels" data-aiwm-role ' . preg_quote( $none, '~' ) . '><input type="hidden" name="action" value="aiwm_levels"><input type="hidden" name="grant_id" value="' . $g . '">~', $owner );
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $editor, $g, array( 'public', 'private' ) ) );
		$this->assertStringContainsString( "value=\"private\" checked='checked'> Private", $this->page_as( $editor ), 'ticked after a reload' );
		$this->assertStringNotContainsString( 'aiwm-levels-why', $this->page_as( $this->admin ), 'nothing is off once both are held' );
		$this->assertStringStartsWith( 'died: Pick at least one', $this->set_levels_as( $editor, $g, array() ), 'no box ticked is still refused on the server' );
		$this->assertSame( '["public","private"]', self::levels_of( $g ) );
	}

	/**
	 * #342: May do and Can see save only on a visible Save, never on a pick or a tick, and on someone else's connection the
	 * row says before the save that only its own person can give a level back.
	 */
	public function test_may_do_and_can_see_save_on_a_visible_save_and_say_who_can_give_a_level_back(): void {
		$this->memory_feature();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$g      = $this->memory_grant( $editor );
		$this->set_levels_as( $editor, $g, array( 'public', 'private' ) );
		$save  = '<button type="submit" class="aiwm-save">Save</button>';
		$only  = 'data-aiwm-only="Once you save, only ' . esc_attr( get_userdata( $editor )->display_name ) . ' can turn {levels} back on."';
		$admin = $this->page_as( $this->admin );
		$this->assertGreaterThan( 0, substr_count( $admin, 'data-aiwm-role' ) );
		$this->assertSame( substr_count( $admin, 'data-aiwm-role' ), substr_count( $admin, $save ), 'one visible Save in every May do and Can see form' );
		$this->assertStringNotContainsString( '<noscript><button', $admin, 'Save is not script-less only' );
		$this->assertStringContainsString( $only, $admin, 'someone else\'s connection: the warning before a level goes' );
		$this->assertStringContainsString( '<span class="aiwm-pending" role="status" hidden></span><button type="submit" class="aiwm-save">Save</button>', $admin, 'the warning comes before Save' );
		$this->assertStringContainsString( '<noscript><span class="aiwm-pending">Once you save, only ' . esc_html( get_userdata( $editor )->display_name ) . ' can turn a level you untick back on.</span></noscript>', $admin, 'with no script the warning is still there' );
		$this->assertStringNotContainsString( 'data-aiwm-only', $this->page_as( $editor ), 'its own person can tick a level back, so no warning' );
		$this->assertStringNotContainsString( '<noscript>', $this->page_as( $editor ) );

		// What admin.js does with the form (no save on a tick, the warning, a saved untick greyed) is tests/js/admin.test.mjs.
	}

	/**
	 * tests/js/admin.test.mjs drives admin.js against tests/js/fixtures/apps-row.html. That file is this row's own markup
	 * (an administrator viewing an editor's connection with Public and Private), so the JS tests can't drift from the PHP:
	 * any change to the row fails here until the fixture is written again with AIWM_WRITE_JS_FIXTURE=1.
	 */
	public function test_the_admin_js_fixture_is_this_rows_own_markup(): void {
		$this->memory_feature();
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Edi Tor',
			)
		);
		$g      = $this->memory_grant( $editor );
		$this->set_levels_as( $editor, $g, array( 'public', 'private' ) );
		wp_set_current_user( $this->admin );
		$row  = current( array_filter( Connections::rows( $this->admin ), static fn( $r ) => $g === $r['grant_id'] ) );
		$html = preg_replace(
			array( '~action="[^"]*admin-post\.php"~', '~name="grant_id" value="\d+"~', '~aiwm-role-\d+~', '~name="_wpnonce" value="[^"]*"~', '~name="_wp_http_referer" value="[^"]*"~' ),
			array( 'action="/wp-admin/admin-post.php"', 'name="grant_id" value="7"', 'aiwm-role-7', 'name="_wpnonce" value="nonce"', 'name="_wp_http_referer" value=""' ),
			Connections::row_controls( $row )
		) . "\n";
		$file = dirname( __DIR__ ) . '/js/fixtures/apps-row.html';
		if ( getenv( 'AIWM_WRITE_JS_FIXTURE' ) ) {
			file_put_contents( $file, $html ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$this->assertSame( (string) file_get_contents( $file ), $html ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function test_the_can_see_ticks_show_the_stored_levels_only_with_the_memory_feature(): void {
		$this->memory_feature();
		$g = $this->memory_grant( $this->author );
		$this->set_levels_as( $this->author, $g, array( 'private' ) );
		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="aiwm_levels"><input type="hidden" name="grant_id" value="' . $g . '"><input type="hidden" name="app" value="other"><span>Uses notes. Can see</span>', $page );
		$this->assertStringContainsString( '<input type="checkbox" name="levels[]" value="public"> Public', $page );
		$this->assertStringContainsString( "<input type=\"checkbox\" name=\"levels[]\" value=\"private\" checked='checked'> Private", $page );
		$this->assertStringNotContainsString( 'value="team"', $page );
		$this->switch_feature( 'memory', false );
		$this->assertStringNotContainsString( 'aiwm_levels', $this->page_as( $this->author ) );
	}

	public function test_an_apps_row_offers_team_only_while_team_memory_is_on(): void {
		$this->memory_feature();
		$g = $this->memory_grant( $this->author );
		add_filter( \AIWithMe\OAuth\Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
		$this->assertStringContainsString( '<input type="checkbox" name="levels[]" value="team"> Team', $this->page_as( $this->author ), 'offered, unticked' );
		$this->assertStringStartsWith( 'died: Only its own person can let this app see more.', $this->set_levels_as( $this->admin, $g, array( 'public', 'team' ) ), 'an administrator who is not its person cannot add Team' );
		$this->assertSame( '["public"]', self::levels_of( $g ), 'nothing stored' );
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->author, $g, array( 'public', 'team' ) ) );
		$this->assertSame( '["public","team"]', self::levels_of( $g ) );
		$this->assertStringContainsString( "value=\"team\" checked='checked'> Team", $this->page_as( $this->author ) );
		$this->assertStringContainsString( esc_html( get_userdata( $this->author )->display_name ) . ' can turn Private back on.</span>', $this->page_as( $this->admin ), 'two ticked, one greyed: the admin may untick one (#175)' );
		remove_all_filters( \AIWithMe\OAuth\Levels::KNOWN_FILTER );
		$this->assertStringNotContainsString( 'value="team"', $this->page_as( $this->author ), 'off: no Team on the row' );
		$this->assertStringStartsWith( 'died: ', $this->set_levels_as( $this->author, $g, array( 'team' ) ), 'off: Team is refused' );
		$this->assertSame( '["public","team"]', self::levels_of( $g ), 'and nothing stored changes' );
	}

	public function test_can_see_with_nothing_ticked_is_refused_with_its_one_line_and_stores_nothing(): void {
		$this->memory_feature();
		$g = $this->memory_grant( $this->author );
		foreach ( array( 'none sent' => null, 'empty list' => array() ) as $label => $levels ) {
			$this->assertSame( 'died: Pick at least one, or leave this app without memory by disconnecting it.', $this->set_levels_as( $this->author, $g, $levels ), $label );
			$this->assertSame( '["public"]', self::levels_of( $g ), $label );
		}
		// The other direction: one ticked level saves.
		$this->assertStringContainsString( 'aiwm_done=levels', $this->set_levels_as( $this->author, $g, array( 'private' ) ) );
		$this->assertSame( '["private"]', self::levels_of( $g ) );
	}
}
