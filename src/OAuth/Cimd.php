<?php
/**
 * Client ID Metadata Documents: a client whose id is an https link to its own metadata.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Http\SafeFetch;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Cimd {

	private const MAX_BYTES   = 5120;
	private const TIMEOUT     = 3;
	private const CACHE_OK    = 3600;
	private const CACHE_ERROR = 300;

	/**
	 * Replaces the fetch in tests only, since SafeFetch cannot pin a request that never leaves the machine.
	 *
	 * @var \Closure|null
	 */
	private static $fetch = null;

	/**
	 * Resolves a metadata document into a client, stores it, and caches the answer.
	 *
	 * @return array{client_id: string, client_name: string, redirect_uris: string[], auth_method: string, secret_hash: ?string, source: string}|WP_Error
	 */
	public static function resolve( string $url ): array|WP_Error {
		if ( ! self::is_document_url( $url ) ) {
			return self::refused( __( 'The client id is not a valid metadata document address.', 'ai-with-me' ) );
		}

		$cache  = Plugin::PREFIX . 'cimd_' . md5( $url );
		$cached = get_transient( $cache );
		if ( is_array( $cached ) && isset( $cached['client'] ) && is_array( $cached['client'] ) ) {
			// Stored again for a user who could connect, so a row pruned while cached is back and its created_at is
			// fresh for the rest of the connect. Anyone who cannot connect writes nothing, so an anonymous request
			// cannot keep a client row alive.
			$saved = current_user_can( 'edit_posts' ) ? self::save( $cached['client'] ) : null;
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$cached['client']['redirect_uris'] = Clients::still_allowed( $cached['client']['redirect_uris'] ?? null );
			return $cached['client'];
		}
		if ( is_array( $cached ) && isset( $cached['error'], $cached['message'] ) ) {
			return new WP_Error( (string) $cached['error'], (string) $cached['message'], array( 'status' => 400 ) );
		}

		// Fetching is for a signed-in user who could connect an app, so an anonymous visitor can never make us fetch.
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'fetch_not_allowed', __( 'Sign in to look this app up.', 'ai-with-me' ), array( 'status' => 403 ) );
		}
		$bucket                         = RateLimit::bucket( RateLimit::client_ip() );
		list( $per_ip, $ip_window )     = RateLimit::LIMITS['cimd_fetch'];
		list( $per_site, $site_window ) = RateLimit::LIMITS['cimd_fetch_site'];
		list( $per_user, $user_window ) = RateLimit::LIMITS['cimd_fetch_user'];
		if (
			RateLimit::record( 'cimd_fetch', $bucket, $ip_window ) > $per_ip
			|| RateLimit::record( 'cimd_fetch_site', 'site', $site_window ) > $per_site
			|| RateLimit::record( 'cimd_fetch_user', (string) get_current_user_id(), $user_window ) > $per_user
		) {
			return new WP_Error( 'too_many_requests', __( 'Too many client lookups. Try again later.', 'ai-with-me' ), array( 'status' => 429 ) );
		}

		$got = null === self::$fetch
			? SafeFetch::get( $url, self::MAX_BYTES, self::TIMEOUT )
			: ( self::$fetch )( $url, self::MAX_BYTES, self::TIMEOUT );

		if ( is_wp_error( $got ) ) {
			$got = new WP_Error( $got->get_error_code(), __( 'The client metadata document could not be fetched. It must be public, https, at most 5 KB, and must not redirect.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		$client = is_wp_error( $got ) ? $got : self::client( $url, $got['body'] );
		if ( is_wp_error( $client ) ) {
			set_transient(
				$cache,
				array(
					'error'   => $client->get_error_code(),
					'message' => $client->get_error_message(),
				),
				self::CACHE_ERROR
			);
			return $client;
		}

		$saved = self::save( $client );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		set_transient( $cache, array( 'client' => $client ), self::CACHE_OK );
		return $client;
	}

	/** A valid client id that is https, with a host, a path other than `/`, and no userinfo, fragment or dot segment. */
	private static function is_document_url( string $url ): bool {
		if ( ! Clients::is_id( $url ) || ! str_starts_with( $url, 'https://' ) || preg_match( '/[\\\\#]/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
		return is_array( $parts )
			&& '' !== (string) ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& '' !== $path && '/' !== $path
			&& ! array_intersect( explode( '/', $path ), array( '.', '..' ) )
			&& false === stripos( $url, '%2e' );
	}

	/**
	 * Validates a fetched document.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private static function client( string $url, string $body ): array|WP_Error {
		$doc = json_decode( $body, true );
		if ( ! is_array( $doc ) || array_is_list( $doc ) ) {
			return self::refused( __( 'The client metadata document is not a JSON object.', 'ai-with-me' ) );
		}
		if ( ! isset( $doc['client_id'] ) || $url !== $doc['client_id'] ) {
			return self::refused( __( 'The client metadata document names a different client id.', 'ai-with-me' ) );
		}
		$uris = Clients::redirect_uris( $doc['redirect_uris'] ?? null );
		if ( null === $uris ) {
			return new WP_Error( 'invalid_redirect_uri', __( 'The client metadata document lists a callback that is not allowed.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'token_endpoint_auth_method', $doc ) && 'none' !== $doc['token_endpoint_auth_method'] ) {
			return self::refused( __( 'A metadata document client must be a public client (token_endpoint_auth_method none).', 'ai-with-me' ) );
		}
		$name = Clients::name( $doc['client_name'] ?? null );
		return array(
			'client_id'     => $url,
			'client_name'   => '' !== $name ? $name : (string) wp_parse_url( $url, PHP_URL_HOST ),
			'redirect_uris' => $uris,
			'auth_method'   => 'none',
			'secret_hash'   => null,
			'source'        => 'cimd',
		);
	}

	/**
	 * Inserts or updates the client row, with created_at set to now: a lookup starts a connect, and Clients::prune()
	 * must not take the client before the grant exists. The key ignores trailing spaces, so a hit whose stored id is
	 * not byte-equal is refused rather than overwritten.
	 *
	 * @param array<string,mixed> $client Validated client.
	 */
	private static function save( array $client ): ?WP_Error {
		global $wpdb;
		$table  = Clients::table();
		$fields = array(
			'client_name'   => $client['client_name'],
			'redirect_uris' => (string) wp_json_encode( $client['redirect_uris'] ),
			'auth_method'   => 'none',
			'secret_hash'   => null,
			'source'        => 'cimd',
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$ok     = false;
		for ( $try = 0; $try < 2; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT client_id FROM %i WHERE client_id = %s', $table, $client['client_id'] ) );
			if ( null !== $stored ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ok = $stored === $client['client_id'] && false !== $wpdb->update( $table, $fields, array( 'client_id' => $stored ) );
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ok = (bool) $wpdb->insert(
				$table,
				$fields + array( 'client_id' => $client['client_id'] )
			);
			if ( $ok ) {
				break;
			}
		}
		return $ok ? null : new WP_Error( 'server_error', __( 'The client could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
	}

	private static function refused( string $message ): WP_Error {
		return new WP_Error( 'invalid_client_metadata', $message, array( 'status' => 400 ) );
	}
}
