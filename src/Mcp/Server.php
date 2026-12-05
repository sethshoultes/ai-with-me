<?php
/**
 * The MCP server's address. Task 10 adds the server itself.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Mcp;

use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Server {

	public const ROUTE = 'mcp';

	/** The MCP endpoint, which is also the OAuth protected resource. */
	public static function url(): string {
		return rest_url( Plugin::REST_NS . '/' . self::ROUTE );
	}
}
