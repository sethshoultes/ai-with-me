<?php
/**
 * Regenerates the image fixtures next to this file: php tests/fixtures/make-image-fixtures.php
 *
 * gps.jpg carries a landmark's coordinates (48.8584 N, 2.2945 E) as real EXIF GPS tags, written byte by byte.
 * No photo is used. Needs the GD extension.
 *
 * @package AIWithMe
 */

$dir = __DIR__;

$img = imagecreatetruecolor( 1, 1 );
imagepng( $img, $dir . '/pixel.png' );
imagegif( $img, $dir . '/pixel.gif' );
ob_start();
imagejpeg( $img );
$jpeg = ob_get_clean();

$rational = static fn( int $n, int $d ): string => pack( 'NN', $n, $d );
$lat      = $rational( 48, 1 ) . $rational( 51, 1 ) . $rational( 3024, 100 );
$lon      = $rational( 2, 1 ) . $rational( 17, 1 ) . $rational( 4020, 100 );

// Big-endian TIFF: IFD0 at 8 holds one pointer to the GPS IFD at 26; its two rationals sit at 80 and 104.
$tiff  = 'MM' . pack( 'nN', 42, 8 );
$tiff .= pack( 'n', 1 ) . pack( 'nnNN', 0x8825, 4, 1, 26 ) . pack( 'N', 0 );
$tiff .= pack( 'n', 4 );
$tiff .= pack( 'nnN', 1, 2, 2 ) . "N\0\0\0";
$tiff .= pack( 'nnNN', 2, 5, 3, 80 );
$tiff .= pack( 'nnN', 3, 2, 2 ) . "E\0\0\0";
$tiff .= pack( 'nnNN', 4, 5, 3, 104 );
$tiff .= pack( 'N', 0 ) . $lat . $lon;

$app1 = "Exif\0\0" . $tiff;
file_put_contents( $dir . '/gps.jpg', substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 ) );

// A PNG that declares 20000 x 20000 and holds no pixels.
$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
file_put_contents(
	$dir . '/huge-dimensions.png',
	"\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0 ) ) . $chunk( 'IEND', '' )
);

// The same GPS block in a PNG eXIf chunk (plus a tEXt chunk), in a WebP EXIF chunk, and a GIF comment and application extension.
$png    = (string) file_get_contents( $dir . '/pixel.png' );
$iend   = strlen( $png ) - 12;
$extras = $chunk( 'eXIf', $tiff ) . $chunk( 'tEXt', "Comment\0GPS 48.8584 N 2.2945 E" ) . $chunk( 'prVt', 'SECRETPNG' );
file_put_contents( $dir . '/exif.png', substr( $png, 0, $iend ) . $extras . substr( $png, $iend ) );

ob_start();
imagewebp( $img );
$webp  = ob_get_clean();
$image = substr( $webp, 12 );
$vp8x  = 'VP8X' . pack( 'V', 10 ) . "\x08\0\0\0" . "\0\0\0" . "\0\0\0";
$exif  = 'EXIF' . pack( 'V', strlen( $tiff ) ) . $tiff . ( strlen( $tiff ) & 1 ? "\0" : '' );
$junk  = 'JUNK' . pack( 'V', 11 ) . 'SECRETWEBP!' . "\0";
$body  = 'WEBP' . $vp8x . $image . $exif . $junk;
file_put_contents( $dir . '/exif.webp', 'RIFF' . pack( 'V', strlen( $body ) ) . $body );

$gif    = (string) file_get_contents( $dir . '/pixel.gif' );
$start  = 13 + ( ( ord( $gif[10] ) & 0x80 ) ? 3 * ( 1 << ( ( ord( $gif[10] ) & 7 ) + 1 ) ) : 0 );
$note   = 'GPS 48.8584 N 2.2945 E';
$ext    = "\x21\xFE" . chr( strlen( $note ) ) . $note . "\0"
	. "\x21\xFF\x0B" . 'XMP DataXMP' . "\x04" . 'GPS!' . "\0";
file_put_contents( $dir . '/comment.gif', substr( $gif, 0, $start ) . $ext . substr( $gif, $start ) );

file_put_contents( $dir . '/not-an-image.txt', "This is plain text, not an image.\n" );
