<?php
/**
 * Single-use secrets with an expiry: one option row per secret, keyed by its hash, taken with an atomic DELETE.
 *
 * Plain SQL rather than transients: with a persistent object cache a transient never reaches the table, and two
 * requests could both read one before either deleted it.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class OneTime {

	/**
	 * Stores $data under sha256($secret) for $ttl seconds, as `aiwm_<kind>_<hash>_<expiry>`, and deletes expired rows
	 * of the same kind.
	 *
	 * @param array<string,mixed> $data Stored value.
	 */
	public static function put( string $kind, string $secret, array $data, int $ttl ): bool {
		global $wpdb;
		self::purge( $kind );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => self::prefix( $kind, $secret ) . ( time() + $ttl ),
				'option_value' => (string) wp_json_encode( $data ),
				'autoload'     => 'off',
			)
		);
	}

	/**
	 * Deletes the row and returns its data, or null when it is missing, already taken or expired. Only the request
	 * whose DELETE removed the row gets it.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function take( string $kind, string $secret ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s LIMIT 1', $wpdb->options, $wpdb->esc_like( self::prefix( $kind, $secret ) ) . '%' ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $row['option_name'] ) ) ) {
			return null;
		}
		$end  = (int) substr( (string) $row['option_name'], (int) strrpos( (string) $row['option_name'], '_' ) + 1 );
		$data = json_decode( (string) $row['option_value'], true );
		return $end > time() && is_array( $data ) ? $data : null;
	}

	/** Deletes rows of $kind whose expiry has passed, matching only names of exactly the shape put() writes. Returns how many. */
	public static function purge( string $kind ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE option_name LIKE %s AND option_name REGEXP %s AND CAST(SUBSTRING_INDEX(option_name, '_', -1) AS UNSIGNED) <= %d",
				$wpdb->options,
				$wpdb->esc_like( Plugin::PREFIX . $kind . '_' ) . '%',
				'^' . Plugin::PREFIX . $kind . '_[0-9a-f]{64}_[0-9]+$',
				time()
			)
		);
		return (int) $n;
	}

	private static function prefix( string $kind, string $secret ): string {
		return Plugin::PREFIX . $kind . '_' . hash( 'sha256', $secret ) . '_';
	}
}
