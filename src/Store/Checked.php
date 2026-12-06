<?php
/**
 * Wraps a provider and checks every record and filter against the feature's declared fields, so providers only ever
 * see valid input.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Checked implements Store {

	public const MAX_LIMIT = 1000;

	public const MAX_WORDS = 10;

	/** The longest string field value or list item: what the tables provider can index. */
	public const MAX_VALUE = 191;

	private const TIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D';

	/** wp_is_uuid() has no /D, so its $ also matches before a trailing newline. */
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

	/**
	 * @param array<string,string> $fields     Declared fields, name => type.
	 * @param bool                 $site_owned Whether owner 0, the site, is accepted as well as a user id: only in a named
	 *                                         store declared site-owned, never in a feature's own store (#113).
	 */
	public function __construct( private readonly Provider $inner, private readonly array $fields, private readonly bool $site_owned = false ) {}

	/** A real UTC date and time in `Y-m-d H:i:s`, not just its shape. */
	private static function is_time( string $t ): bool {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $t, new \DateTimeZone( 'UTC' ) );
		return 1 === preg_match( self::TIME, $t ) && false !== $d && $d->format( 'Y-m-d H:i:s' ) === $t;
	}

	/** The first thing wrong with $r, or null. */
	public function problem( Record $r ): ?string {
		if ( 1 !== preg_match( self::UUID, $r->id ) ) {
			return 'id is not a UUID';
		}
		if ( $r->owner < 1 && ! ( $this->site_owned && 0 === $r->owner ) ) {
			return 'owner is not a user id';
		}
		if ( ! self::is_time( $r->created ) || ! self::is_time( $r->updated ) ) {
			return 'created and updated must be UTC Y-m-d H:i:s';
		}
		foreach ( $r->fields as $name => $value ) {
			$problem = $this->value_problem( (string) $name, $value );
			if ( null !== $problem ) {
				return $problem;
			}
		}
		return null;
	}

	private function value_problem( string $name, mixed $value ): ?string {
		$type = $this->fields[ $name ] ?? null;
		$ok   = match ( $type ) {
			'string' => is_string( $value ) && mb_strlen( $value ) <= self::MAX_VALUE,
			'int'    => is_int( $value ),
			'bool'   => is_bool( $value ),
			'list'   => is_array( $value ) && array_is_list( $value ) && array() === array_filter( $value, static fn( $v ) => ! is_string( $v ) || mb_strlen( $v ) > self::MAX_VALUE ),
			default  => false,
		};
		if ( null === $type ) {
			return "{$name} is not a declared field";
		}
		return $ok ? null : "{$name} is not a {$type} (strings at most " . self::MAX_VALUE . ' characters)';
	}

	/** The first thing wrong with a filter, or null. */
	private function where_problem( array $where, bool $top = true ): ?string {
		foreach ( $where as $key => $value ) {
			if ( 'owner' === $key ) {
				$problem = is_int( $value ) ? null : 'owner is not an int';
			} elseif ( 'text' === $key ) {
				$words   = is_string( $value ) ? preg_split( '/\s+/', trim( $value ), -1, PREG_SPLIT_NO_EMPTY ) : array();
				$problem = array() === $words ? 'text is empty' : ( count( $words ) > self::MAX_WORDS ? 'text has more than ' . self::MAX_WORDS . ' words' : null );
			} elseif ( 'not' === $key ) {
				$problem = $this->not_problem( $value );
			} elseif ( 'or' === $key ) {
				$problem = $top ? $this->or_problem( $value ) : 'or may not be nested';
			} elseif ( 'list' === ( $this->fields[ $key ] ?? null ) ) {
				$problem = is_string( $value ) || ( is_array( $value ) && array( 'any' ) === array_keys( $value ) && null === $this->value_problem( $key, $value['any'] ) && array() !== $value['any'] ) ? null : "{$key} needs a string or ['any' => [...]]";
			} else {
				$problem = $this->value_problem( (string) $key, $value );
			}
			if ( null !== $problem ) {
				return $problem;
			}
		}
		return null;
	}

	private function not_problem( mixed $value ): ?string {
		if ( ! is_array( $value ) || array() === $value ) {
			return 'not needs [key => value]';
		}
		foreach ( $value as $key => $v ) {
			$scalar = 'owner' === $key ? is_int( $v ) : ( in_array( $this->fields[ $key ] ?? null, array( 'string', 'int', 'bool' ), true ) && null === $this->value_problem( (string) $key, $v ) );
			if ( ! $scalar ) {
				return "not {$key} must be owner or a scalar field";
			}
		}
		return null;
	}

	private function or_problem( mixed $value ): ?string {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 2 ) {
			return 'or needs a list of at least two filters';
		}
		foreach ( $value as $branch ) {
			$problem = is_array( $branch ) ? $this->where_problem( $branch, false ) : 'an or branch is not a filter';
			if ( null !== $problem ) {
				return $problem;
			}
		}
		return null;
	}

	private static function refused( string $problem ): WP_Error {
		return new WP_Error( 'aiwm_store_invalid', $problem );
	}

	public function put( Record $r ): bool|WP_Error {
		$problem = $this->problem( $r );
		return null === $problem ? $this->inner->put( $r ) : self::refused( $problem );
	}

	public function get( string $id ): Record|null|WP_Error {
		return 1 === preg_match( self::UUID, $id ) ? $this->inner->get( $id ) : null;
	}

	public function query( array $where, int $limit ): array|WP_Error {
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return self::refused( 'limit must be 1 to ' . self::MAX_LIMIT );
		}
		$problem = $this->where_problem( $where );
		return null === $problem ? $this->inner->query( $where, $limit ) : self::refused( $problem );
	}

	public function delete( string $id ): bool|WP_Error {
		return 1 === preg_match( self::UUID, $id ) ? $this->inner->delete( $id ) : false;
	}

	public function count( array $where ): int|WP_Error {
		$problem = $this->where_problem( $where );
		return null === $problem ? $this->inner->count( $where ) : self::refused( $problem );
	}

	public function export(): iterable|WP_Error {
		return $this->inner->export();
	}

	public function import( iterable $records ): array|WP_Error {
		$valid   = array();
		$refused = 0;
		foreach ( $records as $r ) {
			if ( $r instanceof Record && null === $this->problem( $r ) ) {
				$valid[] = $r;
			} else {
				++$refused;
			}
		}
		$result = $this->inner->import( $valid );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['refused'] += $refused;
		return $result;
	}

	public function read_only(): bool {
		return $this->inner->read_only();
	}
}
