<?php
/**
 * Which store each feature uses. A feature declares its fields in register() (contract 2), then asks for its store with
 * Stores::for(); it never touches a table or a post type itself. One store is active per feature.
 *
 * Records are scoped by the feature's switch key, `<plugin basename>|<feature id>`, so a later plugin that reuses an id
 * never reads the records of the plugin that used it before.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

use AIWithMe\Features;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Stores {

	/** The active provider per feature, `<scope> => provider name`; a feature with no entry uses DEFAULT. */
	public const OPTION = Plugin::PREFIX . 'stores';

	public const DEFAULT = 'tables';

	public const MAX_FIELDS = 8;

	public const TYPES = array( 'string', 'int', 'bool', 'list' );

	/** Names a feature may not declare: the owner is the record's own, and the rest are filter keys or record columns. */
	private const RESERVED = array( 'owner', 'text', 'not', 'or', 'id', 'body', 'created', 'updated' );

	/** @var array<string,class-string<Provider>> Provider name => class. */
	private static array $providers = array( 'tables' => TablesStore::class );

	/**
	 * The first thing wrong with a store declaration, or null. Features calls it for register()'s `store` key.
	 *
	 * @param mixed $fields The `store` value.
	 */
	public static function problem( mixed $fields ): ?string {
		if ( ! is_array( $fields ) || array() === $fields || array_is_list( $fields ) ) {
			return __( 'its store must map field names to types.', 'ai-with-me' );
		}
		if ( count( $fields ) > self::MAX_FIELDS ) {
			/* translators: %d: the most fields a store may declare. */
			return sprintf( __( 'its store declares more than %d fields.', 'ai-with-me' ), self::MAX_FIELDS );
		}
		foreach ( $fields as $name => $type ) {
			if ( in_array( $name, self::RESERVED, true ) ) {
				/* translators: %s: a field name. */
				return sprintf( __( 'its store may not declare a field named "%s".', 'ai-with-me' ), $name );
			}
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', (string) $name ) || ! in_array( $type, self::TYPES, true ) ) {
				return __( 'each store field needs a lowercase name and a type of string, int, bool or list.', 'ai-with-me' );
			}
		}
		return null;
	}

	/** The scope a plugin's feature keeps its records under, for uninstall, when the feature is no longer registered. */
	/** The longest scope the providers can key: the tables' scope column. */
	public const MAX_SCOPE = 191;

	public static function scope( string $plugin_file, string $feature ): string {
		return plugin_basename( $plugin_file ) . '|' . $feature;
	}

	/** The name of the provider $feature uses. */
	public static function active( string $feature ): string {
		$scope  = Features::switch_key( $feature );
		$chosen = null === $scope ? null : ( get_option( self::OPTION, array() )[ $scope ] ?? null );
		return is_string( $chosen ) ? $chosen : self::DEFAULT;
	}

	/** The store $feature declared, through its active provider, or a store that refuses everything. */
	public static function for( string $feature ): Store {
		$fields = Features::store_fields( $feature );
		$scope  = Features::switch_key( $feature );
		if ( null !== $scope && strlen( $scope ) > self::MAX_SCOPE ) {
			/* translators: %s: feature id. */
			return new NoStore( sprintf( __( 'The feature "%s" comes from a plugin whose path is too long to keep records for.', 'ai-with-me' ), $feature ) );
		}
		if ( null === $fields || null === $scope ) {
			/* translators: %s: feature id. */
			return new NoStore( sprintf( __( 'The feature "%s" declared no store.', 'ai-with-me' ), $feature ) );
		}
		$class = self::$providers[ self::active( $feature ) ] ?? null;
		if ( null === $class ) {
			/* translators: %s: feature id. */
			return new NoStore( sprintf( __( 'The store chosen for "%s" is not available.', 'ai-with-me' ), $feature ) );
		}
		return new Checked( new $class( $scope, $fields, false ), $fields );
	}

	/** Deletes a scope's records from one provider, or from every provider; returns how many. */
	public static function purge( string $scope, ?string $provider = null ): int|WP_Error {
		if ( strlen( $scope ) > self::MAX_SCOPE || 1 !== preg_match( '/^[^|]+\|[a-z0-9-]+$/D', $scope ) ) {
			return new WP_Error( 'aiwm_store_invalid', __( 'A scope is a plugin basename, a "|" and a feature id.', 'ai-with-me' ) );
		}
		if ( array() === self::$providers || ( null !== $provider && ! isset( self::$providers[ $provider ] ) ) ) {
			return new WP_Error( 'aiwm_no_store', __( 'That store is not available.', 'ai-with-me' ) );
		}
		$total = 0;
		foreach ( null === $provider ? self::$providers : array( self::$providers[ $provider ] ) as $class ) {
			$n = $class::purge_scope( $scope );
			if ( is_wp_error( $n ) ) {
				return $n;
			}
			$total += $n;
		}
		return $total;
	}

	/**
	 * On deleted_user: removes every record the user owned, in every scope and provider, whoever gets their posts. With
	 * no provider there is nowhere a record could have been written (for() refuses every write), so there is nothing
	 * to remove; a provider that fails to answer is logged.
	 */
	public static function purge_owner( int $user_id ): void {
		$failed = array();
		foreach ( self::$providers as $name => $class ) {
			$n = $class::purge_owner( $user_id );
			if ( is_wp_error( $n ) ) {
				$failed[ $name ] = $n->get_error_message();
			}
		}
		foreach ( $failed as $name => $why ) {
			// Visible in the error log; WordPress gives deleted_user no way to refuse.
			trigger_error( esc_html( "AI With Me could not remove user {$user_id}'s records from the {$name} store: {$why}" ), E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		}
	}
}
