<?php
/**
 * The default store: two tables in the site's own database. `aiwm_records` holds each record (its declared fields as
 * JSON, the copy that is read back); `aiwm_record_fields` holds one row per field value, which is what filters match.
 *
 * There are no transactions (a nested START TRANSACTION would commit an outer one). Instead each put writes a fresh
 * `rev` on the record and on its field rows, and a filter counts only field rows whose rev is the record's. So rows
 * left by a failed or a racing put never match: the put whose record lands last is the one its filters see, and a
 * failure leaves a record matching fewer filters, never more (a `not` on a field may then match it). The next put of
 * that id repairs it; delete removes the record, whose leftover rows are never read.
 *
 * Matching: field values compare as exact bytes; `text` ignores case (Unicode lower-casing) but not accents.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class TablesStore implements Provider {

	/** @param array<string,string> $fields Declared fields, name => type. */
	public function __construct( private readonly string $scope, private readonly array $fields, private readonly bool $read_only ) {}

	public static function records(): string {
		return $GLOBALS['wpdb']->prefix . Plugin::PREFIX . 'records';
	}

	public static function values(): string {
		return $GLOBALS['wpdb']->prefix . Plugin::PREFIX . 'record_fields';
	}

	/** Records an export reads per query. */
	private static int $page = 500;

	/** The last query's error as a WP_Error, or null. last_error is reset by every query. */
	private static function fault(): ?WP_Error {
		global $wpdb;
		return '' === $wpdb->last_error ? null : self::error();
	}

	private static function error(): WP_Error {
		return new WP_Error( 'aiwm_store_fault', __( 'The site\'s database did not answer.', 'ai-with-me' ) );
	}

	/**
	 * Runs a read through query(), so a false (a failed reconnect leaves last_error empty) is a fault, never an empty
	 * answer.
	 *
	 * @return object[]|WP_Error The rows.
	 */
	private static function read( string $sql ): array|WP_Error {
		global $wpdb;
		$n = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every caller passes prepare() output.
		return self::fault() ?? ( false === $n || ! is_array( $wpdb->last_result ) ? self::error() : $wpdb->last_result );
	}

	/** Runs a write; false from wpdb is a fault even when last_error is empty. */
	private static function run( string $sql ): int|WP_Error {
		global $wpdb;
		$n = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every caller passes prepare() output.
		return self::fault() ?? ( false === $n ? self::error() : (int) $n );
	}

	/** A field value as the fields table holds it. */
	private static function cell( mixed $v ): string {
		return is_bool( $v ) ? ( $v ? '1' : '0' ) : (string) $v;
	}

	public function put( Record $r ): bool|WP_Error {
		global $wpdb;
		$rev  = bin2hex( random_bytes( 16 ) );
		$done = self::run( $wpdb->prepare( 'DELETE FROM %i WHERE scope = %s AND record_id = %s', self::values(), $this->scope, $r->id ) );
		if ( ! is_wp_error( $done ) ) {
			$done = self::run(
				$wpdb->prepare(
					'INSERT INTO %i (scope, id, rev, owner, body, fields, created_at, updated_at) VALUES (%s, %s, %s, %d, %s, %s, %s, %s)
					ON DUPLICATE KEY UPDATE rev = VALUES(rev), owner = VALUES(owner), body = VALUES(body), fields = VALUES(fields), updated_at = VALUES(updated_at)',
					self::records(),
					$this->scope,
					$r->id,
					$rev,
					$r->owner,
					$r->body,
					(string) wp_json_encode( (object) $r->fields ),
					$r->created,
					$r->updated
				)
			);
		}
		$rows = array();
		foreach ( $r->fields as $name => $value ) {
			foreach ( is_array( $value ) ? $value : array( $value ) as $one ) {
				$rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %s)', $this->scope, $r->id, $rev, $name, self::cell( $one ) );
			}
		}
		if ( ! is_wp_error( $done ) && array() !== $rows ) {
			$done = self::run( $wpdb->prepare( 'INSERT INTO %i (scope, record_id, rev, name, value) VALUES ', self::values() ) . implode( ', ', $rows ) );
		}
		return is_wp_error( $done ) ? $done : true;
	}

	/** @param object $row A records row. */
	private static function record( object $row ): Record {
		$fields = json_decode( (string) $row->fields, true );
		return new Record( (string) $row->id, (int) $row->owner, is_array( $fields ) ? $fields : array(), (string) $row->body, (string) $row->created_at, (string) $row->updated_at );
	}

	public function get( string $id ): Record|null|WP_Error {
		global $wpdb;
		$rows = self::read( $wpdb->prepare( 'SELECT * FROM %i WHERE scope = %s AND id = %s', self::records(), $this->scope, $id ) );
		return is_wp_error( $rows ) ? $rows : ( array() === $rows ? null : self::record( $rows[0] ) );
	}

	/** A field-value test on record r, as SQL. */
	private function has( string $name, array $values ): string {
		global $wpdb;
		$in = implode( ', ', array_map( static fn( $v ) => $wpdb->prepare( 'CAST(%s AS BINARY)', self::cell( $v ) ), $values ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is built from prepare() above.
		return $wpdb->prepare( 'EXISTS (SELECT 1 FROM %i f WHERE f.scope = r.scope AND f.record_id = r.id AND f.rev = r.rev AND f.name = %s', self::values(), $name ) . " AND CAST(f.value AS BINARY) IN ({$in}))";
	}

	/**
	 * A filter as SQL on record r, every key true at once. Checked has validated it.
	 *
	 * @param array<string,mixed> $where The filter.
	 */
	private function sql( array $where ): string {
		global $wpdb;
		$parts = array();
		foreach ( $where as $key => $value ) {
			if ( 'owner' === $key ) {
				$parts[] = $wpdb->prepare( 'r.owner = %d', $value );
			} elseif ( 'text' === $key ) {
				foreach ( preg_split( '/\s+/', trim( $value ) ) as $word ) {
					$parts[] = $wpdb->prepare( 'CAST(LOWER(r.body) AS BINARY) LIKE CAST(%s AS BINARY)', '%' . $wpdb->esc_like( mb_strtolower( $word ) ) . '%' );
				}
			} elseif ( 'not' === $key ) {
				foreach ( $value as $k => $v ) {
					$parts[] = 'owner' === $k ? $wpdb->prepare( 'r.owner <> %d', $v ) : 'NOT ' . $this->has( $k, array( $v ) );
				}
			} elseif ( 'or' === $key ) {
				$parts[] = '(' . implode( ' OR ', array_map( fn( $w ) => '(' . $this->sql( $w ) . ')', $value ) ) . ')';
			} else {
				$parts[] = $this->has( $key, is_array( $value ) ? $value['any'] : array( $value ) );
			}
		}
		return array() === $parts ? '1=1' : implode( ' AND ', $parts );
	}

	public function query( array $where, int $limit ): array|WP_Error {
		global $wpdb;
		$rows = self::read(
			$wpdb->prepare( 'SELECT r.* FROM %i r WHERE r.scope = %s AND ', self::records(), $this->scope )
			. $this->sql( $where )
			. $wpdb->prepare( ' ORDER BY r.updated_at DESC, r.id LIMIT %d', $limit )
		);
		return is_wp_error( $rows ) ? $rows : array_map( array( self::class, 'record' ), $rows );
	}

	public function delete( string $id ): bool|WP_Error {
		global $wpdb;
		$gone = self::run( $wpdb->prepare( 'DELETE FROM %i WHERE scope = %s AND id = %s', self::records(), $this->scope, $id ) );
		if ( is_wp_error( $gone ) ) {
			return $gone;
		}
		// A leftover field row is never read without its record, so a fault here loses nothing.
		self::run( $wpdb->prepare( 'DELETE FROM %i WHERE scope = %s AND record_id = %s', self::values(), $this->scope, $id ) );
		return $gone > 0;
	}

	public function count( array $where ): int|WP_Error {
		global $wpdb;
		$rows = self::read( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i r WHERE r.scope = %s AND ', self::records(), $this->scope ) . $this->sql( $where ) );
		return is_wp_error( $rows ) ? $rows : (int) ( $rows[0]->n ?? 0 );
	}

	/** In pages, oldest first; throws StoreFault if the database stops answering part-way. */
	public function export(): iterable|WP_Error {
		global $wpdb;
		$after = null;
		do {
			$from = null === $after ? '' : $wpdb->prepare( ' AND (created_at, id) > (%s, %s)', $after->created_at, $after->id );
			$rows = self::read( $wpdb->prepare( 'SELECT * FROM %i WHERE scope = %s', self::records(), $this->scope ) . $from . $wpdb->prepare( ' ORDER BY created_at, id LIMIT %d', self::$page ) );
			if ( is_wp_error( $rows ) ) {
				throw new StoreFault( 'The site\'s database stopped answering during an export.' );
			}
			foreach ( $rows as $row ) {
				yield self::record( $row );
				$after = $row;
			}
		} while ( count( $rows ) === self::$page );
	}

	public function import( iterable $records ): array|WP_Error {
		$out = array(
			'added'   => 0,
			'skipped' => 0,
			'refused' => 0,
		);
		foreach ( $records as $r ) {
			$had = $this->get( $r->id );
			$ok  = is_wp_error( $had ) ? $had : ( null === $had ? $this->put( $r ) : null );
			if ( is_wp_error( $ok ) ) {
				$ok->add_data( $out );
				return $ok;
			}
			null === $ok ? ++$out['skipped'] : ++$out['added'];
		}
		return $out;
	}

	public function read_only(): bool {
		return $this->read_only;
	}

	public static function purge_scope( string $scope ): int|WP_Error {
		global $wpdb;
		$n = self::run( $wpdb->prepare( 'DELETE FROM %i WHERE scope = %s', self::records(), $scope ) );
		if ( ! is_wp_error( $n ) ) {
			self::run( $wpdb->prepare( 'DELETE FROM %i WHERE scope = %s', self::values(), $scope ) );
		}
		return $n;
	}

	public static function purge_owner( int $owner ): int|WP_Error {
		global $wpdb;
		$rows = self::run( $wpdb->prepare( 'DELETE f FROM %i f JOIN %i r ON r.scope = f.scope AND r.id = f.record_id WHERE r.owner = %d', self::values(), self::records(), $owner ) );
		return is_wp_error( $rows ) ? $rows : self::run( $wpdb->prepare( 'DELETE FROM %i WHERE owner = %d', self::records(), $owner ) );
	}
}
