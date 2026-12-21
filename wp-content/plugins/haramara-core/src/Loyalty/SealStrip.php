<?php
/**
 * The face of the Apple Wallet pass: the card's track of brand seals.
 *
 * Draws the pass's strip image — the seals the web card shows on /lealtad,
 * one lit per visit — so a stamp lights a seal in Wallet too. The two seals
 * (assets/wallet/seal-on.png, seal-off.png) are the theme's logo exactly as
 * the web card draws it, ring and unlit filter included, on the pass's
 * ground; they live in the plugin because a pass must build whatever theme
 * is active. How they were made: docs/apple-wallet.md.
 *
 * Needs GD. Where it is missing, available() is false and WalletPass keeps
 * the counters it carried before.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lays out and draws the strip of seals.
 */
final class SealStrip {

	/** Seals on the face while the house has announced no goal (loyalty.js: TRACK). */
	public const TRACK = 10;

	/** The most seals a strip carries; a longer track stays a figure. */
	public const MAX_SEALS = 40;

	/** The pass's ground, noche (DESIGN.md). The two seal files are drawn on it. */
	public const GROUND = array( 13, 12, 10 );

	/** Apple's strip slot on a store card, in points. */
	private const WIDTH  = 375;
	private const HEIGHT = 144;

	/**
	 * Clear space kept around the track, in points. Wallet scales a strip to
	 * fill its slot and crops the rest; 13 above and below keeps every seal
	 * whole even where the slot is the shorter 123-point one.
	 */
	private const PAD_X = 24;
	private const PAD_Y = 13;

	/** Space between seals as a share of one seal: the web card's 0.7rem beside a 60px seal. */
	private const GAP = 0.185;

	/** Largest seal, in points: the seal files stay sharp up to here at @3x. */
	private const MAX_SEAL = 64;

	private const MAX_ROWS = 4;

	/**
	 * Drawn strips, by "size:on:scale" — one request builds each at most once.
	 *
	 * @var array<string,string>
	 */
	private static array $drawn = array();

	/**
	 * How the seals read for a card: `size` seals on the face, `on` of them
	 * lit. With a goal the face counts toward the next reward; without one it
	 * is a card of ten that starts over, and promises nothing. Keep in step
	 * with `track()` in assets/js/loyalty.js.
	 *
	 * @param array<string,int|string> $card Card payload (Members).
	 * @return array{size:int,on:int}
	 */
	public static function track( array $card ): array {
		$goal  = max( 0, (int) ( $card['goal'] ?? 0 ) );
		$size  = $goal > 0 ? $goal : self::TRACK;
		$count = max( 0, (int) ( $goal > 0 ? ( $card['balance'] ?? 0 ) : ( $card['stamps'] ?? 0 ) ) );

		// A card that just lit its last seal reads full, not empty.
		$on = $count % $size;
		if ( 0 === $on && $count > 0 ) {
			$on = $size;
		}

		return array(
			'size' => $size,
			'on'   => $on,
		);
	}

	/**
	 * Whether a track of this many seals can be drawn here.
	 *
	 * @param int $size Seals on the face.
	 */
	public static function available( int $size ): bool {
		return $size >= 1
			&& $size <= self::MAX_SEALS
			&& function_exists( 'imagecreatetruecolor' )
			&& function_exists( 'imagecreatefrompng' )
			&& function_exists( 'imagecopyresampled' )
			&& function_exists( 'imagepng' )
			&& is_readable( self::dir() . 'seal-on.png' )
			&& is_readable( self::dir() . 'seal-off.png' );
	}

	/**
	 * The strip as PNG bytes, or null when it cannot be drawn.
	 *
	 * @param int $size  Seals on the face.
	 * @param int $on    How many of them are lit.
	 * @param int $scale Pixels per point: 1 for strip.png, 2 for strip@2x.png, 3 for strip@3x.png.
	 */
	public static function png( int $size, int $on, int $scale ): ?string {
		if ( ! self::available( $size ) || $scale < 1 || $scale > 3 ) {
			return null;
		}

		$on  = max( 0, min( $size, $on ) );
		$key = $size . ':' . $on . ':' . $scale;
		if ( isset( self::$drawn[ $key ] ) ) {
			return self::$drawn[ $key ];
		}

		$lit    = imagecreatefrompng( self::dir() . 'seal-on.png' );
		$unlit  = imagecreatefrompng( self::dir() . 'seal-off.png' );
		$canvas = imagecreatetruecolor( self::WIDTH * $scale, self::HEIGHT * $scale );
		if ( false === $lit || false === $unlit || false === $canvas ) {
			return null;
		}

		$ground = imagecolorallocate( $canvas, self::GROUND[0], self::GROUND[1], self::GROUND[2] );
		if ( false === $ground ) {
			return null;
		}
		imagefilledrectangle( $canvas, 0, 0, self::WIDTH * $scale - 1, self::HEIGHT * $scale - 1, $ground );

		$box    = self::layout( $size );
		$step   = $box['seal'] * ( 1 + self::GAP );
		$rows   = (int) ceil( $size / $box['cols'] );
		$left   = ( self::WIDTH - ( $box['cols'] * $step - $box['seal'] * self::GAP ) ) / 2;
		$top    = ( self::HEIGHT - ( $rows * $step - $box['seal'] * self::GAP ) ) / 2;
		$pixels = (int) round( $box['seal'] * $scale );

		for ( $i = 0; $i < $size; $i++ ) {
			$seal = $i < $on ? $lit : $unlit;
			imagecopyresampled(
				$canvas,
				$seal,
				(int) round( ( $left + ( $i % $box['cols'] ) * $step ) * $scale ),
				(int) round( ( $top + intdiv( $i, $box['cols'] ) * $step ) * $scale ),
				0,
				0,
				$pixels,
				$pixels,
				imagesx( $seal ),
				imagesy( $seal )
			);
		}

		ob_start();
		$written = imagepng( $canvas, null, 9 );
		$bytes   = (string) ob_get_clean();
		if ( ! $written || '' === $bytes ) {
			return null;
		}

		self::$drawn[ $key ] = $bytes;
		return $bytes;
	}

	/**
	 * The largest seal that fits the strip for a track: how many to a row,
	 * and the seal's size in points. A card of ten comes out as two rows of
	 * five, like the web card.
	 *
	 * @param int $size Seals on the face.
	 * @return array{cols:int,seal:float}
	 */
	private static function layout( int $size ): array {
		$best = array(
			'cols' => $size,
			'seal' => 0.0,
		);

		for ( $rows = 1; $rows <= self::MAX_ROWS; $rows++ ) {
			$cols = (int) ceil( $size / $rows );
			$seal = min(
				( self::HEIGHT - 2 * self::PAD_Y ) / ( $rows + ( $rows - 1 ) * self::GAP ),
				( self::WIDTH - 2 * self::PAD_X ) / ( $cols + ( $cols - 1 ) * self::GAP ),
				(float) self::MAX_SEAL
			);
			if ( $seal > $best['seal'] ) {
				$best = array(
					'cols' => $cols,
					'seal' => $seal,
				);
			}
		}

		return $best;
	}

	/** Where the seal files live: the plugin's assets/wallet/. */
	private static function dir(): string {
		return trailingslashit( dirname( __DIR__, 2 ) ) . 'assets/wallet/';
	}
}
