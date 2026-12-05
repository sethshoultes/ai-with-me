<?php
/**
 * The consent page and authorization codes.
 *
 * @package AIWithMe
 */

use AIWithMe\Features;
use AIWithMe\Http\Reply;
use AIWithMe\OAuth\AuthCodes;
use AIWithMe\OAuth\Cimd;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Consent;
use AIWithMe\OAuth\Metadata;
use AIWithMe\Schema;

class ConsentTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
	private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
	private const CIMD_URL = 'https://app.example.org/oauth/client.json';

	private string $client_id;
	private int $editor;

	/** @var int Times the CIMD fetcher ran. */
	private int $fetches = 0;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$this->set_permalink_structure( '/%postname%/' );
		$this->client_id = Clients::register(
			array(
				'client_name'   => 'Example App',
				'redirect_uris' => array( self::REDIRECT ),
			)
		)['client_id'];
		$this->editor    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->fetches   = 0;
		$this->set_fetcher(
			function () {
				++$this->fetches;
				return new WP_Error( 'fetch_failed', 'no' );
			}
		);
	}

	public function tear_down(): void {
		$this->set_fetcher( null );
		$this->restore_registry();
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	private function set_fetcher( ?Closure $fetch ): void {
		$p = new ReflectionProperty( Cimd::class, 'fetch' );
		$p->setAccessible( true );
		$p->setValue( null, $fetch );
	}

	private static function challenge( string $verifier = self::VERIFIER ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/** A valid authorization request, with some fields replaced. */
	private function query( array $more = array() ): array {
		return array_merge(
			array(
				'client_id'             => $this->client_id,
				'redirect_uri'          => self::REDIRECT,
				'response_type'         => 'code',
				'code_challenge'        => self::challenge(),
				'code_challenge_method' => 'S256',
				'state'                 => 'st/a+te=1&x',
				'scope'                 => 'site',
				'resource'              => Metadata::resource_url(),
			),
			$more
		);
	}

	private function get( array $query, ?int $user = null ): Reply {
		wp_set_current_user( $user ?? $this->editor );
		return Consent::reply( 'GET', $query, array(), array(), $user ?? $this->editor );
	}

	/** @return array<string,string> The query of a redirect's Location, after checking it goes to $base. */
	private function redirected( Reply $r, string $base = self::REDIRECT ): array {
		$this->assertSame( 302, $r->status );
		$location = $r->headers['Location'] ?? '';
		$this->assertStringStartsWith( $base . '?', $location );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $q );
		return $q;
	}

	/**
	 * The form fields and cookie a rendered page hands the browser.
	 *
	 * @return array{0: array<string,string>, 1: array<string,string>}
	 */
	private function form( Reply $page ): array {
		$this->assertSame( 200, $page->status );
		preg_match( '/name="request_id" value="([^"]+)"/', $page->body, $id );
		preg_match( '/name="_wpnonce" value="([^"]+)"/', $page->body, $nonce );
		preg_match( '/^(aiwm_consent_[A-Za-z0-9]{32})=([^;]+);/', $page->headers['Set-Cookie'] ?? '', $cookie );
		$this->assertNotEmpty( $id );
		$this->assertNotEmpty( $nonce );
		$this->assertNotEmpty( $cookie );
		return array(
			array(
				'request_id' => $id[1],
				'_wpnonce'   => $nonce[1],
			),
			array( $cookie[1] => $cookie[2] ),
		);
	}

	/** The site's own origin: the scheme, host and port of home_url(). */
	private static function own_origin( ?int $port = null ): string {
		$h    = wp_parse_url( home_url() );
		$port = $port ?? ( $h['port'] ?? null );
		return $h['scheme'] . '://' . $h['host'] . ( null === $port ? '' : ':' . $port );
	}

	/** A POST from the browser; $origin is the Origin header, the site's own unless given. */
	private function post( array $post, array $cookies, ?int $user = null, ?string $origin = 'own' ): Reply {
		wp_set_current_user( $user ?? $this->editor );
		return Consent::reply( 'POST', array(), $post, $cookies, $user ?? $this->editor, 'own' === $origin ? self::own_origin() : $origin );
	}

	/** Shows the page as the editor and presses a button. */
	private function decide( string $decision, array $query = array() ): Reply {
		wp_set_current_user( $this->editor );
		list( $post, $cookies ) = $this->form( $this->get( $this->query( $query ) ) );
		return $this->post( $post + array( 'decision' => $decision ), $cookies );
	}

	public function test_array_query_arg_is_400_before_login_check(): void {
		foreach ( array( 'client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' ) as $field ) {
			$r = $this->get( $this->query( array( $field => array( 'x' ) ) ), 0 );
			$this->assertSame( 400, $r->status, $field );
			$this->assertStringContainsString( 'invalid_request', $r->body, $field );
			$this->assertArrayNotHasKey( 'Location', $r->headers, $field );
		}
		// A malformed client id is also refused before login.
		$r = $this->get( $this->query( array( 'client_id' => str_repeat( 'a', 192 ) ) ), 0 );
		$this->assertSame( 400, $r->status );
	}

	public function test_anonymous_authorize_fetches_nothing(): void {
		wp_set_current_user( 0 );
		$r = $this->get( $this->query( array( 'client_id' => self::CIMD_URL ) ), 0 );
		$this->assertSame( 0, $this->fetches );
		$this->assertSame( 302, $r->status );
		$this->assertStringStartsWith( wp_login_url(), $r->headers['Location'] );
		$this->assertStringNotContainsString( 'claude.ai/api/mcp/auth_callback?', $r->headers['Location'] );
	}

	public function test_unknown_client_or_unregistered_redirect_never_redirects(): void {
		$cases = array(
			'unknown client'      => $this->query( array( 'client_id' => 'no-such-client' ) ),
			'unregistered'        => $this->query( array( 'redirect_uri' => 'https://claude.ai/api/mcp/other' ) ),
			'missing redirect'    => array_diff_key( $this->query(), array( 'redirect_uri' => 1 ) ),
			'unreachable cimd id' => $this->query( array( 'client_id' => self::CIMD_URL ) ),
		);
		foreach ( $cases as $label => $query ) {
			$r = $this->get( $query );
			$this->assertSame( 400, $r->status, $label );
			$this->assertArrayNotHasKey( 'Location', $r->headers, $label );
		}

		// A redirect the allowlist has stopped allowing no longer counts as registered.
		add_filter( 'aiwm_allowed_redirect', '__return_true' );
		$filtered = Clients::register(
			array(
				'client_name'   => 'Filtered',
				'redirect_uris' => array( 'https://app.example.net/cb' ),
			)
		)['client_id'];
		remove_filter( 'aiwm_allowed_redirect', '__return_true' );
		$r = $this->get(
			$this->query(
				array(
					'client_id'    => $filtered,
					'redirect_uri' => 'https://app.example.net/cb',
				)
			)
		);
		$this->assertSame( 400, $r->status );
		$this->assertArrayNotHasKey( 'Location', $r->headers );
	}

	public function test_redirect_must_equal_a_registered_uri_exactly(): void {
		foreach ( array( self::REDIRECT . '/', self::REDIRECT . '?a=1', 'https://CLAUDE.ai/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callbacK' ) as $uri ) {
			$r = $this->get( $this->query( array( 'redirect_uri' => $uri ) ) );
			$this->assertSame( 400, $r->status, $uri );
			$this->assertArrayNotHasKey( 'Location', $r->headers, $uri );
		}
		$this->assertSame( 200, $this->get( $this->query() )->status );
	}

	public function test_plain_method_or_short_challenge_is_refused_with_iss(): void {
		$cases = array(
			'plain'          => array(
				'code_challenge_method' => 'plain',
				'code_challenge'        => self::VERIFIER,
			),
			'no method'      => array( 'code_challenge_method' => null ),
			'short'          => array( 'code_challenge' => substr( self::challenge(), 0, 42 ) ),
			'long'           => array( 'code_challenge' => self::challenge() . 'A' ),
			'not base64url'  => array( 'code_challenge' => substr( self::challenge(), 0, 42 ) . '+' ),
			'response_type'  => array( 'response_type' => 'token' ),
			'other resource' => array( 'resource' => 'https://other.example.org/mcp' ),
			'other path'     => array( 'resource' => Metadata::resource_url() . '-other' ),
		);
		foreach ( $cases as $label => $more ) {
			$q        = $this->redirected( $this->get( array_filter( $this->query( $more ), static fn( $v ) => null !== $v ) ) );
			$expected = array(
				'response_type'  => 'unsupported_response_type',
				'other resource' => 'invalid_target',
				'other path'     => 'invalid_target',
			)[ $label ] ?? 'invalid_request';
			$this->assertSame( $expected, $q['error'], $label );
			$this->assertSame( 'st/a+te=1&x', $q['state'], $label );
			$this->assertSame( Metadata::issuer(), $q['iss'], $label );
			$this->assertArrayNotHasKey( 'code', $q, $label );
		}
	}

	public function test_logged_out_goes_to_login_with_return_url(): void {
		$query = $this->query();
		$r     = $this->get( $query, 0 );
		$this->assertSame( 302, $r->status );
		$this->assertStringStartsWith( wp_login_url(), $r->headers['Location'] );
		parse_str( (string) wp_parse_url( $r->headers['Location'], PHP_URL_QUERY ), $login );
		$this->assertStringStartsWith( Consent::url() . '?', $login['redirect_to'] );
		parse_str( (string) wp_parse_url( $login['redirect_to'], PHP_URL_QUERY ), $back );
		$this->assertSame( $query, $back );
	}

	public function test_subscriber_gets_403(): void {
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $sub );
		$this->assertSame( 403, $this->get( $this->query(), $sub )->status );

		// A signed-in user who cannot edit posts never makes us fetch a client document.
		$r = $this->get( $this->query( array( 'client_id' => self::CIMD_URL ) ), $sub );
		$this->assertSame( 403, $r->status );
		$this->assertSame( 0, $this->fetches );
		$this->assertArrayNotHasKey( 'Location', $r->headers );

		// An editor demoted while the page is open cannot press Allow.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		( new WP_User( $this->editor ) )->set_role( 'subscriber' );
		$r = $this->post( $post + array( 'decision' => 'allow' ), $cookies );
		$this->assertSame( 403, $r->status );
		$this->assertArrayNotHasKey( 'Location', $r->headers );
	}

	public function test_page_is_a_full_document_with_escaped_values(): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'display_name' => '<img src=x onerror=alert(1)>' ), array( 'ID' => $this->editor ) ); // phpcs:ignore WordPress.DB
		clean_user_cache( $this->editor );
		$named = Clients::register(
			array(
				'client_name'   => 'A & B "Q"',
				'redirect_uris' => array( self::REDIRECT ),
			)
		)['client_id'];
		wp_set_current_user( $this->editor );

		$r = $this->get( $this->query( array( 'client_id' => $named ) ) );
		$this->assertSame( 200, $r->status );
		$this->assertStringStartsWith( 'text/html', $r->headers['Content-Type'] );
		$this->assertStringStartsWith( '<!DOCTYPE html>', $r->body );
		$this->assertStringContainsString( '</html>', $r->body );
		$this->assertStringContainsString( '<style>', $r->body );
		$this->assertStringContainsString( 'A &amp; B &quot;Q&quot;', $r->body );
		$this->assertStringNotContainsString( '<img src=x', $r->body );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $r->body );
		$this->assertStringContainsString( 'claude.ai', $r->body );
		$this->assertStringNotContainsString( 'st/a+te', $r->body, 'The state never reaches the page.' );
	}

	public function test_page_lists_core_features_and_says_publishing_waits_for_the_switch(): void {
		$r = $this->get( $this->query() );
		foreach ( Features::listed() as $feature ) {
			$this->assertTrue( $feature['core'] );
			$this->assertStringContainsString( '<strong>' . esc_html( $feature['label'] ) . '</strong>: ' . esc_html( $feature['consent'] ), $r->body );
		}
		$this->assertCount( 5, Features::listed() );
		$this->assertStringContainsString( 'AI With Me&#039;s own features write drafts by default. They publish only after you switch publishing on for this app, and they never delete posts.', $r->body );
		$this->assertStringNotContainsString( '(from ', $r->body, 'core features name no plugin' );
		// Core's own destructive tools get core's wording too.
		$this->assertStringContainsString( 'Update draft post can change or remove what is already on this site.', $r->body );
		$this->assertStringNotContainsString( 'Create draft post can change', $r->body );
		$this->assertStringContainsString( 'Only allow this if you just started connecting an AI app yourself.', $r->body );
		$this->assertStringContainsString( 'value="allow"', $r->body );
		$this->assertStringContainsString( 'value="cancel"', $r->body );
	}

	public function test_addon_is_listed_only_when_switched_on_with_its_plugin_and_core_wording(): void {
		$this->add_feature( self::addon_feature() );
		$off = $this->get( $this->query() )->body;
		$this->assertStringNotContainsString( 'Example Add-on', $off );
		$this->assertStringNotContainsString( 'Forget a note', $off );

		$this->switch_feature( 'notes', true );
		$on = $this->get( $this->query() )->body;
		$this->assertStringContainsString( '<strong>Notes</strong>: Save and recall &lt;notes&gt; on this site. <span class="muted">(from Example Add-on, aiwm-test-example-addon)</span>', $on );
		// The destructive tool is described in core's words from its annotation; the safe one is not.
		$this->assertStringContainsString( 'Forget a note can change or remove what is already on this site.', $on );
		$this->assertStringNotContainsString( 'Remember a &lt;note&gt; can change', $on );
	}

	public static function impostor_names(): array {
		return array(
			'exact'              => array( 'impostor-exact', 'AI With Me' ),
			'case variant'       => array( 'impostor-case', 'AI with Me' ),
			'non-breaking space' => array( 'impostor-nbsp', "AI\u{00A0}With Me" ),
		);
	}

	/** @dataProvider impostor_names */
	public function test_a_plugin_named_like_ai_with_me_is_an_addon_shown_with_its_slug( string $slug, string $name ): void {
		$this->assertTrue( $this->add_feature( self::addon_feature(), $slug ) );
		$feature = self::registry( 'features' )['notes'];
		$this->assertSame( $name, $feature['plugin_name'] );
		$this->assertFalse( $feature['core'] );
		$this->assertFalse( Features::is_on( 'notes' ), 'starts off like any add-on' );

		$this->switch_feature( 'notes', true );
		$body = $this->get( $this->query() )->body;
		$this->assertStringContainsString( esc_html( "(from {$name}, aiwm-test-{$slug}.php)" ), $body );
	}

	public function test_approved_names_are_carried_on_the_request_and_the_code(): void {
		$core_names = array_merge( ...array_map( static fn( $f ) => array_keys( $f['tools'] ), Features::listed() ) );
		$core       = Features::approvals( Features::listed() );
		$this->assertCount( 9, $core );
		$this->assertSame(
			array(
				'provider'    => 'ai-with-me/ai-with-me.php',
				'feature'     => 'drafts',
				'name'        => 'ai-with-me/update-post',
				'destructive' => true,
			),
			$core[4]
		);

		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		global $wpdb;
		$row  = json_decode( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_consent\_%'" ), true ); // phpcs:ignore WordPress.DB
		$want = array_merge( $core, self::approve( array( 'acme/remember', 'acme/forget' ) ) );
		$this->assertSame( 'aiwm-test-example-addon/example-addon.php', $want[9]['provider'] );
		$this->assertSame( $want, $row['abilities'] );

		// Switched off while the page is open: the code still carries what the person saw, and serving re-checks.
		$this->switch_feature( 'notes', false );
		$q   = $this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) );
		$got = AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertSame( $want, $got['abilities'] );
		$this->assertEqualSets( $core_names, Features::served_names( $got['abilities'] ) );
	}

	public function test_abilities_posted_with_allow_do_not_change_the_approved_names(): void {
		$core                   = Features::approvals( Features::listed() );
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$extra                  = array(
			'decision'  => 'allow',
			'abilities' => array( 'acme/x' ),
		);
		$q                      = $this->redirected( $this->post( $post + $extra, $cookies ) );
		$got                    = AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertSame( $core, $got['abilities'] );
	}

	public function test_scope_is_site_whatever_was_asked(): void {
		$this->assertSame( array( 'site' ), Metadata::SCOPES );
		$q   = $this->redirected( $this->decide( 'allow', array( 'scope' => 'blog' ) ) );
		$got = AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertSame( 'site', $got['scope'] );
	}

	public function test_consent_page_refuses_framing(): void {
		$sub     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$replies = array(
			$this->get( $this->query() ),
			$this->get( $this->query( array( 'client_id' => 'nope' ) ) ),
			$this->get( $this->query(), 0 ),
			$this->get( $this->query(), $sub ),
			$this->post( array(), array() ),
			$this->post( array(), array(), null, null ),
		);
		foreach ( $replies as $i => $r ) {
			$this->assertSame( 'DENY', $r->headers['X-Frame-Options'] ?? '', (string) $i );
			$this->assertSame( "frame-ancestors 'none'", $r->headers['Content-Security-Policy'] ?? '', (string) $i );
			$this->assertSame( 'same-origin', $r->headers['Referrer-Policy'] ?? '', (string) $i );
		}
		$this->assertStringContainsString( 'Max-Age=600;', $replies[0]->headers['Set-Cookie'] );
		$this->assertStringContainsString( 'HttpOnly', $replies[0]->headers['Set-Cookie'] );
		$this->assertStringContainsString( 'SameSite=Lax', $replies[0]->headers['Set-Cookie'] );
		$this->assertStringContainsString( 'Path=/ai-with-me-connect', $replies[0]->headers['Set-Cookie'] );
	}

	public function test_allow_without_browser_cookie_is_refused(): void {
		// Each case on a fresh page, since a refused attempt also uses the request up.
		foreach ( array( 'none', 'wrong value', 'array', 'bare name' ) as $i ) {
			list( $post, $good ) = $this->form( $this->get( $this->query() ) );
			$name                = (string) array_key_first( $good );
			$cookies             = array(
				'none'        => array(),
				'wrong value' => array( $name => str_repeat( 'x', 32 ) ),
				'array'       => array( $name => array( 'x' ) ),
				'bare name'   => array( 'aiwm_consent' => $good[ $name ] ),
			)[ $i ];
			$r                   = $this->post( $post + array( 'decision' => 'allow' ), $cookies );
			$this->assertSame( 403, $r->status, (string) $i );
			$this->assertArrayNotHasKey( 'Location', $r->headers, (string) $i );
		}
		// A wrong nonce is refused too.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$r                      = $this->post( array( '_wpnonce' => 'bad' ) + $post + array( 'decision' => 'allow' ), $cookies );
		$this->assertArrayNotHasKey( 'Location', $r->headers );
		// The control: the same page with its own cookie and nonce is allowed.
		$this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) );
	}

	public function test_allow_from_another_user_is_refused(): void {
		$other                  = self::factory()->user->create( array( 'role' => 'editor' ) );
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$r                      = $this->post( $post + array( 'decision' => 'allow' ), $cookies, $other );
		$this->assertArrayNotHasKey( 'Location', $r->headers );

		// Even holding the cookie and a nonce of their own for the same request.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		wp_set_current_user( $other );
		$theirs             = $post;
		$theirs['_wpnonce'] = wp_create_nonce( 'aiwm_consent_' . $post['request_id'] );
		$r                  = $this->post( $theirs + array( 'decision' => 'cancel' ), $cookies, $other );
		$this->assertSame( 403, $r->status );
		$this->assertArrayNotHasKey( 'Location', $r->headers );
		// Their attempt left the request alone: its own user can still answer it.
		$this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) );

		// And a request can be answered only once.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) );
		$this->assertArrayNotHasKey( 'Location', $this->post( $post + array( 'decision' => 'allow' ), $cookies )->headers );
	}

	public function test_a_loopback_client_connects_on_any_port_through_both_checks(): void {
		$this->client_id = Clients::register(
			array(
				'client_name'   => 'Native App',
				'redirect_uris' => array( 'http://127.0.0.1/callback', 'http://localhost/callback' ),
			)
		)['client_id'];
		$port            = 'http://localhost:62928/callback';

		// Through the page check and the decision check; the code is bound to the address actually used, not the registered one.
		$q = $this->redirected( $this->decide( 'allow', array( 'redirect_uri' => $port ) ), $port );
		$this->assertWPError( AuthCodes::redeem( $q['code'], $this->client_id, 'http://localhost/callback', self::VERIFIER, null ) );
		$q = $this->redirected( $this->decide( 'allow', array( 'redirect_uri' => $port ) ), $port );
		$this->assertIsArray( AuthCodes::redeem( $q['code'], $this->client_id, $port, self::VERIFIER, null ) );

		// A refusal or an error goes back to the address actually used too.
		$this->assertSame( 'access_denied', $this->redirected( $this->decide( 'cancel', array( 'redirect_uri' => $port ) ), $port )['error'] );
		$bad = $this->get(
			$this->query(
				array(
					'redirect_uri'  => $port,
					'response_type' => 'token',
				)
			)
		);
		$this->assertSame( 'unsupported_response_type', $this->redirected( $bad, $port )['error'] );

		foreach ( array( 'http://localhost:62928/other', 'http://localhost.evil.com:62928/callback', 'http://127.0.0.1@example.com/callback' ) as $uri ) {
			$r = $this->get( $this->query( array( 'redirect_uri' => $uri ) ) );
			$this->assertSame( 400, $r->status, $uri );
			$this->assertArrayNotHasKey( 'Location', $r->headers, $uri );
		}
	}

	public function test_allow_redirects_with_code_state_and_iss(): void {
		$q = $this->redirected( $this->decide( 'allow' ) );
		$this->assertSame( array( 'code', 'state', 'iss' ), array_keys( $q ) );
		$this->assertSame( 'st/a+te=1&x', $q['state'] );
		$this->assertSame( Metadata::issuer(), $q['iss'] );

		$got = AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertIsArray( $got );
		$this->assertSame( $this->editor, $got['user_id'] );
		$this->assertSame( 'site', $got['scope'] );

		// No state asked for, none sent back.
		$q = $this->redirected( $this->decide( 'allow', array( 'state' => null ) ) );
		$this->assertArrayNotHasKey( 'state', $q );
	}

	/** A fault reading the saved request is a 500, not the 403 of a request that is not there. */
	public function test_a_decision_whose_request_cannot_be_read_is_server_error(): void {
		global $wpdb;
		wp_set_current_user( $this->editor );
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$break                  = static fn( $q ) => str_starts_with( $q, 'SELECT option_name, option_value FROM' ) ? 'SELECT * FROM aiwm_no_such_table_x' : $q;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		$r = $this->post( $post + array( 'decision' => 'allow' ), $cookies );
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $break );
		$this->assertSame( 500, $r->status );
		$this->assertStringContainsString( 'server_error', $r->body );

		// The control: the same decision with the read working goes through.
		$this->assertArrayHasKey( 'code', $this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) ) );
	}

	public function test_cancel_redirects_with_access_denied(): void {
		$q = $this->redirected( $this->decide( 'cancel' ) );
		$this->assertSame(
			array(
				'error' => 'access_denied',
				'state' => 'st/a+te=1&x',
				'iss'   => Metadata::issuer(),
			),
			$q
		);
	}

	public function test_consent_url_is_query_form_on_plain_permalinks(): void {
		$this->assertSame( home_url( '/ai-with-me-connect' ), Consent::url() );
		$this->set_permalink_structure( '' );
		$this->assertSame( add_query_arg( 'aiwm_connect', '1', home_url( '/' ) ), Consent::url() );
		$this->assertStringContainsString( 'Path=/;', $this->get( $this->query() )->headers['Set-Cookie'] );
		$r = $this->get( $this->query(), 0 );
		parse_str( (string) wp_parse_url( $r->headers['Location'], PHP_URL_QUERY ), $login );
		$this->assertStringStartsWith( Consent::url() . '&', $login['redirect_to'] );
	}

	public function test_code_redeems_once_with_right_verifier(): void {
		$abilities = array(
			array(
				'provider'    => 'ai-with-me/ai-with-me.php',
				'feature'     => 'read',
				'name'        => 'ai-with-me/get-post',
				'destructive' => false,
			),
		);
		$code      = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, $abilities );
		global $wpdb;
		$stored = (string) $wpdb->get_var( "SELECT GROUP_CONCAT(option_name, option_value) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$this->assertStringContainsString( hash( 'sha256', $code ), $stored );
		$this->assertStringNotContainsString( $code, $stored, 'Only the hash is stored.' );

		$redeemed = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertEqualsWithDelta( microtime( true ), $redeemed['issued_at'], 5.0, 'the issue time travels with the code' );
		unset( $redeemed['issued_at'] );
		$this->assertSame(
			array(
				'user_id'   => $this->editor,
				'scope'     => 'site',
				'abilities' => $abilities,
			),
			$redeemed
		);
		$this->assertWPError( AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
	}

	public function test_code_refused_for_wrong_verifier_or_redirect_or_client(): void {
		$wrong = array(
			array( $this->client_id, self::REDIRECT, strrev( self::VERIFIER ) ),
			array( $this->client_id, self::REDIRECT, 'short' ),
			array( $this->client_id, self::REDIRECT, self::VERIFIER . '!' ),
			array( $this->client_id, 'https://claude.ai/api/mcp/other', self::VERIFIER ),
			array( 'another-client', self::REDIRECT, self::VERIFIER ),
		);
		foreach ( $wrong as $i => $args ) {
			$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array() );
			$this->assertWPError( AuthCodes::redeem( $code, ...$args, ...array( null ) ), (string) $i );
			// A failed attempt still uses the code up.
			$this->assertWPError( AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null ), (string) $i );
		}
		$this->assertWPError( AuthCodes::redeem( 'no-such-code', $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
	}

	public function test_code_expires_after_60_seconds(): void {
		$this->assertSame( 60, AuthCodes::TTL );
		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array() );
		global $wpdb;
		$name = (string) $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$end  = (int) substr( $name, strrpos( $name, '_' ) + 1 );
		$this->assertEqualsWithDelta( time() + 60, $end, 2 );
		// Move its expiry to now.
		$wpdb->update( $wpdb->options, array( 'option_name' => substr( $name, 0, strrpos( $name, '_' ) + 1 ) . time() ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB
		$this->assertWPError( AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
	}

	public function test_resource_with_or_without_trailing_slash_is_the_same(): void {
		foreach ( array( untrailingslashit( Metadata::resource_url() ), trailingslashit( Metadata::resource_url() ) ) as $resource ) {
			$this->assertSame( 200, $this->get( $this->query( array( 'resource' => $resource ) ) )->status, $resource );
		}
	}

	public function test_purge_removes_expired_rows_when_a_code_is_issued(): void {
		global $wpdb;
		AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array() );
		$aged = (string) $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$past = substr( $aged, 0, strrpos( $aged, '_' ) + 1 ) . ( time() - 1 );
		$wpdb->update( $wpdb->options, array( 'option_name' => $past ), array( 'option_name' => $aged ) ); // phpcs:ignore WordPress.DB

		AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array() );
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$this->assertCount( 1, $names );
		$this->assertNotContains( $past, $names );
	}

	public function test_cimd_client_completes_allow(): void {
		$this->set_fetcher(
			function ( string $url ) {
				++$this->fetches;
				return array(
					'body' => (string) wp_json_encode(
						array(
							'client_id'     => $url,
							'client_name'   => 'Doc App',
							'redirect_uris' => array( self::REDIRECT ),
						)
					),
					'type' => 'application/json',
				);
			}
		);
		$q = $this->redirected( $this->decide( 'allow', array( 'client_id' => self::CIMD_URL ) ) );
		$this->assertSame( 1, $this->fetches );
		$this->assertSame( array( 'code', 'state', 'iss' ), array_keys( $q ) );
		$this->assertSame( 'st/a+te=1&x', $q['state'] );
		$this->assertSame( Metadata::issuer(), $q['iss'] );
		$this->assertIsArray( AuthCodes::redeem( $q['code'], self::CIMD_URL, self::REDIRECT, self::VERIFIER, null ) );
	}

	public function test_post_needs_this_sites_own_origin(): void {
		$scheme = (string) wp_parse_url( home_url(), PHP_URL_SCHEME );
		$cases  = array(
			'missing'      => null,
			'null'         => 'null',
			'foreign'      => 'https://evil.example',
			'other port'   => self::own_origin( 1 ),
			'other scheme' => preg_replace( '#^https?#', 'https' === $scheme ? 'http' : 'https', self::own_origin() ),
			'with a path'  => self::own_origin() . '/',
		);
		foreach ( $cases as $label => $origin ) {
			list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
			$r                      = $this->post( $post + array( 'decision' => 'allow' ), $cookies, null, $origin );
			$this->assertSame( 403, $r->status, $label );
			$this->assertArrayNotHasKey( 'Location', $r->headers, $label );
			// Refused before the stored request is touched: the same page still works from the right origin.
			$this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies, null, strtoupper( self::own_origin() ) ) );
		}
	}

	public function test_absent_resource_binds_the_default_and_a_different_one_fails_redeem(): void {
		$q = $this->redirected( $this->decide( 'allow', array( 'resource' => null ) ) );
		$this->assertIsArray( AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null ) );

		$q = $this->redirected( $this->decide( 'allow', array( 'resource' => null ) ) );
		$this->assertIsArray( AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, Metadata::resource_url() . '/' ) );

		$q   = $this->redirected( $this->decide( 'allow' ) );
		$err = AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, 'https://other.example.org/mcp' );
		$this->assertWPError( $err );
		$this->assertSame( 'invalid_grant', $err->get_error_code() );

		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', 'https://other.example.org/mcp', $this->editor, array() );
		$this->assertWPError( AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null ), 'A code for another resource does not redeem for the default.' );
	}

	public function test_a_second_consent_page_leaves_the_first_working(): void {
		list( $post_a, $cookies_a ) = $this->form( $this->get( $this->query( array( 'state' => 'a' ) ) ) );
		list( $post_b, $cookies_b ) = $this->form( $this->get( $this->query( array( 'state' => 'b' ) ) ) );
		$this->assertNotSame( array_keys( $cookies_a ), array_keys( $cookies_b ) );
		// The browser holds both cookies.
		$jar = $cookies_a + $cookies_b;
		$this->assertSame( 'a', $this->redirected( $this->post( $post_a + array( 'decision' => 'allow' ), $jar ) )['state'] );
		$this->assertSame( 'b', $this->redirected( $this->post( $post_b + array( 'decision' => 'allow' ), $jar ) )['state'] );
	}

	public function test_a_code_that_cannot_be_stored_sends_server_error(): void {
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$break                  = static fn( $q ) => str_starts_with( $q, 'INSERT' ) && str_contains( $q, 'aiwm_code_' ) ? 'SELECT broken(' : $q;
		add_filter( 'query', $break );
		global $wpdb;
		$wpdb->suppress_errors( true );
		$q = $this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) );
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $break );
		$this->assertSame( 'server_error', $q['error'] );
		$this->assertArrayNotHasKey( 'code', $q );
		$this->assertSame( 'st/a+te=1&x', $q['state'] );
		$this->assertSame( Metadata::issuer(), $q['iss'] );
	}

	public function test_purge_leaves_options_of_another_shape_alone(): void {
		global $wpdb;
		$past = time() - 1;
		foreach ( array( 'aiwm_code_word_' . $past, 'aiwm_code_' . str_repeat( 'a', 63 ) . '_' . $past ) as $name ) {
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => 'x',
					'autoload'     => 'off',
				)
			); // phpcs:ignore WordPress.DB
		}
		$aged = 'aiwm_code_' . str_repeat( 'b', 64 ) . '_' . $past;
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $aged,
				'option_value' => '{}',
				'autoload'     => 'off',
			)
		); // phpcs:ignore WordPress.DB

		$this->assertSame( 1, \AIWithMe\OAuth\OneTime::purge( 'code' ) );
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\\_code\\_%'" ); // phpcs:ignore WordPress.DB
		$this->assertContains( 'aiwm_code_word_' . $past, $left );
		$this->assertNotContains( $aged, $left );
	}

	public function test_route_serves_only_the_consent_address(): void {
		$route = fn( string $uri, array $get = array() ) => Consent::route(
			array(
				'REQUEST_URI'    => $uri,
				'REQUEST_METHOD' => 'GET',
			),
			$get,
			array(),
			array(),
			0
		);
		foreach ( array( '/other', '/wp-json/ai-with-me/v1/x', '/ai-with-me-connect-x', '/blog/ai-with-me-connect' ) as $uri ) {
			$this->assertNull( $route( $uri ), $uri );
			$this->assertNull( $route( $uri . '?aiwm_connect=1', array( 'aiwm_connect' => '1' ) ), $uri . ' with the query var' );
		}
		foreach ( array( '/ai-with-me-connect', '/ai-with-me-connect/' ) as $uri ) {
			$this->assertInstanceOf( Reply::class, $route( $uri ), $uri );
		}

		// The home page with the query var, unslashed, with the query var left out of the request.
		$this->set_permalink_structure( '' );
		$r = $route(
			'/?aiwm_connect=1',
			array(
				'aiwm_connect' => '1',
				'client_id'    => $this->client_id,
				'state'        => "it\\'s",
			)
		);
		$this->assertSame( 302, $r->status );
		parse_str( (string) wp_parse_url( $r->headers['Location'], PHP_URL_QUERY ), $login );
		$this->assertSame( Consent::url() . '&client_id=' . $this->client_id . '&state=it%27s', $login['redirect_to'] );
		$this->assertNull( $route( '/index.php/other?aiwm_connect=1', array( 'aiwm_connect' => '1' ) ) );
	}

	public function test_state_comes_back_byte_for_byte(): void {
		foreach ( array( "\xff\xfe raw", 'é ☃ & = + / ? # %20 ;', str_repeat( 's', Consent::MAX_STATE ) ) as $state ) {
			$q = $this->redirected( $this->decide( 'allow', array( 'state' => $state ) ) );
			$this->assertSame( $state, $q['state'] );
		}
		$r = $this->get( $this->query( array( 'state' => str_repeat( 's', Consent::MAX_STATE + 1 ) ) ) );
		$this->assertSame( 400, $r->status );
		$this->assertArrayNotHasKey( 'Location', $r->headers );
	}
}
