<?php
/**
 * The face of the wallet passes: the card's track of brand seals.
 *
 * Draws the seals the web card shows on /lealtad, one lit per visit, as the
 * picture each wallet puts on its pass — so a stamp lights a seal there too:
 *
 *  - Apple Wallet: the pass's strip image, built into every .pkpass at three
 *    densities (png(), used by WalletPass).
 *  - Google Wallet: the pass's hero image, which Google fetches from a public
 *    address (hero(), published by SealImage and named by GoogleWallet).
 *
 * The two seals (assets/wallet/seal-on.png, seal-off.png) are the theme's
 * logo exactly as the web card draws it, ring and unlit filter included, on
 * the passes' ground; they live in the plugin because a pass must build
 * whatever theme is active. How they were made: docs/apple-wallet.md.
 *
 * Needs GD. Where it is missing, available() is false and each pass keeps
 * the figures it carried before.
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

	/** The passes' ground, noche (DESIGN.md). The two seal files are drawn on it. */
	public const GROUND = array( 13, 12, 10 );

	/** Space between seals as a share of one seal: the web card's 0.7rem beside a 60px seal. */
	private const GAP = 0.185;

	/**
	 * Apple's strip slot on a store card, in points, and the track's place in
	 * it. Wallet scales a strip to fill its slot and crops the rest; 13 clear
	 * above and below keeps every seal whole even where the slot is the
	 * shorter 123-point one. A seal is never larger than 64 points: the seal
	 * files stay sharp up to there at @3x.
	 */
	private const STRIP = array(
		'width'    => 375,
		'height'   => 144,
		'pad_x'    => 24,
		'pad_y'    => 13,
		'max_seal' => 64.0,
		'max_rows' => 4,
	);

	/**
	 * Google's hero image, in pixels, and the track's place in it.
	 *
	 * The size is the one Google's brand guidelines ask for (1032 x 812, "square
	 * or almost square", read December 2026), with their clear space above and
	 * below: 20dp, which is 60 px where the picture spans a phone. This frame
	 * is tall where Apple's is a band, so the track follows the web card
	 * rather than the strip: a seal is the one that goes five to a row, and a
	 * longer card adds rows instead of shrinking — two rows for a card of ten,
	 * as on the Apple pass, four for twenty. Past twenty the seals get smaller
	 * so the card still fits.
	 */
	private const HERO = array(
		'width'    => 1032,
		'height'   => 812,
		'pad_x'    => 80,
		'pad_y'    => 60,
		'max_seal' => ( 1032 - 2 * 80 ) / ( 5 + 4 * self::GAP ),
		'max_rows' => 8,
	);

	/**
	 * Generation of the hero's drawing. Bump it when draw() or layout() change
	 * what the hero looks like; hero_look() already follows the frame and the
	 * two seal files by itself.
	 */
	private const HERO_DESIGN = 1;

	/**
	 * Drawn pictures, by "frame:size:on:scale" — one request builds each at most once.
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
	 * The Apple pass's strip as PNG bytes, or null when it cannot be drawn.
	 *
	 * @param int $size  Seals on the face.
	 * @param int $on    How many of them are lit.
	 * @param int $scale Pixels per point: 1 for strip.png, 2 for strip@2x.png, 3 for strip@3x.png.
	 */
	public static function png( int $size, int $on, int $scale ): ?string {
		if ( $scale < 1 || $scale > 3 ) {
			return null;
		}
		return self::draw( self::STRIP, $size, $on, $scale );
	}

	/**
	 * The Google pass's hero image as PNG bytes, or null when it cannot be drawn.
	 *
	 * @param int $size Seals on the face.
	 * @param int $on   How many of them are lit.
	 */
	public static function hero( int $size, int $on ): ?string {
		return self::draw( self::HERO, $size, $on, 1 );
	}

	/**
	 * A short mark of everything the hero is made from: the frame, the ground,
	 * the two seal files and HERO_DESIGN. SealImage puts it in each picture's
	 * address, so a new logo or a new layout is a new address — and no pass
	 * is left showing a copy of the old picture under the old one.
	 */
	public static function hero_look(): string {
		static $look = null;
		if ( null === $look ) {
			$look = substr(
				md5(
					self::HERO_DESIGN . '|' . wp_json_encode( array( self::HERO, self::GAP, self::GROUND ) )
					. '|' . md5_file( self::dir() . 'seal-on.png' ) . '|' . md5_file( self::dir() . 'seal-off.png' )
				),
				0,
				10
			);
		}
		return $look;
	}

	/**
	 * The track drawn into a frame: the seals centred on the ground, lit ones
	 * first, a short last row starting at the left like the web card's.
	 *
	 * @param array{width:int,height:int,pad_x:int,pad_y:int,max_seal:float,max_rows:int} $frame STRIP or HERO.
	 * @param int                                                                         $size  Seals on the face.
	 * @param int                                                                         $on    How many of them are lit.
	 * @param int                                                                         $scale Pixels per unit of the frame.
	 */
	private static function draw( array $frame, int $size, int $on, int $scale ): ?string {
		if ( ! self::available( $size ) ) {
			return null;
		}

		$on  = max( 0, min( $size, $on ) );
		$key = $frame['width'] . 'x' . $frame['height'] . ':' . $size . ':' . $on . ':' . $scale;
		if ( isset( self::$drawn[ $key ] ) ) {
			return self::$drawn[ $key ];
		}

		$lit    = imagecreatefrompng( self::dir() . 'seal-on.png' );
		$unlit  = imagecreatefrompng( self::dir() . 'seal-off.png' );
		$canvas = imagecreatetruecolor( $frame['width'] * $scale, $frame['height'] * $scale );
		if ( false === $lit || false === $unlit || false === $canvas ) {
			return null;
		}

		$ground = imagecolorallocate( $canvas, self::GROUND[0], self::GROUND[1], self::GROUND[2] );
		if ( false === $ground ) {
			return null;
		}
		imagefilledrectangle( $canvas, 0, 0, $frame['width'] * $scale - 1, $frame['height'] * $scale - 1, $ground );

		$box    = self::layout( $frame, $size );
		$step   = $box['seal'] * ( 1 + self::GAP );
		$rows   = (int) ceil( $size / $box['cols'] );
		$left   = ( $frame['width'] - ( $box['cols'] * $step - $box['seal'] * self::GAP ) ) / 2;
		$top    = ( $frame['height'] - ( $rows * $step - $box['seal'] * self::GAP ) ) / 2;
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
	 * The largest seal that fits a frame for a track: how many to a row, and
	 * the seal's size in the frame's units. Of two arrangements with the same
	 * seal, the one with fewer rows wins — which is how a card of ten comes
	 * out as two rows of five in both frames, like the web card.
	 *
	 * @param array{width:int,height:int,pad_x:int,pad_y:int,max_seal:float,max_rows:int} $frame STRIP or HERO.
	 * @param int                                                                         $size  Seals on the face.
	 * @return array{cols:int,seal:float}
	 */
	private static function layout( array $frame, int $size ): array {
		$best = array(
			'cols' => $size,
			'seal' => 0.0,
		);

		for ( $rows = 1; $rows <= $frame['max_rows']; $rows++ ) {
			$cols = (int) ceil( $size / $rows );
			$seal = min(
				( $frame['height'] - 2 * $frame['pad_y'] ) / ( $rows + ( $rows - 1 ) * self::GAP ),
				( $frame['width'] - 2 * $frame['pad_x'] ) / ( $cols + ( $cols - 1 ) * self::GAP ),
				$frame['max_seal']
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
