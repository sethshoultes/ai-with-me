<?php
/**
 * The MCP server's error handler. Nothing a stranger can cause is logged: refused sign-ins, unknown or refused tools
 * and malformed requests are answered and dropped. Only an internal fault writes a line, a fixed one naming the kind
 * of fault, with no request data, header, token or user input in it.
 *
 * Loaded from Server::create(), since the adapter's interface exists only once the adapter has loaded, after us.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Mcp;

use WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface;

defined( 'ABSPATH' ) || exit;

final class QuietErrorHandler implements McpErrorHandlerInterface {

	/** The adapter 0.7.2 messages that mean a fault on our side, by their start, and what the line says. */
	private const INTERNAL = array(
		'Error in transport permission callback' => 'the sign-in check failed',
		'Error calling tool'                     => 'a tool failed',
		'Invalid handler result'                 => 'a handler returned an invalid result',
		'Failed to persist MCP sessions'         => 'sessions could not be saved',
		'Discarded an MCP session map'           => 'the session store was over its size',
		'Transport class'                        => 'the server could not be built',
		'MCP transport class'                    => 'the server could not be built',
		'Invalid tool registration item'         => 'the server could not be built',
		'WordPress ability'                      => 'the server could not be built',
	);

	/** The adapter 0.7.2 context tag on a failed ability-to-tool conversion. */
	private const CONVERSION_TAG = 'McpTool::fromAbility::';

	/**
	 * Writes one fixed line for an internal fault; drops everything else. $message and $context are never written,
	 * as they can carry what the request sent.
	 *
	 * @param string              $message The adapter's message.
	 * @param array<string,mixed> $context Its context.
	 * @param string              $type    Its level.
	 */
	public function log( string $message, array $context = array(), string $type = 'error' ): void {
		unset( $type );
		// A failed conversion carries the converter's own message, so it is known by the adapter's tag, a list entry
		// "McpTool::fromAbility::<ability>". Abilities are registered on the site, so this is an add-on bug.
		foreach ( $context as $key => $tag ) {
			if ( is_int( $key ) && is_string( $tag ) && str_starts_with( $tag, self::CONVERSION_TAG ) ) {
				error_log( 'AI With Me MCP: internal error: an ability could not be made into a tool.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				return;
			}
		}
		foreach ( self::INTERNAL as $start => $what ) {
			if ( str_starts_with( $message, $start ) ) {
				error_log( 'AI With Me MCP: internal error: ' . $what . '.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				return;
			}
		}
	}
}
