<?php
/**
 * Signs a release manifest for ai-with-me.com, for core or one of our add-ons (--slug, default ai-with-me).
 *
 * Usage: php bin/sign-release.php --key-id k1|k2 [--slug <slug>] <zip> <version> <changelog-file>
 *
 * Reads the Ed25519 secret key (128 hex, the 64-byte secret) from AIWM_SIGNING_KEY, refuses a key whose
 * public half is not Checker::PUBLIC_KEYS[<key-id>], and prints the manifest JSON. It never prints the key.
 * Run it through 1Password: op run --account my.1password.com --env-file <refs> -- php bin/sign-release.php ...
 *
 * @package AIWithMe
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// Checker and Manifest load outside WordPress for their constants and the zip header reader only.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
require dirname( __DIR__ ) . '/src/Updates/Checker.php';

use AIWithMe\Updates\Checker;
use AIWithMe\Updates\Manifest;

/** Prints a reason on stderr and exits non-zero. */
function aiwm_sign_fail( string $reason ): never {
	fwrite( STDERR, "sign-release: $reason\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit( 1 );
}

$aiwm_args = array_slice( $argv, 1 );
$aiwm_slug = Manifest::SLUG;
if ( 7 === count( $aiwm_args ) && '--slug' === $aiwm_args[2] ) {
	$aiwm_slug = $aiwm_args[3];
	array_splice( $aiwm_args, 2, 2 );
}
if ( 5 !== count( $aiwm_args ) || '--key-id' !== $aiwm_args[0] ) {
	aiwm_sign_fail( 'usage: php bin/sign-release.php --key-id k1|k2 [--slug <slug>] <zip> <version> <changelog-file>' );
}
if ( 1 !== preg_match( '/^[a-z0-9-]+$/D', $aiwm_slug ) ) {
	aiwm_sign_fail( 'the slug must be lowercase letters, digits and hyphens' );
}
list( , $aiwm_key_id, $aiwm_zip, $aiwm_version, $aiwm_changelog ) = $aiwm_args;
if ( ! isset( Checker::PUBLIC_KEYS[ $aiwm_key_id ] ) ) {
	aiwm_sign_fail( 'the key id must be one of: ' . implode( ', ', array_keys( Checker::PUBLIC_KEYS ) ) );
}

$aiwm_hex = (string) getenv( 'AIWM_SIGNING_KEY' );
if ( 1 !== preg_match( '/^[0-9a-f]{128}$/D', $aiwm_hex ) ) {
	aiwm_sign_fail( 'AIWM_SIGNING_KEY must be the 64-byte Ed25519 secret key as 128 lowercase hex' );
}
$aiwm_secret = (string) hex2bin( $aiwm_hex );
$aiwm_hex    = '';
if ( ! hash_equals( Checker::PUBLIC_KEYS[ $aiwm_key_id ], bin2hex( sodium_crypto_sign_publickey_from_secretkey( $aiwm_secret ) ) ) ) {
	sodium_memzero( $aiwm_secret );
	aiwm_sign_fail( "the signing key does not match Checker::PUBLIC_KEYS['$aiwm_key_id']" );
}

if ( 1 !== preg_match( '/^\d+\.\d+\.\d+$/D', $aiwm_version ) ) {
	aiwm_sign_fail( 'the version must be x.y.z' );
}
$aiwm_main = $aiwm_slug . '/' . $aiwm_slug . '.php';
if ( Checker::zip_header( $aiwm_zip, $aiwm_main, 'Version' ) !== $aiwm_version ) {
	aiwm_sign_fail( "the zip's $aiwm_main Version header is not $aiwm_version" );
}
$aiwm_notes = file_get_contents( $aiwm_changelog ); // phpcs:ignore WordPress.WP.AlternativeFunctions
if ( false === $aiwm_notes ) {
	aiwm_sign_fail( 'the changelog file could not be read' );
}

$aiwm_payload   = (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions
	array(
		'slug'         => $aiwm_slug,
		'version'      => $aiwm_version,
		'package'      => 'https://' . Manifest::HOST . '/updates/' . $aiwm_slug . "-$aiwm_version.zip",
		'sha256'       => (string) hash_file( 'sha256', $aiwm_zip ),
		'requires'     => (string) Checker::zip_header( $aiwm_zip, $aiwm_main, 'Requires at least' ),
		'requires_php' => (string) Checker::zip_header( $aiwm_zip, $aiwm_main, 'Requires PHP' ),
		'tested'       => (string) Checker::zip_header( $aiwm_zip, $aiwm_slug . '/readme.txt', 'Tested up to' ),
		'released'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'changelog'    => trim( $aiwm_notes ),
	),
	JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);
$aiwm_signature = bin2hex( sodium_crypto_sign_detached( $aiwm_payload, $aiwm_secret ) );
sodium_memzero( $aiwm_secret );

echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions
	array(
		'payload'   => base64_encode( $aiwm_payload ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		'key_id'    => $aiwm_key_id,
		'signature' => $aiwm_signature,
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . "\n";
