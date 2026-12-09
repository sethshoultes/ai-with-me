<?php
/**
 * The consent page: the OAuth authorization endpoint, a standalone front-end page so the normal login cookie works.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Features;
use AIWithMe\Http\Reply;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Consent {

	public const PATH      = '/ai-with-me-connect';
	public const QUERY_VAR = 'aiwm_connect';

	private const COOKIE     = 'aiwm_consent';
	private const KIND       = 'consent';
	private const TTL        = 600;
	private const CAPABILITY = 'edit_posts';

	/** Longest state accepted, in bytes, so a request cannot make us store an arbitrarily large row. */
	public const MAX_STATE = 2048;

	/** Authorization request parameters that must be strings when present. */
	private const FIELDS = array( 'client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' );

	/** The consent page URL: a path where rewrites reach WordPress, else a query var (plain and index permalinks). */
	public static function url(): string {
		global $wp_rewrite;
		if ( ! $wp_rewrite->using_mod_rewrite_permalinks() ) {
			return add_query_arg( self::QUERY_VAR, '1', home_url( '/' ) );
		}
		return home_url( self::PATH );
	}

	/** Signs the person out and returns to the same consent request, so the next sign-in can be another account. */
	public static function switch_url( array $query ): string {
		return wp_logout_url( self::with_query( self::url(), $query ) );
	}

	/** On parse_request at priority 1: answers a request for the consent page and stops. */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- reply() checks the nonce and every value it uses.
		$reply = self::route( $_SERVER, $_GET, $_POST, $_COOKIE, get_current_user_id() );
		if ( null !== $reply ) {
			$reply->send();
		}
	}

	/**
	 * The reply to a request for the consent page, or null for any other request: the consent path, or the query var
	 * at the home page (where url() puts it). Takes the superglobals as WordPress leaves them, slashed.
	 *
	 * @param array<string,mixed> $server  $_SERVER.
	 * @param array<string,mixed> $get     $_GET.
	 * @param array<string,mixed> $post    $_POST.
	 * @param array<string,mixed> $cookies $_COOKIE.
	 * @param int                 $user_id The signed-in user, or 0.
	 */
	public static function route( array $server, array $get, array $post, array $cookies, int $user_id ): ?Reply {
		$path = Metadata::relative( (string) wp_parse_url( (string) wp_unslash( $server['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) );
		if ( self::PATH !== $path && ! ( isset( $get[ self::QUERY_VAR ] ) && in_array( $path, array( '', '/index.php' ), true ) ) ) {
			return null;
		}
		$origin = isset( $server['HTTP_ORIGIN'] ) ? (string) wp_unslash( $server['HTTP_ORIGIN'] ) : null;
		return self::reply(
			(string) wp_unslash( $server['REQUEST_METHOD'] ?? 'GET' ),
			array_diff_key( wp_unslash( $get ), array( self::QUERY_VAR => true ) ),
			wp_unslash( $post ),
			wp_unslash( $cookies ),
			$user_id,
			$origin
		);
	}

	/**
	 * The answer to a consent page request.
	 *
	 * @param string              $method  HTTP method.
	 * @param array<string,mixed> $query   Query parameters, unslashed.
	 * @param array<string,mixed> $post    POST fields, unslashed.
	 * @param array<string,mixed> $cookies Cookies, unslashed.
	 * @param int                 $user_id The signed-in user, or 0.
	 * @param string|null         $origin  The Origin header, or null when none was sent.
	 */
	public static function reply( string $method, array $query, array $post, array $cookies, int $user_id, ?string $origin = null ): Reply {
		return 'POST' === strtoupper( $method ) ? self::decide( $post, $cookies, $user_id, $origin ) : self::ask( $query, $user_id );
	}

	/**
	 * GET: checks the request and shows the page. Until the user is signed in and may edit posts, nothing is looked
	 * up or fetched and the redirect is never used; until the redirect is validated, errors show here.
	 */
	private static function ask( array $query, int $user_id ): Reply {
		foreach ( self::FIELDS as $field ) {
			if ( isset( $query[ $field ] ) && ! is_string( $query[ $field ] ) ) {
				return self::error_page( 400, 'invalid_request', __( 'This connection request is malformed.', 'ai-with-me' ) );
			}
		}
		if ( isset( $query['state'] ) && strlen( $query['state'] ) > self::MAX_STATE ) {
			return self::error_page( 400, 'invalid_request', __( 'This connection request is malformed.', 'ai-with-me' ) );
		}
		$client_id = $query['client_id'] ?? '';
		if ( ! Clients::is_id( $client_id ) ) {
			return self::error_page( 400, 'invalid_request', __( 'This connection request does not name a valid app.', 'ai-with-me' ) );
		}
		if ( 0 === $user_id ) {
			return self::redirect( wp_login_url( self::with_query( self::url(), $query ) ) );
		}
		if ( ! user_can( $user_id, self::CAPABILITY ) ) {
			return self::error_page( 403, 'access_denied', __( 'Your account cannot write posts on this site, so it cannot connect an AI app.', 'ai-with-me' ) );
		}

		$client   = Clients::find( $client_id, true );
		$redirect = $query['redirect_uri'] ?? null;
		if ( null === $client || ! is_string( $redirect ) || ! Redirects::registered( $redirect, $client['redirect_uris'] ) || ! Redirects::is_allowed( $redirect ) ) {
			return self::error_page( 400, 'invalid_request', __( 'This app is not known here, or asked to send you somewhere it did not register. Start connecting again from the app.', 'ai-with-me' ) );
		}

		$state = $query['state'] ?? null;
		if ( 'code' !== ( $query['response_type'] ?? null ) ) {
			return self::back( $redirect, array( 'error' => 'unsupported_response_type' ), $state );
		}
		$challenge = $query['code_challenge'] ?? '';
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/D', $challenge ) || 'S256' !== ( $query['code_challenge_method'] ?? null ) ) {
			return self::back( $redirect, array( 'error' => 'invalid_request' ), $state );
		}
		// With and without a trailing slash name the same resource.
		if ( isset( $query['resource'] ) && untrailingslashit( Metadata::resource_url() ) !== untrailingslashit( $query['resource'] ) ) {
			return self::back( $redirect, array( 'error' => 'invalid_target' ), $state );
		}

		// An absent resource means the one this site serves; the code is bound to it either way.
		$resource = $query['resource'] ?? Metadata::resource_url();
		$features = Features::listed();
		// What Allow approves: every tool of every feature this page lists, with its provider, feature and destructive flag.
		$abilities  = Features::approvals( $features );
		$request_id = wp_generate_password( 32, false );
		$cookie     = wp_generate_password( 32, false );
		$stored     = OneTime::put(
			self::KIND,
			self::key( $request_id, $user_id ),
			array(
				'cookie_hash' => hash( 'sha256', $cookie ),
				'params'      => array(
					'client_id'      => $client_id,
					'redirect_uri'   => $redirect,
					// Stored as base64 so any bytes survive the JSON row and come back exactly as sent.
					'state'          => null === $state ? null : base64_encode( $state ),
					'code_challenge' => $challenge,
					'resource'       => $resource,
					// The one scope there is: whatever was asked for, a code grants exactly this.
					'scope'          => implode( ' ', Metadata::SCOPES ),
				),
				'user_id'     => $user_id,
				'abilities'   => $abilities,
				// For showing the page again after a refused role, with its switch-account link.
				'query'       => $query,
			),
			self::TTL
		);
		if ( ! $stored ) {
			return self::error_page( 500, 'server_error', __( 'This request could not be saved. Try again.', 'ai-with-me' ) );
		}

		$path = (string) wp_parse_url( self::url(), PHP_URL_PATH );
		return new Reply(
			200,
			self::headers() + array(
				'Set-Cookie' => sprintf( '%s=%s; Path=%s; Max-Age=%d; HttpOnly; SameSite=Lax%s', self::cookie_name( $request_id ), $cookie, '' === $path ? '/' : $path, self::TTL, is_ssl() ? '; Secure' : '' ),
			),
			self::page( $client, $redirect, $user_id, $features, $request_id, $query )
		);
	}

	/**
	 * POST: Allow or Cancel. Needs this site's own Origin, the nonce for this request, the cookie set with the page, and
	 * the same user. The stored request is keyed by user too, so another user's attempt misses it; the right user's
	 * attempt uses it up. Allow also needs a role ceiling at or below the person's own: a missing, unknown or higher
	 * one is never defaulted, and only that refusal leaves the request unused, so the page is shown again.
	 */
	private static function decide( array $post, array $cookies, int $user_id, ?string $origin ): Reply {
		$expired = __( 'This connection request has expired or was already answered. Start connecting again from the app.', 'ai-with-me' );
		if ( ! self::is_own_origin( $origin ) ) {
			return self::error_page( 403, 'access_denied', __( 'This answer did not come from this site\'s own page. Start connecting again from the app.', 'ai-with-me' ) );
		}
		foreach ( array( 'request_id', '_wpnonce', 'decision' ) as $field ) {
			if ( ! isset( $post[ $field ] ) || ! is_string( $post[ $field ] ) ) {
				return self::error_page( 400, 'invalid_request', $expired );
			}
		}
		$request_id = $post['request_id'];
		if (
			0 === $user_id
			|| ! in_array( $post['decision'], array( 'allow', 'cancel' ), true )
			|| 1 !== preg_match( '/^[A-Za-z0-9]{32}$/D', $request_id )
			|| ! wp_verify_nonce( $post['_wpnonce'], self::COOKIE . '_' . $request_id )
		) {
			return self::error_page( 403, 'access_denied', $expired );
		}

		$role = $post['role'] ?? null;
		// Read, not taken: an answer refused below shows the page again on the same request.
		$req = OneTime::read( self::KIND, self::key( $request_id, $user_id ) );
		if ( is_wp_error( $req ) ) {
			return self::error_page( 500, 'server_error', __( 'This request could not be read. Try again.', 'ai-with-me' ) );
		}
		$cookie = $cookies[ self::cookie_name( $request_id ) ] ?? null;
		if (
			null === $req
			|| ! is_string( $cookie )
			|| ! hash_equals( (string) ( $req['cookie_hash'] ?? '' ), hash( 'sha256', $cookie ) )
			|| (int) ( $req['user_id'] ?? 0 ) !== $user_id
			|| ! user_can( $user_id, self::CAPABILITY )
			|| ! is_array( $req['params'] ?? null )
		) {
			return self::error_page( 403, 'access_denied', $expired );
		}

		// Checked again: the app or the allowlist may have changed while the page was open.
		$p        = $req['params'];
		$client   = Clients::find( (string) $p['client_id'] );
		$redirect = (string) $p['redirect_uri'];
		$state    = isset( $p['state'] ) ? base64_decode( (string) $p['state'], true ) : null;
		if ( false === $state || null === $client || ! Redirects::registered( $redirect, $client['redirect_uris'] ) || ! Redirects::is_allowed( $redirect ) ) {
			return self::error_page( 400, 'invalid_request', $expired );
		}

		$abilities = is_array( $req['abilities'] ?? null ) ? $req['abilities'] : array();
		$cancel    = 'cancel' === $post['decision'];
		$role_ok   = $cancel || Ceiling::allows( $user_id, $role );
		// The levels apply only to a Levels::FEATURES tool; without one the grant holds Public, the default for a missing list.
		$posted = $post['levels'] ?? array();
		$levels = Levels::holds_levels( $abilities ) ? self::posted_levels( $posted, Levels::offered( $abilities ) ) : Levels::DEFAULT;
		if ( $cancel || ( $role_ok && null !== $levels ) ) {
			// The answer uses the request up; a second answer racing this one finds nothing.
			$taken = OneTime::take( self::KIND, self::key( $request_id, $user_id ) );
			if ( is_wp_error( $taken ) ) {
				return self::error_page( 500, 'server_error', __( 'This request could not be read. Try again.', 'ai-with-me' ) );
			}
			if ( ! is_array( $taken ) || ! hash_equals( (string) $req['cookie_hash'], (string) ( $taken['cookie_hash'] ?? '' ) ) ) {
				return self::error_page( 403, 'access_denied', $expired );
			}
		}
		if ( $cancel ) {
			return self::back( $redirect, array( 'error' => 'access_denied' ), $state );
		}
		if ( ! $role_ok || null === $levels ) {
			$features = Features::listed();
			// Shown again only while it would approve exactly what the first showing did.
			if ( Features::approvals( $features ) !== $abilities ) {
				return self::error_page( 400, 'invalid_request', $expired );
			}
			if ( ! $role_ok ) {
				/* translators: %s: app name. */
				$error = sprintf( __( 'Choose what %s may do. It cannot be given more than your own role allows.', 'ai-with-me' ), $client['client_name'] );
			} else {
				$error = array() === $posted ? self::no_levels() : Levels::choose( $client['client_name'] );
			}
			return new Reply( 400, self::headers(), self::page( $client, $redirect, $user_id, $features, $request_id, is_array( $req['query'] ?? null ) ? $req['query'] : array(), $error ) );
		}
		$code = AuthCodes::issue( $client['client_id'], $redirect, (string) $p['code_challenge'], (string) $p['scope'], (string) $p['resource'], $user_id, $abilities, $role, $levels );
		if ( null !== $code ) { // The next Allow screen starts from this choice, the only place one is made (#228).
			update_user_meta( $user_id, Ceiling::DEFAULT_META, $role );
		}
		return self::back( $redirect, null === $code ? array( 'error' => 'server_error' ) : array( 'code' => $code ), $state );
	}

	/** Why an empty "can see" is refused, on the Allow screen and on an app's row alike. */
	public static function no_levels(): string {
		return __( 'Pick at least one, or leave this app without memory by disconnecting it.', 'ai-with-me' );
	}

	/**
	 * Posted levels (levels[]) as a known list, de-duplicated, or null to refuse: anything that is not a list of
	 * strings drawn from $offered (Levels::offered(): Team only for a Memory grant while team memory is on), and an
	 * empty one.
	 *
	 * @param mixed    $posted  The posted value.
	 * @param string[] $offered The levels this grant may hold.
	 * @return string[]|null
	 */
	public static function posted_levels( mixed $posted, array $offered ): ?array {
		if ( ! is_array( $posted ) || array() !== array_filter( $posted, static fn( $v ) => ! is_string( $v ) ) ) {
			return null;
		}
		return Levels::clean( array_values( array_unique( $posted ) ), $offered );
	}

	/** Each request has its own cookie, so a second consent page in the same browser leaves the first one working. */
	private static function cookie_name( string $request_id ): string {
		return self::COOKIE . '_' . $request_id;
	}

	/** Whether $origin is exactly this site's own: the scheme, host and port of home_url(). Missing and "null" are not. */
	private static function is_own_origin( ?string $origin ): bool {
		$home = wp_parse_url( home_url() );
		if ( null === $origin || ! is_array( $home ) || empty( $home['scheme'] ) || empty( $home['host'] ) ) {
			return false;
		}
		$own = strtolower( $home['scheme'] . '://' . $home['host'] ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return hash_equals( $own, strtolower( $origin ) );
	}

	/** The stored request's key: its id and the user it was shown to. */
	private static function key( string $request_id, int $user_id ): string {
		return $request_id . '|' . $user_id;
	}

	/**
	 * A 302 to the app's validated redirect with $params, the state unchanged when one was sent, and iss.
	 *
	 * @param array<string,string> $params code, or error.
	 */
	private static function back( string $redirect, array $params, ?string $state ): Reply {
		if ( null !== $state ) {
			$params['state'] = $state;
		}
		$params['iss'] = Metadata::issuer();
		return self::redirect( self::with_query( $redirect, $params ) );
	}

	private static function redirect( string $location ): Reply {
		return new Reply( 302, self::headers() + array( 'Location' => $location ), '' );
	}

	/** $url with $params appended to its query. */
	private static function with_query( string $url, array $params ): string {
		if ( array() === $params ) {
			return $url;
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/** @return array<string,string> Sent with every reply; no-cache is added by Reply::send. */
	private static function headers(): array {
		return array(
			'Content-Type'            => 'text/html; charset=utf-8',
			'X-Frame-Options'         => 'DENY',
			'Content-Security-Policy' => "frame-ancestors 'none'",
			// same-origin, not no-referrer: under no-referrer a browser sends `Origin: null` on our own form POST.
			'Referrer-Policy'         => 'same-origin',
		);
	}

	private static function error_page( int $status, string $code, string $message ): Reply {
		$body = sprintf(
			'<h1>%s</h1><p>%s</p><p class="code">%s</p>',
			esc_html__( 'This app cannot connect', 'ai-with-me' ),
			esc_html( $message ),
			/* translators: %s: an OAuth error code. */
			esc_html( sprintf( __( 'Error: %s', 'ai-with-me' ), $code ) )
		);
		return new Reply( $status, self::headers(), self::document( __( 'Cannot connect', 'ai-with-me' ), $body ) );
	}

	/**
	 * The consent page body: who asks, as whom, what the app may do (its role ceiling), then the details.
	 *
	 * @param array<string,mixed> $client   The client, as Clients::find returns it.
	 * @param array<int,array>    $features The switched-on features, as Features::listed returns them.
	 * @param array<string,mixed> $query    The request's original query, kept by the switch-account link.
	 * @param string              $error    Why the last answer was refused, shown above the choices; empty for none.
	 */
	private static function page( array $client, string $redirect, int $user_id, array $features, string $request_id, array $query, string $error = '' ): string {
		$user        = get_userdata( $user_id );
		$app         = (string) $client['client_name'];
		$client_host = (string) wp_parse_url( (string) $client['client_id'], PHP_URL_HOST );
		$home        = wp_parse_url( home_url() );
		$site        = ( $home['host'] ?? '' ) . untrailingslashit( $home['path'] ?? '' );

		$choices = array(
			'drafts'        => array( __( 'Write drafts', 'ai-with-me' ), __( 'You publish them', 'ai-with-me' ) ),
			'author'        => array( __( 'Publish its own posts', 'ai-with-me' ), __( 'Like an Author', 'ai-with-me' ) ),
			'editor'        => array( __( 'Edit anything', 'ai-with-me' ), __( 'Like an Editor', 'ai-with-me' ) ),
			'administrator' => array( __( 'Everything I can do', 'ai-with-me' ), __( 'Like an Administrator', 'ai-with-me' ) ),
		);
		$picked  = Ceiling::preselect( $user_id );
		if ( '' === (string) get_user_meta( $user_id, Ceiling::DEFAULT_META, true ) && Ceiling::SUGGESTED === $picked ) { // Picked for them: say why (#188, #228).
			$choices[ $picked ][1] = __( 'Like an Author, the lowest role that publishes', 'ai-with-me' );
		}
		$apps       = '<strong>' . esc_html__( 'Your AI apps', 'ai-with-me' ) . '</strong>';
		$on_its_own = esc_html__( 'It does what you pick here on its own, without asking you each time.', 'ai-with-me' );
		if ( Ceiling::allows( $user_id, 'author' ) ) { // Let it publish gates only AI With Me's own Publish tools, so it says "own".
			/* translators: 1: "Let it publish", a button, 2: "Your AI apps", where it is. */
			$on_its_own .= ' ' . sprintf( esc_html__( 'AI With Me\'s own publishing stays off until you press %1$s under %2$s.', 'ai-with-me' ), '<strong>' . esc_html__( 'Let it publish', 'ai-with-me' ) . '</strong>', $apps );
			if ( in_array( false, array_column( $features, 'core' ), true ) ) { // An add-on's own tools are not behind Let it publish.
				$on_its_own .= ' ' . esc_html__( 'Add-on features listed under What it can use can publish as soon as you pick a role that publishes.', 'ai-with-me' );
			}
		}
		$radios = '';
		foreach ( $choices as $role => $text ) {
			$above   = ! Ceiling::allows( $user_id, $role );
			$radios .= sprintf(
				'<label class="choice"><input type="radio" name="role" value="%s"%s%s><span><span class="t">%s</span><span class="s">%s%s</span></span></label>',
				esc_attr( $role ),
				checked( $picked, $role, false ),
				disabled( $above, true, false ),
				esc_html( $text[0] ),
				esc_html( $text[1] ),
				$above ? ' ' . esc_html__( '(above your own role)', 'ai-with-me' ) : ''
			);
		}

		$can         = '';
		$core        = false;
		$notes       = false;
		$destructive = array();
		foreach ( $features as $feature ) {
			$core  = $core || $feature['core'];
			$notes = $notes || null !== Features::store_fields( $feature['id'] );
			$from  = $feature['core'] ? '' : sprintf(
				' <span class="muted">%s</span>',
				/* translators: 1: plugin name, 2: its folder or file name. */
				esc_html( sprintf( __( '(from %1$s, %2$s)', 'ai-with-me' ), $feature['plugin_name'], $feature['slug'] ) )
			);
			// A destructive tool is described in core's words, from its annotation, never in the feature's.
			foreach ( $feature['tools'] as $tool ) {
				if ( true === $tool['annotations']['destructive'] ) {
					$destructive[] = $tool['label'];
				}
			}
			$can .= sprintf( '<li><strong>%s</strong>: %s%s</li>', esc_html( $feature['label'] ), esc_html( $feature['consent'] ), $from );
		}
		// Said above the buttons, out of the closed details, as the warning is: the lines to read before pressing Allow.
		$before_allow = array() === $destructive ? '' : '<p class="destructive">' . esc_html(
			sprintf(
				/* translators: %s: the tools' names, as a list. */
				_n( 'This can change or remove what is already on your site: %s.', 'These can change or remove what is already on your site: %s.', count( array_unique( $destructive ) ), 'ai-with-me' ),
				wp_sprintf( '%l', array_values( array_unique( $destructive ) ) )
			)
		) . '</p>';
		$before_allow .= '<p class="warn">' . esc_html__( 'Only allow this if you just started connecting an AI app yourself.', 'ai-with-me' ) . '</p>';
		$can           = '' === $can
			? '<p>' . esc_html__( 'No features are switched on here, so it could not do anything on this site.', 'ai-with-me' ) . '</p>'
			: '<p>' . esc_html__( 'It will be able to use:', 'ai-with-me' ) . '</p><ul class="features">' . $can . '</ul>';
		if ( $core ) {
			$can .= '<p>' . esc_html__( 'AI With Me\'s own features publish only when what you pick above includes publishing, and they never delete posts.', 'ai-with-me' ) . '</p>';
		}
		// Settings is never offered here (#177): one line answers the question for an administrator, without a box.
		// An outside user's grant (#97) can never have it, so it is not told it can be turned on later.
		if ( Features::is_on( 'settings' ) && user_can( $user_id, 'manage_options' ) && ! apply_filters( 'aiwm_grant_outside', false, $user_id, $client['client_id'] ) ) {
			$can .= '<p>' . esc_html__( 'This app can\'t change AI With Me\'s settings unless you turn that on for it later, under AI With Me, and only if you pick Administrator above.', 'ai-with-me' ) . '</p>';
		}
		$can .= sprintf(
			'<dl><dt>%s</dt><dd>%s</dd><dt>%s</dt><dd>%s</dd></dl>',
			esc_html__( 'App', 'ai-with-me' ),
			'' === $client_host ? esc_html( $app ) : sprintf( '%s <span class="muted">(%s)</span>', esc_html( $app ), esc_html( $client_host ) ),
			esc_html__( 'Sends you back to', 'ai-with-me' ),
			esc_html( (string) wp_parse_url( $redirect, PHP_URL_HOST ) )
		);

		// With the memory feature on, which notes it can see (#113); Team only while team memory is on, and unticked.
		$levels    = '';
		$approvals = Features::approvals( $features );
		if ( Levels::holds_levels( $approvals ) ) {
			$notes_on = Levels::holds_memory( $approvals ); // Without Memory the levels are the tasks', and there is no Team.
			$cards    = array_intersect_key(
				array(
					'public'  => array( __( 'Public', 'ai-with-me' ), $notes_on ? __( 'Things any of your AIs may know', 'ai-with-me' ) : __( 'Tasks any of your AIs may see.', 'ai-with-me' ) ),
					'private' => array( __( 'Private', 'ai-with-me' ), $notes_on ? __( 'Personal notes. Off unless you trust this app.', 'ai-with-me' ) : __( 'Personal tasks. Off unless you trust this app.', 'ai-with-me' ) ),
					'team'    => array( __( 'Team', 'ai-with-me' ), __( 'Notes and skills your whole team shares on this site.', 'ai-with-me' ) ),
				),
				array_flip( Levels::offered( $approvals ) )
			);
			foreach ( $cards as $level => $text ) {
				$levels .= sprintf(
					'<label class="choice"><input type="checkbox" name="levels[]" value="%s"%s><span><span class="t">%s</span><span class="s">%s</span></span></label>',
					esc_attr( $level ),
					checked( in_array( $level, Levels::DEFAULT, true ), true, false ),
					esc_html( $text[0] ),
					esc_html( $text[1] )
				);
			}
			$levels = sprintf(
				'<fieldset class="levels"><legend>%s</legend><p class="help">%s</p>%s</fieldset>',
				/* translators: %s: app name. */
				esc_html( sprintf( __( '%s can see', 'ai-with-me' ), $app ) ),
				$notes_on ? esc_html__( 'Your notes have levels. Pick which ones this app reads and writes.', 'ai-with-me' ) : esc_html__( 'Your tasks have levels. Pick which ones this app reads and writes.', 'ai-with-me' ),
				$levels
			);
		}
		// Said only when a switched-on feature keeps notes and the levels do not already say it, so the page never
		// promises memory the site does not have.
		$later = $notes && '' === $levels
			/* translators: 1: app name, 2: "Your AI apps", where Disconnect is. */
			? sprintf( esc_html__( '%1$s also gets your memory: it can read and save notes. To take this back, open AI With Me, then %2$s, and press Disconnect next to %1$s. It ends its access to this site right away.', 'ai-with-me' ), esc_html( $app ), $apps )
			/* translators: 1: app name, 2: "Your AI apps", where Disconnect is. */
			: sprintf( esc_html__( 'To take this back, open AI With Me, then %2$s, and press Disconnect next to %1$s. It ends its access to this site right away.', 'ai-with-me' ), esc_html( $app ), $apps );

		$body = sprintf(
			'<div class="head"><div class="marks"><div class="mark" aria-hidden="true">%1$s</div>'
			. '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#86868B" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"></path></svg>'
			. '<div class="mark site" aria-hidden="true">%2$s</div></div><h1>%3$s<br>%4$s</h1><p class="who">%5$s <a href="%6$s">%7$s</a></p></div>%8$s'
			. '<form method="post" action="%9$s"><input type="hidden" name="request_id" value="%10$s"><input type="hidden" name="_wpnonce" value="%11$s">'
			. '<fieldset class="may"><legend>%12$s</legend>%13$s<p class="help">%20$s</p></fieldset>%19$s<p class="later">%14$s</p><details><summary>%15$s</summary>%16$s</details>%21$s'
			. '<div class="buttons"><button type="submit" name="decision" value="allow" class="primary">%17$s</button><button type="submit" name="decision" value="cancel" class="cancel">%18$s</button></div></form>',
			esc_html( mb_substr( $app, 0, 1 ) ),
			esc_html( mb_substr( (string) get_bloginfo( 'name' ), 0, 1 ) ),
			/* translators: %s: app name; the site's address follows on the next line. */
			esc_html( sprintf( __( '%s wants to work on', 'ai-with-me' ), $app ) ),
			esc_html( $site ),
			/* translators: %s: the signed-in person's display name. */
			esc_html( sprintf( __( 'Signed in as %s.', 'ai-with-me' ), $user ? $user->display_name : '' ) ),
			esc_url( self::switch_url( $query ) ),
			esc_html__( 'Not you?', 'ai-with-me' ),
			'' === $error ? '' : '<p class="error" role="alert">' . esc_html( $error ) . '</p>',
			esc_url( self::url() ),
			esc_attr( $request_id ),
			esc_attr( wp_create_nonce( self::COOKIE . '_' . $request_id ) ),
			/* translators: %s: app name. */
			esc_html( sprintf( __( '%s may', 'ai-with-me' ), $app ) ),
			$radios,
			$later,
			esc_html__( 'What it can use', 'ai-with-me' ),
			$can,
			esc_html__( 'Allow', 'ai-with-me' ),
			esc_html__( 'Deny', 'ai-with-me' ), // the cloud's Allow screen says Deny; the value stays "cancel", which decide() reads
			$levels,
			$on_its_own,
			$before_allow
		);
		return self::document( __( 'Connect an AI app', 'ai-with-me' ), $body );
	}

	/** A whole HTML document around $body, styled like wp-admin. */
	private static function document( string $title, string $body ): string {
		// A standalone page served before WordPress builds its template, so there is no wp_head: WordPress prints the style here.
		wp_register_style( 'aiwm-consent', plugins_url( 'assets/consent.css', Plugin::FILE ), array(), Plugin::VERSION );
		ob_start();
		wp_print_styles( 'aiwm-consent' );
		return sprintf(
			'<!DOCTYPE html><html lang="%s"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>%s</title>%s</head><body><main>%s</main></body></html>',
			esc_attr( get_bloginfo( 'language' ) ),
			esc_html( $title ),
			(string) ob_get_clean(),
			$body
		);
	}
}
