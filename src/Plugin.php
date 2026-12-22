<?php
/**
 * Plugin bootstrap.
 *
 * @package AIWithMe
 */

namespace AIWithMe;

use AIWithMe\Abilities\Media;
use AIWithMe\Abilities\Posts;
use AIWithMe\Abilities\Publish;
use AIWithMe\Abilities\Settings;
use AIWithMe\Abilities\SiteInfo;
use AIWithMe\Abilities\Terms;
use AIWithMe\Abilities\Write;
use AIWithMe\Abilities\Writes;
use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Health;
use AIWithMe\Admin\Menu;
use AIWithMe\Admin\Steps;
use AIWithMe\Http\NoCache;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Consent;
use AIWithMe\OAuth\Expiry;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\RateLimit;
use AIWithMe\OAuth\Routes;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Store\Stores;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public const SLUG    = 'ai-with-me';
	public const REST_NS = 'ai-with-me/v1';
	public const PREFIX  = 'aiwm_';
	public const VERSION = '0.4.20';
	public const FILE    = AIWM_FILE;

	/** The daily cleanup hook. */
	public const DAILY = 'aiwm_daily';

	/** The only place that adds hooks. */
	public static function boot(): void {
		register_activation_hook( self::FILE, array( self::class, 'activate' ) );
		register_deactivation_hook( self::FILE, array( self::class, 'deactivate' ) );
		if ( is_multisite() ) {
			add_action( 'admin_notices', array( self::class, 'multisite_notice' ) );
			add_action( 'network_admin_notices', array( self::class, 'multisite_notice' ) );
			return;
		}
		add_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) );
		add_action( 'plugins_loaded', array( Stores::class, 'register_providers' ) );
		add_action( 'admin_notices', array( Features::class, 'notice' ) );
		// Every feature registers before the first category does, however early the registry is first touched.
		add_action( 'wp_abilities_api_categories_init', array( Features::class, 'fire' ), PHP_INT_MIN );
		add_action( 'wp_abilities_api_categories_init', array( Features::class, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( Features::class, 'register_abilities' ) );
		add_action( 'parse_request', array( Metadata::class, 'serve_root' ), 0 );
		add_action( 'parse_request', array( Consent::class, 'serve' ), 1 );
		add_action( 'parse_request', array( Steps::class, 'serve' ), 1 );
		add_action( 'rest_api_init', array( Routes::class, 'register' ) );
		add_action( 'mcp_adapter_init', array( Server::class, 'create' ) );
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		add_filter( 'mcp_adapter_initialize_response', array( Server::class, 'initialize_response' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( BearerAuth::class, 'challenge' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( BearerAuth::class, 'end' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_exposed_cors_headers', array( BearerAuth::class, 'expose_headers' ), 10, 2 );
		add_filter( 'rest_allowed_cors_headers', array( BearerAuth::class, 'allow_headers' ), 10, 2 );
		NoCache::register();
		Connections::register();
		Menu::register();
		Health::register();
		add_filter( 'debug_information', array( RateLimit::class, 'debug_information' ) );
		add_action( 'deleted_user', array( Tokens::class, 'revoke_user' ) );
		add_action( 'wp_set_password', array( Tokens::class, 'revoke_on_set_password' ), 10, 3 );
		add_action( 'after_password_reset', array( Tokens::class, 'revoke_on_password_reset' ) );
		add_action( 'profile_update', array( Tokens::class, 'revoke_on_profile_password_change' ), 10, 2 );
		add_action( 'deleted_user', array( Stores::class, 'purge_owner' ) );
		add_action( self::DAILY, array( self::class, 'daily' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/** The shipped tools file, which defines every default feature's tools. */
	public static function tools_file_path(): string {
		return dirname( self::FILE ) . '/tools/ai-with-me.tools.json';
	}

	/** Core's default features, registered through the same contract an add-on uses. */
	public static function default_features(): array {
		$can   = array(
			'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
		);
		$admin = array(
			'permission_callback' => static fn() => current_user_can( 'manage_options' ),
		);
		$base  = array(
			'contract'   => Features::CONTRACT,
			'tools_file' => self::tools_file_path(),
		);
		return array(
			$base + array(
				'id'      => 'read',
				'label'   => __( 'Read', 'ai-with-me' ),
				'consent' => __( 'Read your posts, categories and tags, and the site\'s name and settings.', 'ai-with-me' ),
				'tools'   => array(
					SiteInfo::NAME   => array( 'execute_callback' => array( SiteInfo::class, 'execute' ) ) + $can,
					Posts::LIST_NAME => array( 'execute_callback' => array( Posts::class, 'list' ) ) + $can,
					Posts::GET_NAME  => array( 'execute_callback' => array( Posts::class, 'get' ) ) + $can,
				),
			),
			$base + array(
				'id'      => 'drafts',
				'label'   => __( 'Drafts', 'ai-with-me' ),
				'consent' => __( 'Write new draft posts and change drafts that are not live yet.', 'ai-with-me' ),
				'tools'   => array(
					Write::CREATE_NAME => array( 'execute_callback' => Writes::wrap( 'create', array( Write::class, 'create' ) ) ) + $can,
					Write::UPDATE_NAME => array( 'execute_callback' => Writes::wrap( 'edit', array( Write::class, 'update' ) ) ) + $can,
				),
			),
			$base + array(
				'id'      => 'images',
				'label'   => __( 'Images', 'ai-with-me' ),
				'consent' => __( 'Add images to your Media Library and set a draft\'s featured image.', 'ai-with-me' ),
				'tools'   => array(
					Media::NAME => array(
						'execute_callback'    => Writes::wrap( 'image', array( Media::class, 'add' ) ),
						'permission_callback' => array( Media::class, 'may' ),
					),
				),
			),
			$base + array(
				'id'      => 'terms',
				'label'   => __( 'Categories and tags', 'ai-with-me' ),
				'consent' => __( 'Set the categories and tags of drafts.', 'ai-with-me' ),
				'tools'   => array(
					Terms::NAME => array( 'execute_callback' => Writes::wrap( 'terms', array( Terms::class, 'set' ) ) ) + $can,
				),
			),
			$base + array(
				'id'      => 'publish',
				'label'   => __( 'Publishing', 'ai-with-me' ),
				'consent' => __( 'Publish, schedule and unpublish your own posts. Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off. Every post it publishes is listed with an undo.', 'ai-with-me' ),
				'tools'   => array(
					Publish::PUBLISH_NAME   => array( 'execute_callback' => array( Publish::class, 'publish' ) ) + $can,
					Publish::UNPUBLISH_NAME => array( 'execute_callback' => array( Publish::class, 'unpublish' ) ) + $can,
				),
			),
			// Off until an administrator switches it on, and never offered at connect (Features::listed()) (#177).
			$base + array(
				'id'         => 'settings',
				'label'      => __( 'Changing settings', 'ai-with-me' ),
				'consent'    => __( 'Switch AI With Me\'s own settings off. Only for an app that acts as an administrator, once its person turns that on next to the app. Every change is listed with an undo.', 'ai-with-me' ),
				'default_on' => false,
				'tools'      => array(
					Settings::GET_NAME    => array( 'execute_callback' => array( Settings::class, 'get' ) ) + $admin,
					Settings::UPDATE_NAME => array( 'execute_callback' => array( Settings::class, 'update' ) ) + $admin,
				),
			),
		);
	}

	/** Activation. Multisite is refused outright, network-wide or per site. */
	public static function activate( bool $network_wide ): void {
		if ( $network_wide || is_multisite() ) {
			deactivate_plugins( plugin_basename( self::FILE ), true, $network_wide );
			wp_die( esc_html( self::multisite_message() ) );
		}
		Schema::install();
		self::schedule();
	}

	/** On activation and init: schedules aiwm_daily when it is missing, so an in-place update or a lost cron array heals. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time(), 'daily', self::DAILY );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::DAILY );
	}

	/** The daily job: connections about to stop or stopped (first, while their tokens are there), then the cleanup. */
	public static function daily(): void {
		Expiry::daily();
		Tokens::purge_expired();
		Tokens::revoke_dead();
		Tokens::purge_revoked();
		Clients::prune();
		RateLimit::purge();
		Publish::purge();
		Writes::purge();
		Settings::purge();
	}

	/** Admin notice for a plugin that got activated on multisite some other way. */
	public static function multisite_notice(): void {
		if ( ! is_multisite() ) {
			return;
		}
		deactivate_plugins( plugin_basename( self::FILE ), true );
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( self::multisite_message() ) );
	}

	private static function multisite_message(): string {
		return __( 'AI With Me does not support WordPress multisite and has been deactivated.', 'ai-with-me' );
	}
}
