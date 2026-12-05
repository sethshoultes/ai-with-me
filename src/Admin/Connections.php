<?php
/**
 * Settings > AI connections: the connected apps, disconnecting them, and the feature switches.
 *
 * Administrators see and disconnect every connection; anyone else who can edit posts sees only their own. Every
 * action checks its nonce and, server-side, that the viewer may act on that grant.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

use AIWithMe\Abilities\Publish;
use AIWithMe\Features;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Connections {

	public const SLUG = 'ai-with-me-connections';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_post_aiwm_disconnect', array( self::class, 'handle_disconnect' ) );
		add_action( 'admin_post_aiwm_disconnect_older', array( self::class, 'handle_disconnect_older' ) );
		add_action( 'admin_post_aiwm_features', array( self::class, 'handle_features' ) );
		add_action( 'admin_post_aiwm_publish_on', array( self::class, 'handle_publish_on' ) );
		add_action( 'admin_post_aiwm_publish_off', array( self::class, 'handle_publish_off' ) );
		add_action( 'admin_post_aiwm_publish_undo', array( self::class, 'handle_undo' ) );
		// On the option, not the form, so WP-CLI and any other writer clear the switches the same way.
		add_action( 'add_option_' . Features::OPTION, array( Publish::class, 'clear_switches_if_off' ) );
		add_action( 'update_option_' . Features::OPTION, array( Publish::class, 'clear_switches_if_off' ) );
		add_action( 'delete_option_' . Features::OPTION, array( Publish::class, 'clear_switches' ) );
	}

	public static function add_page(): void {
		add_options_page( __( 'AI connections', 'ai-with-me' ), __( 'AI connections', 'ai-with-me' ), 'edit_posts', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Live grants the viewer may see, newest first. older is how many of the same person's live connections from the
	 * same app name are older than this one, counted only on that app's newest, so "Disconnect older" shows there.
	 *
	 * @return list<array{grant_id: int, user_id: int, app: string, user: string, connected: string, last_used: ?string, abilities: string[], older: int}>
	 */
	public static function rows( int $viewer_id ): array {
		if ( ! self::may_view( $viewer_id ) ) {
			return array();
		}
		global $wpdb;
		$all = user_can( $viewer_id, 'manage_options' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grants = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, user_id, client_name, abilities, created_at, last_used, publish_on FROM %i WHERE revoked_at IS NULL AND (%d = 1 OR user_id = %d) ORDER BY id DESC',
				self::table(),
				(int) $all,
				$viewer_id
			)
		);
		$count  = array();
		foreach ( $grants as $g ) {
			$key           = $g->user_id . '|' . $g->client_name;
			$count[ $key ] = ( $count[ $key ] ?? 0 ) + 1;
		}
		$rows   = array();
		$seen   = array();
		$listed = array_column( Features::approvals( Features::listed() ), 'name' );
		foreach ( $grants as $g ) {
			$key          = $g->user_id . '|' . $g->client_name;
			$user         = get_userdata( (int) $g->user_id );
			$approved     = json_decode( (string) $g->abilities, true );
			$served       = is_array( $approved ) ? Features::served_names( $approved ) : array();
			$rows[]       = array(
				'grant_id'  => (int) $g->id,
				'user_id'   => (int) $g->user_id,
				'app'       => (string) $g->client_name,
				'user'      => $user ? (string) $user->display_name : '',
				'connected' => (string) $g->created_at,
				'last_used' => null === $g->last_used ? null : (string) $g->last_used,
				'abilities' => Features::for_grant( $served, $g->publish_on ),
				// Listed now but not served: a new tool, a moved one, another provider, or one turned destructive.
				// Publishing has its own line, so it is not named here.
				'reconnect' => array_values( array_diff( $listed, $served, Features::publish_tools() ) ),
				'publish'   => null !== $g->publish_on ? 'on' : ( array_intersect( Features::publish_tools(), $served ) ? 'off' : 'reconnect' ),
				'older'     => isset( $seen[ $key ] ) ? 0 : $count[ $key ] - 1,
			);
			$seen[ $key ] = true;
		}
		return $rows;
	}

	/**
	 * Revokes one grant the viewer may act on. Someone else's grant reads exactly like one that does not exist.
	 *
	 * @return true|WP_Error
	 */
	public static function disconnect( int $grant_id, int $viewer_id ): bool|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		return Tokens::revoke_grant( $grant_id ) ? true : Tokens::revoke_failed();
	}

	/**
	 * Revokes the grant owner's live grants that are older than this one and carry exactly the same app name, keeping
	 * this one. Only older ones, so a connection made after the page was shown is never caught. Returns how many, or a
	 * server_error when any of them could not be revoked (the rest are still tried).
	 */
	public static function disconnect_older( int $grant_id, int $viewer_id ): int|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$older = $wpdb->get_results( $wpdb->prepare( 'SELECT id, client_name FROM %i WHERE user_id = %d AND id < %d AND revoked_at IS NULL', self::table(), $grant->user_id, $grant_id ) );
		$n     = 0;
		$ok    = true;
		foreach ( $older as $g ) {
			// Compared in PHP: the column's collation would match names that differ only in case.
			if ( $g->client_name === $grant->client_name ) {
				$ok = Tokens::revoke_grant( (int) $g->id ) && $ok;
				++$n;
			}
		}
		return $ok ? $n : Tokens::revoke_failed();
	}

	/** On admin_post_aiwm_disconnect. */
	public static function handle_disconnect(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_disconnect_' . $id );
		$grant = self::allowed( $id, get_current_user_id() );
		$n     = is_wp_error( $grant ) ? 0 : Publish::scheduled_count( $id, (int) $grant->user_id ); // Counted before it goes.
		$r     = self::disconnect( $id, get_current_user_id() );
		self::finish( true === $r ? $n : $r, 'disconnected' );
	}

	/** On admin_post_aiwm_disconnect_older. */
	public static function handle_disconnect_older(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_disconnect_older_' . $id );
		self::finish( self::disconnect_older( $id, get_current_user_id() ), 'older' );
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
	 * Switches publishing on or off for one connection. Only its own person switches it on, and only while the feature
	 * is on site-wide, they may publish posts and the connection approved publishing when it connected. An
	 * administrator may switch anyone's off. Returns, on switching off, how many posts it still has scheduled.
	 */
	public static function set_publish( int $grant_id, int $viewer_id, bool $on ): int|WP_Error {
		$grant = self::allowed( $grant_id, $viewer_id );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		if ( $on && ( (int) $grant->user_id !== $viewer_id || ! Features::is_on( 'publish' ) || ! user_can( $viewer_id, 'publish_posts' )
			|| 'off' !== ( array_column( self::rows( $viewer_id ), 'publish', 'grant_id' )[ $grant_id ] ?? null ) ) ) {
			return new WP_Error( 'aiwm_forbidden', __( 'Publishing cannot be switched on for this connection.', 'ai-with-me' ) );
		}
		global $wpdb;
		$sql = $on
			? $wpdb->prepare( 'UPDATE %i SET publish_on = %s WHERE id = %d AND user_id = %d AND revoked_at IS NULL', self::table(), gmdate( 'Y-m-d H:i:s' ), $grant_id, $grant->user_id )
			: $wpdb->prepare( 'UPDATE %i SET publish_on = NULL WHERE id = %d AND user_id = %d', self::table(), $grant_id, $grant->user_id ); // A real NULL: null through %s would store a zero date.
		$ok  = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
		if ( false === $ok ) {
			return new WP_Error( 'aiwm_server_error', __( 'AI With Me: internal error: publishing could not be switched.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		return $on ? 0 : Publish::scheduled_count( $grant_id, (int) $grant->user_id );
	}

	/** On admin_post_aiwm_publish_on. */
	public static function handle_publish_on(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_publish_on_' . $id );
		$r = self::set_publish( $id, get_current_user_id(), true );
		self::finish( is_wp_error( $r ) ? $r : true, 'publish_on' );
	}

	/** On admin_post_aiwm_publish_off. */
	public static function handle_publish_off(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_publish_off_' . $id );
		self::finish( self::set_publish( $id, get_current_user_id(), false ), 'publish_off' );
	}

	/** On admin_post_aiwm_publish_undo. */
	public static function handle_undo(): void {
		$id = self::posted_grant();
		check_admin_referer( 'aiwm_publish_undo_' . $id );
		self::finish( Publish::undo( $id, get_current_user_id() ), 'undone' );
	}

	/** The page. */
	public static function render(): void {
		$viewer = get_current_user_id();
		if ( ! self::may_view( $viewer ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'AI connections', 'ai-with-me' ) . '</h1>';
		self::notice();
		echo '<p>' . esc_html__( 'Your AI app writes drafts by default. It publishes only when you switch publishing on for it below.', 'ai-with-me' ) . '</p>';
		printf(
			'<h2>%s</h2><p>%s <code>%s</code></p>',
			esc_html__( 'How to connect', 'ai-with-me' ),
			esc_html__( 'In your AI app, add a custom connector (MCP server) with this address, then sign in here when it asks:', 'ai-with-me' ),
			esc_html( Server::url() )
		);
		self::table_of( self::rows( $viewer ) );
		Publish::render_record( $viewer );
		if ( current_user_can( 'manage_options' ) ) {
			self::features_form();
		}
		echo '</div>';
	}

	/** @param list<array> $rows Rows as rows() returns them. */
	private static function table_of( array $rows ): void {
		echo '<h2>' . esc_html__( 'Connected apps', 'ai-with-me' ) . '</h2>';
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No AI app is connected.', 'ai-with-me' ) . '</p>';
			return;
		}
		printf(
			'<table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th></th></tr></thead><tbody>',
			esc_html__( 'App', 'ai-with-me' ),
			esc_html__( 'Person', 'ai-with-me' ),
			esc_html__( 'Connected', 'ai-with-me' ),
			esc_html__( 'Last used', 'ai-with-me' ),
			esc_html__( 'Can use', 'ai-with-me' )
		);
		$label = static fn( $name ) => wp_has_ability( $name ) ? wp_get_ability( $name )->get_label() : $name;
		foreach ( $rows as $row ) {
			$labels = array_map( $label, $row['abilities'] );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s',
				esc_html( $row['app'] ),
				esc_html( $row['user'] ),
				esc_html( self::when( $row['connected'] ) ),
				esc_html( null === $row['last_used'] ? __( 'Never', 'ai-with-me' ) : self::when( $row['last_used'] ) ),
				esc_html( array() === $labels ? __( 'Nothing switched on', 'ai-with-me' ) : implode( ', ', $labels ) )
			);
			if ( array() !== $row['reconnect'] ) {
				/* translators: %s: tool names, separated by commas. */
				$hint = sprintf( __( 'Some tools need you to connect again: %s.', 'ai-with-me' ), implode( ', ', array_map( $label, $row['reconnect'] ) ) );
				printf( '<p class="description">%s</p>', esc_html( $hint ) );
			}
			echo '</td><td>';
			self::publish_switch( $row );
			self::button( 'aiwm_disconnect', $row['grant_id'], __( 'Disconnect', 'ai-with-me' ) );
			if ( $row['older'] > 0 ) {
				/* translators: %d: how many older connections. */
				self::button( 'aiwm_disconnect_older', $row['grant_id'], sprintf( _n( 'Disconnect %d older', 'Disconnect %d older', $row['older'], 'ai-with-me' ), $row['older'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** The publish switch: shown while the feature is on and the connection's person may publish. */
	private static function publish_switch( array $row ): void {
		if ( ! Features::is_on( 'publish' ) || ! user_can( $row['user_id'], 'publish_posts' ) ) {
			return;
		}
		if ( 'on' === $row['publish'] ) {
			self::button( 'aiwm_publish_off', $row['grant_id'], __( 'Stop publishing', 'ai-with-me' ) );
		} elseif ( get_current_user_id() === $row['user_id'] && 'off' === $row['publish'] ) {
			self::button( 'aiwm_publish_on', $row['grant_id'], __( 'Let it publish', 'ai-with-me' ) );
		} elseif ( get_current_user_id() === $row['user_id'] ) {
			printf( '<p class="description">%s</p>', esc_html__( 'Connect this app again to use publishing.', 'ai-with-me' ) );
		}
	}

	/** A one-button form for an admin-post action on one id, with its nonce. */
	public static function button( string $action, int $grant_id, string $label ): void {
		printf(
			'<form method="post" action="%s" style="display:inline"><input type="hidden" name="action" value="%s"><input type="hidden" name="grant_id" value="%d">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $action ),
			(int) $grant_id
		);
		wp_nonce_field( $action . '_' . $grant_id );
		printf( '<button type="submit" class="button">%s</button></form> ', esc_html( $label ) );
	}

	private static function features_form(): void {
		printf(
			'<h2>%s</h2><p>%s</p><form method="post" action="%s"><input type="hidden" name="action" value="aiwm_features">',
			esc_html__( 'Features', 'ai-with-me' ),
			esc_html__( 'Switching a feature off stops every connected app using it at once. Switching it back on restores it for connections that had approved it.', 'ai-with-me' ),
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
				'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="aiwm_features[%2$s]" value="1" %3$s> %4$s</label> %5$s</td></tr>',
				esc_html( $f['label'] ),
				esc_attr( $f['id'] ),
				checked( Features::is_on( $f['id'] ), true, false ),
				esc_html( $f['consent'] ),
				esc_html( $from )
			);
		}
		echo '</tbody></table>';
		submit_button( __( 'Save features', 'ai-with-me' ) );
		echo '</form>';
	}

	/** The result of the last action, from a fixed set of messages. */
	private static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, of fixed strings.
		$done = isset( $_GET['aiwm_done'] ) ? sanitize_key( $_GET['aiwm_done'] ) : '';
		$n    = isset( $_GET['aiwm_n'] ) ? absint( $_GET['aiwm_n'] ) : 0;
		// phpcs:enable
		$messages = array(
			'disconnected' => __( 'Disconnected.', 'ai-with-me' ),
			/* translators: %d: how many connections. */
			'older'        => sprintf( _n( 'Disconnected %d older connection.', 'Disconnected %d older connections.', $n, 'ai-with-me' ), $n ),
			'features'     => __( 'Features saved.', 'ai-with-me' ),
			'publish_on'   => __( 'Publishing is on for that app.', 'ai-with-me' ),
			/* translators: %d: how many posts. */
			'publish_off'  => __( 'Publishing is off for that app.', 'ai-with-me' ),
			'undone'       => __( 'Undone.', 'ai-with-me' ),
		);
		if ( ! isset( $messages[ $done ] ) ) {
			return;
		}
		$scheduled = '';
		if ( $n > 0 && in_array( $done, array( 'disconnected', 'publish_off' ), true ) ) {
			/* translators: %d: how many posts. */
			$text      = sprintf( _n( '%d post it scheduled is still set to go live.', '%d posts it scheduled are still set to go live.', $n, 'ai-with-me' ), $n );
			$scheduled = sprintf( ' %s <a href="#aiwm-publishes">%s</a>', esc_html( $text ), esc_html__( 'Undo them below.', 'ai-with-me' ) );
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
			'page'      => self::SLUG,
			'aiwm_done' => $done,
		);
		if ( is_int( $result ) ) {
			$args['aiwm_n'] = $result;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** The live grant if the viewer may act on it: their own, or anyone's for an administrator. */
	private static function allowed( int $grant_id, int $viewer_id ): \stdClass|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$grant = self::may_view( $viewer_id ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, client_name FROM %i WHERE id = %d AND revoked_at IS NULL', self::table(), $grant_id ) ) : null;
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

	/** A stored UTC datetime in the site's date and time format. */
	private static function when( string $gmt ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $gmt . ' UTC' ) );
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . 'grants';
	}
}
