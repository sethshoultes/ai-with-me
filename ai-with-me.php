<?php
/**
 * Plugin Name:       AI With Me
 * Plugin URI:        https://ai-with-me.com
 * Description:       Connect ChatGPT, Claude and other AI apps to your site.
 * Version:           0.4.21
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  mcp-adapter
 * Author:            Seth Shoultes
 * Author URI:        https://sethshoultes.com
 * License:           GPL-2.0-or-later
 * Text Domain:       ai-with-me
 * Update URI:        https://ai-with-me.com/
 *
 * @package AIWithMe
 */

defined( 'ABSPATH' ) || exit;

if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'AI With Me needs PHP 8.1 or newer and has not loaded.', 'ai-with-me' ) . '</p></div>';
			}
		}
	);
	return;
}

define( 'AIWM_FILE', __FILE__ );

require_once __DIR__ . '/src/Plugin.php';
require_once __DIR__ . '/src/Schema.php';
require_once __DIR__ . '/src/Http/NoCache.php';
require_once __DIR__ . '/src/Http/Reply.php';
require_once __DIR__ . '/src/Http/SafeFetch.php';
require_once __DIR__ . '/src/OAuth/Redirects.php';
require_once __DIR__ . '/src/OAuth/RateLimit.php';
require_once __DIR__ . '/src/OAuth/Clients.php';
require_once __DIR__ . '/src/OAuth/Cimd.php';
require_once __DIR__ . '/src/OAuth/OneTime.php';
require_once __DIR__ . '/src/OAuth/Ceiling.php';
require_once __DIR__ . '/src/OAuth/Levels.php';
require_once __DIR__ . '/src/OAuth/AuthCodes.php';
require_once __DIR__ . '/src/OAuth/Consent.php';
require_once __DIR__ . '/src/OAuth/Tokens.php';
require_once __DIR__ . '/src/OAuth/Expiry.php';
require_once __DIR__ . '/src/OAuth/TokenEndpoint.php';
require_once __DIR__ . '/src/OAuth/Metadata.php';
require_once __DIR__ . '/src/OAuth/Routes.php';
require_once __DIR__ . '/src/Mcp/Server.php';
require_once __DIR__ . '/src/Mcp/BearerAuth.php';
require_once __DIR__ . '/src/Connection.php';
require_once __DIR__ . '/src/ToolsFile.php';
require_once __DIR__ . '/src/Features.php';
require_once __DIR__ . '/src/Store/Record.php';
require_once __DIR__ . '/src/Store/StoreFault.php';
require_once __DIR__ . '/src/Store/Store.php';
require_once __DIR__ . '/src/Store/Provider.php';
require_once __DIR__ . '/src/Store/NoStore.php';
require_once __DIR__ . '/src/Store/Checked.php';
require_once __DIR__ . '/src/Store/Stores.php';
require_once __DIR__ . '/src/Store/TablesStore.php';
require_once __DIR__ . '/src/Abilities/SiteInfo.php';
require_once __DIR__ . '/src/Abilities/Posts.php';
require_once __DIR__ . '/src/Abilities/Publish.php';
require_once __DIR__ . '/src/Abilities/Writes.php';
require_once __DIR__ . '/src/Abilities/Write.php';
require_once __DIR__ . '/src/Abilities/Terms.php';
require_once __DIR__ . '/src/Abilities/ImageMetadata.php';
require_once __DIR__ . '/src/Abilities/Media.php';
require_once __DIR__ . '/src/Abilities/SiteAi.php';
require_once __DIR__ . '/src/Abilities/FeaturedImage.php';
require_once __DIR__ . '/src/Abilities/Settings.php';
require_once __DIR__ . '/src/Blocks/EmptyMarkdown.php';
require_once __DIR__ . '/src/Blocks/MarkdownTooComplex.php';
require_once __DIR__ . '/src/Blocks/Markdown.php';
require_once __DIR__ . '/src/Admin/Table.php';
require_once __DIR__ . '/src/Admin/Connections.php';
require_once __DIR__ . '/src/Admin/Qr.php';
require_once __DIR__ . '/src/Admin/Steps.php';
require_once __DIR__ . '/src/Admin/Menu.php';
require_once __DIR__ . '/src/Admin/Health.php';
require_once __DIR__ . '/src/Updates/load.php'; // aiwm-self-update

\AIWithMe\Plugin::boot();
