<?php
/**
 * Test fixture: a theme file, which calls the registry. Tests copy it into place.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this file. */
function aiwm_test_theme_functions_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}
