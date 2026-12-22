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

use AIWithMe\Abilities\Settings;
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

	/** User meta: when the user's connections were last revoked for a password change, as unix time with microseconds. */
	public const REVOKED_META = Plugin::PREFIX . 'revoked_at';

	/** How old a grant must be before having no live token makes it dead: its first pair may still be on its way. */
	private const DEAD_AFTER = HOUR_IN_SECONDS;

	/** @var array<string,true> Password changes already handled in this request, by user id and replaced hash. */
	private static array $password_changes = array();

	/** Seconds between last_used stamps on a grant, so a busy token does not write on every request. */
	private const STAMP_EVERY = MINUTE_IN_SECONDS;

	/**
	 * Creates a grant. Returns its id, or 0 for a user id below 1, an unknown client, a ceiling that is unknown or above
	 * the person's own (consent refuses one already; checked again here as defence in depth), or a failed insert.
	 *
	 * @param array<int,array> $abilities The approval entries the code carries (Features::approvals()), stored as they are.
	 * @param string           $role      The role ceiling the person chose (Ceiling::ROLES).
	 * @param string[]|null    $levels    The memory levels the code carries (#113). Null, for a caller that asks none, is
	 *                                    what connections had (Levels::BACKFILL); an empty list or an unknown level makes
	 *                                    no grant, so a wider default is never stored silently.
	 */
	public static function create_grant( string $client_id, int $user_id, array $abilities, string $role, ?array $levels = null ): int {
		$levels = null === $levels ? Levels::BACKFILL : Levels::clean( $levels );
		$client = null !== $levels && $user_id >= 1 && Ceiling::allows( $user_id, $role ) ? Clients::find( $client_id ) : null;
		if ( null === $client ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			self::grants(),
			array(
				'client_id'     => $client['client_id'],
				'user_id'       => $user_id,
				'client_name'   => $client['client_name'],
				'abilities'     => (string) wp_json_encode( $abilities ),
				'role'          => $role,
				'memory_levels' => (string) wp_json_encode( $levels ),
				// The publish gate starts closed, whatever May do says: publishing is its own switch, which only the app's
				// person opens with Let it publish under Your AI apps, as the Allow screen and Your AI apps both say (#288).
				'publish_on'    => null,
				'created_at'    => self::now(),
				// Read once and stored, so a grant never turns inside later; an add-on that makes outside users (agent
				// sign-in) returns true, and an outside grant can never get settings_on (#97).
				'outside'       => (int) (bool) apply_filters( 'aiwm_grant_outside', false, $user_id, $client['client_id'] ),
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
	 * revoked grant, or one whose ceiling is not a known one. abilities is the names served now from the stored
	 * approvals (Features::served_names()). With $stamp, stamps the grant's last_used at most once a minute; without
	 * it, writes nothing.
	 *
	 * memory_levels is the grant's memory levels (#113): none unless it approved a tool of a Levels::FEATURES feature, and Public only for a
	 * missing or garbled list (Levels::decode()).
	 *
	 * @return object{grant_id: int, user_id: int, client_id: string, client_name: string, role: string, abilities: string[], memory_levels: string[]}|null
	 */
	public static function validate_access( string $token, bool $stamp = true ): ?object {
		global $wpdb;
		$now = self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT g.id, g.user_id, g.client_id, g.client_name, g.abilities, g.publish_on, g.role, g.memory_levels, g.settings_on, g.outside FROM %i t JOIN %i g ON g.id = t.grant_id WHERE t.token_hash = %s AND t.kind = 'access' AND t.revoked = 0 AND t.expires_at > %s AND g.revoked_at IS NULL",
				self::tokens(),
				self::grants(),
				hash( 'sha256', $token ),
				$now
			)
		);
		if ( null === $row || ! Ceiling::is_role( $row->role ) ) {
			return null;
		}
		if ( $stamp ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_used = %s WHERE id = %d AND (last_used IS NULL OR last_used < %s)', self::grants(), $now, $row->id, gmdate( 'Y-m-d H:i:s', time() - self::STAMP_EVERY ) ) );
		}
		$abilities = json_decode( (string) $row->abilities, true );
		return (object) array(
			'grant_id'      => (int) $row->id,
			'user_id'       => (int) $row->user_id,
			'client_id'     => (string) $row->client_id,
			'client_name'   => (string) $row->client_name,
			'role'          => (string) $row->role,
			// A ceiling that may publish lists the publish tools, switch on or off, since an app keeps its list for the
			// session (#352); Publish::grant() checks the switch at call time. The settings tools need their own gate, an administrator role and a person who still manages the site (#177).
			'abilities'     => Features::for_grant( is_array( $abilities ) ? Features::served_names( $abilities ) : array(), Ceiling::can_publish( $row->role ), Settings::served( $row->settings_on, (string) $row->role, (int) $row->user_id, (bool) $row->outside ) ),
			'memory_levels' => Levels::holds_levels( $abilities ) ? array_values( array_intersect( Levels::decode( $row->memory_levels ), Levels::offered( $abilities ) ) ) : array(),
		);
	}

	/**
	 * Redeems a refresh token for a new pair. The token is claimed with one atomic UPDATE; a token used again inside
	 * REFRESH_GRACE may be a retry of a response that was lost, anything else is reuse and revokes the grant.
	 */
	public static function refresh( string $refresh, string $client_id ): array|WP_Error {
		global $wpdb;
		$hash = hash( 'sha256', $refresh );
		$row  = self::refresh_row( $hash );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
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
		if ( false === $claimed ) {
			return self::server_error(); // A fault (a deadlock, say), not a used token: nothing is revoked.
		}
		if ( 1 === $claimed ) {
			return self::issue_or_release( (int) $row->grant_id, (int) $row->id );
		}

		// 2. A retry: the row was used moments ago, is not revoked, and its grant is live.
		$row = self::refresh_row( $hash );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if (
			null !== $row
			&& '0' === (string) $row->revoked
			&& null === $row->revoked_at
			&& null !== $row->used_at
			&& strtotime( $row->used_at . ' UTC' ) >= $time - self::REFRESH_GRACE
		) {
			// The refresh token issued from this row has been used: the client moved on, so this is reuse.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$moved_on = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE parent_id = %d AND kind = 'refresh' AND used_at IS NOT NULL", self::tokens(), $row->id ) );
			if ( null === $moved_on ) {
				return self::server_error(); // COUNT always answers, so null is a failed read, not zero.
			}
			if ( '0' === (string) $moved_on ) {
				// Gated on the refresh child alone: only the request that revokes it issues, so one refresh stays live.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$won = $wpdb->query( $wpdb->prepare( "UPDATE %i SET revoked = 1 WHERE parent_id = %d AND kind = 'refresh' AND revoked = 0 AND used_at IS NULL", self::tokens(), $row->id ) );
				if ( false === $won ) {
					return self::server_error();
				}
				if ( 1 > $won ) {
					return self::invalid_grant();
				}
				return self::issue_or_release( (int) $row->grant_id, (int) $row->id );
			}
		}

		// 3. Reuse, expiry, or a revoked token or grant.
		if ( null !== $row && ! self::revoke_grant( (int) $row->grant_id ) ) {
			return self::revoke_failed();
		}
		return self::invalid_grant();
	}

	/**
	 * Revokes the row's old access tokens and issues the pair for it. When either fails the claim is released, so the
	 * client's retry of the same token is a fresh claim rather than reuse.
	 */
	private static function issue_or_release( int $grant_id, int $row_id ): array|WP_Error {
		// The old access tokens are revoked before the insert, so the new pair's own access token is never caught.
		$pair = self::revoke_children( $row_id, 'access' ) ? self::issue_pair( $grant_id, $row_id ) : self::server_error();
		if ( is_wp_error( $pair ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = NULL WHERE id = %d', self::tokens(), $row_id ) );
		}
		return $pair;
	}

	/**
	 * RFC 7009. An access token is revoked alone; a refresh token revokes its grant. Another client's token is left.
	 *
	 * @return true|WP_Error A server_error when the token could not be read or revoked.
	 */
	public static function revoke_token( string $token, string $client_id ): bool|WP_Error {
		global $wpdb;
		$row = self::refresh_row( hash( 'sha256', $token ) );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row || ! hash_equals( (string) $row->client_id, $client_id ) ) {
			return true;
		}
		if ( 'refresh' === $row->kind ) {
			return self::revoke_grant( (int) $row->grant_id ) ? true : self::revoke_failed();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = 1 WHERE id = %d', self::tokens(), $row->id ) );
		return $ok ? true : self::revoke_failed();
	}

	/**
	 * Revokes the grant's tokens, then the grant. Both statements always run, so either one alone stops the tokens
	 * working (validation and the refresh claim also require a live grant). True only when both succeeded; on false
	 * the caller reports a server error, since the grant may still be live.
	 */
	public static function revoke_grant( int $grant_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$tokens = false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = 1 WHERE grant_id = %d AND revoked = 0', self::tokens(), $grant_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grant = false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE id = %d AND revoked_at IS NULL', self::grants(), self::now(), $grant_id ) );
		return $tokens && $grant;
	}

	/** What a caller returns when revoke_grant() fails. */
	public static function revoke_failed(): WP_Error {
		return new WP_Error( 'server_error', __( 'The connection could not be revoked.', 'ai-with-me' ), array( 'status' => 500 ) );
	}

	/**
	 * On deleted_user. Revokes the user's tokens, then their live grants, as revoke_grant() does; returns how many
	 * grants. A failed statement is an internal fault: logged as one fixed line and returned, never thrown, since the
	 * user is deleted either way.
	 */
	public static function revoke_user( int $user_id, bool $password_change = false ): int|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$tokens = $wpdb->query( $wpdb->prepare( 'UPDATE %i t JOIN %i g ON g.id = t.grant_id SET t.revoked = 1 WHERE g.user_id = %d AND t.revoked = 0', self::tokens(), self::grants(), $user_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL', self::grants(), self::now(), $user_id ) );
		if ( false === $tokens || false === $n ) {
			// Two fixed lines, so the log names the event and carries no user data.
			error_log( $password_change ? 'AI With Me: internal error: a user\'s connections could not all be revoked after a password change.' : 'AI With Me: internal error: a deleted user\'s connections could not all be revoked.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return self::revoke_failed();
		}
		return (int) $n;
	}

	/**
	 * On wp_set_password. Only wp_set_password() itself writes the new hash before firing it, so only there does the
	 * stored hash differ from $old_user_data's. wp_update_user() fires it before its write, which may still fail, so
	 * profile_update revokes for that path; wp_insert_user() fires it for a new user with the user as just created,
	 * which is no change. A login rehash (the old hash needed one and verifies the password) is skipped too. The same
	 * password set deliberately on an up-to-date hash still revokes.
	 *
	 * @param string        $password      The plaintext password set.
	 * @param int           $user_id       The user.
	 * @param \WP_User|false $old_user_data The user before it was set.
	 */
	public static function revoke_on_set_password( #[\SensitiveParameter] $password, $user_id, $old_user_data = false ): void {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( ! $old_user_data instanceof \WP_User ) {
			return;
		}
		$old = (string) $old_user_data->user_pass;
		// Read from the database: the object cache can still hold the old row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT user_pass FROM %i WHERE ID = %d', $wpdb->users, $user_id ) );
		// A null read (failed query or missing user) is not "unchanged": fall through and revoke.
		if ( is_string( $stored ) && hash_equals( $old, $stored ) ) {
			return;
		}
		if ( wp_check_password( (string) $password, $old, $user_id ) && wp_password_needs_rehash( $old, $user_id ) ) {
			return;
		}
		self::revoke_for_password_change( $user_id, $old );
	}

	/**
	 * On after_password_reset, which fires only for a real reset: always revokes, even to the same password, and also
	 * covers a wp_set_password() a plugin has replaced without the action.
	 *
	 * @param \WP_User $user The user, as loaded before the reset.
	 */
	public static function revoke_on_password_reset( \WP_User $user ): void {
		self::revoke_for_password_change( $user->ID, (string) $user->user_pass );
	}

	/**
	 * On profile_update, after wp_insert_user() has written the user (via wp_update_user() or directly): revokes when
	 * the stored hash changed, and always records a fresh time, so a code issued before the write cannot make a grant.
	 *
	 * @param int      $user_id       The user.
	 * @param \WP_User $old_user_data The user before the update.
	 */
	public static function revoke_on_profile_password_change( $user_id, $old_user_data ): void {
		$now = get_userdata( (int) $user_id );
		if ( $now && $old_user_data instanceof \WP_User && ! hash_equals( (string) $old_user_data->user_pass, (string) $now->user_pass ) ) {
			self::stamp_and_revoke( (int) $user_id );
		}
	}

	/** Revokes once per change: a reset fires both wp_set_password and after_password_reset for the same old hash. */
	private static function revoke_for_password_change( int $user_id, string $old_hash ): void {
		$key = $user_id . '|' . $old_hash;
		if ( isset( self::$password_changes[ $key ] ) ) {
			return;
		}
		self::$password_changes[ $key ] = true;
		self::stamp_and_revoke( $user_id );
	}

	/**
	 * Ends the user's connections as WordPress ends their sessions. The time is recorded first, so a code issued before
	 * it cannot make a new grant afterwards (revoked_since()). A fault is logged and never blocks the change.
	 */
	private static function stamp_and_revoke( int $user_id ): void {
		// The value always differs (microseconds), so false here is a failed write, not an unchanged value. Without the
		// time a code issued before the change stays redeemable for its TTL, so say so; the revoke still runs.
		if ( false === update_user_meta( $user_id, self::REVOKED_META, sprintf( '%.6F', microtime( true ) ) ) ) {
			error_log( 'AI With Me: internal error: the time of a password change could not be saved.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		self::revoke_user( $user_id, true );
	}

	/** Whether the user's connections were revoked at or after $issued_at (unix time), so what was issued then is void. */
	public static function revoked_since( int $user_id, float $issued_at ): bool {
		$revoked = get_user_meta( $user_id, self::REVOKED_META, true );
		return is_numeric( $revoked ) && (float) $revoked >= $issued_at;
	}

	/** Deletes tokens past their expiry. Returns how many. */
	public static function purge_expired(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at <= %s', self::tokens(), self::now() ) );
	}

	/**
	 * Revokes grants older than DEAD_AFTER that hold no live token: an unexpired, unrevoked access token, or a refresh
	 * token that is unused or was used inside REFRESH_GRACE (a rotation in flight). purge_revoked() deletes them later.
	 * One that stopped because its app went unused stays listed for REVOKED_KEEP, to say so (Expiry::stopped(), #228).
	 * Returns how many were revoked; one that fails stays live and is tried again on the next run.
	 */
	public static function revoke_dead(): int {
		global $wpdb;
		$time = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT g.id FROM %i g WHERE g.revoked_at IS NULL AND g.created_at < %s AND NOT EXISTS (SELECT 1 FROM %i t WHERE t.grant_id = g.id AND t.revoked = 0 AND t.expires_at > %s AND (t.kind = 'access' OR t.used_at IS NULL OR t.used_at >= %s))",
				self::grants(),
				gmdate( 'Y-m-d H:i:s', $time - self::DEAD_AFTER ),
				self::tokens(),
				gmdate( 'Y-m-d H:i:s', $time ),
				gmdate( 'Y-m-d H:i:s', $time - self::REFRESH_GRACE )
			)
		);
		$n   = 0;
		foreach ( array_diff( array_map( 'intval', $ids ), Expiry::stopped() ) as $id ) {
			$n += self::revoke_grant( (int) $id ) ? 1 : 0;
		}
		return $n;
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

	/**
	 * A token row with its grant's client and revocation, by hash; null when there is none; a server_error when the
	 * read failed, which get_row() would otherwise report as no row.
	 *
	 * @return \stdClass|WP_Error|null
	 */
	private static function refresh_row( string $hash ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT t.id, t.grant_id, t.kind, t.used_at, t.revoked, g.client_id, g.revoked_at FROM %i t JOIN %i g ON g.id = t.grant_id WHERE t.token_hash = %s', self::tokens(), self::grants(), $hash ) );
		// Read as OneTime::find() reads it; see the note there on last_error.
		if ( null === $row && '' !== $wpdb->last_error ) {
			return new WP_Error( 'server_error', __( 'The connection could not be read.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return $row;
	}

	/** False when the UPDATE failed. */
	private static function revoke_children( int $parent_id, string $kind ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = 1 WHERE parent_id = %d AND kind = %s AND revoked = 0', self::tokens(), $parent_id, $kind ) );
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
