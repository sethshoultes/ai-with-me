<?php
/**
 * Which connection is calling: for a handler that records who wrote something, without reading the request (seam 4).
 *
 * @package AIWithMe
 */

namespace AIWithMe;

use AIWithMe\Mcp\BearerAuth;
use AIWithMe\OAuth\Levels;

defined( 'ABSPATH' ) || exit;

final class Connection {

	/**
	 * The connection whose access token signed in this MCP request: its grant id, the app's name and its client id. Null in-process,
	 * in WP-CLI or cron, and on any request no token signed in. Only sign-in sets it.
	 *
	 * @return array{grant_id: int, client_name: string, client_id: string}|null
	 */
	public static function current(): ?array {
		$c = BearerAuth::connection();
		return null === $c ? null : array(
			'grant_id'    => $c['grant_id'],
			'client_name' => $c['client_name'],
			'client_id'   => $c['client_id'],
		);
	}

	/**
	 * The memory levels this call holds (#113), for the tools of the features Levels::FEATURES names: a connection's grant's (Tokens), a
	 * wp-admin screen's GET page load by a signed-in user every level, and any other caller with no token Public only.
	 *
	 * @return string[]
	 */
	public static function memory_levels(): array {
		$c = BearerAuth::connection();
		if ( null !== $c ) {
			return $c['memory_levels'];
		}
		return self::admin_screen() ? Levels::SCREEN : Levels::DEFAULT;
	}

	/** A GET page load of a wp-admin screen by a signed-in user: never admin-post, ajax, cron, WP-CLI, REST or XML-RPC. */
	private static function admin_screen(): bool {
		return is_admin()
			&& is_user_logged_in()
			&& 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a constant.
			&& 'admin-post.php' !== ( $GLOBALS['pagenow'] ?? '' )
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}
}
