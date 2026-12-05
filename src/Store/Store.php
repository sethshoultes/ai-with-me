<?php
/**
 * The store contract: what a feature gets from Stores::for(). Every method that can fail returns a WP_Error for it,
 * never an empty value, so a store that cannot answer is never read as one that holds nothing.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

use WP_Error;

defined( 'ABSPATH' ) || exit;

interface Store {

	public function put( Record $r ): bool|WP_Error;

	/** Null means there is no such record, and nothing else. */
	public function get( string $id ): Record|null|WP_Error;

	/**
	 * Matching records, newest `updated` first.
	 *
	 * $where keys: `owner` (an int), a declared field (its value; for a list field a string it contains, or
	 * `['any' => [...]]`), `text` (words in the body), `not` (`[key => value]`, equality on owner or a scalar field), and
	 * `or` (a list of $where arrays, one level only).
	 *
	 * @param array<string,mixed> $where The filter.
	 * @param int                 $limit 1 to 1000.
	 * @return Record[]|WP_Error
	 */
	public function query( array $where, int $limit ): array|WP_Error;

	/** False means it was not there. */
	public function delete( string $id ): bool|WP_Error;

	/** @param array<string,mixed> $where As query(). */
	public function count( array $where ): int|WP_Error;

	/** @return iterable<Record>|WP_Error */
	public function export(): iterable|WP_Error;

	/**
	 * Adds records whose ids are not present; an id already present is skipped.
	 *
	 * @param iterable<Record> $records The records.
	 * @return array{added: int, skipped: int, refused: int}|WP_Error
	 */
	public function import( iterable $records ): array|WP_Error;

	public function read_only(): bool;
}
