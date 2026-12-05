<?php
/**
 * Starts the own update system. The wordpress.org build deletes src/Updates/ and the one line in
 * ai-with-me.php that requires this file (bin/build-wporg.sh).
 *
 * @package AIWithMe
 */

namespace AIWithMe\Updates;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Checker.php';
Checker::register();
