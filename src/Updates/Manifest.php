<?php
/**
 * The signed update manifest. Absent from the wordpress.org build.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Updates;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Manifest {

	public const SLUG = 'ai-with-me';
	public const HOST = 'ai-with-me.com';

	/**
	 * Verifies a manifest: an Ed25519 signature, by a configured key, over the payload bytes, which bind the
	 * slug, version, package and zip hash. Every format is checked before sodium is called, so it never throws.
	 * There is no expiry: replays are stopped by Checker::latest()'s version checks.
	 *
	 * @param string               $json        The manifest document.
	 * @param array<string,string> $public_keys Key id to public key, 64 lowercase hex.
	 * @return array<string,mixed>|WP_Error The payload.
	 */
	public static function verify( string $json, array $public_keys ): array|WP_Error {
		$doc = json_decode( $json, true );
		if ( ! is_array( $doc ) || ! is_string( $doc['payload'] ?? null ) || ! is_string( $doc['key_id'] ?? null )
			|| ! is_string( $doc['signature'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{128}$/D', $doc['signature'] ) ) {
			return self::refused( 'bad_manifest' );
		}
		foreach ( $public_keys as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
				return self::refused( 'bad_manifest' );
			}
		}
		$bytes = base64_decode( $doc['payload'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- the manifest's own encoding.
		if ( false === $bytes ) {
			return self::refused( 'bad_manifest' );
		}
		if ( ! isset( $public_keys[ $doc['key_id'] ] ) ) {
			return self::refused( 'unknown_key' );
		}
		try {
			$signed = sodium_crypto_sign_verify_detached( (string) hex2bin( $doc['signature'] ), $bytes, (string) hex2bin( $public_keys[ $doc['key_id'] ] ) );
		} catch ( \SodiumException $e ) {
			// sodium_compat, on a host without ext-sodium, throws where the extension returns false (an all-zero
			// key or signature, or S >= L): uncaught, that would end every plugin's update check.
			$signed = false;
		}
		if ( ! $signed ) {
			return self::refused( 'bad_signature' );
		}

		$payload = json_decode( $bytes, true );
		if ( ! is_array( $payload ) ) {
			return self::refused( 'bad_manifest' );
		}
		foreach ( array( 'slug', 'version', 'package', 'sha256' ) as $field ) {
			if ( ! is_string( $payload[ $field ] ?? null ) ) {
				return self::refused( 'bad_manifest' );
			}
		}
		if ( self::SLUG !== $payload['slug'] ) {
			return self::refused( 'wrong_slug' );
		}
		if ( ! self::is_our_package( $payload['package'] ) ) {
			return self::refused( 'bad_package' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $payload['sha256'] ) ) {
			return self::refused( 'bad_hash' );
		}
		return $payload;
	}

	/** An https URL on ai-with-me.com under /updates/, with no credentials, other port or dot segments. */
	private static function is_our_package( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& 'https' === ( $parts['scheme'] ?? null )
			&& self::HOST === ( $parts['host'] ?? null )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] )
			&& str_starts_with( (string) ( $parts['path'] ?? '' ), '/updates/' )
			&& ! str_contains( (string) $parts['path'], '/..' )
			&& ! str_contains( (string) $parts['path'], '/./' );
	}

	private static function refused( string $code ): WP_Error {
		return new WP_Error( $code, __( 'The update manifest was refused.', 'ai-with-me' ) );
	}
}
