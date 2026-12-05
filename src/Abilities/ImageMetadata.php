<?php
/**
 * Removes metadata (EXIF with GPS, XMP, IPTC, text and comments) from image bytes, by type.
 *
 * Each cleaner walks the container format and copies only what is not metadata; bytes that do not parse
 * give null, and the caller refuses the image.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

defined( 'ABSPATH' ) || exit;

final class ImageMetadata {

	private const PNG_KEEP  = array( 'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs', 'cICP', 'acTL', 'fcTL', 'fdAT' );
	private const WEBP_KEEP = array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' );

	/** Most frames a GIF may have: bounds the work of every later reader. */
	public const MAX_GIF_FRAMES = 1000;

	/** Most frames x logical screen pixels a GIF may total: a few frames on a huge screen are as costly as many on a small one. */
	public const MAX_GIF_PIXELS = 268435456;

	/**
	 * @param string $bytes Image bytes.
	 * @param string $mime  Sniffed type.
	 * @return string|null Cleaned bytes, or null when the file does not parse or the type cannot be cleaned.
	 */
	public static function strip( string $bytes, string $mime ): ?string {
		switch ( $mime ) {
			case 'image/jpeg':
				return self::jpeg( $bytes );
			case 'image/png':
				return self::png( $bytes );
			case 'image/webp':
				return self::webp( $bytes );
			case 'image/gif':
				return self::gif( $bytes );
		}
		return null;
	}

	/** Keeps APP0 only if JFIF, APP2 only if ICC_PROFILE and APP14 only if Adobe; every other APPn and COM goes. */
	private static function jpeg( string $in ): ?string {
		$length = strlen( $in );
		if ( $length < 4 || "\xFF\xD8" !== substr( $in, 0, 2 ) ) {
			return null;
		}
		$out = "\xFF\xD8";
		$pos = 2;
		while ( $pos + 4 <= $length ) {
			if ( "\xFF" !== $in[ $pos ] ) {
				return null;
			}
			$marker = ord( $in[ $pos + 1 ] );
			if ( 0xDA === $marker ) {
				return $out . substr( $in, $pos );
			}
			$size = ( ord( $in[ $pos + 2 ] ) << 8 ) | ord( $in[ $pos + 3 ] );
			if ( $size < 2 || $pos + 2 + $size > $length ) {
				return null;
			}
			$head = substr( $in, $pos + 4, 12 );
			$keep = ! ( $marker >= 0xE0 && $marker <= 0xEF || 0xFE === $marker )
				|| ( 0xE0 === $marker && str_starts_with( $head, "JFIF\0" ) )
				|| ( 0xE2 === $marker && str_starts_with( $head, "ICC_PROFILE\0" ) )
				|| ( 0xEE === $marker && str_starts_with( $head, 'Adobe' ) );
			if ( $keep ) {
				$out .= substr( $in, $pos, 2 + $size );
			}
			$pos += 2 + $size;
		}
		return null;
	}

	/** Keeps only the chunks that draw the picture; everything else, known or not, goes. */
	private static function png( string $in ): ?string {
		$length = strlen( $in );
		$sig    = "\x89PNG\r\n\x1a\n";
		if ( $length < 20 || substr( $in, 0, 8 ) !== $sig ) {
			return null;
		}
		$out  = $sig;
		$pos  = 8;
		$done = false;
		while ( $pos + 12 <= $length ) {
			$size = unpack( 'N', substr( $in, $pos, 4 ) )[1];
			$type = substr( $in, $pos + 4, 4 );
			if ( $pos + 12 + $size > $length ) {
				return null;
			}
			if ( in_array( $type, self::PNG_KEEP, true ) ) {
				$out .= substr( $in, $pos, 12 + $size );
			}
			$pos += 12 + $size;
			if ( 'IEND' === $type ) {
				$done = true;
				break;
			}
		}
		return $done ? $out : null;
	}

	/** Keeps only the listed chunks, clears the VP8X EXIF and XMP flags and rewrites the RIFF size. */
	private static function webp( string $in ): ?string {
		$length = strlen( $in );
		if ( $length < 20 || 'RIFF' !== substr( $in, 0, 4 ) || 'WEBP' !== substr( $in, 8, 4 ) ) {
			return null;
		}
		$riff = unpack( 'V', substr( $in, 4, 4 ) )[1];
		if ( $riff + 8 > $length ) {
			return null;
		}
		$end  = $riff + 8;
		$body = '';
		$pos  = 12;
		while ( $pos + 8 <= $end ) {
			$tag  = substr( $in, $pos, 4 );
			$size = unpack( 'V', substr( $in, $pos + 4, 4 ) )[1];
			$full = 8 + $size + ( $size & 1 );
			if ( $pos + 8 + $size > $end ) {
				return null;
			}
			if ( in_array( $tag, self::WEBP_KEEP, true ) ) {
				$chunk = substr( $in, $pos, 8 + $size ) . ( $size & 1 ? "\0" : '' );
				if ( 'VP8X' === $tag ) {
					if ( $size < 10 ) {
						return null;
					}
					$chunk[8] = chr( ord( $chunk[8] ) & ~0x0C ); // No EXIF or XMP chunk follows.
				}
				$body .= $chunk;
			}
			$pos += $full;
		}
		return '' === $body ? null : 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}

	/** Drops comment, plain-text and application extensions other than the looping one. */
	private static function gif( string $in ): ?string {
		$length = strlen( $in );
		if ( $length < 14 || ! in_array( substr( $in, 0, 6 ), array( 'GIF87a', 'GIF89a' ), true ) ) {
			return null;
		}
		$pos    = 13 + ( ( ord( $in[10] ) & 0x80 ) ? 3 * ( 1 << ( ( ord( $in[10] ) & 7 ) + 1 ) ) : 0 );
		$out    = substr( $in, 0, $pos );
		$width  = unpack( 'v', substr( $in, 6, 2 ) )[1];
		$height = unpack( 'v', substr( $in, 8, 2 ) )[1];
		$frames = 0;
		while ( $pos < $length ) {
			$block = ord( $in[ $pos ] );
			if ( 0x3B === $block ) {
				return $out . "\x3B";
			}
			if ( 0x21 === $block ) {
				if ( $pos + 2 > $length ) {
					return null;
				}
				$label = ord( $in[ $pos + 1 ] );
				$next  = self::gif_sub_blocks( $in, $pos + 2 );
				if ( null === $next ) {
					return null;
				}
				$keep = 0xF9 === $label || ( 0xFF === $label && (bool) preg_match( '/^\x0b(NETSCAPE2\.0|ANIMEXTS1\.0)/', substr( $in, $pos + 2, 12 ) ) );
				$out .= $keep ? substr( $in, $pos, $next - $pos ) : '';
				$pos  = $next;
			} elseif ( 0x2C === $block ) {
				if ( $pos + 11 > $length ) {
					return null;
				}
				$box = unpack( 'vleft/vtop/vwidth/vheight', substr( $in, $pos + 1, 8 ) );
				if ( $box['left'] + $box['width'] > $width || $box['top'] + $box['height'] > $height || ++$frames > self::MAX_GIF_FRAMES || $frames * $width * $height > self::MAX_GIF_PIXELS ) {
					return null;
				}
				$flags = ord( $in[ $pos + 9 ] );
				$next  = $pos + 10 + ( ( $flags & 0x80 ) ? 3 * ( 1 << ( ( $flags & 7 ) + 1 ) ) : 0 ) + 1;
				$next  = $next <= $length ? self::gif_sub_blocks( $in, $next ) : null;
				if ( null === $next ) {
					return null;
				}
				$out .= substr( $in, $pos, $next - $pos );
				$pos  = $next;
			} else {
				return null;
			}
		}
		return null;
	}

	/** Offset just after a run of GIF data sub-blocks that starts at $pos, or null when it runs off the end. */
	private static function gif_sub_blocks( string $in, int $pos ): ?int {
		$length = strlen( $in );
		while ( $pos < $length ) {
			$size = ord( $in[ $pos ] );
			$pos += 1 + $size;
			if ( 0 === $size ) {
				return $pos <= $length ? $pos : null;
			}
		}
		return null;
	}
}
