<?php
/**
 * A store implementation core can choose for a feature. Providers trust their input: Checked validates it first.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

use WP_Error;

defined( 'ABSPATH' ) || exit;

interface Provider extends Store {

	/**
	 * @param string               $scope  `<plugin basename>|<feature id>`, then `/<name>` for a named store; a provider keeps each scope's records apart. Owner 0 reaches only core's tables.
	 * @param array<string,string> $fields The feature's declared fields, name => type.
	 */
	public function __construct( string $scope, array $fields, bool $read_only );

	/** Deletes every record in $scope; returns how many. */
	public static function purge_scope( string $scope ): int|WP_Error;

	/** Deletes every record $owner owns, for every feature; returns how many. */
	public static function purge_owner( int $owner ): int|WP_Error;
}
