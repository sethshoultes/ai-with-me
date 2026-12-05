<?php
/**
 * Raised when Markdown is too large, too deeply nested, or cannot be processed.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * A catchable refusal, so hostile input fails visibly instead of exhausting memory.
 */
final class MarkdownTooComplex extends \InvalidArgumentException {}
