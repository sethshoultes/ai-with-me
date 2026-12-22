<?php
/**
 * The connected apps on the AI With Me page: their controls, disconnecting them, and the feature switches.
 *
 * Administrators see and disconnect every connection; anyone else who can edit posts sees only their own. Every
 * action checks its nonce and, server-side, that the viewer may act on that grant.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

use AIWithMe\Abilities\Publish;
use AIWithMe\Abilities\Settings;
use AIWithMe\Abilities\Writes;
use AIWithMe\Features;
use AIWithMe\OAuth\Ceiling;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Consent;
use AIWithMe\OAuth\Expiry;
use AIWithMe\OAuth\Levels;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Connections {

	public static function register(): void {
		add_action( 'admin_post_aiwm_disconnect', array( self::class, 'handle_disconnect' ) );
		add_action( 'admin_post_aiwm_reconnect', array( self::class, 'handle_reconnect' ) );
		add_action( 'admin_post_aiwm_disconnect_all', array( self::class, 'handle_disconnect_all' ) );
		add_action( 'admin_post_aiwm_features', array( self::class, 'handle_features' ) );
		add_action( 'admin_post_aiwm_publish_undo', array( self::class, 'handle_undo' ) );
		add_action( 'admin_post_aiwm_role', array( self::class, 'handle_role' ) );
		add_action( 'admin_post_aiwm_levels', array( self::class, 'handle_levels' ) );
		add_action( 'admin_post_aiwm_open_publishing', array( self::class, 'handle_open_publishing' ) );
		add_action( 'admin_post_aiwm_close_publishing', array( self::class, 'handle_close_publishing' ) );
		add_action( 'admin_post_aiwm_open_settings', array( self::class, 'handle_open_settings' ) );
		add_action( 'admin_post_aiwm_close_settings', array( self::class, 'handle_close_settings' ) );
		add_action( 'admin_post_aiwm_setting_undo', array( self::class, 'handle_setting_undo' ) );
		add_action( 'admin_post_aiwm_write_undo', array( self::class, 'handle_write_undo' ) );
		add_action( 'admin_post_aiwm_note', array( self::class, 'handle_note' ) );
		// On the option, not the form, so WP-CLI and any other writer clear the switches the same way.
		add_action( 'add_option_' . Features::OPTION, array( Publish::class, 'clear_switches_if_off' ) );
		add_action( 'update_option_' . Features::OPTION, array( Publish::class, 'clear_switches_if_off' ) );
		add_action( 'delete_option_' . Features::OPTION, array( Publish::class, 'clear_switches' ) );
		add_action( 'add_option_' . Features::OPTION, array( Settings::class, 'clear_gates_if_off' ) );
		add_action( 'update_option_' . Features::OPTION, array( Settings::class, 'clear_gates_if_off' ) );
		add_action( 'delete_option_' . Features::OPTION, array( Settings::class, 'clear_gates' ) );
	}

	/**
	 * The viewer's live connections (everyone's, for an administrator), one row per person and app name, newest first.
	 *
	 * Every control acts on exactly what it shows, down to the grant, so each live grant is its own row: its id, tools,
	 * role, levels, use and gate, opens (Let it publish could open it), and count, how many of its client's live grants
	 * are no newer than it (what its Disconnect revokes). A name row is the newest grant of that name, plus grants (that
	 * one first, then every older grant of the name) and total, how many grants "Disconnect all" removes.
	 *
	 * @return list<array{grant_id: int, user_id: int, app: string, user: string, client: string, connected: string, last_used: ?string, ends: ?int, abilities: string[], role: string, gate: bool, opens: bool, reconnect: string[], count: int, grants: list<array>, total: int}>
	 */
	public static function rows( int $viewer_id ): array {
		if ( ! self::may_view( $viewer_id ) ) {
			return array();
		}
		global $wpdb;
		$all = user_can( $viewer_id, 'manage_options' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grants  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, user_id, client_id, client_name, abilities, created_at, last_used, publish_on, role, memory_levels, settings_on, outside FROM %i WHERE revoked_at IS NULL AND (%d = 1 OR user_id = %d) ORDER BY id DESC',
				self::table(),
				(int) $all,
				$viewer_id
			)
		);
		$rows    = array();
		$clients = array();
		$ends    = Expiry::ends();
		$listed  = array_column( Features::approvals( Features::listed() ), 'name' );
		foreach ( $grants as $g ) {
			// What Disconnect revokes is keyed as ids() does, by owner and client_id: a client's name can change between grants.
			$client             = $g->user_id . '|' . $g->client_id;
			$clients[ $client ] = ( $clients[ $client ] ?? 0 ) + 1;
			$user               = get_userdata( (int) $g->user_id );
			$approved           = json_decode( (string) $g->abilities, true );
			$served             = is_array( $approved ) ? Features::served_names( $approved ) : array();
			$rows[]             = array(
				'grant_id'  => (int) $g->id,
				'user_id'   => (int) $g->user_id,
				'app'       => (string) $g->client_name,
				'user'      => $user ? (string) $user->display_name : '',
				'client'    => (string) $g->client_id,
				'connected' => (string) $g->created_at,
				'last_used' => null === $g->last_used ? null : (string) $g->last_used,
				'ends'      => $ends[ (int) $g->id ] ?? null, // When it stops working, as unix time (Expiry, #228).
				'abilities' => Features::for_grant( $served, Ceiling::can_publish( (string) $g->role ) && null !== $g->publish_on, Settings::served( $g->settings_on, (string) $g->role, (int) $g->user_id, (bool) $g->outside ) ),
				'role'      => (string) $g->role,
				'leveled'   => Levels::holds_levels( $approved ),
				'notes'     => Levels::holds_memory( $approved ),
				'offered'   => Levels::offered( $approved ),
				'levels'    => array_values( array_intersect( Levels::decode( $g->memory_levels ), Levels::offered( $approved ) ) ),
				'gate'      => null !== $g->publish_on,
				'opens'     => Ceiling::can_publish( (string) $g->role ),
				'settings'  => null !== $g->settings_on, // Settings (#177): only an administrator's own app, never outside (#97).
				'outside'   => (bool) $g->outside,
				'admin_app' => 'administrator' === (string) $g->role && user_can( (int) $g->user_id, 'manage_options' ) && ! $g->outside,
				// Listed now but not served: a new tool, a moved one, another provider, or one turned destructive.
				// Publishing has its own control, so it is not counted here.
				'reconnect' => array_values( array_diff( $listed, $served, Features::publish_tools() ) ),
				'key'       => $client,
			);
		}
		$names = array();
		foreach ( $rows as $r ) {
			// Newest first, so this counts the client's grants at or below this one: exactly what ids() revokes.
			$r['count'] = $clients[ $r['key'] ]--;
			unset( $r['key'] );
			// Grouped in PHP: the column's collation would group names that differ only in case.
			$names[ $r['user_id'] . '|' . $r['app'] ][] = $r;
		}
		return array_values(
			array_map(
				static fn( $group ) => $group[0] + array(
					'grants' => $group,
					'total'  => count( $group ),
				),
				$names
			)
		);
	}

	/**
	 * The ids of the live grants Disconnect revokes, no newer than $grant (so a connection made after the page was
	 * shown is never caught): that client's, or with $by_name every client of that name.
	 *
	 * @return list<int>
	 */
	private static function ids( \stdClass $grant, bool $by_name = false ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$same = $wpdb->get_results( $wpdb->prepare( 'SELECT id, client_id, client_name FROM %i WHERE user_id = %d AND id <= %d AND revoked_at IS NULL', self::table(), $grant->user_id, $grant->id ) );
		return array_map( static fn( $g ) => (int) $g->id, array_values( array_filter( $same, static fn( $g ) => $by_name ? $g->client_name === $grant->client_name : $g->client_id === $grant->client_id ) ) );
	}

	/**
	 * Revokes the live grants of one connection the viewer may act on (that client's; with $by_name, every client of
	 * that name), and returns how many; a server_error when any could not be revoked (the rest are still tried).
	 * Someone else's grant reads exactly like one that does not exist.
	 */
	public static function disconnect( int $grant_id, int $viewer_id, bool $by_name = false ): int|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$ids = self::ids( $grant, $by_name );
		$ok  = true;
		foreach ( $ids as $id ) {
			$ok = Tokens::revoke_grant( $id ) && $ok;
		}
		if ( $by_name && $ok ) {
			Clients::drop_unused_site_client( (string) $grant->client_name );
		}
		return $ok ? count( $ids ) : Tokens::revoke_failed();
	}

	/** On admin_post_aiwm_disconnect: one client. */
	public static function handle_disconnect(): void {
		self::disconnect_posted( 'aiwm_disconnect', false );
	}

	/** On admin_post_aiwm_reconnect: ends that one connection, so the app signs in again with the Allow screen (#228). */
	public static function handle_reconnect(): void {
		self::disconnect_posted( 'aiwm_reconnect', false, 'reconnect' );
	}

	/** On admin_post_aiwm_disconnect_all: every client of that name. */
	public static function handle_disconnect_all(): void {
		self::disconnect_posted( 'aiwm_disconnect_all', true );
	}

	/** Checks the action's nonce, disconnects, and redirects with how many posts it still has scheduled. */
	private static function disconnect_posted( string $action, bool $by_name, string $done = 'disconnected' ): void {
		$id = self::posted_grant();
		check_admin_referer( $action . '_' . $id );
		$grant = self::allowed( $id, get_current_user_id() );
		$n     = 0;
		foreach ( is_wp_error( $grant ) ? array() : self::ids( $grant, $by_name ) as $g ) {
			$n += Publish::scheduled_count( $g, (int) $grant->user_id ); // Counted before they go.
		}
		$r = self::disconnect( $id, get_current_user_id(), $by_name );
		self::finish( is_wp_error( $r ) ? $r : $n, $done );
	}

	/** On admin_post_aiwm_features: every registered feature gets an explicit switch, on where its box was ticked. */
	public static function handle_features(): void {
		check_admin_referer( 'aiwm_features' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::finish( new WP_Error( 'aiwm_forbidden', __( 'Only an administrator can switch features.', 'ai-with-me' ) ), 'features' );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only its keys are compared with feature ids.
		$ticked = isset( $_POST['aiwm_features'] ) && is_array( $_POST['aiwm_features'] ) ? wp_unslash( $_POST['aiwm_features'] ) : array();
		$on     = array();
		foreach ( Features::all() as $f ) {
			$on[ $f['id'] ] = isset( $ticked[ $f['id'] ] );
		}
		update_option( Expiry::EMAILS, isset( $_POST[ Expiry::EMAILS ] ) ? '1' : '0', false );
		self::finish( Settings::save_by_hand( $on, get_current_user_id() ) ? true : new WP_Error( 'aiwm_server_error', __( 'AI With Me: the features could not be saved just now. Nothing was changed; try again.', 'ai-with-me' ), array( 'status' => 500 ) ), 'features' );
	}

	/**
	 * Writes feature switches, by feature id, keeping every other switch, and reads them back: update_option() answers
	 * false for an unchanged value too. The one write for the Features form and for an app's settings change (#177).
	 * Its callers hold Settings' one lock (Settings::locked()), so two writers never put back a switch the other just
	 * changed; it takes no lock of its own, since a second named lock would release the first on MySQL before 5.7.
	 * It must be called under Settings::locked(); a caller outside that lock can lose another writer's change.
	 *
	 * @param array<string,bool> $on Each feature id, and whether it is on.
	 */
	public static function save_switches( array $on ): bool {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( Features::OPTION, 'options' );
		$switches = get_option( Features::OPTION, array() );
		$switches = is_array( $switches ) ? $switches : array();
		foreach ( $on as $id => $value ) {
			$key = Features::switch_key( (string) $id );
			if ( null !== $key ) {
				$switches[ $key ] = (bool) $value;
			}
		}
		update_option( Features::OPTION, $switches );
		foreach ( $on as $id => $value ) {
			if ( null !== Features::switch_key( (string) $id ) && Features::is_on( (string) $id ) !== (bool) $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Sets what one grant may do: exactly that one, as its row shows it. Its own person, or an administrator, may set it,
	 * and never above what the person themselves may do. It holds from the connection's next tool call. Lowered to one
	 * that cannot publish, it returns how many posts it scheduled that will still go live: they are left as they are.
	 *
	 * The internal gates move in the same UPDATE: a role without publish_posts closes publish_on, and no role change opens
	 * it (#288), only Let it publish (open_publishing()); settings_on (#177) closes when the role leaves administrator.
	 * A publish needs the gate AND the ceiling.
	 *
	 * @param mixed $role The ceiling asked for, as posted.
	 * @return true|int|WP_Error
	 */
	public static function set_role( int $grant_id, int $viewer_id, mixed $role ): bool|int|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		if ( ! Ceiling::allows( (int) $grant->user_id, $role ) ) {
			return new WP_Error( 'aiwm_forbidden', __( 'That is not something this app can be allowed: it is above what its person may do.', 'ai-with-me' ) );
		}
		$gate = Ceiling::can_publish( $role ) ? 'publish_on' : 'NULL';
		$sets = 'administrator' === $role ? 'settings_on' : 'NULL';
		global $wpdb;
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE %i SET role = %s, publish_on = {$gate}, settings_on = {$sets} WHERE id = %d AND user_id = %d AND revoked_at IS NULL", self::table(), $role, $grant->id, $grant->user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $gate and $sets are fixed strings.
		if ( false === $ok ) {
			return new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: what the app may do could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return Ceiling::can_publish( $role ) ? true : Publish::scheduled_count( (int) $grant->id, (int) $grant->user_id );
	}

	/**
	 * "Let it publish": opens the publish gate of exactly one grant, whose role may publish. Only its own person, only
	 * while they may publish posts themselves and publishing is on site-wide.
	 *
	 * @return true|WP_Error
	 */
	public static function open_publishing( int $grant_id, int $viewer_id ): bool|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		if ( (int) $grant->user_id !== $viewer_id || ! Ceiling::can_publish( (string) $grant->role ) || ! Features::is_on( 'publish' ) || ! user_can( (int) $grant->user_id, 'publish_posts' ) ) {
			return new WP_Error( 'aiwm_forbidden', __( 'Publishing cannot be switched on for this connection.', 'ai-with-me' ) );
		}
		global $wpdb;
		// role <> 'drafts': a lowering landing between the read above and this write keeps the gate closed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE %i SET publish_on = COALESCE(publish_on, UTC_TIMESTAMP()) WHERE id = %d AND user_id = %d AND revoked_at IS NULL AND role <> 'drafts'", self::table(), $grant->id, $viewer_id ) );
		if ( false === $ok ) {
			return new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: publishing could not be switched.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/** On admin_post_aiwm_open_publishing: "Let it publish". */
	public static function handle_open_publishing(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_open_publishing_' . $id );
		self::finish( self::open_publishing( $id, get_current_user_id() ), 'publishing_opened' );
	}

	/** "Stop publishing" (#237): closes one grant's publish gate; its own person or any administrator who sees the row. */
	public static function close_publishing( int $grant_id, int $viewer_id ): bool|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_on = NULL WHERE id = %d', self::table(), $grant->id ) );
		return false === $ok ? new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: publishing could not be switched.', 'ai-with-me' ), array( 'status' => 500 ) ) : true;
	}

	/** On admin_post_aiwm_close_publishing: "Stop publishing". */
	public static function handle_close_publishing(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_close_publishing_' . $id );
		self::finish( self::close_publishing( $id, get_current_user_id() ), 'publishing_closed' );
	}

	/**
	 * "Let it change settings" (#177): sets the settings gate of exactly one grant. Only its own person, only while they
	 * manage the site, only for a grant that acts as an administrator, and only while the settings feature is on.
	 * Another administrator may only close it.
	 *
	 * @return true|WP_Error
	 */
	public static function open_settings( int $grant_id, int $viewer_id ): bool|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		// An outside grant (an agent's own connection, #97) never gets it, at any role.
		if ( (int) $grant->user_id !== $viewer_id || 'administrator' !== $grant->role || $grant->outside || ! Features::is_on( 'settings' ) || ! user_can( $viewer_id, 'manage_options' ) ) {
			return new WP_Error( 'aiwm_forbidden', __( 'Changing settings cannot be switched on for this connection.', 'ai-with-me' ) );
		}
		global $wpdb;
		// role = 'administrator': a lowering landing between the read above and this write keeps the gate closed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE %i SET settings_on = COALESCE(settings_on, UTC_TIMESTAMP()) WHERE id = %d AND user_id = %d AND revoked_at IS NULL AND role = 'administrator'", self::table(), $grant->id, $viewer_id ) );
		return false === $ok ? new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: changing settings could not be switched.', 'ai-with-me' ), array( 'status' => 500 ) ) : true;
	}

	/** "Stop": closes one grant's settings gate; its own person or any administrator. */
	public static function close_settings( int $grant_id, int $viewer_id ): bool|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings_on = NULL WHERE id = %d', self::table(), $grant->id ) );
		return false === $ok ? new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: changing settings could not be switched.', 'ai-with-me' ), array( 'status' => 500 ) ) : true;
	}

	/** On admin_post_aiwm_open_settings. */
	public static function handle_open_settings(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_open_settings_' . $id );
		self::finish( self::open_settings( $id, get_current_user_id() ), 'settings_opened' );
	}

	/** On admin_post_aiwm_close_settings. */
	public static function handle_close_settings(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_close_settings_' . $id );
		self::finish( self::close_settings( $id, get_current_user_id() ), 'settings_closed' );
	}

	/** On admin_post_aiwm_setting_undo. */
	public static function handle_setting_undo(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_setting_undo_' . $id );
		self::finish( Settings::undo( $id, get_current_user_id() ), 'undone' );
	}

	/**
	 * Sets which notes one grant can see (#113): exactly that one, as May do does. Its own person
	 * or an administrator, but only its own person adds a level; only known levels, never Team or shared, and never
	 * none.
	 *
	 * @param mixed $levels The levels asked for, as posted.
	 * @return true|WP_Error
	 */
	public static function set_levels( int $grant_id, int $viewer_id, mixed $levels ): bool|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		if ( array() === $levels ) {
			return new WP_Error( 'aiwm_forbidden', Consent::no_levels() );
		}
		$levels = Consent::posted_levels( $levels, Levels::offered( json_decode( (string) $grant->abilities, true ) ) );
		if ( null === $levels ) {
			return new WP_Error( 'aiwm_forbidden', Levels::choose( __( 'this app', 'ai-with-me' ) ) );
		}
		// Only its own person adds a level, as only they raise May do: anyone else may only remove one.
		if ( (int) $grant->user_id !== $viewer_id && array() !== array_diff( $levels, Levels::decode( $grant->memory_levels ) ) ) {
			return new WP_Error( 'aiwm_forbidden', __( 'Only its own person can let this app see more.', 'ai-with-me' ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET memory_levels = %s WHERE id = %d AND user_id = %d AND revoked_at IS NULL', self::table(), (string) wp_json_encode( $levels ), $grant->id, $grant->user_id ) );
		if ( false === $ok ) {
			return new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: what the app can see could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/** On admin_post_aiwm_levels. */
	public static function handle_levels(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_levels_' . $id );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared exactly with the known levels.
		$levels = isset( $_POST['levels'] ) ? wp_unslash( $_POST['levels'] ) : array();
		self::finish( self::set_levels( $id, get_current_user_id(), $levels ), 'levels' );
	}

	/** On admin_post_aiwm_role. */
	public static function handle_role(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_role_' . $id );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared exactly with the four ceilings.
		$role = isset( $_POST['role'] ) && is_string( $_POST['role'] ) ? wp_unslash( $_POST['role'] ) : null;
		self::finish( self::set_role( $id, get_current_user_id(), $role ), 'role' );
	}

	/** On admin_post_aiwm_write_undo (#344): one row of Changes by AI apps. */
	public static function handle_write_undo(): void {
		$id = self::posted_grant(); // The button names a row by this field.
		check_admin_referer( 'aiwm_write_undo_' . $id );
		$done = Writes::undo( $id, get_current_user_id() );
		$use  = is_wp_error( $done ) && 'aiwm_in_use' === $done->get_error_code(); // Not an error page: back on the list, saying which (the designer).
		self::finish( $use ? (int) $done->get_error_data()['id'] : $done, $use ? 'in_use' : 'undone', 'writes' ); // Back on the list, open, at its row.
	}

	/** On admin_post_aiwm_note (#356): Save one of the person's own notes with its posted text, or Forget it when none is posted. */
	public static function handle_note(): void {
		$id = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- names the nonce, checked next.
		check_admin_referer( 'aiwm_note_' . $id );
		$text = isset( $_POST['text'] ) ? (string) wp_unslash( $_POST['text'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a note's own text, kept as written and escaped where shown, as an app's save keeps it.
		$done = Menu::note( $id, get_current_user_id(), $text );
		if ( is_wp_error( $done ) ) {
			self::finish( $done, '' ); // Says why, and stops.
		}
		wp_safe_redirect( add_query_arg( 'aiwm_done', null === $text ? 'note_forgotten' : 'note_saved', Menu::url( 'memory' ) ) . '#aiwm-notes-list' );
		exit;
	}

	/** On admin_post_aiwm_publish_undo. */
	public static function handle_undo(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_publish_undo_' . $id );
		self::finish( Publish::undo( $id, get_current_user_id() ), 'undone' );
	}

	/** The row's controls, escaped: May do, Can see and where publishing stands, for a $row as rows() returns it. */
	public static function row_controls( array $row, bool $say_publishing = true ): string {
		ob_start();
		self::role_select( $row );
		if ( $row['leveled'] && Levels::feature_on() ) {
			self::levels_ticks( $row );
		} elseif ( Features::is_on( 'memory' ) ) { // Only where connecting again can add Memory.
			printf( '<span class="description aiwm-why">%s</span> ', esc_html__( "Can't use notes: it wasn't given memory when it connected. Connect it again to add it.", 'ai-with-me' ) );
		}
		// Every row says where publishing stands, and why when it can't; only its own person may let it publish.
		$can    = $row['opens'] && user_can( $row['user_id'], 'publish_posts' ); // Short, on every row; Your AI apps' disclosure says why once (#175).
		$theirs = $can && ! $row['gate'] && get_current_user_id() !== $row['user_id']; // Someone else's app says who can (#208).
		if ( Features::is_on( 'publish' ) && ( $say_publishing || $row['gate'] || ( $can && ! $theirs ) ) ) { // Nothing left to say or press: no line.
			printf( '<span class="description aiwm-publishing">%s', $say_publishing ? esc_html( self::publishing_words( $row ) ) : '' ); // A list says words all its items share once, above it (#317).
			if ( $row['gate'] ) { // Both ways, asked on the page (#237).
				echo ' ';
				self::button( 'aiwm_close_publishing', $row, __( 'Stop publishing', 'ai-with-me' ), 'aiwm-text-button', __( 'It goes back to leaving drafts. Posts it already published or scheduled stay as they are; undo them under More.', 'ai-with-me' ) );
			} elseif ( $can && ! $theirs ) {
				echo ' ';
				self::button( 'aiwm_open_publishing', $row, __( 'Let it publish', 'ai-with-me' ), 'aiwm-text-button', __( 'It can then publish and schedule its own posts under your name, when you ask it to. Each post it publishes is listed under More, with Undo.', 'ai-with-me' ) );
			}
			echo '</span> ';
		}
		// Settings (#177): every row says where it stands, and who can when the viewer can't (#208).
		if ( Features::is_on( 'settings' ) ) {
			$mine = get_current_user_id() === $row['user_id'];
			$text = match ( true ) {
				! $row['admin_app'] => ! user_can( $row['user_id'], 'manage_options' ) ? __( "Settings changes are off: they're for an administrator's own app.", 'ai-with-me' ) : ( $row['outside'] ? __( "Settings changes are off for an agent's own sign-in.", 'ai-with-me' ) : __( 'Settings changes are off: set May do to Administrator to turn them on.', 'ai-with-me' ) ),
				$row['settings'] => __( 'Can change settings.', 'ai-with-me' ),
				$mine => __( 'Settings changes are off.', 'ai-with-me' ),
				/* translators: %s: the person the app acts as. */
				default => sprintf( __( 'Only %s can let this app change settings.', 'ai-with-me' ), $row['user'] ),
			};
			printf( '<span class="description aiwm-settings">%s ', esc_html( $text ) );
			if ( $row['settings'] ) {
				self::button( 'aiwm_close_settings', $row, __( 'Stop', 'ai-with-me' ), 'aiwm-text-button' );
			} elseif ( $mine && $row['admin_app'] ) {
				self::button( 'aiwm_open_settings', $row, __( 'Let it change settings', 'ai-with-me' ), 'aiwm-text-button', __( "It can switch AI With Me's own settings off. Everything else stays yours: switching settings on, publishing, WordPress settings, users, plugins and other apps. Every change is listed under More, with Undo.", 'ai-with-me' ) );
			}
			echo '</span> ';
		}
		return (string) ob_get_clean();
	}

	/** Where publishing stands for a $row as rows() returns it, in words; '' while publishing is off site-wide. */
	public static function publishing_words( array $row ): string {
		$can    = $row['opens'] && user_can( $row['user_id'], 'publish_posts' );
		$theirs = $can && ! $row['gate'] && get_current_user_id() !== $row['user_id'];
		/* translators: %s: the person the app acts as. */
		return ! Features::is_on( 'publish' ) ? '' : ( $can && $row['gate'] ? __( 'Can publish.', 'ai-with-me' ) : ( $theirs ? sprintf( __( 'Publishing is off. Only %s can let it publish.', 'ai-with-me' ), $row['user'] ) : __( 'Publishing is off.', 'ai-with-me' ) ) );
	}

	/** Reconnect (#228): its own person ends this connection, so the app signs in again with the Allow screen; else who can. */
	public static function reconnect_link( array $row ): string {
		$tools = wp_sprintf( '%l', array_map( fn( $n ) => wp_has_ability( $n ) ? wp_get_ability( $n )->get_label() : $n, $row['reconnect'] ) );
		if ( get_current_user_id() !== $row['user_id'] ) { // Every row of someone else's, by display name.
			/* translators: %1$s: the display name of the person who connected the app. */
			$line = sprintf( __( 'Connected by %1$s. Only %1$s can reconnect it.', 'ai-with-me' ), $row['user'] );
			/* translators: %s: the tools' names, as a list. */
			return '<span class="aiwm-muted">' . esc_html( $line . ( array() === $row['reconnect'] ? '' : ' ' . sprintf( __( "Until then it can't use %s.", 'ai-with-me' ), $tools ) ) ) . '</span>';
		} elseif ( array() === $row['reconnect'] ) {
			return '';
		}
		/* translators: %s: the tools' names, as a list. The row already names the app. */
		$label = sprintf( __( 'Reconnect to add %s', 'ai-with-me' ), $tools );
		ob_start();
		self::button( 'aiwm_reconnect', $row, $label, 'aiwm-reconnect', self::reconnect_ask( $row['app'] ) );
		return (string) ob_get_clean();
	}

	/** Reconnect on every one of the viewer's own rows (#237); a row missing tools has "Reconnect to add …" instead. */
	public static function reconnect_button( array $row ): string {
		if ( array() !== $row['reconnect'] || get_current_user_id() !== $row['user_id'] ) {
			return '';
		}
		ob_start();
		self::button( 'aiwm_reconnect', $row, __( 'Reconnect', 'ai-with-me' ), 'aiwm-text-button', self::reconnect_ask( $row['app'] ) );
		return (string) ob_get_clean();
	}

	/** What Reconnect does, asked on the page. */
	private static function reconnect_ask( string $app ): string {
		/* translators: %s: an AI app's name. */
		return sprintf( __( "This ends this %s connection. Then use AI With Me in the app. If it doesn't ask you to sign in, remove and add its connector again. Signing in shows the Allow screen, where you choose what it may do and its memory.", 'ai-with-me' ), $app );
	}

	/**
	 * Disconnect for one connection, escaped: it revokes that client's grants up to this one, so it asks on the page first,
	 * with the count when that is more than one; Cancel goes back to $back.
	 */
	public static function disconnect_button( array $row, string $back ): string {
		/* translators: 1: how many connections, 2: an AI app's name. */
		$why = $row['count'] > 1 ? sprintf( __( 'This ends %1$d %2$s connections: this one shares its app registration with the others.', 'ai-with-me' ), $row['count'], $row['app'] ) : '';
		return self::confirm( 'aiwm_disconnect', $row, __( 'Disconnect', 'ai-with-me' ), $why, $back );
	}

	/** "Disconnect all <name>" for a name row with more than one client, escaped, asked with the count that goes; '' otherwise. */
	public static function disconnect_all_button( array $row, string $back ): string {
		/* translators: 1: how many connections, 2: an AI app's name. */
		$why = sprintf( __( 'This ends all %1$d %2$s connections.', 'ai-with-me' ), $row['total'], $row['app'] );
		/* translators: %s: an AI app's name. */
		return $row['total'] < 2 ? '' : self::confirm( 'aiwm_disconnect_all', $row, sprintf( __( 'Disconnect all %s', 'ai-with-me' ), $row['app'] ), $why, $back );
	}

	/**
	 * A disconnect asked on the page, as the service's: a red outline button opens $why and the service's line, "Yes,
	 * disconnect" (the nonce-checked POST) and Cancel, a link to $back that closes it with no script. A $why is said only
	 * when more than one connection ends, so the line then says "them".
	 */
	private static function confirm( string $action, array $row, string $label, string $why, string $back ): string {
		ob_start();
		printf( '<details class="aiwm-confirm"><summary>%s</summary><span class="aiwm-ask-text">%s</span> ', esc_html( $label ), esc_html( '' === $why ? __( 'It stops at once. You can connect it again any time.', 'ai-with-me' ) : $why . ' ' . __( 'They stop at once. You can connect them again any time.', 'ai-with-me' ) ) );
		self::button( $action, $row, __( 'Yes, disconnect', 'ai-with-me' ), 'aiwm-danger' );
		printf( '<a class="aiwm-cancel" href="%s">%s</a></details>', esc_url( $back ), esc_html__( 'Cancel', 'ai-with-me' ) );
		return (string) ob_get_clean();
	}

	/** "May do": the connection's role ceiling, in its own form. A role above its person's is offered disabled. */
	private static function role_select( array $row ): void {
		$labels = array(
			'drafts'        => __( 'Drafts only', 'ai-with-me' ),
			'author'        => __( 'Author', 'ai-with-me' ),
			'editor'        => __( 'Editor', 'ai-with-me' ),
			'administrator' => __( 'Administrator', 'ai-with-me' ),
		);
		$id     = 'aiwm-role-' . $row['grant_id'];
		printf(
			'<form method="post" action="%s" class="aiwm-role" data-aiwm-role style="display:inline"><input type="hidden" name="action" value="aiwm_role"><input type="hidden" name="grant_id" value="%d">%s<label for="%s">%s</label> <select id="%s" name="role">',
			esc_url( admin_url( 'admin-post.php' ) ),
			(int) $row['grant_id'],
			self::app_field( $row ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			esc_attr( $id ),
			esc_html__( 'May do', 'ai-with-me' ),
			esc_attr( $id )
		);
		foreach ( $labels as $role => $label ) {
			// The stored one stays selectable, so the select never shows a value it would not send.
			$above = $role !== $row['role'] && ! Ceiling::allows( $row['user_id'], $role );
			printf( '<option value="%s"%s%s>%s</option>', esc_attr( $role ), selected( $row['role'], $role, false ), disabled( $above, true, false ), esc_html( $label ) );
		}
		echo '</select>';
		wp_nonce_field( 'aiwm_role_' . $row['grant_id'] );
		// Saved only by this button (#342): admin.js sends it in place; without a script the form submits as usual.
		printf(
			' <button type="submit" class="aiwm-save">%s</button><span class="aiwm-saved" role="status" hidden>&#10003; %s</span></form> ',
			esc_html__( 'Save', 'ai-with-me' ),
			esc_html__( 'Saved', 'ai-with-me' )
		);
	}

	/** "Can see": the connection's levels as ticks in their own form, saved only by its Save; on someone else's, a level unticked says first who can give it back. */
	private static function levels_ticks( array $row ): void {
		printf(
			'<form method="post" action="%s" class="aiwm-levels" data-aiwm-role data-aiwm-none="%s"%s><input type="hidden" name="action" value="aiwm_levels"><input type="hidden" name="grant_id" value="%d">%s<span>%s</span><span class="aiwm-ticks">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( Consent::no_levels() ),
			get_current_user_id() !== $row['user_id'] ? ' data-aiwm-only="' . esc_attr( sprintf( /* translators: 1: the person the app acts as, 2: the levels unticked, filled in by admin.js. */ __( 'Once you save, only %1$s can turn %2$s back on.', 'ai-with-me' ), $row['user'], '{levels}' ) ) . '"' : '',
			(int) $row['grant_id'],
			self::app_field( $row ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			$row['notes'] ? esc_html__( 'Uses notes. Can see', 'ai-with-me' ) : esc_html__( 'Uses tasks. Can see', 'ai-with-me' )
		);
		foreach ( array_intersect_key( Levels::labels(), array_flip( $row['offered'] ) ) as $level => $label ) {
			$held = in_array( $level, $row['levels'], true );
			// Someone else's connection: a held level can be unticked, one it lacks cannot be ticked.
			printf( '<label><input type="checkbox" name="levels[]" value="%s"%s%s> %s</label>', esc_attr( $level ), checked( $held, true, false ), disabled( ! $held && get_current_user_id() !== $row['user_id'], true, false ), esc_html( $label ) );
		}
		wp_nonce_field( 'aiwm_levels_' . $row['grant_id'] );
		printf(
			'</span>%s <span class="aiwm-pending" role="status" hidden></span><button type="submit" class="aiwm-save">%s</button><span class="aiwm-saved" role="status" hidden>&#10003; %s</span><span class="aiwm-refused" role="alert" hidden></span></form> ',
			( get_current_user_id() !== $row['user_id'] && array_diff( $row['offered'], $row['levels'] ) ? '<span class="aiwm-levels-why">' . esc_html( sprintf( /* translators: 1: the person the app acts as, 2: the levels it lacks. */ __( 'Only %1$s can turn %2$s back on.', 'ai-with-me' ), $row['user'], wp_sprintf_l( '%l', array_values( array_intersect_key( Levels::labels(), array_flip( array_diff( $row['offered'], $row['levels'] ) ) ) ) ) ) ) . '</span>' : '' ) . ( get_current_user_id() !== $row['user_id'] ? '<noscript><span class="aiwm-pending">' . esc_html( sprintf( /* translators: 1: the person the app acts as, 2: what is unticked. */ __( 'Once you save, only %1$s can turn %2$s back on.', 'ai-with-me' ), $row['user'], __( 'a level you untick', 'ai-with-me' ) ) ) . '</span></noscript>' : '' ),
			esc_html__( 'Save', 'ai-with-me' ),
			esc_html__( 'Saved', 'ai-with-me' )
		);
	}

	/**
	 * A one-button form for an admin-post action on one id, with its nonce. $confirm, when given, is asked on the page first:
	 * the button opens it, with the real button under it. A browser dialog sent nothing when an AI browser dismissed it (#228).
	 * Given a box row, it carries the row's pill, so the page, and an ask's Cancel link (no script), come back to it.
	 */
	public static function button( string $action, int|array $grant, string $label, string $css_class = 'button', string $confirm = '' ): void {
		$grant_id = is_array( $grant ) ? (int) $grant['grant_id'] : $grant;
		if ( '' !== $confirm ) {
			printf( '<details class="aiwm-ask"><summary class="%s">%s</summary><span class="aiwm-ask-text">%s</span> ', esc_attr( $css_class ), esc_html( $label ), esc_html( $confirm ) );
		}
		printf(
			'<form method="post" action="%s" style="display:inline"><input type="hidden" name="action" value="%s"><input type="hidden" name="grant_id" value="%d">%s',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $action ),
			(int) $grant_id,
			is_array( $grant ) ? self::app_field( $grant ) : '' // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		);
		wp_nonce_field( $action . '_' . $grant_id );
		printf( '<button type="submit" class="%s">%s</button></form> %s', esc_attr( $css_class ), esc_html( $label ), '' === $confirm ? '' : '<a class="aiwm-cancel" href="' . esc_url( is_array( $grant ) && ! empty( $grant['pill'] ) ? Menu::pill_url( $grant['pill'] ) : add_query_arg( array() ) ) . '">' . esc_html__( 'Cancel', 'ai-with-me' ) . '</a></details> ' ); // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped here.
	}

	/** The pill a box row's form came from, as a hidden field, so finish() returns to it; '' outside the box. */
	private static function app_field( array $row ): string {
		return empty( $row['pill'] ) ? '' : '<input type="hidden" name="app" value="' . esc_attr( $row['pill'] ) . '">';
	}

	public static function features_form(): void {
		printf(
			'<details class="aiwm-learn"><summary>%s</summary><p>%s</p></details><form method="post" action="%s"><input type="hidden" name="action" value="aiwm_features">',
			esc_html__( 'What switching a feature off does', 'ai-with-me' ),
			esc_html__( 'Switching a feature off stops every connected app using it at once. Switching it back on gives it back to the apps that were allowed it when they connected; any other app must connect again to get it.', 'ai-with-me' ),
			esc_url( admin_url( 'admin-post.php' ) )
		);
		wp_nonce_field( 'aiwm_features' );
		echo '<table class="form-table"><tbody>';
		foreach ( Features::all() as $f ) {
			$from = $f['core'] ? '' : sprintf(
				/* translators: 1: plugin name, 2: plugin folder or file. */
				__( 'From %1$s (%2$s).', 'ai-with-me' ),
				$f['plugin_name'],
				$f['slug']
			);
			printf(
				'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="aiwm_features[%2$s]" value="1" %3$s> %4$s</label> %5$s%6$s</td></tr>',
				esc_html( $f['label'] ),
				esc_attr( $f['id'] ),
				checked( Features::is_on( $f['id'] ), true, false ),
				esc_html( $f['consent'] ),
				esc_html( $from ),
				'publish' === $f['id'] ? ' <a href="' . esc_url( Menu::url( 'apps' ) ) . '">' . esc_html__( 'See whether each app can publish', 'ai-with-me' ) . '</a>' : ( 'settings' === $f['id'] ? ' ' . esc_html__( 'Off until you tick it. Then, under Your AI apps, an administrator can let their own app switch AI With Me\'s settings off.', 'ai-with-me' ) : '' )
			);
		}
		printf( '<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="%2$s" value="1" %3$s> %4$s</label></td></tr>', esc_html__( 'Emails', 'ai-with-me' ), esc_attr( Expiry::EMAILS ), checked( Expiry::emails_on(), true, false ), esc_html__( "Email me before an AI app's connection stops working", 'ai-with-me' ) );
		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'ai-with-me' ) );
		echo '</form>';
	}

	/** The result of the last action, from a fixed set of messages. */
	public static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, of fixed strings.
		$done = isset( $_GET['aiwm_done'] ) ? sanitize_key( $_GET['aiwm_done'] ) : '';
		$n    = isset( $_GET['aiwm_n'] ) ? absint( $_GET['aiwm_n'] ) : 0;
		// phpcs:enable
		$messages = array(
			'disconnected'      => __( 'Disconnected.', 'ai-with-me' ),
			'reconnect'         => __( "That connection is ended. Now use AI With Me in the app. If it doesn't ask you to sign in, remove and add its connector again.", 'ai-with-me' ),
			'features'          => __( 'Settings saved.', 'ai-with-me' ),
			'undone'            => __( 'Undone.', 'ai-with-me' ),
			'role'              => __( 'Saved what that app may do. It holds from its next request.', 'ai-with-me' ),
			'publishing_opened' => __( 'Publishing is on for that app.', 'ai-with-me' ),
			'publishing_closed' => __( 'Publishing is off for that app. It leaves drafts again.', 'ai-with-me' ),
			'levels'            => __( 'Saved what that app can see. It holds from its next request.', 'ai-with-me' ),
			'settings_opened'   => __( 'That app can change AI With Me\'s settings now. Each change is listed under More.', 'ai-with-me' ),
			'settings_closed'   => __( 'That app can no longer change settings.', 'ai-with-me' ),
			'note_saved'        => __( 'Note saved. Every app sees the new text from now on.', 'ai-with-me' ),
			'note_forgotten'    => __( 'Note forgotten.', 'ai-with-me' ),
			/* translators: %s: the image's title. */
			'in_use'            => sprintf( __( '%s is in use on a post, so it was not deleted. Remove it there first.', 'ai-with-me' ), 'attachment' === get_post_type( $n ) && current_user_can( 'read_post', $n ) ? get_the_title( $n ) : __( 'That image', 'ai-with-me' ) ),
		);
		if ( ! isset( $messages[ $done ] ) ) {
			return;
		}
		$scheduled = '';
		if ( $n > 0 && in_array( $done, array( 'disconnected', 'reconnect' ), true ) ) {
			/* translators: %d: how many posts. */
			$text      = sprintf( _n( '%d post it scheduled is still set to go live.', '%d posts it scheduled are still set to go live.', $n, 'ai-with-me' ), $n );
			$scheduled = sprintf( ' %s <a href="%s">%s</a>', esc_html( $text ), esc_url( Menu::url( 'more' ) . '#aiwm-publishes' ), esc_html__( 'Undo them under More.', 'ai-with-me' ) );
		} elseif ( $n > 0 && 'role' === $done ) {
			/* translators: %d: how many posts. */
			$text      = sprintf( _n( '%d post it scheduled will still publish.', '%d posts it scheduled will still publish.', $n, 'ai-with-me' ), $n );
			$scheduled = sprintf( ' %s <a href="%s">%s</a>', esc_html( $text ), esc_url( Menu::url( 'more' ) . '#aiwm-publishes' ), esc_html__( 'Undo them under More.', 'ai-with-me' ) );
		}
		printf( '<div class="notice notice-%s"><p>%s%s</p></div>', 'in_use' === $done ? 'warning' : 'success', esc_html( $messages[ $done ] ), $scheduled ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	/**
	 * Back to the page after an action, or an error page that says why: the error's own status (500 for a server
	 * error), else 403.
	 *
	 * @param true|int|WP_Error $result The action's result; an int is a count.
	 * @param string            $key    A list's key: back to it, shown in full.
	 */
	private static function finish( bool|int|WP_Error $result, string $done, string $key = '' ): void {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_die(
				esc_html( $result->get_error_message() ),
				'',
				array(
					'response'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403,
					'back_link' => true,
				)
			);
		}
		$args = array(
			'page'      => Menu::SLUG,
			'tab'       => 'features' === $done ? 'features' : ( in_array( $done, array( 'undone', 'in_use' ), true ) ? 'more' : false ), // Back to its form's tab.
			'aiwm_done' => $done,
		);
		if ( is_int( $result ) ) {
			$args['aiwm_n'] = $result;
		}
		$pill = false === $args['tab'] ? Menu::pill( wp_unslash( $_POST['app'] ?? '' ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller checked the nonce; pill() sanitizes and keeps only a listed app.
		if ( '' !== $pill ) {
			$args['app'] = $pill; // Back to the pill the action came from.
		}
		$args['all'] = '' === $key ? false : $key; // A list's own action comes back to that list, shown in full.
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . ( '' === $key || 'in_use' === $done ? '' : '#aiwm-' . $key . '-list' ) ); // A refusal opens at the top, at its notice (the designer).
		exit;
	}

	/** The live grant if the viewer may act on it: their own, or anyone's for an administrator. */
	private static function allowed( int $grant_id, int $viewer_id ): \stdClass|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grant = self::may_view( $viewer_id ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, client_id, client_name, abilities, role, memory_levels, settings_on, outside FROM %i WHERE id = %d AND revoked_at IS NULL', self::table(), $grant_id ) ) : null;
		if ( null === $grant || ( (int) $grant->user_id !== $viewer_id && ! user_can( $viewer_id, 'manage_options' ) ) ) {
			return new WP_Error( 'aiwm_no_connection', __( 'That connection does not exist or is already disconnected.', 'ai-with-me' ) );
		}
		return $grant;
	}

	private static function may_view( int $viewer_id ): bool {
		return $viewer_id >= 1 && user_can( $viewer_id, 'edit_posts' );
	}

	private static function posted_grant(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read to name the nonce action, which is checked next.
		return isset( $_POST['grant_id'] ) ? absint( $_POST['grant_id'] ) : 0;
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . 'grants';
	}
}
