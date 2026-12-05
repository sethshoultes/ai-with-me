<?php
/**
 * Plugin Name: AI With Me
 * Description: Test fixture: a third-party plugin whose name imitates AI With Me. Tests copy it into the plugin directory.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this plugin's own file, as an add-on would. */
function aiwm_test_impostor_exact_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}
