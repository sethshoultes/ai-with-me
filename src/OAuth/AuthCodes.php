<?php
/**
 * Authorization codes: single use, 60 seconds, stored only as a hash, bound to client, redirect, user, PKCE challenge,
 * scope and resource.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class AuthCodes {

	public const TTL = 60;

	private const KIND = 'code';

	/**
	 * A redeemed code's tombstone, kept for twice the code's life. The code's own row becomes it as the code is taken,
	 * so a replay racing the first redemption always finds it; spent() then names the grant.
	 */
	private const SPENT = 'code_spent';

	/**
	 * Issues a code. Returns it, or null when it could not be stored; only its sha256 is stored.
	 *
	 * @param array<int,array> $abilities What the person approved at consent (Features::approvals()); Task 9's grant stores it.
	 */
	public static function issue( string $client_id, string $redirect_uri, string $challenge, string $scope, string $resource_url, int $user_id, array $abilities ): ?string {
		$code   = bin2hex( random_bytes( 32 ) );
		$stored = OneTime::put(
			self::KIND,
			$code,
			array(
				'client_id'    => $client_id,
				'redirect_uri' => $redirect_uri,
				'challenge'    => $challenge,
				'scope'        => $scope,
				'resource'     => $resource_url,
				'user_id'      => $user_id,
				'abilities'    => $abilities,
			),
			self::TTL
		);
		return $stored ? $code : null;
	}

	/**
	 * Redeems a code. The code becomes its tombstone before anything is checked, so a failed attempt uses it up too; a
	 * database fault is a server_error. A null $resource_url (none in the token request) means
	 * Metadata::resource_url(), as at authorize; either way it must name the resource the code was issued for, with or
	 * without a trailing slash. Every mismatch is invalid_grant: the code was not issued for this request. A code
	 * redeemed again revokes the grant it produced (RFC 6749 4.1.2).
	 *
	 * @return array{user_id: int, scope: string, abilities: array<int,array>}|WP_Error
	 */
	public static function redeem( string $code, string $client_id, string $redirect_uri, string $verifier, ?string $resource_url ): array|WP_Error {
		// The code becomes its tombstone in one step, so a replay at any moment after this finds one.
		$c = OneTime::take_into( self::KIND, $code, self::SPENT, array( 'grant_id' => 0 ), 2 * self::TTL );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		if ( null === $c ) {
			$spent = OneTime::take( self::SPENT, $code );
			if ( null !== $spent ) {
				Tokens::revoke_grant( (int) ( $spent['grant_id'] ?? 0 ) );
			}
		}
		if (
			null === $c
			|| ! hash_equals( (string) ( $c['client_id'] ?? '' ), $client_id )
			|| ! hash_equals( (string) ( $c['redirect_uri'] ?? '' ), $redirect_uri )
			|| 1 !== preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier )
			|| ! hash_equals( (string) ( $c['challenge'] ?? '' ), self::s256( $verifier ) )
			|| ! hash_equals( untrailingslashit( (string) ( $c['resource'] ?? '' ) ), untrailingslashit( $resource_url ?? Metadata::resource_url() ) )
		) {
			return self::invalid();
		}
		return array(
			'user_id'   => (int) $c['user_id'],
			'scope'     => (string) $c['scope'],
			'abilities' => is_array( $c['abilities'] ?? null ) ? $c['abilities'] : array(),
		);
	}

	/**
	 * Names $grant_id on the code's tombstone, so a later replay revokes it. When a replay has already taken the
	 * tombstone, the grant is revoked here and the exchange is refused.
	 *
	 * @return true|WP_Error
	 */
	public static function spent( string $code, int $grant_id ): bool|WP_Error {
		if ( OneTime::replace( self::SPENT, $code, array( 'grant_id' => $grant_id ) ) ) {
			return true;
		}
		Tokens::revoke_grant( $grant_id );
		return self::invalid();
	}

	private static function invalid(): WP_Error {
		return new WP_Error( 'invalid_grant', __( 'The authorization code is invalid, expired or already used.', 'ai-with-me' ), array( 'status' => 400 ) );
	}

	/** base64url(sha256($verifier)) without padding (RFC 7636 S256). */
	private static function s256( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}
}
