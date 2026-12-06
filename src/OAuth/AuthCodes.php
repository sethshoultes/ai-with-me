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
	 * @param string           $role      The role ceiling the person chose; the grant stores it.
	 * @param string[]|null    $levels    The memory levels the person ticked (#113); the grant stores them. Null, for a
	 *                                    caller that asks none, is what connections had (Levels::BACKFILL). An empty list
	 *                                    or an unknown level issues no code: a wider default is never stored silently.
	 */
	public static function issue( string $client_id, string $redirect_uri, string $challenge, string $scope, string $resource_url, int $user_id, array $abilities, string $role, ?array $levels = null ): ?string {
		$levels = null === $levels ? Levels::BACKFILL : Levels::clean( $levels );
		if ( null === $levels ) {
			return null;
		}
		$code   = bin2hex( random_bytes( 32 ) );
		$stored = OneTime::put(
			self::KIND,
			$code,
			array(
				'client_id'     => $client_id,
				'redirect_uri'  => $redirect_uri,
				'challenge'     => $challenge,
				'scope'         => $scope,
				'resource'      => $resource_url,
				'user_id'       => $user_id,
				'abilities'     => $abilities,
				'role'          => $role,
				'memory_levels' => $levels,
				'issued_at'     => microtime( true ),
			),
			self::TTL
		);
		return $stored ? $code : null;
	}

	/**
	 * Redeems a code. The code becomes its tombstone before anything is checked, so a failed attempt uses it up too; a
	 * database fault is a server_error. A null $resource_url (none in the token request) means
	 * Metadata::resource_url(), as at authorize; either way it must name the resource the code was issued for, with or
	 * without a trailing slash. Every mismatch is invalid_grant: the code was not issued for this request. So is a code
	 * issued at or before its user's last password change (Tokens::revoked_since()), whose user no longer exists, or
	 * that carries no known role ceiling (one issued before ceilings existed). A code redeemed again revokes the grant
	 * it produced (RFC 6749 4.1.2), and a revoke that fails is a server_error.
	 *
	 * memory_levels is the code's list; a code issued before levels existed carries none and gets what every connection
	 * made before levels got (Levels::BACKFILL), and a garbled one gets Public only.
	 *
	 * @return array{user_id: int, scope: string, abilities: array<int,array>, role: string, memory_levels: string[], issued_at: float}|WP_Error
	 */
	public static function redeem( string $code, string $client_id, string $redirect_uri, string $verifier, ?string $resource_url ): array|WP_Error {
		// The code becomes its tombstone in one step, so a replay at any moment after this finds one.
		$c = OneTime::take_into( self::KIND, $code, self::SPENT, array( 'grant_id' => 0 ), 2 * self::TTL );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		if ( null === $c ) {
			$revoked = self::revoke_spent( $code );
			if ( is_wp_error( $revoked ) ) {
				return $revoked;
			}
		}
		if (
			null === $c
			|| ! hash_equals( (string) ( $c['client_id'] ?? '' ), $client_id )
			|| ! hash_equals( (string) ( $c['redirect_uri'] ?? '' ), $redirect_uri )
			|| 1 !== preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier )
			|| ! hash_equals( (string) ( $c['challenge'] ?? '' ), self::s256( $verifier ) )
			|| ! hash_equals( untrailingslashit( (string) ( $c['resource'] ?? '' ) ), untrailingslashit( $resource_url ?? Metadata::resource_url() ) )
			|| ! Ceiling::is_role( $c['role'] ?? null ) // A code issued before ceilings existed carries none: no grant.
			|| ! get_userdata( (int) ( $c['user_id'] ?? 0 ) )
			|| Tokens::revoked_since( (int) ( $c['user_id'] ?? 0 ), (float) ( $c['issued_at'] ?? 0 ) )
		) {
			return self::invalid();
		}
		return array(
			'user_id'       => (int) $c['user_id'],
			'scope'         => (string) $c['scope'],
			'abilities'     => is_array( $c['abilities'] ?? null ) ? $c['abilities'] : array(),
			'role'          => $c['role'],
			'memory_levels' => array_key_exists( 'memory_levels', $c ) ? ( Levels::clean( $c['memory_levels'], Levels::ALL ) ?? Levels::DEFAULT ) : Levels::BACKFILL,
			'issued_at'     => (float) ( $c['issued_at'] ?? 0 ),
		);
	}

	/**
	 * Names $grant_id on the code's tombstone, so a later replay revokes it. When a replay has already taken the
	 * tombstone, the grant is revoked here and the exchange is refused. When the tombstone could not be written, or
	 * the revoke fails, the grant is still revoked and the answer is a server_error.
	 *
	 * @return true|WP_Error
	 */
	public static function spent( string $code, int $grant_id ): bool|WP_Error {
		$named = OneTime::replace( self::SPENT, $code, array( 'grant_id' => $grant_id ) );
		if ( true === $named ) {
			return true;
		}
		if ( ! Tokens::revoke_grant( $grant_id ) ) {
			return Tokens::revoke_failed();
		}
		return is_wp_error( $named ) ? $named : self::invalid();
	}

	/**
	 * Revokes the grant a redeemed code's tombstone names, and only then deletes the tombstone, so a revoke that fails
	 * leaves it for the next replay. A tombstone renamed by spent() in between is read again once.
	 */
	private static function revoke_spent( string $code ): bool|WP_Error {
		for ( $try = 0; $try < 2; $try++ ) {
			$spent = OneTime::read( self::SPENT, $code );
			if ( ! is_array( $spent ) ) {
				return $spent ?? true;
			}
			if ( ! Tokens::revoke_grant( (int) ( $spent['grant_id'] ?? 0 ) ) ) {
				return Tokens::revoke_failed();
			}
			$dropped = OneTime::drop( self::SPENT, $code, $spent );
			if ( false !== $dropped ) {
				return $dropped;
			}
		}
		return true;
	}

	/** What every refused code answers. */
	public static function invalid(): WP_Error {
		return new WP_Error( 'invalid_grant', __( 'The authorization code is invalid, expired or already used.', 'ai-with-me' ), array( 'status' => 400 ) );
	}

	/** base64url(sha256($verifier)) without padding (RFC 7636 S256). */
	private static function s256( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}
}
