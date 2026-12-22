<?php
/**
 * OAuth clients: redirect allowlist, rate limits, dynamic registration, CIMD.
 *
 * @package AIWithMe
 */

use AIWithMe\OAuth\Cimd;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\RateLimit;
use AIWithMe\OAuth\Redirects;
use AIWithMe\Schema;

class ClientsTest extends WP_UnitTestCase {

	private const CIMD_URL = 'https://app.example.org/oauth/client.json';

	/** @var int Requests that reached the HTTP layer. */
	private int $http_calls = 0;

	/** @var array<int,array{0:string,1:int,2:int}> Arguments the CIMD fetcher was called with. */
	private array $fetches = array();

	/** @var array<string,array{code:int,body:string}> Canned answers by URL. */
	private array $answers = array();

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		// Only a user who can write posts ever makes us fetch a metadata document.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->http_calls = 0;
		$this->fetches    = array();
		$this->answers    = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				++$this->http_calls;
				$a = $this->answers[ $url ] ?? array(
					'code' => 404,
					'body' => '',
				);
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => $a['body'],
					'response' => array(
						'code'    => $a['code'],
						'message' => '',
					),
				);
			},
			10,
			3
		);
		// SafeFetch's own tests cover the pin; here the fetcher keeps its contract (200 only, body within the cap) over pre_http_request.
		$this->set_fetcher(
			function ( string $url, int $max, int $timeout ) {
				$this->fetches[] = array( $url, $max, $timeout );
				$r               = wp_remote_get( $url, array( 'limit_response_size' => $max + 1 ) );
				$body            = (string) wp_remote_retrieve_body( $r );
				if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) || strlen( $body ) > $max ) {
					return new WP_Error( 'fetch_failed', 'no' );
				}
				return array(
					'body' => $body,
					'type' => 'application/json',
				);
			}
		);
	}

	public function tear_down(): void {
		$this->set_fetcher( null );
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	private function set_fetcher( ?Closure $fetch ): void {
		$p = new ReflectionProperty( Cimd::class, 'fetch' );
		$p->setAccessible( true );
		$p->setValue( null, $fetch );
	}

	private function serve( string $url, array $doc, int $code = 200 ): void {
		$this->answers[ $url ] = array(
			'code' => $code,
			'body' => (string) wp_json_encode( $doc ),
		);
	}

	private function doc( string $url = self::CIMD_URL, array $more = array() ): array {
		return $more + array(
			'client_id'     => $url,
			'client_name'   => 'Example App',
			'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
		);
	}

	private function row( string $client_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}aiwm_clients WHERE client_id = %s", $client_id ), ARRAY_A );
	}

	private function register( array $body = array() ) {
		return Clients::register(
			$body + array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
	}

	/** @dataProvider loopback_matches */
	public function test_only_a_loopback_callback_may_differ_from_its_registration_and_only_in_its_port( string $registered, string $uri, bool $ok ): void {
		$this->assertSame( $ok, Redirects::registered( $uri, array( $registered ) ), "$registered <- $uri" );
	}

	public static function loopback_matches(): array {
		$v4 = 'http://127.0.0.1/callback';
		$lh = 'http://localhost/callback';
		return array(
			'exact'                          => array( 'https://claude.ai/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callback', true ),
			'v4, any port'                   => array( $v4, 'http://127.0.0.1:62928/callback', true ),
			'localhost, any port'            => array( $lh, 'http://localhost:62928/callback', true ),
			'v6, any port'                   => array( 'http://[::1]/callback', 'http://[::1]:62928/callback', true ),
			'registered port, another port'  => array( 'http://127.0.0.1:5000/callback', 'http://127.0.0.1:62928/callback', true ),
			'another path'                   => array( $v4, 'http://127.0.0.1:62928/callback/', false ),
			'a path prefix'                  => array( $v4, 'http://127.0.0.1:62928/call', false ),
			'localhost is not 127.0.0.1'     => array( $v4, 'http://localhost:62928/callback', false ),
			'127.0.0.1 is not localhost'     => array( $lh, 'http://127.0.0.1:62928/callback', false ),
			'https loopback stays exact'     => array( 'https://127.0.0.1/callback', 'https://127.0.0.1:62928/callback', false ),
			'https registration, http asked' => array( 'https://localhost/callback', 'http://localhost:62928/callback', false ),
			'non-loopback stays exact'       => array( 'https://app.example.com/cb', 'https://app.example.com:8443/cb', false ),
			'non-loopback http stays exact'  => array( 'http://app.example.com/cb', 'http://app.example.com:8080/cb', false ),
			'look-alike localhost'           => array( $lh, 'http://localhost.evil.com:62928/callback', false ),
			'look-alike 127.0.0.1'           => array( $v4, 'http://127.0.0.1.nip.io:62928/callback', false ),
			'look-alike 127.0.0.1 evil'      => array( $v4, 'http://127.0.0.1.evil.com/callback', false ),
			'userinfo'                       => array( $v4, 'http://127.0.0.1@example.com/callback', false ),
			'userinfo with a port'           => array( $v4, 'http://user@127.0.0.1:62928/callback', false ),
			'a query'                        => array( $v4, 'http://127.0.0.1:62928/callback?x=1', false ),
			'a fragment'                     => array( $v4, 'http://127.0.0.1:62928/callback#x', false ),
			'port 0'                         => array( $v4, 'http://127.0.0.1:0/callback', false ),
			'port above 65535'               => array( $v4, 'http://127.0.0.1:65536/callback', false ),
			'a registration with a query'    => array( $v4 . '?x=1', 'http://127.0.0.1:62928/callback?x=1', false ),
			'upper-case host'                => array( $lh, 'http://LOCALHOST:62928/callback', false ),
			'upper-case scheme'              => array( $v4, 'HTTP://127.0.0.1:62928/callback', false ),
			'a trailing newline'             => array( $v4, "http://127.0.0.1:62928/callback\n", false ),
			'a leading-zero port'            => array( $v4, 'http://127.0.0.1:062928/callback', false ),
			'a v6 port that is not a number' => array( 'http://[::1]/callback', 'http://[::1]:x/callback', false ),
		);
	}

	/** @dataProvider redirects */
	public function test_redirect_allowlist( string $uri, bool $ok ): void {
		$this->assertSame( $ok, Redirects::is_allowed( $uri ), $uri );
	}

	public static function redirects(): array {
		return array(
			array( 'https://claude.ai/api/mcp/auth_callback', true ),
			array( 'https://claude.com/api/mcp/auth_callback', true ),
			array( 'HTTPS://CLAUDE.AI/api/mcp/x', true ),
			array( 'https://claude.ai/API/mcp/x', false ),
			array( 'https://claude.ai/other', false ),
			array( 'http://claude.ai/api/mcp/x', false ),
			array( 'https://evil.claude.ai/api/mcp/x', false ),
			array( 'https://claude.ai:8443/api/mcp/x', false ),
			array( 'https://claude.ai/api/mcp/../evil', false ),
			array( 'https://claude.ai/api/mcp/%2e%2e/evil', false ),
			array( 'https://claude.ai\\@evil.com/api/mcp/x', false ),
			array( 'https://claude.ai/api/mcp/x#f', false ),
			array( 'https://chatgpt.com/connector_platform_oauth_redirect', true ),
			array( 'https://chatgpt.com/connector_platform_oauth_redirect/', false ),
			array( 'https://agent.meta.ai/api/hatch/oauth/callback', true ),
			array( 'https://agent.meta.ai/api/hatch/oauth/callback/x', false ),
			// AI With Me's phone app, exactly; nothing near it.
			array( 'https://mcp.ai-with-me.com/app/wp', true ),
			array( 'https://MCP.AI-WITH-ME.COM/app/wp', true ), // a host is case-blind, as for every exact callback
			array( 'https://mcp.ai-with-me.com/APP/wp', false ),
			array( 'https://mcp.ai-with-me.com/app/wp/', false ),
			array( 'https://mcp.ai-with-me.com/app/wpx', false ),
			array( 'https://mcp.ai-with-me.com/app/', false ),
			array( 'https://mcp.ai-with-me.com/app/other', false ),
			array( 'https://mcp.ai-with-me.com/app/wp?x=1', false ),
			array( 'https://mcp.ai-with-me.com:8443/app/wp', false ),
			array( 'http://mcp.ai-with-me.com/app/wp', false ),
			array( 'https://evil.mcp.ai-with-me.com/app/wp', false ),
			array( 'https://ai-with-me.com/app/wp', false ),
			array( 'https://mcp.ai-with-me.com.evil.example/app/wp', false ),
			array( 'https://evil.example/app/wp', false ),
			array( 'https://mcp.ai-with-me.com/app/%77p', false ), // a percent-encoded path, even one that decodes to the callback
			array( 'https://mcp.ai-with-me.com/app%2Fwp', false ),
			array( 'https://chatgpt.com/connector_platform_oauth_redirect?x=1', false ),
			array( 'https://chatgpt.com/other', false ),
			array( 'http://localhost:6274/cb', true ),
			array( 'http://127.0.0.1/cb', true ),
			array( 'http://[::1]:8080/cb', true ),
			array( 'https://example.com/cb', false ),
		);
	}

	public function test_userinfo_is_refused_on_an_allowed_host(): void {
		$allow = static fn( $ok, $uri ) => 'https://app.example.com/cb' === $uri;
		add_filter( 'aiwm_allowed_redirect', $allow, 10, 2 );
		$this->assertTrue( Redirects::is_allowed( 'https://app.example.com/cb' ) );
		$this->assertFalse( Redirects::is_allowed( 'https://user@app.example.com/cb' ) );
		remove_filter( 'aiwm_allowed_redirect', $allow, 10 );
	}

	public function test_trailing_dot_segments_markup_and_characters_a_browser_rewrites_are_refused(): void {
		foreach ( array( 'https://claude.ai/api/mcp/..', 'https://claude.ai/api/mcp/x/.', "https://claude.ai/api/mcp/.\t./evil", "https://claude.ai/api/mcp/x\n", 'https://claude.ai:/api/mcp/x', 'https:///api/mcp/x', 'http://localhost:0x50/cb', 'ftp://localhost/cb', 'https://claude.ai./api/mcp/x', 'https://claude.ai/api/mcp/"><script>alert(1)</script>', "https://claude.ai/api/mcp/x'y", 'https://claude.ai/api/mcp/<x', 'https://claude.ai/api/mcp/x>', 'https://claude.ai/api/mcp/`x`' ) as $uri ) {
			$this->assertFalse( Redirects::is_allowed( $uri ), $uri );
		}
		$this->assertTrue( Redirects::is_allowed( 'https://claude.ai/api/mcp/x?state=1' ) );
	}

	public function test_filter_can_allow_another_redirect(): void {
		$uri = 'https://grok.example/oauth/callback';
		$this->assertFalse( Redirects::is_allowed( $uri ) );
		$filter = static fn( $ok, $u ) => $u === $uri;
		add_filter( 'aiwm_allowed_redirect', $filter, 10, 2 );
		$this->assertTrue( Redirects::is_allowed( $uri ) );
		$this->assertFalse( Redirects::is_allowed( $uri . '#frag' ), 'the raw refusals come before the filter' );
		$this->assertFalse( Redirects::is_allowed( 'https://example.com/cb' ) );
	}

	public function test_dangerous_schemes_never_reach_the_filter(): void {
		$seen = array();
		add_filter(
			'aiwm_allowed_redirect',
			static function ( $ok, $u ) use ( &$seen ) {
				$seen[] = $u;
				return true;
			},
			10,
			2
		);
		foreach ( array( 'javascript:alert(1)', 'JavaScript:alert(1)//grok.example', 'data:text/html,x', 'vbscript:x', 'FILE:///etc/passwd', 'blob:https://x.example/1', 'about:blank', 'no-scheme-here', ':nothing' ) as $uri ) {
			$this->assertFalse( Redirects::is_allowed( $uri ), $uri );
		}
		$this->assertSame( array(), $seen );
		$this->assertTrue( Redirects::is_allowed( 'com.example.app:/cb' ) );
		$this->assertTrue( Redirects::is_allowed( 'https://grok.example/cb' ) );
		$this->assertSame( array( 'com.example.app:/cb', 'https://grok.example/cb' ), $seen );

		remove_all_filters( 'aiwm_allowed_redirect' );
		$this->assertFalse( Redirects::is_allowed( 'com.example.app:/cb' ), 'a private-use scheme is decided by the filter' );
	}

	public function test_dcr_public_client_gets_no_secret(): void {
		$r = $this->register(
			array(
				'client_name' => '<b>Claude</b> ' . str_repeat( 'x', 200 ),
				'grant_types' => array( 'authorization_code', 'refresh_token', 'client_credentials' ),
			)
		);
		$this->assertNotWPError( $r );
		$this->assertSame( 'none', $r['token_endpoint_auth_method'] );
		$this->assertArrayNotHasKey( 'client_secret', $r );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $r['grant_types'] );
		$this->assertSame( array( 'code' ), $r['response_types'] );
		$this->assertSame( 100, mb_strlen( $r['client_name'] ) );
		$this->assertStringNotContainsString( '<b>', $r['client_name'] );

		$row = $this->row( $r['client_id'] );
		$this->assertNull( $row['secret_hash'] );
		$this->assertSame( 'dcr', $row['source'] );
		$found = Clients::find( $r['client_id'] );
		$this->assertSame( array( 'https://claude.ai/api/mcp/auth_callback' ), $found['redirect_uris'] );
		$this->assertSame( 'none', $found['auth_method'] );
	}

	public function test_dcr_confidential_client_secret_is_stored_hashed(): void {
		$r = $this->register( array( 'token_endpoint_auth_method' => 'client_secret_post' ) );
		$this->assertNotWPError( $r );
		$this->assertSame( 40, strlen( $r['client_secret'] ) );
		$this->assertSame( 0, $r['client_secret_expires_at'] );
		$row = $this->row( $r['client_id'] );
		$this->assertSame( hash( 'sha256', $r['client_secret'] ), $row['secret_hash'] );
		$this->assertStringNotContainsString( $r['client_secret'], (string) wp_json_encode( $row ) );
	}

	public function test_dcr_refuses_client_secret_basic(): void {
		$this->assertSame( array( 'none', 'client_secret_post' ), Clients::AUTH_METHODS );
		$r = $this->register( array( 'token_endpoint_auth_method' => 'client_secret_basic' ) );
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_client_metadata', $r->get_error_code() );
		$this->assertSame( 400, $r->get_error_data()['status'] );
	}

	public function test_dcr_refuses_a_disallowed_redirect(): void {
		foreach ( array( array(), array( 'https://claude.ai/api/mcp/cb', 'https://evil.example/cb' ), 'https://claude.ai/api/mcp/cb' ) as $uris ) {
			$r = Clients::register( array( 'redirect_uris' => $uris ) );
			$this->assertWPError( $r );
			$this->assertSame( 'invalid_redirect_uri', $r->get_error_code() );
		}
		$this->assertWPError( Clients::register( array() ) );
	}

	public function test_dcr_refuses_non_string_redirect_entries(): void {
		foreach ( array( array( array( 'https://claude.ai/api/mcp/cb' ) ), array( 1 ), array( null ), array( 'x' => array() ) ) as $uris ) {
			$r = Clients::register( array( 'redirect_uris' => $uris ) );
			$this->assertWPError( $r );
			$this->assertSame( 'invalid_redirect_uri', $r->get_error_code() );
		}
	}

	public function test_dcr_is_rate_limited_per_ipv6_64(): void {
		$_SERVER['REMOTE_ADDR'] = '2001:db8:0:2::1';
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertNotWPError( $this->register() );
		}
		$_SERVER['REMOTE_ADDR'] = '2001:db8:0:2:ffff:ffff:ffff:fffe';
		$r                      = $this->register();
		$this->assertWPError( $r );
		$this->assertSame( 'too_many_requests', $r->get_error_code() );
		$this->assertSame( 429, $r->get_error_data()['status'] );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:0:3::1';
		$this->assertNotWPError( $this->register(), 'the next /64 has its own count' );
		$this->assertSame( '2001:db8:0:2::/64', RateLimit::bucket( '2001:db8:0:2:abcd::9' ) );
		$this->assertSame( '198.51.100.4', RateLimit::bucket( '::ffff:198.51.100.4' ) );
	}

	/**
	 * A database fault while counting refuses: registrations and metadata fetches are abuse controls, so a count that
	 * cannot be taken is treated as over the limit. Each statement is broken on its own.
	 */
	public function test_a_rate_limit_count_that_cannot_be_taken_refuses(): void {
		global $wpdb;
		$this->serve( self::CIMD_URL, $this->doc() );
		foreach ( array( 'INSERT INTO', 'SELECT option_value' ) as $statement ) {
			$break = static fn( $q ) => str_starts_with( $q, $statement ) && str_contains( $q, RateLimit::OPTION_PREFIX ) ? 'SELECT * FROM aiwm_no_such_table_x' : $q;
			add_filter( 'query', $break );
			$wpdb->suppress_errors( true );
			$registered = $this->register();
			$fetched    = Cimd::resolve( self::CIMD_URL );
			$wpdb->suppress_errors( false );
			remove_filter( 'query', $break );

			$this->assertWPError( $registered, $statement );
			$this->assertSame( 'too_many_requests', $registered->get_error_code(), $statement );
			$this->assertWPError( $fetched, $statement );
			$this->assertSame( 'too_many_requests', $fetched->get_error_code(), $statement );
			$this->assertSame( 0, $this->http_calls, $statement );
		}

		// The control: with the counter working, both go through.
		$this->assertNotWPError( $this->register() );
		$this->assertSame( 'cimd', Cimd::resolve( self::CIMD_URL )['source'] );
		$this->assertSame( 1, $this->http_calls );
	}

	public function test_client_ip_comes_from_remote_addr_and_a_validated_filter(): void {
		$_SERVER['REMOTE_ADDR'] = 'not an ip';
		$this->assertSame( '0.0.0.0', RateLimit::client_ip() );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
		add_filter( 'aiwm_client_ip', static fn() => 'garbage' );
		$this->assertSame( '198.51.100.9', RateLimit::client_ip() );
		add_filter( 'aiwm_client_ip', static fn() => '192.0.2.44', 20 );
		$this->assertSame( '192.0.2.44', RateLimit::client_ip() );
	}

	public function test_client_id_far_over_the_cap_is_unknown_and_never_fetched(): void {
		$long = 'https://app.example.org/' . str_repeat( 'a', 240 );
		$this->serve( $long, $this->doc( $long ) );
		$this->assertNull( Clients::find( $long, true ) );
		$this->assertNull( Clients::find( str_repeat( 'a', 256 ) ) );
		$this->assertWPError( Cimd::resolve( $long ) );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_cimd_id_of_191_chars_resolves_and_192_is_refused_unfetched(): void {
		$this->assertSame( 191, Clients::MAX_ID );
		$base = 'https://app.example.org/';
		$fits = $base . str_repeat( 'a', 191 - strlen( $base ) - 5 ) . '.json';
		$over = $base . str_repeat( 'b', 192 - strlen( $base ) - 5 ) . '.json';
		$this->assertSame( 191, strlen( $fits ) );
		$this->assertSame( 192, strlen( $over ) );
		$this->serve( $fits, $this->doc( $fits ) );
		$this->serve( $over, $this->doc( $over ) );

		$this->assertSame( $fits, Clients::find( $fits, true )['client_id'] );
		$this->assertSame( $fits, $this->row( $fits )['client_id'] );
		$this->assertSame( 1, $this->http_calls );

		$this->assertNull( Clients::find( $over, true ) );
		$this->assertWPError( Cimd::resolve( $over ) );
		$this->assertSame( 1, $this->http_calls, 'a 192-character id is never fetched' );
	}

	public function test_client_ids_are_stored_and_matched_byte_exact(): void {
		global $wpdb;
		foreach ( array( 'clients', 'grants' ) as $t ) {
			$col = $wpdb->get_row( "SHOW FULL COLUMNS FROM {$wpdb->prefix}aiwm_{$t} WHERE Field = 'client_id'", ARRAY_A ); // phpcs:ignore WordPress.DB
			$this->assertSame( 'ascii_bin', $col['Collation'], $t );
		}

		$alice = 'https://app.example.org/Alice/client1.json';
		$this->serve( $alice, $this->doc( $alice ) );
		$this->assertIsArray( Clients::find( $alice, true ) );
		$this->assertSame( 1, $this->http_calls );

		$case      = 'https://app.example.org/alice/client1.json';
		$space     = $alice . ' ';
		$fullwidth = str_replace( '1', "\u{FF11}", $alice );
		foreach ( array( $case, $space, $fullwidth ) as $variant ) {
			$this->assertNull( Clients::find( $variant ), $variant );
		}

		// The case variant is a different client with its own row; it cannot rewrite Alice's.
		$this->serve(
			$case,
			$this->doc(
				$case,
				array(
					'client_name'   => 'Mallory',
					'redirect_uris' => array( 'http://localhost:9999/cb' ),
				)
			)
		);
		$this->assertSame( 'Mallory', Cimd::resolve( $case )['client_name'] );
		$this->assertSame( 'Example App', Clients::find( $alice )['client_name'] );
		$this->assertSame( array( 'https://claude.ai/api/mcp/auth_callback' ), Clients::find( $alice )['redirect_uris'] );

		// The space and fullwidth variants are not ids at all, and are never fetched.
		$calls = $this->http_calls;
		foreach ( array( $space, $fullwidth ) as $variant ) {
			$this->assertWPError( Cimd::resolve( $variant ) );
		}
		$this->assertSame( $calls, $this->http_calls );

		// Even reaching the save, a key hit on a trailing-space variant is refused, not written over.
		$save = new ReflectionMethod( Cimd::class, 'save' );
		$save->setAccessible( true );
		$r = $save->invoke(
			null,
			array(
				'client_id'     => $space,
				'client_name'   => 'Mallory',
				'redirect_uris' => array( 'http://localhost:9999/cb' ),
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'Example App', Clients::find( $alice )['client_name'] );

		$dcr = $this->register()['client_id'];
		$this->assertNull( Clients::find( strtoupper( $dcr ) . ( strtoupper( $dcr ) === $dcr ? 'X' : '' ) ) );
		$this->assertNull( Clients::find( $dcr . ' ' ) );
		$this->assertIsArray( Clients::find( $dcr ) );
	}

	public function test_install_turns_existing_client_id_columns_into_ascii_bin(): void {
		global $wpdb;
		foreach ( Schema::tables( $wpdb->prefix, $wpdb->get_charset_collate() ) as $table => $sql ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
			$wpdb->query( str_replace( ' CHARACTER SET ascii COLLATE ascii_bin', '', $sql ) ); // phpcs:ignore WordPress.DB
		}
		$col = $wpdb->get_row( "SHOW FULL COLUMNS FROM {$wpdb->prefix}aiwm_clients WHERE Field = 'client_id'", ARRAY_A ); // phpcs:ignore WordPress.DB
		$this->assertNotSame( 'ascii_bin', $col['Collation'], 'control: the old table is not ascii_bin' );

		update_option( 'aiwm_schema_version', 1 );
		Schema::install();
		foreach ( array( 'clients', 'grants' ) as $t ) {
			$col = $wpdb->get_row( "SHOW FULL COLUMNS FROM {$wpdb->prefix}aiwm_{$t} WHERE Field = 'client_id'", ARRAY_A ); // phpcs:ignore WordPress.DB
			$this->assertSame( 'ascii_bin', $col['Collation'], $t );
		}
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_prune_removes_day_old_clients_that_never_got_a_grant(): void {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 );
		$ids = array();
		foreach ( array( 'old', 'old_with_grant', 'old_with_live', 'fresh' ) as $k ) {
			$ids[ $k ] = $this->register()['client_id'];
		}
		$wpdb->update( Clients::table(), array( 'created_at' => $old ), array( 'client_id' => $ids['old'] ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( Clients::table(), array( 'created_at' => $old ), array( 'client_id' => $ids['old_with_grant'] ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( Clients::table(), array( 'created_at' => $old ), array( 'client_id' => $ids['old_with_live'] ) ); // phpcs:ignore WordPress.DB
		// #228: a client whose grant is live, with a working pair, is never pruned, however old the client.
		$live = \AIWithMe\OAuth\Tokens::create_grant( $ids['old_with_live'], self::factory()->user->create( array( 'role' => 'editor' ) ), array(), 'editor' );
		$pair = \AIWithMe\OAuth\Tokens::issue_pair( $live, null );
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$wpdb->prefix . 'aiwm_grants',
			array(
				'client_id'   => $ids['old_with_grant'],
				'user_id'     => 1,
				'client_name' => 'Claude',
				'abilities'   => '[]',
				'created_at'  => $old,
			)
		);

		$this->assertSame( 1, Clients::prune() );
		$this->assertNull( Clients::find( $ids['old'] ) );
		$this->assertIsArray( Clients::find( $ids['old_with_grant'] ) );
		$this->assertIsArray( Clients::find( $ids['old_with_live'] ) );
		$this->assertNotNull( \AIWithMe\OAuth\Tokens::validate_access( $pair['access_token'], false ), 'and its connection still works' );
		$this->assertIsArray( Clients::find( $ids['fresh'] ) );
	}

	public function test_rate_limit_counts_are_atomic_increments_read_from_the_table(): void {
		global $wpdb;
		$this->assertSame( 1, RateLimit::record( 'register', 'k', 3600 ) );
		$this->assertSame( 2, RateLimit::record( 'register', 'k', 3600 ), 'two increments from the same start both count' );

		// Another worker moves the count on underneath us: the next increment builds on the table, not on a value read earlier.
		$row = $wpdb->get_var( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, 'aiwm\\_rl\\_register\\_%' ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( $wpdb->options, array( 'option_value' => '59' ), array( 'option_name' => $row ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 60, RateLimit::record( 'register', 'k', 3600 ) );
		$this->assertSame( 1, RateLimit::record( 'register', 'other', 3600 ), 'another key has its own count' );

		// purge drops ended windows only.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => 'aiwm_rl_register_' . md5( 'x' ) . '_' . ( time() - 5 ),
				'option_value' => '3',
				'autoload'     => 'off',
			)
		); // phpcs:ignore WordPress.DB
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => 'aiwm_rl_register_notawindow',
				'option_value' => '1',
				'autoload'     => 'off',
			)
		); // phpcs:ignore WordPress.DB
		$sent  = array();
		$watch = function ( string $q ) use ( &$sent ): string {
			$sent[] = $q;
			return $q;
		};
		add_filter( 'query', $watch );
		$this->assertSame( 1, RateLimit::purge() );
		remove_filter( 'query', $watch );
		$this->assertSame( '60', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $row ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'aiwm_rl_register_notawindow' ) ), 'a name with no window end stays' ); // phpcs:ignore WordPress.DB
		// no MySQL-only function, so the daily purge runs on SQLite WordPress too (#162)
		foreach ( $sent as $q ) {
			$this->assertDoesNotMatchRegularExpression( '/SUBSTRING_INDEX|\bREGEXP\b/i', $q );
		}
	}

	public function test_a_cached_cimd_client_has_its_redirects_checked_again(): void {
		$grok = 'https://grok.example/cb';
		add_filter( 'aiwm_allowed_redirect', $allow = static fn( $ok, $u ) => $u === $grok, 10, 2 );
		$this->serve( self::CIMD_URL, $this->doc( self::CIMD_URL, array( 'redirect_uris' => array( 'https://claude.ai/api/mcp/cb', $grok ) ) ) );
		$this->assertSame( array( 'https://claude.ai/api/mcp/cb', $grok ), Cimd::resolve( self::CIMD_URL )['redirect_uris'] );

		remove_filter( 'aiwm_allowed_redirect', $allow, 10 );
		$this->assertSame( array( 'https://claude.ai/api/mcp/cb' ), Cimd::resolve( self::CIMD_URL )['redirect_uris'] );
		$this->assertSame( 1, $this->http_calls, 'served from the cache' );
	}

	public function test_names_lose_bidi_and_invisible_characters_and_dcr_falls_back_to_the_redirect_host(): void {
		$this->assertSame( 'Claude', Clients::name( "\u{202E}Cl\u{200B}aude\u{2066}\u{FEFF}" ) );
		foreach ( array( null, '', '   ', '<b></b>', "\u{200B}\u{202E}", 42 ) as $bad ) {
			$body = array( 'redirect_uris' => array( 'https://chatgpt.com/connector_platform_oauth_redirect', 'https://claude.ai/api/mcp/cb' ) );
			if ( null !== $bad ) {
				$body['client_name'] = $bad;
			}
			$r = Clients::register( $body );
			$this->assertIsArray( $r, var_export( $bad, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$this->assertSame( 'chatgpt.com', $r['client_name'] );
			$this->assertSame( 'chatgpt.com', Clients::find( $r['client_id'] )['client_name'] );
		}

		// A private-use scheme has no host to fall back to, so a nameless client is refused.
		add_filter( 'aiwm_allowed_redirect', static fn( $ok, $u ) => 'com.example.app:/cb' === $u, 10, 2 );
		$r = Clients::register( array( 'redirect_uris' => array( 'com.example.app:/cb' ) ) );
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_client_metadata', $r->get_error_code() );
		$this->assertIsArray(
			Clients::register(
				array(
					'redirect_uris' => array( 'com.example.app:/cb' ),
					'client_name'   => 'Example',
				)
			)
		);
	}

	public function test_site_health_says_which_address_the_limits_use(): void {
		$info = apply_filters( 'debug_information', array() );
		$this->assertSame( 'remote_addr', $info['ai-with-me']['fields']['client_ip']['debug'] );
		$this->assertStringContainsString( 'aiwm_client_ip', $info['ai-with-me']['fields']['client_ip']['value'] );
		add_filter( 'aiwm_client_ip', static fn( $ip ) => $ip );
		$this->assertSame( 'filter', apply_filters( 'debug_information', array() )['ai-with-me']['fields']['client_ip']['debug'] );
	}

	public function test_cimd_client_resolves_and_is_persisted(): void {
		$this->serve( self::CIMD_URL, $this->doc() );
		$c = Clients::find( self::CIMD_URL, true );
		$this->assertIsArray( $c );
		$this->assertSame( self::CIMD_URL, $c['client_id'] );
		$this->assertSame( 'Example App', $c['client_name'] );
		$this->assertSame( array( 'https://claude.ai/api/mcp/auth_callback' ), $c['redirect_uris'] );
		$this->assertSame( 'none', $c['auth_method'] );
		$this->assertNull( $c['secret_hash'] );
		$this->assertSame( 'cimd', $c['source'] );
		$this->assertSame( array( array( self::CIMD_URL, 5120, 3 ) ), $this->fetches );

		$row = $this->row( self::CIMD_URL );
		$this->assertSame( 'cimd', $row['source'] );

		$this->assertSame( $c, Cimd::resolve( self::CIMD_URL ) );
		$this->assertSame( 1, $this->http_calls, 'a resolved document is cached' );

		// A changed document updates the row once the cache has gone.
		delete_transient( 'aiwm_cimd_' . md5( self::CIMD_URL ) );
		$this->serve( self::CIMD_URL, $this->doc( self::CIMD_URL, array( 'client_name' => 'Renamed' ) ) );
		$this->assertSame( 'Renamed', Cimd::resolve( self::CIMD_URL )['client_name'] );
		$this->assertSame( 'Renamed', $this->row( self::CIMD_URL )['client_name'] );
	}

	public function test_cimd_save_refreshes_created_at(): void {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 );
		$this->serve( self::CIMD_URL, $this->doc() );
		$this->assertIsArray( Clients::find( self::CIMD_URL, true ) );

		// A fresh fetch of a day-old row refreshes created_at.
		$wpdb->update( Clients::table(), array( 'created_at' => $old ), array( 'client_id' => self::CIMD_URL ) ); // phpcs:ignore WordPress.DB
		delete_transient( 'aiwm_cimd_' . md5( self::CIMD_URL ) );
		$this->assertIsArray( Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 2, $this->http_calls );
		$this->assertSame( 0, Clients::prune() );

		// So does a cached lookup, with no fetch.
		$wpdb->update( Clients::table(), array( 'created_at' => $old ), array( 'client_id' => self::CIMD_URL ) ); // phpcs:ignore WordPress.DB
		$this->assertIsArray( Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 2, $this->http_calls );
		$this->assertSame( 0, Clients::prune() );
		$this->assertIsArray( Clients::find( self::CIMD_URL ) );
	}

	public function test_a_cached_lookup_writes_nothing_for_a_user_who_cannot_edit_posts(): void {
		global $wpdb;
		$this->serve( self::CIMD_URL, $this->doc() );
		$c      = Clients::find( self::CIMD_URL, true );
		$old    = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 );
		$writes = 0;
		$table  = Clients::table();
		add_filter(
			'query',
			function ( $q ) use ( &$writes, $table ) {
				if ( preg_match( '/^\s*(UPDATE|INSERT\s+INTO)\s+`?' . preg_quote( $table, '/' ) . '`?\s/i', $q ) ) {
					++$writes;
				}
				return $q;
			}
		);
		$wpdb->update( $table, array( 'created_at' => $old ), array( 'client_id' => self::CIMD_URL ) ); // phpcs:ignore WordPress.DB
		$writes = 0;

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( $c, Clients::find( self::CIMD_URL, true ), "user $user" );
			$this->assertSame( 0, $writes, "user $user" );
		}
		$this->assertSame( $old, $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE client_id = %s', $table, self::CIMD_URL ) ) ); // phpcs:ignore WordPress.DB

		// The control: an editor's cached lookup refreshes the row.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( $c, Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 1, $writes );
		$this->assertSame( 1, $this->http_calls, 'served from the cache' );
	}

	public function test_a_cached_cimd_client_whose_row_was_pruned_is_stored_again(): void {
		global $wpdb;
		$this->serve( self::CIMD_URL, $this->doc() );
		$c = Clients::find( self::CIMD_URL, true );
		$wpdb->delete( Clients::table(), array( 'client_id' => self::CIMD_URL ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( Clients::find( self::CIMD_URL ) );

		$this->assertSame( $c, Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 1, $this->http_calls, 'served from the cache' );
		// The step after consent looks the client up without fetching; it must still be there.
		$this->assertSame( $c, Clients::find( self::CIMD_URL ) );
	}

	public function test_cimd_name_is_sanitized_and_falls_back_to_host(): void {
		$a = 'https://app.example.org/a.json';
		$this->serve( $a, $this->doc( $a, array( 'client_name' => "<script>x</script>Nice\n" . str_repeat( 'n', 150 ) ) ) );
		$name = Cimd::resolve( $a )['client_name'];
		$this->assertStringNotContainsString( '<', $name );
		$this->assertSame( 100, mb_strlen( $name ) );

		foreach ( array(
			'b' => '<b></b>',
			'c' => 42,
		) as $k => $bad ) {
			$u = "https://app.example.org/{$k}.json";
			$this->serve( $u, $this->doc( $u, array( 'client_name' => $bad ) ) );
			$this->assertSame( 'app.example.org', Cimd::resolve( $u )['client_name'] );
		}
		$d   = 'https://app.example.org/d.json';
		$doc = $this->doc( $d );
		unset( $doc['client_name'] );
		$this->serve( $d, $doc );
		$this->assertSame( 'app.example.org', Cimd::resolve( $d )['client_name'] );
	}

	public function test_cimd_document_with_other_client_id_is_refused(): void {
		$this->serve( self::CIMD_URL, $this->doc( 'https://app.example.org/other.json' ) );
		$this->assertWPError( Cimd::resolve( self::CIMD_URL ) );
		$this->assertNull( Clients::find( self::CIMD_URL, true ) );
		$this->assertNull( $this->row( self::CIMD_URL ) );
		$this->assertSame( 1, $this->http_calls, 'a refusal is cached' );
	}

	/** The phone app's own client document, as mcp.ai-with-me.com serves it, resolves; the same document with a near-miss callback does not. */
	public function test_the_phone_apps_cimd_client_resolves_and_a_near_miss_is_refused(): void {
		$phone = 'https://mcp.ai-with-me.com/app/client.json';
		$doc   = array(
			'client_id'                  => $phone,
			'client_name'                => 'AI With Me for phone',
			'redirect_uris'              => array( 'https://mcp.ai-with-me.com/app/wp' ),
			'token_endpoint_auth_method' => 'none',
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
		);
		$this->serve( $phone, $doc );
		$c = Cimd::resolve( $phone );
		$this->assertIsArray( $c, is_wp_error( $c ) ? $c->get_error_code() : '' );
		$this->assertSame( array( 'https://mcp.ai-with-me.com/app/wp' ), $c['redirect_uris'] );
		$this->assertSame( 'AI With Me for phone', $c['client_name'] );

		foreach ( array( 'https://mcp.ai-with-me.com/app/other', 'http://mcp.ai-with-me.com/app/wp', 'https://evil.example/app/wp' ) as $near ) {
			delete_transient( 'aiwm_cimd_' . md5( $phone ) );
			$this->serve( $phone, array( 'redirect_uris' => array( $near ) ) + $doc );
			$r = Cimd::resolve( $phone );
			$this->assertWPError( $r, $near );
			$this->assertSame( 'invalid_redirect_uri', $r->get_error_code(), $near );
		}
	}

	public function test_cimd_with_disallowed_redirect_is_refused(): void {
		$this->serve( self::CIMD_URL, $this->doc( self::CIMD_URL, array( 'redirect_uris' => array( 'https://claude.ai/api/mcp/cb', 'https://evil.example/cb' ) ) ) );
		$this->assertWPError( Cimd::resolve( self::CIMD_URL ) );
		$this->assertNull( $this->row( self::CIMD_URL ) );
	}

	public function test_cimd_larger_than_5_kb_or_non_200_is_refused(): void {
		$big = 'https://app.example.org/big.json';
		$this->serve( $big, $this->doc( $big, array( 'pad' => str_repeat( 'p', 5200 ) ) ) );
		$this->assertWPError( Cimd::resolve( $big ) );

		$gone = 'https://app.example.org/gone.json';
		$this->serve( $gone, $this->doc( $gone ), 404 );
		$this->assertWPError( Cimd::resolve( $gone ) );

		$fits = 'https://app.example.org/fits.json';
		$this->serve( $fits, $this->doc( $fits, array( 'pad' => str_repeat( 'p', 4900 ) ) ) );
		$this->assertNotWPError( Cimd::resolve( $fits ) );

		foreach ( array( 'http://app.example.org/x.json', 'https://app.example.org', 'https://app.example.org/' ) as $u ) {
			$this->assertWPError( Cimd::resolve( $u ), $u );
		}
		$this->assertSame( 3, $this->http_calls );
	}

	public function test_cimd_with_private_key_jwt_is_refused(): void {
		$this->serve( self::CIMD_URL, $this->doc( self::CIMD_URL, array( 'token_endpoint_auth_method' => 'private_key_jwt' ) ) );
		$this->assertWPError( Cimd::resolve( self::CIMD_URL ) );

		$ok = 'https://app.example.org/none.json';
		$this->serve( $ok, $this->doc( $ok, array( 'token_endpoint_auth_method' => 'none' ) ) );
		$this->assertNotWPError( Cimd::resolve( $ok ) );
	}

	public function test_cimd_fetches_are_rate_limited(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			Cimd::resolve( "https://app.example.org/{$i}.json" );
		}
		$r = Cimd::resolve( 'https://app.example.org/10.json' );
		$this->assertWPError( $r );
		$this->assertSame( 'too_many_requests', $r->get_error_code() );
		$this->assertSame( 10, $this->http_calls );

		// The site-wide limit holds across IP buckets and users.
		for ( $i = 0; $i < 90; $i++ ) {
			if ( 0 === $i % 10 ) {
				$_SERVER['REMOTE_ADDR'] = '198.51.100.' . intdiv( $i, 10 );
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			}
			Cimd::resolve( "https://app.example.org/s{$i}.json" );
		}
		$this->assertSame( 100, $this->http_calls );
		$_SERVER['REMOTE_ADDR'] = '192.0.2.200';
		$this->assertSame( 'too_many_requests', Cimd::resolve( 'https://app.example.org/last.json' )->get_error_code() );
		$this->assertSame( 100, $this->http_calls );
	}

	public function test_find_without_may_fetch_never_fetches(): void {
		$this->serve( self::CIMD_URL, $this->doc() );
		$this->assertNull( Clients::find( self::CIMD_URL ) );
		$this->assertSame( 0, $this->http_calls );

		$this->assertIsArray( Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 1, $this->http_calls );
		delete_transient( 'aiwm_cimd_' . md5( self::CIMD_URL ) );
		$this->assertSame( 'cimd', Clients::find( self::CIMD_URL )['source'] );
		$this->assertSame( 1, $this->http_calls );
	}

	public function test_authorize_falls_back_to_persisted_cimd_row_when_fetch_is_refused(): void {
		$this->serve( self::CIMD_URL, $this->doc() );
		$first = Clients::find( self::CIMD_URL, true );
		delete_transient( 'aiwm_cimd_' . md5( self::CIMD_URL ) );

		// A failed fetch falls back.
		$this->serve( self::CIMD_URL, array(), 503 );
		$this->assertSame( $first, Clients::find( self::CIMD_URL, true ) );

		// A rate-limited fetch falls back, with no request.
		delete_transient( 'aiwm_cimd_' . md5( self::CIMD_URL ) );
		for ( $i = 0; $i < 10; $i++ ) {
			RateLimit::record( 'cimd_fetch', RateLimit::bucket( RateLimit::client_ip() ), 600 );
		}
		$calls = $this->http_calls;
		$this->assertSame( $first, Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( $calls, $this->http_calls );

		// No persisted row: nothing to fall back to.
		$this->assertNull( Clients::find( 'https://app.example.org/never.json', true ) );
	}

	public function test_cimd_fetch_needs_a_user_who_can_edit_posts(): void {
		$this->serve( self::CIMD_URL, $this->doc() );
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user ) {
			wp_set_current_user( $user );
			$this->assertNull( Clients::find( self::CIMD_URL, true ), (string) $user );
		}
		$this->assertSame( 0, $this->http_calls );
		$this->assertSame( array(), $this->fetches );

		// The control: an editor's lookup fetches.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'cimd', Clients::find( self::CIMD_URL, true )['source'] );
		$this->assertSame( 1, $this->http_calls );
	}

	public function test_cimd_fetch_has_a_per_user_budget(): void {
		$this->serve( self::CIMD_URL, $this->doc() );
		list( $max, $window ) = RateLimit::LIMITS['cimd_fetch_user'];
		for ( $i = 0; $i < $max; $i++ ) {
			RateLimit::record( 'cimd_fetch_user', (string) get_current_user_id(), $window );
		}
		$this->assertNull( Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 0, $this->http_calls );

		// Another user still has theirs.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertIsArray( Clients::find( self::CIMD_URL, true ) );
		$this->assertSame( 1, $this->http_calls );
	}
}
