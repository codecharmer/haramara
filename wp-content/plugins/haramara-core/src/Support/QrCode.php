<?php
/**
 * QR Code encoder.
 *
 * A small, dependency-free implementation of ISO/IEC 18004 that covers exactly
 * what the loyalty card needs: byte mode, error-correction level M, symbol
 * versions 1–10 (up to 213 bytes). The smallest version that fits is chosen
 * automatically, all eight data masks are scored with the standard penalty
 * rules, and the result is returned as a plain module matrix or as an SVG.
 *
 * Pure PHP on purpose — no WordPress calls — so it can be exercised outside a
 * WordPress bootstrap. The structure follows the well-known reference layout
 * (function patterns → zig-zag codeword placement → mask selection).
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encodes a string as a QR Code symbol (byte mode, level M, versions 1–10).
 */
final class QrCode {

	/** Largest symbol version this encoder builds (57×57 modules, 213 bytes). */
	private const MAX_VERSION = 10;

	/** Light margin, in modules, the spec requires around every symbol. */
	private const QUIET_ZONE = 4;

	/**
	 * Data codewords per version at level M (ISO/IEC 18004, table 9).
	 *
	 * @var array<int,int>
	 */
	private const DATA_CODEWORDS = array(
		1  => 16,
		2  => 28,
		3  => 44,
		4  => 64,
		5  => 86,
		6  => 108,
		7  => 124,
		8  => 154,
		9  => 182,
		10 => 216,
	);

	/**
	 * Error-correction codewords in EACH block, per version, at level M.
	 *
	 * @var array<int,int>
	 */
	private const EC_CODEWORDS_PER_BLOCK = array(
		1  => 10,
		2  => 16,
		3  => 26,
		4  => 18,
		5  => 24,
		6  => 16,
		7  => 18,
		8  => 22,
		9  => 22,
		10 => 26,
	);

	/**
	 * Number of Reed-Solomon blocks per version at level M.
	 *
	 * @var array<int,int>
	 */
	private const BLOCK_COUNT = array(
		1  => 1,
		2  => 1,
		3  => 1,
		4  => 2,
		5  => 2,
		6  => 4,
		7  => 4,
		8  => 4,
		9  => 5,
		10 => 5,
	);

	/**
	 * Symbol version (1–10).
	 *
	 * @var int
	 */
	private int $version;

	/**
	 * Symbol width and height in modules: 17 + 4 × version.
	 *
	 * @var int
	 */
	private int $size;

	/**
	 * Module colours, [row][column] => true when dark.
	 *
	 * @var array<int,array<int,bool>>
	 */
	private array $modules;

	/**
	 * Function-pattern map, [row][column] => true when the module belongs to a
	 * finder/timing/alignment/format/version pattern and must not carry data
	 * or be masked.
	 *
	 * @var array<int,array<int,bool>>
	 */
	private array $reserved;

	// ---------------------------------------------------------------------
	// Public API.
	// ---------------------------------------------------------------------

	/**
	 * Encode a string and return its module matrix, without the quiet zone.
	 *
	 * @param string $text Bytes to encode (any encoding; taken as raw bytes).
	 * @return array<int,array<int,bool>>|null [row][column] => true when dark, or null when the text does not fit in a version-10 symbol.
	 */
	public static function matrix( string $text ): ?array {
		$version = self::version_for( strlen( $text ) );
		if ( 0 === $version ) {
			return null;
		}

		$symbol = new self( $version );
		$symbol->draw_function_patterns();
		$symbol->draw_codewords( self::interleave( self::data_codewords( $text, $version ), $version ) );
		$symbol->apply_best_mask();

		return $symbol->modules;
	}

	/**
	 * Encode a string as a standalone SVG document: a light background plus
	 * one dark path, with the 4-module quiet zone baked into the viewBox.
	 *
	 * @param string $text  Bytes to encode.
	 * @param string $dark  CSS colour of the dark modules.
	 * @param string $light CSS colour of the background.
	 * @return string SVG markup, or '' when the text does not fit.
	 */
	public static function svg( string $text, string $dark = '#000000', string $light = '#ffffff' ): string {
		$matrix = self::matrix( $text );
		if ( null === $matrix ) {
			return '';
		}

		$path = '';
		foreach ( $matrix as $y => $row ) {
			$width = count( $row );
			$run   = 0;
			// One sub-path per horizontal run of dark modules; the extra
			// iteration at $x === $width flushes a run that touches the edge.
			for ( $x = 0; $x <= $width; $x++ ) {
				if ( $x < $width && $row[ $x ] ) {
					++$run;
					continue;
				}
				if ( $run > 0 ) {
					$path .= sprintf( 'M%d %dh%dv1h-%dz', $x - $run + self::QUIET_ZONE, $y + self::QUIET_ZONE, $run, $run );
					$run   = 0;
				}
			}
		}

		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" shape-rendering="crispEdges"><rect width="%1$d" height="%1$d" fill="%2$s"/><path d="%3$s" fill="%4$s"/></svg>',
			count( $matrix ) + 2 * self::QUIET_ZONE,
			htmlspecialchars( $light, ENT_QUOTES ),
			$path,
			htmlspecialchars( $dark, ENT_QUOTES )
		);
	}

	// ---------------------------------------------------------------------
	// Data encoding.
	// ---------------------------------------------------------------------

	/**
	 * Smallest version whose level-M byte-mode capacity holds this many bytes.
	 *
	 * @param int $length Payload length in bytes.
	 * @return int Version 1–10, or 0 when nothing fits.
	 */
	private static function version_for( int $length ): int {
		for ( $version = 1; $version <= self::MAX_VERSION; $version++ ) {
			// 4 bits of mode indicator plus the character-count field precede the payload.
			$capacity = intdiv( self::DATA_CODEWORDS[ $version ] * 8 - 4 - self::count_bits( $version ), 8 );
			if ( $length <= $capacity ) {
				return $version;
			}
		}
		return 0;
	}

	/**
	 * Width of the byte-mode character-count field: 8 bits up to version 9,
	 * 16 bits from version 10.
	 *
	 * @param int $version Symbol version.
	 * @return int
	 */
	private static function count_bits( int $version ): int {
		return $version <= 9 ? 8 : 16;
	}

	/**
	 * The data codewords for a payload: mode indicator, length, bytes,
	 * terminator, then the alternating pad bytes that fill the symbol.
	 *
	 * @param string $text    Bytes to encode.
	 * @param int    $version Symbol version (already known to fit).
	 * @return array<int,int>
	 */
	private static function data_codewords( string $text, int $version ): array {
		$length   = strlen( $text );
		$capacity = self::DATA_CODEWORDS[ $version ] * 8;

		// 0100 = byte mode.
		$bits = '0100' . str_pad( decbin( $length ), self::count_bits( $version ), '0', STR_PAD_LEFT );
		for ( $i = 0; $i < $length; $i++ ) {
			$bits .= str_pad( decbin( ord( $text[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		}

		// Terminator (up to four zero bits), then zero-fill to a byte boundary.
		$bits .= str_repeat( '0', min( 4, $capacity - strlen( $bits ) ) );
		$bits .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );

		$codewords = array();
		foreach ( str_split( $bits, 8 ) as $byte ) {
			$codewords[] = (int) bindec( $byte );
		}

		// Pad codewords 0xEC and 0x11 alternate until the data capacity is full.
		$pad     = 0xEC;
		$missing = self::DATA_CODEWORDS[ $version ] - count( $codewords );
		for ( $i = 0; $i < $missing; $i++ ) {
			$codewords[] = $pad;
			$pad        ^= 0xEC ^ 0x11;
		}

		return $codewords;
	}

	/**
	 * Split the data into Reed-Solomon blocks, append each block's error
	 * correction, and interleave everything into the final codeword stream.
	 *
	 * When the data does not divide evenly, the FIRST blocks are one codeword
	 * shorter than the rest ("short" blocks).
	 *
	 * @param array<int,int> $data    Data codewords.
	 * @param int            $version Symbol version.
	 * @return array<int,int>
	 */
	private static function interleave( array $data, int $version ): array {
		$block_count = self::BLOCK_COUNT[ $version ];
		$ec_length   = self::EC_CODEWORDS_PER_BLOCK[ $version ];
		$total       = count( $data ) + $block_count * $ec_length;
		$short_len   = intdiv( $total, $block_count ); // Data + EC length of a short block.
		$short_count = $block_count - $total % $block_count;
		$divisor     = self::rs_divisor( $ec_length );

		$blocks = array();
		$offset = 0;
		for ( $i = 0; $i < $block_count; $i++ ) {
			$data_len = $short_len - $ec_length + ( $i < $short_count ? 0 : 1 );
			$chunk    = array_slice( $data, $offset, $data_len );
			$offset  += $data_len;
			$ecc      = self::rs_remainder( $chunk, $divisor );
			if ( $i < $short_count ) {
				$chunk[] = 0; // Placeholder so every block has the same length; skipped below.
			}
			$blocks[] = array_merge( $chunk, $ecc );
		}

		$result      = array();
		$placeholder = $short_len - $ec_length;
		for ( $i = 0; $i <= $short_len; $i++ ) {
			foreach ( $blocks as $j => $block ) {
				if ( $i !== $placeholder || $j >= $short_count ) {
					$result[] = $block[ $i ];
				}
			}
		}

		return $result;
	}

	// ---------------------------------------------------------------------
	// Reed-Solomon over GF(2^8).
	// ---------------------------------------------------------------------

	/**
	 * Generator polynomial (x - 2^0)(x - 2^1)…(x - 2^(degree-1)), highest
	 * coefficient first with the leading 1 dropped.
	 *
	 * @param int $degree Number of error-correction codewords.
	 * @return array<int,int>
	 */
	private static function rs_divisor( int $degree ): array {
		$result                = array_fill( 0, $degree, 0 );
		$result[ $degree - 1 ] = 1;

		$root = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$result[ $j ] = self::gf_multiply( $result[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$result[ $j ] ^= $result[ $j + 1 ];
				}
			}
			$root = self::gf_multiply( $root, 0x02 );
		}

		return $result;
	}

	/**
	 * Error-correction codewords: the remainder of data ÷ generator.
	 *
	 * @param array<int,int> $data    Data codewords of one block.
	 * @param array<int,int> $divisor Generator polynomial from rs_divisor().
	 * @return array<int,int>
	 */
	private static function rs_remainder( array $data, array $divisor ): array {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $byte ) {
			$factor   = $byte ^ (int) array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coefficient ) {
				$result[ $i ] ^= self::gf_multiply( $coefficient, $factor );
			}
		}
		return $result;
	}

	/**
	 * Multiply two field elements modulo the QR polynomial
	 * x^8 + x^4 + x^3 + x^2 + 1 (0x11D).
	 *
	 * @param int $x First factor (0–255).
	 * @param int $y Second factor (0–255).
	 * @return int
	 */
	private static function gf_multiply( int $x, int $y ): int {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z;
	}

	// ---------------------------------------------------------------------
	// Symbol construction.
	// ---------------------------------------------------------------------

	/**
	 * Start an all-light symbol of the given version.
	 *
	 * @param int $version Symbol version (1–10).
	 */
	private function __construct( int $version ) {
		$this->version  = $version;
		$this->size     = 17 + 4 * $version;
		$row            = array_fill( 0, $this->size, false );
		$this->modules  = array_fill( 0, $this->size, $row );
		$this->reserved = array_fill( 0, $this->size, $row );
	}

	/**
	 * Colour a function module and mark it off-limits to data and masking.
	 *
	 * @param int  $x    Column.
	 * @param int  $y    Row.
	 * @param bool $dark Module colour.
	 */
	private function set_function( int $x, int $y, bool $dark ): void {
		$this->modules[ $y ][ $x ]  = $dark;
		$this->reserved[ $y ][ $x ] = true;
	}

	/**
	 * Draw every fixed pattern: timing, finders, alignment, and the format
	 * and version areas (format with a dummy mask — it is redrawn per mask).
	 */
	private function draw_function_patterns(): void {
		// Timing patterns along row 6 and column 6; the finders overwrite their ends.
		for ( $i = 0; $i < $this->size; $i++ ) {
			$this->set_function( 6, $i, 0 === $i % 2 );
			$this->set_function( $i, 6, 0 === $i % 2 );
		}

		// Three finders, centred 3 modules in from each of their corners.
		$this->draw_finder( 3, 3 );
		$this->draw_finder( $this->size - 4, 3 );
		$this->draw_finder( 3, $this->size - 4 );

		// Alignment patterns on every grid crossing except the finder corners.
		$positions = $this->alignment_positions();
		$last      = count( $positions ) - 1;
		foreach ( $positions as $i => $x ) {
			foreach ( $positions as $j => $y ) {
				$on_finder = ( 0 === $i && 0 === $j ) || ( 0 === $i && $last === $j ) || ( $last === $i && 0 === $j );
				if ( ! $on_finder ) {
					$this->draw_alignment( $x, $y );
				}
			}
		}

		$this->draw_format_bits( 0 );
		$this->draw_version();
	}

	/**
	 * A 7×7 finder with its one-module light separator (9×9 footprint,
	 * clipped at the symbol edge).
	 *
	 * @param int $cx Centre column.
	 * @param int $cy Centre row.
	 */
	private function draw_finder( int $cx, int $cy ): void {
		for ( $dy = -4; $dy <= 4; $dy++ ) {
			for ( $dx = -4; $dx <= 4; $dx++ ) {
				$x = $cx + $dx;
				$y = $cy + $dy;
				if ( $x < 0 || $x >= $this->size || $y < 0 || $y >= $this->size ) {
					continue;
				}
				// Chebyshev rings: 0–1 dark core, 2 light, 3 dark, 4 light separator.
				$ring = max( abs( $dx ), abs( $dy ) );
				$this->set_function( $x, $y, 2 !== $ring && 4 !== $ring );
			}
		}
	}

	/**
	 * A 5×5 alignment pattern: dark ring, light ring, dark centre.
	 *
	 * @param int $cx Centre column.
	 * @param int $cy Centre row.
	 */
	private function draw_alignment( int $cx, int $cy ): void {
		for ( $dy = -2; $dy <= 2; $dy++ ) {
			for ( $dx = -2; $dx <= 2; $dx++ ) {
				$ring = max( abs( $dx ), abs( $dy ) );
				$this->set_function( $cx + $dx, $cy + $dy, 1 !== $ring );
			}
		}
	}

	/**
	 * Centre coordinates shared by the alignment-pattern rows and columns.
	 * Version 1 has none; 2–6 have two; 7–10 have three. The first is always
	 * 6, the last always size − 7, the rest evenly stepped (an even step).
	 *
	 * @return array<int,int>
	 */
	private function alignment_positions(): array {
		if ( 1 === $this->version ) {
			return array();
		}

		$count = intdiv( $this->version, 7 ) + 2;
		// ceil( ( size − 13 ) / ( 2·count − 2 ) ) × 2, in integer arithmetic.
		$span = $this->version * 4 + 4;
		$gaps = $count * 2 - 2;
		$step = intdiv( $span + $gaps - 1, $gaps ) * 2;

		// Walk inwards from the far edge, inserting each centre right after the leading 6.
		$positions = array( 6 );
		$pos       = $this->size - 7;
		for ( $i = 1; $i < $count; $i++ ) {
			array_splice( $positions, 1, 0, array( $pos ) );
			$pos -= $step;
		}

		return $positions;
	}

	/**
	 * Draw both copies of the 15-bit format information for a mask.
	 *
	 * The five data bits are the level indicator (M = 00) followed by the mask
	 * number, protected by a (15,5) BCH code with generator 0x537 and XORed
	 * with 0x5412 so the area is never all light.
	 *
	 * @param int $mask Mask pattern 0–7.
	 */
	private function draw_format_bits( int $mask ): void {
		$data      = $mask; // Level M's two indicator bits are 00, so only the mask remains.
		$remainder = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$remainder = ( $remainder << 1 ) ^ ( ( $remainder >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $remainder ) ^ 0x5412;

		// First copy, wrapped around the top-left finder (skipping the timing lines).
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set_function( 8, $i, self::bit( $bits, $i ) );
		}
		$this->set_function( 8, 7, self::bit( $bits, 6 ) );
		$this->set_function( 8, 8, self::bit( $bits, 7 ) );
		$this->set_function( 7, 8, self::bit( $bits, 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set_function( 14 - $i, 8, self::bit( $bits, $i ) );
		}

		// Second copy, split between the top-right and bottom-left finders.
		for ( $i = 0; $i < 8; $i++ ) {
			$this->set_function( $this->size - 1 - $i, 8, self::bit( $bits, $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set_function( 8, $this->size - 15 + $i, self::bit( $bits, $i ) );
		}

		// The module above the bottom-left format strip is always dark.
		$this->set_function( 8, $this->size - 8, true );
	}

	/**
	 * Draw both copies of the 18-bit version information (versions 7+ only):
	 * the 6-bit version number with a (18,6) BCH code, generator 0x1F25.
	 */
	private function draw_version(): void {
		if ( $this->version < 7 ) {
			return;
		}

		$remainder = $this->version;
		for ( $i = 0; $i < 12; $i++ ) {
			$remainder = ( $remainder << 1 ) ^ ( ( $remainder >> 11 ) * 0x1F25 );
		}
		$bits = ( $this->version << 12 ) | $remainder;

		// A 3×6 block beside the top-right finder and its transpose beside the bottom-left one.
		for ( $i = 0; $i < 18; $i++ ) {
			$dark = self::bit( $bits, $i );
			$a    = $this->size - 11 + $i % 3;
			$b    = intdiv( $i, 3 );
			$this->set_function( $a, $b, $dark );
			$this->set_function( $b, $a, $dark );
		}
	}

	/**
	 * Lay the interleaved codewords into the free modules in the standard
	 * zig-zag: two-module columns from the right edge leftwards, alternating
	 * upwards and downwards, most significant bit first. Any modules left over
	 * (remainder bits) stay light.
	 *
	 * @param array<int,int> $codewords Interleaved data + error-correction codewords.
	 */
	private function draw_codewords( array $codewords ): void {
		$bit_count = count( $codewords ) * 8;
		$index     = 0;

		for ( $right = $this->size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5; // The vertical timing pattern occupies column 6; step over it.
			}
			for ( $vert = 0; $vert < $this->size; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x      = $right - $j;
					$upward = 0 === ( ( $right + 1 ) & 2 );
					$y      = $upward ? $this->size - 1 - $vert : $vert;
					if ( $this->reserved[ $y ][ $x ] || $index >= $bit_count ) {
						continue;
					}
					$this->modules[ $y ][ $x ] = self::bit( $codewords[ $index >> 3 ], 7 - ( $index & 7 ) );
					++$index;
				}
			}
		}
	}

	// ---------------------------------------------------------------------
	// Masking.
	// ---------------------------------------------------------------------

	/**
	 * Try all eight masks and keep the one with the lowest penalty score.
	 */
	private function apply_best_mask(): void {
		$best   = 0;
		$lowest = PHP_INT_MAX;

		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->apply_mask( $mask );
			$this->draw_format_bits( $mask );
			$penalty = $this->penalty();
			if ( $penalty < $lowest ) {
				$best   = $mask;
				$lowest = $penalty;
			}
			$this->apply_mask( $mask ); // XOR is its own inverse: this undoes the mask.
		}

		$this->apply_mask( $best );
		$this->draw_format_bits( $best );
	}

	/**
	 * XOR a mask pattern over every data module (function modules are spared).
	 *
	 * @param int $mask Mask pattern 0–7.
	 */
	private function apply_mask( int $mask ): void {
		for ( $y = 0; $y < $this->size; $y++ ) {
			for ( $x = 0; $x < $this->size; $x++ ) {
				if ( $this->reserved[ $y ][ $x ] ) {
					continue;
				}
				switch ( $mask ) {
					case 0:
						$invert = 0 === ( $x + $y ) % 2;
						break;
					case 1:
						$invert = 0 === $y % 2;
						break;
					case 2:
						$invert = 0 === $x % 3;
						break;
					case 3:
						$invert = 0 === ( $x + $y ) % 3;
						break;
					case 4:
						$invert = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2;
						break;
					case 5:
						$invert = 0 === ( $x * $y ) % 2 + ( $x * $y ) % 3;
						break;
					case 6:
						$invert = 0 === ( ( $x * $y ) % 2 + ( $x * $y ) % 3 ) % 2;
						break;
					default:
						$invert = 0 === ( ( $x + $y ) % 2 + ( $x * $y ) % 3 ) % 2;
				}
				if ( $invert ) {
					$this->modules[ $y ][ $x ] = ! $this->modules[ $y ][ $x ];
				}
			}
		}
	}

	/**
	 * Penalty score of the current symbol under the four standard rules:
	 * long same-colour runs, 2×2 blocks, finder look-alikes, and dark/light
	 * imbalance. Lower is easier to scan.
	 *
	 * @return int
	 */
	private function penalty(): int {
		$score   = 0;
		$dark    = 0;
		$rows    = array();
		$columns = array_fill( 0, $this->size, '' );

		for ( $y = 0; $y < $this->size; $y++ ) {
			$row = '';
			for ( $x = 0; $x < $this->size; $x++ ) {
				$bit            = $this->modules[ $y ][ $x ] ? '1' : '0';
				$row           .= $bit;
				$columns[ $x ] .= $bit;
				if ( '1' === $bit ) {
					++$dark;
				}
			}
			$rows[] = $row;
		}

		// Rules 1 and 3, along every row and every column.
		foreach ( array_merge( $rows, $columns ) as $line ) {
			$score += self::line_penalty( $line );
		}

		// Rule 2: 3 points for each 2×2 block of one colour (overlaps count).
		for ( $y = 0; $y < $this->size - 1; $y++ ) {
			for ( $x = 0; $x < $this->size - 1; $x++ ) {
				$colour = $this->modules[ $y ][ $x ];
				if (
					$colour === $this->modules[ $y ][ $x + 1 ]
					&& $colour === $this->modules[ $y + 1 ][ $x ]
					&& $colour === $this->modules[ $y + 1 ][ $x + 1 ]
				) {
					$score += 3;
				}
			}
		}

		// Rule 4: 10 points for every full 5% the dark share strays from 50%.
		$total  = $this->size * $this->size;
		$steps  = intdiv( abs( $dark * 20 - $total * 10 ) + $total - 1, $total ) - 1;
		$score += max( 0, $steps ) * 10;

		return $score;
	}

	/**
	 * Rule 1 and rule 3 penalties for one row or column.
	 *
	 * @param string $line The line as a string of '0' (light) and '1' (dark).
	 * @return int
	 */
	private static function line_penalty( string $line ): int {
		$score = 0;

		// Rule 1: a run of 5 same-colour modules costs 3, plus 1 per extra module.
		if ( preg_match_all( '/0{5,}|1{5,}/', $line, $runs ) > 0 ) {
			foreach ( $runs[0] as $run ) {
				$score += strlen( $run ) - 2;
			}
		}

		// Rule 3: the finder's 1:1:3:1:1 signature next to four light modules.
		$score += 40 * ( substr_count( $line, '10111010000' ) + substr_count( $line, '00001011101' ) );

		return $score;
	}

	/**
	 * Whether bit $index (0 = least significant) of $value is set.
	 *
	 * @param int $value Integer to read.
	 * @param int $index Bit position.
	 * @return bool
	 */
	private static function bit( int $value, int $index ): bool {
		return 1 === ( ( $value >> $index ) & 1 );
	}
}
