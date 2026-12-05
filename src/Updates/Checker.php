<?php
/**
 * Updates from ai-with-me.com until the plugin is on wordpress.org. Absent from the wordpress.org build.
 *
 * What still reaches wordpress.org: core's update check (wp_update_plugins) sends every installed plugin's
 * headers, ours included (name, version, Update URI), to api.wordpress.org. The Update URI keeps wordpress.org
 * from answering for it, and inject() drops any answer for our file. Only plugin_information (plugins_api) is
 * answered here without asking wordpress.org.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Updates;

use AIWithMe\Http\SafeFetch;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Manifest.php';

final class Checker {

	/**
	 * The release keys. k1 signs every release; k2 is the offline key that signs only the release replacing a
	 * lost or leaked k1. Neither secret is ever in this repository.
	 */
	public const PUBLIC_KEYS = array(
		'k1' => '08e9b25ee632feb5c8b32e157efaf5daaae729c0fe6fe331ceed0379ad015f46',
		'k2' => '2c71a326dd5402832022c9956fd92cada2553cc2bacc0eefdd36c1f5351b85c3',
	);

	public const MANIFEST_URL = 'https://ai-with-me.com/updates/ai-with-me.json';
	public const CACHE        = 'aiwm_update_manifest';
	public const FLOOR        = 'aiwm_update_floor';

	private const MAX_BYTES   = 65536;
	private const TIMEOUT     = 5;
	private const CACHE_OK    = 12 * HOUR_IN_SECONDS;
	private const CACHE_ERROR = HOUR_IN_SECONDS;
	private const URL         = 'https://ai-with-me.com';
	private const PACKAGES    = 'https://ai-with-me.com/updates/';

	/**
	 * Replaces the fetch in tests only, since SafeFetch cannot pin a request that never leaves the machine.
	 *
	 * @var \Closure|null
	 */
	private static $fetch = null;

	/**
	 * @param array<string,string> $public_keys       Key id to public key, 64 lowercase hex.
	 * @param string               $manifest_url      Where the manifest is fetched from.
	 * @param string               $installed_version The running version.
	 */
	public function __construct(
		private array $public_keys,
		private string $manifest_url,
		private string $installed_version
	) {}

	public static function register(): void {
		$checker = new self( self::PUBLIC_KEYS, self::MANIFEST_URL, Plugin::VERSION );
		add_filter( 'pre_set_site_transient_update_plugins', array( $checker, 'inject' ) );
		add_filter( 'plugins_api', array( $checker, 'info' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $checker, 'verify_download' ), 10, 4 );
	}

	/**
	 * The verified payload when it is newer than the installed version and not below the highest version
	 * ever verified here, else null. A good answer is cached for 12 hours, a failure for one.
	 *
	 * @return array<string,mixed>|null
	 */
	public function latest(): ?array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && array_key_exists( 'payload', $cached ) ) {
			$payload = $cached['payload'];
		} else {
			$got     = null === self::$fetch
				? SafeFetch::get( $this->manifest_url, self::MAX_BYTES, self::TIMEOUT )
				: ( self::$fetch )( $this->manifest_url, self::MAX_BYTES, self::TIMEOUT );
			$payload = is_wp_error( $got ) ? $got : Manifest::verify( $got['body'], $this->public_keys );
			if ( is_wp_error( $payload ) ) {
				set_transient( self::CACHE, array( 'payload' => null ), self::CACHE_ERROR );
				return null;
			}
			set_transient( self::CACHE, array( 'payload' => $payload ), self::CACHE_OK );
			// The floor only rises, so a replayed older manifest is never offered again.
			if ( version_compare( $payload['version'], (string) get_option( self::FLOOR, '0' ), '>' ) ) {
				update_option( self::FLOOR, $payload['version'], false );
			}
		}
		if ( ! is_array( $payload )
			|| ! version_compare( $payload['version'], $this->installed_version, '>' )
			|| ! version_compare( $payload['version'], (string) get_option( self::FLOOR, '0' ), '>=' ) ) {
			return null;
		}
		return $payload;
	}

	/**
	 * On pre_set_site_transient_update_plugins: drops any entry for our file, whoever wrote it, then offers
	 * the verified update or records none. Only an entry written here can name our file.
	 *
	 * @param mixed $transient The update_plugins value.
	 * @return mixed
	 */
	public function inject( mixed $transient ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$file      = plugin_basename( Plugin::FILE );
		$response  = isset( $transient->response ) && is_array( $transient->response ) ? $transient->response : array();
		$no_update = isset( $transient->no_update ) && is_array( $transient->no_update ) ? $transient->no_update : array();
		unset( $response[ $file ], $no_update[ $file ] );

		$payload = $this->latest();
		if ( null !== $payload ) {
			$response[ $file ] = (object) array(
				'slug'         => Manifest::SLUG,
				'plugin'       => $file,
				'new_version'  => $payload['version'],
				'package'      => $payload['package'],
				'requires'     => (string) ( $payload['requires'] ?? '' ),
				'requires_php' => (string) ( $payload['requires_php'] ?? '' ),
				'tested'       => (string) ( $payload['tested'] ?? '' ),
				'url'          => self::URL,
			);
		} else {
			$no_update[ $file ] = (object) array(
				'slug'        => Manifest::SLUG,
				'plugin'      => $file,
				'new_version' => $this->installed_version,
				'package'     => '',
				'url'         => self::URL,
			);
		}
		$transient->response  = $response;
		$transient->no_update = $no_update;
		return $transient;
	}

	/**
	 * On plugins_api: answers plugin_information for our slug, always, so the request never reaches
	 * wordpress.org. Anything else is left as it came.
	 *
	 * @param mixed  $res    The answer so far.
	 * @param string $action The plugins_api action.
	 * @param mixed  $args   Its arguments.
	 * @return mixed
	 */
	public function info( mixed $res, string $action, mixed $args ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || Manifest::SLUG !== ( $args->slug ?? null ) ) {
			return $res;
		}
		$payload = $this->latest();
		if ( null !== $payload ) {
			return (object) array(
				'name'          => 'AI With Me',
				'slug'          => Manifest::SLUG,
				'version'       => $payload['version'],
				'requires'      => (string) ( $payload['requires'] ?? '' ),
				'requires_php'  => (string) ( $payload['requires_php'] ?? '' ),
				'tested'        => (string) ( $payload['tested'] ?? '' ),
				'last_updated'  => (string) ( $payload['released'] ?? '' ),
				'homepage'      => self::URL,
				'download_link' => $payload['package'],
				'sections'      => array( 'changelog' => wpautop( esc_html( (string) ( $payload['changelog'] ?? '' ) ) ) ),
			);
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$local = get_plugin_data( Plugin::FILE, false, false );
		return (object) array(
			'name'         => $local['Name'],
			'slug'         => Manifest::SLUG,
			'version'      => $local['Version'],
			'requires'     => $local['RequiresWP'],
			'requires_php' => $local['RequiresPHP'],
			'homepage'     => self::URL,
			'sections'     => array( 'description' => wpautop( esc_html( $local['Description'] ) ) ),
		);
	}

	/**
	 * On upgrader_pre_download: for our plugin, downloads the package the verified manifest names and returns
	 * the file once its hash and its own Version header match. Ours is hook_extra['plugin'] naming our file, or
	 * any package on ai-with-me.com, whatever its scheme, case or path: an install
	 * (`wp plugin install ai-with-me --force`) sends no 'plugin' key. Fails closed; a mismatch also forgets the cached manifest, so the next check fetches
	 * it again.
	 *
	 * @param mixed  $reply      The download so far.
	 * @param mixed  $package    The package URL; another plugin's may be null.
	 * @param mixed  $upgrader   The upgrader.
	 * @param mixed  $hook_extra Extra arguments; 'plugin' names the plugin being upgraded.
	 * @return mixed
	 */
	public function verify_download( mixed $reply, mixed $package, mixed $upgrader, mixed $hook_extra = array() ): mixed {
		if ( ! is_string( $package ) ) {
			return $reply;
		}
		$named = is_array( $hook_extra ) && plugin_basename( Plugin::FILE ) === ( $hook_extra['plugin'] ?? '' );
		if ( ! $named && ! self::on_our_host( $package ) ) {
			return $reply;
		}
		$payload = $this->latest();
		if ( null === $payload ) {
			return self::refused( 'update_unavailable', __( 'No verified update is available for AI With Me.', 'ai-with-me' ) );
		}
		if ( $package !== $payload['package'] ) {
			delete_transient( self::CACHE );
			return self::refused( 'download_package_mismatch', __( 'The update package is not the one the signed manifest names.', 'ai-with-me' ) );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// download_url takes no user-agent, so core's default, which names the site, is replaced for this one request.
		$agent = static function ( $args, $url ) {
			if ( is_string( $url ) && str_starts_with( $url, self::PACKAGES ) ) {
				$args['user-agent'] = SafeFetch::user_agent();
			}
			return $args;
		};
		add_filter( 'http_request_args', $agent, PHP_INT_MAX, 2 );
		try {
			$file = download_url( $package, 60 );
		} finally {
			remove_filter( 'http_request_args', $agent, PHP_INT_MAX );
		}
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! hash_equals( $payload['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
			return $this->reject( $file, 'download_hash_mismatch', __( 'The update package does not match the signed hash.', 'ai-with-me' ) );
		}
		$version = self::zip_version( $file );
		if ( $version !== $payload['version'] || ! version_compare( $version, $this->installed_version, '>' ) ) {
			return $this->reject( $file, 'download_version_mismatch', __( 'The update package is not the signed version.', 'ai-with-me' ) );
		}
		return $file;
	}

	/** Whether a URL's host is ai-with-me.com, in any case, with or without a trailing dot. */
	private static function on_our_host( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && Manifest::HOST === strtolower( rtrim( $host, '.' ) );
	}

	/** Removes a refused download and forgets the manifest that offered it. */
	private function reject( string $file, string $code, string $message ): WP_Error {
		wp_delete_file( $file );
		delete_transient( self::CACHE );
		return self::refused( $code, $message );
	}

	private static function zip_version( string $file ): ?string {
		return self::zip_header( $file, Manifest::SLUG . '/' . Manifest::SLUG . '.php', 'Version' );
	}

	/**
	 * A header of a file inside a zip, read as WordPress reads plugin headers (the first 8 KB). Also used by
	 * bin/sign-release.php.
	 */
	public static function zip_header( string $zip_file, string $entry, string $name ): ?string {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_file ) ) {
			return null;
		}
		$text = $zip->getFromName( $entry, 8192 );
		$zip->close();
		if ( ! is_string( $text ) || 1 !== preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $text, $m ) ) {
			return null;
		}
		return trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
	}

	private static function refused( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message );
	}
}
