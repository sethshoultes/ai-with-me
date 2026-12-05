<?php
/**
 * The plugin's own MCP Adapter server. It carries only the abilities this request's grant is served, so a token never
 * reaches another plugin's abilities, and signs its user in only through BearerAuth.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Mcp;

use AIWithMe\Abilities\SiteInfo;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Server {

	public const ROUTE = 'mcp';

	/** The initialize result's _meta key for the plugin version, contract version and switched-on features. */
	public const META_KEY = 'com.ai-with-me/plugin';

	/** The MCP endpoint, which is also the OAuth protected resource. */
	public static function url(): string {
		return rest_url( Plugin::REST_NS . '/' . self::ROUTE );
	}

	/**
	 * On mcp_adapter_init, which runs once per request: builds the server with the tools this request's token is
	 * served. No live token means no tools, never all of them.
	 */
	public static function create( \WP\MCP\Core\McpAdapter $adapter ): void {
		require_once __DIR__ . '/QuietErrorHandler.php';
		$adapter->create_server(
			Plugin::SLUG,
			Plugin::REST_NS,
			self::ROUTE,
			'AI With Me',
			__( 'Works with this WordPress site: reads its posts and leaves new posts and changes as drafts for a person to review. Publishes only when that person has switched publishing on for this app.', 'ai-with-me' ),
			Plugin::VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			QuietErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			BearerAuth::peek_grant_abilities() ?? array(),
			array(),
			array(),
			array( BearerAuth::class, 'transport_permission' )
		);
	}

	/**
	 * On mcp_adapter_initialize_response: adds the plugin version, contract version and switched-on features to this
	 * server's initialize result. Other servers' results are left alone.
	 *
	 * @param mixed                     $result Initialize result.
	 * @param \WP\MCP\Core\McpServer    $mcp    The server answering.
	 * @param \WP\McpSchema\Schema|null $schema The negotiated schema.
	 * @return mixed
	 */
	public static function initialize_response( $result, $mcp, $schema = null ) {
		if ( ! $mcp instanceof \WP\MCP\Core\McpServer || Plugin::SLUG !== $mcp->get_server_id() || ! $schema instanceof \WP\McpSchema\Schema ) {
			return $result;
		}
		$data          = json_decode( (string) wp_json_encode( $result ), true );
		$data['_meta'] = array( self::META_KEY => SiteInfo::plugin() ) + ( $data['_meta'] ?? array() );
		return $schema->fromArray( \WP\McpSchema\Record\InitializeResult::class, $data );
	}
}
