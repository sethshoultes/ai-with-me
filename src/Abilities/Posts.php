<?php
/**
 * List and get post abilities.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use WP_Error;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

final class Posts {

	public const LIST_NAME = 'ai-with-me/list-posts';
	public const GET_NAME  = 'ai-with-me/get-post';

	private const STATUSES = array( 'any', 'publish', 'draft', 'pending', 'private', 'future' );
	private const LIVE     = array( 'publish', 'future', 'private' );

	/** Deep paging is a slow OFFSET scan; no real client needs past this. */
	public const MAX_PAGE = 1000;

	/** Query var marking the list query, so the scoping filter ignores every other query. */
	private const SCOPE_VAR = 'aiwm_scope_own_or_published';

	/** Never readable through these abilities, even by a user who can edit the post. */
	private const HIDDEN = array( 'trash', 'auto-draft' );

	/**
	 * @param array<string,mixed>|null $input Ability input.
	 * @return array{items:array,total:int,page:int}
	 */
	public static function list( ?array $input = null ): array {
		$input    = $input ?? array();
		$status   = in_array( $input['status'] ?? 'any', self::STATUSES, true ) ? $input['status'] ?? 'any' : 'any';
		$per_page = max( 1, min( 50, (int) ( $input['per_page'] ?? 10 ) ) );
		$page     = max( 1, min( self::MAX_PAGE, (int) ( $input['page'] ?? 1 ) ) );

		$args = array(
			'post_type'           => 'post',
			'post_status'         => 'any' === $status ? array_values( array_diff( self::STATUSES, array( 'any' ) ) ) : $status,
			'perm'                => 'readable',
			'posts_per_page'      => $per_page,
			'paged'               => $page,
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => false,
			self::SCOPE_VAR       => true,
		);
		if ( isset( $input['search'] ) && is_string( $input['search'] ) && '' !== trim( $input['search'] ) ) {
			$args['s'] = $input['search'];
		}

		$scope = self::own_or_published_filter();
		if ( $scope ) {
			add_filter( 'posts_where', $scope, 10, 2 );
		}
		try {
			$query = new WP_Query( $args );
		} finally {
			if ( $scope ) {
				remove_filter( 'posts_where', $scope );
			}
		}
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post && current_user_can( 'read_post', $post->ID ) ) {
				$items[] = self::shape( $post, false );
			}
		}
		return array(
			'items' => $items,
			'total' => (int) $query->found_posts,
			'page'  => $page,
		);
	}

	/**
	 * For a user who cannot edit others' posts, limits the query to published posts and their own,
	 * (plus private ones for read_private_posts) so found_posts counts only what the per-item read check will let through.
	 *
	 * @return (callable(string,WP_Query):string)|null
	 */
	private static function own_or_published_filter(): ?callable {
		if ( current_user_can( 'edit_others_posts' ) ) {
			return null;
		}
		$user    = get_current_user_id();
		$private = current_user_can( 'read_private_posts' );
		return static function ( string $where, WP_Query $query ) use ( $user, $private ): string {
			if ( ! $query->get( self::SCOPE_VAR ) ) {
				return $where;
			}
			global $wpdb;
			$clause = "{$wpdb->posts}.post_status = 'publish'";
			if ( $private ) {
				$clause .= " OR {$wpdb->posts}.post_status = 'private'";
			}
			if ( $user > 0 ) {
				$clause .= $wpdb->prepare( " OR {$wpdb->posts}.post_author = %d", $user ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			return $where . " AND ( {$clause} )"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
	}

	/**
	 * @param array<string,mixed>|null $input Ability input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get( ?array $input = null ): array|WP_Error {
		$post = get_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || in_array( $post->post_status, self::HIDDEN, true ) || ! current_user_can( 'read_post', $post->ID ) ) {
			return new WP_Error( 'not_found', __( 'No post with that id.', 'ai-with-me' ), array( 'status' => 404 ) );
		}
		return self::shape( $post, true );
	}

	private static function gmt( string $mysql ): ?string {
		return '' === $mysql || str_starts_with( $mysql, '0000' ) ? null : str_replace( ' ', 'T', $mysql ) . 'Z';
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function shape( WP_Post $p, bool $with_content ): array {
		$protected = '' !== $p->post_password;
		$preview   = in_array( $p->post_status, array( 'draft', 'pending' ), true ) ? get_preview_post_link( $p ) : null;
		$thumb     = get_post_thumbnail_id( $p );
		$tags      = wp_get_post_tags( $p->ID, array( 'fields' => 'names' ) );
		$cats      = wp_get_post_categories( $p->ID );
		$out       = array(
			'id'                 => (int) $p->ID,
			'title'              => wp_specialchars_decode( get_the_title( $p ), ENT_QUOTES ),
			'status'             => $p->post_status,
			'live'               => in_array( $p->post_status, self::LIVE, true ),
			'date'               => $p->post_date,
			'modified'           => $p->post_modified,
			'date_gmt'           => self::gmt( $p->post_date_gmt ),
			'modified_gmt'       => self::gmt( $p->post_modified_gmt ),
			'link'               => (string) get_permalink( $p ),
			'edit_link'          => get_edit_post_link( $p->ID, 'raw' ),
			'preview_link'       => $preview ? $preview : null,
			'author'             => (string) get_the_author_meta( 'display_name', (int) $p->post_author ),
			'categories'         => is_array( $cats ) ? array_values( array_map( 'intval', $cats ) ) : null,
			'tags'               => is_array( $tags ) ? array_values( array_map( 'strval', $tags ) ) : null,
			'featured_image'     => $thumb ? (int) $thumb : null,
			'password_protected' => $protected,
		);
		// A term list that could not be read is left out, so it never reads as a post with no terms.
		foreach ( array( 'categories', 'tags' ) as $key ) {
			if ( null === $out[ $key ] ) {
				unset( $out[ $key ] );
			}
		}
		if ( $with_content ) {
			$visible        = ! $protected || current_user_can( 'edit_post', $p->ID );
			$out['content'] = $visible ? $p->post_content : '';
			$out['excerpt'] = $visible ? $p->post_excerpt : '';
		}
		return $out;
	}
}
