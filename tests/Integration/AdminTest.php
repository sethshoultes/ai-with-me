<?php
/**
 * The AI With Me page (the connected page, the first run, More, the steps page, list, disconnect, feature switches)
 * and the Site Health tests.
 *
 * @package AIWithMe
 */

use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Health;
use AIWithMe\Admin\Menu;
use AIWithMe\Admin\Steps;
use AIWithMe\Features;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Schema;
use AIWithMe\Store\Stores;

class AdminTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private int $admin;
	private int $author;
	private int $other;

	/** @var array<string,mixed> $_SERVER before the test. */
	private array $server_before;

	public function set_up(): void {
		parent::set_up();
		$this->server_before = $_SERVER;
		Schema::install();
		wp_get_abilities();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->other  = self::factory()->user->create( array( 'role' => 'author' ) );
		// A redirect is the end of a handler: thrown, so the test sees it and exit is never reached.
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new Aiwm_Redirected( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
	}

	public function tear_down(): void {
		$this->restore_registry();
		( new ReflectionProperty( Menu::class, 'addons' ) )->setValue( null, array() );
		$_SERVER  = $this->server_before;
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/** A grant for $user from a fresh client named $app, as Muse makes one per re-add. */
	private function grant( int $user, string $app = 'Example App' ): int {
		$client = Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
		$id     = Tokens::create_grant( $client['client_id'], $user, self::approve( array( 'ai-with-me/site-info' ) ), \AIWithMe\OAuth\Ceiling::highest( $user ) );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private static function live( int $grant_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant_id ) );
	}

	/** Runs an admin-post handler as $user with $post and a nonce for $nonce made as that user, returning where it redirected. */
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
		Menu::render();
		return (string) ob_get_clean();
	}

	public function test_admin_sees_every_connection_author_only_their_own(): void {
		$mine   = $this->grant( $this->author, 'Muse' );
		$theirs = $this->grant( $this->other, 'Claude' );
		$gone   = $this->grant( $this->author, 'Old' );
		Tokens::revoke_grant( $gone );

		$this->assertSame( array( $theirs, $mine ), array_column( Connections::rows( $this->admin ), 'grant_id' ), 'every live grant, newest first' );
		$this->assertSame( array( $mine ), array_column( Connections::rows( $this->author ), 'grant_id' ) );
		$this->assertSame( array(), Connections::rows( 0 ) );

		$row = Connections::rows( $this->author )[0];
		$this->assertSame( 'Muse', $row['app'] );
		$this->assertSame( get_userdata( $this->author )->display_name, $row['user'] );
		$this->assertNull( $row['last_used'], 'never used is unknown, not a date' );
		$this->assertSame( array( 'ai-with-me/site-info' ), $row['abilities'] );

		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( '<span class="aiwm-app-name">Muse', $page );
		$this->assertStringNotContainsString( '<span class="aiwm-app-name">Claude', $page, 'an author never sees someone else\'s connection' );
	}

	public function test_author_cannot_disconnect_someone_elses(): void {
		$theirs = $this->grant( $this->other );
		$result = Connections::disconnect( $theirs, $this->author );
		$this->assertWPError( $result );
		$this->assertTrue( self::live( $theirs ) );
		// Someone else's grant reads exactly like one that does not exist, so ids cannot be probed.
		$this->assertSame( Connections::disconnect( 999999, $this->author )->get_error_code(), $result->get_error_code() );

		// Through the handler, with a valid nonce, the server-side check still refuses.
		try {
			$this->post_as(
				$this->author,
				'handle_disconnect',
				array( 'grant_id' => (string) $theirs ),
				'aiwm_disconnect_' . $theirs
			);
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertTrue( self::live( $theirs ) );
		}

		$this->assertSame( 1, Connections::disconnect( $theirs, $this->admin ), 'an administrator may disconnect anyone\'s' );
		$this->assertFalse( self::live( $theirs ) );
	}

	public function test_disconnect_revokes_at_once(): void {
		$grant = $this->grant( $this->author );
		$pair  = Tokens::issue_pair( $grant, null );
		$this->assertNotNull( Tokens::validate_access( $pair['access_token'] ) );

		$to = $this->post_as(
			$this->author,
			'handle_disconnect',
			array( 'grant_id' => (string) $grant ),
			'aiwm_disconnect_' . $grant
		);
		$this->assertStringStartsWith( admin_url( 'admin.php?page=ai-with-me' ), $to );
		$this->assertStringNotContainsString( 'options-general.php', $to );
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );
		$this->assertFalse( self::live( $grant ) );
		$this->assertWPError( Connections::disconnect( $grant, $this->author ), 'an already revoked grant is gone' );
	}

	/** A revoke the database refuses shows the failure, never "Disconnected", and leaves no token that works. */
	public function test_a_failed_disconnect_says_so_and_leaves_no_live_token(): void {
		global $wpdb;
		$grant = $this->grant( $this->author, 'Muse' );
		$pair  = Tokens::issue_pair( $grant, null );
		$break = static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at" ) ? 'SELECT * FROM aiwm_no_such_table_x' : $q;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		try {
			$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $grant );
			$this->fail( 'Expected the failure notice.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( Tokens::revoke_failed()->get_error_message(), $e->getMessage() );
		}
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );

		$older = $this->grant( $this->author, 'Muse' );
		$keep  = $this->grant( $this->author, 'Muse' );
		$pair  = Tokens::issue_pair( $older, null );
		$n     = Connections::disconnect( $keep, $this->author, true );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );
		$this->assertWPError( $n );
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );

		// The control: with no fault the same Disconnect all succeeds, catching every grant whose revoke failed.
		$this->assertSame( 3, Connections::disconnect( $keep, $this->author, true ) );
		$this->assertFalse( self::live( $grant ) );
		$this->assertFalse( self::live( $older ) );
		$this->assertFalse( self::live( $keep ) );
	}

	/** A database fault answers with its own status, 500; a refusal stays 403. */
	public function test_a_server_error_is_500_and_a_refusal_is_403(): void {
		global $wpdb;
		$grant = $this->grant( $this->author );
		$break = static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at" ) ? 'SELECT * FROM aiwm_no_such_table_x' : $q;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		try {
			$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $grant );
			$this->fail( 'Expected the failure notice.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 500, $e->getCode() );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( false );
		}

		$refusals = array(
			'aiwm_forbidden'     => array( 'handle_features', array(), 'aiwm_features' ),
			'aiwm_no_connection' => array( 'handle_disconnect', array( 'grant_id' => '999999' ), 'aiwm_disconnect_999999' ),
		);
		foreach ( $refusals as $code => list( $handler, $post, $nonce ) ) {
			try {
				$this->post_as( $this->author, $handler, $post, $nonce );
				$this->fail( "Expected a refusal: {$code}." );
			} catch ( WPDieException $e ) {
				$this->assertSame( 403, $e->getCode(), $code );
			}
		}
	}

	/**
	 * A name groups its clients under the newest one's row; the older clients fold, each its own row. Every control acts
	 * on the client it shows; "Disconnect all" on every client of the name, and nothing else.
	 */
	public function test_one_row_per_client_grouped_by_name_and_folded(): void {
		$muse = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$muse[] = $this->grant( $this->author, 'Muse' );
		}
		$claude = $this->grant( $this->author, 'Claude' );
		$others = $this->grant( $this->other, 'Muse' );
		$lower  = $this->grant( $this->author, 'muse' );
		$muse[] = $this->grant( $this->author, 'Muse' );
		global $wpdb;
		$col = static fn( string $field, int $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT {$field} FROM %i WHERE id = %d", $wpdb->prefix . 'aiwm_grants', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$set = static fn( int $id, array $fields ) => $wpdb->update( $wpdb->prefix . 'aiwm_grants', $fields, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Muse registers a new client each time: five clients, one top row and four folded.
		$rows = array_column( Connections::rows( $this->author ), null, 'app' );
		$this->assertSame( array( 'Muse', 'muse', 'Claude' ), array_keys( $rows ), 'newest first; names that differ in case are different apps' );
		$this->assertSame( 5, $rows['Muse']['total'] );
		$this->assertSame( 1, $rows['Muse']['count'], 'the top row is one client' );
		$this->assertSame( end( $muse ), $rows['Muse']['grant_id'] );
		$this->assertSame( array_reverse( $muse ), array_column( $rows['Muse']['grants'], 'grant_id' ) );
		$this->assertCount( 4, Connections::rows( $this->admin ), 'the other person\'s Muse is its own row' );

		// Each row shows its own client's role, never a maximum, and its controls change only that client.
		$set( $muse[0], array( 'role' => 'author' ) );
		$set( end( $muse ), array( 'role' => 'drafts', 'publish_on' => null ) );
		$rows = array_column( Connections::rows( $this->author ), null, 'app' );
		$this->assertSame( 'drafts', $rows['Muse']['role'] );
		$this->assertSame( 'author', end( $rows['Muse']['grants'] )['role'] );
		$this->assertSame( 0, Connections::set_role( $muse[0], $this->author, 'drafts' ), 'a folded row\'s own May do' );
		$this->assertSame( 'drafts', $col( 'role', $muse[0] ) );
		$this->assertSame( 'author', $col( 'role', $muse[1] ), 'no other client changes' );
		$this->assertSame( 0, Connections::set_role( $muse[1], $this->author, 'drafts' ) );
		$this->assertTrue( Connections::set_role( $muse[1], $this->author, 'author' ) );
		$this->assertSame( 'author', $col( 'role', $muse[1] ) );
		$this->assertNotNull( $col( 'publish_on', $muse[1] ), 'raised into publishing by its person' );
		$this->assertSame( 'drafts', $col( 'role', end( $muse ) ), 'the top row is untouched' );
		$this->assertNull( $col( 'publish_on', end( $muse ) ) );

		$page = $this->page_as( $this->author );
		$this->assertSame( 3, substr_count( $page, 'class="aiwm-app-row"' ), 'one top row per name' );
		$this->assertSame( 4, substr_count( $page, 'class="aiwm-app-row aiwm-folded"' ) );
		$this->assertStringContainsString( '<details class="aiwm-fold"><summary>4 older connections</summary>', $page );
		$this->assertSame( 7, substr_count( $page, 'value="aiwm_role"' ), 'a May do per client' );
		$this->assertSame( 7, substr_count( $page, 'value="aiwm_disconnect"' ), 'a Disconnect per client' );
		$this->assertSame( 1, substr_count( $page, 'value="aiwm_disconnect_all"' ) );
		$this->assertStringContainsString( 'data-aiwm-confirm="Disconnect all 5 Muse connections?"', $page );
		$this->assertStringContainsString( '>Disconnect all Muse</button>', $page );
		$this->assertStringContainsString( 'Connected ', $page );

		// One client's Disconnect revokes only it.
		$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $muse[2] ), 'aiwm_disconnect_' . $muse[2] );
		$this->assertFalse( self::live( $muse[2] ) );
		$this->assertTrue( self::live( $muse[1] ) );
		$this->assertTrue( self::live( end( $muse ) ) );
		// Disconnect all revokes every client of the name, and nothing else.
		$to = $this->post_as( $this->author, 'handle_disconnect_all', array( 'grant_id' => (string) end( $muse ) ), 'aiwm_disconnect_all_' . end( $muse ) );
		$this->assertStringContainsString( 'aiwm_done=disconnected', $to );
		foreach ( $muse as $g ) {
			$this->assertFalse( self::live( $g ) );
		}
		$this->assertTrue( self::live( $claude ) );
		$this->assertTrue( self::live( $lower ) );
		$this->assertTrue( self::live( $others ), 'another person\'s Muse connection is theirs' );
		$this->assertSame( array( 'muse', 'Claude' ), array_column( Connections::rows( $this->author ), 'app' ) );
	}

	/** Muse re-registered three times: one top row and "2 older connections". */
	public function test_three_muse_registrations_fold_two(): void {
		foreach ( range( 1, 3 ) as $i ) {
			$this->grant( $this->author, 'Muse' );
		}
		$page = $this->page_as( $this->author );
		$this->assertSame( 1, substr_count( $page, 'class="aiwm-app-row"' ) );
		$this->assertStringContainsString( '<summary>2 older connections</summary>', $page );
		$this->assertSame( 2, substr_count( $page, 'class="aiwm-app-row aiwm-folded"' ) );
		// The other direction: one registration, nothing folds and there is no Disconnect all.
		$this->grant( $this->other, 'Claude' );
		$page = $this->page_as( $this->other );
		$this->assertStringNotContainsString( 'aiwm-fold', $page );
		$this->assertStringNotContainsString( 'aiwm_disconnect_all', $page );
	}

	/** Disconnect never catches a connection made after the page was shown. */
	public function test_disconnect_leaves_a_newer_connection_of_the_same_app(): void {
		$shown = $this->grant( $this->author, 'Muse' );
		$newer = $this->grant( $this->author, 'Muse' );
		$this->assertSame( 1, Connections::disconnect( $shown, $this->author ) );
		$this->assertTrue( self::live( $newer ) );
	}

	public function test_disconnect_requires_nonce(): void {
		$grant = $this->grant( $this->author );
		$older = $this->grant( $this->author );
		$other = $this->grant( $this->author );
		$cases = array(
			'no nonce'                      => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ) ),
			'another grant\'s'              => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $other ),
			'the other action\'s'           => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_role_' . $grant ),
			'a newer grant\'s'              => array( 'handle_disconnect', array( 'grant_id' => (string) $older ), 'aiwm_disconnect_' . $grant ),
		);
		foreach ( $cases as $label => $case ) {
			try {
				$this->post_as( $this->author, $case[0], $case[1], $case[2] ?? null );
				$this->fail( $label . ': expected a refusal.' );
			} catch ( WPDieException $e ) {
				$this->assertTrue( self::live( $grant ) && self::live( $older ) && self::live( $other ), $label );
			}
		}
		// The control: the same request with its own nonce goes through.
		$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $grant );
		$this->assertFalse( self::live( $grant ) );
	}

	public function test_values_are_escaped_on_the_page(): void {
		// Written straight to the database: registration and wp_update_user would clean them first, and the page must
		// not rely on that.
		global $wpdb;
		$grant = $this->grant( $this->author );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'client_name' => '<script>alert(1)</script>"\'' ), array( 'id' => $grant ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->users, array( 'display_name' => '<img src=x onerror=alert(2)>' ), array( 'ID' => $this->author ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_user_cache( $this->author );
		$page = $this->page_as( $this->admin );
		$this->assertStringNotContainsString( '<script>alert(1)', $page );
		$this->assertStringNotContainsString( '<img src=x', $page );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;&quot;&#039;', $page );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(2)&gt;', $page );
		$this->assertStringNotContainsString( '<script', $page, 'no inline script on the page' );
	}

	/** A connection missing a tool it would get by connecting again gets a Reconnect link; one line above the list says why. */
	public function test_a_row_that_needs_a_reconnect_links_to_connect(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools_file' => self::fixture( 'destructive.tools.json' ) ) ) ) );
		$this->switch_feature( 'notes', true );
		$client = Clients::register(
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$all    = Features::approvals( Features::listed() );
		$change = static function ( string $name, array $field ) use ( $all ): array {
			return array_map( static fn( $e ) => $name === $e['name'] ? array_merge( $e, $field ) : $e, $all );
		};
		// the title names the tools a reconnect would add, by their labels (#174)
		$link_for = static fn( string $tools ): string => '<a href="#connect" class="aiwm-reconnect" data-aiwm-reconnect="claude" title="It connected before these tools existed: ' . esc_attr( $tools ) . '. Connect it again to add them.">Reconnect Claude</a>';
		$link     = $link_for( 'Remember a <note>' );

		// Approved while acme/remember was not destructive; it is now.
		Tokens::create_grant( $client, $this->author, $change( 'acme/remember', array( 'destructive' => false ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$page = $this->page_as( $this->author );
		$this->assertSame( 1, substr_count( $page, $link ) );
		$this->assertStringContainsString( 'id="connect"', $page );
		$this->assertStringNotContainsString( 'Reconnect an app', $page, 'the link and nothing else' );
		$this->assertStringNotContainsString( 'Some tools need you to connect again', $page );

		// Approved from another provider.
		Tokens::create_grant( $client, $this->other, $change( 'ai-with-me/site-info', array( 'provider' => 'someone-else' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		$site_info = $link_for( wp_get_ability( 'ai-with-me/site-info' )->get_label() );
		$this->assertStringContainsString( $site_info, $this->page_as( $this->other ) );

		// The control: a connection whose approvals are all still served has no link.
		Tokens::create_grant( $client, $this->admin, $all, \AIWithMe\OAuth\Ceiling::highest( $this->admin ) );
		$page = $this->page_as( $this->admin );
		$this->assertSame( 2, substr_count( $page, 'class="aiwm-reconnect"' ), 'the admin sees all three; only the first two need it' );
		$this->assertSame( 1, substr_count( $page, $link ) );
		$this->assertSame( 1, substr_count( $page, $site_info ) );

		// A switched-off feature is not offered by reconnecting, so it never asks.
		$this->switch_feature( 'notes', false );
		$page = $this->page_as( $this->author );
		$this->assertStringNotContainsString( 'data-aiwm-reconnect', $page, 'a switched-off feature' );
	}

	/** Only someone who can edit posts sees or keeps a connection on the page: may_view's edit_posts check. */
	public function test_without_edit_posts_there_is_no_connection_to_see(): void {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->grant( $user );
		$this->assertSame( array(), Connections::rows( $user ) );
		$this->assertFalse( Connections::has_live( $user ) );
		// The control: the same person, given edit_posts, sees it.
		( new WP_User( $user ) )->add_cap( 'edit_posts' );
		$this->assertCount( 1, Connections::rows( $user ) );
		$this->assertTrue( Connections::has_live( $user ) );
	}

	public function test_the_page_needs_edit_posts(): void {
		global $menu, $submenu;
		$saved = array( $menu, $submenu );
		try {
			wp_set_current_user( $this->admin );
			$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			Menu::add_page();
			$this->assertSame( array( 'edit_posts' ), array_values( array_unique( array_merge( array_column( array_filter( $menu, static fn( $m ) => Menu::SLUG === $m[2] ), 1 ), array_column( $submenu[ Menu::SLUG ] ?? array(), 1 ) ) ) ) );
		} finally {
			list( $menu, $submenu ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_author_can_open_the_page(): void {
		global $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages;
		$saved = array( $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages );
		try {
			foreach ( array(
				$this->author => true,
				$this->admin  => true,
				self::factory()->user->create( array( 'role' => 'subscriber' ) ) => false,
			) as $user => $may ) {
				wp_set_current_user( $user );
				$submenu            = array( 'options-general.php' => array() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$menu               = array( 80 => array( 'Settings', 'manage_options', 'options-general.php' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$_wp_submenu_nopriv = array();
				$_wp_menu_nopriv    = array();
				$_registered_pages  = array();
				Menu::add_page();
				$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$plugin_page = Menu::SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$this->assertSame( $may, user_can_access_admin_page(), "user {$user}" );
			}
			$this->assertNotSame( '', $this->page_as( $this->author ) );
		} finally {
			list( $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	private function menu_page( int $user ): string {
		wp_set_current_user( $user );
		ob_start();
		Menu::render();
		return (string) ob_get_clean();
	}

	public function test_menu_is_top_level_and_settings_entry_is_gone(): void {
		global $menu, $submenu;
		$saved = array( $menu, $submenu );
		try {
			wp_set_current_user( $this->author );
			$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$submenu = array( 'options-general.php' => array() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			do_action( 'admin_menu' );
			$this->assertContains( 'ai-with-me', array_column( $menu, 2 ) );
			$this->assertContains( 'AI With Me', array_column( $menu, 0 ) );
			$this->assertSame( array(), $submenu[ Menu::SLUG ] ?? array(), 'no submenu: one sidebar item' );
			$this->assertNotContains( 'ai-with-me-connections', array_column( $submenu['options-general.php'], 2 ) );
		} finally {
			list( $menu, $submenu ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_menu_urls(): void {
		$this->assertSame( admin_url( 'admin.php?page=ai-with-me' ), Menu::url() );
	}

	public function test_role_name_reads_the_first_role_wherever_its_key_is(): void {
		$user        = new WP_User( $this->author );
		$user->roles = array( 1 => 'editor' );
		$this->assertSame( 'Editor', Menu::role_name( $user ) );
		$user->roles = array();
		$this->assertSame( '', Menu::role_name( $user ) );
		$user->roles = array( 'no_such_role' );
		$this->assertSame( '', Menu::role_name( $user ) );
	}

	public function test_notes_say_when_the_chosen_store_is_not_available(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$key = Features::switch_key( 'notes' );
		$p   = new ReflectionProperty( Stores::class, 'providers' );
		$p->setAccessible( true );
		$was = $p->getValue();
		try {
			// the default store, in one plain line under the feature's own name (#169)
			$this->assertStringContainsString( '<strong>Notes</strong>: notes are kept in this site&#039;s database, until another store is chosen for them.</p>', $this->menu_page( $this->admin ) );
			$this->assertStringContainsString( 'A store add-on changes this only once it is chosen for a feature on its own page: Note storage in this menu for posts, or Settings, AI With Me: GitHub.', $this->menu_page( $this->admin ), 'where a store is chosen (#174)' );
			$p->setValue( null, $was + array( 'real-addon/store' => Aiwm_Other_Memory_Store::class ) );
			update_option( Stores::OPTION, array( $key => 'real-addon/store' ) );
			$this->assertStringContainsString( 'notes are kept in real-addon/store.', $this->menu_page( $this->admin ) );
			update_option( Stores::OPTION, array( $key => 'gone-addon/store' ) );
			$page = $this->menu_page( $this->admin );
			$this->assertStringContainsString( 'not available right now', $page );
			$this->assertStringContainsString( 'gone-addon/store', $page );
		} finally {
			$p->setValue( null, $was );
			delete_option( Stores::OPTION );
		}
	}

	public function test_an_addon_menu_page_registered_at_priority_10_sits_under_the_parent(): void {
		global $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page;
		$saved = array( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page );
		$cb    = static function () {
			add_submenu_page( Menu::SLUG, 'AI note storage', 'AI note storage', 'manage_options', 'aiwm-notes-page', '__return_null' );
		};
		try {
			wp_set_current_user( $this->admin );
			$menu = $submenu = $_registered_pages = $_parent_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertSame( 9, has_action( 'admin_menu', array( Menu::class, 'add_page' ) ), 'before any add-on at the default priority' );
			add_action( 'admin_menu', $cb );
			do_action( 'admin_menu' );
			$this->assertSame( 'ai-with-me_page_aiwm-notes-page', get_plugin_page_hookname( 'aiwm-notes-page', Menu::SLUG ) );
			$this->assertArrayHasKey( 'ai-with-me_page_aiwm-notes-page', $_registered_pages );
			// admin.php resolves the hook after admin_menu, as here; it must find the add-on's own, or the page dies.
			$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$plugin_page = 'aiwm-notes-page'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertSame( 'ai-with-me_page_aiwm-notes-page', get_plugin_page_hook( 'aiwm-notes-page', 'admin.php' ) );
			$this->assertSame( 10, has_action( 'admin_head', array( Menu::class, 'hide_addons' ) ), 'hidden only once the hook is resolved' );
			Menu::hide_addons();
			$this->assertNull( get_plugin_page_hook( 'aiwm-notes-page', 'admin.php' ), 'the control: hidden before resolving, it would not load' );
			$pagenow = $plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertNotContains( 'aiwm-notes-page', array_column( $submenu[ Menu::SLUG ], 2 ), 'out of the sidebar' );
			$this->assertStringContainsString( '>AI note storage</a>', $this->menu_page( $this->admin ), 'More links to it' );
			$this->assertStringNotContainsString( '>AI note storage</a>', $this->menu_page( $this->author ), 'not for someone who cannot open it' );
			wp_set_current_user( $this->admin );
			add_submenu_page( Menu::SLUG, 'Files', 'Files', 'manage_options', 'edit.php?post_type=aiwm_note' );
			Menu::collect_addons();
			Menu::hide_addons();
			$this->assertSame( array(), $submenu[ Menu::SLUG ], 'neither the add-ons nor a copy of the page itself' );
			$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'edit.php?post_type=aiwm_note' ) ) . '">Files</a>', $this->menu_page( $this->admin ) );
		} finally {
			remove_action( 'admin_menu', $cb );
			list( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_old_settings_url_redirects_to_the_new_page(): void {
		global $pagenow;
		$saved = $pagenow;
		try {
			$pagenow = 'options-general.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			foreach ( array( $this->admin, $this->author, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user ) {
				wp_set_current_user( $user );
				$_GET['page'] = 'ai-with-me-connections';
				try {
					Menu::redirect_old();
					$this->fail( 'No redirect.' );
				} catch ( Aiwm_Redirected $r ) {
					$this->assertSame( Menu::url(), $r->getMessage() );
				}
			}
			$_GET['page'] = 'something-else';
			Menu::redirect_old();
			$pagenow      = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$_GET['page'] = 'ai-with-me-connections';
			Menu::redirect_old();
		} finally {
			unset( $_GET['page'] );
			$pagenow = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		$this->assertTrue( true, 'any other page is left alone' );
	}

	/** Page A, with a connection: every app and its steps, the address and Copy, a QR code each, the rows and More. */
	public function test_page_a_shows_connect_rows_memory_and_more(): void {
		$slot = new MockAction();
		add_action( 'aiwm_connect_card_roles', array( $slot, 'action' ) );
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->author, 'Claude' );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<h1>AI With Me</h1>', $page );
		$this->assertStringContainsString( 'Your AI apps remember you and work on this site.', $page );
		$this->assertStringContainsString( 'href="#more"', $page );
		$this->assertStringContainsString( 'Pick your app. It connects as you, with no sign-up and no new user.', $page );
		foreach ( Steps::apps() as $slug => $app ) {
			$this->assertMatchesRegularExpression( '#<button type="button" role="tab"[^>]*data-aiwm-pick="' . $slug . '"[^>]*>' . preg_quote( esc_html( $app['name'] ), '#' ) . '</button>#', $page );
			foreach ( $app['steps'] as $step ) {
				$this->assertStringContainsString( '<li>' . Steps::step( $step ) . '</li>', $page );
			}
			$this->assertStringContainsString( '<div class="aiwm-qr" data-app="' . $slug . '"', $page, 'a QR code per app' );
		}
		$this->assertStringContainsString( '<li>' . esc_html( 'In your terminal run: claude mcp add --transport http aiwm ' . Server::url() ) . '</li>', $page );
		$this->assertStringContainsString( '<p class="aiwm-address-text" id="aiwm-addr" aria-label="Connector address">' . esc_html( Server::url() ) . '</p>', $page, 'the whole address, as text that wraps' );
		$this->assertStringNotContainsString( '<input id="aiwm-addr"', $page );
		$this->assertMatchesRegularExpression( '#<button type="button" class="aiwm-primary" data-aiwm-copy="[^"]+" data-aiwm-copied="Copied">Copy</button>#', $page );
		$this->assertSame( count( Steps::apps() ), substr_count( $page, '<svg width="160" height="160"' ) );
		$this->assertStringContainsString( 'aria-label="QR code that opens this connection on your phone"', $page );
		$this->assertStringContainsString( 'On your phone? Scan to open the steps for ChatGPT, Claude, Claude Code, Codex, Gemini, Grok, and Muse, or any other app, with the address ready to copy.<details class="aiwm-learn"><summary>Learn more</summary><p>ChatGPT, Claude, Gemini and Grok add connectors on the web first, then they work on the phone.</p></details>', $page, 'the caption names every app' );
		$this->assertSame( 1, $slot->get_call_count(), 'the roles slot is there, once' );
		$this->assertSame( 2, substr_count( $page, 'class="aiwm-app-row"' ) );
		foreach ( Connections::rows( $this->author ) as $row ) {
			$this->assertStringContainsString( 'May do', Connections::row_controls( $row ) );
			$this->assertStringContainsString( '<span class="aiwm-app-controls">' . Connections::row_controls( $row ) . '</span><span class="aiwm-app-disconnect">' . Connections::disconnect_button( $row ) . '</span>', $page );
		}
		foreach ( array( '>Let it publish</button>', 'Stop publishing', 'Publishing needs a reconnect', 'value="aiwm_publish_on"', 'value="aiwm_publish_off"' ) as $control ) {
			$this->assertStringNotContainsString( $control, $page, 'no publishing control in a row' );
		}
		$this->assertSame( 2, substr_count( $page, 'Never used' ) );
		$this->assertStringContainsString( 'value="aiwm_disconnect"', $page );
		$this->assertStringNotContainsString( 'More holds the rest', $page );
		$this->assertMatchesRegularExpression( '#<section id="more".*<summary>Your notes</summary>.*<summary>Add-ons</summary>.*<summary>Undo what an AI published</summary>#s', $page );
		$this->assertStringNotContainsString( 'class="aiwm-more-row"', $page, 'no agent-login page registered' );
		$this->assertStringContainsString( '<section id="more"', $page );
		$this->assertSame( 3, substr_count( $page, '<span class="aiwm-muted">Not installed</span>' ), 'each of our add-ons, none active' );
		$this->assertStringContainsString( 'No feature that keeps notes is switched on yet.', $page );
		$this->assertSame( count( Steps::apps() ), substr_count( $page, 'class="aiwm-qr-caption"' ), 'one caption with each code' );
		$this->assertStringNotContainsString( 'id="aiwm-features"', $page, 'the switches are for administrators' );
		$this->assertStringContainsString( 'id="aiwm-features"', $this->menu_page( $this->admin ) );
		$this->assertStringNotContainsString( 'Bring your AI to your site.', $page );
		$this->assertStringNotContainsString( '<script', $page );
		$this->assertStringNotContainsString( 'onclick', $page );
	}

	public function test_last_used_is_today_days_ago_or_never_used(): void {
		$this->assertSame( 'Never used', Connections::last_used( null ) );
		$this->assertSame( 'Last used today', Connections::last_used( gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertSame( 'Last used 3 days ago', Connections::last_used( gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ) );
		$this->assertSame( 'Last used 1 day ago', Connections::last_used( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	/** An address too long for a code shows no code and no caption claiming one. */
	public function test_no_qr_and_no_caption_when_the_address_is_too_long(): void {
		$this->grant( $this->author );
		$long = static fn( $url ) => $url . '/' . str_repeat( 'x', 220 );
		add_filter( 'home_url', $long );
		try {
			$this->assertSame( '', Steps::qr( 'muse' ) );
			$page  = $this->menu_page( $this->author );
			$first = $this->menu_page( $this->other );
		} finally {
			remove_filter( 'home_url', $long );
		}
		$this->assertStringNotContainsString( '<svg width="160"', $page );
		$this->assertStringNotContainsString( 'On your phone? Scan', $page );
		$this->assertStringNotContainsString( 'Scan the code', $first, 'nor on the first run' );
		$this->assertStringContainsString( 'Bring your AI to your site.', $first );
	}

	/** Memory counts the notes in the site's own tables; a store it cannot count shows no number, never 0. */
	public function test_memory_shows_a_real_count_or_no_number(): void {
		$this->grant( $this->author );
		$unknown = '<p>Notes your AI apps saved are kept on this site.</p><details class="aiwm-learn"><summary>Learn more</summary><p>Apps given memory when they connected can read and add to them. The Memory add-on adds Site memory to this menu, for notes your team approves, and Note storage sets where all notes are kept.</p></details>';
		$this->assertStringContainsString( $unknown, $this->menu_page( $this->author ), 'no feature keeps notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$this->assertStringContainsString( '0 notes your AI apps saved, kept on this site.', $this->menu_page( $this->author ), 'a measured zero is a zero' );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'one', 'two' ) as $body ) {
			$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'topics' => array() ), $body, $now, $now ) ) );
		}
		$this->assertStringContainsString( '<p>2 notes your AI apps saved, kept on this site.</p><details class="aiwm-learn"><summary>Learn more</summary><p>Apps given memory when they connected can read and add to them. The Memory add-on adds Site memory to this menu, for notes your team approves, and Note storage sets where all notes are kept.</p></details>', $this->menu_page( $this->author ) );
		$this->grant( $this->other );
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->other, array( 'topics' => array() ), 'theirs', $now, $now ) ) );
		$this->assertStringContainsString( '1 note your AI apps saved', $this->menu_page( $this->other ), 'only their own' );
		$this->assertStringContainsString( '2 notes your AI apps saved', $this->menu_page( $this->author ), 'not the other person\'s' );
		update_option( Stores::OPTION, array( Features::switch_key( 'notes' ) => 'gone-addon/store' ) );
		$page = $this->menu_page( $this->author );
		delete_option( Stores::OPTION );
		$this->assertStringContainsString( $unknown, $page );
		$this->assertDoesNotMatchRegularExpression( '#\d+ notes? your AI apps#', $page );
		$this->assertStringContainsString( 'href="#aiwm-notes">See notes</a>', $page, 'the notes list, whatever store' );
	}

	/** Your notes lists the viewer's own notes, newest first, with text, topics and date; or says there are none, or why not. */
	public function test_your_notes_lists_the_viewers_own_newest_first(): void {
		$this->grant( $this->author );
		$this->assertStringContainsString( '<summary>Your notes</summary><p>Your notes cannot be listed here.</p>', $this->menu_page( $this->author ), 'no feature keeps notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$empty = 'No notes yet. When an AI app saves a note, it shows here.';
		$this->assertStringContainsString( $empty, $this->menu_page( $this->author ), 'a measured empty list' );
		$this->assertStringNotContainsString( 'aiwm-notes-list', $this->menu_page( $this->author ) );

		$put = function ( int $owner, string $body, array $topics, string $updated ): void {
			$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $owner, array( 'topics' => $topics ), $body, $updated, $updated ) ) );
		};
		$put( $this->author, 'older <b>note</b>', array( 'garden' ), '2026-01-02 10:00:00' );
		$put( $this->author, 'newest note', array( 'cats', 'dogs' ), '2026-03-04 10:00:00' );
		$put( $this->author, 'no topics', array(), '2026-02-03 10:00:00' );
		$put( $this->other, 'the other user note', array(), '2026-04-05 10:00:00' );
		$page = $this->menu_page( $this->author );
		$this->assertStringNotContainsString( $empty, $page );
		$date = static fn( string $gmt ) => wp_date( (string) get_option( 'date_format' ), (int) strtotime( $gmt . ' UTC' ) );
		$this->assertStringContainsString(
			'<ul class="aiwm-notes-list"><li><p class="aiwm-note-text">newest note</p><p class="aiwm-muted">cats, dogs · ' . $date( '2026-03-04 10:00:00' ) . '</p></li>'
			. '<li><p class="aiwm-note-text">no topics</p><p class="aiwm-muted">' . $date( '2026-02-03 10:00:00' ) . '</p></li>'
			. '<li><p class="aiwm-note-text">older &lt;b&gt;note&lt;/b&gt;</p><p class="aiwm-muted">garden · ' . $date( '2026-01-02 10:00:00' ) . '</p></li></ul>',
			$page,
			'newest first, escaped'
		);
		$this->assertStringNotContainsString( 'the other user note', $page, 'only the viewer\'s own' );
		$this->assertStringNotContainsString( 'Showing your newest', $page );
		$this->assertStringContainsString( 'href="#aiwm-notes">See notes</a>', $page );

		// More than the list shows: the newest 50, and a line that says so.
		for ( $i = 0; $i < 48; ++$i ) {
			$put( $this->author, "bulk {$i}", array(), '2025-06-01 10:00:00' );
		}
		$page = $this->menu_page( $this->author );
		$this->assertSame( 50, substr_count( $page, '<p class="aiwm-note-text">' ) );
		$this->assertStringContainsString( 'Showing your newest 50.', $page );

		// A store this page does not read: no list, and no empty state claiming there are none.
		update_option( Stores::OPTION, array( Features::switch_key( 'notes' ) => 'gone-addon/store' ) );
		$page = $this->menu_page( $this->author );
		delete_option( Stores::OPTION );
		$this->assertStringContainsString( 'Your notes cannot be listed here.', $page );
		$this->assertStringNotContainsString( $empty, $page );
		$this->assertStringNotContainsString( 'aiwm-notes-list', $page );
	}

	/** Every row says whose account the app acts as; a folded row names its app and says when it connected and was used. */
	public function test_rows_say_who_they_act_as_and_when_each_connected(): void {
		global $wpdb;
		$old = $this->grant( $this->author, 'Muse' );
		$new = $this->grant( $this->author, 'Muse' );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'created_at' => '2026-12-04 05:17:00' ), array( 'id' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$name = get_userdata( $this->author )->display_name;
		$page = $this->menu_page( $this->author );
		$this->assertSame( 2, substr_count( $page, '<span class="aiwm-muted">Acts as ' . esc_html( $name ) . '</span>' ), 'the top row and the folded one, the viewer\'s own included' );
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( '2026-12-04 05:17:00 UTC' ) );
		$this->assertMatchesRegularExpression( '#<div class="aiwm-app-row aiwm-folded"><span class="aiwm-app-name">Muse<span class="aiwm-muted">Acts as ' . preg_quote( esc_html( $name ), '#' ) . '</span>(<a [^>]+>Reconnect Muse</a>)?</span><span class="aiwm-app-when">Connected ' . preg_quote( esc_html( $when ), '#' ) . '<br>Never used</span>#', $page );
		$this->assertStringContainsString( '>Disconnect all Muse</button>', $page, 'the group has Disconnect all' );
		// The other direction: a folded row that has been used says when.
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'last_used' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringContainsString( '<br>Last used today</span>', $this->menu_page( $this->author ) );
		// An administrator sees another person's row as acting as that person.
		$this->assertStringContainsString( 'Acts as ' . esc_html( $name ), $this->menu_page( $this->admin ) );
		$this->assertNotSame( $old, $new );
	}

	/** The Connect card says to check the Allow screen is signed in as the viewer, and answers a phone app's Client ID ask. */
	public function test_the_connect_card_says_who_it_connects_as(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->admin, 'Muse' );
		$line   = '<details class="aiwm-learn aiwm-connecting-as"><summary>Learn more</summary><p>This is your site&#039;s MCP address, the standard way AI apps reach a site. When the Allow screen (this site&#039;s own approval page) opens, check it says Signed in as <strong>%s</strong>. If a phone app asks for a Client ID, close that screen and connect from your computer.</p></details>';
		$author = get_userdata( $this->author )->display_name;
		$admin  = get_userdata( $this->admin )->display_name;
		$this->assertNotSame( $author, $admin );
		$this->assertStringContainsString( sprintf( $line, esc_html( $author ) ), $this->menu_page( $this->author ) );
		// The other direction: an administrator, whose page lists the author's row too, is told to check for themself.
		$page = $this->menu_page( $this->admin );
		$this->assertStringContainsString( sprintf( $line, esc_html( $admin ) ), $page );
		$this->assertStringNotContainsString( sprintf( $line, esc_html( $author ) ), $page );
	}

	/** The Your AI apps intro defines May do, and says why publishing can be off whatever it may do, once, while publishing is on. */
	public function test_the_apps_intro_defines_may_do_and_why_publishing_is_off(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->author, 'Claude' );
		$may     = 'May do: the most this app can do on your site. It saves as soon as you pick.';
		$more    = 'Each connection keeps what it was given when it connected, so two rows for one app can differ. A greyed role under May do is above what the app&#039;s person can do. Acts as: whose account the app uses. Only that person can widen what it does, not an administrator. To have an app act as you, connect it again while signed in as yourself.';
		$publish = 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish next to the app. No Let it publish? The app acts as someone else, and only they see it. Can&#039;t publish yet means its May do doesn&#039;t include publishing, or its switch is off.';
		$this->switch_feature( 'publish', true );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<section id="aiwm-apps" class="aiwm-card aiwm-apps" aria-labelledby="aiwm-apps-h"><div class="aiwm-title"><h2 id="aiwm-apps-h">Your AI apps</h2><p>' . $may . '</p><details class="aiwm-learn"><summary>Learn more</summary><p>' . $more . ' ' . $publish . '</p></details></div>', $page, 'one line, the rest behind Learn more (#175 designer)' );
		$this->assertSame( 1, substr_count( $page, $may ), 'once, not per row' );
		$this->assertSame( 2, substr_count( $this->menu_page( $this->admin ), 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish next to the app.' ), 'one story: the intro and Features say it in the same words' );
		$this->switch_feature( 'publish', false );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<p>' . $may . '</p><details class="aiwm-learn"><summary>Learn more</summary><p>' . $more . '</p></details>', $page );
		$this->assertStringNotContainsString( $publish, $page, 'publishing off site-wide: no Let it publish to press' );
	}

	/** Our add-ons say Installed, linked to their page, or Not installed. */
	public function test_addons_say_installed_or_not(): void {
		$this->grant( $this->admin );
		$page = $this->menu_page( $this->admin );
		foreach ( array( 'Memory', 'Note storage', 'Agent sign-in' ) as $name ) {
			$this->assertStringContainsString( '<li>' . $name . ' <span class="aiwm-muted">Not installed</span></li>', $page );
		}
		update_option( 'active_plugins', array( 'ai-with-me-memory/ai-with-me-memory.php', 'ai-with-me-store-posts/ai-with-me-store-posts.php' ) );
		( new ReflectionProperty( Menu::class, 'addons' ) )->setValue( null, array( Menu::STORE_POSTS => array( 'Note storage', 'manage_options', Menu::SLUG ) ) );
		$page = $this->menu_page( $this->admin );
		$this->assertStringContainsString( '<li><a href="#aiwm-notes">Memory</a> <span class="aiwm-muted">Installed</span></li>', $page );
		$this->assertStringContainsString( '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::STORE_POSTS ) ) . '">Note storage</a> <span class="aiwm-muted">Installed</span></li>', $page );
		$this->assertStringContainsString( '<li>Agent sign-in <span class="aiwm-muted">Not installed</span></li>', $page, 'the control: one still not installed' );
		$this->assertStringContainsString( '<li>Note storage <span class="aiwm-muted">Installed</span></li>', $this->menu_page( $this->author ), 'installed, but not a page an author may open' );
	}

	/** The Publishing switch links to the rows where what each app may do is set, instead of naming this page. */
	public function test_the_publishing_switch_links_to_the_rows(): void {
		$this->grant( $this->admin );
		$page = $this->menu_page( $this->admin );
		$this->assertMatchesRegularExpression( '#name="aiwm_features\[publish\]"[^<]*>[^<]*</label> +<a href="\#aiwm-apps">See whether each app can publish</a></td>#', $page );
		$this->assertSame( 1, substr_count( $page, 'See whether each app can publish' ), 'on the Publishing row only' );
		$this->assertStringContainsString( 'id="aiwm-apps"', $page );
		$this->assertStringNotContainsString( 'under AI With Me', $page );
	}

	/** Page B, with no connection: the three steps, the waiting line, the poll, and More. */
	public function test_page_b_shows_with_no_connection(): void {
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( 'Bring your AI to your site.', $page );
		$this->assertStringContainsString( 'Three steps. About a minute.', $page );
		$this->assertSame( 4, substr_count( $page, 'role="tab"' ) );
		foreach ( array( 'ChatGPT', 'Claude', 'Muse', 'Other' ) as $name ) {
			$this->assertMatchesRegularExpression( '#role="tab"[^>]*>' . $name . '</button>#', $page );
		}
		$this->assertStringContainsString( 'Paste this in <span data-aiwm-name>ChatGPT</span>, then come back here', $page );
		$this->assertStringContainsString( 'Connectors, then Add custom connector.', $page );
		$this->assertStringContainsString( '>Copy address</button>', $page );
		$this->assertStringContainsString( 'data-aiwm-toggle="aiwm-first-qr">Scan the code</button>', $page );
		$this->assertStringContainsString( '<h2>Allow it</h2><p class="aiwm-muted">You&#039;ll see an Allow screen. Choose what', $page );
		$this->assertStringNotContainsString( 'Tap Allow', $page );
		$this->assertStringContainsString( 'Waiting for <span data-aiwm-name>ChatGPT</span>… this page moves on by itself when it connects.', $page );
		$this->assertStringContainsString( 'data-aiwm-nonce="' . wp_create_nonce( 'aiwm_connected' ) . '"', $page );
		$this->assertStringContainsString( '<section id="more"', $page );
		$this->assertStringNotContainsString( 'Your AI apps remember you', $page );
		$this->grant( $this->other );
		$this->assertStringContainsString( 'Bring your AI to your site.', $this->menu_page( $this->author ), "someone else's connection" );
		$this->assertStringContainsString( 'Your AI apps remember you', $this->menu_page( $this->admin ), 'an administrator sees every connection' );
	}

	/** The poll answer, as the browser gets it: JSON, or -1 when the nonce check fails. */
	private function poll_as( int $user, ?string $nonce ): string {
		wp_set_current_user( $user );
		$_REQUEST = null === $nonce ? array() : array( '_ajax_nonce' => $nonce );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$die = static fn() => static function ( $message ) {
			throw new WPDieException( is_scalar( $message ) ? (string) $message : '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter( 'wp_die_ajax_handler', $die );
		ob_start();
		try {
			Connections::handle_connected();
		} catch ( WPDieException $e ) {
			$out = (string) ob_get_clean();
			return '' === $out ? $e->getMessage() : $out;
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die );
			$_REQUEST = array();
		}
		ob_end_clean();
		$this->fail( 'The poll did not end.' );
	}

	public function test_the_poll_says_false_then_true_and_needs_its_nonce(): void {
		wp_set_current_user( $this->author );
		$nonce = wp_create_nonce( 'aiwm_connected' );
		$this->assertSame( '{"success":true,"data":{"connected":false}}', $this->poll_as( $this->author, $nonce ) );
		$this->grant( $this->author );
		$this->assertSame( '{"success":true,"data":{"connected":true}}', $this->poll_as( $this->author, $nonce ) );
		$this->assertSame( '-1', $this->poll_as( $this->author, null ), 'no nonce' );
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $sub );
		$this->assertSame( '{"success":false}', $this->poll_as( $sub, wp_create_nonce( 'aiwm_connected' ) ), 'cannot edit posts' );
	}

	/** The phone steps page: each app's steps, the address and Copy, noindex, and nothing about the viewer. */
	/** Each app's first step as its help pages give it today; web-only paths say so, and two apps carry a note. */
	public function test_app_steps_match_the_checked_paths(): void {
		$apps = Steps::apps();
		$this->assertSame( 'In Muse, ask: "Create a custom connector for ' . Server::url() . '"', $apps['muse']['steps'][0] );
		$this->assertSame( 'In Claude on the web or desktop, open Settings, then Connectors, then Add custom connector.', $apps['claude']['steps'][0] );
		$this->assertSame( 'In ChatGPT (on the web), open Settings, then Apps and Connectors, turn on Developer mode, then Create.', $apps['chatgpt']['steps'][0] );
		$this->assertSame( 'On grok.com (on the web), open Connectors, then New Connector, then Custom.', $apps['grok']['steps'][0] );
		$this->assertSame( 'On gemini.google.com, open Apps, then add a custom app with the address below.', $apps['gemini']['steps'][0] );
		$this->assertSame( 'Anthropic&#039;s AI app, on the web, desktop and phone. Once added on the web, it shows in the phone app.', esc_html( $apps['claude']['note'] ) );
		$this->assertSame( 'Web only; then it works in the Gemini phone app.', $apps['gemini']['note'] );
		// Codex, checked on codex-cli 0.170.0: the real address in a code span, then login, which opens the Allow screen.
		$this->assertSame( array( 'In a terminal, run: `codex mcp add ai-with-me --url ' . Server::url() . '`', "Run `codex mcp login ai-with-me`. A browser opens this site: sign in and you'll see an Allow screen.", 'Pick what Codex may do. Done.' ), $apps['codex']['steps'] );
		$this->assertNull( $apps['codex']['hint'], 'a terminal app: not on the first run' );
		$this->assertSame( 'In a terminal, run: <code>codex mcp add ai-with-me --url ' . esc_html( Server::url() ) . '</code>', Steps::step( $apps['codex']['steps'][0] ) );
		$this->assertSame( 'a &lt;b&gt; <code>&lt;i&gt;</code>', Steps::step( 'a <b> `<i>`' ), 'escaped before the code span' );
		$this->assertArrayNotHasKey( 'note', $apps['muse'], 'Muse is not Meta\'s: its tab names no maker (#153)' );
		$this->assertSame( "Anthropic's coding tool, in a terminal.", $apps['claude-code']['note'] );
		$this->assertSame( "OpenAI's coding tool, in a terminal.", $apps['codex']['note'] );
		foreach ( $apps as $slug => $app ) {
			$this->assertStringNotContainsString( 'tap Allow', implode( ' ', $app['steps'] ), $slug );
			$this->assertStringNotContainsString( 'click Allow', implode( ' ', $app['steps'] ), $slug );
		}
		$codex = Steps::page( 'codex' );
		$this->assertStringContainsString( '<ol class="aiwm-steps" data-app="codex"><li>In a terminal, run: <code>codex mcp add ai-with-me --url ' . esc_html( Server::url() ) . '</code></li>', $codex );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="codex">OpenAI&#039;s coding tool, in a terminal.</p>', $codex );
		foreach ( $apps as $slug => $app ) {
			$this->assertCount( 3, $app['steps'], $slug );
			$this->assertDoesNotMatchRegularExpression( '/\b(Plus|Pro|Free|Team|Enterprise) plan/i', implode( ' ', $app['steps'] ), 'no plan claims' );
		}
		$this->assertArrayNotHasKey( 'note', $apps['chatgpt'] );
		// The notes show under the steps, on the steps page and the Connect card, each only with its own app.
		$gemini = Steps::page( 'gemini' );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="gemini">Web only; then it works in the Gemini phone app.</p>', $gemini );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="claude" hidden>', $gemini );
		$this->grant( $this->author );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="gemini" hidden>Web only; then it works in the Gemini phone app.</p>', $this->menu_page( $this->author ) );
	}

	/** The apps read A to Z by name, Other last, and the first is the one chosen on both pages. */
	public function test_apps_are_a_to_z_and_the_first_is_chosen(): void {
		$names = array_column( Steps::apps(), 'name' );
		$this->assertSame( array( 'ChatGPT', 'Claude', 'Claude Code', 'Codex', 'Gemini', 'Grok', 'Muse', 'Other' ), $names );
		$named = array_slice( $names, 0, -1 );
		$sorted = $named;
		usort( $sorted, 'strcasecmp' );
		$this->assertSame( $sorted, $named, 'A to Z, ignoring case' );
		$first_run = $this->menu_page( $this->author );
		$this->assertMatchesRegularExpression( '#<div role="tablist"[^>]*><button type="button" role="tab" class="aiwm-pill" aria-selected="true" data-aiwm-pick="chatgpt"#', $first_run );
		$this->assertStringContainsString( '<p class="aiwm-muted" data-app="chatgpt">', $first_run );
		$this->assertStringContainsString( '<p class="aiwm-muted" data-app="muse" hidden>', $first_run );
		$this->grant( $this->author );
		$card = $this->menu_page( $this->author );
		$this->assertMatchesRegularExpression( '#<div role="tablist"[^>]*><button type="button" role="tab" class="aiwm-pill" aria-selected="true" data-aiwm-pick="chatgpt"#', $card );
		$this->assertSame( 1, preg_match_all( '#<ol class="aiwm-steps" data-app="([a-z-]+)">#', $card, $open ) );
		$this->assertSame( array( 'chatgpt' ), $open[1], 'the chosen pill\'s steps are the ones showing' );
		$this->assertStringContainsString( '<ol class="aiwm-steps" data-app="muse" hidden>', $card );
	}

	public function test_steps_page_renders_each_app_with_nothing_private(): void {
		$this->grant( $this->admin );
		wp_set_current_user( $this->admin );
		$user  = get_userdata( $this->admin );
		$apps  = Steps::apps();
		$page  = fn( string $app ) => Steps::route( array( 'REQUEST_URI' => '/?aiwm_steps=1&app=' . $app ), array( 'aiwm_steps' => '1', 'app' => $app ) );
		$shown = static function ( string $body ): array {
			preg_match_all( '#<ol class="aiwm-steps" data-app="([a-z-]+)">#', $body, $open );
			preg_match_all( '#<a class="aiwm-pill" href="[^"]+" data-aiwm-pick="([a-z-]+)"[^>]*aria-current="page"#', $body, $current );
			return array( $open[1], $current[1] );
		};
		$this->assertSame( array( 'chatgpt', 'claude', 'claude-code', 'codex', 'gemini', 'grok', 'muse', 'other' ), array_keys( $apps ) );
		foreach ( $apps as $slug => $app ) {
			$url = Steps::url( $slug );
			$this->assertSame( home_url( '/?aiwm_steps=1&app=' . $slug ), $url );
			$reply = $page( $slug );
			$this->assertNotNull( $reply );
			$this->assertSame( 200, $reply->status );
			$this->assertSame( 'noindex', $reply->headers['X-Robots-Tag'] );
			$this->assertStringContainsString( '<meta name="robots" content="noindex">', $reply->body );
			// A pill per app, each a real link to its own whitelisted page, and the one in the URL chosen.
			foreach ( $apps as $other => $one ) {
				$this->assertStringContainsString( '<a class="aiwm-pill" href="' . esc_url( Steps::url( $other ) ) . '" data-aiwm-pick="' . $other . '" data-aiwm-label="' . esc_attr( $one['name'] ) . '"', $reply->body );
			}
			$this->assertSame( 1, substr_count( $reply->body, 'aria-current="page"' ) );
			$this->assertSame( array( array( $slug ), array( $slug ) ), $shown( $reply->body ), 'its steps showing, its pill current' );
			foreach ( $app['steps'] as $step ) {
				$this->assertStringContainsString( '<li>' . Steps::step( $step ) . '</li>', $reply->body );
			}
			$this->assertStringContainsString( '<p class="aiwm-address-text" id="aiwm-addr">' . esc_html( Server::url() ) . '</p><button type="button" class="aiwm-primary" data-aiwm-copy="' . esc_attr( Server::url() ) . '" data-aiwm-copied="Copied">Copy</button>', $reply->body, 'the address and Copy, right after the steps' );
			$this->assertStringContainsString( 'assets/admin.css', $reply->body );
			$this->assertStringContainsString( 'assets/admin.js', $reply->body );
			foreach ( array( $user->user_login, $user->user_email, $user->display_name, 'nonce', 'token', 'grant' ) as $private ) {
				$this->assertStringNotContainsString( $private, $reply->body, $slug );
			}
		}
		foreach ( array( 'x', '"><script>', '' ) as $bad ) {
			$body = $page( $bad )->body;
			$this->assertSame( array( array( 'other' ), array( 'other' ) ), $shown( $body ), 'an unknown or missing app shows Other' );
			$this->assertStringNotContainsString( '<script>', $body );
		}
		$this->assertNull( Steps::route( array( 'REQUEST_URI' => '/' ), array() ), 'any other request' );
		$this->assertNull( Steps::route( array( 'REQUEST_URI' => '/some-page/?aiwm_steps=1' ), array( 'aiwm_steps' => '1' ) ), 'only at the home page' );
	}

	public function test_old_tab_addresses_redirect(): void {
		foreach ( array(
			'connect'  => Menu::url(),
			'notes'    => Menu::url() . '#more',
			'addons'   => Menu::url() . '#more',
			'nonsense' => Menu::url(),
		) as $tab => $to ) {
			$_GET['tab'] = $tab;
			try {
				Menu::redirect_tab();
				$this->fail( "No redirect for {$tab}." );
			} catch ( Aiwm_Redirected $r ) {
				$this->assertSame( $to, $r->getMessage() );
			} finally {
				unset( $_GET['tab'] );
			}
		}
		Menu::redirect_tab();
		$this->assertTrue( true, 'no tab, no redirect' );
	}

	public function test_assets_enqueue_only_on_the_page(): void {
		foreach ( array( 'index.php', 'edit.php', 'ai-with-me_page_aiwm-notes-page' ) as $hook ) {
			Menu::enqueue( $hook );
			$this->assertFalse( wp_style_is( 'aiwm-admin' ) || wp_script_is( 'aiwm-admin' ), $hook );
		}
		Menu::enqueue( 'toplevel_page_ai-with-me' );
		$this->assertTrue( wp_style_is( 'aiwm-admin' ) && wp_script_is( 'aiwm-admin' ) );
		wp_dequeue_style( 'aiwm-admin' );
		wp_dequeue_script( 'aiwm-admin' );
		$this->assertFileExists( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertFileExists( dirname( AIWM_FILE ) . '/assets/admin.js' );
	}

	/** More links an add-on page only once it is registered, and keeps the publish record behind Undo. */
	/** A released add-on that still puts its page under Settings: More finds it, it leaves the sidebar, and still loads. */
	public function test_an_addon_page_under_settings_is_found_hidden_and_still_loads(): void {
		global $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page, $admin_page_hooks;
		$saved = array( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page, $admin_page_hooks );
		$cb    = static function () {
			add_options_page( 'AI With Me: Agent sign-in', 'AI With Me: Agent sign-in', 'manage_options', Menu::AGENT_LOGIN, '__return_null' );
			add_options_page( 'Some other plugin', 'Some other plugin', 'manage_options', 'some-other-plugin', '__return_null' );
		};
		try {
			wp_set_current_user( $this->admin );
			$menu = $_registered_pages = $_parent_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$submenu          = array( 'options-general.php' => array() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$admin_page_hooks = array( 'options-general.php' => 'settings' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- as wp-admin/menu.php sets it.
			add_action( 'admin_menu', $cb );
			do_action( 'admin_menu' );
			$pagenow     = 'options-general.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$plugin_page = Menu::AGENT_LOGIN; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertSame( 'settings_page_' . Menu::AGENT_LOGIN, get_plugin_page_hook( Menu::AGENT_LOGIN, 'options-general.php' ), 'its address loads' );
			Menu::hide_addons();
			$settings = array_column( $submenu['options-general.php'], 2 );
			$this->assertNotContains( Menu::AGENT_LOGIN, $settings, 'out of the Settings sidebar' );
			$this->assertContains( 'some-other-plugin', $settings, 'the control: a page More does not name stays where it is' );
			$pagenow = $plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->grant( $this->admin );
			$page = $this->menu_page( $this->admin );
			$url  = esc_url( admin_url( 'options-general.php?page=' . Menu::AGENT_LOGIN ) );
			$this->assertStringContainsString( '<a class="aiwm-more-row" href="' . $url . '">Agent sign-in<span>For an AI that opens your site in its own browser, instead of connecting as an app.</span></a>', $page );
			$this->assertStringContainsString( '<li><a href="' . $url . '">Agent sign-in</a> <span class="aiwm-muted">Installed</span></li>', $page, 'listed under Add-ons as installed, by its registered page' );
			$this->assertStringNotContainsString( 'Browser sign-in', $page, 'one name for the sign-in add-on: the add-on calls itself Agent sign-in' );
			$this->assertStringNotContainsString( 'some-other-plugin', $page );
			$this->assertStringNotContainsString( 'class="aiwm-more-row"', $this->menu_page( $this->author ), 'not for someone who cannot open it' );
		} finally {
			remove_action( 'admin_menu', $cb );
			list( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page, $admin_page_hooks ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_more_links_what_exists(): void {
		global $submenu;
		$saved = $submenu;
		try {
			$submenu = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				Menu::SLUG => array(
					array( 'AI With Me', 'edit_posts', Menu::SLUG ),
					array( 'Agent sign-in', 'manage_options', Menu::AGENT_LOGIN ),
					array( 'Note storage', 'manage_options', Menu::STORE_POSTS ),
					array( 'Memory', 'edit_posts', Menu::MEMORY ),
				),
			);
			Menu::collect_addons();
			$this->grant( $this->admin );
			$page = $this->menu_page( $this->admin );
		} finally {
			$submenu = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		$this->assertMatchesRegularExpression( '#<summary>Add-ons</summary>.*<a class="aiwm-more-row" href="' . preg_quote( esc_url( admin_url( 'admin.php?page=' . Menu::AGENT_LOGIN ) ), '#' ) . '">Agent sign-in<span>[^<]+</span></a><details id="aiwm-undo">.*<summary>Features</summary>#s', $page );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::STORE_POSTS ) ) . '">Note storage</a></p></details>', $page );
		$this->assertStringContainsString( 'href="#aiwm-notes">See notes</a>', $page, 'the core list, even with a Memory page' );
		$this->assertStringContainsString( 'https://ai-with-me.com/add-ons/', $page );
		$this->assertStringContainsString( 'Nothing an AI app published is listed yet.', $page );
		$this->assertStringContainsString( '<summary>Undo what an AI published</summary><p>Posts an app published itself. A post made from a team note in Site memory is listed there instead.</p>', $page, 'it says what it lists, records or none (#174)' );
	}

	public function test_health_tests_are_registered(): void {
		$tests = apply_filters(
			'site_status_tests',
			array(
				'direct' => array(),
				'async'  => array(),
			)
		);
		$this->assertArrayHasKey( 'aiwm_authorization_header', $tests['direct'] );
		$this->assertArrayHasKey( 'aiwm_discovery', $tests['direct'] );

		$sent = array();
		$fake = null;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$sent, &$fake ) {
				$sent[] = array( $url, $args );
				return $fake;
			},
			10,
			3
		);
		$run = static fn( string $id ) => call_user_func( $tests['direct'][ $id ]['test'] );

		// The header arrives: the 401 names the token as invalid.
		$fake = array(
			'response' => array( 'code' => 401 ),
			'headers'  => array( 'www-authenticate' => 'Bearer realm="mcp", error="invalid_token", resource_metadata="x"' ),
			'body'     => '',
		);
		$this->assertSame( 'good', $run( 'aiwm_authorization_header' )['status'] );
		list( $url, $args ) = end( $sent );
		$this->assertSame( Server::url(), $url );
		$this->assertMatchesRegularExpression( '/^Bearer \S+$/', $args['headers']['Authorization'] );
		$this->assertNull( Tokens::validate_access( substr( $args['headers']['Authorization'], 7 ) ), 'never a real token' );
		$this->assertEmpty( $args['cookies'] ?? array(), 'no cookies, so no signed-in user' );

		// The header is stripped: a 401 with no error names the .htaccess line.
		$fake   = array(
			'response' => array( 'code' => 401 ),
			'headers'  => array( 'www-authenticate' => 'Bearer realm="mcp", resource_metadata="x"' ),
			'body'     => '',
		);
		$result = $run( 'aiwm_authorization_header' );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( esc_html( 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]' ), $result['description'] );

		// A 401 that is not our challenge (another plugin locking down REST) is unknown, never a stripped header.
		foreach ( array( 'Basic realm="site"', 'Bearer realm="other"', '' ) as $other ) {
			$fake   = array(
				'response' => array( 'code' => 401 ),
				'headers'  => array( 'www-authenticate' => $other ),
				'body'     => '',
			);
			$result = $run( 'aiwm_authorization_header' );
			$this->assertSame( 'recommended', $result['status'], $other );
			$this->assertStringNotContainsString( 'RewriteRule', $result['description'], $other );
		}

		// The loopback failed: unknown, never reported as a stripped header.
		$fake   = new WP_Error( 'http_request_failed', 'cURL error 7' );
		$result = $run( 'aiwm_authorization_header' );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringNotContainsString( 'RewriteRule', $result['description'] );

		// Discovery: JSON with our issuer is good; anything else advises on permalinks and /.well-known/.
		$fake = array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'issuer' => \AIWithMe\OAuth\Metadata::issuer() ) ),
		);
		$this->assertSame( 'good', $run( 'aiwm_discovery' )['status'] );
		$this->assertStringContainsString( '/.well-known/oauth-authorization-server', end( $sent )[0] );
		$fake   = array(
			'response' => array( 'code' => 404 ),
			'headers'  => array(),
			'body'     => '<html>Not found</html>',
		);
		$result = $run( 'aiwm_discovery' );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( '/.well-known/', $result['description'] );
		// The CloudPanel case: its default nginx block, and the exact replacement that lets discovery through.
		$this->assertStringContainsString( 'CloudPanel', $result['description'] );
		$this->assertStringContainsString( esc_html( 'location ~ /.well-known { auth_basic off; allow all; }' ), $result['description'] );
		$this->assertStringContainsString( esc_html( 'location ^~ /.well-known/acme-challenge/ { auth_basic off; allow all; }' ), $result['description'] );
		$this->assertStringContainsString( 'nginx -t', $result['description'] );
		$this->assertStringContainsString( '/.well-known/ai-catalog.json', $result['description'], 'the catalog needs the same /.well-known/ route' );
		$this->assertStringNotContainsString( "\u{2014}", $result['description'], 'no em dash' );
		$fake = new WP_Error( 'http_request_failed', 'timeout' );
		$this->assertSame( 'recommended', $run( 'aiwm_discovery' )['status'] );
	}

	public function test_discovery_on_plain_permalinks_also_tries_the_path_append_form(): void {
		$answers = array();
		$asked   = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$answers, &$asked ) {
				$asked[] = $url;
				$json    = $answers[ $url ] ?? false;
				return array(
					'response' => array( 'code' => $json ? 200 : 404 ),
					'headers'  => array(),
					'body'     => $json ? wp_json_encode( array( 'issuer' => \AIWithMe\OAuth\Metadata::issuer() ) ) : 'Not found',
				);
			},
			10,
			3
		);

		$this->set_permalink_structure( '' );
		$root   = home_url( '/.well-known/oauth-authorization-server/index.php' );
		$append = home_url( '/index.php/.well-known/oauth-authorization-server' );
		$this->assertSame( home_url( '/index.php' ), \AIWithMe\OAuth\Metadata::issuer() );

		// The root form fails and the path-append form answers: good.
		$answers = array( $append => true );
		$this->assertSame( 'good', Health::discovery()['status'] );
		$this->assertSame( array( $root, $append ), $asked );

		// Both fail: critical, naming the root form.
		$answers = array();
		$asked   = array();
		$result  = Health::discovery();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( array( $root, $append ), $asked );

		// The control: on pretty permalinks there is no path-append form, so a failed root form alone is critical.
		$this->set_permalink_structure( '/%postname%/' );
		$asked   = array();
		$answers = array( $append => true );
		$this->assertSame( 'critical', Health::discovery()['status'] );
		$this->assertCount( 1, $asked );
	}

	public function test_feature_switch_needs_admin_and_nonce(): void {
		$this->add_feature( self::addon_feature() );
		$this->assertFalse( Features::is_on( 'notes' ) );
		$on = array(
			'aiwm_features' => array(
				'read'  => '1',
				'notes' => '1',
			),
		);

		// An author with a valid nonce is refused by the capability check.
		try {
			$this->post_as( $this->author, 'handle_features', $on, 'aiwm_features' );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( get_option( Features::OPTION ) );
		}
		// An administrator without the nonce is refused.
		try {
			$this->post_as( $this->admin, 'handle_features', $on );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( get_option( Features::OPTION ) );
		}

		$this->post_as( $this->admin, 'handle_features', $on, 'aiwm_features' );
		$this->assertTrue( Features::is_on( 'notes' ) );
		$this->assertTrue( Features::is_on( 'read' ) );
		$this->assertFalse( Features::is_on( 'drafts' ), 'an unticked box switches its feature off' );
		$saved = get_option( Features::OPTION );
		$this->assertTrue( $saved[ Features::switch_key( 'notes' ) ] );
		$this->assertFalse( $saved[ Features::switch_key( 'images' ) ] );

		// The section shows for administrators only, with each add-on's plugin name.
		$page = $this->page_as( $this->admin );
		$this->assertStringContainsString( 'name="aiwm_features[notes]"', $page );
		$this->assertStringContainsString( 'Save and recall &lt;notes&gt; on this site.', $page );
		$this->assertStringNotContainsString( 'aiwm_features[', $this->page_as( $this->author ) );
	}
}

/** Thrown in place of a redirect, so a handler's exit is never reached. */
class Aiwm_Redirected extends Exception {}
