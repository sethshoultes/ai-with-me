<?php
/**
 * OAuth clients: dynamic registration (RFC 7591) and lookup.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Clients {

	public const AUTH_METHODS = array( 'none', 'client_secret_post' );

	private const RESPONSE_TYPES = array( 'code' );

	/** Longest client id: the width of the client_id column, which would silently truncate a longer one. Longer ids are unknown and never fetched. */
	public const MAX_ID = 191;

	/** Bounds on what a registration can make us store. */
	public const MAX_REDIRECTS     = 10;
	private const MAX_REDIRECT_LEN = 2000;
	public const MAX_NAME          = 100;

	/** Registers a client and returns the registration response. */
	public static function register( array $body ): array|WP_Error {
		list( $max, $window ) = RateLimit::LIMITS['register'];
		if ( RateLimit::record( 'register', RateLimit::bucket( RateLimit::client_ip() ), $window ) > $max ) {
			return new WP_Error( 'too_many_requests', __( 'Too many registrations from this address. Try again later.', 'ai-with-me' ), array( 'status' => 429 ) );
		}

		$uris = self::redirect_uris( $body['redirect_uris'] ?? null );
		if ( null === $uris ) {
			return new WP_Error( 'invalid_redirect_uri', __( 'redirect_uris must list the app\'s allowed callback addresses.', 'ai-with-me' ), array( 'status' => 400 ) );
		}

		$method = $body['token_endpoint_auth_method'] ?? 'none';
		if ( ! is_string( $method ) || ! in_array( $method, self::AUTH_METHODS, true ) ) {
			return self::bad_metadata( __( 'token_endpoint_auth_method must be none or client_secret_post.', 'ai-with-me' ) );
		}

		$grants = self::honoured( $body, 'grant_types', Metadata::GRANT_TYPES );
		$types  = self::honoured( $body, 'response_types', self::RESPONSE_TYPES );
		if ( null === $grants || null === $types ) {
			return self::bad_metadata( __( 'grant_types and response_types must be lists of strings.', 'ai-with-me' ) );
		}

		// RFC 7591 makes the name optional, so a nameless client is shown by its first callback's host.
		$name = self::name( $body['client_name'] ?? null );
		if ( '' === $name ) {
			$name = self::name( (string) wp_parse_url( $uris[0], PHP_URL_HOST ) );
		}
		if ( '' === $name ) {
			return self::bad_metadata( __( 'client_name must name the app when its callback has no host.', 'ai-with-me' ) );
		}

		$id     = wp_generate_uuid4();
		$secret = 'client_secret_post' === $method ? wp_generate_password( 40, false ) : null;
		if ( ! self::insert( $id, $name, $uris, $method, null === $secret ? null : hash( 'sha256', $secret ), 'dcr' ) ) {
			return new WP_Error( 'server_error', __( 'The client could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
		}

		$reply = array(
			'client_id'                  => $id,
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => $uris,
			'grant_types'                => $grants,
			'response_types'             => $types,
			'token_endpoint_auth_method' => $method,
		);
		if ( null !== $secret ) {
			$reply['client_secret']            = $secret;
			$reply['client_secret_expires_at'] = 0;
		}
		return $reply;
	}

	/**
	 * Looks a client up. Only the authorize step passes $may_fetch, which resolves an https id as a metadata document
	 * and falls back to the stored row when the fetch is refused or fails. Nothing else ever fetches.
	 *
	 * @return array{client_id: string, client_name: string, redirect_uris: string[], auth_method: string, secret_hash: ?string, source: string}|null
	 */
	public static function find( string $client_id, bool $may_fetch = false ): ?array {
		if ( ! self::is_id( $client_id ) ) {
			return null;
		}
		if ( $may_fetch && str_starts_with( $client_id, 'https://' ) ) {
			$c = Cimd::resolve( $client_id );
			if ( ! is_wp_error( $c ) ) {
				return $c;
			}
			// A document that was read and is wrong is not served from an older copy; an unreachable one is.
			if ( ! in_array( $c->get_error_code(), array( 'too_many_requests', 'fetch_failed', 'fetch_unavailable' ), true ) ) {
				return null;
			}
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', self::table(), $client_id ), ARRAY_A );
		// The column ignores trailing spaces when it compares, so the stored id must also match byte for byte.
		return is_array( $row ) && $row['client_id'] === $client_id ? self::shape( $row ) : null;
	}

	/** Printable ASCII, 1 to MAX_ID characters: the only ids the ascii column can hold exactly. */
	public static function is_id( string $client_id ): bool {
		return 1 === preg_match( '/^[\x21-\x7e]{1,' . self::MAX_ID . '}$/D', $client_id );
	}

	/** Stores one client row: dcr (registered), or site (the site's own, Seth's Client ID fallback; never pruned). */
	private static function insert( string $id, string $name, array $uris, string $method, ?string $secret_hash, string $source ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (bool) $wpdb->insert(
			self::table(),
			array(
				'client_id'     => $id,
				'client_name'   => $name,
				'redirect_uris' => (string) wp_json_encode( $uris ),
				'auth_method'   => $method,
				'secret_hash'   => $secret_hash,
				'source'        => $source,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/** The site's public client for an app with fixed callbacks (Muse message 62), reused; made only when $make (Fable on #251). */
	public static function site_client( string $name, array $callbacks, bool $make ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT client_id FROM %i WHERE source = %s AND client_name = %s ORDER BY created_at, client_id LIMIT 1', self::table(), 'site', $name ) );
		if ( null === $id && $make ) {
			$id = wp_generate_uuid4();
			if ( ! self::insert( $id, $name, $callbacks, 'none', null, 'site' ) ) {
				return null;
			}
		}
		return null === $id ? null : (string) $id;
	}

	/** After a Disconnect all of $name: drops the site's client for it once no live grant uses it, so the next one is new. */
	public static function drop_unused_site_client( string $name ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE c FROM %i c LEFT JOIN %i g ON g.client_id = c.client_id AND g.revoked_at IS NULL WHERE c.source = %s AND c.client_name = %s AND g.id IS NULL', self::table(), $wpdb->prefix . Plugin::PREFIX . 'grants', 'site', $name ) );
	}

	/**
	 * Deletes clients with no grant, never given one or left with none by Tokens::purge_revoked(), once a day has
	 * passed since they registered or were last looked up. Returns how many.
	 *
	 * @param int $age Seconds a client may wait for its first grant.
	 */
	public static function prune( int $age = DAY_IN_SECONDS ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query(
			$wpdb->prepare(
				'DELETE c FROM %i c LEFT JOIN %i g ON g.client_id = c.client_id WHERE g.id IS NULL AND c.source IN (%s, %s) AND c.created_at < %s',
				self::table(),
				$wpdb->prefix . Plugin::PREFIX . 'grants',
				'dcr',
				'cimd',
				gmdate( 'Y-m-d H:i:s', time() - $age )
			)
		);
		return (int) $n;
	}

	/**
	 * Every entry a string that passes the allowlist, with at least one, or null.
	 *
	 * @return string[]|null
	 */
	public static function redirect_uris( $uris ): ?array {
		if ( ! is_array( $uris ) || ! array_is_list( $uris ) || array() === $uris || count( $uris ) > self::MAX_REDIRECTS ) {
			return null;
		}
		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || strlen( $uri ) > self::MAX_REDIRECT_LEN || ! Redirects::is_allowed( $uri ) ) {
				return null;
			}
		}
		return array_values( array_unique( $uris ) );
	}

	/**
	 * A display name: plain text without bidi or invisible characters, which could make it read as another app's name,
	 * at most 100 characters. Empty when nothing is left.
	 */
	public static function name( $name ): string {
		if ( ! is_string( $name ) ) {
			return '';
		}
		$name = (string) preg_replace( '/[\x{00AD}\x{061C}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', sanitize_text_field( $name ) );
		return trim( mb_substr( trim( $name ), 0, self::MAX_NAME ) );
	}

	/**
	 * The redirects that still pass the allowlist, so one a filter has since dropped stops working.
	 *
	 * @param mixed $uris Stored or cached list.
	 * @return string[]
	 */
	public static function still_allowed( $uris ): array {
		return is_array( $uris ) ? array_values( array_filter( $uris, static fn( $u ) => is_string( $u ) && Redirects::is_allowed( $u ) ) ) : array();
	}

	/** The client row as returned by find. */
	public static function shape( array $row ): array {
		return array(
			'client_id'     => (string) $row['client_id'],
			'client_name'   => (string) $row['client_name'],
			'redirect_uris' => self::still_allowed( json_decode( (string) $row['redirect_uris'], true ) ),
			'auth_method'   => (string) $row['auth_method'],
			'secret_hash'   => null === $row['secret_hash'] ? null : (string) $row['secret_hash'],
			'source'        => (string) $row['source'],
		);
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . 'clients';
	}

	/**
	 * The requested values we honour, or all we honour when none was asked for or none asked for is honoured.
	 *
	 * @param string[]            $honoured What we support.
	 * @return string[]|null Null when the field is not a list of strings.
	 */
	private static function honoured( array $body, string $field, array $honoured ): ?array {
		if ( ! isset( $body[ $field ] ) ) {
			return $honoured;
		}
		$asked = $body[ $field ];
		if ( ! is_array( $asked ) || ! array_is_list( $asked ) || array_filter( $asked, static fn( $v ) => ! is_string( $v ) ) ) {
			return null;
		}
		$both = array_values( array_intersect( $honoured, $asked ) );
		return array() === $both ? $honoured : $both;
	}

	private static function bad_metadata( string $message ): WP_Error {
		return new WP_Error( 'invalid_client_metadata', $message, array( 'status' => 400 ) );
	}
}
