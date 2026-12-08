<?php
/**
 * The feature registry: the public contract every feature, ours included, registers through, and the served rule.
 *
 * An add-on registers on the `aiwm_register_features` action:
 *
 *     add_action( 'aiwm_register_features', function () {
 *         \AIWithMe\Features::register( array(
 *             'id'         => 'notes',
 *             'contract'   => 1,
 *             'label'      => 'Notes',
 *             'consent'    => 'Save and recall notes on this site.',
 *             'tools_file' => __DIR__ . '/tools/notes.tools.json',
 *             'store'      => array( 'topics' => 'list' ), // optional, contract 2 or later; see Store\Stores
 *             'stores'     => array( 'log' => array( 'fields' => array( 'action' => 'string' ), 'site' => true ) ), // optional, contract 3
 *             'tools'      => array(
 *                 'acme/remember' => array( 'execute_callback' => ..., 'permission_callback' => ... ),
 *             ),
 *         ) );
 *     } );
 *
 * Core reads the tools file and registers each ability under the category `ai-with-me-<id>`. The providing plugin is
 * the active plugin whose file called register(), never a value the feature passes. That is a labelling guarantee
 * against impersonation through the contract, not a security boundary: any plugin already runs PHP.
 *
 * @package AIWithMe
 */

namespace AIWithMe;

use AIWithMe\Store\Stores;

defined( 'ABSPATH' ) || exit;

final class Features {

	/** The contract version this core knows. Changed only by adding. 2 added the store (`store` in register()), 3 named stores (`stores`), 4 stores of up to 16 fields. */
	public const CONTRACT = 4;

	/** The first contract version whose features may declare a store. */
	public const STORE_CONTRACT = 2;

	/** The first contract version whose features may declare named stores beside their own. */
	public const STORES_CONTRACT = 3;

	/** The first contract version whose stores may declare more than Stores::NARROW_FIELDS fields. */
	public const WIDE_STORE_CONTRACT = 4;

	public const ACTION = 'aiwm_register_features';

	/** Explicit on/off switches by feature id; a feature with no entry takes its default. */
	public const OPTION = Plugin::PREFIX . 'features';

	/** Feature ids reserved for core's default features. */
	public const RESERVED_IDS = array( 'read', 'drafts', 'images', 'terms', 'publish', 'settings' );

	/** Core's name as notices show it. Core-ness is decided by plugin basename, never by a name. */
	private const CORE_NAME = 'AI With Me';

	/** Tool name prefix reserved for core. */
	public const RESERVED_PREFIX = Plugin::SLUG . '/';

	/** @var array<string,array> Accepted features by id, in registration order. */
	private static array $features = array();

	/** @var array<string,\WP_Ability> The ability instances core registered; only these are served. */
	private static array $registered = array();

	/** @var string[] Refusals, for the admin notice. */
	private static array $problems = array();

	private static bool $fired = false;
	private static bool $open  = false;

	/**
	 * Registers core's default features, then lets add-ons register theirs. Runs once, at the first priority of
	 * wp_abilities_api_categories_init, which fires when the registry is first touched, so every feature is known
	 * before any category or ability is registered however early that is.
	 */
	public static function fire(): void {
		if ( self::$fired || ! doing_action( 'wp_abilities_api_categories_init' ) ) {
			return;
		}
		self::$fired = true;
		// Built before the window opens: building them runs gettext filters, and a register() call from one is refused.
		$defaults   = Plugin::default_features();
		self::$open = true;
		try {
			foreach ( $defaults as $feature ) {
				self::add( $feature, true, self::core_provider() );
			}
			do_action( self::ACTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- aiwm_register_features.
		} finally {
			self::$open = false;
		}
	}

	/**
	 * Adds a feature. Refused, with an admin notice, outside the action, for a newer contract, a reserved id or tool
	 * name, a duplicate id or tool name (the first wins), or a tools file or handler list that does not match.
	 *
	 * @param array<string,mixed> $feature See the class comment.
	 * @return bool Whether the feature was accepted.
	 */
	public static function register( array $feature ): bool {
		$id       = is_string( $feature['id'] ?? null ) ? $feature['id'] : '';
		$provider = self::caller_plugin();
		if ( ! self::$open ) {
			/* translators: 1: plugin name, 2: feature id. */
			return self::refuse( sprintf( __( '%1$s tried to add the feature "%2$s" outside the aiwm_register_features action, so it was refused.', 'ai-with-me' ), $provider['name'] ?? __( 'A plugin', 'ai-with-me' ), $id ) );
		}
		if ( null === $provider || self::core_provider()['basename'] === $provider['basename'] ) {
			/* translators: %s: feature id. */
			return self::refuse( sprintf( __( 'The feature "%s" was refused: it was not added from an active plugin other than AI With Me.', 'ai-with-me' ), $id ) );
		}
		return self::add( $feature, false, $provider );
	}

	/**
	 * Checks and stores a feature. Core-ness is this argument, set only by fire(), never state another caller can share.
	 *
	 * @param bool                $core    Whether it is one of core's default features.
	 * @param array<string,string> $provider The providing plugin: basename, slug and name.
	 */
	private static function add( array $feature, bool $core, array $provider ): bool {
		$plugin   = $provider['name'];
		$id       = is_string( $feature['id'] ?? null ) ? $feature['id'] : '';
		$contract = $feature['contract'] ?? null;
		if ( is_int( $contract ) && $contract > self::CONTRACT ) {
			/* translators: 1: plugin name, 2: feature id. */
			return self::refuse( sprintf( __( '%1$s needs a newer version of AI With Me for its feature "%2$s". Update AI With Me to use it.', 'ai-with-me' ), $plugin, $id ) );
		}
		$problem = self::invalid( $feature, $id, $contract );
		if ( null !== $problem ) {
			/* translators: 1: plugin name, 2: feature id, 3: the problem. */
			return self::refuse( sprintf( __( '%1$s\'s feature "%2$s" was refused: %3$s', 'ai-with-me' ), $plugin, $id, $problem ) );
		}

		$file  = ToolsFile::read( $feature['tools_file'] );
		$tools = is_array( $file ) ? array_filter( $file['tools'], static fn( $t ) => $id === $t['feature'] ) : array();
		if ( ! $core ) {
			if ( in_array( $id, self::RESERVED_IDS, true ) ) {
				/* translators: 1: plugin name, 2: feature id. */
				return self::refuse( sprintf( __( '%1$s tried to add the feature "%2$s", which is reserved for AI With Me, so it was refused.', 'ai-with-me' ), $plugin, $id ) );
			}
			foreach ( array_keys( $tools ) as $name ) {
				if ( str_starts_with( $name, self::RESERVED_PREFIX ) ) {
					/* translators: 1: plugin name, 2: tool name, 3: feature id. */
					return self::refuse( sprintf( __( '%1$s tried to add the tool "%2$s", whose name is reserved for AI With Me, so its feature "%3$s" was refused.', 'ai-with-me' ), $plugin, $name, $id ) );
				}
			}
		}
		if ( isset( self::$features[ $id ] ) ) {
			/* translators: 1: first plugin name, 2: second plugin name, 3: feature id. */
			return self::refuse( sprintf( __( '%1$s and %2$s both add a feature with the id "%3$s". The one from %1$s was kept and the other was refused.', 'ai-with-me' ), self::$features[ $id ]['plugin_name'], $plugin, $id ) );
		}
		if ( is_string( $file ) ) {
			/* translators: 1: plugin name, 2: feature id, 3: the problem. */
			return self::refuse( sprintf( __( '%1$s\'s feature "%2$s" was refused: %3$s', 'ai-with-me' ), $plugin, $id, $file ) );
		}
		$handlers = $feature['tools'];
		if ( array() === $tools || array_diff_key( $tools, $handlers ) || array_diff_key( $handlers, $tools ) ) {
			/* translators: 1: plugin name, 2: feature id. */
			return self::refuse( sprintf( __( '%1$s\'s feature "%2$s" was refused: its handlers do not match the tools its file lists for it.', 'ai-with-me' ), $plugin, $id ) );
		}
		foreach ( array_keys( $tools ) as $name ) {
			$owner = self::owner_of( $name );
			if ( null !== $owner ) {
				/* translators: 1: first plugin name, 2: second plugin name, 3: tool name. */
				return self::refuse( sprintf( __( '%1$s and %2$s both add the tool "%3$s". The one from %1$s was kept and the other plugin\'s feature was refused.', 'ai-with-me' ), self::$features[ $owner ]['plugin_name'], $plugin, $name ) );
			}
		}

		foreach ( $tools as $name => $def ) {
			$tools[ $name ] += array(
				'execute_callback'    => $handlers[ $name ]['execute_callback'],
				'permission_callback' => $handlers[ $name ]['permission_callback'],
			);
		}
		self::$features[ $id ] = array(
			'id'          => $id,
			'label'       => $feature['label'],
			'consent'     => $feature['consent'],
			'plugin_name' => $plugin,
			'provider'    => $provider['basename'],
			'slug'        => $provider['slug'],
			'core'        => $core,
			// Only core's own features may start on.
			'default_on'  => $core && ( $feature['default_on'] ?? true ),
			'tools'       => $tools,
			'store'       => $feature['store'] ?? null,
			'stores'      => $feature['stores'] ?? array(),
		);
		return true;
	}

	/**
	 * A store wider than Stores::NARROW_FIELDS from a feature written for a contract before 4: refused in words that say
	 * what it needs, before the field count is read, so an older core's refusal and this one's never look alike.
	 */
	private static function wide( mixed $fields, int $contract ): ?string {
		if ( ! is_array( $fields ) || count( $fields ) <= Stores::NARROW_FIELDS || $contract >= self::WIDE_STORE_CONTRACT ) {
			return null;
		}
		/* translators: 1: the most fields before contract 4, 2: contract version. */
		return sprintf( __( 'a store of more than %1$d fields needs contract version %2$d or later.', 'ai-with-me' ), Stores::NARROW_FIELDS, self::WIDE_STORE_CONTRACT );
	}

	/**
	 * The first thing wrong with a feature's fields, or null.
	 */
	private static function invalid( array $feature, string $id, mixed $contract ): ?string {
		if ( ! is_int( $contract ) || $contract < 1 ) {
			return __( 'it does not say which contract version it was written for.', 'ai-with-me' );
		}
		if ( 1 !== preg_match( ToolsFile::ID_PATTERN, $id ) || strlen( $id ) > 32 ) {
			return __( 'its id must be lowercase letters, digits and hyphens, at most 32 characters.', 'ai-with-me' );
		}
		foreach ( array( 'label', 'consent', 'tools_file' ) as $key ) {
			if ( ! is_string( $feature[ $key ] ?? null ) || '' === trim( $feature[ $key ] ) ) {
				/* translators: %s: a field name. */
				return sprintf( __( 'it has no %s.', 'ai-with-me' ), $key );
			}
		}
		if ( array_key_exists( 'store', $feature ) ) {
			if ( $contract < self::STORE_CONTRACT ) {
				/* translators: %d: contract version. */
				return sprintf( __( 'a store needs contract version %d or later.', 'ai-with-me' ), self::STORE_CONTRACT );
			}
			$problem = self::wide( $feature['store'], $contract ) ?? Stores::problem( $feature['store'] );
			if ( null !== $problem ) {
				return $problem;
			}
		}
		if ( array_key_exists( 'stores', $feature ) && is_array( $feature['stores'] ) ) {
			foreach ( $feature['stores'] as $named ) {
				$problem = self::wide( is_array( $named ) ? ( $named['fields'] ?? null ) : null, $contract );
				if ( null !== $problem ) {
					return $problem;
				}
			}
		}
		if ( array_key_exists( 'stores', $feature ) ) {
			if ( $contract < self::STORES_CONTRACT || ! isset( $feature['store'] ) ) {
				/* translators: %d: contract version. */
				return sprintf( __( 'named stores need contract version %d or later and a store of its own.', 'ai-with-me' ), self::STORES_CONTRACT );
			}
			$problem = Stores::named_problem( $feature['stores'] );
			if ( null !== $problem ) {
				return $problem;
			}
		}
		if ( isset( $feature['default_on'] ) && ! is_bool( $feature['default_on'] ) ) {
			return __( 'default_on must be true or false.', 'ai-with-me' );
		}
		if ( ! is_array( $feature['tools'] ?? null ) ) {
			return __( 'it has no tools list.', 'ai-with-me' );
		}
		foreach ( $feature['tools'] as $handlers ) {
			if ( ! is_array( $handlers ) || ! is_callable( $handlers['execute_callback'] ?? null ) || ! is_callable( $handlers['permission_callback'] ?? null ) ) {
				return __( 'every tool needs an execute_callback and a permission_callback.', 'ai-with-me' );
			}
		}
		return null;
	}

	/** Records a refusal for the admin notice; also Stores' provider refusals. Always false. */
	public static function refuse( string $message ): bool {
		self::$problems[] = $message;
		return false;
	}

	/** @return array{basename: string, slug: string, name: string} Core as a provider. */
	private static function core_provider(): array {
		return self::provider( plugin_basename( Plugin::FILE ), dirname( plugin_basename( Plugin::FILE ) ), self::CORE_NAME );
	}

	/**
	 * The active plugin whose file called register() or Stores::add_provider(): the first stack frame with a file
	 * outside core's own directory, mapped to an active plugin or a must-use plugin. Null for anything else.
	 *
	 * @return array{basename: string, slug: string, name: string}|null
	 */
	public static function caller_plugin(): ?array {
		$core = trailingslashit( wp_normalize_path( dirname( Plugin::FILE ) ) );
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$file = isset( $frame['file'] ) ? wp_normalize_path( $frame['file'] ) : null;
			if ( null !== $file && ! str_starts_with( $file, $core ) ) {
				return self::plugin_of( $file );
			}
		}
		return null;
	}

	/**
	 * The active or must-use plugin that $file belongs to, or null. The basename is the exact `active_plugins` entry
	 * (a folder holding several active plugins attributes only their own main files), or `mu:<file>`, a form no plugin
	 * basename can take; the slug is its folder, or its file for a single-file plugin. Must-use plugins in
	 * subdirectories, themes and anything else are not mapped.
	 *
	 * @return array{basename: string, slug: string, name: string}|null
	 */
	private static function plugin_of( string $file ): ?array {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$dirs = array(
			'plugin' => trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ),
			'mu'     => trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) ),
		);
		foreach ( $dirs as $kind => $dir ) {
			if ( ! str_starts_with( $file, $dir ) ) {
				continue;
			}
			$rel = substr( $file, strlen( $dir ) );
			if ( 'mu' === $kind ) {
				$mu = get_mu_plugins();
				return isset( $mu[ $rel ] ) && '' !== $mu[ $rel ]['Name'] ? self::provider( 'mu:' . $rel, $rel, $mu[ $rel ]['Name'] ) : null;
			}
			$active = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
			$entry  = in_array( $rel, $active, true ) ? $rel : null;
			if ( null === $entry && str_contains( $rel, '/' ) ) {
				// Another file in a plugin's folder: attributed only when exactly one active plugin lives there.
				$top       = explode( '/', $rel )[0];
				$in_folder = array_values( array_filter( $active, static fn( $e ) => str_contains( $e, '/' ) && dirname( $e ) === $top ) );
				$entry     = 1 === count( $in_folder ) ? $in_folder[0] : null;
			}
			if ( null === $entry ) {
				return null;
			}
			$name = (string) get_plugin_data( $dir . $entry, false, false )['Name'];
			return '' === $name ? null : self::provider( $entry, str_contains( $entry, '/' ) ? dirname( $entry ) : $entry, $name );
		}
		return null;
	}

	/** @return array{basename: string, slug: string, name: string} */
	private static function provider( string $basename, string $slug, string $name ): array {
		return array(
			'basename' => $basename,
			'slug'     => $slug,
			'name'     => $name,
		);
	}

	/** The id of the accepted feature that has tool $name, or null. */
	private static function owner_of( string $name ): ?string {
		foreach ( self::$features as $id => $f ) {
			if ( isset( $f['tools'][ $name ] ) ) {
				return $id;
			}
		}
		return null;
	}

	/** On wp_abilities_api_categories_init: one category per feature, `ai-with-me-<id>`. */
	public static function register_categories(): void {
		foreach ( self::$features as $id => $f ) {
			if ( ! wp_has_ability_category( self::category( $id ) ) ) {
				wp_register_ability_category(
					self::category( $id ),
					array(
						'label'       => $f['label'],
						'description' => $f['consent'],
					)
				);
			}
		}
	}

	/** On wp_abilities_api_init: each feature's tools, with the details from its tools file and its own handlers. */
	public static function register_abilities(): void {
		foreach ( self::$features as $id => $f ) {
			foreach ( $f['tools'] as $name => $def ) {
				if ( isset( self::$registered[ $name ] ) && self::is_ours( $name ) ) {
					continue;
				}
				if ( wp_has_ability( $name ) ) {
					_doing_it_wrong( __METHOD__, esc_html( "Ability '{$name}' is already registered outside the feature contract." ), esc_html( Plugin::VERSION ) );
					continue;
				}
				$ability = wp_register_ability(
					$name,
					array(
						'label'               => $def['label'],
						'description'         => $def['description'],
						'category'            => self::category( $id ),
						'input_schema'        => $def['input_schema'],
						'output_schema'       => $def['output_schema'],
						'execute_callback'    => $def['execute_callback'],
						'permission_callback' => $def['permission_callback'],
						'meta'                => array( 'annotations' => $def['annotations'] ),
					)
				);
				if ( $ability instanceof \WP_Ability ) {
					self::$registered[ $name ] = $ability;
				}
			}
		}
	}

	public static function category( string $id ): string {
		return Plugin::SLUG . '-' . $id;
	}

	/** Whether $name is still the ability instance core registered, not one put in its place. */
	private static function is_ours( string $name ): bool {
		return isset( self::$registered[ $name ] ) && wp_has_ability( $name ) && wp_get_ability( $name ) === self::$registered[ $name ];
	}

	/** @return array<string,string>|null The store fields feature $id declared, or null for none. */
	public static function store_fields( string $id ): ?array {
		return self::$features[ $id ]['store'] ?? null;
	}

	/** @return array<string,array{fields: array<string,string>, site?: bool}> The named stores feature $id declared, by name. */
	public static function named_stores( string $id ): array {
		return self::$features[ $id ]['stores'] ?? array();
	}

	/**
	 * The switch's key in Features::OPTION, and the store's scope: the provider's plugin basename and the feature id, so
	 * a different plugin registering the same id later inherits neither the switch nor the records. Null for an unknown
	 * feature.
	 */
	public static function switch_key( string $id ): ?string {
		wp_get_abilities(); // As in listed(): a request such as admin-ajax can need a feature before anything else ran the registry.
		return isset( self::$features[ $id ] ) ? self::$features[ $id ]['provider'] . '|' . $id : null;
	}

	/** Whether feature $id is switched on: an administrator's switch, else on for core's features and off for others. */
	public static function is_on( string $id ): bool {
		$key = self::switch_key( $id );
		if ( null === $key ) {
			return false;
		}
		$switches = get_option( self::OPTION, array() );
		$switch   = is_array( $switches ) ? ( $switches[ $key ] ?? null ) : null;
		return is_bool( $switch ) ? $switch : self::$features[ $id ]['default_on'];
	}

	/**
	 * Every accepted feature, switched on or not, in registration order, for the switches on the connections screen.
	 *
	 * @return array<int,array{id: string, label: string, consent: string, core: bool, plugin_name: string, provider: string, slug: string}>
	 */
	public static function all(): array {
		wp_get_abilities(); // As in listed().
		return array_values( self::$features );
	}

	/**
	 * The switched-on features as the consent page lists them, in registration order.
	 *
	 * @return array<int,array{id: string, label: string, consent: string, core: bool, plugin_name: string, provider: string, slug: string, tools: array<string,array>}>
	 */
	public static function listed(): array {
		wp_get_abilities(); // The first touch of the registry runs fire() and registers every feature's abilities.
		$out = array();
		foreach ( self::$features as $id => $f ) {
			// Never offered at connect (#177): an app gets settings only from its row, later, by its own person.
			if ( ! self::is_on( $id ) || 'settings' === $id ) {
				continue;
			}
			$f['tools'] = array_filter( $f['tools'], static fn( $name ) => self::is_ours( $name ), ARRAY_FILTER_USE_KEY );
			if ( array() !== $f['tools'] ) {
				$out[] = $f;
			}
		}
		return $out;
	}

	/**
	 * What a person approves by allowing: one entry per tool of each listed feature, naming its provider, feature and
	 * whether it was destructive when shown.
	 *
	 * @param array<int,array> $features Features as listed() returns them.
	 * @return array<int,array{provider: string, feature: string, name: string, destructive: bool}>
	 */
	public static function approvals( array $features ): array {
		$out = array();
		foreach ( $features as $f ) {
			foreach ( $f['tools'] as $name => $tool ) {
				$out[] = array(
					'provider'    => $f['provider'],
					'feature'     => $f['id'],
					'name'        => $name,
					'destructive' => true === $tool['annotations']['destructive'],
				);
			}
		}
		return $out;
	}

	/**
	 * Ability names served to a connection: registered by core through the contract, in a switched-on feature, and
	 * approved by the person for the same provider, feature and tool. A tool that has become destructive since it was
	 * approved is not served until the person connects again. Computed per request, so switching a feature off stops
	 * serving it at once.
	 *
	 * @param array<int,mixed> $approved Entries as approvals() returns them, stored at consent.
	 * @return string[]
	 */
	public static function served_names( array $approved ): array {
		$names = array();
		foreach ( self::approvals( self::listed() ) as $now ) {
			foreach ( $approved as $then ) {
				if (
					is_array( $then )
					&& ( $then['provider'] ?? null ) === $now['provider']
					&& ( $then['feature'] ?? null ) === $now['feature']
					&& ( $then['name'] ?? null ) === $now['name']
					&& ( ! $now['destructive'] || true === ( $then['destructive'] ?? null ) )
				) {
					$names[] = $now['name'];
					break;
				}
			}
		}
		return $names;
	}

	/** The publish feature's tool names (#82). */
	public static function publish_tools(): array {
		wp_get_abilities(); // As in listed().
		return array_keys( self::$features['publish']['tools'] ?? array() );
	}

	/** The settings feature's tool names (#177), only those still core's own. */
	public static function settings_tools(): array {
		wp_get_abilities(); // As in listed().
		return array_values( array_filter( array_keys( self::$features['settings']['tools'] ?? array() ), static fn( $name ) => self::is_ours( $name ) ) );
	}

	/**
	 * What a grant is served: $names (from served_names()) without the publish tools unless $publish holds, plus the
	 * settings tools while $settings holds (Settings::served()), never approved at connect. Serving passes whether the
	 * ceiling may publish, so Let it publish works in the same session (#352) and Publish::grant() checks the switch at
	 * call time; the connections screen passes whether the switch is on.
	 */
	public static function for_grant( array $names, bool $publish, bool $settings = false ): array {
		$names = $publish ? $names : array_values( array_diff( $names, self::publish_tools() ) );
		return $settings ? array_values( array_unique( array_merge( $names, self::settings_tools() ) ) ) : $names;
	}

	/** On admin_notices: every refused feature, for those who manage plugins. */
	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		wp_get_abilities(); // As in listed(): registration has to have run for its refusals to be known.
		foreach ( self::$problems as $problem ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( sprintf( 'AI With Me: %s', $problem ) ) );
		}
	}
}
