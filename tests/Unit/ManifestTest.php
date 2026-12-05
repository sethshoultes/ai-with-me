<?php
/**
 * The signed update manifest: one Ed25519 signature over {slug, version, package, sha256}.
 *
 * @package AIWithMe
 */

use AIWithMe\Updates\Checker;
use AIWithMe\Updates\Manifest;

class ManifestTest extends WP_UnitTestCase {

	/** @var array{k1: string, k2: string} Secret keys, raw bytes. */
	private array $secret = array();

	/** @var array{k1: string, k2: string} Public keys, 64 lowercase hex. */
	private array $keys = array();

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'k1', 'k2' ) as $id ) {
			$pair                = sodium_crypto_sign_keypair();
			$this->secret[ $id ] = sodium_crypto_sign_secretkey( $pair );
			$this->keys[ $id ]   = bin2hex( sodium_crypto_sign_publickey( $pair ) );
		}
	}

	private function payload( array $more = array() ): array {
		return $more + array(
			'slug'         => 'ai-with-me',
			'version'      => '1.2.0',
			'package'      => 'https://ai-with-me.com/updates/ai-with-me-1.2.0.zip',
			'sha256'       => str_repeat( 'ab', 32 ),
			'requires'     => '6.9',
			'requires_php' => '8.1',
			'tested'       => '6.9',
			'released'     => '2026-12-05T00:00:00Z',
			'changelog'    => 'Fixes.',
		);
	}

	/** A manifest whose payload bytes are signed by $signed_with and labelled $key_id. */
	private function manifest( array $payload, string $key_id = 'k1', ?string $signed_with = null ): string {
		$bytes = (string) wp_json_encode( $payload );
		return (string) wp_json_encode(
			array(
				'payload'   => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				'key_id'    => $key_id,
				'signature' => bin2hex( sodium_crypto_sign_detached( $bytes, $this->secret[ $signed_with ?? $key_id ] ) ),
			)
		);
	}

	private function assert_refused( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function test_valid_manifest_verifies(): void {
		$this->assertSame( $this->payload(), Manifest::verify( $this->manifest( $this->payload() ), $this->keys ) );
	}

	public function test_payload_byte_change_breaks_signature(): void {
		$doc            = json_decode( $this->manifest( $this->payload() ), true );
		$bytes          = (string) wp_json_encode( $this->payload( array( 'version' => '9.9.9' ) ) );
		$doc['payload'] = base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assert_refused( 'bad_signature', Manifest::verify( (string) wp_json_encode( $doc ), $this->keys ) );
	}

	public function test_unknown_key_id_is_refused(): void {
		$this->assert_refused( 'unknown_key', Manifest::verify( $this->manifest( $this->payload() ), array( 'k2' => $this->keys['k2'] ) ) );
	}

	public function test_wrong_slug_is_refused(): void {
		$this->assert_refused( 'wrong_slug', Manifest::verify( $this->manifest( $this->payload( array( 'slug' => 'other-plugin' ) ) ), $this->keys ) );
	}

	public function test_package_off_host_or_http_is_refused(): void {
		foreach ( array(
			'http://ai-with-me.com/updates/ai-with-me-1.2.0.zip',
			'https://evil.example/updates/ai-with-me-1.2.0.zip',
			'https://ai-with-me.com.evil.example/updates/x.zip',
			'https://ai-with-me.com/elsewhere/ai-with-me-1.2.0.zip',
			'https://ai-with-me.com/updates/../wp-admin/x.zip',
			'https://user@ai-with-me.com/updates/x.zip',
			'https://ai-with-me.com:8443/updates/x.zip',
		) as $package ) {
			$this->assert_refused( 'bad_package', Manifest::verify( $this->manifest( $this->payload( array( 'package' => $package ) ) ), $this->keys ) );
		}
	}

	public function test_bad_hash_is_refused(): void {
		foreach ( array( str_repeat( 'a', 63 ), str_repeat( 'A', 64 ), str_repeat( 'g', 64 ), '' ) as $hash ) {
			$this->assert_refused( 'bad_hash', Manifest::verify( $this->manifest( $this->payload( array( 'sha256' => $hash ) ) ), $this->keys ) );
		}
	}

	public function test_manifest_signed_with_k2_verifies(): void {
		$this->assertSame( $this->payload(), Manifest::verify( $this->manifest( $this->payload(), 'k2' ), $this->keys ) );
	}

	public function test_k2_signature_presented_as_k1_is_refused(): void {
		$this->assert_refused( 'bad_signature', Manifest::verify( $this->manifest( $this->payload(), 'k1', 'k2' ), $this->keys ) );
	}

	public static function malformed_manifests(): array {
		return array(
			'signature 127 hex'            => array( array( 'signature' => 127 ) ),
			'signature uppercase'          => array( array( 'signature' => 'upper' ) ),
			'key_id not a string'          => array( array( 'key_id' => 7 ) ),
			'configured public key 63 hex' => array( array( 'public_key' => 63 ) ),
		);
	}

	/** @dataProvider malformed_manifests */
	public function test_malformed_signature_or_key_is_bad_manifest( array $shape ): void {
		$doc  = json_decode( $this->manifest( $this->payload() ), true );
		$keys = $this->keys;
		if ( 127 === ( $shape['signature'] ?? null ) ) {
			$doc['signature'] = substr( $doc['signature'], 0, 127 );
		} elseif ( 'upper' === ( $shape['signature'] ?? null ) ) {
			$doc['signature'] = strtoupper( $doc['signature'] );
		} elseif ( isset( $shape['key_id'] ) ) {
			$doc['key_id'] = $shape['key_id'];
		} else {
			$keys['k1'] = substr( $keys['k1'], 0, 63 );
		}
		$this->assert_refused( 'bad_manifest', Manifest::verify( (string) wp_json_encode( $doc ), $keys ) );
	}

	public function test_sign_release_refuses_a_key_that_does_not_match_its_key_id(): void {
		$dir = get_temp_dir() . 'aiwm-sign-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		file_put_contents( "$dir/x.zip", 'zip' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( "$dir/changes.txt", 'Fixes.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$secret = bin2hex( $this->secret['k1'] );
		$cmd    = sprintf(
			'AIWM_SIGNING_KEY=%s php %s --key-id k1 %s 1.2.0 %s 2>&1',
			escapeshellarg( $secret ),
			escapeshellarg( dirname( __DIR__, 2 ) . '/bin/sign-release.php' ),
			escapeshellarg( "$dir/x.zip" ),
			escapeshellarg( "$dir/changes.txt" )
		);
		exec( $cmd, $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$printed = implode( "\n", $out );

		$this->assertNotSame( 0, $code );
		$this->assertStringContainsString( 'does not match', $printed );
		$this->assertStringNotContainsString( $secret, $printed );
		$this->assertStringNotContainsString( '"signature"', $printed );
		$this->assertArrayHasKey( 'k1', Checker::PUBLIC_KEYS );
	}

	public function test_sign_release_refuses_a_slug_that_is_not_a_plugin_folder_before_reading_the_key(): void {
		$cmd = sprintf( 'AIWM_SIGNING_KEY=not-a-key php %s --key-id k1 --slug %s x.zip 1.2.0 c.txt 2>&1', escapeshellarg( dirname( __DIR__, 2 ) . '/bin/sign-release.php' ), escapeshellarg( '../evil' ) );
		exec( $cmd, $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertNotSame( 0, $code );
		$this->assertStringContainsString( 'the slug must be', implode( "\n", $out ) );
	}

	public function test_all_zero_signature_or_key_is_bad_signature_not_an_exception(): void {
		// Native sodium returns false here; sodium_compat throws SodiumException, which verify() catches.
		$doc              = json_decode( $this->manifest( $this->payload() ), true );
		$doc['signature'] = str_repeat( '0', 128 );
		$this->assert_refused( 'bad_signature', Manifest::verify( (string) wp_json_encode( $doc ), $this->keys ) );
		$this->assert_refused( 'bad_signature', Manifest::verify( $this->manifest( $this->payload() ), array( 'k1' => str_repeat( '0', 64 ) ) ) );
	}

	public function test_the_shipped_public_keys_are_two_distinct_real_keys(): void {
		$this->assertSame( array( 'k1', 'k2' ), array_keys( Checker::PUBLIC_KEYS ) );
		foreach ( Checker::PUBLIC_KEYS as $key ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/D', $key );
			$this->assertNotSame( 1, preg_match( '/^(.)\\1{63}$/D', $key ), 'not a placeholder' );
		}
		$this->assertNotSame( Checker::PUBLIC_KEYS['k1'], Checker::PUBLIC_KEYS['k2'] );
	}
}
