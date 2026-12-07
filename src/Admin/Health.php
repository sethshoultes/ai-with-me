<?php
/**
 * Two Site Health tests, each a loopback request to the site itself: does the Authorization header reach WordPress,
 * and does the root discovery document answer. Neither sends a real token or a cookie, and no result names a user.
 *
 * A loopback that fails is reported as "could not check", never as the problem the test looks for.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Metadata;

defined( 'ABSPATH' ) || exit;

final class Health {

	/** Sent as the bearer. Not the shape of an issued token (43 characters), so it can never be one. */
	private const DUMMY = 'site-health-check';

	/** The line in WordPress's own Apache rules that passes the header on. */
	public const HTACCESS_LINE = 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]';

	/** CloudPanel's default vhost block: an unanchored regex, so nginx itself answers every /.well-known/ path. */
	private const CLOUDPANEL_BLOCK = 'location ~ /.well-known { auth_basic off; allow all; }';

	/** Its replacement: only the ACME challenge path is caught, and the rest reach WordPress. */
	private const CLOUDPANEL_FIX = 'location ^~ /.well-known/acme-challenge/ { auth_basic off; allow all; }';

	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'tests' ) );
	}

	/**
	 * On site_status_tests.
	 *
	 * @param array<string,array> $tests Site Health tests.
	 * @return array<string,array>
	 */
	public static function tests( $tests ) {
		$tests['direct']['aiwm_authorization_header'] = array(
			'label' => __( 'AI apps can sign in', 'ai-with-me' ),
			'test'  => array( self::class, 'authorization_header' ),
		);
		$tests['direct']['aiwm_discovery']            = array(
			'label' => __( 'AI apps can find how to sign in', 'ai-with-me' ),
			'test'  => array( self::class, 'discovery' ),
		);
		return $tests;
	}

	public static function authorization_header(): array {
		$id       = 'aiwm_authorization_header';
		$response = wp_remote_post(
			Server::url(),
			self::args(
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . self::DUMMY,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json, text/event-stream',
					),
					'body'    => '{"jsonrpc":"2.0","id":1,"method":"ping"}',
				)
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::unchecked( $id, $response->get_error_message() );
		}
		$code      = (int) wp_remote_retrieve_response_code( $response );
		$challenge = (string) wp_remote_retrieve_header( $response, 'www-authenticate' );
		// Only our own challenge says anything about the header; another plugin's 401 leaves it unknown.
		$ours = 401 === $code && str_starts_with( $challenge, 'Bearer realm="mcp"' );
		if ( $ours && str_contains( $challenge, 'error="invalid_token"' ) ) {
			return self::result( $id, 'good', __( 'AI apps can sign in', 'ai-with-me' ), esc_html__( 'The Authorization header reaches WordPress, so AI apps can sign in with their tokens.', 'ai-with-me' ) );
		}
		if ( $ours ) {
			return self::result(
				$id,
				'critical',
				__( 'Your web server hides AI apps\' sign-in from WordPress', 'ai-with-me' ),
				sprintf(
					'%s <code>%s</code>',
					esc_html__( 'The Authorization header does not reach WordPress, so no AI app can stay signed in. On Apache, add this line to .htaccess inside the WordPress rules, after "RewriteEngine On":', 'ai-with-me' ),
					esc_html( self::HTACCESS_LINE )
				)
			);
		}
		/* translators: %d: HTTP status code. */
		return self::unchecked( $id, sprintf( __( 'The connection address answered with HTTP %d.', 'ai-with-me' ), $code ) );
	}

	public static function discovery(): array {
		$id     = 'aiwm_discovery';
		$issuer = (string) Metadata::relative( (string) wp_parse_url( Metadata::issuer(), PHP_URL_PATH ) );
		$url    = home_url( '/.well-known/oauth-authorization-server' . $issuer );
		// On Plain the issuer is /index.php, and Metadata also serves the path-append form, which reaches WordPress
		// through PATH_INFO where the root form may not.
		$urls  = Metadata::plain() ? array( $url, home_url( $issuer . '/.well-known/oauth-authorization-server' ) ) : array( $url );
		$error = null;
		foreach ( $urls as $try ) {
			$response = wp_remote_get( $try, self::args( array() ) );
			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
				continue;
			}
			$doc = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( is_array( $doc ) && ( $doc['issuer'] ?? null ) === Metadata::issuer() ) {
				return self::result( $id, 'good', __( 'AI apps can find how to sign in', 'ai-with-me' ), esc_html__( 'The sign-in details AI apps look for are served.', 'ai-with-me' ) );
			}
		}
		// A form that could not be reached is unknown, so the result is too: critical only when every form answered.
		if ( null !== $error ) {
			return self::unchecked( $id, $error );
		}
		return self::result(
			$id,
			'critical',
			__( 'AI apps cannot find how to sign in', 'ai-with-me' ),
			sprintf(
				/* translators: %s: the discovery address. */
				esc_html__( 'AI apps look for this site\'s sign-in details at %s, and it did not answer with them. Choose a permalink structure other than Plain in Settings, Permalinks, or let requests to /.well-known/ reach WordPress in your web server\'s settings. The same setting lets AI apps find this site from its address alone, at /.well-known/ai-catalog.json.', 'ai-with-me' ),
				'<code>' . esc_html( $url ) . '</code>'
			) . ' ' . sprintf(
				/* translators: 1: CloudPanel's default nginx block, 2: the block to replace it with. */
				esc_html__( 'On CloudPanel, the default nginx site has %1$s, which catches every /.well-known/ address. Replace it with %2$s, then run nginx -t and reload nginx.', 'ai-with-me' ),
				'<code>' . esc_html( self::CLOUDPANEL_BLOCK ) . '</code>',
				'<code>' . esc_html( self::CLOUDPANEL_FIX ) . '</code>'
			)
		);
	}

	/** The Connect tab's warning (#191): the discovery check, kept 10 minutes, shown only when apps can't find how to sign in. */
	public static function connect_notice(): string {
		$r = get_transient( 'aiwm_discovery' );
		if ( ! is_array( $r ) ) {
			$r = self::discovery();
			set_transient( 'aiwm_discovery', $r, 10 * MINUTE_IN_SECONDS );
		}
		return 'critical' !== $r['status'] ? '' : '<div class="notice notice-error inline"><p><strong>' . esc_html( $r['label'] ) . '.</strong> ' . esc_html__( 'Connecting an app will wait until this is fixed.', 'ai-with-me' ) . '</p><details><summary>' . esc_html__( 'How to fix it', 'ai-with-me' ) . '</summary>' . $r['description'] . '</details></div>';
	}

	/** Loopback request arguments: no cookies, no redirects, a short timeout. */
	private static function args( array $more ): array {
		return $more + array(
			'timeout'     => 10,
			'redirection' => 0,
			'cookies'     => array(),
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
		);
	}

	private static function unchecked( string $id, string $why ): array {
		return self::result(
			$id,
			'recommended',
			__( 'AI With Me could not check this site', 'ai-with-me' ),
			sprintf(
				/* translators: %s: why the check failed. */
				esc_html__( 'The site could not reach itself to check, so this is unknown: %s', 'ai-with-me' ),
				esc_html( $why )
			)
		);
	}

	/** A Site Health result. $description is HTML, already escaped. */
	private static function result( string $id, string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'AI With Me', 'ai-with-me' ),
				'color' => 'blue',
			),
			'description' => '<p>' . $description . '</p>',
			'actions'     => '',
			'test'        => $id,
		);
	}
}
