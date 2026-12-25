<?php
/**
 * The card's seals as a public picture — the face of the Google Wallet pass.
 *
 * Google does not take a picture's bytes. A pass names an address, and
 * Google's servers fetch the picture from it and keep their own copy (the
 * API's `Image` is a "wrapping type for Google hosted images"). So each state
 * of the track — "3 of 10 lit" — is drawn once (SealStrip::hero()) and kept
 * as a plain PNG under uploads, where the web server hands it over without
 * starting PHP.
 *
 * Files rather than a route that draws on request, because Google fetches the
 * picture while WE are waiting on its answer to the call that names it. A
 * route would need a second PHP worker and a whole WordPress boot inside that
 * call's few seconds, on every fetch, and would be an open address that makes
 * the server draw; a file is as dependable as the pass's logo, which is
 * served the same way. Drawn when first needed rather than shipped with the
 * plugin, because the track's length is the owner's setting: a file per
 * state of every possible goal would be some 860 pictures.
 *
 * The address depends on the seal state alone, never on a card. Every card
 * with three of ten lit shares one file, the address says nothing about who
 * holds it, and a state's picture never changes — so it does not matter
 * whether or for how long Google keeps its copy (its documentation does not
 * say). A new look is a new address by itself: the name carries
 * SealStrip::hero_look(), which changes with the seal files and the layout.
 *
 * Google's requirements for a pass image, from its loyalty FAQ and brand
 * guidelines (read December 2026): PNG, on HTTPS, reachable without a
 * redirect. The first two are this site's; the third is why the address is
 * the file itself and carries no query string.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publishes the seal track's pictures under uploads.
 */
final class SealImage {

	/** Directory under uploads. Nothing in it is private. */
	private const DIR = 'haramara-lealtad';

	/**
	 * Public address of the picture for a seal state, drawing it first if this
	 * is the first card to reach that state. Null where it cannot be had — no
	 * GD, a track too long to draw, uploads not writable — and the pass keeps
	 * its count alone.
	 *
	 * @param int $size Seals on the face.
	 * @param int $on   How many of them are lit.
	 */
	public static function url( int $size, int $on ): ?string {
		if ( ! SealStrip::available( $size ) ) {
			return null;
		}

		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$on   = max( 0, min( $size, $on ) );
		$name = sprintf( 'sellos-%s-%d-de-%d.png', SealStrip::hero_look(), $on, $size );
		$dir  = trailingslashit( (string) $uploads['basedir'] ) . self::DIR;
		$file = $dir . '/' . $name;

		if ( ! self::stored( $file ) && ! self::store( $dir, $file, $size, $on ) ) {
			return null;
		}

		return trailingslashit( (string) $uploads['baseurl'] ) . self::DIR . '/' . $name;
	}

	/**
	 * Whether a state's picture is already on disk.
	 *
	 * @param string $file Absolute path.
	 */
	private static function stored( string $file ): bool {
		return is_file( $file ) && filesize( $file ) > 0;
	}

	/**
	 * Draw a state's picture and put it in place.
	 *
	 * Written beside its final name and then moved onto it: Google is never
	 * handed half a picture, and two requests that reach the same state at
	 * once cannot tear the file between them.
	 *
	 * @param string $dir  Directory the pictures live in.
	 * @param string $file Absolute path of this state's picture.
	 * @param int    $size Seals on the face.
	 * @param int    $on   How many of them are lit.
	 */
	private static function store( string $dir, string $file, int $size, int $on ): bool {
		$png = SealStrip::hero( $size, $on );
		if ( null === $png || ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$draft = $file . '.' . uniqid( '', true ) . '.tmp';
		if ( strlen( $png ) !== file_put_contents( $draft, $png ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a public picture under uploads, written directly like core's own image sizes.
			wp_delete_file( $draft );
			return false;
		}

		// Readable by the web server whatever this process's umask, the way
		// core sets an upload's permissions from its directory's.
		$stat = stat( $dir );
		chmod( $draft, false !== $stat ? $stat['mode'] & 0666 : 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as wp_handle_upload() does for a new file.

		if ( ! rename( $draft, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- the atomic step; WP_Filesystem's move() copies then deletes.
			wp_delete_file( $draft );
			return false;
		}

		return true;
	}
}
