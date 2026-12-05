<?php
/**
 * The AI connections screen (list, disconnect, disconnect older, feature switches) and the Site Health tests.
 *
 * @package AIWithMe
 */

use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Health;
use AIWithMe\Features;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Schema;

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
		$id     = Tokens::create_grant( $client['client_id'], $user, self::approve( array( 'ai-with-me/site-info' ) ) );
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
		Connections::render();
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
		$this->assertStringContainsString( 'Muse', $page );
		$this->assertStringNotContainsString( 'Claude', $page, 'an author never sees someone else\'s connection' );
	}

	public function test_author_cannot_disconnect_someone_elses(): void {
		$theirs = $this->grant( $this->other );
		$result = Connections::disconnect( $theirs, $this->author );
		$this->assertWPError( $result );
		$this->assertTrue( self::live( $theirs ) );
		// Someone else's grant reads exactly like one that does not exist, so ids cannot be probed.
		$this->assertSame( Connections::disconnect( 999999, $this->author )->get_error_code(), $result->get_error_code() );
		$this->assertWPError( Connections::disconnect_older( $theirs, $this->author ) );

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

		$this->assertTrue( Connections::disconnect( $theirs, $this->admin ), 'an administrator may disconnect anyone\'s' );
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
		$this->assertStringContainsString( 'page=' . Connections::SLUG, $to );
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
		$n     = Connections::disconnect_older( $keep, $this->author );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );
		$this->assertWPError( $n );
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );

		// The control: with no fault the same disconnect succeeds, catching both grants whose revoke failed.
		$this->assertSame( 2, Connections::disconnect_older( $keep, $this->author ) );
		$this->assertFalse( self::live( $grant ) );
		$this->assertFalse( self::live( $older ) );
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

	public function test_disconnect_older_keeps_only_the_newest_of_that_app(): void {
		$first  = $this->grant( $this->author, 'Muse' );
		$second = $this->grant( $this->author, 'Muse' );
		$claude = $this->grant( $this->author, 'Claude' );
		$others = $this->grant( $this->other, 'Muse' );
		$newest = $this->grant( $this->author, 'Muse' );

		$rows = array_column( Connections::rows( $this->author ), null, 'grant_id' );
		$this->assertSame( 2, $rows[ $newest ]['older'], 'the button shows on the newest Muse connection' );
		$this->assertSame( 0, $rows[ $second ]['older'] );
		$this->assertSame( 0, $rows[ $claude ]['older'] );
		$page = $this->page_as( $this->author );
		$this->assertSame( 1, substr_count( $page, 'value="aiwm_disconnect_older"' ) );

		$to = $this->post_as(
			$this->author,
			'handle_disconnect_older',
			array( 'grant_id' => (string) $newest ),
			'aiwm_disconnect_older_' . $newest
		);
		$this->assertStringContainsString( 'aiwm_n=2', $to );
		$this->assertFalse( self::live( $first ) );
		$this->assertFalse( self::live( $second ) );
		$this->assertTrue( self::live( $newest ) );
		$this->assertTrue( self::live( $claude ) );
		$this->assertTrue( self::live( $others ), 'another person\'s Muse connection is theirs' );
		$this->assertSame( 0, Connections::disconnect_older( $newest, $this->author ) );
	}

	public function test_disconnect_requires_nonce(): void {
		$grant = $this->grant( $this->author );
		$older = $this->grant( $this->author );
		$other = $this->grant( $this->author );
		$cases = array(
			'no nonce'                      => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ) ),
			'another grant\'s'              => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $other ),
			'the other action\'s'           => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_older_' . $grant ),
			'older without nonce'           => array( 'handle_disconnect_older', array( 'grant_id' => (string) $older ) ),
			'older, plain disconnect nonce' => array( 'handle_disconnect_older', array( 'grant_id' => (string) $older ), 'aiwm_disconnect_' . $older ),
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
		$this->assertStringContainsString( esc_html( Server::url() ), $page, 'the How to connect line names the MCP URL' );
		$this->assertStringContainsString( 'Your AI app writes drafts by default. It publishes only when you switch publishing on for it below.', $page );
		$this->assertStringNotContainsString( '<script', $page, 'no inline script on the page' );
	}

	/** A connection missing a tool it would get by connecting again says so, by label, escaped; an unchanged one does not. */
	public function test_a_reconnect_hint_names_tools_that_need_a_new_connection(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools_file' => self::fixture( 'destructive.tools.json' ) ) ) ) );
		$this->switch_feature( 'notes', true );
		$client = Clients::register(
			array(
				'client_name'   => 'Example App',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$all    = Features::approvals( Features::listed() );
		$change = static function ( string $name, array $field ) use ( $all ): array {
			return array_map( static fn( $e ) => $name === $e['name'] ? array_merge( $e, $field ) : $e, $all );
		};
		$hint   = 'Some tools need you to connect again:';

		// Approved while acme/remember was not destructive; it is now.
		Tokens::create_grant( $client, $this->author, $change( 'acme/remember', array( 'destructive' => false ) ) );
		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( $hint . ' Remember a &lt;note&gt;.', $page );
		$this->assertStringNotContainsString( 'Remember a <note>', $page );
		$this->assertSame( 1, substr_count( $page, $hint ) );

		// Approved from another provider.
		Tokens::create_grant( $client, $this->other, $change( 'ai-with-me/site-info', array( 'provider' => 'someone-else' ) ) );
		$this->assertStringContainsString( $hint . ' ' . wp_get_ability( 'ai-with-me/site-info' )->get_label() . '.', $this->page_as( $this->other ) );

		// The control: a connection whose approvals are all still served shows no hint.
		Tokens::create_grant( $client, $this->admin, $all );
		$this->assertSame( 2, substr_count( $this->page_as( $this->admin ), $hint ), 'the admin sees all three; only the first two hint' );

		// A switched-off feature is not offered by reconnecting, so it never hints.
		$this->switch_feature( 'notes', false );
		$this->assertStringNotContainsString( $hint, $this->page_as( $this->author ), 'a switched-off feature' );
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
				Connections::add_page();
				$pagenow     = 'options-general.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$plugin_page = Connections::SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$this->assertSame( $may, user_can_access_admin_page(), "user {$user}" );
			}
			$this->assertNotSame( '', $this->page_as( $this->author ) );
		} finally {
			list( $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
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
