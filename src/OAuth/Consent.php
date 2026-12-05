<?php
/**
 * The consent page: the OAuth authorization endpoint, a standalone front-end page so the normal login cookie works.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Features;
use AIWithMe\Http\Reply;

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
	 *
	 * @param array<string,mixed> $query Query parameters.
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
		if ( null === $client || ! is_string( $redirect ) || ! in_array( $redirect, $client['redirect_uris'], true ) || ! Redirects::is_allowed( $redirect ) ) {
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
			self::page( $client, $redirect, $user_id, $features, $request_id )
		);
	}

	/**
	 * POST: Allow or Cancel. Needs this site's own Origin, the nonce for this request, the cookie set with the page, and
	 * the same user. The stored request is keyed by user too, so another user's attempt misses it; the right user's
	 * attempt uses it up.
	 *
	 * @param array<string,mixed> $post    POST fields.
	 * @param array<string,mixed> $cookies Cookies.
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

		$req = OneTime::take( self::KIND, self::key( $request_id, $user_id ) );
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
		if ( false === $state || null === $client || ! in_array( $redirect, $client['redirect_uris'], true ) || ! Redirects::is_allowed( $redirect ) ) {
			return self::error_page( 400, 'invalid_request', $expired );
		}

		if ( 'cancel' === $post['decision'] ) {
			return self::back( $redirect, array( 'error' => 'access_denied' ), $state );
		}
		$abilities = is_array( $req['abilities'] ?? null ) ? $req['abilities'] : array();
		$code      = AuthCodes::issue( $client['client_id'], $redirect, (string) $p['code_challenge'], (string) $p['scope'], (string) $p['resource'], $user_id, $abilities );
		return self::back( $redirect, null === $code ? array( 'error' => 'server_error' ) : array( 'code' => $code ), $state );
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

	/**
	 * $url with $params appended to its query.
	 *
	 * @param array<string,mixed> $params Parameters.
	 */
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
	 * The consent page body.
	 *
	 * @param array<string,mixed> $client   The client, as Clients::find returns it.
	 * @param array<int,array>    $features The switched-on features, as Features::listed returns them.
	 */
	private static function page( array $client, string $redirect, int $user_id, array $features, string $request_id ): string {
		$user        = get_userdata( $user_id );
		$client_host = (string) wp_parse_url( (string) $client['client_id'], PHP_URL_HOST );

		$rows = array(
			__( 'App', 'ai-with-me' )                  => '' === $client_host
				? esc_html( $client['client_name'] )
				: sprintf( '%s <span class="muted">(%s)</span>', esc_html( $client['client_name'] ), esc_html( $client_host ) ),
			__( 'Sends you back to', 'ai-with-me' )    => esc_html( (string) wp_parse_url( $redirect, PHP_URL_HOST ) ),
			__( 'You are signed in as', 'ai-with-me' ) => $user ? sprintf( '%s <span class="muted">(%s)</span>', esc_html( $user->display_name ), esc_html( $user->user_login ) ) : '',
		);
		$list = '';
		foreach ( $rows as $label => $value ) {
			$list .= sprintf( '<dt>%s</dt><dd>%s</dd>', esc_html( $label ), $value );
		}

		$can  = '';
		$core = false;
		foreach ( $features as $feature ) {
			$core = $core || $feature['core'];
			$from = $feature['core'] ? '' : sprintf(
				' <span class="muted">%s</span>',
				/* translators: 1: plugin name, 2: its folder or file name. */
				esc_html( sprintf( __( '(from %1$s, %2$s)', 'ai-with-me' ), $feature['plugin_name'], $feature['slug'] ) )
			);
			// A destructive tool is described in core's words, from its annotation, never in the feature's.
			$warnings = '';
			foreach ( $feature['tools'] as $tool ) {
				if ( true === $tool['annotations']['destructive'] ) {
					/* translators: %s: tool name as shown to people. */
					$warnings .= '<li class="destructive">' . esc_html( sprintf( __( '%s can change or remove what is already on this site.', 'ai-with-me' ), $tool['label'] ) ) . '</li>';
				}
			}
			$can .= sprintf(
				'<li><strong>%s</strong>: %s%s%s</li>',
				esc_html( $feature['label'] ),
				esc_html( $feature['consent'] ),
				$from,
				'' === $warnings ? '' : '<ul>' . $warnings . '</ul>'
			);
		}
		$can = '' === $can
			? '<p>' . esc_html__( 'No features are switched on here, so it could not do anything on this site.', 'ai-with-me' ) . '</p>'
			: '<p>' . esc_html__( 'It will be able to use:', 'ai-with-me' ) . '</p><ul class="features">' . $can . '</ul>';
		if ( $core ) {
			$can .= '<p>' . esc_html__( 'AI With Me\'s own features cannot publish, schedule or delete posts; their changes stay in drafts.', 'ai-with-me' ) . '</p>';
		}

		$body = sprintf(
			'<h1>%1$s</h1><dl>%2$s</dl>%3$s<p class="warn">%4$s</p>'
			. '<form method="post" action="%5$s"><input type="hidden" name="request_id" value="%6$s"><input type="hidden" name="_wpnonce" value="%7$s">'
			. '<div class="buttons"><button type="submit" name="decision" value="allow" class="primary">%8$s</button><button type="submit" name="decision" value="cancel">%9$s</button></div></form>',
			/* translators: 1: app name, 2: site name. */
			esc_html( sprintf( __( 'Connect %1$s to %2$s?', 'ai-with-me' ), $client['client_name'], get_bloginfo( 'name' ) ) ),
			$list,
			$can,
			esc_html__( 'Only allow this if you just started connecting an AI app yourself.', 'ai-with-me' ),
			esc_url( self::url() ),
			esc_attr( $request_id ),
			esc_attr( wp_create_nonce( self::COOKIE . '_' . $request_id ) ),
			esc_html__( 'Allow', 'ai-with-me' ),
			esc_html__( 'Cancel', 'ai-with-me' )
		);
		return self::document( __( 'Connect an AI app', 'ai-with-me' ), $body );
	}

	/** A whole HTML document around $body, styled like wp-admin. */
	private static function document( string $title, string $body ): string {
		$css = 'body{margin:0;background:#f0f0f1;color:#1d2327;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif}'
			. 'main{max-width:440px;margin:48px auto;padding:24px;background:#fff;border:1px solid #c3c4c7;box-shadow:0 1px 3px rgba(0,0,0,.04)}'
			. 'h1{font-size:20px;font-weight:400;margin:0 0 16px}dl{margin:0 0 16px}dt{color:#50575e;font-size:12px}dd{margin:0 0 8px;font-weight:600}'
			. '.muted{color:#50575e;font-weight:400}.warn{border-left:4px solid #dba617;background:#fcf9e8;padding:8px 12px}.code{color:#50575e;font-size:12px}.destructive{color:#8a2424}'
			. '.buttons{display:flex;gap:8px}.buttons button{flex:1;min-height:36px;font-size:14px;border-radius:3px;cursor:pointer;border:1px solid #2271b1;background:#f6f7f7;color:#2271b1}'
			. '.buttons .primary{background:#2271b1;color:#fff}button:focus{outline:2px solid #2271b1;outline-offset:2px}'
			. '@media (max-width:480px){main{margin:16px;padding:16px}}';
		return sprintf(
			'<!DOCTYPE html><html lang="%s"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>%s</title><style>%s</style></head><body><main>%s</main></body></html>',
			esc_attr( get_bloginfo( 'language' ) ),
			esc_html( $title ),
			$css,
			$body
		);
	}
}
