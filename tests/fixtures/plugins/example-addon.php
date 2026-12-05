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
