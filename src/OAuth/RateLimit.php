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
	 * signed-in user, `secret_fail` per `client_id|bucket`, counting wrong client_secret_post secrets only, and
	 * `setting_change` once for the site, counting an app's settings changes and never a person's undo (#177), and
	 * `ai_image` per signed-in user: each draft's featured image spends the site owner's own AI credit (#364).
	 */
	public const LIMITS = array(
		'ai_image'        => array( 10, 3600 ),
		'register'        => array( 60, 3600 ),
		'cimd_fetch'      => array( 10, 600 ),
		'cimd_fetch_site' => array( 100, 3600 ),
		'cimd_fetch_user' => array( 10, 600 ),
		'secret_fail'     => array( 20, 900 ),
		'setting_change'  => array( 20, 3600 ),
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

	/** Site Health info: which address the rate limits see. */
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

	/**
	 * Counts one event in one statement, so parallel requests never lose a count, and returns the new count. A caller
	 * holding a cap compares this return value. Every caller is an abuse control, so a count that cannot be taken (a
	 * failed write, or no row after it) is PHP_INT_MAX: over any limit.
	 */
	public static function record( string $name, string $key, int $window ): int {
		global $wpdb;
		$option = self::option( $name, $key, $window );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wrote = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $wpdb->options, $option ) );
		$count = false === $wrote ? null : self::read( $option );
		return $count ?? PHP_INT_MAX;
	}

	/** Deletes counter rows whose window has ended (the name's last part). Returns how many. */
	public static function purge(): int {
		return OneTime::purge_where( self::OPTION_PREFIX, '/_(\d+)$/' );
	}

	/** Read straight from the table: the options cache would hide other workers' increments. Null for no row or a failed read. */
	private static function read( string $option ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		return null === $value ? null : (int) $value;
	}

	/** The row for the window holding now; windows are aligned to multiples of their length. */
	private static function option( string $name, string $key, int $window ): string {
		$end = ( intdiv( time(), $window ) + 1 ) * $window;
		return self::OPTION_PREFIX . $name . '_' . md5( $key ) . '_' . $end;
	}
}
