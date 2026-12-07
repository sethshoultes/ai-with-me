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

	/** The page as $user, on $tab (?tab=), or the tab it opens on. */
	private function page_as( int $user, string $tab = '' ): string {
		wp_set_current_user( $user );
		$_GET['tab'] = $tab;
		ob_start();
		Menu::render();
		unset( $_GET['tab'] );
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
		$this->assertNull( $col( 'publish_on', $muse[1] ), 'raised into publishing by its person: still closed until Let it publish (#288)' );
		$this->assertSame( 'drafts', $col( 'role', end( $muse ) ), 'the top row is untouched' );
		$this->assertNull( $col( 'publish_on', end( $muse ) ) );

		$page = $this->page_as( $this->author );
		$this->assertSame( 3, substr_count( $page, 'class="aiwm-app-row"' ), 'one top row per name' );
		$this->assertSame( 4, substr_count( $page, 'class="aiwm-app-row aiwm-folded"' ) );
		$this->assertStringContainsString( '<details class="aiwm-fold"><summary>4 older connections</summary>', $page );
		$this->assertSame( 7, substr_count( $page, 'value="aiwm_role"' ), 'a May do per client' );
		$this->assertSame( 7, substr_count( $page, 'value="aiwm_disconnect"' ), 'a Disconnect per client' );
		$this->assertSame( 1, substr_count( $page, 'value="aiwm_disconnect_all"' ) );
		$this->assertStringContainsString( '<span class="aiwm-ask-text">This ends all 5 Muse connections. Your notes stay. To connect again, use AI With Me in Muse, or Connect an AI app.</span>', $page );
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

	/**
	 * A connection missing a tool it would get by connecting again gets Reconnect (#228): for its own person, a button
	 * that ends this connection so the app signs in again with the Allow screen; for anyone else, who can.
	 */
	public function test_a_row_that_needs_a_reconnect_ends_it_for_its_own_person(): void {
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
		// The visible text names the tools a reconnect would add, by their labels (#174, #188).
		$button_for = static fn( string $tools ): string => '<button type="submit" class="aiwm-reconnect">Reconnect to add ' . esc_html( $tools ) . '</button>';
		$button     = $button_for( 'Remember a <note>' );

		// Approved while acme/remember was not destructive; it is now.
		$stale = Tokens::create_grant( $client, $this->author, $change( 'acme/remember', array( 'destructive' => false ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$page  = $this->page_as( $this->author );
		$this->assertSame( 1, substr_count( $page, $button ) );
		$this->assertStringContainsString( 'value="aiwm_reconnect"', $page );
		$this->assertStringContainsString( '<summary class="aiwm-reconnect">Reconnect to add ' . esc_html( 'Remember a <note>' ) . '</summary><span class="aiwm-ask-text">' . esc_html( "This ends this Claude connection. Then use AI With Me in the app. If it doesn't ask you to sign in, remove and add its connector again. Signing in shows the Allow screen, where you choose what it may do and its memory." ) . '</span>', $page, 'asked on the page, like Disconnect (#233)' );
		// A second connection of the same app, just as stale: the newest row has Reconnect, the folded one doesn't (#221).
		$newest = Tokens::create_grant( $client, $this->author, $change( 'acme/remember', array( 'destructive' => false ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$twice  = $this->page_as( $this->author );
		$this->assertStringContainsString( 'aiwm-folded', $twice, 'control: the older one is folded' );
		$this->assertSame( 1, substr_count( $twice, 'name="action" value="aiwm_reconnect"' ), 'Reconnect once per app, not on every row' );

		// Approved from another provider, on another person's row.
		Tokens::create_grant( $client, $this->other, $change( 'ai-with-me/site-info', array( 'provider' => 'someone-else' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		$this->assertStringContainsString( $button_for( wp_get_ability( 'ai-with-me/site-info' )->get_label() ), $this->page_as( $this->other ) );

		// An administrator sees whose row it is and who can reconnect it, by display name, never a button that would end it.
		wp_update_user(
			array(
				'ID'           => $this->author,
				'display_name' => 'Ada Author',
			)
		);
		Tokens::create_grant( $client, $this->admin, $all, \AIWithMe\OAuth\Ceiling::highest( $this->admin ) );
		$page = $this->page_as( $this->admin );
		$this->assertStringNotContainsString( 'class="aiwm-reconnect"', $page, 'the admin\'s own row needs none, and others\' rows get no button' );
		$this->assertStringContainsString( '<span class="aiwm-muted">' . esc_html( "Connected by Ada Author. Only Ada Author can reconnect it. Until then it can't use Remember a <note>." ) . '</span>', $page );
		$this->assertStringNotContainsString( 'Connected by ' . get_userdata( $this->author )->user_login, $page, 'the display name, never the login' );
		$this->assertStringNotContainsString( 'Connected by', $this->page_as( $this->author ), 'never on the viewer\'s own rows' );

		// A switched-off feature is not offered by reconnecting, so it never asks.
		$this->switch_feature( 'notes', false );
		$this->assertStringNotContainsString( 'Reconnect to add', $this->page_as( $this->author ), 'a switched-off feature' );
		$this->switch_feature( 'notes', true );

		// Pressing it ends that connection only, and the page says what happens next.
		$to = $this->post_as( $this->author, 'handle_reconnect', array( 'grant_id' => (string) $newest ), 'aiwm_reconnect_' . $newest );
		$this->assertStringContainsString( 'aiwm_done=reconnect', $to );
		$this->assertFalse( self::live( $newest ) );
		$this->assertFalse( self::live( $stale ), 'and the same registration\'s older one, as Disconnect does, so no old token skips the Allow screen' );
		$_GET['aiwm_done'] = 'reconnect';
		ob_start();
		Connections::notice();
		unset( $_GET['aiwm_done'] );
		$this->assertStringContainsString( esc_html( "Now use AI With Me in the app. If it doesn't ask you to sign in, remove and add its connector again." ), (string) ob_get_clean() );
		// Someone else can't end it through Reconnect.
		$theirs = Tokens::create_grant( $client, $this->other, $all, \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		$this->expectException( WPDieException::class );
		$this->post_as( $this->author, 'handle_reconnect', array( 'grant_id' => (string) $theirs ), 'aiwm_reconnect_' . $theirs );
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

	private function menu_page( int $user, string $tab = '' ): string {
		wp_set_current_user( $user );
		$_GET['tab'] = $tab;
		ob_start();
		Menu::render();
		unset( $_GET['tab'] );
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
			$this->assertStringContainsString( '<strong>Notes</strong>: notes are kept in this site&#039;s database.</p>', $this->menu_page( $this->admin, 'memory' ) );
			// GitHub is named only while its add-on is active and not already chosen, never beside a line that contradicts it (#208).
			$move = 'Notes can move to GitHub once you turn that on in Settings, AI With Me: GitHub.';
			$this->assertStringNotContainsString( 'GitHub', $this->menu_page( $this->admin, 'memory' ), 'no GitHub store add-on' );
			$p->setValue( null, $was + array( 'ai-with-me-store-github/github' => Aiwm_Other_Memory_Store::class ) );
			$this->assertStringContainsString( $move, $this->menu_page( $this->admin, 'memory' ), 'the add-on is active' );
			update_option( Stores::OPTION, array( $key => 'ai-with-me-store-github/github' ) );
			$page = $this->menu_page( $this->admin, 'memory' );
			$this->assertStringContainsString( 'notes are kept in ai-with-me-store-github/github.', $page );
			$this->assertStringNotContainsString( $move, $page, 'already chosen' );
			$this->assertStringNotContainsString( 'this site&#039;s database', $page );
			delete_option( Stores::OPTION );
			$p->setValue( null, $was );
			$p->setValue( null, $was + array( 'real-addon/store' => Aiwm_Other_Memory_Store::class ) );
			update_option( Stores::OPTION, array( $key => 'real-addon/store' ) );
			$this->assertStringContainsString( 'notes are kept in real-addon/store.', $this->menu_page( $this->admin, 'memory' ) );
			update_option( Stores::OPTION, array( $key => 'gone-addon/store' ) );
			$page = $this->menu_page( $this->admin, 'memory' );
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
			$this->assertStringContainsString( '>AI note storage</a>', $this->menu_page( $this->admin, 'more' ), 'More links to it' );
			$this->assertStringNotContainsString( '>AI note storage</a>', $this->menu_page( $this->author, 'more' ), 'not for someone who cannot open it' );
			wp_set_current_user( $this->admin );
			add_submenu_page( Menu::SLUG, 'Files', 'Files', 'manage_options', 'edit.php?post_type=aiwm_note' );
			Menu::collect_addons();
			Menu::hide_addons();
			$this->assertSame( array(), $submenu[ Menu::SLUG ], 'neither the add-ons nor a copy of the page itself' );
			$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'edit.php?post_type=aiwm_note' ) ) . '">Files</a>', $this->menu_page( $this->admin, 'more' ) );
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
	public function test_page_a_is_in_tabs_connect_apps_memory_and_more(): void {
		$slot = new MockAction();
		add_action( 'aiwm_connect_card_roles', array( $slot, 'action' ) );
		// Both rows with Let it publish pressed: a new grant starts closed (#288).
		foreach ( array( 'Muse', 'Claude' ) as $app ) {
			$this->assertTrue( Connections::open_publishing( $this->grant( $this->author, $app ), $this->author ) );
		}
		// One tab at a time, each a plain link; with apps, Your AI apps opens first (#176).
		$page    = $this->menu_page( $this->author );
		$connect = $this->menu_page( $this->author, 'connect' );
		$memory  = $this->menu_page( $this->author, 'memory' );
		$more    = $this->menu_page( $this->author, 'more' );
		$this->assertStringContainsString( '<h1>AI With Me</h1>', $page );
		$this->assertStringContainsString( 'Your AI apps remember you and work on this site.', $page );
		$tab = static fn( string $id, string $label, bool $open = false ): string => '<a class="aiwm-tab" href="' . esc_url( Menu::url( $id ) ) . '"' . ( $open ? ' aria-current="page"' : '' ) . '>' . $label . '</a>';
		$this->assertStringContainsString( '<nav class="aiwm-tabs" aria-label="AI With Me sections">' . $tab( 'connect', 'Connect an AI app' ) . $tab( 'apps', 'Your AI apps', true ) . $tab( 'memory', 'Memory' ) . $tab( 'more', 'More' ) . '</nav>', $page );
		$this->assertStringContainsString( $tab( 'connect', 'Connect an AI app', true ), $connect );
		$this->assertStringContainsString( $tab( 'features', 'Settings' ), $this->menu_page( $this->admin ), 'an administrator also has Settings' );
		$this->assertStringNotContainsString( 'id="connect"', $page, 'only the open tab is on the page' );
		$page = $connect;
		$this->assertStringContainsString( 'Pick your app. It connects as whoever signs in on the Allow screen.', $page );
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
		$this->assertStringContainsString( 'On your phone? Scan to open the steps for <span data-aiwm-name>ChatGPT</span>, with <span data-aiwm-copyable data-plain="the address" data-with-id="the address and Client ID">the address</span> ready to copy.<details class="aiwm-learn"><summary>Learn more</summary><p>ChatGPT, Claude, Gemini and Grok add connectors on the web first, then they work on the phone.</p></details>', $page, 'the caption names the picked app and what its steps page has ready to copy, which the picker rewrites (#276)' );
		$this->assertSame( 1, $slot->get_call_count(), 'the roles slot is there, once' );
		$this->assertSame( count( Steps::apps() ), substr_count( $page, 'class="aiwm-qr-caption"' ), 'one caption with each code' );
		$this->assertStringNotContainsString( 'Bring your AI to your site.', $page );
		$page = $this->menu_page( $this->author );
		$this->assertSame( 2, substr_count( $page, 'class="aiwm-app-row"' ) );
		foreach ( Connections::rows( $this->author ) as $row ) {
			$this->assertStringContainsString( 'May do', Connections::row_controls( $row ) );
			$this->assertStringContainsString( '<span class="aiwm-app-controls">' . Connections::row_controls( $row ) . '</span><span class="aiwm-app-disconnect">' . Connections::reconnect_button( $row ) . Connections::disconnect_button( $row ) . '</span>', $page );
		}
		foreach ( array( '>Let it publish</button>', 'Publishing needs a reconnect', 'value="aiwm_publish_on"', 'value="aiwm_publish_off"' ) as $control ) {
			$this->assertStringNotContainsString( $control, $page, 'no old publishing control, and nothing to open on an open row' );
		}
		$this->assertSame( 2, substr_count( $page, 'name="action" value="aiwm_close_publishing"' ), 'each open row of yours has Stop publishing (#237)' );
		$this->assertSame( 2, substr_count( $page, 'Never used' ) );
		$this->assertStringContainsString( 'value="aiwm_disconnect"', $page );
		$this->assertStringNotContainsString( 'More holds the rest', $page );
		$this->assertMatchesRegularExpression( '#<section id="more".*<summary>Add-ons</summary>.*<summary>Undo what an AI published</summary>#s', $more );
		$this->assertStringNotContainsString( 'class="aiwm-more-row"', $more, 'no agent-login page registered' );
		$this->assertSame( 3, substr_count( $more, '<span class="aiwm-muted">Not installed</span>' ), 'each of our add-ons, none active' );
		$this->assertStringContainsString( '<section id="aiwm-notes" class="aiwm-card aiwm-notes" aria-labelledby="aiwm-notes-h"><h2 id="aiwm-notes-h">Your notes</h2>', $memory );
		$this->assertStringContainsString( 'No feature that keeps notes is switched on yet.', $memory );
		$this->assertStringNotContainsString( 'value="aiwm_features"', $more . $memory, 'the switches are for administrators, on their own tab' );
		$this->assertStringNotContainsString( 'tab=features', $page, 'no Features tab for an author' );
		$this->assertStringContainsString( 'value="aiwm_features"', $this->menu_page( $this->admin, 'features' ) );
		$this->assertStringNotContainsString( 'value="aiwm_features"', $this->menu_page( $this->author, 'features' ), 'an author asking for Features gets their first tab, not the switches' );
		foreach ( array( $page, $connect, $memory, $more ) as $html ) {
			$this->assertStringNotContainsString( '<script', $html );
			$this->assertStringNotContainsString( 'onclick', $html );
		}
	}

	/** One date format on the page: the site's date and time, in its zone, the zone always named. */
	public function test_last_used_is_when_or_never_used(): void {
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );
		$this->assertSame( 'Never used', Connections::last_used( null ) );
		$this->assertSame( 'Last used December 4, 2026 5:17 am UTC', Connections::last_used( '2026-12-04 05:17:00' ) );
		$this->assertSame( 'December 4, 2026 5:17 am UTC', Menu::when( '2026-12-04 05:17:00' ) );
		update_option( 'timezone_string', 'America/Denver' );
		$this->assertSame( 'Last used December 3, 2026 10:17 pm MST', Connections::last_used( '2026-12-04 05:17:00' ), 'in the site\'s zone, named' );
	}

	/** An address too long for a code shows no code and no caption claiming one. */
	public function test_no_qr_and_no_caption_when_the_address_is_too_long(): void {
		$this->grant( $this->author );
		$long = static fn( $url ) => $url . '/' . str_repeat( 'x', 220 );
		add_filter( 'home_url', $long );
		try {
			$this->assertSame( '', Steps::qr( 'muse' ) );
			$page  = $this->menu_page( $this->author, 'connect' );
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
		// #289: with no feature keeping notes (the Memory add-on missing or switched off), the tab says what's needed.
		$learn   = '</p><details class="aiwm-learn"><summary>Learn more</summary><p>Apps given memory when they connected can read and add to them. The Memory add-on adds team notes and skills to this tab, for notes your team approves, and Note storage sets where all notes are kept.</p></details>';
		$none    = '<p>Saving notes needs the <a href="https://ai-with-me.com/add-ons/">Memory add-on</a>. Once an administrator switches Memory on under Settings, connect your app again so it can save and recall notes.' . $learn;
		$unknown = '<p>Your own notes, saved by your AI apps.' . $learn;
		$this->assertStringContainsString( $none, $this->menu_page( $this->author, 'memory' ), 'no feature keeps notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$this->assertStringContainsString( 'You have 0 notes of your own, saved by your AI apps.', $this->menu_page( $this->author, 'memory' ), 'a measured zero is a zero' );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'one', 'two' ) as $body ) {
			$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'topics' => array() ), $body, $now, $now ) ) );
		}
		$this->assertStringContainsString( '<p>You have 2 notes of your own, saved by your AI apps.' . $learn, $this->menu_page( $this->author, 'memory' ) );
		$this->grant( $this->other );
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->other, array( 'topics' => array() ), 'theirs', $now, $now ) ) );
		$this->assertStringContainsString( 'You have 1 note of your own', $this->menu_page( $this->other, 'memory' ), 'only their own' );
		$this->assertStringContainsString( 'You have 2 notes of your own', $this->menu_page( $this->author, 'memory' ), 'not the other person\'s' );
		// #302: one Memory tab. Without the add-on, nothing hooks in after Your notes.
		$this->assertStringNotContainsString( 'Site memory', $this->menu_page( $this->author, 'memory' ) );
		$addons = new ReflectionProperty( Menu::class, 'addons' );
		$saved  = $addons->getValue();
		try {
			// With the add-on, its team parts come on this same page, after Your notes, given the viewer.
			$seen = array();
			$team = static function ( int $viewer ) use ( &$seen ): void {
				$seen[] = $viewer;
				echo '<section id="team-parts"></section>';
			};
			add_action( Menu::MEMORY_HOOK, $team );
			$page = $this->menu_page( $this->author, 'memory' );
			$this->assertSame( array( $this->author ), $seen, 'fired once, with the viewer' );
			$this->assertMatchesRegularExpression( '#<h2 id="aiwm-notes-h">Your notes</h2>.*</section><section id="team-parts"></section>#s', $page, 'after Your notes, not inside it' );
			foreach ( array( 'connect', 'apps', 'more' ) as $other ) {
				$this->assertStringNotContainsString( 'team-parts', $this->menu_page( $this->author, $other ), $other );
			}
			$this->assertSame( array( $this->author ), $seen, 'only the Memory tab fires it' );
			remove_action( Menu::MEMORY_HOOK, $team );
		} finally {
			$addons->setValue( null, $saved );
		}
		update_option( Stores::OPTION, array( Features::switch_key( 'notes' ) => 'gone-addon/store' ) );
		$page = $this->menu_page( $this->author, 'memory' );
		delete_option( Stores::OPTION );
		$this->assertStringContainsString( $unknown, $page );
		$this->assertDoesNotMatchRegularExpression( '#You have \d+ notes?#', $page );
		$this->assertStringContainsString( '<h2 id="aiwm-notes-h">Your notes</h2>', $page, 'the notes list, whatever store, on the same tab (#176)' );
	}

	/** Your notes lists the viewer's own notes, newest first, with text, topics and date; or says there are none, or why not. */
	public function test_your_notes_lists_the_viewers_own_newest_first(): void {
		$this->grant( $this->author );
		$this->assertStringContainsString( '<h2 id="aiwm-notes-h">Your notes</h2><p>No notes yet.</p>', $this->menu_page( $this->author, 'memory' ), 'no feature keeps notes: none yet, not an error (#192)' );
		$this->assertStringNotContainsString( 'cannot be listed here', $this->menu_page( $this->author, 'memory' ) );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list', 'source' => 'string' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$empty = 'No notes yet. When an AI app saves a note, it shows here.';
		$this->assertStringContainsString( $empty, $this->menu_page( $this->author, 'memory' ), 'a measured empty list' );
		$this->assertStringNotContainsString( 'aiwm-notes-list', $this->menu_page( $this->author, 'memory' ) );

		$put = function ( int $owner, string $body, array $topics, string $updated ): void {
			$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $owner, array( 'topics' => $topics ), $body, $updated, $updated ) ) );
		};
		$put( $this->author, 'older <b>note</b>', array( 'garden' ), '2026-01-02 10:00:00' );
		$put( $this->author, 'newest note', array( 'cats', 'dogs' ), '2026-03-04 10:00:00' );
		$put( $this->author, 'no topics', array(), '2026-02-03 10:00:00' );
		$put( $this->other, 'the other user note', array(), '2026-04-05 10:00:00' );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringNotContainsString( $empty, $page );
		$date = static fn( string $gmt ) => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $gmt . ' UTC' ) ) . ' UTC'; // With its time and zone (#237).
		$this->assertStringContainsString(
			'<ul class="aiwm-notes-list"><li><p class="aiwm-note-text">newest note</p><p class="aiwm-muted">cats, dogs · ' . $date( '2026-03-04 10:00:00' ) . '</p></li>'
			. '<li><p class="aiwm-note-text">no topics</p><p class="aiwm-muted">' . $date( '2026-02-03 10:00:00' ) . '</p></li>'
			. '<li><p class="aiwm-note-text">older &lt;b&gt;note&lt;/b&gt;</p><p class="aiwm-muted">garden · ' . $date( '2026-01-02 10:00:00' ) . '</p></li></ul>',
			$page,
			'newest first, escaped'
		);
		$this->assertStringNotContainsString( 'the other user note', $page, 'only the viewer\'s own' );
		$this->assertStringNotContainsString( 'Showing your newest', $page );
		// Which app saved a note, and whether that connection has ended: the viewer's live app keeps its name
		// alone; one with no live connection from this person says so, as Your AI apps would show.
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'source' => 'Example App' ), 'from a live app', '2026-05-01 10:00:00', '2026-05-01 10:00:00' ) ) );
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'source' => 'Muse' ), 'from an ended one', '2026-05-02 10:00:00', '2026-05-02 10:00:00' ) ) );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringContainsString( '<p class="aiwm-note-text">from a live app</p><p class="aiwm-muted">' . $date( '2026-05-01 10:00:00' ) . ' · Saved by Example App</p>', $page );
		$this->assertStringContainsString( '<p class="aiwm-note-text">from an ended one</p><p class="aiwm-muted">' . $date( '2026-05-02 10:00:00' ) . ' · Saved by Muse, no longer connected</p>', $page );
		$this->assertStringContainsString( '<section id="aiwm-notes"', $page );

		// More than the list shows: the newest 50, and a line that says so.
		for ( $i = 0; $i < 48; ++$i ) {
			$put( $this->author, "bulk {$i}", array(), '2025-06-01 10:00:00' );
		}
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertSame( 50, substr_count( $page, '<p class="aiwm-note-text">' ) );
		$this->assertStringContainsString( 'Showing your newest 50.', $page );

		// A store this page does not read: no list, and no empty state claiming there are none.
		update_option( Stores::OPTION, array( Features::switch_key( 'notes' ) => 'gone-addon/store' ) );
		$page = $this->menu_page( $this->author, 'memory' );
		delete_option( Stores::OPTION );
		$this->assertStringContainsString( 'Your notes cannot be listed here.', $page );
		$this->assertStringNotContainsString( $empty, $page );
		$this->assertStringNotContainsString( 'aiwm-notes-list', $page );
	}

	/** An AI agent's own sign-in is marked on its row; an app connected the usual way is not (#221, Muse's seventh read). */
	public function test_an_agent_sign_in_row_is_marked(): void {
		$login  = get_userdata( $this->author )->user_login;
		$plain  = 'Acts as you (' . esc_html( $login ) . ', Author)';
		$marked = $plain . ' · Agent sign-in';
		$this->grant( $this->author, 'Muse' );
		add_filter( 'aiwm_grant_outside', '__return_true' ); // As the Agent sign-in add-on marks its own users' grants.
		$this->grant( $this->author, 'Agent browser' );
		remove_filter( 'aiwm_grant_outside', '__return_true' );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<span class="aiwm-app-name">Agent browser<span class="aiwm-muted">' . $marked . '</span>', $page );
		$this->assertStringContainsString( '<span class="aiwm-muted">' . $plain . '</span>', $page, 'the usual connection has no mark' );
		$this->assertSame( 1, substr_count( $page, ' · Agent sign-in' ) );
	}

	/** SQLite has no screen, so More says a SQLite site is supported; on MySQL or MariaDB it says nothing (#221). */
	public function test_more_names_sqlite_only_on_a_sqlite_site(): void {
		$this->assertFalse( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE, 'the test site runs on MySQL' );
		$this->assertStringNotContainsString( 'SQLite', $this->menu_page( $this->admin, 'more' ) );
	}

	/** Every row says whose account the app acts as; a folded row names its app and says when it connected and was used. */
	public function test_rows_say_who_they_act_as_and_when_each_connected(): void {
		global $wpdb;
		$old = $this->grant( $this->author, 'Muse' );
		$new = $this->grant( $this->author, 'Muse' );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'created_at' => '2026-12-04 05:17:00' ), array( 'id' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$name = get_userdata( $this->author )->display_name;
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );
		$page = $this->menu_page( $this->author );
		$login = get_userdata( $this->author )->user_login;
		$this->assertSame( 2, substr_count( $page, '<span class="aiwm-muted">Acts as you (' . esc_html( $login ) . ', Author)</span>' ), 'the top row and the folded one: your own, with your login and role (#228)' );
		$when = 'December 4, 2026 5:17 am UTC'; // Date, time and zone, on every row, wrapping like Last used (ordinary spaces).
		$this->assertMatchesRegularExpression( '#<div class="aiwm-app-row aiwm-folded"><span class="aiwm-app-name">Muse<span class="aiwm-muted">Acts as you \(' . preg_quote( esc_html( $login ), '#' ) . ', Author\)</span></span><span class="aiwm-app-when">Connected ' . preg_quote( esc_html( $when ), '#' ) . '<br>Never used</span>#', $page );
		$this->assertStringContainsString( '>Disconnect all Muse</button>', $page, 'the group has Disconnect all' );
		// The other direction: a folded row that has been used says when.
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'last_used' => '2026-12-05 18:02:00' ), array( 'id' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringContainsString( '<br>Last used December 5, 2026 6:02 pm UTC</span>', $this->menu_page( $this->author ) );
		// Someone else's row with every tool says whose it is and who can reconnect it, and nothing about missing tools.
		$client = Clients::register(
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		Tokens::create_grant( $client, $this->other, Features::approvals( Features::listed() ), \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		wp_update_user(
			array(
				'ID'           => $this->other,
				'display_name' => 'Olive Other',
			)
		);
		$this->assertStringContainsString( '<span class="aiwm-muted">Connected by Olive Other. Only Olive Other can reconnect it.</span>', $this->menu_page( $this->admin ) );
		// An administrator sees another person's row as acting as that person.
		$this->assertStringContainsString( 'Acts as ' . esc_html( $name ) . ' (' . esc_html( $login ) . ', Author)', $this->menu_page( $this->admin ), 'another person\'s: their name, login and role' );
		$this->assertNotSame( $old, $new );
	}

	/** The Connect card says to check the Allow screen is signed in as the viewer. */
	public function test_the_connect_card_says_who_it_connects_as(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->admin, 'Muse' );
		$line   = '<details class="aiwm-learn aiwm-connecting-as"><summary>Learn more</summary><p>This is your site&#039;s MCP address, the standard way AI apps reach a site. When the Allow screen (this site&#039;s own approval page) opens, check it says Signed in as <strong>%s</strong>.</p></details>';
		$author = get_userdata( $this->author )->display_name;
		$admin  = get_userdata( $this->admin )->display_name;
		$this->assertNotSame( $author, $admin );
		$this->assertStringContainsString( sprintf( $line, esc_html( $author ) ), $this->menu_page( $this->author, 'connect' ) );
		// The other direction: an administrator, whose page lists the author's row too, is told to check for themself.
		$page = $this->menu_page( $this->admin, 'connect' );
		$this->assertStringContainsString( sprintf( $line, esc_html( $admin ) ), $page );
		$this->assertStringNotContainsString( sprintf( $line, esc_html( $author ) ), $page );
	}

	/**
	 * Seth's fallback (Muse message 62): a phone app that asks for a Client ID gets one from the Connect card. One public
	 * client per app, pre-registered by the site with the app's real callback, made once and reused, never pruned, and
	 * dropped when Disconnect all leaves nobody using it, so the next one is new.
	 */
	public function test_the_connect_card_gives_a_phone_its_client_id(): void {
		$this->grant( $this->author, 'Claude' );
		// Fable on #251: only the signed-in Connect card makes the row. A signed-out GET of the public steps page (a crawler,
		// a link preview) writes nothing and shows no Client ID line while none exists.
		global $wpdb;
		$rows = fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aiwm_clients' ) );
		$before = $rows();
		wp_set_current_user( 0 );
		$reply = Steps::route( array( 'REQUEST_URI' => '/?aiwm_steps=1&app=muse' ), array( 'aiwm_steps' => '1', 'app' => 'muse' ) );
		$this->assertSame( 200, $reply->status );
		$this->assertStringNotContainsString( 'aiwm-client-id', $reply->body );
		$this->assertSame( $before, $rows(), 'a signed-out GET leaves the clients table unchanged' );
		$line  = '~<p class="aiwm-client-id" data-app="muse"( hidden)?>If Muse on your phone asks for a Client ID, use this: <code>([0-9a-f-]{36})</code> <button type="button" class="aiwm-link" data-aiwm-copy="\\2" data-aiwm-copied="Copied" aria-label="Copy Client ID">Copy</button></p>~';
		$id_on = function ( int $user ) use ( $line ): string {
			$page = $this->menu_page( $user, 'connect' );
			$this->assertSame( 1, substr_count( $page, 'class="aiwm-client-id"' ), 'Muse only' );
			$this->assertSame( 1, preg_match( $line, $page, $m ), (string) strstr( (string) strstr( $page, '<p class="aiwm-client-id"' ), '</p>', true ) );
			$this->assertGreaterThan( strpos( $page, 'class="aiwm-address"' ), strpos( $page, 'class="aiwm-client-id"' ), 'below the address' );
			return $m[2];
		};
		$id = $id_on( $this->author );
		$c  = Clients::find( $id );
		$this->assertSame( array( 'Muse', array( 'https://agent.meta.ai/api/hatch/oauth/callback' ), 'none', 'site' ), array( $c['client_name'], $c['redirect_uris'], $c['auth_method'], $c['source'] ) );
		$this->assertSame( $id, $id_on( $this->admin ), 'made once, reused' );
		// The phone steps page the QR code opens shows the same ID, for Muse only, where a phone can copy it.
		$this->assertSame( 1, preg_match( $line, Steps::page( 'muse' ), $m ) );
		$this->assertSame( array( '', $id ), array( $m[1], $m[2] ), 'shown on Muse\'s page' );
		$this->assertSame( 1, preg_match( $line, Steps::page( 'claude' ), $m ) );
		$this->assertSame( ' hidden', $m[1], 'present but hidden on another app\'s page' );
		Clients::prune( 0 );
		$this->assertNotNull( Clients::find( $id ), 'never pruned' );
		// Two people connect Muse with it. Disconnect all for one keeps it while the other still uses it.
		$mine   = Tokens::create_grant( $id, $this->author, self::approve( array( 'ai-with-me/site-info' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$theirs = Tokens::create_grant( $id, $this->admin, self::approve( array( 'ai-with-me/site-info' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->admin ) );
		$this->post_as( $this->author, 'handle_disconnect_all', array( 'grant_id' => (string) $mine ), 'aiwm_disconnect_all_' . $mine );
		$this->assertFalse( self::live( $mine ) );
		$this->assertNotNull( Clients::find( $id ), 'still used by another person' );
		$this->post_as( $this->admin, 'handle_disconnect_all', array( 'grant_id' => (string) $theirs ), 'aiwm_disconnect_all_' . $theirs );
		$this->assertNull( Clients::find( $id ), 'dropped once nobody uses it' );
		$this->assertNotSame( $id, $id_on( $this->author ), 'the next one is new' );
	}

	/** The Your AI apps intro defines May do, and says why publishing can be off whatever it may do, once, while publishing is on. */
	public function test_the_apps_intro_defines_may_do_and_why_publishing_is_off(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->author, 'Claude' );
		$may     = 'May do: the most this app can do on your site. It saves as soon as you pick. Acts as: an app works as the person who connected it, so it can do only what they can.';
		$more    = 'Each connection keeps what it was given when it connected, so two rows for one app can differ. A greyed role under May do is above what the app&#039;s person can do. Acts as: whose account the app uses. Only that person can widen what it does, not an administrator. To have an app act as you, connect it again while signed in as yourself.';
		$publish = 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off. No Let it publish? The app acts as someone else, and only they see it. Can&#039;t publish yet means its May do doesn&#039;t include publishing, or its switch is off.';
		$this->switch_feature( 'publish', true );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<section id="aiwm-apps" class="aiwm-card aiwm-apps" aria-labelledby="aiwm-apps-h"><div class="aiwm-title"><h2 id="aiwm-apps-h">Your AI apps</h2><p>' . $may . '</p><details class="aiwm-learn"><summary>Learn more</summary><p>' . $more . ' ' . $publish . '</p></details></div>', $page, 'one line, the rest behind Learn more (#175 designer)' );
		$this->assertSame( 1, substr_count( $page, $may ), 'once, not per row' );
		$this->assertSame( 1, substr_count( $this->menu_page( $this->admin ), 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off.' ), 'the intro, on Your AI apps' );
		$this->assertSame( 1, substr_count( $this->menu_page( $this->admin, 'features' ), 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off.' ), 'one story: Features says it in the same words, on its own tab' );
		$this->switch_feature( 'publish', false );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<p>' . $may . '</p><details class="aiwm-learn"><summary>Learn more</summary><p>' . $more . '</p></details>', $page );
		$this->assertStringNotContainsString( $publish, $page, 'publishing off site-wide: no Let it publish to press' );
	}

	/** Our add-ons say Installed, linked to their page, or Not installed. */
	public function test_addons_say_installed_or_not(): void {
		$this->grant( $this->admin );
		$page = $this->menu_page( $this->admin, 'more' );
		foreach ( array( 'Memory', 'Note storage', 'Agent sign-in' ) as $name ) {
			$this->assertStringContainsString( '<li>' . $name . ' <span class="aiwm-muted">Not installed</span></li>', $page );
		}
		update_option( 'active_plugins', array( 'ai-with-me-memory/ai-with-me-memory.php', 'ai-with-me-store-posts/ai-with-me-store-posts.php' ) );
		( new ReflectionProperty( Menu::class, 'addons' ) )->setValue( null, array( Menu::STORE_POSTS => array( 'Note storage', 'manage_options', Menu::SLUG ) ) );
		$page = $this->menu_page( $this->admin, 'more' );
		$this->assertStringContainsString( '<li><a href="' . esc_url( Menu::url( 'memory' ) ) . '">Memory</a> <span class="aiwm-muted">Installed</span></li>', $page );
		$this->assertStringContainsString( '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::STORE_POSTS ) ) . '">Note storage</a> <span class="aiwm-muted">Installed</span></li>', $page );
		$this->assertStringContainsString( '<li>Agent sign-in <span class="aiwm-muted">Not installed</span></li>', $page, 'the control: one still not installed' );
		$this->assertStringContainsString( '<li>Note storage <span class="aiwm-muted">Installed</span></li>', $this->menu_page( $this->author, 'more' ), 'installed, but not a page an author may open' );
	}

	/** The Publishing switch links to the rows where what each app may do is set, instead of naming this page. */
	public function test_the_publishing_switch_links_to_the_rows(): void {
		$this->grant( $this->admin );
		$page = $this->menu_page( $this->admin, 'features' );
		$this->assertMatchesRegularExpression( '#name="aiwm_features\[publish\]"[^<]*>[^<]*</label> +<a href="' . preg_quote( esc_url( Menu::url( 'apps' ) ), '#' ) . '">See whether each app can publish</a></td>#', $page );
		$this->assertSame( 1, substr_count( $page, 'See whether each app can publish' ), 'on the Publishing row only' );
		$this->assertStringNotContainsString( 'under AI With Me', $page );
	}

	/** Page B, with no connection: the three steps, the waiting line, the poll, and More. */
	public function test_page_b_shows_with_no_connection(): void {
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( 'Bring your AI to your site.', $page );
		$this->assertStringContainsString( 'Three steps. About a minute.', $page );
		// Every app, in the steps page's order, each with its own one-line hint (#311: Seth missed the others).
		$this->assertSame( count( Steps::apps() ), substr_count( $page, 'role="tab"' ) );
		foreach ( Steps::apps() as $slug => $app ) {
			$this->assertMatchesRegularExpression( '#role="tab"[^>]*>' . preg_quote( $app['name'], '#' ) . '</button>#', $page );
			$this->assertMatchesRegularExpression( '#<p class="aiwm-muted" data-app="' . $slug . '"( hidden)?>' . preg_quote( esc_html( $app['hint'] ), '#' ) . '</p>#', $page );
			$this->assertIsString( $app['hint'], $slug );
			$this->assertNotSame( '', $app['hint'], $slug );
		}
		$this->assertStringContainsString( 'Paste this in <span data-aiwm-name>ChatGPT</span>, then come back here', $page );
		$this->assertStringContainsString( 'Connectors, then Add custom connector.', $page );
		$this->assertStringContainsString( esc_html( "Muse is Meta's AI app." ), $page, 'Muse is explained on the first screen (#192)' );
		$this->assertStringContainsString( '>Copy address</button>', $page );
		$this->assertStringContainsString( 'data-aiwm-toggle="aiwm-first-qr">Scan the code</button>', $page );
		$this->assertStringContainsString( '<h2>Allow it</h2><p class="aiwm-muted">You&#039;ll see an Allow screen. Choose what', $page );
		$this->assertStringNotContainsString( 'Tap Allow', $page );
		$this->assertStringContainsString( 'Waiting for <span data-aiwm-name>ChatGPT</span>… this page moves on by itself when it connects.', $page );
		$this->assertStringContainsString( 'data-aiwm-nonce="' . wp_create_nonce( 'aiwm_connected' ) . '"', $page );
		// With no app yet, the first-run steps are the Connect tab, and it opens first (#176).
		$this->assertStringContainsString( 'aria-current="page">Connect an AI app</a>', $page );
		$this->assertStringNotContainsString( '<section id="more"', $page, 'More is its own tab' );
		$this->grant( $this->other );
		$this->assertStringContainsString( 'Bring your AI to your site.', $this->menu_page( $this->author ), "someone else's connection" );
		$this->assertStringContainsString( 'aria-current="page">Your AI apps</a>', $this->menu_page( $this->admin ), 'an administrator sees every connection, so Your AI apps opens first' );
		$this->assertStringContainsString( 'No AI app is connected yet. <a href="' . esc_url( Menu::url( 'connect' ) ) . '">Connect one</a>', $this->menu_page( $this->author, 'apps' ), 'Your AI apps with none yet points to Connect' );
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
		$this->assertSame( 'In a terminal: codex mcp add ai-with-me --url, then this address. Then run codex mcp login ai-with-me.', $apps['codex']['hint'], 'a terminal app is on the first run too (#311)' );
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
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="gemini" hidden>Web only; then it works in the Gemini phone app.</p>', $this->menu_page( $this->author, 'connect' ) );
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
		$card = $this->menu_page( $this->author, 'connect' );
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
		$page  = static function ( string $app ): ?\AIWithMe\Http\Reply {
			unset( $GLOBALS['wp_styles'], $GLOBALS['wp_scripts'] ); // Each request starts with fresh asset lists, so each page prints its own.
			return Steps::route( array( 'REQUEST_URI' => '/?aiwm_steps=1&app=' . $app ), array( 'aiwm_steps' => '1', 'app' => $app ) );
		};
		$ver   = preg_quote( '?ver=' . \AIWithMe\Plugin::VERSION, '#' );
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
			// admin.css and admin.js in the head, printed by WordPress's own printer, versioned, the script deferred (#308).
			$head = strstr( $reply->body, '</head>', true );
			$this->assertMatchesRegularExpression( "#<link rel=['\"]stylesheet['\"] id=['\"]aiwm-admin-css['\"] href=['\"][^'\"]+/assets/admin\\.css{$ver}['\"]#", $head );
			$this->assertSame( 1, preg_match( '#<script\b[^>]*></script>#', $head, $script ) );
			foreach ( array( "#\\ssrc=['\"][^'\"]+/assets/admin\\.js{$ver}['\"]#", "#\\sid=['\"]aiwm-admin-js['\"]#", '#\sdefer\b#', "#\\sdata-wp-strategy=['\"]defer['\"]#" ) as $attribute ) {
				$this->assertMatchesRegularExpression( $attribute, $script[0], 'WordPress orders the attributes itself' );
			}
			$this->assertSame( 1, preg_match_all( '#<link\b#', $reply->body ), 'no stylesheet but WordPress\'s' );
			$this->assertSame( 1, preg_match_all( '#<script\b#', $reply->body ), 'no script but WordPress\'s' );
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

	/** Each tab has its own address; an old notes or addons address lands on Memory or More; the first tab depends on apps (#176). */
	public function test_each_tab_has_its_address_and_the_first_depends_on_apps(): void {
		$this->assertSame( admin_url( 'admin.php?page=ai-with-me&tab=memory' ), Menu::url( 'memory' ) );
		$this->assertSame( admin_url( 'admin.php?page=ai-with-me' ), Menu::url() );
		wp_set_current_user( $this->author );
		$asked = array(
			'connect'  => 'connect',
			'apps'     => 'apps',
			'memory'   => 'memory',
			'more'     => 'more',
			'notes'    => 'memory',
			'addons'   => 'more',
			'features' => 'connect',
			'nonsense' => 'connect',
			''         => 'connect',
		);
		foreach ( $asked as $tab => $shown ) {
			$_GET['tab'] = $tab;
			$this->assertSame( $shown, Menu::tab( $this->author ), "?tab={$tab}, with no app yet" );
		}
		unset( $_GET['tab'] );
		$this->grant( $this->author );
		$this->assertSame( 'apps', Menu::tab( $this->author ), 'with an app, Your AI apps opens first' );
		wp_set_current_user( $this->admin );
		$_GET['tab'] = 'features';
		$this->assertSame( 'features', Menu::tab( $this->admin ), 'Features is an administrator\'s tab' );
		unset( $_GET['tab'] );

		// #302: one Memory tab, and the tab row holds only core's tabs.
		$page = $this->menu_page( $this->admin );
		$this->assertSame( 1, preg_match_all( '#<a class="aiwm-tab"[^>]*>Memory</a>#', $page ), 'one Memory tab' );
		$this->assertSame( 5, preg_match_all( '#<a class="aiwm-tab"#', $page ), 'Connect, Your AI apps, Memory, Settings and More' );
		// The Memory add-on's waiting approvals go on that one tab's label, and only when there are some (#302 designer).
		$count = static fn(): int => 2;
		add_filter( 'aiwm_memory_tab_count', $count );
		$this->assertStringContainsString( '>Memory (2 waiting)</a>', $this->menu_page( $this->admin ) );
		remove_filter( 'aiwm_memory_tab_count', $count );
		$this->assertStringContainsString( '>Memory</a>', $this->menu_page( $this->admin ), 'nothing waiting: the plain label' );
		$_GET['tab'] = 'site-memory';
		$this->assertContains( Menu::tab( $this->admin ), array( 'connect', 'apps' ), 'no site-memory tab address: it opens the default, as any unknown tab does' );
		unset( $_GET['tab'] );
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
			$page = $this->menu_page( $this->admin, 'more' );
			$url  = esc_url( admin_url( 'options-general.php?page=' . Menu::AGENT_LOGIN ) );
			$this->assertStringContainsString( '<a class="aiwm-more-row" href="' . $url . '">Agent sign-in<span>For an AI that opens your site in its own browser, instead of connecting as an app.</span></a>', $page );
			$this->assertStringContainsString( '<li><a href="' . $url . '">Agent sign-in</a> <span class="aiwm-muted">Installed</span></li>', $page, 'listed under Add-ons as installed, by its registered page' );
			$this->assertStringNotContainsString( 'Browser sign-in', $page, 'one name for the sign-in add-on: the add-on calls itself Agent sign-in' );
			$this->assertStringNotContainsString( 'some-other-plugin', $page );
			$this->assertStringNotContainsString( 'class="aiwm-more-row"', $this->menu_page( $this->author, 'more' ), 'not for someone who cannot open it' );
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
			$page   = $this->menu_page( $this->admin, 'more' );
			$memory = $this->menu_page( $this->admin, 'memory' );
		} finally {
			$submenu = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		$this->assertMatchesRegularExpression( '#<summary>Add-ons</summary>.*<a class="aiwm-more-row" href="' . preg_quote( esc_url( admin_url( 'admin.php?page=' . Menu::AGENT_LOGIN ) ), '#' ) . '">Agent sign-in<span>[^<]+</span></a><details id="aiwm-undo">#s', $page );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::STORE_POSTS ) ) . '">Note storage</a></p></section>', $memory, 'under Your notes, on Memory' );
		$this->assertStringContainsString( '<section id="aiwm-notes"', $memory, 'the core list, even with a Memory page' );
		$this->assertStringContainsString( 'https://ai-with-me.com/add-ons/', $page );
		$this->assertStringContainsString( 'Nothing an AI app published is listed yet.', $page );
		$this->assertStringContainsString( '<summary>Undo what an AI published</summary><p>Posts an app published itself. A post made from a team note is listed with it, on the Memory tab, instead.</p>', $page, 'it says what it lists, records or none (#174)' );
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

	/** #191: the Connect tab says so when apps can't find how to sign in, with Site Health's fix, and checks at most every 10 minutes. */
	public function test_the_connect_tab_names_a_discovery_block_with_its_fix(): void {
		$found = false;
		$asked = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$found, &$asked ) {
				++$asked;
				return array(
					'response' => array( 'code' => $found ? 200 : 404 ),
					'headers'  => array(),
					'body'     => $found ? wp_json_encode( array( 'issuer' => \AIWithMe\OAuth\Metadata::issuer() ) ) : '<html>nginx</html>',
				);
			}
		);
		$this->set_permalink_structure( '/%postname%/' );
		delete_transient( 'aiwm_discovery' );
		$page = $this->menu_page( $this->admin, 'connect' );
		$this->assertStringContainsString( '<strong>AI apps cannot find how to sign in.</strong> Connecting an app will wait until this is fixed.', $page );
		$this->assertStringContainsString( '<details><summary>How to fix it</summary>', $page );
		$this->assertStringContainsString( esc_html( 'location ^~ /.well-known/acme-challenge/ { auth_basic off; allow all; }' ), $page, 'the CloudPanel fix, on the page' );
		$this->assertStringContainsString( 'Fix the sign-in problem above first: no app can connect until then.', $page, 'the first screen says so in its status line (#192)' );
		$this->assertStringNotContainsString( 'moves on by itself', $page, 'no promise under the blocker' );
		$this->assertSame( 1, $asked );
		$this->menu_page( $this->admin, 'connect' );
		$this->assertSame( 1, $asked, 'kept, not asked again on every view' );
		$this->assertStringNotContainsString( 'cannot find how to sign in', $this->menu_page( $this->admin, 'apps' ), 'the Connect tab only' );
		// The control: once discovery answers, nothing is shown.
		$found = true;
		delete_transient( 'aiwm_discovery' );
		$page = $this->menu_page( $this->admin, 'connect' );
		$this->assertStringNotContainsString( 'cannot find how to sign in', $page );
		$this->assertStringContainsString( 'this page moves on by itself when it connects.', $page, 'the usual status line once discovery answers' );
		$this->assertStringNotContainsString( 'Fix the sign-in problem above first', $page );
	}

	/** #192: the plugin row says what it does in plain words and links to the next step. */
	public function test_the_plugin_row_says_what_it_does_and_links_to_connect(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->assertSame( 'Connect ChatGPT, Claude and other AI apps to your site.', get_plugin_data( AIWM_FILE, false, false )['Description'] );
		$links = apply_filters( 'plugin_action_links_' . plugin_basename( AIWM_FILE ), array( 'deactivate' => '<a>Deactivate</a>' ) );
		$this->assertSame( '<a href="' . esc_url( Menu::url( 'connect' ) ) . '">Connect an AI app</a>', reset( $links ) );
		$this->assertSame( '<a>Deactivate</a>', $links['deactivate'] );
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
		$page = $this->page_as( $this->admin, 'features' );
		$this->assertStringContainsString( 'name="aiwm_features[notes]"', $page );
		$this->assertStringContainsString( 'Save and recall &lt;notes&gt; on this site.', $page );
		$this->assertStringNotContainsString( 'aiwm_features[', $this->page_as( $this->author, 'features' ) );
		// Settings, the one core feature that starts off, says why it is unticked; nothing else does.
		$off = esc_html( 'Off until you tick it. Then, under Your AI apps, an administrator can let their own app switch AI With Me\'s features off.' );
		$this->assertMatchesRegularExpression( '#name="aiwm_features\[settings\]"[^<]*>[^<]*</label> +' . preg_quote( $off, '#' ) . '</td>#', $page );
		$this->assertSame( 1, substr_count( $page, $off ) );
	}
}

/** Thrown in place of a redirect, so a handler's exit is never reached. */
class Aiwm_Redirected extends Exception {}
