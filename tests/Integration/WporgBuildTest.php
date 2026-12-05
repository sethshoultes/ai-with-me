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

	/** A copy of the plugin's main file, readme and src/, the parts the build edits. */
	private function source(): string {
		$dir          = get_temp_dir() . 'aiwm-src-' . wp_generate_password( 8, false );
		$this->dirs[] = $dir;
		$root         = dirname( __DIR__, 2 );
		exec( sprintf( 'mkdir -p %1$s && cp %2$s/ai-with-me.php %2$s/readme.txt %1$s/ && cp -R %2$s/src %1$s/', escapeshellarg( $dir ), escapeshellarg( $root ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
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

		list( $code, $output, $out ) = $this->build( $src );
		$main                        = (string) file_get_contents( "$out/ai-with-me.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->assertSame( 0, $code, $output );
		$this->assertStringNotContainsString( 'Update URI', $main );
		$this->assertStringNotContainsString( 'aiwm-self-update', $main );
		$this->assertStringNotContainsString( 'Updates', $main );
		$this->assertDirectoryDoesNotExist( "$out/src/Updates" );
		// The readme no longer describes an update check the build does not make.
		$readme = (string) file_get_contents( "$out/readme.txt" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringNotContainsString( 'ai-with-me.com', $readme );
		$this->assertStringContainsString( '== External services ==', $readme );
		$this->assertStringNotContainsString( "\n\n\n", $readme, 'the cut leaves no doubled blank line' );
		// Everything else is kept.
		$this->assertStringContainsString( 'Plugin Name:', $main );
		$this->assertFileExists( "$out/src/Plugin.php" );
		exec( 'php -l ' . escapeshellarg( "$out/ai-with-me.php" ), $lint, $lint_code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertSame( 0, $lint_code );
	}

	public function test_wporg_build_fails_when_a_marker_is_missing(): void {
		$cases = array(
			'no Update URI'  => static fn( string $main ) => preg_replace( '/^.*Update URI:.*\n/m', '', $main ),
			'no marker'      => static fn( string $main ) => preg_replace( '/^.*aiwm-self-update.*\n/m', '', $main ),
			'two markers'    => static fn( string $main ) => $main . "// aiwm-self-update\n",
			'no Updates dir' => null,
			'no readme note' => 'readme',
		);
		foreach ( $cases as $name => $edit ) {
			$src = $this->source();
			if ( 'readme' === $edit ) {
				file_put_contents( "$src/readme.txt", preg_replace( '/^\*\*Update checks\.\*\*.*\n/m', '', (string) file_get_contents( "$src/readme.txt" ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			} elseif ( null === $edit ) {
				exec( 'rm -rf ' . escapeshellarg( "$src/src/Updates" ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			} else {
				file_put_contents( "$src/ai-with-me.php", $edit( (string) file_get_contents( "$src/ai-with-me.php" ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			list( $code, $output ) = $this->build( $src );
			$this->assertNotSame( 0, $code, "$name: $output" );
		}
	}
}
