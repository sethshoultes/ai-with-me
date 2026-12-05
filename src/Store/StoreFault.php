<?php
/**
 * Thrown while iterating an export when the store stops answering part-way, so a short export is never read as a
 * complete one.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Store;

defined( 'ABSPATH' ) || exit;

final class StoreFault extends \RuntimeException {}
