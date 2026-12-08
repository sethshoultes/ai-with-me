<?php
/**
 * Tokens, refresh rotation with a grace window, revocation and the token endpoint.
 *
 * @package AIWithMe
 */

use AIWithMe\Features;
use AIWithMe\OAuth\AuthCodes;
use AIWithMe\OAuth\Cimd;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\OneTime;
use AIWithMe\OAuth\RateLimit;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use AIWithMe\Schema;

class TokensTest extends WP_UnitTestCase {

	private const NS       = '/' . Plugin::REST_NS;
	private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
	private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
	private const CIMD_URL = 'https://app.example.org/oauth/client.json';

	private string $client_id;
	private int $editor;
	private int $http_calls = 0;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		$_SERVER['REMOTE_ADDR']    = '203.0.113.7';
		$GLOBALS['wp_rest_server'] = null;
		$this->set_permalink_structure( '/%postname%/' );
		$this->client_id  = $this->register()['client_id'];
		$this->editor     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->http_calls = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new WP_Error( 'http_request_failed', 'no' );
			}
		);
		$this->set_fetcher(
			function () {
				++$this->http_calls;
				return new WP_Error( 'fetch_failed', 'no' );
			}
		);
	}

	public function tear_down(): void {
		$this->set_fetcher( null );
		$GLOBALS['wp_rest_server'] = null;
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	private function set_fetcher( ?Closure $fetch ): void {
		$p = new ReflectionProperty( Cimd::class, 'fetch' );
		$p->setAccessible( true );
		$p->setValue( null, $fetch );
	}

	private function register( array $body = array() ): array {
		return Clients::register(
			$body + array(
				'client_name'   => 'Example App',
				'redirect_uris' => array( self::REDIRECT ),
			)
		);
	}

	private static function challenge(): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' );
	}

	private function post( string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::NS . $route );
		$request->set_body_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/** POST /token: the body, with the status under `_status`. */
	private function token( array $params ): array {
		$response = $this->post( '/token', $params );
		return (array) $response->get_data() + array( '_status' => $response->get_status() );
	}

	private function code( ?string $client_id = null, ?array $approvals = null ): string {
		return AuthCodes::issue( $client_id ?? $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, $approvals ?? Features::approvals( Features::listed() ), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
	}

	private function exchange( ?string $client_id = null, array $more = array() ): array {
		$client_id = $client_id ?? $this->client_id;
		return $this->token(
			$more + array(
				'grant_type'    => 'authorization_code',
				'client_id'     => $client_id,
				'code'          => $this->code( $client_id ),
				'redirect_uri'  => self::REDIRECT,
				'code_verifier' => self::VERIFIER,
			)
		);
	}

	private function refresh( string $refresh_token, ?string $client_id = null, array $more = array() ): array {
		return $this->token(
			$more + array(
				'grant_type'    => 'refresh_token',
				'client_id'     => $client_id ?? $this->client_id,
				'refresh_token' => $refresh_token,
			)
		);
	}

	private function row( string $token ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}aiwm_tokens WHERE token_hash = %s", hash( 'sha256', $token ) ) );
	}

	private function grant_of( array $pair ): int {
		return (int) $this->row( $pair['access_token'] )->grant_id;
	}

	private function live_refresh_count( int $grant ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_tokens WHERE grant_id = %d AND kind = 'refresh' AND revoked = 0 AND used_at IS NULL", $grant ) );
	}

	private function token_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_tokens" );
	}

	private function revoked_at( int $grant ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( "SELECT revoked_at FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) );
	}

	/** Moves a token's used_at $seconds into the past. */
	private function used_ago( string $token, int $seconds ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_tokens", array( 'used_at' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ), array( 'token_hash' => hash( 'sha256', $token ) ) );
	}

	private function confidential(): array {
		return $this->register( array( 'token_endpoint_auth_method' => 'client_secret_post' ) );
	}

	public function test_code_exchange_returns_bearer_pair_and_stores_only_hashes(): void {
		global $wpdb;
		$p = $this->exchange();
		$this->assertSame( 200, $p['_status'] );
		$this->assertSame( 'Bearer', $p['token_type'] );
		$this->assertSame( Tokens::ACCESS_TTL, $p['expires_in'] );
		$this->assertSame( 'site', $p['scope'] );
		foreach ( array( 'access_token', 'refresh_token' ) as $field ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/D', $p[ $field ] );
		}
		$this->assertNotSame( $p['access_token'], $p['refresh_token'] );

		$this->assertSame( 'access', $this->row( $p['access_token'] )->kind );
		$this->assertSame( 'refresh', $this->row( $p['refresh_token'] )->kind );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$dump = wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}aiwm_tokens" ) );
		$this->assertStringNotContainsString( $p['access_token'], $dump );
		$this->assertStringNotContainsString( $p['refresh_token'], $dump );

		$v = Tokens::validate_access( $p['access_token'] );
		$this->assertSame( $this->editor, $v->user_id );
		$this->assertSame( $this->client_id, $v->client_id );
		$this->assertSame( $this->grant_of( $p ), $v->grant_id );
		$this->assertNull( Tokens::validate_access( $p['refresh_token'] ) );

		// The response is never cached: the no-cache filter covers the token route.
		$request  = new WP_REST_Request( 'POST', self::NS . '/token' );
		$response = apply_filters( 'rest_post_dispatch', rest_get_server()->dispatch( $request ), rest_get_server(), $request );
		$this->assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] );

		// A code is used once.
		$code = $this->code();
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $code ) )['_status'] );
		$this->assertSame( 'invalid_grant', $this->token( $this->exchange_params_with_code( $code ) )['error'] );
	}

	private function exchange_params_with_code( string $code ): array {
		return array(
			'grant_type'    => 'authorization_code',
			'client_id'     => $this->client_id,
			'code'          => $code,
			'redirect_uri'  => self::REDIRECT,
			'code_verifier' => self::VERIFIER,
		);
	}

	public function test_a_replayed_code_revokes_the_grant_it_produced(): void {
		$params = $this->exchange_params_with_code( $this->code() );
		$first  = $this->token( $params );
		$this->assertSame( 200, $first['_status'] );
		$other = $this->exchange();

		$this->assertSame( 'invalid_grant', $this->token( $params )['error'] );
		$this->assertNotNull( $this->revoked_at( $this->grant_of( $first ) ) );
		$this->assertNull( Tokens::validate_access( $first['access_token'] ) );
		$this->assertSame( 'invalid_grant', $this->refresh( $first['refresh_token'] )['error'] );
		// The control: a grant from another code is untouched.
		$this->assertNotNull( Tokens::validate_access( $other['access_token'] ) );
	}

	/**
	 * A replay that lands while the first redemption is still creating its grant finds the tombstone, and that grant
	 * ends revoked whichever request finishes first. The replay is run from inside the grant INSERT.
	 */
	public function test_a_replay_racing_the_first_redemption_finds_the_tombstone(): void {
		global $wpdb;
		$params = $this->exchange_params_with_code( $this->code() );
		$replay = null;
		$race   = function ( $query ) use ( &$replay, &$race, $params, $wpdb ) {
			if ( null === $replay && str_starts_with( $query, "INSERT INTO `{$wpdb->prefix}aiwm_grants`" ) ) {
				remove_filter( 'query', $race );
				$replay = $this->token( $params );
			}
			return $query;
		};
		add_filter( 'query', $race );
		$first = $this->token( $params );
		remove_filter( 'query', $race );

		$this->assertNotNull( $replay, 'the replay ran inside the first redemption' );
		$this->assertSame( 'invalid_grant', $replay['error'] );
		$this->assertSame( 'invalid_grant', $first['error'] ?? null, 'the first redemption is refused too' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE revoked_at IS NULL', $wpdb->prefix . 'aiwm_grants' ) ), 'no grant from the replayed code stays live' );

		// The control: the same code with no replay is a plain success.
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $this->code() ) )['_status'] );
	}

	/**
	 * A replay that lands just after the first redemption has consumed the code (before any later query of that
	 * redemption) still finds the tombstone: consuming the code and writing the tombstone are one step.
	 */
	public function test_a_replay_right_after_the_code_is_consumed_finds_the_tombstone(): void {
		global $wpdb;
		$code     = $this->code();
		$params   = $this->exchange_params_with_code( $code );
		$row      = 'aiwm_code_' . hash( 'sha256', $code ) . '_';
		$consumed = false;
		$replay   = null;
		$race     = function ( $query ) use ( &$consumed, &$replay, &$race, $params, $row ) {
			if ( $consumed ) {
				remove_filter( 'query', $race );
				$replay = $this->token( $params );
			} elseif ( str_contains( $query, $row ) && preg_match( '/^\s*(DELETE|UPDATE)\b/i', $query ) ) {
				$consumed = true;
			}
			return $query;
		};
		add_filter( 'query', $race );
		$first = $this->token( $params );
		remove_filter( 'query', $race );

		$this->assertNotNull( $replay, 'the replay ran right after the code was consumed' );
		$this->assertSame( 'invalid_grant', $replay['error'] );
		$this->assertSame( 'invalid_grant', $first['error'] ?? null, 'the first redemption is refused too' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE revoked_at IS NULL', $wpdb->prefix . 'aiwm_grants' ) ) );
	}

	/** A tombstone that cannot be written is a server fault, reported as one, and no grant is created. */
	public function test_a_failed_tombstone_write_is_server_error_and_creates_no_grant(): void {
		global $wpdb;
		$params = $this->exchange_params_with_code( $this->code() );
		$break  = static function ( $query ) {
			// The tombstone's own name, unescaped, appears only where it is written.
			return str_contains( $query, "'aiwm_code_spent_" ) ? 'SELECT * FROM aiwm_no_such_table_x' : $query;
		};
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		$reply = $this->token( $params );
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $break );

		$this->assertSame( 500, $reply['_status'] );
		$this->assertSame( 'server_error', $reply['error'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aiwm_grants' ) ), 'no grant, live or dead' );

		// The control: with the write working, the same kind of request succeeds.
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $this->code() ) )['_status'] );
	}

	/**
	 * The first redemption names its grant on the tombstone between the replay's read of it and the replay's delete.
	 * The replay must revoke that grant, not the stale "no grant yet" it read, and leave none live.
	 */
	public function test_a_replay_revokes_the_grant_named_between_its_read_and_its_delete(): void {
		$code  = $this->code();
		$first = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertIsArray( $first );
		$grant = Tokens::create_grant( $this->client_id, $first['user_id'], $first['abilities'], $first['role'] );

		$named = null;
		$race  = function ( $query ) use ( &$named, &$race, $code, $grant ) {
			if ( null === $named && preg_match( '/^\s*DELETE\b/i', $query ) && str_contains( $query, "'aiwm_code_spent_" ) ) {
				remove_filter( 'query', $race );
				$named = AuthCodes::spent( $code, $grant );
			}
			return $query;
		};
		add_filter( 'query', $race );
		$replay = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		remove_filter( 'query', $race );

		$this->assertTrue( $named, 'the first redemption named its grant inside the replay\'s take' );
		$this->assertWPError( $replay );
		$this->assertNotNull( $this->revoked_at( $grant ), 'the grant named in between is revoked' );

		// The control: with no race, the replay revokes the grant already named.
		$code2  = $this->code();
		$again  = AuthCodes::redeem( $code2, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$grant2 = Tokens::create_grant( $this->client_id, $again['user_id'], $again['abilities'], $again['role'] );
		$this->assertTrue( AuthCodes::spent( $code2, $grant2 ) );
		$this->assertWPError( AuthCodes::redeem( $code2, $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
		$this->assertNotNull( $this->revoked_at( $grant2 ) );
	}

	/**
	 * Rewrites the row for $kind/$secret to {"v":"A"} just before the statement that takes it runs, a value equal to
	 * the {"v":"a"} it was read with under the column's case-insensitive collation but not byte for byte.
	 */
	private function rewrite_before_take( string $kind, string $secret, array &$taking ): void {
		global $wpdb;
		$name    = 'aiwm_' . $kind . '_' . hash( 'sha256', $secret ) . '_';
		$rewrite = function ( $q ) use ( &$rewrite, &$taking, $name, $wpdb ) {
			if ( str_contains( $q, $name ) && preg_match( '/^\s*(DELETE|UPDATE)\b.*option_value/is', $q ) ) {
				remove_filter( 'query', $rewrite );
				$taking[] = $q;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name LIKE %s', $wpdb->options, '{"v":"A"}', $wpdb->esc_like( $name ) . '%' ) );
			}
			return $q;
		};
		add_filter( 'query', $rewrite );
	}

	/** take() and take_into() match the value they read byte for byte, with CAST rather than the deprecated BINARY expr. */
	public function test_one_time_takes_match_the_value_read_byte_for_byte(): void {
		$taking = array();
		OneTime::put( 'code', 'take-me', array( 'v' => 'a' ), 60 );
		$this->rewrite_before_take( 'code', 'take-me', $taking );
		$this->assertSame( array( 'v' => 'A' ), OneTime::take( 'code', 'take-me' ), 'take() re-reads a row rewritten after its read' );

		OneTime::put( 'code', 'into-me', array( 'v' => 'a' ), 60 );
		$this->rewrite_before_take( 'code', 'into-me', $taking );
		$this->assertNull( OneTime::take_into( 'code', 'into-me', 'code_spent', array(), 60 ), 'take_into() does not take a row rewritten after its read' );
		$this->assertSame( array( 'v' => 'A' ), OneTime::take( 'code', 'into-me' ), 'the rewritten row is still there' );

		$this->assertCount( 2, $taking );
		foreach ( $taking as $q ) {
			$this->assertDoesNotMatchRegularExpression( '/\bBINARY\s+option_value\b/i', $q );
			$this->assertStringContainsString( 'CAST(option_value AS BINARY) = CAST(', $q );
		}
	}

	/**
	 * replace() and purge() read the expiry in PHP and match rows by exact name, with no SUBSTRING_INDEX or REGEXP, which
	 * SQLite WordPress lacks (#162). Each query they send is checked for both.
	 */
	public function test_one_time_replace_and_purge_need_no_mysql_only_functions(): void {
		global $wpdb;
		$sent  = array();
		$watch = function ( string $q ) use ( &$sent ): string {
			$sent[] = $q;
			return $q;
		};
		add_filter( 'query', $watch );
		// an expired row of put()'s shape, written straight in: put() itself purges its kind's expired rows first
		$expired = fn( string $kind, string $secret ) => $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Plugin::PREFIX . $kind . '_' . hash( 'sha256', $secret ) . '_' . ( time() - 5 ),
				'option_value' => '{"grant_id":""}',
				'autoload'     => 'off',
			)
		); // phpcs:ignore WordPress.DB
		$row     = fn( string $kind, string $secret ): ?string => $wpdb->get_var( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( Plugin::PREFIX . $kind . '_' . hash( 'sha256', $secret ) . '_' ) . '%' ) ); // phpcs:ignore WordPress.DB

		// replace(): a live row gets the new data and keeps its name (so its expiry); an expired or missing one is false.
		OneTime::put( 'code_spent', 'live', array( 'grant_id' => '' ), 60 );
		$name = $row( 'code_spent', 'live' );
		$this->assertTrue( OneTime::replace( 'code_spent', 'live', array( 'grant_id' => 'g1' ) ) );
		$this->assertSame( array( 'grant_id' => 'g1' ), OneTime::read( 'code_spent', 'live' ) );
		$this->assertSame( $name, $row( 'code_spent', 'live' ), 'the expiry is kept' );
		$expired( 'code_spent', 'old' );
		$this->assertFalse( OneTime::replace( 'code_spent', 'old', array( 'grant_id' => 'g2' ) ), 'an expired row is not replaced' );
		$this->assertFalse( OneTime::replace( 'code_spent', 'never', array( 'grant_id' => 'g3' ) ), 'a missing row is false' );

		// purge(): only this kind's expired rows of exactly put()'s shape; a live row, another kind, and a look-alike stay.
		$expired( 'code_spent', 'old2' );
		$expired( 'code', 'old-other-kind' );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Plugin::PREFIX . 'code_spent_notahash_' . ( time() - 5 ),
				'option_value' => '{}',
				'autoload'     => 'off',
			)
		); // phpcs:ignore WordPress.DB
		$this->assertSame( 2, OneTime::purge( 'code_spent' ), 'the two expired code_spent rows' );
		$this->assertNotNull( $row( 'code_spent', 'live' ) );
		$this->assertNull( $row( 'code_spent', 'old' ) );
		$this->assertNotNull( $row( 'code', 'old-other-kind' ), 'another kind is not purged' );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s', $wpdb->options, '%notahash%' ) ), 'a look-alike name is not purged' ); // phpcs:ignore WordPress.DB

		remove_filter( 'query', $watch );
		foreach ( $sent as $q ) {
			$this->assertDoesNotMatchRegularExpression( '/SUBSTRING_INDEX|\bREGEXP\b/i', $q );
		}
	}

	public function test_create_grant_refuses_a_user_id_below_one(): void {
		$this->assertSame( 0, Tokens::create_grant( $this->client_id, 0, array(), \AIWithMe\OAuth\Ceiling::highest( 0 ) ) );
		$this->assertGreaterThan( 0, Tokens::create_grant( $this->client_id, $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) ) );
	}

	public function test_create_grant_stores_the_outside_mark_once_from_its_filter(): void {
		global $wpdb;
		$outside = static fn( int $id ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT outside FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $id ) );
		$role    = \AIWithMe\OAuth\Ceiling::highest( $this->editor );
		$inside  = Tokens::create_grant( $this->client_id, $this->editor, array(), $role );
		$this->assertSame( 0, $outside( $inside ), 'no filter: inside' );

		$seen = array();
		$mark = static function ( $flag, $user_id, $client_id ) use ( &$seen ) {
			$seen = array( $flag, $user_id, $client_id );
			return true;
		};
		add_filter( 'aiwm_grant_outside', $mark, 10, 3 );
		$marked = Tokens::create_grant( $this->client_id, $this->editor, array(), $role );
		remove_filter( 'aiwm_grant_outside', $mark, 10 );
		$this->assertSame( array( false, $this->editor, $this->client_id ), $seen, 'the filter gets false, the user id and the client id' );
		$this->assertSame( 1, $outside( $marked ) );

		// The mark is stored, not re-read: a later filter changes neither grant.
		add_filter( 'aiwm_grant_outside', '__return_true' );
		$this->assertSame( 0, $outside( $inside ) );
		remove_filter( 'aiwm_grant_outside', '__return_true' );
		$this->assertSame( 1, $outside( $marked ) );
	}

	public function test_public_client_needs_no_secret(): void {
		$this->assertSame( 200, $this->exchange()['_status'] );
	}

	public function test_wrong_secret_is_invalid_client_and_counted_per_client_and_ip(): void {
		$c           = $this->confidential();
		list( $max ) = RateLimit::LIMITS['secret_fail'];
		for ( $i = 0; $i < $max; $i++ ) {
			$p = $this->exchange( $c['client_id'], array( 'client_secret' => 'wrong' ) );
			$this->assertSame( 401, $p['_status'] );
			$this->assertSame( 'invalid_client', $p['error'] );
		}
		$response = $this->post( '/token', $this->exchange_params_with_code( 'x' ) + array( 'client_secret' => 'wrong' ) );
		$this->assertSame( 400, $response->get_status(), 'another client on this address is not limited' );

		$params              = $this->exchange_params_with_code( 'x' );
		$params['client_id'] = $c['client_id'];
		$response            = $this->post( '/token', $params + array( 'client_secret' => 'wrong' ) );
		$this->assertSame( 429, $response->get_status() );
		$this->assertGreaterThan( 0, (int) $response->get_headers()['Retry-After'] );

		// Another address has its own count.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$this->assertSame( 401, $this->exchange( $c['client_id'], array( 'client_secret' => 'wrong' ) )['_status'] );

		// A missing secret is a wrong one.
		$this->assertSame( 'invalid_client', $this->exchange( $c['client_id'] )['error'] );
	}

	public function test_right_secret_works_after_another_client_hit_the_limit_from_same_ip(): void {
		$a           = $this->confidential();
		$b           = $this->confidential();
		list( $max ) = RateLimit::LIMITS['secret_fail'];
		for ( $i = 0; $i <= $max; $i++ ) {
			$this->exchange( $a['client_id'], array( 'client_secret' => 'wrong' ) );
		}
		$this->assertSame( 429, $this->exchange( $a['client_id'], array( 'client_secret' => 'wrong' ) )['_status'] );

		$this->assertSame( 200, $this->exchange( $b['client_id'], array( 'client_secret' => $b['client_secret'] ) )['_status'] );
		// A right secret is never refused, even for the client over its limit.
		$this->assertSame( 200, $this->exchange( $a['client_id'], array( 'client_secret' => $a['client_secret'] ) )['_status'] );
	}

	public function test_unknown_client_is_invalid_client(): void {
		$p = $this->token( array( 'client_id' => 'nobody' ) + $this->exchange_params_with_code( 'x' ) );
		$this->assertSame( 401, $p['_status'] );
		$this->assertSame( 'invalid_client', $p['error'] );
	}

	public function test_refresh_rotates(): void {
		$p1 = $this->exchange();
		$p2 = $this->refresh( $p1['refresh_token'] );
		$this->assertSame( 200, $p2['_status'] );
		$this->assertSame( 'site', $p2['scope'] );
		$this->assertNotSame( $p1['refresh_token'], $p2['refresh_token'] );
		$this->assertSame( (int) $this->row( $p1['refresh_token'] )->id, (int) $this->row( $p2['refresh_token'] )->parent_id );
		$this->assertSame( (int) $this->row( $p1['refresh_token'] )->id, (int) $this->row( $p2['access_token'] )->parent_id );
		$this->assertNotNull( $this->row( $p1['refresh_token'] )->used_at );
		$this->assertNotNull( Tokens::validate_access( $p2['access_token'] ) );
		$this->assertSame( 1, $this->live_refresh_count( $this->grant_of( $p1 ) ) );

		$p3 = $this->refresh( $p2['refresh_token'] );
		$this->assertSame( 200, $p3['_status'] );
		$this->assertSame( 1, $this->live_refresh_count( $this->grant_of( $p1 ) ) );
	}

	public function test_retry_of_previous_refresh_within_grace_reissues_and_kills_lost_pair(): void {
		$p1 = $this->exchange();
		$p2 = $this->refresh( $p1['refresh_token'] );
		$p3 = $this->refresh( $p1['refresh_token'] );
		$this->assertSame( 200, $p3['_status'] );
		$this->assertNull( Tokens::validate_access( $p2['access_token'] ) );
		$this->assertSame( '1', (string) $this->row( $p2['refresh_token'] )->revoked );
		$this->assertSame( (int) $this->row( $p1['refresh_token'] )->id, (int) $this->row( $p3['refresh_token'] )->parent_id );
		$this->assertNull( $this->revoked_at( $this->grant_of( $p1 ) ) );
		$this->assertSame( 200, $this->refresh( $p3['refresh_token'] )['_status'] );
	}

	public function test_refresh_reuse_after_grace_revokes_the_whole_grant(): void {
		$p1 = $this->exchange();
		$p2 = $this->refresh( $p1['refresh_token'] );
		$this->used_ago( $p1['refresh_token'], Tokens::REFRESH_GRACE + 1 );
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertNull( Tokens::validate_access( $p2['access_token'] ) );
		$this->assertNotNull( $this->revoked_at( $this->grant_of( $p1 ) ) );
		$this->assertSame( 'invalid_grant', $this->refresh( $p2['refresh_token'] )['error'] );
	}

	public function test_grace_retry_leaves_exactly_one_live_refresh(): void {
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$p2    = $this->refresh( $p1['refresh_token'] );
		$p3    = $this->refresh( $p1['refresh_token'] );
		$this->assertNull( Tokens::validate_access( $p2['access_token'] ) );
		$this->assertNotNull( Tokens::validate_access( $p3['access_token'] ) );
		$this->assertSame( 1, $this->live_refresh_count( $grant ) );
	}

	/** Makes the next pair insert fail once. */
	private function fail_next_pair_insert(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwm_tokens';
		$once  = true;
		add_filter(
			'query',
			function ( $q ) use ( &$once, $table ) {
				if ( $once && preg_match( '/^\s*INSERT\s+INTO\s+`?' . preg_quote( $table, '/' ) . '`?\s/i', $q ) ) {
					$once = false;
					return 'SELECT * FROM aiwm_no_such_table';
				}
				return $q;
			}
		);
	}

	public function test_a_failed_first_pair_revokes_the_new_grant(): void {
		global $wpdb;
		$this->fail_next_pair_insert();
		$wpdb->suppress_errors( true );
		$reply = $this->exchange();
		$wpdb->suppress_errors( false );

		$this->assertSame( 500, $reply['_status'] );
		$this->assertSame( 'server_error', $reply['error'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grant = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $wpdb->prefix . 'aiwm_grants' ) );
		$this->assertGreaterThan( 0, $grant );
		$this->assertNotNull( $this->revoked_at( $grant ), 'no dead grant is left live on the connections screen' );

		// The control: a working insert leaves the grant live.
		$pair = $this->exchange();
		$this->assertSame( 200, $pair['_status'] );
		$this->assertNull( $this->revoked_at( $this->grant_of( $pair ) ) );
	}

	public function test_a_failed_first_pair_whose_revoke_fails_is_still_server_error_and_logs_one_line(): void {
		global $wpdb;
		$reply = null;
		$lines = self::logged(
			function () use ( &$reply ) {
				$this->fail_next_pair_insert();
				$break = $this->fail_revoke( 'grants' );
				$reply = $this->exchange();
				$this->unbreak( $break );
			}
		);
		$this->assertSame( 500, $reply['_status'] );
		$this->assertSame( 'server_error', $reply['error'] );
		$this->assertCount( 1, preg_grep( '/AI With Me: internal error: a connection whose tokens could not be saved could not be revoked\./', $lines ), implode( "\n", $lines ) );
	}

	public function test_a_failed_pair_insert_after_the_claim_leaves_the_refresh_token_usable(): void {
		global $wpdb;
		$p1 = $this->exchange();
		$this->fail_next_pair_insert();
		$wpdb->suppress_errors( true );
		$failed = $this->refresh( $p1['refresh_token'] );
		$wpdb->suppress_errors( false );
		$this->assertSame( 'server_error', $failed['error'] );
		$this->assertNull( $this->row( $p1['refresh_token'] )->used_at );

		$p2 = $this->refresh( $p1['refresh_token'] );
		$this->assertSame( 200, $p2['_status'] );
		$this->assertSame( 1, $this->live_refresh_count( $this->grant_of( $p1 ) ) );
	}

	public function test_a_failed_pair_insert_on_a_grace_retry_leaves_the_refresh_token_usable(): void {
		global $wpdb;
		$p1 = $this->exchange();
		$this->assertSame( 200, $this->refresh( $p1['refresh_token'] )['_status'] ); // The answer the client lost.
		$this->fail_next_pair_insert();
		$wpdb->suppress_errors( true );
		$failed = $this->refresh( $p1['refresh_token'] );
		$wpdb->suppress_errors( false );
		$this->assertSame( 'server_error', $failed['error'] );

		$p3 = $this->refresh( $p1['refresh_token'] );
		$this->assertSame( 200, $p3['_status'] );
		$this->assertSame( 1, $this->live_refresh_count( $this->grant_of( $p1 ) ) );
		$this->assertNull( $this->revoked_at( $this->grant_of( $p1 ) ) );
	}

	public function test_retry_with_only_an_access_child_gets_no_new_pair(): void {
		global $wpdb;
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$r1    = $this->row( $p1['refresh_token'] );
		$this->used_ago( $p1['refresh_token'], 1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			"{$wpdb->prefix}aiwm_tokens",
			array(
				'grant_id'   => $grant,
				'kind'       => 'access',
				'token_hash' => hash( 'sha256', 'orphan' ),
				'parent_id'  => $r1->id,
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			)
		);
		$before = $this->token_count();

		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertSame( 0, $this->live_refresh_count( $grant ) );
		$this->assertSame( $before, $this->token_count(), 'no new pair' );
		$this->assertNull( $this->revoked_at( $grant ), 'the grant is not revoked' );
	}

	public function test_issue_pair_writes_both_rows_in_one_insert(): void {
		global $wpdb;
		$grant   = Tokens::create_grant( $this->client_id, $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
		$inserts = array();
		$table   = $wpdb->prefix . 'aiwm_tokens';
		add_filter(
			'query',
			function ( $q ) use ( &$inserts, $table ) {
				if ( preg_match( '/^\s*INSERT\s+INTO\s+`?' . preg_quote( $table, '/' ) . '`?\s/i', $q ) ) {
					$inserts[] = $q;
				}
				return $q;
			}
		);
		$pair = Tokens::issue_pair( $grant, null );
		$this->assertCount( 1, $inserts );
		$this->assertSame( 1, substr_count( $inserts[0], "'access'" ) );
		$this->assertSame( 1, substr_count( $inserts[0], "'refresh'" ) );
		$this->assertMatchesRegularExpression( "/VALUES\\s*\\(.*'access'.*\\)\\s*,\\s*\\(.*'refresh'.*\\)\\s*$/is", $inserts[0] );
		$this->assertNotNull( $this->row( $pair['access_token'] ) );
		$this->assertNotNull( $this->row( $pair['refresh_token'] ) );
	}

	public function test_retry_after_child_refresh_was_used_revokes_the_grant(): void {
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$p2    = $this->refresh( $p1['refresh_token'] );
		$p3    = $this->refresh( $p2['refresh_token'] );
		$this->assertSame( 200, $p3['_status'] );
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertSame( 0, $this->live_refresh_count( $grant ) );
		$this->assertNotNull( $this->revoked_at( $grant ) );
		$this->assertNull( Tokens::validate_access( $p3['access_token'] ) );
	}

	public function test_refresh_is_refused_on_a_revoked_grant_whose_tokens_are_not_yet_revoked(): void {
		global $wpdb;
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		// A grant revoked while its tokens are not, as when revoke_grant's token UPDATE fails.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_grants", array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $grant ) );
		$before = $this->token_count();
		$this->assertSame( '0', (string) $this->row( $p1['access_token'] )->revoked );
		$this->assertNull( Tokens::validate_access( $p1['access_token'] ), 'a revoked grant is enough' );

		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertSame( $before, $this->token_count() );
		$this->assertNull( $this->row( $p1['refresh_token'] )->used_at, 'the refresh token was not claimed' );
		$this->assertNull( Tokens::validate_access( $p1['access_token'] ) );
	}

	/** Makes revoke_grant's UPDATE of aiwm_$table ('tokens' or 'grants') fail until unbreak(). */
	private function fail_revoke( string $table ): Closure {
		global $wpdb;
		$start = 'tokens' === $table ? "UPDATE `{$wpdb->prefix}aiwm_tokens` SET revoked = 1 WHERE grant_id" : "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at";
		return $this->break_query( static fn( $q ) => str_starts_with( $q, $start ) );
	}

	/** Makes every query $match accepts fail, after the first $skip of them, until unbreak(). */
	private function break_query( Closure $match, int $skip = 0 ): Closure {
		global $wpdb;
		$break = static function ( $q ) use ( $match, &$skip ) {
			if ( ! $match( $q ) ) {
				return $q;
			}
			return 0 < $skip-- ? $q : 'SELECT * FROM aiwm_no_such_table_x';
		};
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		return $break;
	}

	/** The SELECT that OneTime::find() runs for a row of $kind ('code' also matches 'code_spent'). */
	private static function one_time_read( string $kind ): Closure {
		$like = str_replace( '_', '\\\\_', 'aiwm_' . $kind . '_' ); // esc_like()'s backslash, escaped again by prepare().
		return static fn( $q ) => str_starts_with( $q, 'SELECT option_name, option_value FROM' ) && str_contains( $q, $like );
	}

	/** The SELECT that Tokens::refresh_row() runs. */
	private static function token_read(): Closure {
		return static fn( $q ) => str_starts_with( $q, 'SELECT t.id, t.grant_id, t.kind, t.used_at' );
	}

	private function unbreak( Closure $break ): void {
		global $wpdb;
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );
	}

	/** Either statement failing is reported, and the one that ran still leaves no token that works. */
	public function test_revoke_grant_fails_closed_when_either_statement_fails(): void {
		foreach ( array( 'tokens', 'grants' ) as $table ) {
			$p     = $this->exchange();
			$break = $this->fail_revoke( $table );
			$ok    = Tokens::revoke_grant( $this->grant_of( $p ) );
			$this->unbreak( $break );
			$this->assertFalse( $ok, "a failed $table UPDATE is reported" );
			$this->assertNull( Tokens::validate_access( $p['access_token'] ), "no live access token after a failed $table UPDATE" );
			$this->assertSame( 'invalid_grant', $this->refresh( $p['refresh_token'] )['error'] );
		}

		// The control: with no fault both statements land, and revoking again is not a fault.
		$p     = $this->exchange();
		$grant = $this->grant_of( $p );
		$this->assertTrue( Tokens::revoke_grant( $grant ) );
		$this->assertNotNull( $this->revoked_at( $grant ) );
		$this->assertSame( '1', (string) $this->row( $p['access_token'] )->revoked );
		$this->assertSame( '1', (string) $this->row( $p['refresh_token'] )->revoked );
		$this->assertTrue( Tokens::revoke_grant( $grant ) );
	}

	/** When the grant's UPDATE runs, its tokens are already revoked, so a revoke cut short never leaves live tokens. */
	public function test_revoke_grant_revokes_the_tokens_before_the_grant(): void {
		global $wpdb;
		$p     = $this->exchange();
		$grant = $this->grant_of( $p );
		$live  = null;
		$watch = function ( $q ) use ( &$live, $wpdb, $grant ) {
			if ( null === $live && str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at" ) ) {
				$live = -1;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$live = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE grant_id = %d AND revoked = 0', $wpdb->prefix . 'aiwm_tokens', $grant ) );
			}
			return $q;
		};
		add_filter( 'query', $watch );
		$this->assertTrue( Tokens::revoke_grant( $grant ) );
		remove_filter( 'query', $watch );
		$this->assertSame( 0, $live, 'no live token when the grant UPDATE ran' );
	}

	public function test_a_replay_whose_revoke_fails_is_server_error_and_leaves_no_live_token(): void {
		foreach ( array( 'tokens', 'grants' ) as $table ) {
			$params = $this->exchange_params_with_code( $this->code() );
			$first  = $this->token( $params );
			$this->assertSame( 200, $first['_status'] );
			$break  = $this->fail_revoke( $table );
			$replay = $this->token( $params );
			$this->unbreak( $break );
			$this->assertSame( 500, $replay['_status'], "a failed $table UPDATE is a server fault" );
			$this->assertSame( 'server_error', $replay['error'] );
			$this->assertNull( Tokens::validate_access( $first['access_token'] ) );
		}
	}

	public function test_spent_whose_revoke_fails_is_server_error_and_leaves_no_live_token(): void {
		foreach ( array( 'tokens', 'grants' ) as $table ) {
			$code  = $this->code();
			$c     = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
			$grant = Tokens::create_grant( $this->client_id, $c['user_id'], $c['abilities'], $c['role'] );
			$pair  = Tokens::issue_pair( $grant, null );
			$this->assertNotNull( OneTime::take( 'code_spent', $code ), 'a replay took the tombstone' );
			$break = $this->fail_revoke( $table );
			$spent = AuthCodes::spent( $code, $grant );
			$this->unbreak( $break );
			$this->assertWPError( $spent );
			$this->assertSame( 'server_error', $spent->get_error_code(), "a failed $table UPDATE is a server fault" );
			$this->assertSame( 500, $spent->get_error_data()['status'] );
			$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );
		}

		// The control: with no fault, a taken tombstone is still plain invalid_grant.
		$code  = $this->code();
		$c     = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$grant = Tokens::create_grant( $this->client_id, $c['user_id'], $c['abilities'], $c['role'] );
		OneTime::take( 'code_spent', $code );
		$this->assertSame( 'invalid_grant', AuthCodes::spent( $code, $grant )->get_error_code() );
		$this->assertNotNull( $this->revoked_at( $grant ) );
	}

	public function test_refresh_reuse_whose_revoke_fails_is_server_error_and_leaves_no_live_token(): void {
		foreach ( array( 'tokens', 'grants' ) as $table ) {
			$p1 = $this->exchange();
			$p2 = $this->refresh( $p1['refresh_token'] );
			$this->used_ago( $p1['refresh_token'], Tokens::REFRESH_GRACE + 1 );
			$break = $this->fail_revoke( $table );
			$reuse = $this->refresh( $p1['refresh_token'] );
			$this->unbreak( $break );
			$this->assertSame( 500, $reuse['_status'], "a failed $table UPDATE is a server fault" );
			$this->assertSame( 'server_error', $reuse['error'] );
			$this->assertNull( Tokens::validate_access( $p2['access_token'] ) );
		}
	}

	public function test_revoking_a_refresh_token_whose_grant_revoke_fails_is_server_error(): void {
		foreach ( array( 'tokens', 'grants' ) as $table ) {
			$p        = $this->exchange();
			$break    = $this->fail_revoke( $table );
			$response = $this->post(
				'/revoke',
				array(
					'client_id' => $this->client_id,
					'token'     => $p['refresh_token'],
				)
			);
			$this->unbreak( $break );
			$this->assertSame( 500, $response->get_status(), "a failed $table UPDATE is a server fault" );
			$this->assertSame( 'server_error', $response->get_data()['error'] );
			$this->assertNull( Tokens::validate_access( $p['access_token'] ) );
		}
	}

	/** A replay whose revoke fails keeps the tombstone, so the next replay can still revoke the grant it names. */
	public function test_a_replay_whose_revoke_fails_keeps_the_tombstone(): void {
		$params = $this->exchange_params_with_code( $this->code() );
		$first  = $this->token( $params );
		$grant  = $this->grant_of( $first );
		$break  = $this->fail_revoke( 'grants' );
		$this->assertSame( 500, $this->token( $params )['_status'] );
		$this->unbreak( $break );
		$this->assertSame( array( 'grant_id' => $grant ), OneTime::read( 'code_spent', $params['code'] ), 'the tombstone still names the grant' );

		// The next replay, with no fault, revokes it and uses the tombstone up.
		$this->assertSame( 'invalid_grant', $this->token( $params )['error'] );
		$this->assertNotNull( $this->revoked_at( $grant ) );
		$this->assertNull( OneTime::read( 'code_spent', $params['code'] ) );
	}

	/** A fault reading the tombstone is a server error, never "no tombstone". */
	public function test_a_replay_that_cannot_read_the_tombstone_is_server_error(): void {
		$params = $this->exchange_params_with_code( $this->code() );
		$first  = $this->token( $params );
		$break  = $this->break_query( self::one_time_read( 'code_spent' ) );
		$replay = $this->token( $params );
		$this->unbreak( $break );
		$this->assertSame( 500, $replay['_status'] );
		$this->assertSame( 'server_error', $replay['error'] );

		// The control: the same replay with the read working revokes; a code with no tombstone is invalid_grant.
		$this->assertSame( 'invalid_grant', $this->token( $params )['error'] );
		$this->assertNull( Tokens::validate_access( $first['access_token'] ) );
		$this->assertSame( 'invalid_grant', $this->token( $this->exchange_params_with_code( 'never-issued' ) )['error'] );
	}

	/** A replay whose tombstone delete fails, at its read or its DELETE, is a 500 after the revoke, and keeps the tombstone. */
	public function test_a_replay_whose_tombstone_drop_fails_is_server_error_and_still_revokes(): void {
		global $wpdb;
		$faults = array(
			// read() is the first SELECT of the tombstone, drop() the second.
			'read'   => array( self::one_time_read( 'code_spent' ), 1 ),
			'delete' => array( static fn( $q ) => str_starts_with( $q, "DELETE FROM `{$wpdb->options}` WHERE option_name = 'aiwm_code_spent_" ), 0 ),
		);
		foreach ( $faults as $where => list( $match, $skip ) ) {
			$params = $this->exchange_params_with_code( $this->code() );
			$first  = $this->token( $params );
			$grant  = $this->grant_of( $first );
			$break  = $this->break_query( $match, $skip );
			$replay = $this->token( $params );
			$this->unbreak( $break );
			$this->assertSame( 500, $replay['_status'], "a failed drop $where" );
			$this->assertSame( 'server_error', $replay['error'] );
			$this->assertNotNull( $this->revoked_at( $grant ), "revoked despite a failed drop $where" );
			$this->assertNull( Tokens::validate_access( $first['access_token'] ) );
			$this->assertSame( array( 'grant_id' => $grant ), OneTime::read( 'code_spent', $params['code'] ), 'the tombstone stays' );

			// The control: the next replay with no fault uses the tombstone up.
			$this->assertSame( 'invalid_grant', $this->token( $params )['error'] );
			$this->assertNull( OneTime::read( 'code_spent', $params['code'] ) );
		}
	}

	/** An expired code is null from take_into() and invalid_grant from redeem(), never the raw row. */
	public function test_an_expired_code_is_null_not_its_row(): void {
		OneTime::put( 'code', 'expired-into', array( 'v' => 1 ), -1 );
		$this->assertNull( OneTime::take_into( 'code', 'expired-into', 'code_spent', array(), 60 ) );
		OneTime::put( 'code', 'expired-take', array( 'v' => 1 ), -1 );
		$this->assertNull( OneTime::take( 'code', 'expired-take' ) );
		OneTime::put( 'code', 'expired-read', array( 'v' => 1 ), -1 );
		$this->assertNull( OneTime::read( 'code', 'expired-read' ) );

		$code = 'expired-code';
		OneTime::put(
			'code',
			$code,
			array(
				'client_id'    => $this->client_id,
				'redirect_uri' => self::REDIRECT,
				'challenge'    => self::challenge(),
				'scope'        => 'site',
				'resource'     => Metadata::resource_url(),
				'user_id'      => $this->editor,
				'abilities'    => array(),
			),
			-1
		);
		$this->assertSame( 'invalid_grant', AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null )->get_error_code() );

		// The control: the same code while live redeems.
		$this->assertIsArray( AuthCodes::redeem( $this->code(), $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
	}

	/** take() and take_into() report a failed read or delete as a WP_Error and keep the row. */
	public function test_one_time_faults_are_errors_not_missing_rows(): void {
		OneTime::put( 'code', 'faulty', array( 'v' => 1 ), 60 );
		$break = $this->break_query( self::one_time_read( 'code' ) );
		$this->assertWPError( OneTime::take( 'code', 'faulty' ), 'a failed read' );
		$this->assertWPError( OneTime::take_into( 'code', 'faulty', 'code_spent', array(), 60 ), 'a failed read' );
		$this->assertWPError( OneTime::read( 'code', 'faulty' ), 'a failed read' );
		$this->unbreak( $break );

		$break = $this->break_query( static fn( $q ) => str_starts_with( $q, 'DELETE FROM' ) && str_contains( $q, "'aiwm_code_" ) );
		$this->assertWPError( OneTime::take( 'code', 'faulty' ), 'a failed delete' );
		$this->unbreak( $break );

		// The control: the row survived both faults, and a missing row is still null.
		$this->assertSame( array( 'v' => 1 ), OneTime::take( 'code', 'faulty' ) );
		$this->assertNull( OneTime::take( 'code', 'faulty' ) );
		$this->assertNull( OneTime::read( 'code', 'faulty' ) );
	}

	/** A fault reading the token row on /revoke is a 500, not the 200 of an unknown token. */
	public function test_revoke_that_cannot_read_the_token_is_server_error(): void {
		$p = $this->exchange();
		foreach ( array( 'access_token', 'refresh_token' ) as $which ) {
			$break    = $this->break_query( self::token_read() );
			$response = $this->post(
				'/revoke',
				array(
					'client_id' => $this->client_id,
					'token'     => $p[ $which ],
				)
			);
			$this->unbreak( $break );
			$this->assertSame( 500, $response->get_status(), $which );
			$this->assertSame( 'server_error', $response->get_data()['error'] );
		}

		// The control: an unknown token is still 200, and the retry revokes.
		$this->assertSame(
			200,
			$this->post(
				'/revoke',
				array(
					'client_id' => $this->client_id,
					'token'     => 'unknown',
				)
			)->get_status()
		);
		$this->assertSame(
			200,
			$this->post(
				'/revoke',
				array(
					'client_id' => $this->client_id,
					'token'     => $p['refresh_token'],
				)
			)->get_status()
		);
		$this->assertNull( Tokens::validate_access( $p['access_token'] ) );
	}

	/** Reuse whose second read of the row fails is a 500, not an invalid_grant that skips revoking the grant. */
	public function test_refresh_reuse_that_cannot_reread_the_token_is_server_error(): void {
		$p1 = $this->exchange();
		$p2 = $this->refresh( $p1['refresh_token'] );
		$this->used_ago( $p1['refresh_token'], Tokens::REFRESH_GRACE + 1 );
		$break = $this->break_query( self::token_read(), 1 );
		$reuse = $this->refresh( $p1['refresh_token'] );
		$this->unbreak( $break );
		$this->assertSame( 500, $reuse['_status'] );
		$this->assertSame( 'server_error', $reuse['error'] );

		// The control: the same reuse with the read working revokes the grant.
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertNull( Tokens::validate_access( $p2['access_token'] ) );
	}

	/** A failed UPDATE revoking one access token is a 500. */
	public function test_revoking_an_access_token_whose_update_fails_is_server_error(): void {
		global $wpdb;
		$p        = $this->exchange();
		$break    = $this->break_query( static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_tokens` SET revoked = 1 WHERE id" ) );
		$response = $this->post(
			'/revoke',
			array(
				'client_id' => $this->client_id,
				'token'     => $p['access_token'],
			)
		);
		$this->unbreak( $break );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'server_error', $response->get_data()['error'] );
	}

	/** Runs $fn with error_log pointed at a fresh file; returns the lines written. */
	private static function logged( Closure $fn ): array {
		$file   = wp_tempnam( 'aiwm-log' );
		$before = ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet
		try {
			$fn();
		} finally {
			ini_set( 'error_log', (string) $before ); // phpcs:ignore WordPress.PHP.IniSet
		}
		$lines = array_filter( explode( "\n", (string) file_get_contents( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $file );
		return array_values( $lines );
	}

	/** revoke_user revokes tokens first, reports a failed statement, and on deleted_user logs one fixed line. */
	public function test_revoke_user_fails_closed_and_logs_one_line_on_user_delete(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$starts = array(
			'tokens' => "UPDATE `{$wpdb->prefix}aiwm_tokens` t JOIN",
			'grants' => "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at",
		);
		foreach ( $starts as $table => $start ) {
			$user  = self::factory()->user->create(
				array(
					'role'       => 'editor',
					'user_email' => "gone-$table@example.org",
				)
			);
			$pair  = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $user, array(), \AIWithMe\OAuth\Ceiling::highest( $user ) ), null );
			$break = $this->break_query( static fn( $q ) => str_starts_with( $q, $start ) );
			$again = null;
			$lines = self::logged(
				static function () use ( $user, &$again ) {
					wp_delete_user( $user ); // Non-fatal on the hook.
					$again = Tokens::revoke_user( $user );
				}
			);
			$this->unbreak( $break );
			$this->assertWPError( $again, "a failed $table UPDATE is reported" );
			$this->assertNull( Tokens::validate_access( $pair['access_token'] ), "no live token after a failed $table UPDATE" );
			$line = 'AI With Me: internal error: a deleted user\'s connections could not all be revoked.';
			// Exact after the timestamp, so no user data; the raw lines' date and time could contain any user id.
			$this->assertSame( array( $line, $line ), array_map( static fn( $l ) => preg_replace( '/^\[[^\]]*\] /', '', $l ), $lines ), 'one fixed line per failure' );
		}

		// Tokens before grants: when the grants UPDATE runs, the user has no live token.
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$pair  = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $user, array(), \AIWithMe\OAuth\Ceiling::highest( $user ) ), null );
		$live  = null;
		$watch = function ( $q ) use ( &$live, $wpdb, $user, $starts ) {
			if ( null === $live && str_starts_with( $q, $starts['grants'] ) ) {
				$live = -1;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$live = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i t JOIN %i g ON g.id = t.grant_id WHERE g.user_id = %d AND t.revoked = 0', $wpdb->prefix . 'aiwm_tokens', $wpdb->prefix . 'aiwm_grants', $user ) );
			}
			return $q;
		};
		add_filter( 'query', $watch );
		$this->assertSame( 1, Tokens::revoke_user( $user ) );
		remove_filter( 'query', $watch );
		$this->assertSame( 0, $live );
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );
	}

	/** A failed claim UPDATE is a 500 that revokes nothing, not reuse. */
	public function test_a_refresh_whose_claim_fails_is_server_error_and_revokes_nothing(): void {
		global $wpdb;
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$break = $this->break_query( static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_tokens` t JOIN `{$wpdb->prefix}aiwm_grants` g ON g.id = t.grant_id SET t.used_at" ) );
		$reply = $this->refresh( $p1['refresh_token'] );
		$this->unbreak( $break );
		$this->assertSame( 500, $reply['_status'] );
		$this->assertSame( 'server_error', $reply['error'] );
		$this->assertNull( $this->revoked_at( $grant ), 'the grant is still live' );
		$this->assertNotNull( Tokens::validate_access( $p1['access_token'] ) );

		// The control: the same refresh token, retried with no fault, works.
		$this->assertSame( 200, $this->refresh( $p1['refresh_token'] )['_status'] );
	}

	/** A fault counting whether the client moved on is a 500, not a quiet invalid_grant that skips the revoke. */
	public function test_a_retry_that_cannot_count_the_used_child_is_server_error(): void {
		global $wpdb;
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$p2    = $this->refresh( $p1['refresh_token'] );
		$p3    = $this->refresh( $p2['refresh_token'] ); // The client moved on: a retry of $p1 is reuse.
		$break = $this->break_query( static fn( $q ) => str_starts_with( $q, "SELECT COUNT(*) FROM `{$wpdb->prefix}aiwm_tokens` WHERE parent_id" ) );
		$reuse = $this->refresh( $p1['refresh_token'] );
		$this->unbreak( $break );
		$this->assertSame( 500, $reuse['_status'] );
		$this->assertSame( 'server_error', $reuse['error'] );

		// The control: the same reuse with the count working revokes the grant.
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertNotNull( $this->revoked_at( $grant ) );
		$this->assertNull( Tokens::validate_access( $p3['access_token'] ) );
	}

	/** A fault revoking the lost pair's refresh token on a grace retry is a 500, and the retry after it still works. */
	public function test_a_retry_whose_child_refresh_revoke_fails_is_server_error(): void {
		global $wpdb;
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$this->refresh( $p1['refresh_token'] ); // The answer the client lost.
		$break = $this->break_query( static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_tokens` SET revoked = 1 WHERE parent_id" ) && str_contains( $q, "kind = 'refresh'" ) );
		$retry = $this->refresh( $p1['refresh_token'] );
		$this->unbreak( $break );
		$this->assertSame( 500, $retry['_status'] );
		$this->assertSame( 'server_error', $retry['error'] );

		// The control: the retry with the UPDATE working issues, leaving one live refresh.
		$this->assertSame( 200, $this->refresh( $p1['refresh_token'] )['_status'] );
		$this->assertSame( 1, $this->live_refresh_count( $grant ) );
	}

	/** A fault revoking the old access tokens is a 500 with no new pair, on a claim and on a grace retry alike. */
	public function test_a_refresh_whose_access_revoke_fails_is_server_error_and_issues_nothing(): void {
		global $wpdb;
		$match = static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_tokens` SET revoked = 1 WHERE parent_id" ) && str_contains( $q, "kind = 'access'" );
		foreach ( array( 'claim', 'grace retry' ) as $path ) {
			$p1    = $this->exchange();
			$grant = $this->grant_of( $p1 );
			$lost  = 'claim' === $path ? null : $this->refresh( $p1['refresh_token'] );
			$break = $this->break_query( $match );
			$count = $this->token_count();
			$reply = $this->refresh( $p1['refresh_token'] );
			$this->unbreak( $break );
			$this->assertSame( 500, $reply['_status'], $path );
			$this->assertSame( 'server_error', $reply['error'], $path );
			$this->assertSame( $count, $this->token_count(), "no new pair on a $path" );
			$this->assertNull( $this->row( $p1['refresh_token'] )->used_at, "the claim is released on a $path" );

			// The control: the retry with the UPDATE working issues, and the old access token is dead.
			$again = $this->refresh( $p1['refresh_token'] );
			$this->assertSame( 200, $again['_status'], $path );
			$this->assertSame( 1, $this->live_refresh_count( $grant ), $path );
			if ( null !== $lost ) {
				$this->assertNull( Tokens::validate_access( $lost['access_token'] ), $path );
			}
		}
	}

	/** replace() tells a fault from a missing row, and spent() answers a fault with a 500 while still revoking. */
	public function test_a_failed_tombstone_rename_is_server_error_and_still_revokes(): void {
		global $wpdb;
		// replace()'s write: $wpdb->update by exact name (#162), which quotes the column as `option_value`
		$rename = static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->options}` SET `option_value`" );
		$code   = $this->code();
		$c      = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$grant  = Tokens::create_grant( $this->client_id, $c['user_id'], $c['abilities'], $c['role'] );
		$break  = $this->break_query( $rename );
		$this->assertWPError( OneTime::replace( 'code_spent', $code, array( 'grant_id' => $grant ) ) );
		$spent = AuthCodes::spent( $code, $grant );
		$this->unbreak( $break );
		$this->assertWPError( $spent );
		$this->assertSame( 'server_error', $spent->get_error_code() );
		$this->assertSame( 500, $spent->get_error_data()['status'] );
		$this->assertNotNull( $this->revoked_at( $grant ), 'the grant is revoked all the same' );

		// Through the token endpoint: a 500, and no grant left live.
		$break = $this->break_query( $rename );
		$reply = $this->token( $this->exchange_params_with_code( $this->code() ) );
		$this->unbreak( $break );
		$this->assertSame( 500, $reply['_status'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE revoked_at IS NULL', $wpdb->prefix . 'aiwm_grants' ) ) );

		// The control: no row matched is false, not a fault, and spent() then refuses with invalid_grant.
		$this->assertFalse( OneTime::replace( 'code_spent', 'no-such-code', array( 'grant_id' => 1 ) ) );
		$this->assertSame( 200, $this->exchange()['_status'] );
	}

	public function test_refresh_works_with_site_wide_cimd_limit_exhausted(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			Clients::table(),
			array(
				'client_id'     => self::CIMD_URL,
				'client_name'   => 'Example App',
				'redirect_uris' => (string) wp_json_encode( array( self::REDIRECT ) ),
				'auth_method'   => 'none',
				'source'        => 'cimd',
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		list( $max, $window ) = RateLimit::LIMITS['cimd_fetch_site'];
		for ( $i = 0; $i < $max; $i++ ) {
			RateLimit::record( 'cimd_fetch_site', 'site', $window );
		}

		$p1 = $this->exchange( self::CIMD_URL );
		$this->assertSame( 200, $p1['_status'] );
		$p2 = $this->refresh( $p1['refresh_token'], self::CIMD_URL );
		$this->assertSame( 200, $p2['_status'] );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_expired_refresh_token_is_invalid_grant(): void {
		global $wpdb;
		$p1 = $this->exchange();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_tokens", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'token_hash' => hash( 'sha256', $p1['refresh_token'] ) ) );
		$p = $this->refresh( $p1['refresh_token'] );
		$this->assertSame( 400, $p['_status'] );
		$this->assertSame( 'invalid_grant', $p['error'] );
	}

	public function test_refresh_token_from_another_client_is_refused(): void {
		$p1    = $this->exchange();
		$other = $this->register()['client_id'];
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'], $other )['error'] );
		// Neither used up nor fatal to the owner's grant.
		$this->assertNull( $this->row( $p1['refresh_token'] )->used_at );
		$this->assertSame( 200, $this->refresh( $p1['refresh_token'] )['_status'] );
	}

	public function test_access_token_is_not_accepted_as_refresh(): void {
		$p1 = $this->exchange();
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['access_token'] )['error'] );
		$this->assertSame( 'invalid_grant', $this->refresh( 'unknown' )['error'] );
	}

	public function test_unsupported_grant_type(): void {
		$p = $this->token(
			array(
				'grant_type' => 'client_credentials',
				'client_id'  => $this->client_id,
			)
		);
		$this->assertSame( 400, $p['_status'] );
		$this->assertSame( 'unsupported_grant_type', $p['error'] );
	}

	public function test_array_param_is_invalid_request(): void {
		$p = $this->token( array( 'code' => array( 'x' ) ) + $this->exchange_params_with_code( 'x' ) );
		$this->assertSame( 400, $p['_status'] );
		$this->assertSame( 'invalid_request', $p['error'] );
		$this->assertSame( 'invalid_request', $this->token( array( 'client_id' => $this->client_id ) )['error'], 'no grant_type' );
	}

	public function test_resource_must_name_this_server(): void {
		$ok = $this->exchange( null, array( 'resource' => trailingslashit( Metadata::resource_url() ) ) );
		$this->assertSame( 200, $ok['_status'] );
		$this->assertSame( 200, $this->refresh( $ok['refresh_token'], null, array( 'resource' => Metadata::resource_url() ) )['_status'] );

		// Refused before the code is redeemed, so the same code still works without the bad resource.
		$code = $this->code();
		$p    = $this->token( $this->exchange_params_with_code( $code ) + array( 'resource' => 'https://elsewhere.example/mcp' ) );
		$this->assertSame( 400, $p['_status'] );
		$this->assertSame( 'invalid_target', $p['error'] );
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $code ) )['_status'] );
	}

	public function test_a_code_issued_for_another_resource_is_invalid_grant(): void {
		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', 'https://other.example.org/mcp', $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
		$this->assertSame( 'invalid_grant', $this->token( $this->exchange_params_with_code( $code ) )['error'] );
	}

	public function test_grant_stores_the_approved_entries_and_serves_them_through_features(): void {
		global $wpdb;
		$approved = Features::approvals( Features::listed() );
		$p        = $this->token( $this->exchange_params_with_code( $this->code( null, $approved ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT abilities FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $this->grant_of( $p ) ) );
		$this->assertSame( $approved, json_decode( $stored, true ) );
		// The code's May do (administrator) may publish. The gate starts closed (#288), yet the publish tools are served
		// from the start and refused at call time (#352), so opening the gate leaves the list as it was.
		$all = array_column( $approved, 'name' );
		$this->assertEqualSets( $all, Tokens::validate_access( $p['access_token'] )->abilities );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT publish_on FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $this->grant_of( $p ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $this->grant_of( $p ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertEqualSets( $all, Tokens::validate_access( $p['access_token'] )->abilities );
	}

	public function test_a_provider_change_or_a_destructive_flip_serves_nothing_from_the_stored_grant(): void {
		$approved = Features::approvals( Features::listed() );
		$update   = array_values( array_filter( $approved, static fn( $e ) => 'ai-with-me/update-post' === $e['name'] ) )[0];
		$this->assertTrue( $update['destructive'] );

		$moved = array( array( 'provider' => 'other/other.php' ) + $update );
		$flip  = array( array( 'destructive' => false ) + $update );
		foreach ( array(
			'provider'    => $moved,
			'destructive' => $flip,
		) as $why => $entries ) {
			$pair = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $this->editor, $entries, \AIWithMe\OAuth\Ceiling::highest( $this->editor ) ), null );
			$this->assertSame( array(), Tokens::validate_access( $pair['access_token'] )->abilities, $why );
		}
		// The control: the entry as approved now is served.
		$pair = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $this->editor, array( $update ), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) ), null );
		$this->assertSame( array( 'ai-with-me/update-post' ), Tokens::validate_access( $pair['access_token'] )->abilities );
	}

	public function test_prune_between_consent_and_token_exchange_does_not_drop_a_cimd_client(): void {
		global $wpdb;
		$client = array(
			'client_id'     => self::CIMD_URL,
			'client_name'   => 'Example App',
			'redirect_uris' => array( self::REDIRECT ),
			'auth_method'   => 'none',
			'secret_hash'   => null,
			'source'        => 'cimd',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			Clients::table(),
			array(
				'client_id'     => self::CIMD_URL,
				'client_name'   => 'Example App',
				'redirect_uris' => (string) wp_json_encode( array( self::REDIRECT ) ),
				'auth_method'   => 'none',
				'source'        => 'cimd',
				'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
			)
		);
		set_transient( 'aiwm_cimd_' . md5( self::CIMD_URL ), array( 'client' => $client ), HOUR_IN_SECONDS );

		// The authorize step's lookup by the signed-in user, served from the cache, then the code, then the daily prune.
		wp_set_current_user( $this->editor );
		$this->assertIsArray( Clients::find( self::CIMD_URL, true ) );
		$code = $this->code( self::CIMD_URL );
		Clients::prune();

		$params              = $this->exchange_params_with_code( $code );
		$params['client_id'] = self::CIMD_URL;
		$this->assertSame( 200, $this->token( $params )['_status'] );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_revoke_unknown_token_is_200(): void {
		$response = $this->post(
			'/revoke',
			array(
				'client_id' => $this->client_id,
				'token'     => 'unknown',
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}

	public function test_revoking_an_access_token_kills_it_and_a_refresh_token_kills_the_grant(): void {
		$p1 = $this->exchange();
		$this->post(
			'/revoke',
			array(
				'client_id' => $this->client_id,
				'token'     => $p1['access_token'],
			)
		);
		$this->assertNull( Tokens::validate_access( $p1['access_token'] ) );
		$p2 = $this->refresh( $p1['refresh_token'] );
		$this->assertSame( 200, $p2['_status'] );

		// Another client cannot revoke it.
		Tokens::revoke_token( $p2['refresh_token'], $this->register()['client_id'] );
		$this->assertNotNull( Tokens::validate_access( $p2['access_token'] ) );

		$response = $this->post(
			'/revoke',
			array(
				'client_id' => $this->client_id,
				'token'     => $p2['refresh_token'],
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( Tokens::validate_access( $p2['access_token'] ) );
		$this->assertNotNull( $this->revoked_at( $this->grant_of( $p1 ) ) );
	}

	public function test_daily_cron_heals_itself_on_init_once(): void {
		wp_clear_scheduled_hook( 'aiwm_daily' );
		$this->assertFalse( wp_next_scheduled( 'aiwm_daily' ) );
		$this->assertNotFalse( has_action( 'init', array( Plugin::class, 'schedule' ) ) );

		$calls = 0;
		add_filter(
			'schedule_event',
			static function ( $event ) use ( &$calls ) {
				$calls += 'aiwm_daily' === ( $event->hook ?? null ) ? 1 : 0;
				return $event;
			}
		);
		do_action( 'init' );
		$this->assertNotFalse( wp_next_scheduled( 'aiwm_daily' ) );
		do_action( 'init' );
		$this->assertSame( 1, $calls, 'scheduled once, not again while it exists' );
		$events = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$events += count( $hooks['aiwm_daily'] ?? array() );
		}
		$this->assertSame( 1, $events );
	}

	public function test_revoke_with_a_wrong_secret_is_invalid_client_and_counted(): void {
		$c           = $this->confidential();
		$p           = $this->exchange( $c['client_id'], array( 'client_secret' => $c['client_secret'] ) );
		list( $max ) = RateLimit::LIMITS['secret_fail'];
		$revoke      = fn( string $secret ) => $this->post(
			'/revoke',
			array(
				'client_id'     => $c['client_id'],
				'client_secret' => $secret,
				'token'         => $p['access_token'],
			)
		);
		for ( $i = 0; $i < $max; $i++ ) {
			$response = $revoke( 'wrong' );
			$this->assertSame( 401, $response->get_status() );
			$this->assertSame( 'invalid_client', $response->get_data()['error'] );
		}
		$this->assertSame( 429, $revoke( 'wrong' )->get_status(), 'counted toward secret_fail' );
		$this->assertNotNull( Tokens::validate_access( $p['access_token'] ), 'nothing was revoked' );

		// The control: the right secret revokes, even over the limit.
		$this->assertSame( 200, $revoke( $c['client_secret'] )->get_status() );
		$this->assertNull( Tokens::validate_access( $p['access_token'] ) );
	}

	public function test_revoke_without_a_token_is_invalid_request(): void {
		$response = $this->post( '/revoke', array( 'client_id' => $this->client_id ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_request', $response->get_data()['error'] );
	}

	public function test_deleting_user_revokes_their_grants(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$p1    = $this->exchange();
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$keep  = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $other, array(), \AIWithMe\OAuth\Ceiling::highest( $other ) ), null );

		wp_delete_user( $this->editor );
		$this->assertNull( Tokens::validate_access( $p1['access_token'] ) );
		$this->assertSame( 'invalid_grant', $this->refresh( $p1['refresh_token'] )['error'] );
		$this->assertNotNull( Tokens::validate_access( $keep['access_token'] ) );
		$this->assertSame( 0, Tokens::revoke_user( $this->editor ), 'already revoked' );
		$this->assertSame( 1, Tokens::revoke_user( $other ) );
	}

	public function test_validate_access_refuses_expired_and_stamps_last_used_once_a_minute(): void {
		global $wpdb;
		$p1    = $this->exchange();
		$grant = $this->grant_of( $p1 );
		$this->assertNotNull( Tokens::validate_access( $p1['access_token'], false ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT last_used FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) ), 'a lookup without stamping writes nothing' );
		$this->assertNotNull( Tokens::validate_access( $p1['access_token'] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$first = $wpdb->get_var( $wpdb->prepare( "SELECT last_used FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) );
		$this->assertNotNull( $first );
		$old = gmdate( 'Y-m-d H:i:s', time() - 30 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_grants", array( 'last_used' => $old ), array( 'id' => $grant ) );
		Tokens::validate_access( $p1['access_token'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( $old, $wpdb->get_var( $wpdb->prepare( "SELECT last_used FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_tokens", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'token_hash' => hash( 'sha256', $p1['access_token'] ) ) );
		$this->assertNull( Tokens::validate_access( $p1['access_token'] ) );
	}

	public function test_purge_removes_expired_tokens_only(): void {
		global $wpdb;
		$p1 = $this->exchange();
		$p2 = $this->exchange();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_tokens", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'token_hash' => hash( 'sha256', $p1['access_token'] ) ) );
		$this->assertSame( 1, Tokens::purge_expired() );
		$this->assertNull( $this->row( $p1['access_token'] ) );
		$this->assertNotNull( $this->row( $p1['refresh_token'] ) );
		$this->assertNotNull( $this->row( $p2['access_token'] ) );
	}

	public function test_daily_job_purges_long_revoked_grants_and_then_their_clients(): void {
		global $wpdb;
		$long_gone = $this->register()['client_id'];
		$recent    = $this->register()['client_id'];
		$old_pair  = $this->exchange( $long_gone );
		$new_pair  = $this->exchange( $recent );
		$live      = $this->exchange();
		Tokens::revoke_grant( $this->grant_of( $old_pair ) );
		Tokens::revoke_grant( $this->grant_of( $new_pair ) );
		$grants = "{$wpdb->prefix}aiwm_grants";
		$past   = static fn( int $s ) => gmdate( 'Y-m-d H:i:s', time() - $s );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $grants, array( 'revoked_at' => $past( Tokens::REVOKED_KEEP + 60 ) ), array( 'id' => $this->grant_of( $old_pair ) ) );
		$wpdb->update( $grants, array( 'revoked_at' => $past( Tokens::REVOKED_KEEP - 60 ) ), array( 'id' => $this->grant_of( $new_pair ) ) );
		foreach ( array( $long_gone, $recent, $this->client_id ) as $client ) {
			$wpdb->update( Clients::table(), array( 'created_at' => $past( 2 * DAY_IN_SECONDS ) ), array( 'client_id' => $client ) );
		}
		$old_grant = $this->grant_of( $old_pair );
		do_action( 'aiwm_daily' );

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $grants, $old_grant ) ) );
		$this->assertNull( $this->row( $old_pair['refresh_token'] ) );
		$this->assertNull( Clients::find( $long_gone ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		// The controls: a grant revoked less than REVOKED_KEEP ago, and a live one, stay with their clients.
		$this->assertNotNull( $this->revoked_at( $this->grant_of( $new_pair ) ) );
		$this->assertNotNull( Clients::find( $recent ) );
		$this->assertNotNull( Tokens::validate_access( $live['access_token'] ) );
		$this->assertNotNull( Clients::find( $this->client_id ) );
	}

	/** A password change ends the user's AI connections, as it ends their sessions; other saves and users are untouched. */
	public function test_a_password_change_revokes_that_users_connections(): void {
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$live   = function ( int $user ): string {
			$grant = Tokens::create_grant( $this->client_id, $user, array(), \AIWithMe\OAuth\Ceiling::highest( $user ) );
			$this->assertGreaterThan( 0, $grant );
			return Tokens::issue_pair( $grant, null )['access_token'];
		};
		$theirs = $live( $other );

		$token = $live( $this->editor );
		wp_update_user(
			array(
				'ID'           => $this->editor,
				'display_name' => 'Someone Else',
			)
		);
		$this->assertNotNull( Tokens::validate_access( $token, false ), 'an unrelated profile save' );

		// A reset fires wp_set_password and after_password_reset; the user's grants are revoked once.
		global $wpdb;
		$revokes = 0;
		$count   = static function ( $q ) use ( &$revokes, $wpdb ) {
			$revokes += str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at" ) && str_contains( $q, 'WHERE user_id' ) ? 1 : 0;
			return $q;
		};
		add_filter( 'query', $count );
		reset_password( get_userdata( $this->editor ), 'a new password 1' );
		remove_filter( 'query', $count );
		$this->assertNull( Tokens::validate_access( $token, false ), 'the lost-password reset' );
		$this->assertSame( 1, $revokes, 'a reset revokes once' );

		$token = $live( $this->editor );
		wp_set_password( 'a new password 3', $this->editor );
		$this->assertNull( Tokens::validate_access( $token, false ), 'a direct wp_set_password()' );

		$token = $live( $this->editor );
		wp_update_user(
			array(
				'ID'        => $this->editor,
				'user_pass' => 'a new password 2',
			)
		);
		$this->assertNull( Tokens::validate_access( $token, false ), 'a profile password change' );

		$this->assertNotNull( Tokens::validate_access( $theirs, false ), 'another user\'s connection' );

		// Creating a user sets a first password, which is not a change: nothing is recorded for them.
		$this->assertSame( '', get_user_meta( self::factory()->user->create(), Tokens::REVOKED_META, true ), 'a new user' );
		$this->assertSame( '', get_user_meta( $other, Tokens::REVOKED_META, true ), 'another user' );
	}

	/** A login that rehashes the stored password (as WordPress 6.8+ does for an old phpass hash) is not a change. */
	/** Setting the password it already has is still a deliberate act: a reset or a direct set to the same one revokes. */
	public function test_a_reset_or_set_to_the_same_password_revokes(): void {
		$live = function (): string {
			$grant = Tokens::create_grant( $this->client_id, $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
			return Tokens::issue_pair( $grant, null )['access_token'];
		};
		wp_set_password( 'the same password', $this->editor );

		$token = $live();
		reset_password( get_userdata( $this->editor ), 'the same password' );
		$this->assertNull( Tokens::validate_access( $token, false ), 'a reset to the same password' );

		$token = $live();
		$this->assertFalse( wp_password_needs_rehash( get_userdata( $this->editor )->user_pass, $this->editor ), 'the hash is up to date' );
		wp_set_password( 'the same password', $this->editor );
		$this->assertNull( Tokens::validate_access( $token, false ), 'a direct set to the same password' );
	}

	public function test_a_login_rehash_does_not_revoke(): void {
		global $wpdb;
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$wpdb->update( $wpdb->users, array( 'user_pass' => ( new PasswordHash( 8, true ) )->HashPassword( 'the same password' ) ), array( 'ID' => $this->editor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_user_cache( $this->editor );
		$old   = get_userdata( $this->editor )->user_pass;
		$grant = Tokens::create_grant( $this->client_id, $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
		$token = Tokens::issue_pair( $grant, null )['access_token'];

		$user = wp_authenticate( get_userdata( $this->editor )->user_login, 'the same password' );

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertNotSame( $old, get_userdata( $this->editor )->user_pass, 'the control: the login did rehash' );
		$this->assertNotNull( Tokens::validate_access( $token, false ) );
		$this->assertSame( '', get_user_meta( $this->editor, Tokens::REVOKED_META, true ) );
	}

	/** Runs $then once, just before the exchange inserts its grant. */
	private function before_grant_insert( Closure $then ): Closure {
		global $wpdb;
		$fired = false;
		$hook  = static function ( $q ) use ( &$fired, $then, $wpdb ) {
			if ( ! $fired && str_starts_with( $q, "INSERT INTO `{$wpdb->prefix}aiwm_grants`" ) ) {
				$fired = true;
				$then();
			}
			return $q;
		};
		add_filter( 'query', $hook );
		return $hook;
	}

	private function grant_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants" ); // phpcs:ignore WordPress.DB
	}

	private function live_grant_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants WHERE revoked_at IS NULL" ); // phpcs:ignore WordPress.DB
	}

	/** A code whose user was deleted, before the exchange or while it runs, never leaves a live grant. */
	public function test_a_code_whose_user_was_deleted_makes_no_grant(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$code    = $this->code();
		$granted = $this->grant_count();
		wp_delete_user( $this->editor );
		$r = $this->token( $this->exchange_params_with_code( $code ) );
		$this->assertSame( 'invalid_grant', $r['error'] ?? null, 'deleted before the exchange' );
		$this->assertSame( $granted, $this->grant_count() );

		// Deleted between the check and the grant: the grant is made, then revoked.
		global $wpdb;
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$code         = $this->code();
		$user         = $this->editor;
		$live         = $this->live_grant_count();
		$hook         = $this->before_grant_insert(
			static function () use ( $wpdb, $user ) {
				// Raw SQL and no cache clear: another request's write does not touch this request's object cache.
				$wpdb->delete( $wpdb->users, array( 'ID' => $user ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);
		$r            = $this->token( $this->exchange_params_with_code( $code ) );
		remove_filter( 'query', $hook );
		$this->assertSame( 'invalid_grant', $r['error'] ?? null, 'deleted during the exchange' );
		$this->assertSame( $granted + 1, $this->grant_count(), 'the control: the grant was made' );
		$this->assertSame( $live, $this->live_grant_count(), 'and revoked' );

		// The control: an existing user's code is exchanged.
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $this->code() ) )['_status'] );
	}

	/** A password change whose revoke or time write fails logs its own fixed line, never the deleted-user one, and still revokes what it can. */
	public function test_a_failed_password_change_revoke_logs_a_password_change_line(): void {
		global $wpdb;
		$strip = static fn( array $lines ) => array_map( static fn( $l ) => preg_replace( '/^\[[^\]]*\] /', '', $l ), $lines );
		$cases = array(
			'the grants UPDATE' => array( "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at", 'AI With Me: internal error: a user\'s connections could not all be revoked after a password change.' ),
			'the time write'    => array( "INSERT INTO `{$wpdb->usermeta}`", 'AI With Me: internal error: the time of a password change could not be saved.' ),
		);
		foreach ( $cases as $what => list( $start, $line ) ) {
			$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
			$pair  = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $user, array(), \AIWithMe\OAuth\Ceiling::highest( $user ) ), null );
			$break = $this->break_query( static fn( $q ) => str_starts_with( $q, $start ) );
			$lines = self::logged( static fn() => reset_password( get_userdata( $user ), 'a new password' ) );
			$this->unbreak( $break );
			$this->assertSame( array( $line ), $strip( $lines ), "$what fails: one fixed line" );
			$this->assertNull( Tokens::validate_access( $pair['access_token'] ), "$what fails: the token is still revoked" );
		}
	}

	/** A password change that lands between the code's check and its grant leaves no live grant. */
	public function test_a_password_change_during_the_exchange_leaves_no_live_grant(): void {
		$code    = $this->code();
		$granted = $this->grant_count();
		$user    = $this->editor;
		global $wpdb;
		// What another request's password change leaves: the revocation time in the database and nothing in this
		// request's object cache, which redeem() already filled with this user's meta.
		$hook = $this->before_grant_insert(
			static function () use ( $wpdb, $user ) {
				$wpdb->insert(
					$wpdb->usermeta,
					array(
						'user_id'    => $user,
						'meta_key'   => Tokens::REVOKED_META,
						'meta_value' => sprintf( '%.6F', microtime( true ) ),
					)
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);
		$r    = $this->token( $this->exchange_params_with_code( $code ) );
		remove_filter( 'query', $hook );
		$this->assertSame( 'invalid_grant', $r['error'] ?? null );
		$this->assertSame( $granted + 1, $this->grant_count(), 'the control: the grant was made' );
		$this->assertSame( 0, $this->live_grant_count(), 'and revoked' );

		// The control: a code issued after the change is exchanged.
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $this->code() ) )['_status'] );
	}

	/** A code issued before a password change cannot make a grant after it; a later code can, and others' codes are untouched. */
	public function test_a_code_issued_before_a_password_change_cannot_be_exchanged_after_it(): void {
		global $wpdb;
		$other   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$before  = $this->code();
		$theirs  = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $other, array(), \AIWithMe\OAuth\Ceiling::highest( $other ) );
		$grants  = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants" ); // phpcs:ignore WordPress.DB
		$granted = $grants();

		reset_password( get_userdata( $this->editor ), 'a new password' );

		$r = $this->token( $this->exchange_params_with_code( $before ) );
		$this->assertSame( 400, $r['_status'] );
		$this->assertSame( 'invalid_grant', $r['error'] );
		$this->assertSame( $granted, $grants(), 'no grant was created' );

		$this->assertSame( 200, $this->exchange()['_status'], 'a code issued after the change' );
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $theirs ) )['_status'], 'another user\'s code' );
	}

	/** wp_update_user() fires wp_set_password before it writes the hash: a code issued in that gap makes no grant. */
	public function test_a_code_issued_while_a_profile_password_change_runs_makes_no_grant(): void {
		global $wpdb;
		$old  = get_userdata( $this->editor )->user_pass;
		$code = null;
		$mint = function () use ( &$code, $old, $wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertSame( $old, $wpdb->get_var( $wpdb->prepare( 'SELECT user_pass FROM %i WHERE ID = %d', $wpdb->users, $this->editor ) ), 'the control: the new hash is not written yet' );
			$code = $this->code();
		};
		add_action( 'wp_set_password', $mint, 20 );
		$updated = wp_update_user(
			array(
				'ID'        => $this->editor,
				'user_pass' => 'a new password',
			)
		);
		remove_action( 'wp_set_password', $mint, 20 );
		$this->assertSame( $this->editor, $updated );
		$this->assertNotNull( $code, 'the control: a code was issued between the hooks' );

		$live = $this->live_grant_count();
		$r    = $this->token( $this->exchange_params_with_code( $code ) );
		$this->assertSame( 'invalid_grant', $r['error'] ?? null );
		$this->assertSame( $live, $this->live_grant_count(), 'no live grant' );
	}

	/** A wp_update_user() whose insert fails changes no password, so it revokes nothing. */
	public function test_a_failed_profile_password_change_revokes_nothing(): void {
		$old     = get_userdata( $this->editor )->user_pass;
		$token   = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) ), null )['access_token'];
		$fail    = static fn() => array();
		add_filter( 'wp_pre_insert_user_data', $fail );
		$updated = wp_update_user(
			array(
				'ID'        => $this->editor,
				'user_pass' => 'a new password',
			)
		);
		remove_filter( 'wp_pre_insert_user_data', $fail );
		$this->assertWPError( $updated, 'the control: the update failed' );
		$this->assertSame( $old, get_userdata( $this->editor )->user_pass, 'the control: the hash is unchanged' );
		$this->assertNotNull( Tokens::validate_access( $token, false ) );
		$this->assertSame( '', get_user_meta( $this->editor, Tokens::REVOKED_META, true ) );
	}

	/** A direct wp_set_password() whose stored-hash read fails still revokes: an unreadable hash is not "no change". */
	public function test_a_set_password_whose_hash_read_fails_still_revokes(): void {
		global $wpdb;
		$token = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) ), null )['access_token'];
		$break = $this->break_query( static fn( $q ) => str_starts_with( $q, "SELECT user_pass FROM `{$wpdb->users}`" ) );
		wp_set_password( 'a brand new password', $this->editor );
		$this->unbreak( $break );
		$this->assertNull( Tokens::validate_access( $token, false ) );
	}

	/** A grant with no live token left is revoked by the daily job; a live one and one created moments ago are not. */
	public function test_daily_job_revokes_grants_with_no_live_token(): void {
		global $wpdb;
		$tokens = "{$wpdb->prefix}aiwm_tokens";
		$grants = "{$wpdb->prefix}aiwm_grants";
		$past   = static fn( int $s ) => gmdate( 'Y-m-d H:i:s', time() - $s );
		$dead   = $this->exchange();
		$live   = $this->exchange();
		$used   = $this->exchange();
		$fresh  = $this->exchange();
		$id     = array_map( array( $this, 'grant_of' ), compact( 'dead', 'live', 'used', 'fresh' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		foreach ( array( $dead, $live, $used ) as $pair ) {
			$wpdb->update( $grants, array( 'created_at' => $past( 2 * HOUR_IN_SECONDS ) ), array( 'id' => $this->grant_of( $pair ) ) );
		}
		// Dead: the access token expired and the refresh token was revoked.
		$wpdb->update( $tokens, array( 'expires_at' => $past( 1 ) ), array( 'token_hash' => hash( 'sha256', $dead['access_token'] ) ) );
		$wpdb->update( $tokens, array( 'revoked' => 1 ), array( 'token_hash' => hash( 'sha256', $dead['refresh_token'] ) ) );
		// Live: only an unexpired refresh token is left.
		$wpdb->update( $tokens, array( 'expires_at' => $past( 1 ) ), array( 'token_hash' => hash( 'sha256', $live['access_token'] ) ) );
		// Used long ago, with nothing issued from it: a spent refresh token keeps nothing alive.
		$wpdb->update( $tokens, array( 'revoked' => 1 ), array( 'token_hash' => hash( 'sha256', $used['access_token'] ) ) );
		$this->used_ago( $used['refresh_token'], HOUR_IN_SECONDS );
		// Fresh: no live token either, but created inside the margin, so its first pair may still be on its way.
		$wpdb->update( $tokens, array( 'revoked' => 1 ), array( 'grant_id' => $id['fresh'] ) );
		$wpdb->update( $grants, array( 'created_at' => $past( HOUR_IN_SECONDS / 2 ) ), array( 'id' => $id['fresh'] ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		do_action( 'aiwm_daily' );

		$this->assertNotNull( $this->revoked_at( $id['dead'] ) );
		$this->assertNotNull( $this->revoked_at( $id['used'] ) );
		$this->assertNull( $this->revoked_at( $id['live'] ) );
		$this->assertNull( $this->revoked_at( $id['fresh'] ) );
		$this->assertArrayHasKey( 'access_token', $this->refresh( $live['refresh_token'] ) );
	}

	public function test_daily_cron_is_scheduled_on_activation_runs_the_purges_and_is_cleared_on_deactivation(): void {
		Plugin::activate( false );
		$this->assertNotFalse( wp_next_scheduled( 'aiwm_daily' ) );
		$this->assertNotFalse( has_action( 'aiwm_daily', array( Plugin::class, 'daily' ) ) );

		$p1 = $this->exchange();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_tokens", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'token_hash' => hash( 'sha256', $p1['access_token'] ) ) );
		$old = Clients::register(
			array(
				'client_name'   => 'Old',
				'redirect_uris' => array( self::REDIRECT ),
			)
		)['client_id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( Clients::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'client_id' => $old ) );
		$ended = RateLimit::OPTION_PREFIX . 'secret_fail_x_' . ( time() - 1 );
		add_option( $ended, '1', '', false );

		do_action( 'aiwm_daily' );
		$this->assertNull( $this->row( $p1['access_token'] ) );
		$this->assertNull( Clients::find( $old ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $ended ) ) );

		Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( 'aiwm_daily' ) );
	}

	public function test_the_exchange_stores_the_codes_ceiling_on_the_grant(): void {
		global $wpdb;
		foreach ( array( 'drafts', 'author', 'editor' ) as $role ) {
			$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), $role );
			$pair = $this->token( $this->exchange_params_with_code( $code ) );
			$this->assertSame( 200, $pair['_status'] );
			$this->assertSame( $role, Tokens::validate_access( $pair['access_token'], false )->role );
			// #288: the publish gate starts closed whatever role was picked; only Let it publish opens it.
			$gate = $wpdb->get_var( $wpdb->prepare( "SELECT publish_on FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $this->grant_of( $pair ) ) ); // phpcs:ignore WordPress.DB
			$this->assertNull( $gate, $role );
			$this->assertEmpty( array_intersect( Features::publish_tools(), Tokens::validate_access( $pair['access_token'], false )->abilities ), $role );
		}
	}

	public function test_the_exchange_stores_the_codes_memory_levels_on_the_grant(): void {
		// #113: the levels the person ticked travel on the code, through TokenEndpoint::handle, into the grant.
		global $wpdb;
		$memory = array(
			array(
				'provider'    => 'ai-with-me-memory/ai-with-me-memory.php',
				'feature'     => 'memory',
				'name'        => 'ai-with-me-memory/recall',
				'destructive' => false,
			),
		);
		$code   = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, $memory, 'editor', array( 'private' ) );
		$pair   = $this->token( $this->exchange_params_with_code( $code ) );
		$this->assertSame( 200, $pair['_status'] );
		$this->assertSame( '["private"]', $wpdb->get_var( $wpdb->prepare( "SELECT memory_levels FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $this->grant_of( $pair ) ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( 'private' ), Tokens::validate_access( $pair['access_token'], false )->memory_levels );
	}

	public function test_a_code_or_grant_without_a_known_ceiling_makes_no_grant(): void {
		global $wpdb;
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants" ); // phpcs:ignore WordPress.DB
		$code   = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), 'superuser' );
		$this->assertSame( 'invalid_grant', $this->token( $this->exchange_params_with_code( $code ) )['error'] );
		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants" ) ); // phpcs:ignore WordPress.DB
		foreach ( array( '', 'Author', 'contributor' ) as $role ) {
			$this->assertSame( 0, Tokens::create_grant( $this->client_id, $this->editor, array(), $role ), $role );
		}
		$this->assertGreaterThan( 0, Tokens::create_grant( $this->client_id, $this->editor, array(), 'drafts' ) );
	}

	public function test_a_code_issued_before_ceilings_existed_fails_closed(): void {
		global $wpdb;
		$count = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants" ); // phpcs:ignore WordPress.DB
		$code  = bin2hex( random_bytes( 32 ) );
		// Stored exactly as issue() stored a code before schema 5: no role key.
		$this->assertTrue(
			\AIWithMe\OAuth\OneTime::put(
				'code',
				$code,
				array(
					'client_id'    => $this->client_id,
					'redirect_uri' => self::REDIRECT,
					'challenge'    => self::challenge(),
					'scope'        => 'site',
					'resource'     => Metadata::resource_url(),
					'user_id'      => $this->editor,
					'abilities'    => array(),
					'issued_at'    => microtime( true ),
				),
				AuthCodes::TTL
			)
		);
		$before = $count();
		$reply  = $this->token( $this->exchange_params_with_code( $code ) ); // A notice would fail the test (phpunit.xml.dist).
		$this->assertSame( 400, $reply['_status'] );
		$this->assertSame( 'invalid_grant', $reply['error'] );
		$this->assertSame( $before, $count() );

		// The other direction: the same code shape carrying a role makes a grant.
		$this->assertSame( 200, $this->token( $this->exchange_params_with_code( $this->code() ) )['_status'] );
		$this->assertSame( $before + 1, $count() );
	}

	public function test_create_grant_refuses_a_ceiling_above_the_person_as_defence_in_depth(): void {
		global $wpdb;
		$count  = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_grants" ); // phpcs:ignore WordPress.DB
		$before = $count();
		$this->assertSame( 0, Tokens::create_grant( $this->client_id, $this->editor, array(), 'administrator' ) );
		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), 'administrator' );
		$this->assertSame( 'server_error', $this->token( $this->exchange_params_with_code( $code ) )['error'], 'a code for a role above the person makes no grant' );
		$this->assertSame( $before, $count() );
		// The other direction: the person's own role, or one below it, makes a grant.
		$this->assertGreaterThan( 0, Tokens::create_grant( $this->client_id, $this->editor, array(), 'editor' ) );
		$this->assertGreaterThan( 0, Tokens::create_grant( $this->client_id, $this->editor, array(), 'drafts' ) );
	}
}
