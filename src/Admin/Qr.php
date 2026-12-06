<?php
/**
 * A QR code as SVG, made here so no address is ever sent to a QR service. Byte mode, error correction level M,
 * versions 1 to 10 (up to 213 bytes). A port of part of Project Nayuki's QR Code generator library, under its licence:
 *
 * QR Code generator library
 *
 * Copyright (c) Project Nayuki. (MIT License)
 * https://www.nayuki.io/page/qr-code-generator-library
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of
 * the Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 * - The above copyright notice and this permission notice shall be included in
 *   all copies or substantial portions of the Software.
 * - The Software is provided "as is", without warranty of any kind, express or
 *   implied, including but not limited to the warranties of merchantability,
 *   fitness for a particular purpose and noninfringement. In no event shall the
 *   authors or copyright holders be liable for any claim, damages or other
 *   liability, whether in an action of contract, tort or otherwise, arising from,
 *   out of or in connection with the Software or the use or other dealings in the
 *   Software.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

defined( 'ABSPATH' ) || exit;

final class Qr {

	/** Level M per version 1-10: error correction codewords per block, and blocks. */
	private const ECC   = array( 0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26 );
	private const BLOCK = array( 0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5 );

	/** @var array<int,array<int,bool>> */
	private array $dark = array();

	/** @var array<int,array<int,bool>> */
	private array $fixed = array();

	private int $size;

	/** The code as an SVG, or '' when $text is too long for version 10. */
	public static function svg( string $text, string $label, int $px = 160 ): string {
		$m = self::matrix( $text );
		if ( null === $m ) {
			return '';
		}
		$n    = count( $m ) + 8;
		$path = '';
		foreach ( $m as $y => $row ) {
			for ( $x = 0, $len = count( $row ); $x < $len; ++$x ) {
				$run = 0;
				while ( $x + $run < $len && $row[ $x + $run ] ) {
					++$run;
				}
				if ( $run > 0 ) {
					$path .= sprintf( 'M%d %dh%dv1h-%dz', $x + 4, $y + 4, $run, $run );
					$x    += $run;
				}
			}
		}
		return sprintf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 %2$d %2$d" role="img" aria-label="%3$s" shape-rendering="crispEdges"><rect width="%2$d" height="%2$d" fill="#FFFFFF"/><path fill="#1D1D1F" d="%4$s"/></svg>',
			$px,
			$n,
			esc_attr( $label ),
			$path
		);
	}

	/**
	 * The modules, true for dark, row by row, without the quiet zone; null when $text does not fit.
	 *
	 * @return list<list<bool>>|null
	 */
	public static function matrix( string $text ): ?array {
		$len = strlen( $text );
		for ( $ver = 1; $ver <= 10; ++$ver ) {
			$data = self::data_codewords( $ver );
			if ( 4 + ( $ver < 10 ? 8 : 16 ) + 8 * $len <= 8 * $data ) {
				return ( new self( $ver ) )->encode( $text, $data );
			}
		}
		return null;
	}

	private function __construct( private int $ver ) {
		$this->size  = 4 * $ver + 17;
		$row         = array_fill( 0, $this->size, false );
		$this->dark  = array_fill( 0, $this->size, $row );
		$this->fixed = $this->dark;
	}

	private static function raw_modules( int $ver ): int {
		$n = ( 16 * $ver + 128 ) * $ver + 64;
		if ( $ver >= 2 ) {
			$align = intdiv( $ver, 7 ) + 2;
			$n    -= ( 25 * $align - 10 ) * $align - 55;
			$n    -= $ver >= 7 ? 36 : 0;
		}
		return $n;
	}

	private static function data_codewords( int $ver ): int {
		return intdiv( self::raw_modules( $ver ), 8 ) - self::ECC[ $ver ] * self::BLOCK[ $ver ];
	}

	/** @return list<list<bool>> */
	private function encode( string $text, int $capacity ): array {
		$bits = '0100' . sprintf( $this->ver < 10 ? '%08b' : '%016b', strlen( $text ) );
		foreach ( str_split( $text ) as $c ) {
			$bits .= sprintf( '%08b', ord( $c ) );
		}
		$bits .= str_repeat( '0', min( 4, 8 * $capacity - strlen( $bits ) ) );
		$bits .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );
		$data  = array_map( 'bindec', str_split( $bits, 8 ) );
		for ( $pad = 0xEC; count( $data ) < $capacity; $pad ^= 0xEC ^ 0x11 ) {
			$data[] = $pad;
		}
		$this->function_patterns();
		$this->place( $this->interleave( $data ) );
		$best = null;
		for ( $mask = 0; $mask < 8; ++$mask ) {
			$this->mask( $mask );
			$this->format_bits( $mask );
			$score = $this->penalty();
			if ( null === $best || $score < $best[0] ) {
				$best = array( $score, $mask );
			}
			$this->mask( $mask ); // Masking twice undoes it.
		}
		$this->mask( $best[1] );
		$this->format_bits( $best[1] );
		return $this->dark;
	}

	private function set( int $x, int $y, bool $dark ): void {
		$this->dark[ $y ][ $x ]  = $dark;
		$this->fixed[ $y ][ $x ] = true;
	}

	private function function_patterns(): void {
		$s = $this->size;
		for ( $i = 0; $i < $s; ++$i ) {
			$this->set( 6, $i, 0 === $i % 2 );
			$this->set( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( $s - 4, 3 ), array( 3, $s - 4 ) ) as list( $cx, $cy ) ) {
			for ( $dy = -4; $dy <= 4; ++$dy ) {
				for ( $dx = -4; $dx <= 4; ++$dx ) {
					$d = max( abs( $dx ), abs( $dy ) );
					if ( $cx + $dx >= 0 && $cx + $dx < $s && $cy + $dy >= 0 && $cy + $dy < $s ) {
						$this->set( $cx + $dx, $cy + $dy, 2 !== $d && 4 !== $d );
					}
				}
			}
		}
		$pos  = array();
		$last = 0;
		if ( $this->ver > 1 ) {
			$n    = intdiv( $this->ver, 7 ) + 2;
			$step = (int) ceil( ( $this->ver * 4 + 4 ) / ( $n * 2 - 2 ) ) * 2;
			for ( $p = $s - 7; count( $pos ) < $n - 1; $p -= $step ) {
				array_unshift( $pos, $p );
			}
			array_unshift( $pos, 6 );
			$last = count( $pos ) - 1;
		}
		foreach ( $pos as $i => $ax ) {
			foreach ( $pos as $j => $ay ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $last === $j ) || ( $last === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; ++$dy ) {
					for ( $dx = -2; $dx <= 2; ++$dx ) {
						$d = max( abs( $dx ), abs( $dy ) );
						$this->set( $ax + $dx, $ay + $dy, 1 !== $d );
					}
				}
			}
		}
		$this->format_bits( 0 ); // Reserves the format areas.
		if ( $this->ver >= 7 ) {
			$rem = $this->ver;
			for ( $i = 0; $i < 12; ++$i ) {
				$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
			}
			$bits = $this->ver << 12 | $rem;
			for ( $i = 0; $i < 18; ++$i ) {
				$a = $s - 11 + $i % 3;
				$b = intdiv( $i, 3 );
				$this->set( $a, $b, (bool) ( $bits >> $i & 1 ) );
				$this->set( $b, $a, (bool) ( $bits >> $i & 1 ) );
			}
		}
	}

	private function format_bits( int $mask ): void {
		$data = $mask; // Level M's two bits are 00.
		$rem  = $data;
		for ( $i = 0; $i < 10; ++$i ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( $data << 10 | $rem ) ^ 0x5412;
		$bit  = static fn( int $i ): bool => 1 === ( $bits >> $i & 1 );
		$s    = $this->size;
		for ( $i = 0; $i <= 5; ++$i ) {
			$this->set( 8, $i, $bit( $i ) );
		}
		$this->set( 8, 7, $bit( 6 ) );
		$this->set( 8, 8, $bit( 7 ) );
		$this->set( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; ++$i ) {
			$this->set( 14 - $i, 8, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; ++$i ) {
			$this->set( $s - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; ++$i ) {
			$this->set( 8, $s - 15 + $i, $bit( $i ) );
		}
		$this->set( 8, $s - 8, true );
	}

	private static function multiply( int $x, int $y ): int {
		$z = 0;
		for ( $i = 7; $i >= 0; --$i ) {
			$z  = ( ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D ) ) & 0xFF;
			$z ^= ( $y >> $i & 1 ) * $x;
		}
		return $z;
	}

	/**
	 * Reed-Solomon error correction codewords for $data.
	 *
	 * @param list<int> $data Codewords.
	 * @return list<int>
	 */
	private static function remainder( array $data, int $degree ): array {
		$div                = array_fill( 0, $degree, 0 );
		$div[ $degree - 1 ] = 1;
		$root               = 1;
		for ( $i = 0; $i < $degree; ++$i ) {
			for ( $j = 0; $j < $degree; ++$j ) {
				$div[ $j ] = self::multiply( $div[ $j ], $root ) ^ ( $j + 1 < $degree ? $div[ $j + 1 ] : 0 );
			}
			$root = self::multiply( $root, 2 );
		}
		$out = array_fill( 0, $degree, 0 );
		foreach ( $data as $b ) {
			$factor = $b ^ array_shift( $out );
			$out[]  = 0;
			foreach ( $div as $i => $d ) {
				$out[ $i ] ^= self::multiply( $d, $factor );
			}
		}
		return $out;
	}

	/**
	 * The data split into blocks, each with its error correction, interleaved.
	 *
	 * @param list<int> $data Data codewords.
	 * @return list<int>
	 */
	private function interleave( array $data ): array {
		$blocks = self::BLOCK[ $this->ver ];
		$ecc    = self::ECC[ $this->ver ];
		$raw    = intdiv( self::raw_modules( $this->ver ), 8 );
		$short  = $blocks - $raw % $blocks;
		$len    = intdiv( $raw, $blocks );
		$all    = array();
		for ( $i = 0, $k = 0; $i < $blocks; ++$i ) {
			$dat = array_slice( $data, $k, $len - $ecc + ( $i < $short ? 0 : 1 ) );
			$k  += count( $dat );
			$rs  = self::remainder( $dat, $ecc );
			if ( $i < $short ) {
				$dat[] = 0;
			}
			$all[] = array_merge( $dat, $rs );
		}
		$out = array();
		for ( $i = 0; $i <= $len; ++$i ) {
			foreach ( $all as $j => $block ) {
				if ( $i !== $len - $ecc || $j >= $short ) {
					$out[] = $block[ $i ];
				}
			}
		}
		return $out;
	}

	/** @param list<int> $codewords All codewords. */
	private function place( array $codewords ): void {
		$s = $this->size;
		$i = 0;
		for ( $right = $s - 1; $right >= 1; $right -= 2 ) {
			$right = 6 === $right ? 5 : $right;
			for ( $v = 0; $v < $s; ++$v ) {
				for ( $j = 0; $j < 2; ++$j ) {
					$x = $right - $j;
					$y = 0 === ( ( $right + 1 ) & 2 ) ? $s - 1 - $v : $v;
					if ( ! $this->fixed[ $y ][ $x ] && $i < count( $codewords ) * 8 ) {
						$this->dark[ $y ][ $x ] = 1 === ( $codewords[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) & 1 );
						++$i;
					}
				}
			}
		}
	}

	private function mask( int $mask ): void {
		for ( $y = 0; $y < $this->size; ++$y ) {
			for ( $x = 0; $x < $this->size; ++$x ) {
				$flip = match ( $mask ) {
					0 => ( $x + $y ) % 2,
					1 => $y % 2,
					2 => $x % 3,
					3 => ( $x + $y ) % 3,
					4 => ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2,
					5 => $x * $y % 2 + $x * $y % 3,
					6 => ( $x * $y % 2 + $x * $y % 3 ) % 2,
					default => ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2,
				};
				if ( 0 === $flip && ! $this->fixed[ $y ][ $x ] ) {
					$this->dark[ $y ][ $x ] = ! $this->dark[ $y ][ $x ];
				}
			}
		}
	}

	/** The standard's four penalty rules, read off each row and column as a string of 0 and 1. */
	private function penalty(): int {
		$lines = array();
		$dark  = 0;
		for ( $i = 0; $i < $this->size; ++$i ) {
			$row = '';
			$col = '';
			for ( $j = 0; $j < $this->size; ++$j ) {
				$row  .= $this->dark[ $i ][ $j ] ? '1' : '0';
				$col  .= $this->dark[ $j ][ $i ] ? '1' : '0';
				$dark += $this->dark[ $i ][ $j ] ? 1 : 0;
				if ( $i > 0 && $j > 0 && $this->dark[ $i ][ $j ] === $this->dark[ $i - 1 ][ $j ] && $this->dark[ $i ][ $j ] === $this->dark[ $i ][ $j - 1 ] && $this->dark[ $i ][ $j ] === $this->dark[ $i - 1 ][ $j - 1 ] ) {
					$lines[] = 3;
				}
			}
			array_push( $lines, $row, $col );
		}
		$score = 0;
		foreach ( $lines as $line ) {
			if ( is_int( $line ) ) {
				$score += $line;
				continue;
			}
			preg_match_all( '/0{5,}|1{5,}/', $line, $runs );
			foreach ( $runs[0] as $run ) {
				$score += strlen( $run ) - 2;
			}
			$score += 40 * ( substr_count( '0000' . $line . '0000', '10111010000' ) + substr_count( '0000' . $line . '0000', '00001011101' ) );
		}
		$total = $this->size * $this->size;
		return $score + 10 * intdiv( abs( $dark * 20 - $total * 10 ), $total );
	}
}
