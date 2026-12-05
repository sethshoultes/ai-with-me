<?php
/**
 * Plugin Name: Twin B
 * Description: Test fixture: one of two plugins sharing a folder. Tests copy it into the plugin directory.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this plugin's own file, as an add-on would. */
function aiwm_test_twin_b_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}
