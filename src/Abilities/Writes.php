<?php
/**
 * What AI apps change besides publishing (#344): a draft made, a draft edited, an image added, categories and tags set.
 * One row per write, made before the write, so no AI app's write goes unrecorded. More lists it (Admin\Menu).
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Connection;
use AIWithMe\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Writes {

	/** How long rows are kept: the publish record's 30 days. */
	public const KEEP = 30 * DAY_IN_SECONDS;

	/** $callback as an ability's execute_callback that records an app's write of kind $action (create, edit, image, terms). */
	public static function wrap( string $action, callable $callback ): \Closure {
		return static fn( ?array $input = null ): mixed => self::around( $action, $input ?? array(), $callback );
	}

	/** For a call signed in through a connection: a pending row, the write, then the row done with its post, or gone if refused. */
	private static function around( string $action, array $input, callable $callback ): mixed {
		global $wpdb;
		$c = Connection::current();
		if ( null === $c ) {
			return $callback( $input ); // In-process, no app: nothing to record.
		}
		$post  = is_numeric( $input['post_id'] ?? null ) ? (int) $input['post_id'] : 0;
		$prior = self::prior( $action, $post );
		if ( ! $wpdb->query( $wpdb->prepare( "INSERT INTO %i (grant_id, client_name, user_id, post_id, action, prior, created_at) VALUES (%d, %s, %d, %d, %s, NULLIF(%s, ''), %s)", self::table(), $c['grant_id'], $c['client_name'], get_current_user_id(), $post, $action, (string) $prior, gmdate( 'Y-m-d H:i:s' ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return new WP_Error( 'record_failed', __( 'Nothing was changed: this could not be recorded on the site.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$id  = (int) $wpdb->insert_id;
		$out = $callback( $input );
		if ( is_wp_error( $out ) || ! is_array( $out ) ) {
			$wpdb->delete( self::table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $out;
		}
		// A terms row keeps what the AI set beside what was there, so its undo can say "Changed since" (the lead on #344).
		$prior = 'terms' === $action ? (string) wp_json_encode( array_combine( array( 'before', 'after' ), array( json_decode( (string) $prior, true ), self::terms( $post ) ) ) ) : $prior;
		$prior = 'image' === $action ? get_the_title( (int) ( $out['id'] ?? 0 ) ) : $prior; // Its name, for the list once an undo deletes it (the designer).
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET post_id = %d, done_at = %s, prior = NULLIF(%s, ''), newest_rev = NULLIF(%d, -1) WHERE id = %d", self::table(), (int) ( $out['id'] ?? $post ), gmdate( 'Y-m-d H:i:s' ), (string) $prior, in_array( $action, array( 'create', 'edit' ), true ) ? self::newest( (int) ( $out['id'] ?? $post ) ) : -1, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $out;
	}

	/** What an undo will need, read before the write: an edit's newest revision, the post's terms before a terms change (done: {before, after}). */
	private static function prior( string $action, int $post ): ?string {
		if ( 'edit' === $action && ! is_wp_error( Write::target( $post ) ) ) { // Only for an edit that will go ahead (Fable).
			$saved = wp_save_post_revision( $post ); // WordPress keeps none of a first state: keep the one before this edit.
			$revs  = array_filter( wp_get_post_revisions( $post ), static fn( $r ) => ! wp_is_post_autosave( $r ) ); // Newest first, never an autosave (Fable).
			return is_int( $saved ) && $saved > 0 ? (string) $saved : ( array() === $revs ? null : (string) reset( $revs )->ID );
		}
		return 'terms' === $action && 0 !== $post ? (string) wp_json_encode( self::terms( $post ) ) : null;
	}

	/** A post's newest saved revision id, autosaves left out, or 0 for none (#344). A revision cap never hides a save. */
	private static function newest( int $post ): int {
		return (int) ( array_values( array_filter( wp_get_post_revisions( $post ), static fn( $v ) => ! wp_is_post_autosave( $v ) ) )[0]->ID ?? 0 );
	}

	/** A post's category and tag ids, by taxonomy. */
	private static function terms( int $post ): array {
		$tax = array( 'category', 'post_tag' );
		return array_combine( $tax, array_map( static fn( $t ) => wp_get_object_terms( $post, $t, array( 'fields' => 'ids' ) ), $tax ) );
	}

	/** Where a row's Undo stands: undo, undone, changed (since the AI's change), or '' with no undo; in-use (an image) only when $look, at Undo (#344). */
	public static function state( object $r, bool $look = false ): string {
		$p     = get_post( (int) $r->post_id );
		$prior = json_decode( (string) $r->prior, true );
		$kept  = static fn(): bool => null !== $p && strtotime( $p->post_modified_gmt . ' UTC' ) <= strtotime( (string) $r->done_at . ' UTC' ) && self::newest( $p->ID ) === (int) $r->newest_rev; // Asked only by a draft's or an edit's row. Nobody saved it since: its newest saved revision is still the one at the AI's change, which shows a save even in the row's own second, as the time cannot, and under a revision cap (#344).
		return match ( true ) {
			null !== $r->undone_at => 'undone',
			null === $r->done_at || ! in_array( $r->action, array( 'create', 'edit', 'image', 'terms' ), true ) || ( 'edit' === $r->action && (int) wp_is_post_revision( (int) $r->prior ) !== (int) $r->post_id ) || ( in_array( $r->action, array( 'create', 'edit' ), true ) && null === $r->newest_rev ) || ( 'terms' === $r->action && ! is_array( $prior['before'] ?? null ) ) => '',
			null === $p => 'changed',
			'image' === $r->action => $look && self::used( $p->ID ) ? 'in-use' : 'undo', // The scan runs when Undo is pressed, not per row on each page (Fable).
			'terms' === $r->action => self::terms( $p->ID ) == $prior['after'] ? 'undo' : 'changed', // phpcs:ignore Universal.Operators.StrictComparisons -- ids in either order of keys.
			default => ( 'create' !== $r->action || 'draft' === $p->post_status ) && $kept() ? 'undo' : 'changed',
		};
	}

	/**
	 * Undoes one of $viewer's rows (any, for an administrator) while state() says it can: a draft to the trash, an edit
	 * back to the revision before it, an unused image deleted, terms back to before. The undo is its own row, written first.
	 */
	public static function undo( int $row_id, int $viewer ): bool|WP_Error {
		global $wpdb;
		$r     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND (user_id = %d OR %d = 1)', self::table(), $row_id, $viewer, (int) user_can( $viewer, 'manage_options' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id    = null === $r ? 0 : (int) $r->post_id;
		$state = null === $r ? '' : self::state( $r, true );
		$state = 'undo' !== $state || user_can( $viewer, in_array( $r->action, array( 'create', 'image' ), true ) ? 'delete_post' : 'edit_post', $id ) ? $state : 'changed';
		if ( 'undo' !== $state ) {
			$says = array_combine( array( 'in-use', 'changed' ), array( __( 'This image is in use on a post; remove it there first.', 'ai-with-me' ), __( 'This post has changed since; open it in WordPress instead.', 'ai-with-me' ) ) );
			return new WP_Error( 'in-use' === $state ? 'aiwm_in_use' : 'aiwm_changed', $says[ $state ] ?? __( 'That record does not exist or is already undone.', 'ai-with-me' ), array( 'id' => $id ) ); // In use: back to the list, naming it (the designer).
		}
		if ( ! $wpdb->query( $wpdb->prepare( "INSERT INTO %i (grant_id, client_name, user_id, post_id, action, prior, created_at) VALUES (0, '', %d, %d, 'undo', %d, %s)", self::table(), $viewer, $id, $r->id, gmdate( 'Y-m-d H:i:s' ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return new WP_Error( 'record_failed', __( 'Nothing was changed: this could not be recorded on the site.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$mine  = (int) $wpdb->insert_id;
		$prior = json_decode( (string) $r->prior, true );
		$done  = match ( $r->action ) {
			'create' => wp_trash_post( $id ) && self::drop_image( $id ),
			'edit'   => wp_restore_post_revision( (int) $r->prior ),
			'image'  => wp_delete_attachment( $id, true ),
			default  => array_filter( array_map( static fn( $t ) => is_wp_error( wp_set_object_terms( $id, $prior['before'][ $t ] ?? array(), $t ) ), array( 'category', 'post_tag' ) ) ) ? null : true,
		};
		if ( ! $done ) {
			$wpdb->delete( self::table(), array( 'id' => $mine ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return new WP_Error( 'update_failed', __( 'The post could not be changed.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET done_at = %s WHERE id = %d', self::table(), gmdate( 'Y-m-d H:i:s' ), $mine ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = %s WHERE id = %d', self::table(), gmdate( 'Y-m-d H:i:s' ), $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/** After a draft's undo: deletes the featured image made for it (#364), unless anything else may use it. */
	private static function drop_image( int $post ): bool {
		$img = (int) get_post_meta( $post, FeaturedImage::META, true );
		if ( 'attachment' === get_post_type( $img ) && ! self::used( $img, $post ) ) {
			wp_delete_attachment( $img, true );
		}
		return true; // The draft's undo stands whatever became of its image.
	}

	/** Whether any post, post or term meta, site icon, theme mod or widget, besides $draft's meta, may use an image; true when unsure (Fable). */
	private static function used( int $id, int $draft = 0 ): bool {
		global $wpdb;
		$meta  = wp_get_attachment_metadata( $id );
		$file  = (string) ( $meta['file'] ?? '' );
		$names = array_merge( array( basename( $file ), $meta['original_image'] ?? '' ), array_column( array_merge( $meta['sizes'] ?? array(), (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ), 'file' ) );
		$files = array_map( static fn( $n ) => preg_replace( '/[^A-Za-z0-9\/_-]/', '[$0]', ltrim( dirname( $file ) . '/', './' ) . $n ), array_filter( $names, static fn( $n ) => is_string( $n ) && '' !== $n ) ); // Each size, upload-relative; none: () matches all.
		$hit   = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE ID <> %d AND post_type <> 'revision' AND post_content REGEXP %s UNION SELECT 1 FROM %i WHERE post_id NOT IN (%d, %d) AND meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_edit_lock', '_edit_last') AND meta_value REGEXP %s UNION SELECT 1 FROM %i WHERE meta_value REGEXP %s UNION SELECT 1 FROM %i WHERE (option_name IN ('site_icon', 'site_logo') OR option_name LIKE %s OR option_name LIKE %s) AND option_value REGEXP %s", $wpdb->posts, $id, '(' . implode( '|', $files ) . ')|(wp-image-|"id":|"poster":|ids="?[0-9, ]*|"ids":\\[[0-9, ]*)' . $id . '([^0-9]|$)', $wpdb->postmeta, $id, $draft, '(^|[^0-9])' . $id . '([^0-9]|$)', $wpdb->termmeta, '(^|[^0-9])' . $id . '([^0-9]|$)', $wpdb->options, $wpdb->esc_like( 'theme_mods_' ) . '%', $wpdb->esc_like( 'widget_' ) . '%', '(^|[^0-9])' . $id . '([^0-9]|$)' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $hit || '' !== $wpdb->last_error;
	}

	/** Daily: deletes rows past KEEP. */
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - self::KEEP ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . Plugin::PREFIX . 'writes';
	}
}
