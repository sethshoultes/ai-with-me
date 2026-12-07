<?php
/**
 * The wordpress.org build: no Update URI header, no update checker, no src/Updates.
 *
 * @package AIWithMe
 */

class WporgBuildTest extends WP_UnitTestCase {

	/** @var string[] Directories to remove. */
	private array $dirs = array();

	public function tear_down(): void {
		foreach ( $this->dirs as $dir ) {
			exec( 'rm -rf ' . escapeshellarg( $dir ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		parent::tear_down();
	}

	/** A copy of the plugin's main file, readme, uninstall.php and src/, the parts the build edits. */
	private function source(): string {
		$dir          = get_temp_dir() . 'aiwm-src-' . wp_generate_password( 8, false );
		$this->dirs[] = $dir;
		$root         = dirname( __DIR__, 2 );
		exec( sprintf( 'mkdir -p %1$s && cp %2$s/ai-with-me.php %2$s/readme.txt %2$s/uninstall.php %1$s/ && cp -R %2$s/src %1$s/', escapeshellarg( $dir ), escapeshellarg( $root ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return $dir;
	}

	/** @return array{0:int,1:string,2:string} Exit code, output, and the out directory. */
	private function build( string $src ): array {
		$out          = get_temp_dir() . 'aiwm-out-' . wp_generate_password( 8, false );
		$this->dirs[] = $out;
		exec( sprintf( 'bash %s %s %s 2>&1', escapeshellarg( dirname( __DIR__, 2 ) . '/bin/build-wporg.sh' ), escapeshellarg( $src ), escapeshellarg( $out ) ), $lines, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return array( $code, implode( "\n", $lines ), $out );
	}

	public function test_wporg_build_has_no_update_uri_no_checker_and_no_updates_dir(): void {
		$src = $this->source();
		$this->assertStringContainsString( 'Update URI:', (string) file_get_contents( "$src/ai-with-me.php" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringContainsString( 'ai-with-me.com', (string) file_get_contents( "$src/readme.txt" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$uninstall = (string) file_get_contents( "$src/uninstall.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringContainsString( "delete_option( 'aiwm_update_floor' );", $uninstall, 'the self-hosted plugin still clears its update floor' );
		$this->assertStringContainsString( "'aiwm_update_floor_', ", $uninstall, 'and its add-ons\' floors' );

		list( $code, $output, $out ) = $this->build( $src );
		$main                        = (string) file_get_contents( "$out/ai-with-me.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->assertSame( 0, $code, $output );
		$this->assertStringNotContainsString( 'Update URI', $main );
		$this->assertStringNotContainsString( 'aiwm-self-update', $main );
		$this->assertStringNotContainsString( 'Updates', $main );
		$this->assertDirectoryDoesNotExist( "$out/src/Updates" );
		// The readme no longer describes an update check the build does not make; it still names the phone app's service.
		$readme = (string) file_get_contents( "$out/readme.txt" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertDoesNotMatchRegularExpression( '/update check|newest version|new version from/i', $readme );
		$this->assertStringContainsString( 'mcp.ai-with-me.com', $readme );
		$this->assertStringContainsString( '== External services ==', $readme );
		$this->assertStringNotContainsString( "\n\n\n", $readme, 'the cut leaves no doubled blank line' );
		$this->assertStringStartsWith( "=== AI With Me ===\n", $readme );
		$this->assertStringContainsString( "\nStable tag: " . \AIWithMe\Plugin::VERSION . "\n", $readme );
		// Uninstall no longer clears the update floors the build has no updater to write (#308).
		$uninstall = (string) file_get_contents( "$out/uninstall.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringNotContainsString( 'update_floor', $uninstall );
		$this->assertStringNotContainsString( 'aiwm-self-update', $uninstall );
		foreach ( array( "'aiwm_rl_', 'aiwm_consent_', 'aiwm_code_', '_transient_aiwm_'", 'aiwm_revoked_at', 'aiwm_allow_default', "delete_option( 'aiwm_stores' );" ) as $kept ) {
			$this->assertStringContainsString( $kept, $uninstall );
		}
		exec( 'php -l ' . escapeshellarg( "$out/uninstall.php" ), $lint, $lint_code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertSame( 0, $lint_code );
		// Everything else is kept.
		$this->assertStringContainsString( 'Plugin Name:', $main );
		$this->assertFileExists( "$out/src/Plugin.php" );
		exec( 'php -l ' . escapeshellarg( "$out/ai-with-me.php" ), $lint, $lint_code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertSame( 0, $lint_code );
	}

	public function test_wporg_build_fails_when_a_marker_is_missing(): void {
		// Each case: the source file it edits (null: delete src/Updates), the edit, and the failure the build must name.
		$cases = array(
			'no Update URI'                => array( 'ai-with-me.php', static fn( string $f ) => preg_replace( '/^.*Update URI:.*\n/m', '', $f ), 'expected exactly one Update URI header' ),
			'no marker'                    => array( 'ai-with-me.php', static fn( string $f ) => preg_replace( '/^.*aiwm-self-update.*\n/m', '', $f ), 'aiwm-self-update line in ai-with-me.php, found 0' ),
			'two markers'                  => array( 'ai-with-me.php', static fn( string $f ) => $f . "// aiwm-self-update\n", 'aiwm-self-update line in ai-with-me.php, found 2' ),
			'no Updates dir'               => array( null, null, 'src/Updates/ not found' ),
			'no readme note'               => array( 'readme.txt', static fn( string $f ) => preg_replace( '/^\*\*Update checks\.\*\*.*\n/m', '', $f ), 'expected exactly one Update checks paragraph' ),
			'update wording elsewhere'     => array( 'readme.txt', static fn( string $f ) => $f . "* Faster update check.\n", 'readme.txt still describes an update check' ),
			'readme title'                 => array( 'readme.txt', static fn( string $f ) => preg_replace( '/^=== AI With Me ===/', '=== AI With You ===', $f ), 'readme.txt does not start with === AI With Me ===' ),
			'stable tag not the version'   => array( 'readme.txt', static fn( string $f ) => preg_replace( '/^Stable tag: .*$/m', 'Stable tag: 9.9.9', $f ), 'Stable tag' ),
			'no stable tag'                => array( 'readme.txt', static fn( string $f ) => preg_replace( '/^Stable tag: .*\n/m', '', $f ), 'Stable tag' ),
			'no uninstall marker'          => array( 'uninstall.php', static fn( string $f ) => str_replace( ' // aiwm-self-update', '', $f ), 'aiwm-self-update line in uninstall.php, found 0' ),
			'no update floor prefix'       => array( 'uninstall.php', static fn( string $f ) => str_replace( "'aiwm_update_floor_', ", '', $f ), "expected exactly one 'aiwm_update_floor_' prefix in uninstall.php, found 0" ),
			'update floor named elsewhere' => array( 'uninstall.php', static fn( string $f ) => $f . "// aiwm_update_floor\n", 'uninstall.php still names the update floor' ),
		);
		foreach ( $cases as $name => list( $file, $edit, $message ) ) {
			$src = $this->source();
			if ( null === $file ) {
				exec( 'rm -rf ' . escapeshellarg( "$src/src/Updates" ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			} else {
				$before = (string) file_get_contents( "$src/$file" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$after  = $edit( $before );
				$this->assertNotSame( $before, $after, "$name: the edit changes $file" );
				file_put_contents( "$src/$file", $after ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			list( $code, $output ) = $this->build( $src );
			$this->assertNotSame( 0, $code, "$name: $output" );
			$this->assertStringContainsString( $message, $output, $name );
		}
	}
}
