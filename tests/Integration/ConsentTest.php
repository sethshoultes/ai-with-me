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
use AIWithMe\OAuth\Levels;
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

	/**
	 * A POST from the browser; $origin is the Origin header, the site's own unless given. The role is the suggested
	 * author unless $post names one; a null role sends none.
	 */
	private function post( array $post, array $cookies, ?int $user = null, ?string $origin = 'own' ): Reply {
		wp_set_current_user( $user ?? $this->editor );
		$post = array_filter( $post + array( 'role' => 'author' ), static fn( $v ) => null !== $v );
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
		unset( $GLOBALS['wp_styles'] ); // A fresh request's asset list, as the page has in production.

		$r = $this->get( $this->query( array( 'client_id' => $named ) ) );
		$this->assertSame( 200, $r->status );
		$this->assertStringStartsWith( 'text/html', $r->headers['Content-Type'] );
		$this->assertStringStartsWith( '<!DOCTYPE html>', $r->body );
		$this->assertStringContainsString( '</html>', $r->body );
		// The page's CSS is printed by WordPress's printer, in the head, and the page carries no other style or script (#308).
		$head = strstr( $r->body, '</head>', true );
		$this->assertMatchesRegularExpression( "#<link rel=['\"]stylesheet['\"] id=['\"]aiwm-consent-css['\"] href=['\"][^'\"]+/assets/consent\\.css\\?ver=" . preg_quote( \AIWithMe\Plugin::VERSION, '#' ) . "['\"]#", $head );
		$this->assertSame( 1, preg_match_all( '#<link\b#', $r->body ) );
		$this->assertSame( 0, preg_match_all( '#<style\b|<script\b#', $r->body ) );
		$this->assertStringStartsWith( 'body{margin:0;background:#fff;', (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/consent.css' ) );
		$this->assertSame( "frame-ancestors 'none'", $r->headers['Content-Security-Policy'] );
		$this->assertStringContainsString( 'A &amp; B &quot;Q&quot;', $r->body );
		$this->assertStringNotContainsString( '<img src=x', $r->body );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $r->body );
		$this->assertStringContainsString( 'claude.ai', $r->body );
		$this->assertStringNotContainsString( 'st/a+te', $r->body, 'The state never reaches the page.' );
	}

	public function test_page_names_the_app_the_site_and_the_signed_in_person(): void {
		wp_update_user(
			array(
				'ID'           => $this->editor,
				'display_name' => 'Pat Smith',
			)
		);
		$body = $this->get( $this->query() )->body;
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertStringContainsString( '<h1>Example App wants to work on<br>' . $host . '</h1>', $body );
		$this->assertStringContainsString( '<p class="who">Signed in as Pat Smith. <a href="', $body );
		$this->assertStringContainsString( '<div class="mark" aria-hidden="true">E</div>', $body );
		$this->assertStringNotContainsString( 'class="as-box"', $body, 'the old Connecting as box is gone' );
		$this->assertStringNotContainsString( esc_html( get_userdata( $this->editor )->user_email ), $body, 'no email is shown' );
	}

	public function test_not_you_signs_out_and_returns_to_the_same_request(): void {
		$query = $this->query( array( 'state' => substr( str_pad( 'st/a+te=1&x%', Consent::MAX_STATE, '/+%' ), 0, Consent::MAX_STATE ) ) );
		$body  = $this->get( $query )->body;
		$this->assertSame( 1, preg_match( '/<a href="([^"]+)">Not you\?<\/a>/', $body, $m ) );
		$href = wp_specialchars_decode( $m[1] );
		parse_str( (string) wp_parse_url( $href, PHP_URL_QUERY ), $logout );
		$this->assertSame( 'logout', $logout['action'] );
		$this->assertNotEmpty( $logout['_wpnonce'] );
		$this->assertStringStartsWith( Consent::url() . '?', $logout['redirect_to'] );
		parse_str( (string) wp_parse_url( $logout['redirect_to'], PHP_URL_QUERY ), $back );
		foreach ( array( 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method' ) as $key ) {
			$this->assertSame( $query[ $key ], $back[ $key ], $key );
		}
	}

	public function test_page_lists_core_features_and_says_publishing_follows_the_choice(): void {
		$r = $this->get( $this->query() );
		foreach ( Features::listed() as $feature ) {
			$this->assertTrue( $feature['core'] );
			$this->assertStringContainsString( '<strong>' . esc_html( $feature['label'] ) . '</strong>: ' . esc_html( $feature['consent'] ), $r->body );
		}
		$this->assertCount( 5, Features::listed() );
		$this->assertStringContainsString( 'AI With Me&#039;s own features publish only when what you pick above includes publishing, and they never delete posts.', $r->body );
		$this->assertStringNotContainsString( '(from ', $r->body, 'core features name no plugin' );
		// Core's own destructive tools get core's wording too, in one line that names them.
		$line = self::destructive_line( $r->body );
		$this->assertStringStartsWith( 'These can change or remove what is already on your site: ', $line );
		$this->assertStringContainsString( 'Update draft post', $line );
		$this->assertStringNotContainsString( 'Create draft post', $line );
		$this->assertStringContainsString( 'Only allow this if you just started connecting an AI app yourself.', $r->body );
		$this->assertStringContainsString( 'value="allow"', $r->body );
		// The decline button says Deny, as the cloud's Allow screen does; the value the handler reads is still "cancel".
		$this->assertStringContainsString( '<button type="submit" name="decision" value="cancel" class="cancel">Deny</button>', $r->body );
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
		$this->assertStringContainsString( 'Forget a note', self::destructive_line( $on ) );
		$this->assertStringNotContainsString( 'Remember a', self::destructive_line( $on ) );
	}

	/** #399 (Fable): Let it publish gates only AI With Me's own publishing, so with an add-on listed and a role that
	 * publishes open, the page says the add-on's features can publish as soon as such a role is picked. */
	public function test_an_addon_listed_with_a_publishing_role_open_says_it_can_publish(): void {
		$line = 'Add-on features listed under What it can use can publish as soon as you pick a role that publishes.';
		$this->assertStringNotContainsString( $line, $this->get( $this->query() )->body, 'core only: no add-on line' );
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		$this->assertStringContainsString( 'under <strong>Your AI apps</strong>. ' . $line . '</p></fieldset>', $this->get( $this->query() )->body );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->assertStringNotContainsString( $line, $this->get( $this->query(), $contributor )->body, 'no role that publishes is open' );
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
		$code      = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, $abilities, \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
		global $wpdb;
		$stored = (string) $wpdb->get_var( "SELECT GROUP_CONCAT(option_name, option_value) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$this->assertStringContainsString( hash( 'sha256', $code ), $stored );
		$this->assertStringNotContainsString( $code, $stored, 'Only the hash is stored.' );

		$redeemed = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertEqualsWithDelta( microtime( true ), $redeemed['issued_at'], 5.0, 'the issue time travels with the code' );
		unset( $redeemed['issued_at'] );
		$this->assertSame(
			array(
				'user_id'       => $this->editor,
				'scope'         => 'site',
				'abilities'     => $abilities,
				'role'          => 'editor',
				'memory_levels' => array( 'public', 'private' ),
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
			$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
			$this->assertWPError( AuthCodes::redeem( $code, ...$args, ...array( null ) ), (string) $i );
			// A failed attempt still uses the code up.
			$this->assertWPError( AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null ), (string) $i );
		}
		$this->assertWPError( AuthCodes::redeem( 'no-such-code', $this->client_id, self::REDIRECT, self::VERIFIER, null ) );
	}

	public function test_code_expires_after_60_seconds(): void {
		$this->assertSame( 60, AuthCodes::TTL );
		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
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
		AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
		$aged = (string) $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$past = substr( $aged, 0, strrpos( $aged, '_' ) + 1 ) . ( time() - 1 );
		$wpdb->update( $wpdb->options, array( 'option_name' => $past ), array( 'option_name' => $aged ) ); // phpcs:ignore WordPress.DB

		AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', Metadata::resource_url(), $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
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

		$code = AuthCodes::issue( $this->client_id, self::REDIRECT, self::challenge(), 'site', 'https://other.example.org/mcp', $this->editor, array(), \AIWithMe\OAuth\Ceiling::highest( $this->editor ) );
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

	// The role ceiling (#107).

	/** The one line above the buttons naming the destructive tools (#399), or '' when there is none. */
	private static function destructive_line( string $body ): string {
		return 1 === preg_match( '#<p class="destructive">([^<]*)</p>#', $body, $m ) ? $m[1] : '';
	}

	/** @return array<string,array{checked: bool, disabled: bool}> Each role radio on a page, by value. */
	private static function radios( string $body ): array {
		preg_match_all( '/<input type="radio" name="role" value="([a-z]+)"( checked=\'checked\')?( disabled=\'disabled\')?>/', $body, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $r ) {
			$out[ $r[1] ] = array(
				'checked'  => '' !== ( $r[2] ?? '' ),
				'disabled' => '' !== ( $r[3] ?? '' ),
			);
		}
		return $out;
	}

	public function test_the_page_offers_four_ceilings_preselects_author_and_disables_those_above_the_person(): void {
		$body = $this->get( $this->query() )->body;
		$this->assertStringContainsString( '<legend>Example App may</legend>', $body );
		foreach ( array( 'Write drafts', 'You publish them', 'Publish its own posts', 'Like an Author', 'Edit anything', 'Like an Editor', 'Everything I can do', 'Like an Administrator' ) as $text ) {
			$this->assertStringContainsString( $text, $body );
		}
		$no  = array(
			'checked'  => false,
			'disabled' => false,
		);
		$yes = array_merge( $no, array( 'checked' => true ) );
		$up  = array_merge( $no, array( 'disabled' => true ) );
		// An editor: administrator is above them.
		$this->assertSame( array( 'drafts' => $no, 'author' => $yes, 'editor' => $no, 'administrator' => $up ), self::radios( $body ) );
		$this->assertSame( 1, substr_count( $body, '(above your own role)' ) );

		// An administrator may pick any; a contributor only drafts, which is then the one chosen.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( array( 'drafts' => $no, 'author' => $yes, 'editor' => $no, 'administrator' => $no ), self::radios( $this->get( $this->query(), $admin )->body ) );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$drafts_only = $this->get( $this->query(), $contributor )->body;
		$this->assertSame( array( 'drafts' => $yes, 'author' => $up, 'editor' => $up, 'administrator' => $up ), self::radios( $drafts_only ) );
		// #397: it acts on its own under any choice; the publishing line only where a role that publishes is open, and
		// scoped to AI With Me's own publishing (#399, Fable: Let it publish gates only its own Publish tools).
		$this->assertStringContainsString( '<p class="help">It does what you pick here on its own, without asking you each time. AI With Me&#039;s own publishing stays off until you press <strong>Let it publish</strong> under <strong>Your AI apps</strong>.</p></fieldset>', $body );
		$this->assertStringNotContainsString( 'time. Publishing stays off', $body, 'never the unscoped sentence' );
		$this->assertStringContainsString( '<p class="help">It does what you pick here on its own, without asking you each time.</p></fieldset>', $drafts_only );
	}

	/** #399 (the designer): the destructive tools and the warning are the lines to read before Allow, so they sit above the
	 * buttons, out of the closed details; the features and "Sends you back to" stay inside. */
	public function test_the_destructive_line_and_the_warning_sit_above_the_buttons_out_of_the_details(): void {
		$body    = $this->get( $this->query() )->body;
		$details = strpos( $body, '<details><summary>What it can use</summary>' );
		$closed  = strpos( $body, '</details>' );
		$buttons = strpos( $body, '<div class="buttons">' );
		$this->assertNotFalse( $details );
		$this->assertGreaterThan( strpos( $body, '</fieldset>' ), $details );
		$this->assertLessThan( $closed, strpos( $body, 'Sends you back to' ) );
		$this->assertLessThan( $closed, strpos( $body, '<ul class="features">' ) );
		foreach ( array( '<p class="destructive">These can change or remove what is already on your site: ', '<p class="warn">Only allow this if you just started connecting an AI app yourself.</p>' ) as $line ) {
			$at = strpos( $body, $line );
			$this->assertGreaterThan( $closed, $at, $line );
			$this->assertLessThan( $buttons, $at, $line );
		}
		$this->assertStringNotContainsString( '<li class="destructive">', $body, 'no copy left inside the details' );
	}

	public function test_memory_is_promised_only_when_a_feature_that_keeps_notes_is_on(): void {
		$this->assertStringNotContainsString( 'also gets your memory', $this->get( $this->query() )->body );
		$this->assertStringContainsString( '<p class="later">To take this back, open AI With Me, then <strong>Your AI apps</strong>, and press Disconnect next to Example App. It ends its access to this site right away.</p>', $this->get( $this->query() )->body );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$this->assertStringContainsString( '<p class="later">Example App also gets your memory: it can read and save notes. To take this back, open AI With Me, then <strong>Your AI apps</strong>, and press Disconnect next to Example App. It ends its access to this site right away.</p>', $this->get( $this->query() )->body );
	}

	public function test_allow_carries_the_chosen_ceiling_to_the_code(): void {
		foreach ( array( 'drafts', 'author', 'editor' ) as $role ) {
			list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
			$q                      = $this->redirected( $this->post( $post + array( 'decision' => 'allow', 'role' => $role ), $cookies ) );
			$this->assertSame( $role, AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null )['role'] );
		}
	}

	public function test_a_missing_unknown_or_higher_ceiling_is_refused_stores_nothing_and_shows_the_page_again(): void {
		global $wpdb;
		$codes = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		foreach ( array( null, '', 'Author', 'superuser', array( 'author' ), 'administrator' ) as $role ) {
			$r = $this->post( $post + array( 'decision' => 'allow', 'role' => $role ), $cookies );
			$this->assertSame( 400, $r->status, (string) wp_json_encode( $role ) );
			$this->assertArrayNotHasKey( 'Location', $r->headers );
			$this->assertStringContainsString( '<p class="error" role="alert">Choose what Example App may do. It cannot be given more than your own role allows.</p>', $r->body );
			$this->assertSame( 4, count( self::radios( $r->body ) ), 'the choice is shown again' );
			$this->assertSame( 0, $codes() );
		}
		// The other direction: the same request, still unused, takes an allowed ceiling.
		$q = $this->redirected( $this->post( $post + array( 'decision' => 'allow', 'role' => 'editor' ), $cookies ) );
		$this->assertSame( 'editor', AuthCodes::redeem( $q['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null )['role'] );
	}

	public function test_a_refused_ceiling_still_needs_the_cookie_and_the_same_person(): void {
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$higher                 = $post + array( 'decision' => 'allow', 'role' => 'administrator' );
		$this->assertSame( 403, $this->post( $higher, array() )->status );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( 403, $this->post( $higher, $cookies, $other )->status );
		$this->assertSame( 400, $this->post( $higher, $cookies )->status );
	}

	public function test_a_refused_ceiling_is_not_shown_again_once_the_features_changed(): void {
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->switch_feature( 'images', false );
		$r = $this->post( $post + array( 'decision' => 'allow', 'role' => 'administrator' ), $cookies );
		$this->assertSame( 400, $r->status );
		$this->assertStringContainsString( 'invalid_request', $r->body );
		$this->assertSame( array(), self::radios( $r->body ) );
	}

	public function test_cancel_needs_no_ceiling(): void {
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$q                      = $this->redirected( $this->post( $post + array( 'decision' => 'cancel', 'role' => null ), $cookies ) );
		$this->assertSame( 'access_denied', $q['error'] );
	}

	/** #228: the Allow screen is the one place an app's access is chosen, and the next one starts from that choice. */
	public function test_allowing_remembers_the_choice_for_the_next_allow_screen(): void {
		$checked = static fn( string $body ) => array_keys( array_filter( self::radios( $body ), static fn( $r ) => $r['checked'] ) );
		$first = $this->get( $this->query() )->body;
		$this->assertSame( array( 'author' ), $checked( $first ), 'control: nothing chosen yet' );
		$this->assertStringContainsString( 'Like an Author, the lowest role that publishes</span>', $first, 'it says why (#188)' );
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->assertArrayHasKey( 'code', $this->redirected( $this->post( array( 'role' => 'drafts' ) + $post + array( 'decision' => 'allow' ), $cookies ) ) );
		$this->assertSame( 'drafts', get_user_meta( $this->editor, 'aiwm_allow_default', true ) );
		$next = $this->get( $this->query() )->body;
		$this->assertSame( array( 'drafts' ), $checked( $next ), 'the next Allow screen starts from it' );
		$this->assertStringNotContainsString( 'the lowest role that publishes', $next, 'their own choice needs no reason' );
		// A refused answer and a cancel change nothing.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->assertSame( 400, $this->post( array( 'role' => 'administrator' ) + $post + array( 'decision' => 'allow' ), $cookies )->status );
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->redirected( $this->post( array( 'role' => 'editor' ) + $post + array( 'decision' => 'cancel' ), $cookies ) );
		$this->assertSame( 'drafts', get_user_meta( $this->editor, 'aiwm_allow_default', true ) );
	}

	public function test_the_allow_screen_preselects_the_saved_default_only_while_it_is_allowed(): void {
		$checked = static fn( string $body ) => array_keys( array_filter( self::radios( $body ), static fn( $r ) => $r['checked'] ) );
		update_user_meta( $this->editor, 'aiwm_allow_default', 'editor' );
		$this->assertSame( array( 'editor' ), $checked( $this->get( $this->query() )->body ) );
		update_user_meta( $this->editor, 'aiwm_allow_default', 'drafts' );
		$this->assertSame( array( 'drafts' ), $checked( $this->get( $this->query() )->body ) );
		// Above the person, or not a ceiling: back to author.
		foreach ( array( 'administrator', 'superuser', '' ) as $bad ) {
			update_user_meta( $this->editor, 'aiwm_allow_default', $bad );
			$this->assertSame( array( 'author' ), $checked( $this->get( $this->query() )->body ), $bad );
		}
		// A default that later outranks the person (demoted) is not preselected either.
		update_user_meta( $this->editor, 'aiwm_allow_default', 'editor' );
		( new WP_User( $this->editor ) )->set_role( 'author' );
		$this->assertSame( array( 'author' ), $checked( $this->get( $this->query() )->body ) );
		// The preselection is never what the server trusts: a higher posted role is still refused.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->assertSame( 400, $this->post( $post + array( 'decision' => 'allow', 'role' => 'editor' ), $cookies )->status );
	}

	public function test_the_allow_screen_never_tells_an_outside_user_settings_can_be_turned_on(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( Features::OPTION, array( Features::switch_key( 'settings' ) => true ) + (array) get_option( Features::OPTION, array() ) );
		$line = 'unless you turn that on for it later';
		$this->assertStringContainsString( $line, $this->get( $this->query(), $admin )->body, 'control: an administrator is told' );
		$seen = array();
		$mark = static function ( $flag, $user_id, $client_id ) use ( &$seen ) {
			$seen = array( $user_id, $client_id );
			return true;
		};
		add_filter( 'aiwm_grant_outside', $mark, 10, 3 );
		$body = $this->get( $this->query(), $admin )->body;
		remove_filter( 'aiwm_grant_outside', $mark, 10 );
		$this->assertStringNotContainsString( $line, $body, 'an outside user (#97) is not' );
		$this->assertSame( array( $admin, $this->client_id ), $seen );
	}

	// "<App> can see": the memory levels (#113 slice 1, Public and Private only).

	/** @return array<string,bool> Each level checkbox on a page, by value: whether it is checked. */
	private static function level_boxes( string $body ): array {
		preg_match_all( '/<input type="checkbox" name="levels\[\]" value="([a-z]+)"( checked=\'checked\')?>/', $body, $m, PREG_SET_ORDER );
		return array_combine( array_column( $m, 1 ), array_map( static fn( $r ) => '' !== ( $r[2] ?? '' ), $m ) );
	}

	/** Shows the page, allows with $levels (null sends none), and returns the redirect's query or the reply. */
	private function allow_with( ?array $levels, string $role = 'author' ): Reply {
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$post                  += array(
			'decision' => 'allow',
			'role'     => $role,
		);
		if ( null !== $levels ) {
			$post['levels'] = $levels;
		}
		return $this->post( $post, $cookies );
	}

	private function levels_of( Reply $r ): array {
		return AuthCodes::redeem( $this->redirected( $r )['code'], $this->client_id, self::REDIRECT, self::VERIFIER, null )['memory_levels'];
	}

	public function test_can_see_shows_public_ticked_and_private_unticked_only_with_the_memory_feature(): void {
		$off = $this->get( $this->query() )->body;
		$this->assertSame( array(), self::level_boxes( $off ) );
		$this->assertStringNotContainsString( 'can see', $off );

		$this->memory_feature();
		$body = $this->get( $this->query() )->body;
		$this->assertSame(
			array(
				'public'  => true,
				'private' => false,
			),
			self::level_boxes( $body )
		);
		$this->assertStringContainsString( '<fieldset class="levels"><legend>Example App can see</legend><p class="help">Your notes have levels. Pick which ones this app reads and writes.</p>', $body );
		$this->assertStringContainsString( 'Things any of your AIs may know', $body );
		$this->assertStringContainsString( 'Personal notes. Off unless you trust this app.', $body );
		$this->assertStringNotContainsString( 'Team', $body );
		$this->assertStringNotContainsString( 'also gets your memory', $body, 'the block replaces the memory line' );
		$this->assertStringContainsString( '</fieldset><p class="later">To take this back, open AI With Me, then <strong>Your AI apps</strong>, and press Disconnect next to Example App. It ends its access to this site right away.</p>', $body );
		$this->assertGreaterThan( strpos( $body, '<legend>Example App may</legend>' ), strpos( $body, '<legend>Example App can see</legend>' ) );
	}

	public function test_team_is_offered_unticked_only_while_team_memory_is_on(): void {
		$this->memory_feature();
		add_filter( Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
		$body = $this->get( $this->query() )->body;
		$this->assertSame(
			array(
				'public'  => true,
				'private' => false,
				'team'    => false,
			),
			self::level_boxes( $body ),
			'Team is offered, and starts unticked'
		);
		$this->assertStringContainsString( 'Notes and skills your whole team shares on this site.', $body );
		$this->assertSame( array( 'public', 'team' ), $this->levels_of( $this->allow_with( array( 'team', 'public' ) ) ) );
		$r = $this->allow_with( array( 'secret' ) );
		$this->assertStringContainsString( 'Choose what Example App can see: Public, Private, Team or a mix.', $r->body );

		remove_all_filters( Levels::KNOWN_FILTER );
		$this->assertSame( array( 'public', 'private' ), array_keys( self::level_boxes( $this->get( $this->query() )->body ) ), 'off: no Team' );
		$this->assertSame( 400, $this->allow_with( array( 'team' ) )->status, 'off: a posted Team is refused' );
	}

	public function test_allow_carries_the_ticked_levels_to_the_code(): void {
		$this->memory_feature();
		$this->assertSame( array( 'public' ), $this->levels_of( $this->allow_with( array( 'public' ) ) ) );
		$this->assertSame( array( 'public', 'private' ), $this->levels_of( $this->allow_with( array( 'private', 'public', 'private' ) ) ) );
		$this->assertSame( array( 'private' ), $this->levels_of( $this->allow_with( array( 'private' ) ) ) );
	}

	public function test_unknown_team_shared_or_nested_levels_are_refused_and_store_nothing(): void {
		global $wpdb;
		$this->memory_feature();
		$codes = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$post                  += array(
			'decision' => 'allow',
			'role'     => 'author',
		);
		foreach ( array( array( 'team' ), array( 'public', 'shared' ), array( 'secret' ), array( array( 'public' ) ), 'public' ) as $bad ) {
			$sent = null === $bad ? $post : $post + array( 'levels' => $bad );
			$r    = $this->post( $sent, $cookies );
			$this->assertSame( 400, $r->status, (string) wp_json_encode( $bad ) );
			$this->assertStringContainsString( '<p class="error" role="alert">Choose what Example App can see: Public, Private or both.</p>', $r->body );
			$this->assertSame( 2, count( self::level_boxes( $r->body ) ), 'the choice is shown again' );
			$this->assertSame( 0, $codes() );
		}
		// The other direction: the same request, still unused, takes known levels.
		$this->assertSame( array( 'private' ), $this->levels_of( $this->post( $post + array( 'levels' => array( 'private' ) ), $cookies ) ) );
	}

	public function test_with_tasks_and_no_memory_can_see_is_offered_and_carries_only_the_ticked_levels(): void {
		$this->tasks_feature();
		$this->assertSame(
			array(
				'public'  => true,
				'private' => false,
			),
			self::level_boxes( $this->get( $this->query() )->body )
		);
		$this->assertSame( array( 'private' ), $this->levels_of( $this->allow_with( array( 'private' ) ) ) );
		$this->assertSame( array( 'public' ), $this->levels_of( $this->allow_with( array( 'public' ) ) ), 'never a level the person did not tick' );
	}

	public function test_with_tasks_and_no_memory_the_allow_screen_speaks_of_tasks_and_offers_no_team(): void {
		$this->tasks_feature();
		add_filter( Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
		$body = $this->get( $this->query() )->body;
		$this->assertSame( array( 'public', 'private' ), array_keys( self::level_boxes( $body ) ), 'no Team box without Memory' );
		$this->assertStringContainsString( 'Your tasks have levels. Pick which ones this app reads and writes.', $body );
		$this->assertStringContainsString( 'Personal tasks. Off unless you trust this app.', $body );
		$this->assertStringContainsString( 'Tasks any of your AIs may see.', $body );
		$box = substr( $body, (int) strpos( $body, '<fieldset class="levels">' ) );
		$this->assertStringNotContainsString( 'notes', substr( $box, 0, (int) strpos( $box, '</fieldset>' ) ), 'the levels box speaks only of tasks' );
		$this->assertSame( 400, $this->allow_with( array( 'team' ) )->status, 'a posted Team is refused' );
		$this->assertSame( array( 'private' ), $this->levels_of( $this->allow_with( array( 'private' ) ) ) );
	}

	public function test_with_memory_too_the_allow_screen_keeps_its_notes_words_and_team(): void {
		$this->memory_feature();
		$this->tasks_feature();
		add_filter( Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
		$body = $this->get( $this->query() )->body;
		$this->assertSame( array( 'public', 'private', 'team' ), array_keys( self::level_boxes( $body ) ) );
		$this->assertStringContainsString( 'Your notes have levels. Pick which ones this app reads and writes.', $body );
		$this->assertSame( array( 'team' ), $this->levels_of( $this->allow_with( array( 'team' ) ) ) );
	}

	public function test_without_the_memory_feature_posted_levels_are_ignored_and_the_code_holds_public(): void {
		$this->assertSame( Levels::DEFAULT, $this->levels_of( $this->allow_with( array( 'team', 'private' ) ) ) );
		$this->assertSame( Levels::DEFAULT, $this->levels_of( $this->allow_with( null ) ) );
	}

	public function test_a_refused_level_still_needs_the_cookie_and_cancel_needs_no_levels(): void {
		$this->memory_feature();
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$bad                    = $post + array(
			'decision' => 'allow',
			'role'     => 'author',
			'levels'   => array( 'team' ),
		);
		$this->assertSame( 403, $this->post( $bad, array() )->status );
		$this->assertSame( 'access_denied', $this->redirected( $this->post( $post + array( 'decision' => 'cancel' ), $cookies ) )['error'] );
		$this->assertSame( 403, $this->post( $bad, $cookies )->status, 'cancel used the request up' );
	}

	public function test_no_levels_ticked_is_refused_with_its_one_line_and_stores_nothing(): void {
		global $wpdb;
		$this->memory_feature();
		$codes = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$post                  += array(
			'decision' => 'allow',
			'role'     => 'author',
		);
		foreach ( array( 'none sent' => $post, 'empty list' => $post + array( 'levels' => array() ) ) as $label => $sent ) {
			$r = $this->post( $sent, $cookies );
			$this->assertSame( 400, $r->status, $label );
			$this->assertSame( 1, substr_count( $r->body, '<p class="error" role="alert">' ), $label );
			$this->assertStringContainsString( '<p class="error" role="alert">Pick at least one, or leave this app without memory by disconnecting it.</p>', $r->body, $label );
			$this->assertSame( 2, count( self::level_boxes( $r->body ) ), 'the choice is shown again' );
			$this->assertSame( 0, $codes() );
		}
		// The other direction: one ticked level is accepted on the same request.
		$this->assertSame( array( 'public' ), $this->levels_of( $this->post( $post + array( 'levels' => array( 'public' ) ), $cookies ) ) );
	}

	public function test_an_answer_whose_request_changed_between_its_read_and_its_take_is_refused(): void {
		global $wpdb;
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$codes                  = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_code\_%'" ); // phpcs:ignore WordPress.DB
		$finds                  = 0;
		// Another answer lands between decide()'s read and its take: the stored request now holds another cookie.
		$race = static function ( $q ) use ( $wpdb, &$finds ) {
			if ( str_starts_with( $q, 'SELECT option_name, option_value' ) && str_contains( $q, 'consent' ) && 2 === ++$finds ) {
				// Its columns in another order than OneTime's, so this filter does not count it.
				$row  = $wpdb->get_row( "SELECT option_value, option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\_consent\_%'", ARRAY_A ); // phpcs:ignore WordPress.DB
				$data = json_decode( $row['option_value'], true );
				$data['cookie_hash'] = hash( 'sha256', 'someone else' );
				$wpdb->update( $wpdb->options, array( 'option_value' => (string) wp_json_encode( $data ) ), array( 'option_name' => $row['option_name'] ) ); // phpcs:ignore WordPress.DB
			}
			return $q;
		};
		add_filter( 'query', $race );
		try {
			$r = $this->post( $post + array( 'decision' => 'allow' ), $cookies );
		} finally {
			remove_filter( 'query', $race );
		}
		$this->assertSame( 2, $finds, 'the read, then the take' );
		$this->assertSame( 403, $r->status );
		$this->assertArrayNotHasKey( 'Location', $r->headers );
		$this->assertSame( 0, $codes() );

		// The other direction: an untouched request is accepted.
		list( $post, $cookies ) = $this->form( $this->get( $this->query() ) );
		$this->assertArrayHasKey( 'code', $this->redirected( $this->post( $post + array( 'decision' => 'allow' ), $cookies ) ) );
	}
}
