<?php
/**
 * Plugin skeleton tests.
 *
 * @package AIWithMe
 */

use AIWithMe\Plugin;
use AIWithMe\Schema;

class PluginTest extends WP_UnitTestCase {

	private function table_exists( string $table ): bool {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$found = null !== $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return $found;
	}

	private function drop_tables(): void {
		global $wpdb;
		foreach ( array( 'clients', 'grants', 'tokens' ) as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aiwm_{$t}" ); // phpcs:ignore WordPress.DB
		}
	}

	public function test_activation_creates_the_three_tables(): void {
		$this->drop_tables();
		Plugin::activate( false );
		foreach ( array( 'aiwm_clients', 'aiwm_grants', 'aiwm_tokens', 'aiwm_writes' ) as $table ) {
			$this->assertTrue( $this->table_exists( $table ), $table );
		}
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_network_activation_is_refused(): void {
		$this->drop_tables();
		$this->expectException( WPDieException::class );
		try {
			Plugin::activate( true );
		} finally {
			$this->assertFalse( $this->table_exists( 'aiwm_clients' ) );
		}
	}

	/** @group ms-required */
	public function test_per_site_activation_on_multisite_is_refused(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}
		$this->expectException( WPDieException::class );
		Plugin::activate( false );
	}

	/** @group ms-required */
	public function test_activation_hook_is_registered_by_boot_on_multisite_and_refuses(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}
		$this->drop_tables();
		$this->assertNotFalse( has_action( 'activate_ai-with-me/ai-with-me.php' ), 'boot() did not register the activation hook' );
		try {
			do_action( 'activate_ai-with-me/ai-with-me.php', false );
			$this->fail( 'Activation was not refused.' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( $this->table_exists( 'aiwm_clients' ) );
		}
	}

	public function test_plugin_file_resolves_to_the_real_basename(): void {
		$this->assertSame( 'ai-with-me/ai-with-me.php', plugin_basename( Plugin::FILE ) );
	}

	public function test_wordpress_activation_hook_creates_the_tables(): void {
		$this->drop_tables();
		do_action( 'activate_ai-with-me/ai-with-me.php', false );
		foreach ( array( 'aiwm_clients', 'aiwm_grants', 'aiwm_tokens', 'aiwm_writes' ) as $table ) {
			$this->assertTrue( $this->table_exists( $table ), $table );
		}
	}

	public function test_nocache_does_not_match_a_longer_namespace(): void {
		$request  = new WP_REST_Request( 'GET', '/' . Plugin::REST_NS . '0/x' );
		$response = apply_filters( 'rest_post_dispatch', new WP_REST_Response( array() ), rest_get_server(), $request );
		$this->assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
	}

	public function test_schema_version_is_not_stored_when_a_table_is_missing(): void {
		$this->drop_tables();
		delete_option( 'aiwm_schema_version' );
		$skip = static fn( $q ) => ( str_contains( $q, 'CREATE TABLE' ) && str_contains( $q, 'aiwm_tokens' ) ) ? 'SELECT 1' : $q;
		add_filter( 'query', $skip, 1 );
		Schema::install();
		remove_filter( 'query', $skip, 1 );
		$this->assertFalse( get_option( 'aiwm_schema_version' ) );
	}

	public function test_failed_version_2_alter_is_retried_not_recorded(): void {
		global $wpdb;
		Schema::install();
		update_option( 'aiwm_schema_version', 1 );
		$fail = static fn( $q ) => str_contains( $q, 'MODIFY client_id' ) ? 'ALTER TABLE aiwm_no_such_table ADD x int' : $q;
		add_filter( 'query', $fail, 1 );
		$wpdb->suppress_errors( true );
		Schema::install();
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $fail, 1 );
		$this->assertSame( 1, (int) get_option( 'aiwm_schema_version' ) );

		Schema::install();
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_upgrading_from_7_adds_outside_as_0_and_records_8_only_with_the_column(): void {
		global $wpdb;
		Schema::install();
		$grants = $wpdb->prefix . 'aiwm_grants';
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN outside', $grants ) );
		$wpdb->insert( $grants, array( 'client_id' => 'c', 'user_id' => 1, 'client_name' => 'App', 'abilities' => '[]', 'created_at' => '2026-12-06 00:00:00', 'role' => 'author', 'memory_levels' => '["public"]' ) );
		update_option( 'aiwm_schema_version', 7 );

		$skip = static fn( $q ) => str_contains( $q, 'ADD COLUMN `outside`' ) || str_contains( $q, 'ADD COLUMN outside' ) ? 'SELECT 1' : $q;
		add_filter( 'query', $skip, 1 );
		Schema::install();
		remove_filter( 'query', $skip, 1 );
		$this->assertSame( 7, (int) get_option( 'aiwm_schema_version' ), 'no outside column, no version 8' );

		Schema::install();
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
		$this->assertSame( array( '0' ), $wpdb->get_col( $wpdb->prepare( 'SELECT outside FROM %i', $grants ) ), 'an existing grant reads 0' );
	}

	/**
	 * #288: up to 0.4.11, Allow opened publishing with the grant (publish_on and created_at from one now()). The upgrade to
	 * 9 closes those, and only those: a gate opened later, by Let it publish, stays open, and a closed one stays closed.
	 */
	public function test_upgrading_from_8_closes_publishing_opened_at_allow_only(): void {
		global $wpdb;
		Schema::install();
		$grants = $wpdb->prefix . 'aiwm_grants';
		$row    = static fn( ?string $publish_on ) => $wpdb->insert( $grants, array( 'client_id' => 'c', 'user_id' => 1, 'client_name' => 'App', 'abilities' => '[]', 'created_at' => '2026-12-06 00:00:00', 'role' => 'author', 'memory_levels' => '["public"]', 'publish_on' => $publish_on ) ) ? (int) $wpdb->insert_id : 0;
		$at_allow = $row( '2026-12-06 00:00:00' );
		$later    = $row( '2026-12-06 09:30:00' );
		$closed   = $row( null );
		$this->assertGreaterThan( 0, $at_allow * $later * $closed );
		update_option( 'aiwm_schema_version', 8 );

		Schema::install();
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
		$gate = static fn( int $id ) => $wpdb->get_var( $wpdb->prepare( 'SELECT publish_on FROM %i WHERE id = %d', $grants, $id ) );
		$this->assertNull( $gate( $at_allow ), 'opened at Allow: closed' );
		$this->assertSame( '2026-12-06 09:30:00', $gate( $later ), 'opened by Let it publish: still open' );
		$this->assertNull( $gate( $closed ) );

		// Recorded at 9, a later install never closes a gate again, even one that happens to match.
		$wpdb->update( $grants, array( 'publish_on' => '2026-12-06 00:00:00' ), array( 'id' => $at_allow ) );
		Schema::install();
		$this->assertSame( '2026-12-06 00:00:00', $gate( $at_allow ) );
	}

	public function test_plugins_loaded_upgrades_an_older_schema_only(): void {
		Schema::install();
		$alters = 0;
		$count  = static function ( $q ) use ( &$alters ) {
			$alters += (int) str_contains( $q, 'MODIFY client_id' );
			return $q;
		};
		add_filter( 'query', $count );

		do_action( 'plugins_loaded' );
		$this->assertSame( 0, $alters, 'a current schema is left alone' );

		update_option( 'aiwm_schema_version', 1 );
		do_action( 'plugins_loaded' );
		remove_filter( 'query', $count );
		$this->assertSame( 2, $alters );
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_a_failed_upgrade_is_not_retried_on_every_request(): void {
		global $wpdb;
		Schema::install();
		update_option( 'aiwm_schema_version', 1 );
		$alters = 0;
		$fail   = true;
		$filter = static function ( $q ) use ( &$alters, &$fail ) {
			if ( ! str_contains( $q, 'MODIFY client_id' ) ) {
				return $q;
			}
			++$alters;
			return $fail ? 'ALTER TABLE aiwm_no_such_table ADD x int' : $q;
		};
		add_filter( 'query', $filter, 1 );
		$wpdb->suppress_errors( true );

		do_action( 'plugins_loaded' );
		$this->assertSame( 1, $alters, 'the first check tries' );
		do_action( 'plugins_loaded' );
		$this->assertSame( 1, $alters, 'no retry while the back-off holds' );
		$this->assertSame( 1, (int) get_option( 'aiwm_schema_version' ) );

		// The back-off expires and the database has been fixed: the retry runs and is recorded.
		delete_transient( 'aiwm_schema_retry' );
		$fail = false;
		do_action( 'plugins_loaded' );
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $filter, 1 );
		$this->assertSame( 3, $alters );
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
		$this->assertFalse( get_transient( 'aiwm_schema_retry' ) );
	}

	public function test_table_names_are_compared_case_insensitively(): void {
		Schema::install();
		delete_option( 'aiwm_schema_version' );
		// A case-folding server (lower_case_table_names) can answer SHOW TABLES in another case.
		$fold = static fn( $q ) => preg_match( "/^SHOW TABLES LIKE '(.*)'/", $q, $m ) ? "SELECT UPPER('" . str_replace( '\\', '', $m[1] ) . "')" : $q;
		add_filter( 'query', $fold, 1 );
		Schema::install();
		remove_filter( 'query', $fold, 1 );
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_no_cache_skips_empty_header_values(): void {
		$request  = new WP_REST_Request( 'GET', '/' . Plugin::REST_NS . '/x' );
		$response = apply_filters( 'rest_post_dispatch', new WP_REST_Response( array() ), rest_get_server(), $request );
		$this->assertArrayNotHasKey( 'Last-Modified', $response->get_headers() );
	}

	public function test_plugin_route_answers_carry_no_cache(): void {
		$request  = new WP_REST_Request( 'GET', '/' . Plugin::REST_NS . '/anything' );
		$response = apply_filters( 'rest_post_dispatch', new WP_REST_Response( array() ), rest_get_server(), $request );

		$this->assertStringContainsString( 'no-cache', $response->get_headers()['Cache-Control'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_other_routes_are_not_touched_by_no_cache(): void {
		$request  = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$response = apply_filters( 'rest_post_dispatch', new WP_REST_Response( array() ), rest_get_server(), $request );

		$this->assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
	}

	public function test_uninstall_drops_tables_and_options(): void {
		Plugin::activate( false );
		$this->assertTrue( $this->table_exists( 'aiwm_grants' ) );
		\AIWithMe\OAuth\RateLimit::record( 'register', 'k', 3600 );
		set_transient( 'aiwm_cimd_' . md5( 'x' ), array( 'error' => 'e' ), 300 );
		\AIWithMe\OAuth\OneTime::put( 'consent', 'r|1', array(), 600 );
		\AIWithMe\OAuth\OneTime::put( 'code', 'c', array(), 60 );
		update_option( \AIWithMe\Features::OPTION, array( 'notes' => true ) );
		update_option( 'aiwm_update_floor', '1.2.0', false );
		update_option( \AIWithMe\OAuth\Expiry::OPTION, array( 1 => array( 'e' => 1, 's' => 7 ) ), false ); // #228
		update_option( \AIWithMe\OAuth\Expiry::EMAILS, '0', false );
		set_transient( 'aiwm_update_manifest', array( 'payload' => null ), 3600 );
		set_transient( 'aiwm_schema_retry', 1, 3600 );
		$user = self::factory()->user->create();
		update_user_meta( $user, \AIWithMe\OAuth\Tokens::REVOKED_META, '1' );
		update_user_meta( $user, \AIWithMe\OAuth\Ceiling::DEFAULT_META, 'editor' );

		define( 'WP_UNINSTALL_PLUGIN', 'ai-with-me/ai-with-me.php' );
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		foreach ( array( 'aiwm_clients', 'aiwm_grants', 'aiwm_tokens', 'aiwm_writes' ) as $table ) {
			$this->assertFalse( $this->table_exists( $table ), $table );
		}
		$this->assertFalse( get_option( 'aiwm_schema_version' ) );
		$this->assertFalse( get_option( 'aiwm_features' ) );
		$this->assertFalse( get_option( 'aiwm_update_floor' ) );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\\_rl\\_%' OR option_name LIKE 'aiwm\\_consent\\_%' OR option_name LIKE 'aiwm\\_code\\_%' OR option_name LIKE '%transient%aiwm\\_cimd\\_%'" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '', get_user_meta( $user, \AIWithMe\OAuth\Tokens::REVOKED_META, true ), 'the per-user revocation time' );
		$this->assertSame( '', get_user_meta( $user, \AIWithMe\OAuth\Ceiling::DEFAULT_META, true ), 'the Allow screen\'s remembered ceiling' );
		// Nothing of ours is left under any name.
		$this->assertSame( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aiwm\\_%' OR option_name LIKE '%transient%aiwm\\_%'" ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The tests load classes through Composer's autoloader; a real site has only the require_once lines, in the main
	 * file or in a source file that loads a sibling late.
	 */
	public function test_every_class_outside_updates_is_required(): void {
		$root     = dirname( __DIR__, 2 );
		$files    = array( $root . '/ai-with-me.php' );
		$required = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$files[] = $file->getPathname();
		}
		foreach ( $files as $file ) {
			preg_match_all( "#require_once __DIR__ \\. '([^']+)';#", (string) file_get_contents( $file ), $m ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			foreach ( $m[1] as $target ) {
				$required[] = dirname( $file ) . $target;
			}
		}
		$checked = 0;
		foreach ( array_slice( $files, 1 ) as $file ) {
			if ( ! str_starts_with( $file, $root . '/src/Updates/' ) ) { // Loaded by src/Updates/load.php, which the wordpress.org build strips.
				$this->assertContains( $file, $required, substr( $file, strlen( $root ) ) );
				++$checked;
			}
		}
		$this->assertGreaterThan( 20, $checked, 'the walk found the source files' );
	}
}
