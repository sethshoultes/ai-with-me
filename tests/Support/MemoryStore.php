<?php
/**
 * Store test doubles: an in-memory provider (each subclass is its own store) and one that cannot answer.
 *
 * @package AIWithMe
 */

use AIWithMe\Store\Provider;
use AIWithMe\Store\Record;

class Aiwm_Memory_Store implements Provider {

	/** @var array<string,array<string,array<string,Record>>> class => scope => id => record */
	public static array $rows = array();

	public function __construct( private string $scope, private array $fields, private bool $read_only ) {}

	private function &mine(): array {
		static::$rows[ static::class ][ $this->scope ] ??= array();
		return static::$rows[ static::class ][ $this->scope ];
	}

	public function put( Record $r ): bool|WP_Error {
		$this->mine()[ $r->id ] = $r;
		return true;
	}

	public function get( string $id ): Record|null|WP_Error {
		return $this->mine()[ $id ] ?? null;
	}

	private static function matches( Record $r, array $where ): bool {
		foreach ( $where as $key => $value ) {
			$ok = match ( $key ) {
				'owner' => $r->owner === $value,
				'text'  => array() === array_filter( preg_split( '/\s+/', trim( $value ) ), static fn( $w ) => ! str_contains( mb_strtolower( $r->body ), mb_strtolower( $w ) ) ),
				'not'   => ! self::matches( $r, $value ),
				'or'    => array() !== array_filter( $value, static fn( $w ) => self::matches( $r, $w ) ),
				default => is_array( $r->fields[ $key ] ?? null )
					? array() !== array_intersect( (array) ( $value['any'] ?? $value ), $r->fields[ $key ] )
					: ( $r->fields[ $key ] ?? null ) === $value,
			};
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	public function query( array $where, int $limit ): array|WP_Error {
		$hits = array_values( array_filter( $this->mine(), static fn( $r ) => self::matches( $r, $where ) ) );
		usort( $hits, static fn( $a, $b ) => strcmp( $b->updated, $a->updated ) );
		return array_slice( $hits, 0, $limit );
	}

	public function delete( string $id ): bool|WP_Error {
		$had = isset( $this->mine()[ $id ] );
		unset( $this->mine()[ $id ] );
		return $had;
	}

	public function count( array $where ): int|WP_Error {
		return count( $this->query( $where, PHP_INT_MAX ) );
	}

	public function export(): iterable|WP_Error {
		return array_values( $this->mine() );
	}

	public function import( iterable $records ): array|WP_Error {
		$out = array( 'added' => 0, 'skipped' => 0, 'refused' => 0 );
		foreach ( $records as $r ) {
			if ( isset( $this->mine()[ $r->id ] ) ) {
				++$out['skipped'];
			} else {
				$this->mine()[ $r->id ] = $r;
				++$out['added'];
			}
		}
		return $out;
	}

	public function read_only(): bool {
		return $this->read_only;
	}

	public static function purge_scope( string $scope ): int|WP_Error {
		$n = count( static::$rows[ static::class ][ $scope ] ?? array() );
		unset( static::$rows[ static::class ][ $scope ] );
		return $n;
	}

	public static function purge_owner( int $owner ): int|WP_Error {
		$n = 0;
		foreach ( static::$rows[ static::class ] ?? array() as $scope => $records ) {
			foreach ( $records as $id => $r ) {
				if ( $r->owner === $owner ) {
					unset( static::$rows[ static::class ][ $scope ][ $id ] );
					++$n;
				}
			}
		}
		return $n;
	}
}

class Aiwm_Other_Memory_Store extends Aiwm_Memory_Store {}

abstract class Aiwm_Abstract_Memory_Store extends Aiwm_Memory_Store {}

class Aiwm_Failing_Store implements Provider {

	public function __construct( string $scope, array $fields, bool $read_only ) {}

	private static function down(): WP_Error {
		return new WP_Error( 'aiwm_store_down', 'The store did not answer.' );
	}

	public function put( Record $r ): bool|WP_Error {
		return self::down();
	}

	public function get( string $id ): Record|null|WP_Error {
		return self::down();
	}

	public function query( array $where, int $limit ): array|WP_Error {
		return self::down();
	}

	public function delete( string $id ): bool|WP_Error {
		return self::down();
	}

	public function count( array $where ): int|WP_Error {
		return self::down();
	}

	public function export(): iterable|WP_Error {
		return self::down();
	}

	public function import( iterable $records ): array|WP_Error {
		return self::down();
	}

	public function read_only(): bool {
		return false;
	}

	public static function purge_scope( string $scope ): int|WP_Error {
		return self::down();
	}

	public static function purge_owner( int $owner ): int|WP_Error {
		return self::down();
	}
}
