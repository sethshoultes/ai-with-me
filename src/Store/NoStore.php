<?php
/**
 * What Stores::for() returns when a feature has no usable store: every call is an error, so "no store" never reads as
 * "no records".
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class NoStore implements Store {

	public function __construct( private readonly string $why ) {}

	private function error(): WP_Error {
		return new WP_Error( 'aiwm_no_store', $this->why );
	}

	public function put( Record $r ): bool|WP_Error {
		return $this->error();
	}

	public function get( string $id ): Record|null|WP_Error {
		return $this->error();
	}

	public function query( array $where, int $limit ): array|WP_Error {
		return $this->error();
	}

	public function delete( string $id ): bool|WP_Error {
		return $this->error();
	}

	public function count( array $where ): int|WP_Error {
		return $this->error();
	}

	public function export(): iterable|WP_Error {
		return $this->error();
	}

	public function import( iterable $records ): array|WP_Error {
		return $this->error();
	}

	public function read_only(): bool {
		return true;
	}
}
