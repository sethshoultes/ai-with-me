<?php
/**
 * The publish feature (#82): publish, schedule and unpublish a post, for a connection whose person switched publishing
 * on for it, recorded with an undo on AI With Me.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Menu;
use AIWithMe\Admin\Table;
use AIWithMe\Connection;
use AIWithMe\Features;
use AIWithMe\Plugin;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Publish {

	public const PUBLISH_NAME   = 'ai-with-me/publish-post';
	public const UNPUBLISH_NAME = 'ai-with-me/unpublish-post';

	/** How far ahead a schedule must be, and how far ahead a scheduled date must still be for an undo to restore it. */
	private const LEAD = 2 * MINUTE_IN_SECONDS;

	/** How long a publish stays on the screen with its undo. */
	private const KEEP = 30 * DAY_IN_SECONDS;

	/**
	 * @param array<string,mixed>|null $input Ability input: post_id, and at (UTC Y-m-d H:i:s) to schedule.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function publish( ?array $input = null ): array|WP_Error {
		$input = $input ?? array();
		$at    = null;
		if ( isset( $input['at'] ) ) {
			$d = is_string( $input['at'] ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $input['at'], new \DateTimeZone( 'UTC' ) ) : false;
			if ( false === $d || $d->format( 'Y-m-d H:i:s' ) !== $input['at'] || $d->getTimestamp() < time() + self::LEAD ) {
				return new WP_Error( 'invalid_input', __( 'at must be a UTC time (Y-m-d H:i:s) at least 2 minutes from now.', 'ai-with-me' ), array( 'status' => 400 ) );
			}
			$at = $input['at'];
		}
		$change = null === $at ? array( 'post_status' => 'publish' ) : array(
			'post_status'   => 'future',
			'post_date_gmt' => $at,
			'post_date'     => get_date_from_gmt( $at ),
			'edit_date'     => true,
		);
		return self::act( self::PUBLISH_NAME, $input['post_id'] ?? null, $change, array( 'draft', 'pending' ) );
	}

	/**
	 * @param array<string,mixed>|null $input Ability input: post_id.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function unpublish( ?array $input = null ): array|WP_Error {
		return self::act( self::UNPUBLISH_NAME, ( $input ?? array() )['post_id'] ?? null, array( 'post_status' => 'draft' ), array( 'publish', 'future' ) );
	}

	/**
	 * Every check, in order, whoever called: the connection, publish_posts and the switch, the post, its type and status
	 * and the v1 reach; capabilities again right before the write. Then the record and the write.
	 *
	 * @param string[] $from The statuses this tool changes.
	 */
	private static function act( string $tool, mixed $raw_id, array $change, array $from ): array|WP_Error {
		$grant = self::grant( $tool );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}
		$id = Write::id( $raw_id );
		if ( 0 === $id || ! get_post( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return Write::not_found();
		}
		$p = get_post( $id );
		if ( 'draft' === $change['post_status'] ? ! self::published_by( $grant, $id ) : (int) $p->post_author !== $grant->user_id ) {
			return self::refuse( $p, 'draft' === $change['post_status'] ? __( 'This app can only unpublish posts it published in the last 30 days.', 'ai-with-me' ) : __( 'This app can only publish posts by the person it signs in as.', 'ai-with-me' ) );
		}
		if ( 'post' !== $p->post_type || '' !== $p->post_password || ! in_array( $p->post_status, $from, true ) ) {
			return self::refuse( $p, __( 'Only a draft or pending post can be published here, and only a live or scheduled one unpublished. Private and password-protected posts stay as they are.', 'ai-with-me' ) );
		}
		return self::write( $p, $change, $grant );
	}

	/** The live grant that signed this call in, with publishing switched on for it and the tool still approved. */
	private static function grant( string $tool ): \stdClass|WP_Error {
		global $wpdb;
		$c = Connection::current();
		if ( null !== $c && ! current_user_can( 'publish_posts' ) ) { // Before the switch: a demoted person's row has no Let it publish (#352).
			return new WP_Error( 'cannot_publish', __( 'The person this app signs in as may not publish posts on this site.', 'ai-with-me' ), array( 'status' => 403 ) );
		}
		$g        = null === $c || ! Features::is_on( 'publish' ) ? null : $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT id, user_id, client_name, abilities FROM %i WHERE id = %d AND user_id = %d AND revoked_at IS NULL AND publish_on IS NOT NULL', self::table( 'grants' ), $c['grant_id'], get_current_user_id() )
		);
		$approved = null === $g ? null : json_decode( (string) $g->abilities, true );
		if ( ! is_array( $approved ) || ! in_array( $tool, Features::served_names( $approved ), true ) ) {
			return new WP_Error( 'publishing_off', __( 'Publishing is off for this app. The person it signs in as can press Let it publish on its row in WordPress, under AI With Me, Your AI apps.', 'ai-with-me' ), array( 'status' => 403 ) );
		}
		return (object) array(
			'id'          => (int) $g->id,
			'user_id'     => (int) $g->user_id,
			'client_name' => (string) $g->client_name,
		);
	}

	/** Whether this connection published or scheduled post $id, and that is not undone. */
	private static function published_by( object $grant, int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE grant_id = %d AND user_id = %d AND post_id = %d AND to_status IN ('publish', 'future') AND done_at IS NOT NULL AND undone_at IS NULL LIMIT 1", self::table( 'publishes' ), $grant->id, $grant->user_id, $id ) );
	}

	/** A refusal that names the reason and the post's edit link, in the message too, since the adapter passes on only that. */
	private static function refuse( WP_Post $p, string $why ): WP_Error {
		$link = get_edit_post_link( $p->ID, 'raw' );
		/* translators: 1: the reason, 2: the post's edit link. */
		return new WP_Error( 'edit_in_wordpress', $link ? sprintf( __( '%1$s Open it in WordPress: %2$s', 'ai-with-me' ), $why, $link ) : $why, array( 'edit_link' => $link ? $link : null ) );
	}

	/**
	 * The record first, pending; then the change; then the post read back, its real status and date stored and the
	 * record marked done. A failed change deletes the record, and a record that cannot be written changes nothing.
	 */
	private static function write( WP_Post $p, array $change, object $grant ): array|WP_Error {
		global $wpdb;
		if ( ! current_user_can( 'publish_posts' ) || ! current_user_can( 'edit_post', $p->ID ) ) {
			return Write::not_found();
		}
		$t  = self::table( 'publishes' );
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t,
			array(
				'grant_id'    => $grant->id,
				'client_name' => $grant->client_name,
				'user_id'     => $grant->user_id,
				'post_id'     => $p->ID,
				'action'      => 'draft' === $change['post_status'] ? 'unpublish' : 'publish',
				'from_status' => $p->post_status,
				'to_status'   => $change['post_status'],
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $ok ) {
			return new WP_Error( 'record_failed', __( 'Nothing was changed: this could not be recorded on the site.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$row  = (int) $wpdb->insert_id;
		$done = wp_update_post( wp_slash( $change + array( 'ID' => $p->ID ) ), true );
		if ( is_wp_error( $done ) || 0 === $done ) {
			$wpdb->delete( $t, array( 'id' => $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return is_wp_error( $done ) ? $done : new WP_Error( 'update_failed', __( 'The post could not be changed.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		clean_post_cache( $p->ID );
		$fresh = get_post( $p->ID );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t,
			array(
				'action'    => array(
					'future' => 'schedule',
					'draft'  => 'unpublish',
				)[ $fresh->post_status ] ?? 'publish',
				'to_status' => $fresh->post_status,
				'at'        => 'future' === $fresh->post_status ? $fresh->post_date_gmt : null,
				'done_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $row )
		);
		$next = array(
			'publish' => __( 'It is live. The person can undo it in WordPress, under AI With Me.', 'ai-with-me' ),
			'future'  => __( 'It is scheduled for date_gmt. The person can undo it in WordPress, under AI With Me.', 'ai-with-me' ),
		);
		return Posts::shape( $fresh, false ) + array( 'next_step' => $next[ $fresh->post_status ] ?? __( 'It is a draft again.', 'ai-with-me' ) );
	}

	/** How many posts this connection scheduled that are still set to go live. */
	public static function scheduled_count( int $grant_id, int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT r.post_id) FROM %i r JOIN %i p ON p.ID = r.post_id WHERE r.grant_id = %d AND r.user_id = %d AND r.to_status = 'future' AND r.done_at IS NOT NULL AND r.undone_at IS NULL AND p.post_status = 'future'", self::table( 'publishes' ), $wpdb->posts, $grant_id, $user_id ) );
	}

	/**
	 * The record rows $viewer may see from the last 30 days, newest first: their own, or all for an administrator.
	 * A pending row shows once it is a minute old, as not confirmed. A schedule's 30 days count from its time.
	 */
	public static function rows( int $viewer ): array {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - self::KEEP );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE (%d = 1 OR user_id = %d) AND (done_at IS NOT NULL OR created_at < %s) AND (created_at >= %s OR (to_status = 'future' AND at >= %s)) ORDER BY id DESC",
				self::table( 'publishes' ),
				(int) user_can( $viewer, 'manage_options' ),
				$viewer,
				gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
				$since,
				$since
			)
		);
	}

	/** The record on the connections screen. Every value is escaped: the app's name is the app's own choice. */
	public static function render_record( int $viewer ): void {
		$rows = self::rows( $viewer );
		if ( array() === $rows ) {
			return;
		}
		$cells = array();
		foreach ( $rows as $r ) {
			$what = array(
				'publish' => __( 'Published', 'ai-with-me' ),
				'future'  => __( 'Scheduled', 'ai-with-me' ),
				'draft'   => __( 'Unpublished', 'ai-with-me' ),
			)[ $r->to_status ] ?? $r->to_status;
			$user = get_userdata( (int) $r->user_id );
			ob_start();
			if ( null !== $r->undone_at ) {
				esc_html_e( 'Undone', 'ai-with-me' );
			} elseif ( self::unchanged( $r ) ) {
				Connections::button( 'aiwm_publish_undo', (int) $r->id, __( 'Undo', 'ai-with-me' ) );
			} else {
				esc_html_e( 'Changed since', 'ai-with-me' ); // As the settings list says it (#335): no Undo that can only fail.
			}
			/* translators: 1: the app's own name for itself, 2: the person it acts as. */
			$by      = $user ? sprintf( __( '%1$s, as %2$s', 'ai-with-me' ), $r->client_name, $user->display_name ) : $r->client_name;
			$cells[] = array( esc_html( get_the_title( (int) $r->post_id ) ) . '<span class="aiwm-muted">' . esc_html( $by ) . '</span>', esc_html( $what . ( null === $r->done_at ? ' ' . __( '(not confirmed)', 'ai-with-me' ) : '' ) ), '<span class="aiwm-muted">' . esc_html( Menu::when( null !== $r->at ? $r->at : $r->created_at ) ) . '</span>', (string) ob_get_clean() );
		}
		/* translators: %s: how many posts AI apps published, scheduled or unpublished. */
		printf( '<h2 id="aiwm-publishes">%s</h2><p>%s</p>', esc_html( sprintf( __( 'Published by AI apps (%s)', 'ai-with-me' ), number_format_i18n( count( $rows ) ) ) ), esc_html__( 'Undo puts a post back as it was. It cannot recall what publishing already sent out, such as feeds, pingbacks and emails. Undoing an unpublish publishes the post again, so those go out again.', 'ai-with-me' ) );
		echo Table::render( 'publishes', array( __( 'Post', 'ai-with-me' ), __( 'What', 'ai-with-me' ), __( 'When', 'ai-with-me' ), '' ), $cells, Menu::url( 'more' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
	}

	/** Whether a recorded post is as the app left it: there, in the status it set (a schedule that went live at its time counts). */
	private static function unchanged( object $r ): bool {
		$p = get_post( (int) $r->post_id );
		return null !== $p && ( $p->post_status === $r->to_status || ( 'future' === $r->to_status && 'publish' === $p->post_status && $p->post_date_gmt === $r->at ) );
	}

	/**
	 * Puts a recorded post back to its earlier status, if it is unchanged since (a schedule that went live at its time
	 * counts as unchanged), $viewer may edit it, and may publish when the earlier status was live or scheduled. A
	 * schedule is restored only while the post's own date is still ahead, or WordPress would publish it at once.
	 */
	public static function undo( int $row_id, int $viewer ): bool|WP_Error {
		$r = null;
		foreach ( self::rows( $viewer ) as $row ) {
			$r = (int) $row->id === $row_id && null === $row->undone_at ? $row : $r;
		}
		$p       = null === $r ? null : get_post( (int) $r->post_id );
		$changed = new WP_Error( 'aiwm_changed', __( 'This post has changed since; open it in WordPress instead.', 'ai-with-me' ) );
		if ( null === $p ) {
			return null === $r ? new WP_Error( 'aiwm_no_record', __( 'That record does not exist or is already undone.', 'ai-with-me' ) ) : $changed;
		}
		$same = self::unchanged( $r );
		$live = in_array( $r->from_status, array( 'publish', 'future' ), true );
		if ( ! $same || ! user_can( $viewer, 'edit_post', $p->ID ) || ( $live && ! user_can( $viewer, 'publish_posts' ) )
			|| ( 'future' === $r->from_status && strtotime( $p->post_date_gmt . ' UTC' ) < time() + self::LEAD ) ) {
			return $changed;
		}
		$back = array(
			'ID'          => $p->ID,
			'post_status' => $r->from_status,
		);
		if ( 'future' === $r->from_status ) {
			$back += array(
				'post_date'     => $p->post_date,
				'post_date_gmt' => $p->post_date_gmt,
				'edit_date'     => true,
			);
		}
		$done = wp_update_post( wp_slash( $back ), true );
		if ( is_wp_error( $done ) || 0 === $done ) {
			return is_wp_error( $done ) ? $done : new WP_Error( 'update_failed', __( 'The post could not be changed.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		global $wpdb;
		$wpdb->update( self::table( 'publishes' ), array( 'undone_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * On any write of the feature switches: publishing off site-wide clears every connection's switch, and so does
	 * switching it back on, so a switch left by an earlier write that skipped this (0.3.0's WP-CLI path) never revives.
	 *
	 * @param mixed $old The option's value before an update; the option name on an add.
	 */
	public static function clear_switches_if_off( mixed $old = null ): void {
		$was_off = is_array( $old ) && false === ( $old[ Features::switch_key( 'publish' ) ] ?? true );
		if ( $was_off || ! Features::is_on( 'publish' ) ) {
			self::clear_switches();
		}
	}

	/** Clears every connection's switch; also on deleting the option, which resets every feature to its default. */
	public static function clear_switches(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_on = NULL WHERE publish_on IS NOT NULL', self::table( 'grants' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Daily: deletes undone rows and rows 30 days past their time (a schedule's, else when made). A deleted user's rows
	 * stay until then, so an administrator keeps the record and undo of what that user's app still has going live.
	 */
	public static function purge(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE undone_at IS NOT NULL OR COALESCE(at, created_at) < %s', self::table( 'publishes' ), gmdate( 'Y-m-d H:i:s', time() - self::KEEP ) ) );
	}

	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . $name;
	}
}
