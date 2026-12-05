<?php
/**
 * Plugin Name: Must-use In Subfolder
 * Description: Test fixture: a must-use plugin file in a subdirectory. Tests copy it into the plugin directory.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this plugin's own file, as an add-on would. */
function aiwm_test_mu_sub_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}
