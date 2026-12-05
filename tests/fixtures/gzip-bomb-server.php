<?php
/**
 * Router for `php -S`: answers every request with a real double-gzipped megabyte of zeros.
 *
 * @package AIWithMe
 */

header( 'Content-Type: image/png' );
header( 'Content-Encoding: gzip' );
echo gzencode( gzencode( str_repeat( "\0", 1 << 20 ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
