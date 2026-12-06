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
use AIWithMe\Features;
use AIWithMe\OAuth\Ceiling;
use AIWithMe\OAuth\Consent;
use AIWithMe\OAuth\Levels;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Connections {

	public static function register(): void {
		add_action( 'admin_post_aiwm_disconnect', array( self::class, 'handle_disconnect' ) );
		add_action( 'admin_post_aiwm_disconnect_all', array( self::class, 'handle_disconnect_all' ) );
		add_action( 'admin_post_aiwm_features', array( self::class, 'handle_features' ) );
		add_action( 'admin_post_aiwm_publish_undo', array( self::class, 'handle_undo' ) );
		add_action( 'wp_ajax_aiwm_connected', array( self::class, 'handle_connected' ) );
		add_action( 'admin_post_aiwm_role', array( self::class, 'handle_role' ) );
		add_action( 'admin_post_aiwm_levels', array( self::class, 'handle_levels' ) );
		add_action( 'admin_post_aiwm_open_publishing', array( self::class, 'handle_open_publishing' ) );
		add_action( 'admin_post_aiwm_allow_default', array( self::class, 'handle_allow_default' ) );
		add_action( 'aiwm_connect_card_roles', array( self::class, 'allow_default_cards' ) );
		// On the option, not the form, so WP-CLI and any other writer clear the switches the same way.
		add_action( 'add_option_' . Features::OPTION, array( Publish::class, 'clear_switches_if_off' ) );
		add_action( 'update_option_' . Features::OPTION, array( Publish::class, 'clear_switches_if_off' ) );
		add_action( 'delete_option_' . Features::OPTION, array( Publish::class, 'clear_switches' ) );
	}

	/**
	 * The viewer's live connections (everyone's, for an administrator), one row per person and app name, newest first.
	 *
	 * Every control acts on exactly what it shows, down to the grant, so each live grant is its own row: its id, tools,
	 * role, levels, use and gate, opens (Let it publish could open it), and count, how many of its client's live grants
	 * are no newer than it (what its Disconnect revokes). A name row is the newest grant of that name, plus grants (that
	 * one first, then every older grant of the name, shown folded) and total, how many grants "Disconnect all" removes.
	 *
	 * @return list<array{grant_id: int, user_id: int, app: string, user: string, client: string, connected: string, last_used: ?string, abilities: string[], role: string, gate: bool, opens: bool, reconnect: string[], count: int, grants: list<array>, total: int}>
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
				'SELECT id, user_id, client_id, client_name, abilities, created_at, last_used, publish_on, role, memory_levels FROM %i WHERE revoked_at IS NULL AND (%d = 1 OR user_id = %d) ORDER BY id DESC',
				self::table(),
				(int) $all,
				$viewer_id
			)
		);
		$rows    = array();
		$clients = array();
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
				'abilities' => Features::for_grant( $served, Ceiling::can_publish( (string) $g->role ) ? $g->publish_on : null ),
				'role'      => (string) $g->role,
				'memory'    => Levels::holds_memory( $approved ),
				'levels'    => Levels::decode( $g->memory_levels ),
				'gate'      => null !== $g->publish_on,
				'opens'     => Ceiling::can_publish( (string) $g->role ),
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
		return $ok ? count( $ids ) : Tokens::revoke_failed();
	}

	/** On admin_post_aiwm_disconnect: one client. */
	public static function handle_disconnect(): void {
		self::disconnect_posted( 'aiwm_disconnect', false );
	}

	/** On admin_post_aiwm_disconnect_all: every client of that name. */
	public static function handle_disconnect_all(): void {
		self::disconnect_posted( 'aiwm_disconnect_all', true );
	}

	/** Checks the action's nonce, disconnects, and redirects with how many posts it still has scheduled. */
	private static function disconnect_posted( string $action, bool $by_name ): void {
		$id = self::posted_grant();
		check_admin_referer( $action . '_' . $id );
		$grant = self::allowed( $id, get_current_user_id() );
		$n     = 0;
		foreach ( is_wp_error( $grant ) ? array() : self::ids( $grant, $by_name ) as $g ) {
			$n += Publish::scheduled_count( $g, (int) $grant->user_id ); // Counted before they go.
		}
		$r = self::disconnect( $id, get_current_user_id(), $by_name );
		self::finish( is_wp_error( $r ) ? $r : $n, 'disconnected' );
	}

	/** On admin_post_aiwm_features: every registered feature gets an explicit switch, on where its box was ticked. */
	public static function handle_features(): void {
		check_admin_referer( 'aiwm_features' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::finish( new WP_Error( 'aiwm_forbidden', __( 'Only an administrator can switch features.', 'ai-with-me' ) ), 'features' );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only its keys are compared with feature ids.
		$ticked   = isset( $_POST['aiwm_features'] ) && is_array( $_POST['aiwm_features'] ) ? wp_unslash( $_POST['aiwm_features'] ) : array();
		$switches = get_option( Features::OPTION, array() );
		$switches = is_array( $switches ) ? $switches : array();
		foreach ( Features::all() as $f ) {
			$switches[ Features::switch_key( $f['id'] ) ] = isset( $ticked[ $f['id'] ] );
		}
		update_option( Features::OPTION, $switches );
		self::finish( true, 'features' );
	}

	/**
	 * Sets what one grant may do: exactly that one, as its row shows it. Its own person, or an administrator, may set it,
	 * and never above what the person themselves may do. It holds from the connection's next tool call. Lowered to one
	 * that cannot publish, it returns how many posts it scheduled that will still go live: they are left as they are.
	 *
	 * The internal publish gate (publish_on) moves in the same UPDATE: a role without publish_posts closes it. It opens
	 * only when the person themselves raises their own grant from a role without publish_posts to one with it, while
	 * publishing is on site-wide. A save between publishing roles leaves it as it was; open_publishing() is the
	 * deliberate way. A publish needs the gate AND the ceiling.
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
		$open = (int) $grant->user_id === $viewer_id && Features::is_on( 'publish' ) && ! Ceiling::can_publish( (string) $grant->role );
		$gate = ! Ceiling::can_publish( $role ) ? 'NULL' : ( $open ? 'COALESCE(publish_on, UTC_TIMESTAMP())' : 'publish_on' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $gate is one of three fixed strings.
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE %i SET role = %s, publish_on = {$gate} WHERE id = %d AND user_id = %d AND revoked_at IS NULL", self::table(), $role, $grant->id, $grant->user_id ) );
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
		$levels = Consent::posted_levels( $levels );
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

	/**
	 * Saves the viewer's own default for the Allow screen. Never above their own role.
	 *
	 * @param mixed $role The ceiling asked for, as posted.
	 * @return true|WP_Error
	 */
	public static function set_allow_default( int $viewer_id, mixed $role ): bool|WP_Error {
		if ( ! self::may_view( $viewer_id ) || ! Ceiling::allows( $viewer_id, $role ) ) {
			return new WP_Error( 'aiwm_forbidden', __( 'That is not something an app can be allowed: it is above what you may do.', 'ai-with-me' ) );
		}
		// false also means "unchanged", so it is read back rather than trusted.
		update_user_meta( $viewer_id, Ceiling::DEFAULT_META, $role );
		if ( get_user_meta( $viewer_id, Ceiling::DEFAULT_META, true ) !== $role ) {
			return new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: the default could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/** On admin_post_aiwm_allow_default. */
	public static function handle_allow_default(): void {
		check_admin_referer( 'aiwm_allow_default' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared exactly with the four ceilings.
		$role = isset( $_POST['role'] ) && is_string( $_POST['role'] ) ? wp_unslash( $_POST['role'] ) : null;
		self::finish( self::set_allow_default( get_current_user_id(), $role ), 'allow_default' );
	}

	/**
	 * On aiwm_connect_card_roles: the four ceilings as cards, the viewer's Allow-screen default checked. Each card is a
	 * submit button, so a click saves with no script; one above the viewer's own role is disabled.
	 */
	public static function allow_default_cards(): void {
		$viewer = get_current_user_id();
		if ( ! self::may_view( $viewer ) ) {
			return;
		}
		$cards  = array(
			'drafts'        => array( __( 'Drafts only', 'ai-with-me' ), __( 'Writes drafts you publish', 'ai-with-me' ) ),
			'author'        => array( __( 'Author', 'ai-with-me' ), __( 'Writes its own posts; publishing is a switch you turn on', 'ai-with-me' ) ),
			'editor'        => array( __( 'Editor', 'ai-with-me' ), __( 'Edits any post or page', 'ai-with-me' ) ),
			'administrator' => array( __( 'Administrator', 'ai-with-me' ), __( 'Everything you can do', 'ai-with-me' ) ),
		);
		$picked = Ceiling::preselect( $viewer );
		printf(
			'<style>.aiwm-roles{display:flex;gap:8px;flex-wrap:wrap}.aiwm-roles button{display:flex;flex-direction:column;gap:2px;text-align:left;min-height:56px;padding:10px 14px;border-radius:12px;font-size:14px;border:1px solid #d2d2d7;background:#fff;color:#1d1d1f;cursor:pointer}'
			. '.aiwm-roles button[aria-checked=true]{border-color:#0071e3;background:#e8f2fc}.aiwm-roles button:disabled{opacity:.5;cursor:not-allowed}.aiwm-roles .w{font-size:13px;opacity:.85}</style>'
			. '<form method="post" action="%s"><input type="hidden" name="action" value="aiwm_allow_default"><p><strong>%s</strong></p><div class="aiwm-roles" role="radiogroup" aria-label="%s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html__( 'When it asks you to Allow, this app may:', 'ai-with-me' ),
			esc_attr__( 'What this app may do', 'ai-with-me' )
		);
		wp_nonce_field( 'aiwm_allow_default' );
		foreach ( $cards as $role => $text ) {
			printf(
				'<button type="submit" name="role" value="%s" role="radio" aria-checked="%s"%s><span style="font-weight:600">%s</span><span class="w">%s</span></button>',
				esc_attr( $role ),
				$picked === $role ? 'true' : 'false',
				disabled( ! Ceiling::allows( $viewer, $role ), true, false ),
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
		}
		echo '</div></form>';
	}

	/** On admin_post_aiwm_publish_undo. */
	public static function handle_undo(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_publish_undo_' . $id );
		self::finish( Publish::undo( $id, get_current_user_id() ), 'undone' );
	}

	/** Whether the viewer has a live connection; for an administrator, whether anyone has. */
	public static function has_live( int $viewer_id ): bool {
		if ( ! self::may_view( $viewer_id ) ) {
			return false;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE revoked_at IS NULL AND (%d = 1 OR user_id = %d) LIMIT 1', self::table(), (int) user_can( $viewer_id, 'manage_options' ), $viewer_id ) );
	}

	/** On wp_ajax_aiwm_connected: the first-run page asks this every few seconds, and moves on once it says true. */
	public static function handle_connected(): void {
		check_ajax_referer( 'aiwm_connected' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( array( 'connected' => self::has_live( get_current_user_id() ) ) );
	}

	/** "Last used today", "Last used 3 days ago", or "Never used", in the site's time zone. */
	public static function last_used( ?string $gmt ): string {
		if ( null === $gmt ) {
			return __( 'Never used', 'ai-with-me' );
		}
		$days = intdiv( (int) strtotime( wp_date( 'Y-m-d' ) ) - (int) strtotime( (string) wp_date( 'Y-m-d', (int) strtotime( $gmt . ' UTC' ) ) ), DAY_IN_SECONDS );
		/* translators: %d: how many days. */
		return $days <= 0 ? __( 'Last used today', 'ai-with-me' ) : sprintf( _n( 'Last used %d day ago', 'Last used %d days ago', $days, 'ai-with-me' ), $days );
	}

	/** The row's controls, escaped: May do, Can see and where publishing stands, for a $row as rows() returns it. */
	public static function row_controls( array $row ): string {
		ob_start();
		self::role_select( $row );
		if ( $row['memory'] && Features::is_on( 'memory' ) ) {
			self::levels_ticks( $row );
		} elseif ( Features::is_on( 'memory' ) ) {
			printf( '<span class="description aiwm-why">%s</span> ', esc_html__( "Can't use notes: it wasn't given memory when it connected. Connect it again to add it.", 'ai-with-me' ) );
		}
		// Every row says where publishing stands, and why when it can't; only its own person may let it publish.
		if ( Features::is_on( 'publish' ) ) {
			// Short, on every row; the intro's Learn more says why once (#175, the lead's call).
			$can = $row['opens'] && user_can( $row['user_id'], 'publish_posts' );
			printf( '<span class="description aiwm-publishing">%s', esc_html( $can && $row['gate'] ? __( 'Can publish', 'ai-with-me' ) : __( "Can't publish yet", 'ai-with-me' ) ) );
			if ( $can && ! $row['gate'] && get_current_user_id() === $row['user_id'] ) {
				echo ' ';
				self::button( 'aiwm_open_publishing', $row['grant_id'], __( 'Let it publish', 'ai-with-me' ), 'aiwm-text-button' );
			}
			echo '</span> ';
		}
		return (string) ob_get_clean();
	}

	/** A Reconnect link to the Connect card, picking that app's pill, naming the tools a reconnect would add; else ''. */
	public static function reconnect_link( array $row ): string {
		if ( array() === $row['reconnect'] ) {
			return '';
		}
		$slug = array_search( strtolower( $row['app'] ), array_map( 'strtolower', array_column( Steps::apps(), 'name' ) ), true );
		return sprintf(
			'<a href="#connect" class="aiwm-reconnect" data-aiwm-reconnect="%s" title="%s">%s</a>',
			esc_attr( false === $slug ? '' : (string) array_keys( Steps::apps() )[ $slug ] ),
			esc_attr( sprintf( /* translators: %s: the tools' names, as a list. */ __( 'It connected before these tools existed: %s. Connect it again to add them.', 'ai-with-me' ), wp_sprintf( '%l', array_map( fn( $n ) => wp_has_ability( $n ) ? wp_get_ability( $n )->get_label() : $n, $row['reconnect'] ) ) ) ),
			/* translators: %s: an AI app's name. */
			esc_html( sprintf( __( 'Reconnect %s', 'ai-with-me' ), $row['app'] ) )
		);
	}

	/**
	 * Disconnect for a grant's row, escaped: it revokes that client's grants up to this one, so the browser asks first,
	 * with the count when that is more than one.
	 */
	public static function disconnect_button( array $row ): string {
		$ask = $row['count'] > 1
			/* translators: 1: how many connections, 2: an AI app's name. */
			? sprintf( __( 'Disconnect %1$d %2$s connections? This one shares its app registration with the others.', 'ai-with-me' ), $row['count'], $row['app'] )
			/* translators: %s: an AI app's name. */
			: sprintf( __( 'Disconnect %s?', 'ai-with-me' ), $row['app'] );
		ob_start();
		self::button( 'aiwm_disconnect', $row['grant_id'], __( 'Disconnect', 'ai-with-me' ), 'aiwm-text-button', $ask );
		return (string) ob_get_clean();
	}

	/**
	 * "Disconnect all <name>" for a name row with more than one client, escaped; '' otherwise. It asks first, with the
	 * count of connections that go.
	 */
	public static function disconnect_all_button( array $row ): string {
		if ( $row['total'] < 2 ) {
			return '';
		}
		ob_start();
		self::button(
			'aiwm_disconnect_all',
			$row['grant_id'],
			/* translators: %s: an AI app's name. */
			sprintf( __( 'Disconnect all %s', 'ai-with-me' ), $row['app'] ),
			'aiwm-text-button',
			/* translators: 1: how many connections, 2: an AI app's name. */
			sprintf( __( 'Disconnect all %1$d %2$s connections?', 'ai-with-me' ), $row['total'], $row['app'] )
		);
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
			'<form method="post" action="%s" class="aiwm-role" data-aiwm-role style="display:inline"><input type="hidden" name="action" value="aiwm_role"><input type="hidden" name="grant_id" value="%d"><label for="%s">%s</label> <select id="%s" name="role">',
			esc_url( admin_url( 'admin-post.php' ) ),
			(int) $row['grant_id'],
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
		// admin.js saves on change; without a script the form submits with this button.
		printf(
			' <noscript><button type="submit" class="aiwm-text-button">%s</button></noscript><span class="aiwm-saved" role="status" hidden>&#10003; %s</span></form> ',
			esc_html__( 'Save', 'ai-with-me' ),
			esc_html__( 'Saved', 'ai-with-me' )
		);
	}

	/** "Can see": the connection's memory levels as ticks in their own form, saved on change by admin.js. */
	private static function levels_ticks( array $row ): void {
		printf(
			'<form method="post" action="%s" class="aiwm-levels" data-aiwm-role data-aiwm-none="%s"><input type="hidden" name="action" value="aiwm_levels"><input type="hidden" name="grant_id" value="%d"><span>%s</span><span class="aiwm-ticks">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( Consent::no_levels() ),
			(int) $row['grant_id'],
			esc_html__( 'Uses notes. Can see', 'ai-with-me' )
		);
		foreach ( Levels::labels() as $level => $label ) {
			$held = in_array( $level, $row['levels'], true );
			// Someone else's connection: a held level can be unticked, one it lacks cannot be ticked.
			printf( '<label><input type="checkbox" name="levels[]" value="%s"%s%s> %s</label>', esc_attr( $level ), checked( $held, true, false ), disabled( ! $held && get_current_user_id() !== $row['user_id'], true, false ), esc_html( $label ) );
		}
		wp_nonce_field( 'aiwm_levels_' . $row['grant_id'] );
		printf(
			'</span>%s <noscript><button type="submit" class="aiwm-text-button">%s</button></noscript><span class="aiwm-saved" role="status" hidden>&#10003; %s</span><span class="aiwm-refused" role="alert" hidden></span></form> ',
			get_current_user_id() !== $row['user_id'] && array_diff( array_keys( Levels::labels() ), $row['levels'] ) ? '<span class="aiwm-levels-why">' . esc_html( sprintf( /* translators: %s: the person the app acts as. */ count( $row['levels'] ) < 2 ? __( 'Only %s can tick a greyed box.', 'ai-with-me' ) : __( 'Only %s can tick a greyed box. You can untick a ticked one.', 'ai-with-me' ), $row['user'] ) ) . '</span>' : '',
			esc_html__( 'Save', 'ai-with-me' ),
			esc_html__( 'Saved', 'ai-with-me' )
		);
	}

	/** A one-button form for an admin-post action on one id, with its nonce; $confirm, when given, is asked first. */
	public static function button( string $action, int $grant_id, string $label, string $css_class = 'button', string $confirm = '' ): void {
		printf(
			'<form method="post" action="%s" style="display:inline"%s><input type="hidden" name="action" value="%s"><input type="hidden" name="grant_id" value="%d">',
			esc_url( admin_url( 'admin-post.php' ) ),
			'' === $confirm ? '' : ' data-aiwm-confirm="' . esc_attr( $confirm ) . '"',
			esc_attr( $action ),
			(int) $grant_id
		);
		wp_nonce_field( $action . '_' . $grant_id );
		printf( '<button type="submit" class="%s">%s</button></form> ', esc_attr( $css_class ), esc_html( $label ) );
	}

	public static function features_form(): void {
		printf(
			'<p>%s</p><form method="post" action="%s"><input type="hidden" name="action" value="aiwm_features">',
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
				'publish' === $f['id'] ? ' <a href="#aiwm-apps">' . esc_html__( 'See whether each app can publish', 'ai-with-me' ) . '</a>' : ''
			);
		}
		echo '</tbody></table>';
		submit_button( __( 'Save features', 'ai-with-me' ) );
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
			'features'          => __( 'Features saved.', 'ai-with-me' ),
			'undone'            => __( 'Undone.', 'ai-with-me' ),
			'role'              => __( 'Saved what that app may do. It holds from its next request.', 'ai-with-me' ),
			'publishing_opened' => __( 'Publishing is on for that app.', 'ai-with-me' ),
			'levels'            => __( 'Saved what that app can see. It holds from its next request.', 'ai-with-me' ),
			'allow_default'     => __( 'Saved. The Allow screen will start from that choice.', 'ai-with-me' ),
		);
		if ( ! isset( $messages[ $done ] ) ) {
			return;
		}
		$scheduled = '';
		if ( $n > 0 && 'disconnected' === $done ) {
			/* translators: %d: how many posts. */
			$text      = sprintf( _n( '%d post it scheduled is still set to go live.', '%d posts it scheduled are still set to go live.', $n, 'ai-with-me' ), $n );
			$scheduled = sprintf( ' %s <a href="#aiwm-publishes">%s</a>', esc_html( $text ), esc_html__( 'Undo them below.', 'ai-with-me' ) );
		} elseif ( $n > 0 && 'role' === $done ) {
			/* translators: %d: how many posts. */
			$text      = sprintf( _n( '%d post it scheduled will still publish.', '%d posts it scheduled will still publish.', $n, 'ai-with-me' ), $n );
			$scheduled = sprintf( ' %s <a href="#aiwm-publishes">%s</a>', esc_html( $text ), esc_html__( 'Undo them under Published by AI apps.', 'ai-with-me' ) );
		}
		printf( '<div class="notice notice-success"><p>%s%s</p></div>', esc_html( $messages[ $done ] ), $scheduled ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	/**
	 * Back to the page after an action, or an error page that says why: the error's own status (500 for a server
	 * error), else 403.
	 *
	 * @param true|int|WP_Error $result The action's result; an int is a count.
	 */
	private static function finish( bool|int|WP_Error $result, string $done ): void {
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
			'aiwm_done' => $done,
		);
		if ( is_int( $result ) ) {
			$args['aiwm_n'] = $result;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** The live grant if the viewer may act on it: their own, or anyone's for an administrator. */
	private static function allowed( int $grant_id, int $viewer_id ): \stdClass|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grant = self::may_view( $viewer_id ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, client_id, client_name, role, memory_levels FROM %i WHERE id = %d AND revoked_at IS NULL', self::table(), $grant_id ) ) : null;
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
