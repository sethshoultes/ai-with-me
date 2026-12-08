<?php
/**
 * Test helpers for the feature registry. The registry runs once per request and the test process is one request, so
 * these reopen it through reflection, register as an add-on would, and put it back afterwards.
 *
 * @package AIWithMe
 */

use AIWithMe\Features;

trait Aiwm_Feature_Fixtures {

	/** @var array<string,mixed>|null Registry state before the test changed it. */
	private ?array $registry_snapshot = null;

	/** @var string[] Abilities registered by a test. */
	private array $fixture_abilities = array();

	/** Categories register_outside() made because they did not exist; restore_registry() removes them. */
	private array $fixture_categories = array();

	private static function fixture( string $file ): string {
		return __DIR__ . '/fixtures/' . $file;
	}

	/** The add-on fixture's feature, with some fields replaced. */
	private static function addon_feature( array $more = array() ): array {
		return array_merge(
			array(
				'id'         => 'notes',
				'contract'   => Features::CONTRACT,
				'label'      => 'Notes',
				'consent'    => 'Save and recall <notes> on this site.',
				'tools_file' => self::fixture( 'valid.tools.json' ),
				'tools'      => array(
					'acme/remember' => self::handlers(),
					'acme/forget'   => self::handlers(),
				),
			),
			$more
		);
	}

	/**
	 * Registers and switches on a feature with the id `memory` (one of Levels::FEATURES), its one tool
	 * acme/recall running $execute.
	 */
	private function memory_feature( ?Closure $execute = null ): void {
		$feature = self::addon_feature(
			array(
				'id'         => 'memory',
				'label'      => 'Memory',
				'tools_file' => self::fixture( 'memory.tools.json' ),
				'tools'      => array(
					'acme/recall' => array(
						'execute_callback'    => $execute ?? static fn() => array(),
						'permission_callback' => static fn() => true,
					),
				),
			)
		);
		$this->assertTrue( $this->add_feature( $feature ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'memory', true );
	}

	/** Registers and switches on a feature with the id `tasks`, the other one Levels::FEATURES names, and no memory. */
	private function tasks_feature(): void {
		$feature = self::addon_feature(
			array(
				'id'         => 'tasks',
				'label'      => 'Tasks',
				'tools_file' => self::fixture( 'tasks.tools.json' ),
				'tools'      => array( 'acme/add-task' => self::handlers() ),
			)
		);
		$this->assertTrue( $this->add_feature( $feature ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'tasks', true );
	}

	private static function handlers(): array {
		return array(
			'execute_callback'    => static fn() => array(),
			'permission_callback' => static fn() => true,
		);
	}

	private static function registry( string $prop, mixed $value = null, bool $set = false ): mixed {
		$p = new ReflectionProperty( Features::class, $prop );
		$p->setAccessible( true );
		if ( $set ) {
			$p->setValue( null, $value );
		}
		return $p->getValue();
	}

	/**
	 * Abilities register lazily on the first wp_get_abilities(). Run that first, so a test that is the first to touch
	 * the registry does not snapshot it empty and then unregister core's abilities as its own on restore.
	 */
	private function snapshot_registry(): void {
		if ( null === $this->registry_snapshot ) {
			wp_get_abilities();
			foreach ( array( 'features', 'registered', 'problems', 'fired', 'open' ) as $prop ) {
				$this->registry_snapshot[ $prop ] = self::registry( $prop );
			}
		}
	}

	/** Where each fixture is installed: its base (plugins, must-use plugins or themes) and its path there. */
	private const FIXTURE_PLUGINS = array(
		'example-addon'        => array( 'plugin', 'aiwm-test-example-addon/example-addon.php' ),
		'other-addon'          => array( 'plugin', 'aiwm-test-other-addon.php' ),
		'mu-addon'             => array( 'mu', 'aiwm-test-mu-addon.php' ),
		'regular-in-mu-folder' => array( 'plugin', 'mu-plugins/aiwm-test-mu-addon.php' ),
		'mu-sub'               => array( 'mu', 'aiwm-test-mu-sub/mu-sub.php' ),
		'twin-a'               => array( 'plugin', 'aiwm-test-twin/twin-a.php' ),
		'twin-b'               => array( 'plugin', 'aiwm-test-twin/twin-b.php' ),
		'twin-helper'          => array( 'plugin', 'aiwm-test-twin/helper.php' ),
		'theme-functions'      => array( 'theme', 'aiwm-test-theme/functions.php' ),
		'impostor-exact'       => array( 'plugin', 'aiwm-test-impostor-exact.php' ),
		'impostor-case'        => array( 'plugin', 'aiwm-test-impostor-case.php' ),
		'impostor-nbsp'        => array( 'plugin', 'aiwm-test-impostor-nbsp.php' ),
	);

	/**
	 * Copies a fixture into the real plugins, must-use plugins or themes directory and loads it. The copy, and any
	 * folder made for it once empty, are removed when the run ends.
	 *
	 * @return string The installed file.
	 */
	private static function install_plugin( string $slug ): string {
		list( $base, $path ) = self::FIXTURE_PLUGINS[ $slug ];
		$root                = array(
			'plugin' => WP_PLUGIN_DIR,
			'mu'     => WPMU_PLUGIN_DIR,
			'theme'  => get_theme_root(),
		)[ $base ];
		$file                = $root . '/' . $path;
		if ( ! file_exists( $file ) ) {
			wp_mkdir_p( dirname( $file ) );
			copy( self::fixture( "plugins/{$slug}.php" ), $file );
			register_shutdown_function(
				static function () use ( $file, $root ) {
					wp_delete_file( $file );
					$dir = dirname( $file );
					if ( $dir !== $root && is_dir( $dir ) && array( '.', '..' ) === scandir( $dir ) ) {
						rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					}
				}
			);
		}
		require_once $file;
		return $file;
	}

	/** Installs a fixture plugin and adds it to active_plugins (inside the test's transaction). */
	private static function activate_plugin( string $slug ): void {
		self::install_plugin( $slug );
		update_option( 'active_plugins', array_values( array_unique( array_merge( (array) get_option( 'active_plugins', array() ), array( self::FIXTURE_PLUGINS[ $slug ][1] ) ) ) ) );
	}

	/** Installs, activates (unless told not to, or not a regular plugin) and calls the fixture's register function. */
	private function register_from( string $slug, array $feature, bool $active = true ): bool {
		$this->snapshot_registry();
		self::install_plugin( $slug );
		if ( $active && 'plugin' === self::FIXTURE_PLUGINS[ $slug ][0] && 'twin-helper' !== $slug ) {
			self::activate_plugin( $slug );
		}
		return ( 'aiwm_test_' . str_replace( '-', '_', $slug ) . '_register' )( $feature );
	}

	/** Registers $feature from a fixture plugin inside a reopened registration window, then its categories and abilities. */
	private function add_feature( array $feature, string $slug = 'example-addon', bool $active = true ): bool {
		$this->snapshot_registry();
		self::registry( 'open', true, true );
		try {
			$ok = $this->register_from( $slug, $feature, $active );
		} finally {
			self::registry( 'open', false, true );
		}
		$this->run_registration();
		return $ok;
	}

	/** Runs category and ability registration as WordPress would, for features added since. */
	private function run_registration(): void {
		wp_get_abilities();
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		Features::register_categories();
		array_pop( $wp_current_filter );
		$wp_current_filter[] = 'wp_abilities_api_init';
		Features::register_abilities();
		array_pop( $wp_current_filter );
		foreach ( self::registry( 'features' ) as $f ) {
			foreach ( array_keys( $f['tools'] ) as $name ) {
				$this->fixture_abilities[] = $name;
			}
		}
	}

	/** Registers an ability directly, outside the contract. */
	private function register_outside( string $name, string $category, ?Closure $execute = null ): void {
		$this->snapshot_registry();
		wp_get_abilities();
		global $wp_current_filter;
		if ( ! wp_has_ability_category( $category ) ) {
			$wp_current_filter[] = 'wp_abilities_api_categories_init';
			wp_register_ability_category(
				$category,
				array(
					'label'       => 'Outside',
					'description' => 'A category no feature owns.',
				)
			);
			array_pop( $wp_current_filter );
			$this->fixture_categories[] = $category;
		}
		$wp_current_filter[] = 'wp_abilities_api_init';
		wp_register_ability(
			$name,
			array(
				'label'               => 'Outsider',
				'description'         => 'Registered without the contract.',
				'category'            => $category,
				'execute_callback'    => $execute ?? static fn() => array(),
				'permission_callback' => static fn() => true,
				'meta'                => array( 'annotations' => array( 'destructive' => false ) ),
			)
		);
		array_pop( $wp_current_filter );
		// A fixture that never registered would make every refusal checked against it pass for nothing.
		$this->assertNotNull( wp_get_ability( $name ), "the outside ability {$name} registered" );
		$this->fixture_abilities[] = $name;
	}

	/** @return string[] Refusals recorded since the snapshot. */
	private function new_problems(): array {
		return array_slice( self::registry( 'problems' ), count( $this->registry_snapshot['problems'] ?? array() ) );
	}

	private function switch_feature( string $id, bool $on ): void {
		$switches                                = get_option( Features::OPTION, array() );
		$switches[ Features::switch_key( $id ) ] = $on;
		update_option( Features::OPTION, $switches );
	}

	/**
	 * What consent would have stored for these tools as registered now, switched on or not.
	 *
	 * @param string[] $names Tool names.
	 */
	private static function approve( array $names ): array {
		$all = Features::approvals( array_values( self::registry( 'features' ) ) );
		return array_values( array_filter( $all, static fn( $e ) => in_array( $e['name'], $names, true ) ) );
	}

	/** Takes feature $id out of the registry and its abilities out of WordPress, as if its plugin were removed. */
	private function forget_feature( string $id ): void {
		$features   = self::registry( 'features' );
		$registered = self::registry( 'registered' );
		foreach ( array_keys( $features[ $id ]['tools'] ) as $name ) {
			wp_unregister_ability( $name );
			unset( $registered[ $name ] );
		}
		unset( $features[ $id ] );
		self::registry( 'features', $features, true );
		self::registry( 'registered', $registered, true );
	}

	/** Runs Features::fire() inside the hook it belongs to, as WordPress would. */
	private static function fire_in_its_hook(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			Features::fire();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/** Puts the registry, the abilities and the categories back as they were before the test. */
	private function restore_registry(): void {
		if ( null === $this->registry_snapshot ) {
			return;
		}
		$before = $this->registry_snapshot['registered'];
		foreach ( array_unique( $this->fixture_abilities ) as $name ) {
			$ours = $before[ $name ] ?? null;
			if ( wp_has_ability( $name ) && wp_get_ability( $name ) !== $ours ) {
				wp_unregister_ability( $name );
			}
		}
		foreach ( array_unique( $this->fixture_categories ) as $category ) {
			if ( wp_has_ability_category( $category ) ) {
				wp_unregister_ability_category( $category );
			}
		}
		$this->fixture_categories = array();
		foreach ( self::registry( 'features' ) as $id => $f ) {
			if ( ! isset( $this->registry_snapshot['features'][ $id ] ) && wp_has_ability_category( Features::category( $id ) ) ) {
				wp_unregister_ability_category( Features::category( $id ) );
			}
		}
		foreach ( $this->registry_snapshot as $prop => $value ) {
			self::registry( $prop, $value, true );
		}
		$this->registry_snapshot = null;
		$this->fixture_abilities = array();
		delete_option( Features::OPTION );
	}
}
