<?php
/**
 * Fixed-window counters, one option row per key and window, incremented atomically in SQL.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class RateLimit {

	/**
	 * Name => [most allowed, window in seconds]. Bearer tokens and codes are never limited, so a valid one is never refused.
	 * `register` and `cimd_fetch` count per IP bucket, `cimd_fetch_site` once for the site, `cimd_fetch_user` per
	 * signed-in user, and `secret_fail` per `client_id|bucket`, counting wrong client_secret_post secrets only.
	 */
	public const LIMITS = array(
		'register'        => array( 60, 3600 ),
		'cimd_fetch'      => array( 10, 600 ),
		'cimd_fetch_site' => array( 100, 3600 ),
		'cimd_fetch_user' => array( 10, 600 ),
		'secret_fail'     => array( 20, 900 ),
	);

	/** Counter option names start with this and end with `_<window end, unix time>`. */
	public const OPTION_PREFIX = Plugin::PREFIX . 'rl_';

	/** The caller's address: REMOTE_ADDR, or what `aiwm_client_ip` says behind a trusted proxy. Both are validated. */
	public static function client_ip(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- validated by filter_var.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';

		/**
		 * The client address used for rate limits. Only trust a forwarded header from a proxy you run.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$filtered = apply_filters( 'aiwm_client_ip', $ip );
		return is_string( $filtered ) && filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $ip;
	}

	/**
	 * Site Health info: which address the rate limits see.
	 *
	 * @param array<string,mixed> $info Debug sections.
	 * @return array<string,mixed>
	 */
	public static function debug_information( array $info ): array {
		$filtered           = has_filter( 'aiwm_client_ip' );
		$info['ai-with-me'] = array(
			'label'  => __( 'AI With Me', 'ai-with-me' ),
			'fields' => array(
				'client_ip' => array(
					'label' => __( 'Client address for rate limits', 'ai-with-me' ),
					'value' => $filtered
						? __( 'Set by the aiwm_client_ip filter.', 'ai-with-me' )
						: __( 'REMOTE_ADDR. Behind a reverse proxy or CDN every visitor shares the proxy\'s address, so one caller can use up the limits for everyone; add an aiwm_client_ip filter that reads your proxy\'s client header.', 'ai-with-me' ),
					'debug' => $filtered ? 'filter' : 'remote_addr',
				),
			),
		);
		return $info;
	}

	/** IPv4 as is, an IPv4-mapped IPv6 address as its IPv4, other IPv6 by its /64, since one host usually holds a whole /64. */
	public static function bucket( string $ip ): string {
		$packed = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $ip ) : false;
		if ( ! is_string( $packed ) || 16 !== strlen( $packed ) ) {
			return $ip;
		}
		if ( 0 === strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}
		return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/** Whether the current window already holds $max events. Read only. */
	public static function exceeded( string $name, string $key, int $max ): bool {
		return self::count( $name, $key, self::LIMITS[ $name ][1] ?? 0 ) >= $max;
	}

	/**
	 * Counts one event in one statement, so parallel requests never lose a count, and returns the new count. A caller
	 * that must hold a hard cap compares this return value rather than calling exceeded() first.
	 */
	public static function record( string $name, string $key, int $window ): int {
		global $wpdb;
		$option = self::option( $name, $key, $window );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $wpdb->options, $option ) );
		return self::read( $option );
	}

	/** Deletes counter rows whose window has ended. Returns how many. */
	public static function purge(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_name, '_', -1) AS UNSIGNED) <= %d", $wpdb->options, $wpdb->esc_like( self::OPTION_PREFIX ) . '%', time() ) );
		return (int) $n;
	}

	private static function count( string $name, string $key, int $window ): int {
		return $window > 0 ? self::read( self::option( $name, $key, $window ) ) : 0;
	}

	/** Read straight from the table: the options cache would hide other workers' increments. */
	private static function read( string $option ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
	}

	/** The row for the window holding now; windows are aligned to multiples of their length. */
	private static function option( string $name, string $key, int $window ): string {
		$end = ( intdiv( time(), $window ) + 1 ) * $window;
		return self::OPTION_PREFIX . $name . '_' . md5( $key ) . '_' . $end;
	}
}
