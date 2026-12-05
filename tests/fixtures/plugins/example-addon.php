<?php
/**
 * Plugin Name: Example Add-on
 * Description: Test fixture: a third-party plugin that adds a feature. Tests copy it into the plugin directory.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this plugin's own file, as an add-on would. */
function aiwm_test_example_addon_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}

/** Adds a store provider from this plugin's own file, as an add-on would on aiwm_register_store_providers. */
function aiwm_test_example_addon_add_provider( string $name, string $provider ): bool {
	return \AIWithMe\Store\Stores::add_provider( $name, $provider );
}
