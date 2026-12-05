<?php
/**
 * Add one image to the Media Library, from a link or from base64, optionally as a draft's featured image.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Http\SafeFetch;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Media {

	public const NAME       = 'ai-with-me/add-image';
	public const MAX_BYTES  = 10 * 1024 * 1024;
	public const MAX_PIXELS = 40_000_000;
	public const TIMEOUT    = 10;

	/** Sniffed type to the extension the stored file gets. */
	private const EXTENSIONS = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
	);

	/** Permission: the Media Library's capability. A named post is checked in add() by Write::target(). */
	public static function may(): bool {
		return current_user_can( 'upload_files' );
	}

	/**
	 * @param array<string,mixed>|null $input Ability input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function add( ?array $input = null ): array|WP_Error {
		$input   = $input ?? array();
		$has_url = isset( $input['url'] );
		$has_b64 = isset( $input['data_base64'] ) || isset( $input['filename'] );
		if ( $has_url === $has_b64 || ( $has_b64 && ! ( isset( $input['data_base64'], $input['filename'] ) && is_string( $input['data_base64'] ) && is_string( $input['filename'] ) ) ) || ( $has_url && ! is_string( $input['url'] ) ) ) {
			return self::invalid( __( 'Send either url, or data_base64 with filename.', 'ai-with-me' ) );
		}
		$featured = $input['featured'] ?? false;
		if ( ! is_bool( $featured ) ) {
			return self::invalid( __( 'featured must be true or false.', 'ai-with-me' ) );
		}
		$post = null;
		if ( isset( $input['post_id'] ) ) {
			$post = Write::target( $input['post_id'] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		} elseif ( $featured ) {
			return self::invalid( __( 'featured needs a post_id.', 'ai-with-me' ) );
		}
		$author = get_current_user_id();
		if ( 0 === $author || ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'cannot_upload', __( 'You may not add images.', 'ai-with-me' ), array( 'status' => 403 ) );
		}
		if ( isset( $input['alt'] ) && ! is_string( $input['alt'] ) ) {
			return self::invalid( __( 'alt must be text.', 'ai-with-me' ) );
		}

		$bytes = $has_url
			? self::from_link( $input['url'] )
			: self::from_base64( $input['data_base64'] );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		$name = $has_url ? (string) wp_basename( (string) wp_parse_url( $input['url'], PHP_URL_PATH ) ) : $input['filename'];

		foreach ( array( 'file', 'media', 'image' ) as $include ) {
			require_once ABSPATH . "wp-admin/includes/{$include}.php";
		}
		$tmp = wp_tempnam( 'ai-with-me' );
		try {
			$id = self::store( $bytes, $tmp, $name, $post, $author );
		} finally {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$alt = isset( $input['alt'] ) ? sanitize_text_field( $input['alt'] ) : '';
		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		if ( $featured && $post instanceof WP_Post ) {
			// The post may have been published while the image was being stored.
			$still = Write::writable( $post->ID );
			if ( is_wp_error( $still ) ) {
				return $still;
			}
		}
		if ( $featured && $post instanceof WP_Post && ! set_post_thumbnail( $post->ID, $id ) ) {
			return new WP_Error( 'thumbnail_failed', __( 'The image was added but could not be set as the featured image.', 'ai-with-me' ), array( 'status' => 500 ) );
		}

		$out = array(
			'id'       => $id,
			'url'      => (string) wp_get_attachment_url( $id ),
			'alt'      => $alt,
			'mime'     => (string) get_post_mime_type( $id ),
			'featured' => $featured,
		);
		if ( $post instanceof WP_Post ) {
			$fresh       = get_post( $post->ID );
			$out['post'] = Posts::shape( $fresh instanceof WP_Post ? $fresh : $post, false );
		}
		return $out;
	}

	/** @return string|WP_Error */
	private static function from_link( string $url ): string|WP_Error {
		$got = SafeFetch::get( esc_url_raw( trim( $url ), array( 'https' ) ), self::MAX_BYTES, self::TIMEOUT );
		return is_wp_error( $got ) ? $got : $got['body'];
	}

	/** @return string|WP_Error */
	private static function from_base64( string $b64 ): string|WP_Error {
		// Four characters carry three bytes, so a longer string cannot decode to a legal size.
		if ( strlen( $b64 ) > intdiv( self::MAX_BYTES + 2, 3 ) * 4 + 4 ) {
			return self::too_large();
		}
		$bytes = base64_decode( $b64, true );
		if ( false === $bytes || '' === $bytes ) {
			return self::invalid( __( 'data_base64 is not valid base64.', 'ai-with-me' ) );
		}
		return strlen( $bytes ) > self::MAX_BYTES ? self::too_large() : $bytes;
	}

	/**
	 * Checks the bytes, cleans a JPEG, names the file for its sniffed type and sideloads it.
	 *
	 * @param string       $bytes  Image bytes.
	 * @param string       $tmp    Temporary file to use.
	 * @param string       $name   Name the caller gave.
	 * @param WP_Post|null $post   Post to attach to.
	 * @param int          $author Current user.
	 * @return int|WP_Error Attachment id.
	 */
	private static function store( string $bytes, string $tmp, string $name, ?WP_Post $post, int $author ): int|WP_Error {
		if ( false === file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'store_failed', __( 'The image could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		$mime = wp_get_image_mime( $tmp );
		if ( ! is_string( $mime ) || ! isset( self::EXTENSIONS[ $mime ] ) ) {
			return new WP_Error( 'invalid_file_type', __( 'That is not a JPEG, PNG, GIF or WebP image.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		$size = wp_getimagesize( $tmp );
		if ( ! is_array( $size ) ) {
			return self::unreadable();
		}
		if ( $size[0] * $size[1] > self::MAX_PIXELS ) {
			return self::too_large();
		}
		if ( 'image/jpeg' === $mime ) {
			// Re-encode first, which drops trailing data. The editors choose the format by file extension, which the temporary file lacks.
			$jpg = $tmp . '.jpg';
			try {
				$editor = copy( $tmp, $jpg ) ? wp_get_image_editor( $jpg ) : null;
				$saved  = $editor && ! is_wp_error( $editor ) ? $editor->save( $jpg, 'image/jpeg' ) : null;
				if ( is_array( $saved ) ) {
					$bytes = (string) file_get_contents( $jpg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				}
			} finally {
				wp_delete_file( $jpg );
			}
			if ( ! is_array( $saved ) ) {
				return self::unreadable();
			}
		}
		// Every type, whatever the editor did: the metadata segments are cut out by ImageMetadata (Imagick keeps EXIF on a plain save).
		$clean = ImageMetadata::strip( $bytes, $mime );
		if ( null === $clean || false === file_put_contents( $tmp, $clean ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return self::unreadable();
		}

		$base = pathinfo( sanitize_file_name( wp_basename( $name ) ), PATHINFO_FILENAME );
		$id   = media_handle_sideload(
			array(
				'name'     => ( '' === $base ? 'image' : $base ) . '.' . self::EXTENSIONS[ $mime ],
				'tmp_name' => $tmp,
			),
			$post instanceof WP_Post ? $post->ID : 0,
			null,
			array( 'post_author' => $author )
		);
		return is_wp_error( $id ) ? new WP_Error( 'store_failed', __( 'The image could not be saved.', 'ai-with-me' ), array( 'status' => 400 ) ) : (int) $id;
	}

	private static function unreadable(): WP_Error {
		return new WP_Error( 'invalid_file_type', __( 'That image could not be read.', 'ai-with-me' ), array( 'status' => 400 ) );
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'invalid_input', $message, array( 'status' => 400 ) );
	}

	private static function too_large(): WP_Error {
		return new WP_Error( 'file_too_large', __( 'The image is too large: at most 10 MB and 40 million pixels.', 'ai-with-me' ), array( 'status' => 413 ) );
	}
}
