<?php
/**
 * Fetches a link a caller chose, held tight.
 *
 * Core's safe request checks the host's first address once and the transport resolves it again, so
 * here every A and AAAA answer must be public and the checked address is pinned for the request.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Http;

use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class SafeFetch {

	/** IPv4 ranges that PHP's private and reserved filters let through and that are still not the public web. */
	private const NOT_PUBLIC_V4 = array(
		'100.64.0.0/10',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
	);

	/** IPv6 is an allowlist: global unicast 2000::/3, minus these. */
	private const V6_PUBLIC     = '2000::/3';
	private const NOT_PUBLIC_V6 = array( '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', '5f00::/16' );

	/** The user-agent on every request the plugin makes. It names the plugin and never the site, unlike core's default. */
	public static function user_agent(): string {
		return 'AI-With-Me/' . Plugin::VERSION;
	}

	/** The pin option for one host, which is always on port 443. */
	public static function resolve_option( string $host, string $ip ): array {
		$address = str_contains( $ip, ':' ) ? "[{$ip}]" : $ip;
		return array( CURLOPT_RESOLVE => array( "{$host}:443:{$address}" ) );
	}

	/**
	 * Applies the pin to a curl handle, and turns any proxy off so nothing can answer in place of the pinned host.
	 *
	 * @param \CurlHandle|resource $handle Curl handle.
	 */
	public static function pin( $handle, string $host, string $ip ): bool {
		return curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
			$handle,
			self::resolve_option( $host, $ip ) + array(
				CURLOPT_PROXY   => '',
				CURLOPT_NOPROXY => '*',
			)
		);
	}

	/**
	 * Whether the connection that handle made went to the expected address.
	 *
	 * @param \CurlHandle|resource|null $handle Curl handle after the request.
	 */
	public static function connected_to( $handle, string $ip ): bool {
		if ( null === $handle ) {
			return false;
		}
		$primary = curl_getinfo( $handle, CURLINFO_PRIMARY_IP ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		$a       = is_string( $primary ) && '' !== $primary ? inet_pton( $primary ) : false;
		$b       = inet_pton( $ip );
		return false !== $a && false !== $b && $a === $b;
	}

	/**
	 * Fetches an https link and returns its bytes and content type.
	 *
	 * @param string        $url       Link.
	 * @param int           $max_bytes Largest body accepted.
	 * @param int           $timeout   Seconds.
	 * @param callable|null $resolver  Host to list of addresses; tests inject one, the default asks DNS.
	 * @param callable|null $verify    (handle, ip) to bool, whether the connection went to the pinned address; tests inject one, the default asks curl.
	 * @return array{body: string, type: string}|WP_Error
	 */
	public static function get( string $url, int $max_bytes, int $timeout, ?callable $resolver = null, ?callable $verify = null ): array|WP_Error {
		if ( ! function_exists( 'curl_setopt_array' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return new WP_Error( 'fetch_unavailable', __( 'Fetching links is not available on this server. Send the image itself instead.', 'ai-with-me' ), array( 'status' => 501 ) );
		}
		$fail = static fn() => new WP_Error( 'fetch_failed', __( 'The image could not be fetched. Give the image\'s direct address, which must be public, https and must not redirect.', 'ai-with-me' ), array( 'status' => 400 ) );

		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if (
			! is_array( $parts )
			|| 'https' !== ( $parts['scheme'] ?? null )
			|| '' === $host
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] )
			|| '[' === $host[0]
			|| str_ends_with( $host, '.' )
			|| 1 === preg_match( '/[^\x21-\x7e]/', $host )
		) {
			return $fail();
		}

		if ( ( new \WP_HTTP_Proxy() )->is_enabled() ) {
			return $fail();
		}

		$ip = self::public_address( $host, $resolver );
		if ( null === $ip ) {
			return $fail();
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// Streamed to a file, so Requests never decodes the body in memory. libcurl may still inflate one layer
		// as it writes (Requests sets CURLOPT_ENCODING to ""), so the guards are the content-encoding check and the
		// max_bytes check on the file, with limit_response_size capping what gets written.
		$file = wp_tempnam( 'ai-with-me-fetch' );
		if ( '' === $file ) {
			return $fail();
		}
		try {
			return self::fetch_to_file( $url, $file, $host, $ip, $max_bytes, $timeout, $verify, $fail );
		} finally {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * @param callable $fail Builds the one refusal error.
	 * @return array{body: string, type: string}|WP_Error
	 */
	private static function fetch_to_file( string $url, string $file, string $host, string $ip, int $max_bytes, int $timeout, ?callable $verify, callable $fail ): array|WP_Error {
		$pinned = false;
		$handle = null;
		$pin    = static function ( $curl ) use ( $host, $ip, &$pinned, &$handle ) {
			$handle = $curl;
			$pinned = self::pin( $curl, $host, $ip );
		};
		add_action( 'http_api_curl', $pin, PHP_INT_MAX );
		try {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => $timeout,
					'user-agent'          => self::user_agent(),
					'redirection'         => 0,
					'limit_response_size' => $max_bytes + 1,
					'headers'             => array( 'Accept-Encoding' => 'identity' ),
					'stream'              => true,
					'filename'            => $file,
				)
			);
		} finally {
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}

		// Fail closed: the pin must have been applied and the connection must have gone to the checked address.
		if ( ! $pinned || ! ( $verify ?? array( self::class, 'connected_to' ) )( $handle, $ip ) ) {
			return $fail();
		}

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $fail();
		}
		$raw      = wp_remote_retrieve_header( $response, 'content-encoding' );
		$encoding = is_string( $raw ) ? strtolower( trim( $raw ) ) : 'multiple';
		if ( '' !== $encoding && 'identity' !== $encoding ) {
			return $fail();
		}
		$size = filesize( $file );
		if ( false === $size || $size > $max_bytes ) {
			return $fail();
		}
		$body = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $body ) {
			return $fail();
		}
		return array(
			'body' => $body,
			'type' => (string) wp_remote_retrieve_header( $response, 'content-type' ),
		);
	}

	/**
	 * The address to pin: the host's first public IPv4 answer (else its first public IPv6 one), or null
	 * when there is no answer or any answer is not public.
	 */
	private static function public_address( string $host, ?callable $resolver ): ?string {
		$answers = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : (array) ( $resolver ?? array( self::class, 'dns' ) )( $host );
		$answers = array_values( array_filter( array_map( 'strval', $answers ) ) );
		if ( array() === $answers ) {
			return null;
		}
		foreach ( $answers as $ip ) {
			if ( ! self::is_public( $ip ) ) {
				return null;
			}
		}
		foreach ( $answers as $ip ) {
			if ( ! str_contains( $ip, ':' ) ) {
				return $ip;
			}
		}
		return str_contains( $host, ':' ) ? null : $answers[0];
	}

	/** @return string[] Every A and AAAA answer for a host. The system resolver's own timeout applies here, not the request's. */
	private static function dns( string $host ): array {
		$v4 = gethostbynamel( $host );
		$v6 = dns_get_record( $host, DNS_AAAA );
		return array_merge( is_array( $v4 ) ? $v4 : array(), is_array( $v6 ) ? array_column( $v6, 'ipv6' ) : array() );
	}

	private static function is_public( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( str_contains( $ip, ':' ) ) {
			if ( ! self::in_range( $ip, self::V6_PUBLIC ) ) {
				return false;
			}
			$denied = self::NOT_PUBLIC_V6;
		} else {
			$denied = self::NOT_PUBLIC_V4;
		}
		foreach ( $denied as $range ) {
			if ( self::in_range( $ip, $range ) ) {
				return false;
			}
		}
		return true;
	}

	private static function in_range( string $ip, string $range ): bool {
		list( $net, $bits ) = explode( '/', $range );
		$a                  = inet_pton( $ip );
		$b                  = inet_pton( $net );
		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$bytes = intdiv( (int) $bits, 8 );
		$rest  = (int) $bits % 8;
		if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}
		$mask = $rest ? ( 0xFF << ( 8 - $rest ) ) & 0xFF : 0;
		return 0 === $rest || ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $b[ $bytes ] ) & $mask );
	}
}
