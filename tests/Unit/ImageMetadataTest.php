<?php
/**
 * ImageMetadata: what is cut, what is kept, what is refused.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\ImageMetadata;

class ImageMetadataTest extends WP_UnitTestCase {

	private static function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/../fixtures/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_gif_keeps_the_looping_extension_and_drops_other_extensions(): void {
		$gif   = self::fixture( 'pixel.gif' );
		$start = 13 + ( ( ord( $gif[10] ) & 0x80 ) ? 3 * ( 1 << ( ( ord( $gif[10] ) & 7 ) + 1 ) ) : 0 );
		$loop  = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
		$in    = substr( $gif, 0, $start ) . $loop . substr( self::fixture( 'comment.gif' ), $start, strlen( self::fixture( 'comment.gif' ) ) - strlen( $gif ) ) . substr( $gif, $start );
		$out   = ImageMetadata::strip( $in, 'image/gif' );
		$this->assertNotNull( $out );
		$this->assertStringContainsString( 'NETSCAPE2.0', $out );
		$this->assertStringNotContainsString( 'GPS', $out );
		$this->assertStringNotContainsString( 'XMP Data', $out );
	}

	public function test_png_keeps_pixels_and_webp_clears_its_flags(): void {
		$png = ImageMetadata::strip( self::fixture( 'exif.png' ), 'image/png' );
		$this->assertSame( self::fixture( 'pixel.png' ), $png );

		$webp = (string) ImageMetadata::strip( self::fixture( 'exif.webp' ), 'image/webp' );
		$this->assertSame( 'RIFF', substr( $webp, 0, 4 ) );
		$this->assertSame( strlen( $webp ) - 8, unpack( 'V', substr( $webp, 4, 4 ) )[1] );
		$this->assertSame( 0, ord( $webp[20] ) & 0x0C, 'VP8X exif and xmp flags are clear' );
	}

	public function test_malformed_and_unknown_inputs_are_refused(): void {
		$this->assertNull( ImageMetadata::strip( substr( self::fixture( 'exif.png' ), 0, 40 ), 'image/png' ) );
		$this->assertNull( ImageMetadata::strip( substr( self::fixture( 'exif.webp' ), 0, 30 ), 'image/webp' ) );
		$this->assertNull( ImageMetadata::strip( substr( self::fixture( 'comment.gif' ), 0, 30 ), 'image/gif' ) );
		$this->assertNull( ImageMetadata::strip( 'not a jpeg at all', 'image/jpeg' ) );
		$this->assertNull( ImageMetadata::strip( self::fixture( 'pixel.png' ), 'image/svg+xml' ) );
	}

	private static function gif_parts(): array {
		$gif     = self::fixture( 'pixel.gif' );
		$start   = 13 + ( ( ord( $gif[10] ) & 0x80 ) ? 3 * ( 1 << ( ( ord( $gif[10] ) & 7 ) + 1 ) ) : 0 );
		$frame   = substr( $gif, $start, strlen( $gif ) - $start - 1 );
		return array( substr( $gif, 0, $start ), $frame );
	}

	public function test_gif_frame_outside_the_screen_is_refused(): void {
		list( $head, $frame ) = self::gif_parts();
		$at                   = strpos( $frame, "\x2C" );
		$wide                 = substr_replace( $frame, "\x02\x00", $at + 5, 2 );
		$this->assertNull( ImageMetadata::strip( $head . $wide . ';', 'image/gif' ) );
		$moved = substr_replace( $frame, "\x01\x00", $at + 1, 2 );
		$this->assertNull( ImageMetadata::strip( $head . $moved . ';', 'image/gif' ) );
	}

	public function test_gif_frame_count_is_capped_and_a_normal_animation_is_kept(): void {
		list( $head, $frame ) = self::gif_parts();
		$this->assertNotNull( ImageMetadata::strip( $head . str_repeat( $frame, 3 ) . ';', 'image/gif' ) );
		$this->assertNotNull( ImageMetadata::strip( $head . str_repeat( $frame, ImageMetadata::MAX_GIF_FRAMES ) . ';', 'image/gif' ) );
		$this->assertNull( ImageMetadata::strip( $head . str_repeat( $frame, ImageMetadata::MAX_GIF_FRAMES + 1 ) . ';', 'image/gif' ) );
	}

	public function test_gif_frames_times_screen_area_is_capped(): void {
		list( $head, $frame ) = self::gif_parts();
		$side                 = 4096;
		$big                  = substr_replace( $head, pack( 'vv', $side, $side ), 6, 4 );
		$fits                 = intdiv( ImageMetadata::MAX_GIF_PIXELS, $side * $side );
		$this->assertNotNull( ImageMetadata::strip( $big . str_repeat( $frame, $fits ) . ';', 'image/gif' ) );
		$this->assertNull( ImageMetadata::strip( $big . str_repeat( $frame, $fits + 1 ) . ';', 'image/gif' ) );
	}

	public function test_png_and_webp_are_allowlists(): void {
		$png = (string) ImageMetadata::strip( self::fixture( 'exif.png' ), 'image/png' );
		$this->assertStringNotContainsString( 'prVt', $png );
		$this->assertStringNotContainsString( 'SECRETPNG', $png );
		$webp = (string) ImageMetadata::strip( self::fixture( 'exif.webp' ), 'image/webp' );
		$this->assertStringNotContainsString( 'JUNK', $webp );
		$this->assertStringNotContainsString( 'SECRETWEBP', $webp );
		$this->assertStringContainsString( 'VP8X', $webp );
	}

	public function test_webp_odd_sized_final_chunk_is_padded(): void {
		$vp8  = 'VP8L' . pack( 'V', 5 ) . 'abcde';
		$in   = 'WEBP' . $vp8 . "\0";
		$out  = (string) ImageMetadata::strip( 'RIFF' . pack( 'V', strlen( $in ) ) . $in, 'image/webp' );
		$this->assertSame( 0, strlen( $out ) % 2 );
		$this->assertSame( strlen( $out ) - 8, unpack( 'V', substr( $out, 4, 4 ) )[1] );
		// Same input with the pad byte missing is padded on the way out.
		$bare = 'WEBP' . $vp8;
		$out2 = (string) ImageMetadata::strip( 'RIFF' . pack( 'V', strlen( $bare ) ) . $bare, 'image/webp' );
		$this->assertSame( "abcde\0", substr( $out2, -6 ) );
	}

	public function test_jpeg_keeps_only_jfif_icc_and_adobe_app_segments(): void {
		$img = imagecreatetruecolor( 1, 1 );
		ob_start();
		imagejpeg( $img );
		$jpeg = ob_get_clean();
		$seg  = static fn( int $m, string $d ): string => "\xFF" . chr( $m ) . pack( 'n', strlen( $d ) + 2 ) . $d;
		$in   = "\xFF\xD8"
			. $seg( 0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" )
			. $seg( 0xE0, "XXXX\0SECRET0" )
			. $seg( 0xE2, "ICC_PROFILE\0\x01\x01data" )
			. $seg( 0xE2, "MPF\0SECRET2" )
			. $seg( 0xEC, 'SECRET12' )
			. $seg( 0xEE, 'Adobe\0\x64\0\0\0\0\0' )
			. $seg( 0xEF, 'SECRET15' )
			. $seg( 0xFE, 'SECRETCOM' )
			. substr( $jpeg, 2 );
		$out  = (string) ImageMetadata::strip( $in, 'image/jpeg' );
		$this->assertStringContainsString( 'JFIF', $out );
		$this->assertStringContainsString( 'ICC_PROFILE', $out );
		$this->assertStringContainsString( 'Adobe', $out );
		$this->assertStringNotContainsString( 'SECRET', $out );
	}
}
