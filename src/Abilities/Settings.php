<?php
/**
 * The settings feature (#177): an app that acts as an administrator may switch AI With Me's own features off, when
 * its person turned that on for it. Every change is recorded with an undo on AI With Me.
 *
 * v1 is off-only, and the allowlist is a literal list of core's own four features: switching a feature on re-enables
 * it for every app that approved it, so on stays a person's act on the admin screen.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Menu;
use AIWithMe\Admin\Table;
use AIWithMe\Connection;
use AIWithMe\Features;
use AIWithMe\OAuth\RateLimit;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const GET_NAME    = 'ai-with-me/get-settings';
	public const UPDATE_NAME = 'ai-with-me/update-setting';

	/** What an app may change, by setting id, and the core feature each one switches: written out, never read from the registry. */
	public const ALLOWLIST = array(
		'feature:read'   => 'read',
		'feature:drafts' => 'drafts',
		'feature:images' => 'images',
		'feature:terms'  => 'terms',
	);

	/** Settings an app may name but never change, and why. */
	private const REFUSED = array(
		'feature:publish'  => 'publishing',
		'feature:settings' => 'itself',
	);

	/** How long a change stays on the screen with its undo. */
	private const KEEP = 30 * DAY_IN_SECONDS;

	/** Whether a grant is served the settings tools: its gate set, not outside (#97), an administrator role, its person still an administrator, the feature on. */
	public static function served( ?string $settings_on, string $role, int $user_id, bool $outside ): bool {
		return null !== $settings_on && ! $outside && 'administrator' === $role && user_can( $user_id, 'manage_options' ) && Features::is_on( 'settings' );
	}

	/**
	 * @param array<string,mixed>|null $input Ability input (none).
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get( ?array $input = null ): array|WP_Error {
		unset( $input );
		$grant = self::grant();
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$out = array();
		foreach ( self::ALLOWLIST as $id => $feature ) {
			$on    = Features::is_on( $feature );
			$out[] = array(
				'id'         => $id,
				'label'      => self::label( $feature ),
				'value'      => $on,
				'can_change' => $on,
				'why_not'    => $on ? null : 'on_by_hand',
			);
		}
		return array( 'settings' => $out );
	}

	/**
	 * Every check, in order, whoever called: the connection and its gate, the setting, the value; then the site's
	 * limit, the record (pending), the switch, the switch read back, and the record marked done.
	 *
	 * @param array<string,mixed>|null $input Ability input: id, value.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function update( ?array $input = null ): array|WP_Error {
		$input = $input ?? array();
		$grant = self::grant();
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$id = is_string( $input['id'] ?? null ) ? $input['id'] : '';
		if ( isset( self::REFUSED[ $id ] ) ) {
			return self::refused( self::REFUSED[ $id ] );
		}
		if ( ! isset( self::ALLOWLIST[ $id ] ) ) {
			return new WP_Error( 'aiwm_setting_unknown', __( 'That is not a setting an app can change. Call get-settings for the list.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		if ( ! is_bool( $input['value'] ?? null ) ) {
			return new WP_Error( 'aiwm_setting_value', __( 'value must be true or false.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		return self::locked( fn() => self::change( $id, self::ALLOWLIST[ $id ], $input['value'] ) );
	}

	/** update()'s decision and write, under the record's lock, on a fresh read of the switches. */
	private static function change( string $id, string $feature, bool $value ): array|WP_Error {
		$grant = self::grant(); // Again under the lock: the switch or the gate may have closed while this call waited.
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$from = Features::is_on( $feature );
		if ( $from === $value ) {
			return array(
				'id'      => $id,
				'from'    => $from,
				'to'      => $from,
				'changed' => false,
				'undo_id' => null,
			);
		}
		if ( true === $value ) {
			return self::refused( 'on_by_hand' );
		}
		// Counted once a change is about to happen, for the whole site: several apps together still get 20 an hour.
		[ $max, $window ] = RateLimit::LIMITS['setting_change'];
		if ( RateLimit::record( 'setting_change', 'site', $window ) > $max ) {
			return new WP_Error( 'aiwm_setting_busy', __( 'This site had 20 settings changes from AI apps in the last hour. Try again later, or change it in WordPress.', 'ai-with-me' ), array( 'status' => 429 ) );
		}
		$row = self::write( $feature, $id, false, $grant, null );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return array(
			'id'      => $id,
			'from'    => true,
			'to'      => false,
			'changed' => true,
			'undo_id' => $row,
		);
	}

	/**
	 * The live grant that signed this call in, with every condition checked here, not only in the listing: a bearer
	 * connection, the feature on, manage_options on the acting user (whose caps the Ceiling has narrowed to the
	 * grant's role), the gate set, an administrator role, not outside (#97). One answer for all, so it doesn't say which.
	 */
	private static function grant(): \stdClass|WP_Error {
		$off = new WP_Error( 'aiwm_settings_off', __( 'Changing AI With Me\'s settings is off for this app. The administrator it signs in as can turn it on under AI With Me.', 'ai-with-me' ), array( 'status' => 403 ) );
		$c   = Connection::current();
		if ( null === $c || ! Features::is_on( 'settings' ) || ! current_user_can( 'manage_options' ) ) {
			return $off;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$g = $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, client_name, role FROM %i WHERE id = %d AND user_id = %d AND revoked_at IS NULL AND settings_on IS NOT NULL AND outside = 0', self::table( 'grants' ), $c['grant_id'], get_current_user_id() ) );
		if ( null === $g || 'administrator' !== $g->role ) {
			return $off;
		}
		return (object) array(
			'id'          => (int) $g->id,
			'user_id'     => (int) $g->user_id,
			'client_name' => (string) $g->client_name,
		);
	}

	/** A refusal of a setting the list names, with the reason in its data. */
	private static function refused( string $why ): WP_Error {
		$text = array(
			'publishing' => __( 'Publishing is a person\'s switch: an app can\'t change it.', 'ai-with-me' ),
			'itself'     => __( 'An app can\'t change whether apps may change settings.', 'ai-with-me' ),
			'on_by_hand' => __( 'An app can only switch features off. Switching one on is done in WordPress, under AI With Me.', 'ai-with-me' ),
		)[ $why ];
		return new WP_Error(
			'aiwm_setting_refused',
			$text,
			array(
				'status' => 403,
				'reason' => $why,
			)
		);
	}

	/**
	 * The record first, pending; then the switch, read back; only then is the record marked done. A record that cannot
	 * be written changes nothing, and a switch that does not read back leaves its record pending, so it never shows.
	 *
	 * @param \stdClass $grant   Who acts: the app's grant, or for a person's undo, grant 0 with no app name.
	 * @param int|null  $undo_of The change this undoes.
	 * @return int|WP_Error The record's id.
	 */
	private static function write( string $feature, string $id, bool $to, \stdClass $grant, ?int $undo_of ): int|WP_Error {
		global $wpdb;
		$t  = self::table( 'setting_changes' );
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t,
			array(
				'grant_id'    => $grant->id,
				'client_name' => $grant->client_name,
				'user_id'     => $grant->user_id,
				'setting'     => $id,
				'from_value'  => $to ? 'off' : 'on',
				'to_value'    => $to ? 'on' : 'off',
				'undo_of'     => $undo_of,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $ok ) {
			return new WP_Error( 'aiwm_server_error', __( 'Nothing was changed: this could not be recorded on the site.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$row = (int) $wpdb->insert_id;
		if ( ! Connections::save_switches( array( $feature => $to ) ) ) {
			return new WP_Error( 'aiwm_server_error', __( 'The setting could not be saved, so nothing was changed.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		// A change whose record can't be marked done would be live but unlisted, with no undo: switch it back instead.
		if ( ! $wpdb->update( $t, array( 'done_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $row ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Connections::save_switches( array( $feature => ! $to ) );
			return new WP_Error( 'aiwm_server_error', __( 'This could not be recorded on the site, so it was switched back.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return $row;
	}

	/**
	 * The Features form's save, as a person, under the lock: a done line per feature it changes, so an older app change
	 * is never undone over it, then the switches, which always save. A line that can't be written makes that setting's
	 * open app changes not undoable instead; a failed save deletes the lines. These lines are not listed.
	 *
	 * @param array<string,bool> $on Each feature id, and whether it is on.
	 */
	public static function save_by_hand( array $on, int $user ): bool {
		return true === self::locked( static fn() => self::by_hand( $on, $user ) );
	}

	/** save_by_hand()'s work, under the lock. */
	private static function by_hand( array $on, int $user ): bool {
		global $wpdb;
		$t     = self::table( 'setting_changes' );
		$lines = array();
		$lost  = array();
		foreach ( self::ALLOWLIST as $id => $feature ) {
			$was = Features::is_on( $feature );
			if ( ! isset( $on[ $feature ] ) || (bool) $on[ $feature ] === $was ) {
				continue;
			}
			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$t,
				array(
					'grant_id'    => 0,
					'client_name' => '',
					'user_id'     => $user,
					'setting'     => $id,
					'from_value'  => $was ? 'on' : 'off',
					'to_value'    => $was ? 'off' : 'on',
					'created_at'  => gmdate( 'Y-m-d H:i:s' ),
					'done_at'     => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			if ( $ok ) {
				$lines[] = (int) $wpdb->insert_id;
			} else {
				$lost[] = $id;
			}
		}
		if ( ! Connections::save_switches( $on ) ) {
			self::forget( $lines );
			return false;
		}
		foreach ( $lost as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = %s WHERE setting = %s AND grant_id > 0 AND undone_at IS NULL', $t, gmdate( 'Y-m-d H:i:s' ), $id ) );
		}
		return true;
	}

	/** Deletes records by id: lines for a change that did not happen. */
	private static function forget( array $ids ): void {
		global $wpdb;
		foreach ( $ids as $id ) {
			$wpdb->delete( self::table( 'setting_changes' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/** An app's done changes from the last 30 days, newest first, for an administrator only. Pending rows never show. */
	public static function rows( int $viewer ): array {
		if ( ! user_can( $viewer, 'manage_options' ) ) {
			return array();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE grant_id > 0 AND undo_of IS NULL AND done_at IS NOT NULL AND created_at >= %s ORDER BY id DESC', self::table( 'setting_changes' ), gmdate( 'Y-m-d H:i:s', time() - self::KEEP ) ) );
	}

	/** The record under More: the app's own name escaped, quoted and marked as its own; the person's from WordPress. */
	public static function render_record( int $viewer ): void {
		$rows = self::rows( $viewer );
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No changes yet.', 'ai-with-me' ) . '</p>';
			return;
		}
		$cells = array();
		foreach ( $rows as $r ) {
			$feature = self::ALLOWLIST[ $r->setting ] ?? '';
			$label   = self::label( $feature );
			$user    = get_userdata( (int) $r->user_id );
			ob_start();
			if ( null === $r->undone_at && '' !== $feature && self::latest( $r ) ) {
				/* translators: %s: a feature's label. */
				Connections::button( 'aiwm_setting_undo', (int) $r->id, __( 'Undo', 'ai-with-me' ), 'button', sprintf( __( 'This switches %s back on for every app that approved it.', 'ai-with-me' ), $label ) );
			} elseif ( null !== $r->undone_at ) {
				esc_html_e( 'Undone', 'ai-with-me' );
			} else {
				esc_html_e( 'Changed again since', 'ai-with-me' );
			}
			$cells[] = array(
				esc_html(
					sprintf(
						/* translators: 1: the app's own name for itself, 2: a person's display name, 3: a feature's label. */
						__( '“%1$s” (the name the app gave itself), as %2$s, switched %3$s off.', 'ai-with-me' ),
						$r->client_name,
						$user ? $user->display_name : __( 'a former user', 'ai-with-me' ),
						$label
					)
				),
				'<span class="aiwm-muted">' . esc_html( Menu::when( (string) $r->done_at ) ) . '</span>',
				(string) ob_get_clean(),
			);
		}
		/* translators: %s: how many settings changes AI apps made. */
		printf( '<h2 id="aiwm-setting-changes-h">%s</h2>', esc_html( sprintf( __( 'Settings changed by AI apps (%s)', 'ai-with-me' ), number_format_i18n( count( $rows ) ) ) ) );
		echo Table::render( 'setting-changes', array( __( 'What', 'ai-with-me' ), __( 'When', 'ai-with-me' ), '' ), $cells, Menu::url( 'more' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
	}

	/**
	 * Switches a recorded change back, as an administrator: a done change not undone yet, while the feature is still
	 * off. The undo is its own record, pending then done, and never counts toward the apps' limit.
	 */
	public static function undo( int $row_id, int $viewer ): bool|WP_Error {
		return self::locked( fn() => self::undo_locked( $row_id, $viewer ) );
	}

	/** undo()'s checks and write, under the record's lock, on fresh reads. */
	private static function undo_locked( int $row_id, int $viewer ): bool|WP_Error {
		$r = null;
		foreach ( self::rows( $viewer ) as $row ) {
			$r = (int) $row->id === $row_id && null === $row->undone_at ? $row : $r;
		}
		if ( null === $r || ! isset( self::ALLOWLIST[ $r->setting ] ) ) {
			return new WP_Error( 'aiwm_no_record', __( 'That record does not exist or is already undone.', 'ai-with-me' ) );
		}
		$feature = self::ALLOWLIST[ $r->setting ];
		// Only the latest change to that setting, and only while it still holds: an older one would reverse a newer one.
		if ( Features::is_on( $feature ) || ! self::latest( $r ) ) {
			return new WP_Error( 'aiwm_changed', __( 'It changed again since, so it was left as it is.', 'ai-with-me' ) );
		}
		$person = (object) array(
			'id'          => 0,
			'client_name' => '',
			'user_id'     => $viewer,
		);
		$done   = self::write( $feature, $r->setting, true, $person, (int) $r->id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		global $wpdb;
		$wpdb->update( self::table( 'setting_changes' ), array( 'undone_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * Runs $work under this site's one lock for the switches and record, on a fresh read: changes, undos and saves by
	 * hand run one at a time, with no lock nested inside. GET_LOCK is server-wide, so the name carries the database and
	 * prefix. No lock answers aiwm_server_error.
	 */
	private static function locked( callable $work ): mixed {
		global $wpdb;
		$lock = Plugin::PREFIX . 'switches_' . md5( DB_NAME . '|' . $wpdb->prefix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new WP_Error( 'aiwm_server_error', __( 'Another settings change was being saved. Nothing was changed; try again.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		try {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( Features::OPTION, 'options' );
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/** Whether $r is the newest done record for its setting, an undo included. */
	private static function latest( object $r ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $r->id === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE setting = %s AND done_at IS NOT NULL', self::table( 'setting_changes' ), $r->setting ) );
	}

	/**
	 * On any write of the feature switches: settings off site-wide clears every connection's gate, and so does switching
	 * it back on, as publishing's does, so a gate left from before never revives.
	 *
	 * @param mixed $old The option's value before an update; the option name on an add.
	 */
	public static function clear_gates_if_off( mixed $old = null ): void {
		$was_off = is_array( $old ) && true !== ( $old[ Features::switch_key( 'settings' ) ] ?? false );
		if ( $was_off || ! Features::is_on( 'settings' ) ) {
			self::clear_gates();
		}
	}

	/** Clears every connection's settings gate; also on deleting the option. */
	public static function clear_gates(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings_on = NULL WHERE settings_on IS NOT NULL', self::table( 'grants' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Daily: deletes records older than 30 days, and pending ones left over a day (a change that never happened). */
	public static function purge(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s OR ( done_at IS NULL AND created_at < %s )', self::table( 'setting_changes' ), gmdate( 'Y-m-d H:i:s', time() - self::KEEP ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	/** A core feature's label, as Features shows it. */
	private static function label( string $feature ): string {
		foreach ( Features::all() as $f ) {
			if ( $feature === $f['id'] ) {
				return (string) $f['label'];
			}
		}
		return $feature;
	}

	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . $name;
	}
}
