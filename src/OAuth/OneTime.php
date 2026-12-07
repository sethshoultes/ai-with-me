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
	 * once, so the caller never acts on a value the row no longer holds. A database fault is a server_error, never null.
	 */
	public static function take( string $kind, string $secret ): array|WP_Error|null {
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			$row = self::find( $kind, $secret );
			if ( ! is_array( $row ) ) {
				return $row;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$n = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->options, $row['option_name'], $row['option_value'] ) );
			if ( false === $n ) {
				return self::fault();
			}
			if ( 1 === (int) $n ) {
				return self::data( $row );
			}
		}
		return null;
	}

	/** A live row's data, left in place; null when it is missing or expired; a server_error on a database fault. */
	public static function read( string $kind, string $secret ): array|WP_Error|null {
		$row = self::find( $kind, $secret );
		return is_array( $row ) ? self::data( $row ) : $row;
	}

	/**
	 * Deletes the row only while it still holds exactly $data. False when it is missing or holds something else; a
	 * server_error on a database fault.
	 *
	 * @param array<string,mixed> $data The value read().
	 */
	public static function drop( string $kind, string $secret, array $data ): bool|WP_Error {
		global $wpdb;
		$row = self::find( $kind, $secret );
		if ( ! is_array( $row ) ) {
			return $row ?? false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->options, $row['option_name'], (string) wp_json_encode( $data ) ) );
		return false === $n ? self::fault() : 1 === (int) $n;
	}

	/**
	 * Takes a live row and turns it into a row of $into_kind holding $data for $ttl seconds, in one UPDATE, so there is
	 * no moment when neither exists. Returns the taken row's data; null when it is missing, already taken or expired;
	 * a server_error when the database fails.
	 *
	 * @param array<string,mixed> $data The new row's value.
	 */
	public static function take_into( string $kind, string $secret, string $into_kind, array $data, int $ttl ): array|WP_Error|null {
		global $wpdb;
		self::purge( $into_kind );
		$row = self::find( $kind, $secret );
		if ( ! is_array( $row ) ) {
			return $row;
		}
		if ( self::end( $row ) <= time() ) {
			return null;
		}
		// Matched on the value read too, as in take().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET option_name = %s, option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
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
	 * expired; a server_error when the database fails.
	 */
	public static function replace( string $kind, string $secret, array $data ): bool|WP_Error {
		global $wpdb;
		$row = self::find( $kind, $secret );
		if ( ! is_array( $row ) || self::end( $row ) <= time() ) {
			return $row instanceof WP_Error ? $row : false;
		}
		// By its exact name, the expiry read in PHP: SUBSTRING_INDEX is MySQL's only (#162). A row taken since matches none.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->update( $wpdb->options, array( 'option_value' => (string) wp_json_encode( $data ) ), array( 'option_name' => $row['option_name'] ) );
		return false === $n ? self::fault() : 1 === (int) $n;
	}

	/** Deletes rows of $kind whose expiry has passed, matching only names of exactly the shape put() writes. Returns how many. */
	public static function purge( string $kind ): int {
		return self::purge_where( Plugin::PREFIX . $kind . '_', '/^' . preg_quote( Plugin::PREFIX . $kind, '/' ) . '_[0-9a-f]{64}_(\d+)$/' );
	}

	/**
	 * Deletes the rows named $like… whose whole name matches $shape and whose expiry (its one group) has passed. The
	 * shape and expiry are read in PHP, so this runs alike on MySQL, MariaDB and SQLite: SUBSTRING_INDEX and REGEXP are
	 * MySQL's only (#162). Each name holds its expiry, so deleting an expired name never takes a live row.
	 */
	public static function purge_where( string $like, string $shape ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $like ) . '%' ) );
		$n     = 0;
		foreach ( $names as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$n += preg_match( $shape, (string) $name, $m ) && (int) $m[1] <= time() ? (int) $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ) : 0;
		}
		return $n;
	}

	/**
	 * The row for $secret, expired or not; null when there is none; a server_error when the read failed, which
	 * get_row() would otherwise report as no row.
	 *
	 * @return array{option_name: string, option_value: string}|WP_Error|null
	 */
	private static function find( string $kind, string $secret ): array|WP_Error|null {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s LIMIT 1', $wpdb->options, $wpdb->esc_like( self::prefix( $kind, $secret ) ) . '%' ), ARRAY_A );
		if ( is_array( $row ) ) {
			return array_map( 'strval', $row );
		}
		// last_error is reset by every query query() runs. Its early exits reset nothing: a not-ready wpdb (WordPress bails
		// before that in a request) and a query a 'query' filter emptied, after which get_row() returns the previous result.
		return '' === $wpdb->last_error ? null : self::fault();
	}

	/**
	 * A live row's decoded value, or null when it has expired or does not decode.
	 *
	 * @param array{option_name: string, option_value: string} $row A row.
	 * @return array<string,mixed>|null
	 */
	private static function data( array $row ): ?array {
		$data = json_decode( $row['option_value'], true );
		return self::end( $row ) > time() && is_array( $data ) ? $data : null;
	}

	private static function fault(): WP_Error {
		return new WP_Error( 'server_error', __( 'The sign-in record could not be read or saved.', 'ai-with-me' ), array( 'status' => 500 ) );
	}

	/** @param array{option_name: string} $row A row; its expiry is the name's last part. */
	private static function end( array $row ): int {
		return (int) substr( $row['option_name'], (int) strrpos( $row['option_name'], '_' ) + 1 );
	}

	private static function prefix( string $kind, string $secret ): string {
		return Plugin::PREFIX . $kind . '_' . hash( 'sha256', $secret ) . '_';
	}
}
