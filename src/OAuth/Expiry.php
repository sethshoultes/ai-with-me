<?php
/**
 * When a connection stops working (#228): when its newest live refresh token expires, 30 days after the app last
 * refreshed. Your AI apps says so from 7 days before; the daily job emails its person at 7 days, 1 day and once stopped.
 * The job runs before Tokens::purge_expired() and keeps each live grant's end and last stage emailed, so a stopped one
 * still says when; Tokens::revoke_dead() leaves it listed for Tokens::REVOKED_KEEP. A refresh starts the stages over.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Admin\Menu;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Expiry {

	/** By grant id: e, its end as unix time, and s, the last stage emailed (7, 1, or 0 for stopped) or null. */
	public const OPTION = Plugin::PREFIX . 'expiry';

	/** The Settings switch for the emails, on unless '0'. The notices on Your AI apps show either way. */
	public const EMAILS = Plugin::PREFIX . 'expiry_emails';

	public const WARN = 7 * DAY_IN_SECONDS;

	public static function emails_on(): bool {
		return '0' !== (string) get_option( self::EMAILS, '1' );
	}

	/** @return array<int,int> Each grant's end by id: its newest unused, unrevoked refresh token's expiry, else the one kept. */
	public static function ends(): array {
		global $wpdb;
		$ends = array_map( static fn( array $k ): int => (int) $k['e'], self::kept() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT grant_id, MAX(expires_at) AS e FROM %i WHERE kind = 'refresh' AND revoked = 0 AND used_at IS NULL GROUP BY grant_id", $wpdb->prefix . Plugin::PREFIX . 'tokens' ) );
		foreach ( $rows as $r ) {
			$ends[ (int) $r->grant_id ] = (int) strtotime( $r->e . ' UTC' );
		}
		return $ends;
	}

	/** Grants that stopped less than Tokens::REVOKED_KEEP ago, which Tokens::revoke_dead() leaves listed. */
	public static function stopped(): array {
		$now = time();
		return array_keys( array_filter( self::kept(), static fn( array $k ): bool => $k['e'] <= $now && $k['e'] > $now - Tokens::REVOKED_KEEP ) );
	}

	/** On the daily job, first: each live grant's end kept, each stage emailed once. A disconnected grant is not read. */
	public static function daily(): void {
		global $wpdb;
		$now  = time();
		$ends = self::ends();
		$kept = self::kept();
		$next = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grants = $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id, client_name, outside FROM %i WHERE revoked_at IS NULL', $wpdb->prefix . Plugin::PREFIX . 'grants' ) );
		if ( '' !== $wpdb->last_error ) {
			return; // A failed read is not "no grants": keep what is kept.
		}
		foreach ( array_filter( $grants, static fn( $g ): bool => isset( $ends[ (int) $g->id ] ) ) as $g ) {
			$e     = $ends[ (int) $g->id ];
			$s     = ( $kept[ (int) $g->id ]['e'] ?? null ) === $e ? ( $kept[ (int) $g->id ]['s'] ?? null ) : null;
			$stage = $e <= $now ? 0 : ( $e - $now <= DAY_IN_SECONDS ? 1 : ( $e - $now <= self::WARN ? 7 : null ) );
			if ( null !== $stage && ( null === $s || $stage < $s ) && self::emails_on() && self::email( $g, $e, $stage ) ) {
				$s = $stage;
			}
			$next[ (int) $g->id ] = compact( 'e', 's' );
		}
		update_option( self::OPTION, $next, false );
	}

	/** The line under "Last used" on a connection of Your AI apps, escaped; '' more than WARN before its end. */
	public static function line( array $c ): string {
		$e = $c['ends'] ?? null;
		if ( null === $e || $e - time() > self::WARN ) {
			return '';
		}
		/* translators: 1: a day, 2: an AI app's name. */
		$text = $e <= time() ? __( 'Stopped working on %1$s. Reconnect to use %2$s again.', 'ai-with-me' ) : __( 'Stops working on %1$s unless %2$s is used before then.', 'ai-with-me' );
		return '<p class="aiwm-expiry">' . esc_html( sprintf( $text, self::day( $e ), $c['app'] ) ) . '</p>';
	}

	/** Emails the person the grant acts as, in plain text, with the Reconnect URL. True when wp_mail() took it. */
	private static function email( object $g, int $e, int $stage ): bool {
		$user = get_userdata( (int) $g->user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}
		$app  = (string) $g->client_name;
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$url  = Menu::pill_url( Menu::pill_of( $app, (bool) $g->outside ) );
		/* translators: 1: the site's name, 2: an AI app's name, 3: a day. */
		$subject = sprintf( 0 === $stage ? __( '[%1$s] %2$s stopped working on %3$s', 'ai-with-me' ) : __( '[%1$s] %2$s stops working on %3$s', 'ai-with-me' ), $site, $app, self::day( $e ) );
		/* translators: 1: an AI app's name, 2: the site's name, 3: a day, 4: the Reconnect address. */
		$body = sprintf( 0 === $stage ? __( "%1\$s's connection to %2\$s stopped working on %3\$s, because %1\$s wasn't used for 30 days.\n\nReconnect to use %1\$s again. Sign in as usual, then press Reconnect:\n%4\$s", 'ai-with-me' ) : __( "%1\$s's connection to %2\$s stops working on %3\$s unless %1\$s is used before then.\n\nUse AI With Me in %1\$s before then to keep it, or reconnect it here. Sign in as usual, then press Reconnect:\n%4\$s", 'ai-with-me' ), $app, $site, self::day( $e ), $url );
		return wp_mail( $user->user_email, $subject, $body . "\n\n" . __( 'An administrator can turn these emails off under AI With Me, Settings.', 'ai-with-me' ) );
	}

	/** A unix time's day, in the site's date format and time zone. */
	private static function day( int $t ): string {
		return (string) wp_date( (string) get_option( 'date_format' ), $t );
	}

	/** @return array<int,array{e: int, s: ?int}> */
	private static function kept(): array {
		$kept = get_option( self::OPTION, array() );
		return is_array( $kept ) ? array_filter( $kept, static fn( $k ): bool => is_array( $k ) && isset( $k['e'] ) ) : array();
	}
}
