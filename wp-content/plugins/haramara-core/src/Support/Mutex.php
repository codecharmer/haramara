<?php
/**
 * A small cross-request mutex backed by the options table.
 *
 * `add_option()` looks atomic but is not: it SELECTs, then upserts, so two
 * simultaneous callers can both "win". This goes to the database directly —
 * `INSERT IGNORE` on the unique `option_name` lets exactly one caller in, and
 * a stale lock (its holder died) is taken over with a compare-and-swap, so
 * again exactly one caller gets it.
 *
 * Used where a read-check-write must not interleave: the schema upgrade
 * (Setup\Activator) and a card's stamp / redeem (Loyalty\Members).
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Options-table mutex.
 */
final class Mutex {

	/**
	 * Try to take the lock. Never blocks.
	 *
	 * @param string $name Lock name (an option name; prefix it `haramara_`).
	 * @param int    $ttl  Seconds after which a held lock counts as abandoned.
	 * @return bool True when this request now holds the lock.
	 */
	public static function acquire( string $name, int $ttl ): bool {
		global $wpdb;

		$now = (string) time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomicity is the whole point; the options API would add a SELECT-then-write race and a cache.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				$now
			)
		);
		if ( 1 === (int) $inserted ) {
			return true;
		}

		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $held || (int) $now - (int) $held < $ttl ) {
			return false;
		}

		// Abandoned: swap in our timestamp only if nobody else already did.
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$now,
				$name,
				(string) $held
			)
		);
		// phpcs:enable

		return 1 === (int) $taken;
	}

	/**
	 * Give the lock back.
	 *
	 * @param string $name Lock name.
	 */
	public static function release( string $name ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see acquire().
		wp_cache_delete( $name, 'options' );
	}
}
