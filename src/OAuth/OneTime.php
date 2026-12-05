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
use WP_Error;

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
	 * whose DELETE removed the row gets it, and only with the value it read: a row rewritten in between is read again
	 * once, so the caller never acts on a value the row no longer holds.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function take( string $kind, string $secret ): ?array {
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			$row = self::find( $kind, $secret );
			if ( null === $row ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, $row['option_name'], $row['option_value'] ) ) ) {
				$data = json_decode( (string) $row['option_value'], true );
				return self::end( $row ) > time() && is_array( $data ) ? $data : null;
			}
		}
		return null;
	}

	/**
	 * Takes a live row and turns it into a row of $into_kind holding $data for $ttl seconds, in one UPDATE, so there is
	 * no moment when neither exists. Returns the taken row's data; null when it is missing, already taken or expired;
	 * a server_error when the database fails.
	 *
	 * @param array<string,mixed> $data The new row's value.
	 * @return array<string,mixed>|WP_Error|null
	 */
	public static function take_into( string $kind, string $secret, string $into_kind, array $data, int $ttl ): array|WP_Error|null {
		global $wpdb;
		self::purge( $into_kind );
		$row = self::find( $kind, $secret );
		if ( null === $row || self::end( $row ) <= time() ) {
			return null;
		}
		// Matched on the value read too, as in take().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET option_name = %s, option_value = %s WHERE option_name = %s AND BINARY option_value = %s',
				$wpdb->options,
				self::prefix( $into_kind, $secret ) . ( time() + $ttl ),
				(string) wp_json_encode( $data ),
				$row['option_name'],
				$row['option_value']
			)
		);
		if ( false === $n ) {
			return new WP_Error( 'server_error', __( 'The authorization code could not be recorded as used.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$taken = json_decode( (string) $row['option_value'], true );
		return 1 === (int) $n && is_array( $taken ) ? $taken : null;
	}

	/**
	 * Replaces the data of a live row in one UPDATE, keeping its expiry. False when the row is missing, taken or
	 * expired.
	 *
	 * @param array<string,mixed> $data New value.
	 */
	public static function replace( string $kind, string $secret, array $data ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET option_value = %s WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_name, '_', -1) AS UNSIGNED) > %d",
				$wpdb->options,
				(string) wp_json_encode( $data ),
				$wpdb->esc_like( self::prefix( $kind, $secret ) ) . '%',
				time()
			)
		);
		return 1 === (int) $n;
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

	/** @return array{option_name: string, option_value: string}|null The row for $secret, expired or not. */
	private static function find( string $kind, string $secret ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s LIMIT 1', $wpdb->options, $wpdb->esc_like( self::prefix( $kind, $secret ) ) . '%' ), ARRAY_A );
		return is_array( $row ) ? array_map( 'strval', $row ) : null;
	}

	/** @param array{option_name: string} $row A row; its expiry is the name's last part. */
	private static function end( array $row ): int {
		return (int) substr( $row['option_name'], (int) strrpos( $row['option_name'], '_' ) + 1 );
	}

	private static function prefix( string $kind, string $secret ): string {
		return Plugin::PREFIX . $kind . '_' . hash( 'sha256', $secret ) . '_';
	}
}
