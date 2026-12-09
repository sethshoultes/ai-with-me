<?php
/**
 * Draft write abilities: create and update a post. They never publish; that is the publish feature (Publish).
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Blocks\EmptyMarkdown;
use AIWithMe\Blocks\Markdown;
use AIWithMe\Blocks\MarkdownTooComplex;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Write {

	public const CREATE_NAME = 'ai-with-me/create-post';
	public const UPDATE_NAME = 'ai-with-me/update-post';

	public const WRITABLE_STATUSES = array( 'draft', 'pending' );

	/**
	 * Coerces an id: a positive int or a string of digits, else 0.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function id( $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			return (int) $value;
		}
		return 0;
	}

	/**
	 * The only gate for id-taking writes: a post of type post that is still a draft or pending.
	 *
	 * @param int $post_id Post id.
	 * @return WP_Post|WP_Error
	 */
	public static function writable( int $post_id ): WP_Post|WP_Error {
		$p = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $p instanceof WP_Post ) {
			return self::not_found();
		}
		if ( 'post' !== $p->post_type || ! in_array( $p->post_status, self::WRITABLE_STATUSES, true ) ) {
			// The MCP adapter passes on only the message, so the link goes in the message as well as the data.
			$link = get_edit_post_link( $p->ID, 'raw' );
			$link = $link ? $link : null;
			return new WP_Error(
				'edit_in_wordpress',
				null === $link
					? __( 'Only draft or pending posts can be changed here. Edit this one in WordPress.', 'ai-with-me' )
					/* translators: %s: the post's edit link. */
					: sprintf( __( 'Only draft or pending posts can be changed here. Edit it in WordPress: %s', 'ai-with-me' ), $link ),
				array( 'edit_link' => $link )
			);
		}
		return $p;
	}

	/** The one answer for a post that is missing or that the current user may not edit. */
	public static function not_found(): WP_Error {
		return new WP_Error( 'not_found', __( 'No post with that id.', 'ai-with-me' ), array( 'status' => 404 ) );
	}

	/**
	 * Editable by the current user, then writable. A post the user may not edit looks the same as a missing one.
	 *
	 * @param mixed $raw_id Raw post_id input.
	 * @return WP_Post|WP_Error
	 */
	public static function target( $raw_id ): WP_Post|WP_Error {
		$id = self::id( $raw_id );
		if ( 0 === $id || ! get_post( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return self::not_found();
		}
		return self::writable( $id );
	}

	/**
	 * Post shape plus the next step.
	 *
	 * @param WP_Post $p Post, read fresh.
	 * @return array<string,mixed>
	 */
	public static function reply( WP_Post $p ): array {
		$fresh = get_post( $p->ID );
		return Posts::shape( $fresh instanceof WP_Post ? $fresh : $p, false ) + array(
			'next_step' => __( 'Open edit_link to review it in WordPress. It stays a draft until it is published.', 'ai-with-me' ),
		);
	}

	/**
	 * sanitize_text_field for a title or term name, except that a literal `%` followed by hex ("100%added")
	 * survives: core would read it as a percent-encoded octet and strip it.
	 *
	 * @param string $text Raw text.
	 */
	public static function plain_text( string $text ): string {
		$mark = "\u{E000}";
		// sanitize_text_field collapses tabs and newlines but leaves other control characters, so drop those first.
		$text = (string) preg_replace( '~[\x00-\x08\x0B-\x1F\x7F]~', '', $text );
		return str_replace( $mark, '%', sanitize_text_field( str_replace( array( $mark, '%' ), array( '', $mark ), $text ) ) );
	}

	/**
	 * Sanitized post fields from the input; only keys that are present.
	 *
	 * @param array<string,mixed> $input Ability input.
	 * @return array<string,string>|WP_Error
	 */
	private static function fields( array $input ): array|WP_Error {
		$out = array();
		foreach ( array(
			'title'    => 'post_title',
			'excerpt'  => 'post_excerpt',
			'markdown' => 'post_content',
		) as $key => $column ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( ! is_scalar( $input[ $key ] ) ) {
				/* translators: %s: an input field name. */
				return new WP_Error( 'invalid_input', sprintf( __( '\'%s\' must be text.', 'ai-with-me' ), $key ), array( 'status' => 400 ) );
			}
			$text = (string) $input[ $key ];
			if ( 'title' === $key ) {
				$out[ $column ] = self::plain_text( $text );
			} elseif ( 'excerpt' === $key ) {
				$out[ $column ] = wp_kses_post( $text );
			} else {
				try {
					$out[ $column ] = wp_kses_post( Markdown::to_blocks( $text ) );
				} catch ( EmptyMarkdown $e ) {
					return new WP_Error( 'empty_markdown', __( 'The Markdown is empty, so there is nothing to save.', 'ai-with-me' ), array( 'status' => 400 ) );
				} catch ( MarkdownTooComplex $e ) {
					return new WP_Error( 'markdown_too_complex', __( 'The Markdown is too long or too deeply nested. Send it in smaller pieces.', 'ai-with-me' ), array( 'status' => 400 ) );
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed>|null $input Ability input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function create( ?array $input = null ): array|WP_Error {
		$input  = $input ?? array();
		$author = get_current_user_id();
		if ( 0 === $author ) {
			return new WP_Error( 'no_author', __( 'Sign in as a user to create a post.', 'ai-with-me' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'cannot_edit', __( 'You may not create posts.', 'ai-with-me' ), array( 'status' => 403 ) );
		}
		if ( ! isset( $input['title'], $input['markdown'] ) ) {
			return new WP_Error( 'invalid_input', __( 'title and markdown are required.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		$fields = self::fields( array_intersect_key( $input, array_flip( array( 'title', 'markdown', 'excerpt' ) ) ) );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( '' === $fields['post_title'] ) {
			return new WP_Error( 'invalid_input', __( 'title must not be empty.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		$want = $input['featured_image'] ?? true;
		if ( ! is_bool( $want ) ) {
			return new WP_Error( 'invalid_input', __( 'featured_image must be true or false.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		$id = wp_insert_post(
			wp_slash(
				$fields + array(
					'post_type'   => 'post',
					'post_status' => 'draft',
					'post_author' => $author,
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		// The draft is saved first and kept whatever happens to its image (#364).
		$alt = $want ? FeaturedImage::make( get_post( $id ) ) : FeaturedImage::none( __( 'none was asked for.', 'ai-with-me' ) );
		return self::reply( get_post( $id ) ) + array(
			'featured_image_alt'  => is_wp_error( $alt ) ? null : $alt,
			'featured_image_note' => is_wp_error( $alt ) ? $alt->get_error_message() : null,
		);
	}

	/**
	 * @param array<string,mixed>|null $input Ability input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function update( ?array $input = null ): array|WP_Error {
		$input  = $input ?? array();
		$fields = self::fields( array_intersect_key( $input, array_flip( array( 'title', 'markdown', 'excerpt' ) ) ) );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( isset( $fields['post_title'] ) && '' === $fields['post_title'] ) {
			return new WP_Error( 'invalid_input', __( 'title must not be empty.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		// Checked last, right before the write, so a post published while the Markdown was converted is refused.
		$p = self::target( $input['post_id'] ?? null );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( $fields ) {
			$done = wp_update_post( wp_slash( $fields + array( 'ID' => $p->ID ) ), true );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		return self::reply( $p );
	}
}
