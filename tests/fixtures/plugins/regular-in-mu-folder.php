<?php
/**
 * Plugin Name: Regular In Mu Folder
 * Description: Test fixture: a regular plugin in a folder named mu-plugins. Tests copy it into the plugin directory.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this plugin's own file, as an add-on would. */
function aiwm_test_regular_in_mu_folder_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}
