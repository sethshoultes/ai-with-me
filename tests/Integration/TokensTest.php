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
		return AuthCodes::issue( $client_id ?? $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, $approvals ?? Features::approvals( Features::listed() ) );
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
		$grant = Tokens::create_grant( $this->client_id, $first['user_id'], $first['abilities'] );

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
		$grant2 = Tokens::create_grant( $this->client_id, $again['user_id'], $again['abilities'] );
		$this->assertTrue( AuthCodes::spent( $code2, $grant2 ) );
		$this->assertWPError( AuthCodes::redeem( $code2, $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
		$this->assertNotNull( $this->revoked_at( $grant2 ) );
	}

	public function test_create_grant_refuses_a_user_id_below_one(): void {
		$this->assertSame( 0, Tokens::create_grant( $this->client_id, 0, array() ) );
		$this->assertGreaterThan( 0, Tokens::create_grant( $this->client_id, $this->editor, array() ) );
	}

	public function test_public_client_needs_no_secret(): void {
		$this->assertSame( 200, $this->exchange()['_status'] );
	}

	public function test_wrong_secret_is_invalid_client_and_counted_per_client_and_ip(): void {
		$c = $this->confidential();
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
		$a = $this->confidential();
		$b = $this->confidential();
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
		$grant   = Tokens::create_grant( $this->client_id, $this->editor, array() );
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
		// The state between revoke_grant's two statements.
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
		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', 'https://other.example.org/mcp', $this->editor, array() );
		$this->assertSame( 'invalid_grant', $this->token( $this->exchange_params_with_code( $code ) )['error'] );
	}

	public function test_grant_stores_the_approved_entries_and_serves_them_through_features(): void {
		global $wpdb;
		$approved = Features::approvals( Features::listed() );
		$p        = $this->token( $this->exchange_params_with_code( $this->code( null, $approved ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT abilities FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $this->grant_of( $p ) ) );
		$this->assertSame( $approved, json_decode( $stored, true ) );
		$this->assertEqualSets( array_column( $approved, 'name' ), Tokens::validate_access( $p['access_token'] )->abilities );
	}

	public function test_a_provider_change_or_a_destructive_flip_serves_nothing_from_the_stored_grant(): void {
		$approved = Features::approvals( Features::listed() );
		$update   = array_values( array_filter( $approved, static fn( $e ) => 'ai-with-me/update-post' === $e['name'] ) )[0];
		$this->assertTrue( $update['destructive'] );

		$moved = array( array( 'provider' => 'other/other.php' ) + $update );
		$flip  = array( array( 'destructive' => false ) + $update );
		foreach ( array( 'provider' => $moved, 'destructive' => $flip ) as $why => $entries ) {
			$pair = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $this->editor, $entries ), null );
			$this->assertSame( array(), Tokens::validate_access( $pair['access_token'] )->abilities, $why );
		}
		// The control: the entry as approved now is served.
		$pair = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $this->editor, array( $update ) ), null );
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
		$c = $this->confidential();
		$p = $this->exchange( $c['client_id'], array( 'client_secret' => $c['client_secret'] ) );
		list( $max ) = RateLimit::LIMITS['secret_fail'];
		$revoke = fn( string $secret ) => $this->post(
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
		$keep  = Tokens::issue_pair( Tokens::create_grant( $this->client_id, $other, array() ), null );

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
}
