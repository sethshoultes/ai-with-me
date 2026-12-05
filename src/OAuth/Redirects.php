<?php
/**
 * Where an OAuth client may send the person back to.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

defined( 'ABSPATH' ) || exit;

final class Redirects {

	/** Callbacks matched exactly. */
	private const EXACT = array(
		'https://chatgpt.com/connector_platform_oauth_redirect',
		'https://agent.meta.ai/api/hatch/oauth/callback',
	);

	/** Hosts allowed any path under the prefix; claude.ai has renamed its callback before. */
	private const PREFIX_HOSTS = array( 'claude.ai', 'claude.com' );
	private const PREFIX       = '/api/mcp/';

	private const LOOPBACK = array( 'localhost', '127.0.0.1', '[::1]' );

	public static function is_allowed( string $uri ): bool {
		// Refused before anything else, so neither a built-in rule nor the filter can see them. A browser drops tabs and
		// newlines and turns `\` into `/`, so either could change the address after it was checked; wp_redirect strips quotes
		// and angle brackets, so the address sent would differ from the one registered, and they could carry markup.
		if (
			preg_match( '/[\x00-\x20\x7f-\xff\\\\#"\'<>`]/', $uri )
			|| false !== stripos( $uri, '%2e' )
		) {
			return false;
		}

		if ( ! preg_match( '#^([a-z][a-z0-9+.-]*)://([^/?]*)([^?]*)(\?.*)?$#i', $uri, $m ) ) {
			return self::filtered( $uri );
		}
		$scheme    = strtolower( $m[1] );
		$authority = strtolower( $m[2] );
		$path      = $m[3];
		$query     = $m[4] ?? '';

		// Every dot segment, including a trailing one, which a browser resolves just like `/../`.
		if ( '' !== $path && array_intersect( explode( '/', $path ), array( '.', '..' ) ) ) {
			return false;
		}
		if ( str_contains( $authority, '@' ) ) {
			return false;
		}

		if ( ! preg_match( '/^(\[[0-9a-f:.]+\]|[^:\[\]]+)(?::(.*))?$/', $authority, $a ) ) {
			return false;
		}
		$host = $a[1];
		$port = $a[2] ?? null;

		if ( in_array( $host, self::LOOPBACK, true ) ) {
			return in_array( $scheme, array( 'http', 'https' ), true )
				&& ( null === $port || ( 1 === preg_match( '/^[0-9]{1,5}$/', $port ) && (int) $port >= 1 && (int) $port <= 65535 ) );
		}
		if ( null !== $port ) {
			return false;
		}

		if ( 'https' === $scheme ) {
			if ( in_array( $host, self::PREFIX_HOSTS, true ) && str_starts_with( $path, self::PREFIX ) ) {
				return true;
			}
			if ( '' === $query && in_array( "https://{$host}{$path}", self::EXACT, true ) ) {
				return true;
			}
		}

		return self::filtered( $uri );
	}

	private static function filtered( string $uri ): bool {
		// Only web schemes and RFC 8252 private-use schemes (which contain a dot) ever reach the filter, so javascript:,
		// data:, file: and the like are refused whatever a filter says.
		$scheme = strtolower( (string) strstr( $uri, ':', true ) );
		if ( ! preg_match( '/^[a-z][a-z0-9+.-]*$/', $scheme ) || ! ( in_array( $scheme, array( 'http', 'https' ), true ) || str_contains( $scheme, '.' ) ) ) {
			return false;
		}
		/**
		 * Allows one more redirect address. Return true only for an exact address you trust.
		 *
		 * @param bool   $allowed Whether it is allowed. False.
		 * @param string $uri     The redirect address.
		 */
		return true === apply_filters( 'aiwm_allowed_redirect', false, $uri );
	}
}
