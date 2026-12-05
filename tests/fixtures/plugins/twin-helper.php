<?php
/**
 * Test fixture: a helper file in a folder of two plugins, which calls the registry. Tests copy it into place.
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

/** Registers $feature from this file. */
function aiwm_test_twin_helper_register( array $feature ): bool {
	return \AIWithMe\Features::register( $feature );
}
