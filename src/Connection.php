<?php
/**
 * Which connection is calling: for a handler that records who wrote something, without reading the request (seam 4).
 *
 * @package AIWithMe
 */

namespace AIWithMe;

use AIWithMe\Mcp\BearerAuth;

defined( 'ABSPATH' ) || exit;

final class Connection {

	/**
	 * The connection whose access token signed in this MCP request: its grant id and the app's name. Null in-process,
	 * in WP-CLI or cron, and on any request no token signed in. Only sign-in sets it.
	 *
	 * @return array{grant_id: int, client_name: string}|null
	 */
	public static function current(): ?array {
		return BearerAuth::connection();
	}
}
