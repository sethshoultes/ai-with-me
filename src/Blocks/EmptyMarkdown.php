<?php
/**
 * Raised when Markdown carries no publishable content.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Empty, whitespace-only or syntax-only input. Unrecognised constructs never
 * raise this: they degrade to a paragraph. An empty body would otherwise save
 * as a blank post that looks like a successful write.
 */
final class EmptyMarkdown extends \InvalidArgumentException {}
