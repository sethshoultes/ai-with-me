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

	/** @var array<string,self> Slug => checker, one per plugin updated from ai-with-me.com, core first. */
	private static array $checkers = array();

	/** @var \Closure|null Replaces the fetch in tests only, since SafeFetch cannot pin a request that never leaves the machine. */
	private static $fetch = null;

	/** @param array<string,string> $public_keys Key id to public key, 64 lowercase hex. */
	public function __construct( private array $public_keys, private string $manifest_url, private string $installed_version, private string $file = Plugin::FILE, private string $slug = Manifest::SLUG ) {}

	public static function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', static fn( $t ) => array_reduce( self::$checkers, static fn( $t, $c ) => $c->inject( $t ), $t ) );
		add_filter( 'plugins_api', static fn( $r, $a, $g ) => array_reduce( self::$checkers, static fn( $r, $c ) => $c->info( $r, $a, $g ), $r ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 10, 4 );
		add_action( 'load-update-core.php', array( self::class, 'recheck' ), 9 );
		self::$checkers[ Manifest::SLUG ] = new self( self::PUBLIC_KEYS, self::MANIFEST_URL, Plugin::VERSION );
	}

	/** On "Check again" on the Updates page: asks ai-with-me.com now, even in the minute when WordPress skips its own check. */
	public static function recheck(): void {
		if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core's own link, which has no nonce.
			array_walk( self::$checkers, static fn( $c ) => delete_transient( $c->key( self::CACHE ) ) );
			$saved = get_site_transient( 'update_plugins' );
			set_site_transient( 'update_plugins', is_object( $saved ) ? $saved : new \stdClass() ); // Saving it runs inject().
		}
	}

	/**
	 * An add-on updated the same way, called on plugins_loaded: $file must be "$slug/$slug.php", and its manifest under
	 * ai-with-me.com/updates/, signed by core's keys. False if not.
	 */
	public static function register_for( string $file, string $slug, string $manifest_url ): bool {
		if ( isset( self::$checkers[ $slug ] ) || 1 !== preg_match( '/^[a-z0-9-]+$/D', $slug ) || "$slug/$slug.php" !== plugin_basename( $file ) || ! Manifest::is_our_package( $manifest_url ) ) {
			return false;
		}
		self::$checkers[ $slug ] = new self( self::PUBLIC_KEYS, $manifest_url, (string) get_file_data( $file, array( 'v' => 'Version' ) )['v'], $file, $slug );
		return true;
	}

	/**
	 * On upgrader_pre_download: only the checker of the plugin hook_extra names, if it names one; else, for a package on
	 * ai-with-me.com in any scheme or case (an install sends no 'plugin' key), the one whose verified manifest names it.
	 * Any other package there is refused, so nothing from our host installs unverified.
	 */
	public static function download( mixed $reply, mixed $package, mixed $upgrader, mixed $hook_extra = array() ): mixed {
		$ours  = is_string( $package ) && self::on_our_host( $package );
		$named = array_filter( self::$checkers, static fn( $c ) => is_array( $hook_extra ) && plugin_basename( $c->file ) === ( $hook_extra['plugin'] ?? '' ) );
		foreach ( array() !== $named ? $named : ( $ours ? self::$checkers : array() ) as $c ) {
			if ( array() !== $named || ( $c->latest()['package'] ?? null ) === $package ) {
				return $c->verify_download( $reply, $package, $upgrader, $hook_extra );
			}
		}
		return $ours ? self::refused( 'update_unavailable', __( 'No verified update is available for that package.', 'ai-with-me' ) ) : $reply;
	}

	/** This plugin's transient or option name: core keeps its original names. */
	private function key( string $name ): string {
		return Manifest::SLUG === $this->slug ? $name : $name . '_' . $this->slug;
	}

	/**
	 * The verified payload when it is newer than the version that loaded and the one in the file now (an update in this request
	 * changes it), and not below the highest ever verified here, else null. Cached for 12 hours, a failure for one.
	 */
	public function latest(): ?array {
		$cached = get_transient( $this->key( self::CACHE ) );
		if ( is_array( $cached ) && array_key_exists( 'payload', $cached ) ) {
			$payload = $cached['payload'];
		} else {
			$got     = ( self::$fetch ?? SafeFetch::get( ... ) )( $this->manifest_url, self::MAX_BYTES, self::TIMEOUT );
			$payload = is_wp_error( $got ) ? $got : Manifest::verify( $got['body'], $this->public_keys, $this->slug );
			if ( is_wp_error( $payload ) ) {
				set_transient( $this->key( self::CACHE ), array( 'payload' => null ), self::CACHE_ERROR );
				return null;
			}
			set_transient( $this->key( self::CACHE ), array( 'payload' => $payload ), self::CACHE_OK );
			// The floor only rises, so a replayed older manifest is never offered again.
			if ( version_compare( $payload['version'], (string) get_option( $this->key( self::FLOOR ), '0' ), '>' ) ) {
				update_option( $this->key( self::FLOOR ), $payload['version'], false );
			}
		}
		if ( ! is_array( $payload ) || ! version_compare( $payload['version'], $this->installed_version, '>' )
			|| ( is_readable( $this->file ) && ! version_compare( $payload['version'], (string) get_file_data( $this->file, array( 'v' => 'Version' ) )['v'], '>' ) )
			|| ! version_compare( $payload['version'], (string) get_option( $this->key( self::FLOOR ), '0' ), '>=' ) ) {
			return null;
		}
		return $payload;
	}

	/**
	 * On pre_set_site_transient_update_plugins: drops any entry for our file, whoever wrote it, then offers
	 * the verified update or records none. Only an entry written here can name our file.
	 *
	 * @param mixed $transient The update_plugins value.
	 */
	public function inject( mixed $transient ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$file      = plugin_basename( $this->file );
		$response  = isset( $transient->response ) && is_array( $transient->response ) ? $transient->response : array();
		$no_update = isset( $transient->no_update ) && is_array( $transient->no_update ) ? $transient->no_update : array();
		unset( $response[ $file ], $no_update[ $file ] );

		$payload = $this->latest();
		if ( null !== $payload ) {
			$response[ $file ] = (object) array(
				'slug'         => $this->slug,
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
				'slug'        => $this->slug,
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
	 */
	public function info( mixed $res, string $action, mixed $args ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? null ) !== $this->slug ) {
			return $res;
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$local   = get_plugin_data( $this->file, false, false );
		$payload = $this->latest();
		if ( null !== $payload ) {
			return (object) array(
				'name'          => $local['Name'],
				'slug'          => $this->slug,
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
		return (object) array(
			'name'         => $local['Name'],
			'slug'         => $this->slug,
			'version'      => $local['Version'],
			'requires'     => $local['RequiresWP'],
			'requires_php' => $local['RequiresPHP'],
			'homepage'     => self::URL,
			'sections'     => array( 'description' => wpautop( esc_html( $local['Description'] ) ) ),
		);
	}

	/**
	 * For a download download() gave this plugin: fetches the package the verified manifest names and returns the file
	 * once its hash and its own Version header match. Fails closed; a mismatch also forgets the cached manifest.
	 */
	public function verify_download( mixed $reply, mixed $package, mixed $upgrader, mixed $hook_extra = array() ): mixed {
		if ( ! is_string( $package ) ) {
			return $reply;
		}
		$payload = $this->latest();
		if ( null === $payload ) {
			return self::refused( 'update_unavailable', __( 'No verified update is available for this plugin.', 'ai-with-me' ) );
		}
		if ( $package !== $payload['package'] ) {
			delete_transient( $this->key( self::CACHE ) );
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
		$version = $this->zip_version( $file );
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
		delete_transient( $this->key( self::CACHE ) );
		return self::refused( $code, $message );
	}

	private function zip_version( string $file ): ?string {
		return self::zip_header( $file, $this->slug . '/' . $this->slug . '.php', 'Version' );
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
