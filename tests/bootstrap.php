<?php
/**
 * PHPUnit bootstrap for the wp-env tests container.
 *
 * @package AIWithMe
 */

$aiwm_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

if ( '1' === getenv( 'WP_TESTS_MULTISITE' ) ) {
	define( 'WP_TESTS_MULTISITE', true );
}

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $aiwm_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		// The plugin requires the MCP Adapter, so it loads first, as WordPress would load an active dependency.
		require WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php';
		require dirname( __DIR__ ) . '/ai-with-me.php';
		// Two test AI providers in core's AI client, registered before init as provider plugins are, so Connectors lists them (#364).
		if ( class_exists( 'WordPress\AiClient\AiClient' ) ) {
			require __DIR__ . '/Support/TestAiProvider.php';
			WordPress\AiClient\AiClient::defaultRegistry()->registerProvider( Aiwm_Test_Ai_Provider::class );
			WordPress\AiClient\AiClient::defaultRegistry()->registerProvider( Aiwm_Test_Ai_Provider_Two::class );
		}
	}
);

require $aiwm_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/feature-fixtures.php';

// The schema check on plugins_loaded installed real tables while WordPress loaded. Tests make their own temporary
// ones, which a real table of the same name would shadow, so the database is put back as before the plugin installed.
foreach ( array_keys( AIWithMe\Schema::tables( $GLOBALS['wpdb']->prefix, '' ) ) as $aiwm_table ) {
	$GLOBALS['wpdb']->query( "DROP TABLE IF EXISTS {$aiwm_table}" ); // phpcs:ignore WordPress.DB
}
delete_option( AIWithMe\Plugin::PREFIX . 'schema_version' );
