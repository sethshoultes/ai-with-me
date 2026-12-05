<?php
/**
 * One record a feature keeps through the store contract.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

defined( 'ABSPATH' ) || exit;

final class Record {

	/**
	 * @param string              $id      A UUID, stable across stores and exports.
	 * @param int                 $owner   The site-local user who owns it. The only place the owner is kept.
	 * @param array<string,mixed> $fields  Declared fields only: a string, an int, a bool, or a list of strings each.
	 * @param string              $body    The feature's own text, kept byte for byte.
	 * @param string              $created UTC, `Y-m-d H:i:s`.
	 * @param string              $updated UTC, `Y-m-d H:i:s`.
	 */
	public function __construct(
		public readonly string $id,
		public readonly int $owner,
		public readonly array $fields,
		public readonly string $body,
		public readonly string $created,
		public readonly string $updated
	) {}
}
