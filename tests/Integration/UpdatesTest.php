<?php
/**
 * The own update system: a signed manifest from ai-with-me.com, never a downgrade, never wordpress.org.
 *
 * @package AIWithMe
 */

use AIWithMe\Plugin;
use AIWithMe\Updates\Checker;

class UpdatesTest extends WP_UnitTestCase {

	private const INSTALLED = '1.0.0';

	private const ADDON     = 'aiwm-addon';
	private const ADDON_URL = 'https://ai-with-me.com/updates/aiwm-addon.json';

	/** @var array<string,Checker> The registered checkers before the test. */
	private array $checkers_before = array();

	private string $secret = '';

	private string $public = '';

	private Checker $checker;

	/** @var int Times the manifest was fetched. */
	private int $fetches = 0;

	/** @var string|WP_Error What the manifest fetch answers. */
	private $manifest;

	/** @var string[] URLs that reached the HTTP layer. */
	private array $requested = array();

	/** @var string Zip bytes a download is answered with. */
	private string $zip = '';

	/** @var string[] Temp files to remove. */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$pair            = sodium_crypto_sign_keypair();
		$this->secret    = sodium_crypto_sign_secretkey( $pair );
		$this->public    = bin2hex( sodium_crypto_sign_publickey( $pair ) );
		$this->checker   = new Checker( array( 'k1' => $this->public ), Checker::MANIFEST_URL, self::INSTALLED );
		$this->fetches   = 0;
		$this->requested = array();
		$this->manifest  = new WP_Error( 'fetch_failed', 'down' );
		$this->checkers_before = $this->checkers( array( 'ai-with-me' => $this->checker ) );
		$this->set_fetcher(
			function ( string $url, int $max, int $timeout ) {
				++$this->fetches;
				$this->assertContains( $url, array( Checker::MANIFEST_URL, self::ADDON_URL ) );
				$this->assertSame( array( 65536, 5 ), array( $max, $timeout ) );
				return is_wp_error( $this->manifest ) ? $this->manifest : array(
					'body' => $this->manifest,
					'type' => 'application/json',
				);
			}
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requested[] = $url;
				if ( ! empty( $args['filename'] ) ) {
					file_put_contents( $args['filename'], $this->zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => $args['filename'] ?? null,
				);
			},
			10,
			3
		);
	}

	/** A real "<slug>/<slug>.php" in the plugins directory, as register_for() requires; removed in tear_down. */
	private function addon_file(): string {
		$file = WP_PLUGIN_DIR . '/' . self::ADDON . '/' . self::ADDON . '.php';
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, "<?php\n/**\n * Plugin Name: Add-on\n * Version: " . self::INSTALLED . "\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->files[] = $file;
		return $file;
	}

	public function tear_down(): void {
		$this->set_fetcher( null );
		$this->checkers( $this->checkers_before );
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		if ( is_dir( WP_PLUGIN_DIR . '/' . self::ADDON ) ) {
			rmdir( WP_PLUGIN_DIR . '/' . self::ADDON ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		parent::tear_down();
	}

	/** Replaces the registered checkers; returns the ones before. */
	private function checkers( array $checkers ): array {
		$p = new ReflectionProperty( Checker::class, 'checkers' );
		$p->setAccessible( true );
		$before = $p->getValue();
		$p->setValue( null, $checkers );
		return $before;
	}

	private function set_fetcher( ?Closure $fetch ): void {
		$p = new ReflectionProperty( Checker::class, 'fetch' );
		$p->setAccessible( true );
		$p->setValue( null, $fetch );
	}

	/** Serves a manifest signed with the test key, for $version, and forgets any cached one. */
	private function serve( string $version, array $more = array() ): array {
		$payload        = $more + array(
			'slug'         => 'ai-with-me',
			'version'      => $version,
			'package'      => "https://ai-with-me.com/updates/ai-with-me-$version.zip",
			'sha256'       => str_repeat( 'ab', 32 ),
			'requires'     => '6.9',
			'requires_php' => '8.1',
			'tested'       => '6.9',
			'released'     => '2026-12-05T00:00:00Z',
			'changelog'    => 'Fixes.',
		);
		$bytes          = (string) wp_json_encode( $payload );
		$this->manifest = (string) wp_json_encode(
			array(
				'payload'   => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				'key_id'    => 'k1',
				'signature' => bin2hex( sodium_crypto_sign_detached( $bytes, $this->secret ) ),
			)
		);
		delete_transient( Checker::CACHE );
		delete_transient( Checker::CACHE . '_' . self::ADDON );
		return $payload;
	}

	/** Zip bytes of the stub plugin whose header says $version, in the folder $slug. */
	private function stub_zip( string $version, string $slug = 'ai-with-me' ): string {
		$file          = wp_tempnam( 'aiwm-stub' );
		$this->files[] = $file;
		$zip           = new ZipArchive();
		$zip->open( $file, ZipArchive::OVERWRITE );
		$template = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/stub-plugin/ai-with-me.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$zip->addFromString( "$slug/$slug.php", str_replace( '{{version}}', $version, $template ) );
		$zip->close();
		return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	private function ours(): array {
		return array( 'plugin' => plugin_basename( Plugin::FILE ) );
	}

	private function download( string $package ) {
		$got = Checker::download( false, $package, new WP_Upgrader(), $this->ours() );
		if ( is_string( $got ) ) {
			$this->files[] = $got;
		}
		return $got;
	}

	public function test_newer_signed_version_is_offered_in_the_transient(): void {
		$payload = $this->serve( '1.2.0' );
		$entry   = $this->checker->inject( new stdClass() )->response[ plugin_basename( Plugin::FILE ) ];

		$this->assertSame( 'ai-with-me', $entry->slug );
		$this->assertSame( plugin_basename( Plugin::FILE ), $entry->plugin );
		$this->assertSame( '1.2.0', $entry->new_version );
		$this->assertSame( $payload['package'], $entry->package );
		$this->assertSame( array( '6.9', '8.1', '6.9' ), array( $entry->requires, $entry->requires_php, $entry->tested ) );
		$this->assertSame( 'https://ai-with-me.com', $entry->url );
	}

	public function test_version_at_or_below_installed_is_not_offered(): void {
		foreach ( array( self::INSTALLED, '0.9.0' ) as $version ) {
			$this->serve( $version );
			$this->assertNull( $this->checker->latest(), $version );
			$transient = $this->checker->inject( new stdClass() );
			$this->assertArrayNotHasKey( plugin_basename( Plugin::FILE ), $transient->response ?? array() );
			$this->assertArrayHasKey( plugin_basename( Plugin::FILE ), $transient->no_update );
		}
	}

	public function test_version_below_highest_seen_is_not_offered(): void {
		$this->serve( '1.2.0' );
		$this->assertSame( '1.2.0', $this->checker->latest()['version'] );
		$this->assertSame( '1.2.0', get_option( 'aiwm_update_floor' ) );

		// A replayed older, validly signed manifest.
		$this->serve( '1.1.0' );
		$this->assertNull( $this->checker->latest() );
		$this->assertSame( '1.2.0', get_option( 'aiwm_update_floor' ) );
	}

	public function test_fetch_failure_offers_nothing_and_is_cached_for_an_hour(): void {
		$this->assertNull( $this->checker->latest() );
		$this->assertNull( $this->checker->latest() );
		$this->assertSame( 1, $this->fetches );
		$left = (int) get_option( '_transient_timeout_' . Checker::CACHE ) - time();
		$this->assertGreaterThan( HOUR_IN_SECONDS - 60, $left );
		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $left );

		// A good one is kept for twelve hours.
		$this->serve( '1.2.0' );
		$this->checker->latest();
		$this->assertGreaterThan( 12 * HOUR_IN_SECONDS - 60, (int) get_option( '_transient_timeout_' . Checker::CACHE ) - time() );
	}

	public function test_plugins_api_answers_only_our_slug(): void {
		$this->serve( '1.2.0' );
		$this->assertFalse( $this->checker->info( false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );
		$this->assertFalse( $this->checker->info( false, 'query_plugins', (object) array( 'slug' => 'ai-with-me' ) ) );
		$ours = $this->checker->info( false, 'plugin_information', (object) array( 'slug' => 'ai-with-me' ) );
		$this->assertSame( '1.2.0', $ours->version );
		$this->assertSame( 'ai-with-me', $ours->slug );
	}

	public function test_plugins_api_answers_from_local_headers_without_a_manifest(): void {
		$ours = $this->checker->info( false, 'plugin_information', (object) array( 'slug' => 'ai-with-me' ) );

		$this->assertIsObject( $ours );
		$this->assertSame( get_plugin_data( Plugin::FILE, false, false )['Version'], $ours->version );
		$this->assertSame( array(), $this->requested, 'nothing reached the HTTP layer, wordpress.org included' );
	}

	public function test_inject_removes_an_entry_it_did_not_write(): void {
		$file                = plugin_basename( Plugin::FILE );
		$transient           = new stdClass();
		$transient->response = array(
			$file             => (object) array(
				'package'     => 'https://elsewhere.example/ai-with-me.zip',
				'new_version' => '9.9.9',
			),
			'other/other.php' => (object) array( 'new_version' => '2.0' ),
		);
		$result              = $this->checker->inject( $transient );

		$this->assertArrayNotHasKey( $file, $result->response );
		$this->assertArrayHasKey( 'other/other.php', $result->response );
	}

	public function test_changelog_is_escaped(): void {
		$this->serve( '1.2.0', array( 'changelog' => "<script>alert(1)</script>\n\nSecond <b>line</b>" ) );
		$changelog = $this->checker->info( false, 'plugin_information', (object) array( 'slug' => 'ai-with-me' ) )->sections['changelog'];

		$this->assertStringNotContainsString( '<script>', $changelog );
		$this->assertStringNotContainsString( '<b>', $changelog );
		$this->assertStringContainsString( '&lt;script&gt;', $changelog );
		$this->assertStringContainsString( '<p>', $changelog );
	}

	public function test_verified_download_returns_the_file(): void {
		$this->zip = $this->stub_zip( '1.2.0' );
		$payload   = $this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', $this->zip ) ) );
		$got       = $this->download( $payload['package'] );

		$this->assertIsString( $got );
		$this->assertSame( $this->zip, file_get_contents( $got ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertSame( array( $payload['package'] ), $this->requested );
	}

	public function test_download_with_wrong_sha256_is_refused(): void {
		$this->zip = $this->stub_zip( '1.2.0' );
		$payload   = $this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', 'other bytes' ) ) );
		$this->assertNotNull( get_transient( Checker::CACHE ), 'the manifest is cached before the download' );

		$got = $this->download( $payload['package'] );

		$this->assertWPError( $got );
		$this->assertSame( 'download_hash_mismatch', $got->get_error_code() );
		// The stale package is cleared, so the next check fetches the manifest again.
		$this->assertFalse( get_transient( Checker::CACHE ) );
	}

	public function test_zip_whose_header_version_differs_is_refused(): void {
		$this->zip = $this->stub_zip( '1.0.0' );
		$payload   = $this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', $this->zip ) ) );
		$got       = $this->download( $payload['package'] );

		$this->assertWPError( $got );
		$this->assertSame( 'download_version_mismatch', $got->get_error_code() );
	}

	public function test_other_plugins_downloads_are_left_alone(): void {
		$this->serve( '1.2.0' );
		$got = Checker::download( 'reply', 'https://downloads.wordpress.org/plugin/other.2.0.zip', new WP_Upgrader(), array( 'plugin' => 'other/other.php' ) );

		$this->assertSame( 'reply', $got );
		$this->assertSame( 0, $this->fetches );
		$this->assertSame( array(), $this->requested );
		$this->assertFalse( Checker::download( false, 'x', new WP_Upgrader(), array( 'theme' => 'twentytwentyfive' ) ) );
	}

	public function test_our_plugin_download_is_refused_when_manifest_is_unavailable(): void {
		$got = $this->download( 'https://ai-with-me.com/updates/ai-with-me-1.2.0.zip' );

		$this->assertWPError( $got );
		$this->assertSame( array(), $this->requested );
	}

	public function test_foreign_package_for_our_plugin_is_refused(): void {
		$this->serve( '1.2.0' );
		$got = $this->download( 'https://elsewhere.example/x.zip' );

		$this->assertWPError( $got );
		$this->assertSame( 'download_package_mismatch', $got->get_error_code() );
		$this->assertSame( array(), $this->requested );
	}

	/** What an install sends: `wp plugin install ai-with-me --force` names no plugin. */
	private function install( $package ) {
		$got = Checker::download(
			false,
			$package,
			new WP_Upgrader(),
			array(
				'type'   => 'plugin',
				'action' => 'install',
			)
		);
		if ( is_string( $got ) ) {
			$this->files[] = $got;
		}
		return $got;
	}

	public function test_an_install_of_a_package_on_our_host_is_verified(): void {
		foreach ( array(
			'https://ai-with-me.com/updates/ai-with-me-1.2.0.zip',
			'http://ai-with-me.com/updates/ai-with-me-1.2.0.zip',
			'https://AI-With-Me.com./other/x.zip',
		) as $package ) {
			$got = $this->install( $package );
			$this->assertWPError( $got, $package );
		}
		$this->assertSame( array(), $this->requested, 'nothing downloaded without a verified manifest' );

		$this->zip = $this->stub_zip( '1.2.0' );
		$payload   = $this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', $this->zip ) ) );
		$this->assertIsString( $this->install( $payload['package'] ) );

		$this->zip = $this->stub_zip( '1.2.0' ) . 'tampered';
		$this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', $this->stub_zip( '1.2.0' ) ) ) );
		$this->assertWPError( $this->install( $payload['package'] ) );
	}

	public function test_an_install_from_elsewhere_is_left_alone(): void {
		$this->assertFalse( $this->install( 'https://downloads.wordpress.org/plugin/other.zip' ) );
		$this->assertSame( 0, $this->fetches );
	}

	public function test_a_package_that_is_not_a_string_is_left_alone(): void {
		$this->assertSame( 'reply', Checker::download( 'reply', null, new WP_Upgrader(), array( 'plugin' => 'other/other.php' ) ) );
		$this->assertSame( 'reply', Checker::download( 'reply', null, new WP_Upgrader(), $this->ours() ) );
		$this->assertSame( 0, $this->fetches );
		$this->assertSame( array(), $this->requested );
	}

	public function test_an_add_on_registers_only_for_a_manifest_under_our_updates_path(): void {
		foreach ( array(
			'https://evil.example/updates/x.json',
			'http://ai-with-me.com/updates/x.json',
			'https://ai-with-me.com/other/x.json',
			'https://ai-with-me.com/updates/../x.json',
		) as $url ) {
			$this->assertFalse( Checker::register_for( $this->addon_file(), self::ADDON, $url ), $url );
		}
		$this->assertFalse( Checker::register_for( Plugin::FILE, 'ai-with-me', Checker::MANIFEST_URL ), 'core\'s slug is taken' );
		$this->assertFalse( Checker::register_for( Plugin::FILE, 'mem', self::ADDON_URL ), 'core\'s file under another slug' );
		$this->assertFalse( Checker::register_for( '', 'zz', self::ADDON_URL ), 'no file' );
		$this->assertFalse( Checker::register_for( $this->addon_file(), 'Bad Slug', self::ADDON_URL ) );
		$this->assertTrue( Checker::register_for( $this->addon_file(), self::ADDON, self::ADDON_URL ) );
		$this->assertFalse( Checker::register_for( $this->addon_file(), self::ADDON, self::ADDON_URL ), 'once per slug' );
	}

	public function test_an_add_on_package_is_verified_by_the_add_on_under_its_own_keys(): void {
		$file  = $this->addon_file();
		$addon = new Checker( array( 'k1' => $this->public ), self::ADDON_URL, self::INSTALLED, $file, self::ADDON );
		$this->checkers( array( 'ai-with-me' => $this->checker, self::ADDON => $addon ) );
		$this->zip = $this->stub_zip( '1.2.0', self::ADDON );
		$payload   = $this->serve(
			'1.2.0',
			array(
				'slug'    => self::ADDON,
				'package' => 'https://ai-with-me.com/updates/' . self::ADDON . '-1.2.0.zip',
				'sha256'  => hash( 'sha256', $this->zip ),
			)
		);
		$this->assertIsString( $this->install( $payload['package'] ), 'an install names no plugin: the add-on whose manifest names it verifies it' );
		$this->assertSame( '1.2.0', get_option( Checker::FLOOR . '_' . self::ADDON ) );
		$this->assertFalse( get_option( Checker::FLOOR ), 'core\'s floor is its own' );
		$this->assertNull( $this->checker->latest(), 'core refuses a manifest naming another slug' );
		$named = Checker::download( false, 'https://ai-with-me.com/updates/ai-with-me-1.2.0.zip', new WP_Upgrader(), array( 'plugin' => plugin_basename( $file ) ) );
		$this->assertSame( 'download_package_mismatch', $named->get_error_code(), 'named, it is the add-on\'s checker that answers' );
	}

	/** WordPress saves a new list of updates in the request that ran the update, where the checker began with the old version (#466). */
	public function test_an_update_is_not_offered_again_once_it_is_installed(): void {
		$file  = $this->addon_file();
		$name  = plugin_basename( $file );
		$addon = new Checker( array( 'k1' => $this->public ), self::ADDON_URL, self::INSTALLED, $file, self::ADDON );
		$this->checkers( array( self::ADDON => $addon ) );
		$this->zip = $this->stub_zip( '1.2.0', self::ADDON );
		$this->serve(
			'1.2.0',
			array(
				'slug'    => self::ADDON,
				'package' => 'https://ai-with-me.com/updates/' . self::ADDON . '-1.2.0.zip',
				'sha256'  => hash( 'sha256', $this->zip ),
			)
		);
		set_site_transient( 'update_plugins', new stdClass() );
		$this->assertSame( '1.2.0', get_site_transient( 'update_plugins' )->response[ $name ]->new_version );

		// As "update now", Dashboard > Updates and `wp plugin update` do it, with the hook wp-admin adds: a new list is saved last.
		add_action( 'upgrader_process_complete', 'wp_update_plugins', 10, 0 );
		( new Plugin_Upgrader( new Automatic_Upgrader_Skin() ) )->bulk_upgrade( array( $name ) );

		$this->assertSame( '1.2.0', get_plugin_data( $file, false, false )['Version'], 'the update ran' );
		$saved = get_site_transient( 'update_plugins' );
		$this->assertArrayNotHasKey( $name, $saved->response );
		$this->assertArrayHasKey( $name, $saved->no_update );
	}

	/** "Check again" finds a version published since the stored answer, also within the minute in which WordPress skips its own check (#468). */
	public function test_check_again_asks_afresh_and_opening_the_page_does_not(): void {
		$file  = $this->addon_file();
		$addon = new Checker( array( 'k1' => $this->public ), self::ADDON_URL, self::INSTALLED, $file, self::ADDON );
		$this->checkers( array( self::ADDON => $addon ) );
		$more = array(
			'slug'    => self::ADDON,
			'package' => 'https://ai-with-me.com/updates/' . self::ADDON . '-1.2.0.zip',
		);
		$this->serve( self::INSTALLED, $more );
		$addon->latest();
		$key    = Checker::CACHE . '_' . self::ADDON;
		$stored = get_transient( $key );
		$this->serve( '1.2.0', $more ); // Published now; the site still holds the older answer.
		set_transient( $key, $stored, 12 * HOUR_IN_SECONDS );
		$just_checked = array(
			'last_checked' => time(),
			'checked'      => wp_list_pluck( get_plugins(), 'Version' ),
		);
		set_site_transient( 'update_plugins', (object) $just_checked );
		$offered = static fn() => isset( get_site_transient( 'update_plugins' )->response[ plugin_basename( $file ) ] );
		$open    = function ( string $role, array $get ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$_GET = $get;
			do_action( 'load-update-core.php' );
			$_GET = array();
		};
		$fetches = $this->fetches;

		$open( 'administrator', array() );
		$open( 'subscriber', array( 'force-check' => '1' ) );
		$this->assertSame( array( false, $fetches ), array( $offered(), $this->fetches ), 'opening the page, or a person who may not update, asks nothing' );

		$open( 'administrator', array( 'force-check' => '1' ) );
		$this->assertSame( array( true, $fetches + 1 ), array( $offered(), $this->fetches ), 'one question, and the new version is offered' );
	}

	public function test_a_download_naming_a_plugin_is_answered_by_that_plugins_checker_only(): void {
		$file  = $this->addon_file();
		$addon = new Checker( array( 'k1' => $this->public ), self::ADDON_URL, self::INSTALLED, $file, self::ADDON );
		$this->checkers( array( 'ai-with-me' => $this->checker, self::ADDON => $addon ) );
		$this->zip = $this->stub_zip( '1.2.0' );
		$core      = $this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', $this->zip ) ) );
		// Core's verified package, named as the add-on's: the add-on's checker answers, and it has no such update.
		$got = Checker::download( false, $core['package'], new WP_Upgrader(), array( 'plugin' => plugin_basename( $file ) ) );
		$this->assertWPError( $got );
		$this->assertSame( 'update_unavailable', $got->get_error_code() );
		$this->assertSame( array(), $this->requested );
	}

	public function test_no_outbound_request_carries_the_site_address(): void {
		$sent = array();
		$spy  = function ( $pre, $args, $url ) use ( &$sent ) {
			$sent[ $url ] = $args;
			return $pre;
		};
		add_filter( 'pre_http_request', $spy, 1, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		// IP literals need no DNS; each goes through the real caller and on to the HTTP layer.
		$manifest = 'https://93.184.216.34/updates/ai-with-me.json';
		$image    = 'https://93.184.216.34/x.png';
		$client   = 'https://93.184.216.34/client.json';

		$this->set_fetcher( null );
		( new Checker( array( 'k1' => $this->public ), $manifest, self::INSTALLED ) )->latest();
		\AIWithMe\Abilities\Media::add( array( 'url' => $image ) );
		\AIWithMe\OAuth\Cimd::resolve( $client );

		$this->set_fetcher(
			fn() => array(
				'body' => $this->manifest,
				'type' => 'application/json',
			)
		);
		$this->zip = $this->stub_zip( '1.2.0' );
		$payload   = $this->serve( '1.2.0', array( 'sha256' => hash( 'sha256', $this->zip ) ) );
		$filters   = has_filter( 'http_request_args' );
		$this->assertIsString( $this->download( $payload['package'] ) );
		$this->assertSame( $filters, has_filter( 'http_request_args' ), 'the user-agent filter is gone after a download' );
		$down = static fn() => new WP_Error( 'http_request_failed', 'down' );
		add_filter( 'pre_http_request', $down, 20 );
		$this->assertWPError( $this->download( $payload['package'] ) );
		remove_filter( 'pre_http_request', $down, 20 );
		$this->assertSame( $filters, has_filter( 'http_request_args' ), 'and after a failed one' );
		remove_filter( 'pre_http_request', $spy, 1 );

		$this->assertSame( array( $manifest, $image, $client, $payload['package'] ), array_keys( $sent ) );
		$site = array( home_url(), (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( $sent as $url => $args ) {
			$this->assertSame( 'AI-With-Me/' . Plugin::VERSION, $args['user-agent'], $url );
			foreach ( array_merge( array( $args['user-agent'] ), array_map( 'strval', (array) $args['headers'] ) ) as $value ) {
				foreach ( $site as $needle ) {
					$this->assertStringNotContainsString( $needle, $value, $url );
				}
			}
		}
	}
}
