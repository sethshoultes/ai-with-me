<?php
/**
 * Which store each feature uses. A feature declares its fields in register() (contract 2), then asks for its store with
 * Stores::for(); it never touches a table or a post type itself. One store is active per feature.
 *
 * Records are scoped by the feature's switch key, `<plugin basename>|<feature id>`, so a later plugin that reuses an id
 * never reads the records of the plugin that used it before. A named store (contract 3) is `<switch key>/<name>`: more
 * records under the same feature, its switch and its one approval, with no consent line of its own.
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

	/** The most fields a store may declare: 16 from feature contract 4 (Features::WIDE_STORE_CONTRACT), 8 before it. */
	public const MAX_FIELDS = 16;

	/** The most fields a store written for a contract before 4 may declare. */
	public const NARROW_FIELDS = 8;

	/** The most named stores one feature may declare. */
	public const MAX_NAMED = 4;

	public const TYPES = array( 'string', 'int', 'bool', 'list' );

	/** Names a feature may not declare: the owner is the record's own, and the rest are filter keys or record columns. */
	private const RESERVED = array( 'owner', 'text', 'not', 'or', 'id', 'body', 'created', 'updated' );

	/** @var array<string,class-string<Provider>> Provider name => class. */
	private static array $providers = array( 'tables' => TablesStore::class );

	/** Where a plugin adds a store provider, with add_provider(). Fired once, on plugins_loaded. */
	public const PROVIDER_ACTION = 'aiwm_register_store_providers';

	private static bool $providers_open = false;

	private static bool $providers_fired = false;

	public static function register_providers(): void {
		if ( self::$providers_fired || ! doing_action( 'plugins_loaded' ) ) {
			return;
		}
		self::$providers_fired = true;
		self::$providers_open  = true;
		try {
			do_action( self::PROVIDER_ACTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- aiwm_register_store_providers.
		} finally {
			self::$providers_open = false;
		}
	}

	/**
	 * Adds a provider, only on PROVIDER_ACTION. The name is `<slug>/<name>`, where the slug must be the calling plugin's
	 * own folder, so no plugin can take another's names or core's; the class must be an instantiable Provider. A
	 * refusal is shown to administrators, as a refused feature is. A chosen provider that is later gone gives NoStore.
	 *
	 * @param class-string $provider The provider class.
	 */
	public static function add_provider( string $name, string $provider ): bool {
		$caller = Features::caller_plugin();
		$slug   = strtok( $name, '/' );
		if ( ! self::$providers_open || 1 !== preg_match( '#^[a-z0-9-]+/[a-z0-9_-]+$#D', $name ) || Plugin::SLUG === $slug || ( $caller['slug'] ?? null ) !== $slug ) {
			/* translators: %s: a store provider name. */
			return Features::refuse( sprintf( __( 'the store "%s" was refused: it must be added on aiwm_register_store_providers, named after the plugin that adds it.', 'ai-with-me' ), $name ) );
		}
		if ( isset( self::$providers[ $name ] ) || ! is_subclass_of( $provider, Provider::class ) || ! ( new \ReflectionClass( $provider ) )->isInstantiable() ) {
			/* translators: %s: a store provider name. */
			return Features::refuse( sprintf( __( 'the store "%s" was refused: the name is taken, or its class is not a store provider.', 'ai-with-me' ), $name ) );
		}
		self::$providers[ $name ] = $provider;
		return true;
	}

	/**
	 * The server-wide lock name for one feature's scope: the database, the table prefix and the scope, hashed so any
	 * scope fits GET_LOCK's 64 characters. Public so a test can hold it from a second connection.
	 */
	public static function lock_name( string $scope ): string {
		global $wpdb;
		return Plugin::PREFIX . 'store_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $scope );
	}

	/**
	 * Runs $work under $scope's lock, for a read-then-write a store can't make conditional (a count then a put, or a
	 * read, a rev check, then a put). Settings::locked's pattern, one lock per scope: a lock not got in
	 * 5 seconds runs nothing and answers a WP_Error; the lock is released however $work ends.
	 */
	public static function locked( string $scope, callable $work ): mixed {
		global $wpdb;
		$lock = self::lock_name( $scope );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new WP_Error( 'aiwm_store_busy', __( 'Another change to this was being saved. Nothing was changed; try again.', 'ai-with-me' ), array( 'status' => 503 ) );
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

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

	/**
	 * The first thing wrong with register()'s `stores`, or null: name => array( 'fields' => ..., 'site' => bool ).
	 * `site` declares records owned by the site, owner 0, as well as by people.
	 *
	 * @param mixed $stores The `stores` value.
	 */
	public static function named_problem( mixed $stores ): ?string {
		if ( ! is_array( $stores ) || array() === $stores || array_is_list( $stores ) || count( $stores ) > self::MAX_NAMED ) {
			/* translators: %d: the most named stores a feature may declare. */
			return sprintf( __( 'its stores must map up to %d names to a store each.', 'ai-with-me' ), self::MAX_NAMED );
		}
		foreach ( $stores as $name => $store ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9-]{0,31}$/D', (string) $name ) || ! is_array( $store ) || array_diff( array_keys( $store ), array( 'fields', 'site' ) ) || ! is_bool( $store['site'] ?? false ) ) {
				return __( 'each named store needs a lowercase name, its fields, and site true or false.', 'ai-with-me' );
			}
			$problem = self::problem( $store['fields'] ?? null );
			if ( null !== $problem ) {
				return $problem;
			}
		}
		return null;
	}

	/** The longest scope the providers can key: the tables' scope column. */
	public const MAX_SCOPE = 191;

	/** The scope a plugin's feature, or one of its named stores, keeps its records under, for uninstall, when the feature is no longer registered. */
	public static function scope( string $plugin_file, string $feature, ?string $name = null ): string {
		return plugin_basename( $plugin_file ) . '|' . $feature . ( null === $name ? '' : '/' . $name );
	}

	/** Whether a provider by this name is registered now. */
	public static function has_provider( string $name ): bool {
		return isset( self::$providers[ $name ] );
	}

	/** The name of the provider $feature uses. */
	public static function active( string $feature ): string {
		$scope  = Features::switch_key( $feature );
		$chosen = null === $scope ? null : ( get_option( self::OPTION, array() )[ $scope ] ?? null );
		return is_string( $chosen ) ? $chosen : self::DEFAULT;
	}

	/**
	 * The store $feature declared, or its named store $name, through its active provider, or a store that refuses
	 * everything. A site-owned named store is always core's tables: no other provider is built to hold records owned by
	 * no user (a sweep for owners who are gone would delete them, and a store kept per person has no place for them).
	 */
	public static function for( string $feature, ?string $name = null ): Store {
		$scope  = Features::switch_key( $feature ); // First: it runs the registry, so the fields below are known.
		$named  = null === $name ? null : ( Features::named_stores( $feature )[ $name ] ?? null );
		$fields = null === $name ? Features::store_fields( $feature ) : ( $named['fields'] ?? null );
		$site   = true === ( $named['site'] ?? false );
		$scope  = null === $scope || null === $name ? $scope : $scope . '/' . $name;
		if ( null !== $scope && strlen( $scope ) > self::MAX_SCOPE ) {
			/* translators: %s: feature id. */
			return new NoStore( sprintf( __( 'The feature "%s" comes from a plugin whose path is too long to keep records for.', 'ai-with-me' ), $feature ) );
		}
		if ( null === $fields || null === $scope ) {
			/* translators: %s: feature id. */
			return new NoStore( sprintf( __( 'The feature "%s" declared no store.', 'ai-with-me' ), $feature ) );
		}
		$class = self::$providers[ $site ? self::DEFAULT : self::active( $feature ) ] ?? null;
		if ( null === $class ) {
			/* translators: %s: feature id. */
			return new NoStore( sprintf( __( 'The store chosen for "%s" is not available.', 'ai-with-me' ), $feature ) );
		}
		return new Checked( new $class( $scope, $fields, false ), $fields, $site );
	}

	/**
	 * Chooses $feature's provider, only while its active store holds none of its records: moving records between
	 * stores is not offered, so a choice can never strand them.
	 */
	public static function choose( string $feature, string $provider ): bool|WP_Error {
		$scope = Features::switch_key( $feature );
		$held  = self::for( $feature )->count( array() );
		foreach ( Features::named_stores( $feature ) as $name => $named ) {
			$n    = true === ( $named['site'] ?? false ) || is_wp_error( $held ) ? 0 : self::for( $feature, $name )->count( array() );
			$held = is_wp_error( $n ) ? $n : ( is_wp_error( $held ) ? $held : $held + $n );
		}
		if ( is_wp_error( $held ) || null === $scope || 0 !== $held || ! isset( self::$providers[ $provider ] ) ) {
			return is_wp_error( $held ) ? $held : new WP_Error( 'aiwm_store_choose', __( 'A store can be chosen only from those installed, and only while the feature holds no records.', 'ai-with-me' ) );
		}
		$saved = update_option( self::OPTION, array( $scope => $provider ) + (array) get_option( self::OPTION, array() ), false );
		return $saved || self::active( $feature ) === $provider ? true : new WP_Error( 'aiwm_store_fault', __( 'The choice of store could not be saved.', 'ai-with-me' ) );
	}

	/** Deletes a scope's records from one provider, or from every provider; returns how many. */
	public static function purge( string $scope, ?string $provider = null ): int|WP_Error {
		if ( strlen( $scope ) > self::MAX_SCOPE || 1 !== preg_match( '#^[^|]+\|[a-z0-9-]+(/[a-z][a-z0-9-]*)?$#D', $scope ) ) {
			return new WP_Error( 'aiwm_store_invalid', __( 'A scope is a plugin basename, a "|" and a feature id, then a "/" and a store name for a named store.', 'ai-with-me' ) );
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
		if ( $user_id < 1 ) {
			return; // No user has that id, and owner 0 is the site's: a stray deleted_user call must never wipe it (#113).
		}
		$failed = array();
		foreach ( self::$providers as $name => $class ) {
			$n = $class::purge_owner( $user_id );
			if ( is_wp_error( $n ) ) {
				$failed[ $name ] = $n->get_error_message();
			}
		}
		foreach ( array_diff( array_filter( (array) get_option( self::OPTION, array() ), 'is_string' ), array_keys( self::$providers ) ) as $name ) {
			$failed[ $name ] = 'its plugin is not active, so they were left';
		}
		foreach ( $failed as $name => $why ) {
			// Visible in the error log; WordPress gives deleted_user no way to refuse.
			trigger_error( esc_html( "AI With Me could not remove user {$user_id}'s records from the {$name} store: {$why}" ), E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		}
	}
}
