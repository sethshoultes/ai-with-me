<?php
/**
 * Grants and bearer tokens: issue, validate, rotate with a grace window and reuse detection, revoke, purge.
 *
 * Tokens are stored only as their sha256. Every row a pair writes carries parent_id = the refresh row it was redeemed
 * from (null for a code exchange), which is what the retry and reuse checks walk.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Features;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	public const ACCESS_TTL    = HOUR_IN_SECONDS;
	public const REFRESH_TTL   = 30 * DAY_IN_SECONDS;
	public const REFRESH_GRACE = 30;

	/** How long a revoked grant is kept, for the connections screen, before the daily job deletes it. */
	public const REVOKED_KEEP = 30 * DAY_IN_SECONDS;

	/** Seconds between last_used stamps on a grant, so a busy token does not write on every request. */
	private const STAMP_EVERY = MINUTE_IN_SECONDS;

	/**
	 * Creates a grant. Returns its id, or 0 for a user id below 1, an unknown client or a failed insert.
	 *
	 * @param array<int,array> $abilities The approval entries the code carries (Features::approvals()), stored as they are.
	 */
	public static function create_grant( string $client_id, int $user_id, array $abilities ): int {
		$client = $user_id >= 1 ? Clients::find( $client_id ) : null;
		if ( null === $client ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			self::grants(),
			array(
				'client_id'   => $client['client_id'],
				'user_id'     => $user_id,
				'client_name' => $client['client_name'],
				'abilities'   => (string) wp_json_encode( $abilities ),
				'created_at'  => self::now(),
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Issues an access and refresh token in one INSERT, so no request sees an access child without its refresh sibling.
	 *
	 * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, scope: string}|WP_Error
	 */
	public static function issue_pair( int $grant_id, ?int $parent_id ): array|WP_Error {
		global $wpdb;
		$access  = self::mint();
		$refresh = self::mint();
		$time    = time();
		$parent  = (int) $parent_id; // Ids start at 1, so 0 stands for none and NULLIF stores it as NULL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (grant_id, kind, token_hash, parent_id, expires_at) VALUES (%d, 'access', %s, NULLIF(%d, 0), %s), (%d, 'refresh', %s, NULLIF(%d, 0), %s)",
				self::tokens(),
				$grant_id,
				hash( 'sha256', $access ),
				$parent,
				gmdate( 'Y-m-d H:i:s', $time + self::ACCESS_TTL ),
				$grant_id,
				hash( 'sha256', $refresh ),
				$parent,
				gmdate( 'Y-m-d H:i:s', $time + self::REFRESH_TTL )
			)
		);
		if ( 2 !== $ok ) {
			return self::server_error();
		}
		return array(
			'access_token'  => $access,
			'refresh_token' => $refresh,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'scope'         => implode( ' ', Metadata::SCOPES ),
		);
	}

	/**
	 * The grant behind a live access token, or null for an unknown, expired or revoked token, a refresh token or a
	 * revoked grant. abilities is the names served now from the stored approvals (Features::served_names()). With
	 * $stamp, stamps the grant's last_used at most once a minute; without it, writes nothing.
	 *
	 * @return object{grant_id: int, user_id: int, client_id: string, abilities: string[]}|null
	 */
	public static function validate_access( string $token, bool $stamp = true ): ?object {
		global $wpdb;
		$now = self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT g.id, g.user_id, g.client_id, g.abilities FROM %i t JOIN %i g ON g.id = t.grant_id WHERE t.token_hash = %s AND t.kind = 'access' AND t.revoked = 0 AND t.expires_at > %s AND g.revoked_at IS NULL",
				self::tokens(),
				self::grants(),
				hash( 'sha256', $token ),
				$now
			)
		);
		if ( null === $row ) {
			return null;
		}
		if ( $stamp ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_used = %s WHERE id = %d AND (last_used IS NULL OR last_used < %s)', self::grants(), $now, $row->id, gmdate( 'Y-m-d H:i:s', time() - self::STAMP_EVERY ) ) );
		}
		$abilities = json_decode( (string) $row->abilities, true );
		return (object) array(
			'grant_id'  => (int) $row->id,
			'user_id'   => (int) $row->user_id,
			'client_id' => (string) $row->client_id,
			'abilities' => is_array( $abilities ) ? Features::served_names( $abilities ) : array(),
		);
	}

	/**
	 * Redeems a refresh token for a new pair. The token is claimed with one atomic UPDATE; a token used again inside
	 * REFRESH_GRACE may be a retry of a response that was lost, anything else is reuse and revokes the grant.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function refresh( string $refresh, string $client_id ): array|WP_Error {
		global $wpdb;
		$hash = hash( 'sha256', $refresh );
		$row  = self::refresh_row( $hash );
		// Another client's token, or not a refresh token: refused, and neither used up nor fatal to its grant.
		if ( null === $row || 'refresh' !== $row->kind || ! hash_equals( (string) $row->client_id, $client_id ) ) {
			return self::invalid_grant();
		}

		$time = time();
		$now  = gmdate( 'Y-m-d H:i:s', $time );
		// 1. The claim. Only one request can move used_at off NULL, and never on a revoked grant.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i t JOIN %i g ON g.id = t.grant_id SET t.used_at = %s WHERE t.token_hash = %s AND t.kind = 'refresh' AND t.used_at IS NULL AND t.revoked = 0 AND t.expires_at > %s AND g.revoked_at IS NULL",
				self::tokens(),
				self::grants(),
				$now,
				$hash,
				$now
			)
		);
		if ( 1 === $claimed ) {
			// Revoked before the insert, so the new pair's own access token is never caught by it.
			self::revoke_children( (int) $row->id, 'access' );
			return self::issue_or_release( (int) $row->grant_id, (int) $row->id );
		}

		// 2. A retry: the row was used moments ago, is not revoked, and its grant is live.
		$row = self::refresh_row( $hash );
		if (
			null !== $row
			&& '0' === (string) $row->revoked
			&& null === $row->revoked_at
			&& null !== $row->used_at
			&& strtotime( $row->used_at . ' UTC' ) >= $time - self::REFRESH_GRACE
		) {
			// The refresh token issued from this row has been used: the client moved on, so this is reuse.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$moved_on = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE parent_id = %d AND kind = 'refresh' AND used_at IS NOT NULL", self::tokens(), $row->id ) );
			if ( 0 === $moved_on ) {
				// Gated on the refresh child alone: only the request that revokes it issues, so one refresh stays live.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$won = $wpdb->query( $wpdb->prepare( "UPDATE %i SET revoked = 1 WHERE parent_id = %d AND kind = 'refresh' AND revoked = 0 AND used_at IS NULL", self::tokens(), $row->id ) );
				if ( 1 > (int) $won ) {
					return self::invalid_grant();
				}
				self::revoke_children( (int) $row->id, 'access' );
				return self::issue_or_release( (int) $row->grant_id, (int) $row->id );
			}
		}

		// 3. Reuse, expiry, or a revoked token or grant.
		if ( null !== $row ) {
			self::revoke_grant( (int) $row->grant_id );
		}
		return self::invalid_grant();
	}

	/**
	 * Issues the pair for a claimed refresh row. When the insert fails the claim is released, so the client's retry
	 * of the same token is a fresh claim rather than reuse.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private static function issue_or_release( int $grant_id, int $row_id ): array|WP_Error {
		$pair = self::issue_pair( $grant_id, $row_id );
		if ( is_wp_error( $pair ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = NULL WHERE id = %d', self::tokens(), $row_id ) );
		}
		return $pair;
	}

	/** RFC 7009. An access token is revoked alone; a refresh token revokes its grant. Another client's token is left. */
	public static function revoke_token( string $token, string $client_id ): void {
		global $wpdb;
		$row = self::refresh_row( hash( 'sha256', $token ) );
		if ( null === $row || ! hash_equals( (string) $row->client_id, $client_id ) ) {
			return;
		}
		if ( 'refresh' === $row->kind ) {
			self::revoke_grant( (int) $row->grant_id );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = 1 WHERE id = %d', self::tokens(), $row->id ) );
	}

	/** Marks the grant revoked first, so its tokens stop validating before they are revoked one by one. */
	public static function revoke_grant( int $grant_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE id = %d AND revoked_at IS NULL', self::grants(), self::now(), $grant_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = 1 WHERE grant_id = %d AND revoked = 0', self::tokens(), $grant_id ) );
	}

	/** On deleted_user. Revokes every live grant of the user; returns how many. */
	public static function revoke_user( int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL', self::grants(), self::now(), $user_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i t JOIN %i g ON g.id = t.grant_id SET t.revoked = 1 WHERE g.user_id = %d AND t.revoked = 0', self::tokens(), self::grants(), $user_id ) );
		return $n;
	}

	/** Deletes tokens past their expiry. Returns how many. */
	public static function purge_expired(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at <= %s', self::tokens(), self::now() ) );
	}

	/** Deletes grants revoked more than REVOKED_KEEP ago, with their tokens. Returns how many grants. */
	public static function purge_revoked(): int {
		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', time() - self::REVOKED_KEEP );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE t FROM %i t JOIN %i g ON g.id = t.grant_id WHERE g.revoked_at < %s', self::tokens(), self::grants(), $before ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE revoked_at < %s', self::grants(), $before ) );
	}

	/** A token row with its grant's client and revocation, by hash. */
	private static function refresh_row( string $hash ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( 'SELECT t.id, t.grant_id, t.kind, t.used_at, t.revoked, g.client_id, g.revoked_at FROM %i t JOIN %i g ON g.id = t.grant_id WHERE t.token_hash = %s', self::tokens(), self::grants(), $hash ) );
	}

	private static function revoke_children( int $parent_id, string $kind ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = 1 WHERE parent_id = %d AND kind = %s AND revoked = 0', self::tokens(), $parent_id, $kind ) );
	}

	/** 43 URL-safe characters from 32 random bytes. */
	private static function mint(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function invalid_grant(): WP_Error {
		return new WP_Error( 'invalid_grant', __( 'The refresh token is invalid, expired, revoked or already used.', 'ai-with-me' ), array( 'status' => 400 ) );
	}

	private static function server_error(): WP_Error {
		return new WP_Error( 'server_error', __( 'The tokens could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
	}

	private static function grants(): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . 'grants';
	}

	private static function tokens(): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . 'tokens';
	}
}
