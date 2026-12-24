<?php
/**
 * Who an aviso can reach, and which of those cards a send picks.
 *
 * A notice only travels through a pass in a wallet (Notices), so the audience
 * of any send is the cards that sit in at least one: an Apple Wallet with a
 * registered device, or a saved Google Wallet object. This class lists them
 * with the two things a send is chosen by — the sellos lit on the card and
 * the card itself — and applies a group's range plus the lists of cards to
 * keep or to leave out.
 *
 * "Sellos" has ONE meaning here, and this is the only place it is decided
 * (sellos()): the seals lit on the card right now, as the guest sees them.
 * A card with twelve visits and no reward rule shows two, and counts as two.
 * The owner confirmed that reading (December 2026); the lifetime total was
 * the alternative.
 *
 * Nothing here is written anywhere: Notices stores what a send decided.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Setup\Activator;
use Haramara\Core\Setup\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The cards a notice can reach, and the choice among them.
 *
 * @phpstan-type Card array{id:int,key:string,code:string,sellos:int,phones:int,wallet:int,google:int}
 * @phpstan-type Pick array{cards:array<int,Card>,included:int,excluded:int}
 */
final class Audience {

	/** Cards whose meta is loaded per query when the cache is primed. */
	private const CHUNK = 500;

	/**
	 * The sellos a card counts as when a send is chosen by them: the seals lit
	 * on its face now. The same arithmetic the web card and the Apple pass draw
	 * with (SealStrip::track()), so staff and guest read the same number.
	 *
	 * @param int      $stamps Lifetime stamps (Members::META_STAMPS).
	 * @param int      $spent  Stamps already spent on rewards (Members::META_SPENT).
	 * @param int|null $goal   The owner's goal; null reads the setting.
	 */
	public static function sellos( int $stamps, int $spent, ?int $goal = null ): int {
		$stamps = max( 0, $stamps );

		return SealStrip::track(
			array(
				'goal'    => $goal ?? Options::loyalty()['goal'],
				'stamps'  => $stamps,
				'balance' => max( 0, $stamps - max( 0, $spent ) ),
			)
		)['on'];
	}

	/**
	 * How many seals a full card has — the largest "sellos" a group can ask
	 * for. Ten while the house has announced no goal.
	 */
	public static function size(): int {
		return SealStrip::track( array( 'goal' => Options::loyalty()['goal'] ) )['size'];
	}

	/**
	 * Every card a notice can reach now, oldest first: its lit sellos and how
	 * many phones hold it. Three queries and one meta load per CHUNK cards,
	 * however many cards there are.
	 *
	 * `phones` is what a send counts: Apple devices (`wallet`) plus the saved
	 * Google pass (`google`, 0 or 1). A wallet without credentials reaches
	 * nobody, so its cards are not listed — the same rule as Notices::reach().
	 *
	 * @return array<int,Card>
	 */
	public static function reachable(): array {
		global $wpdb;

		$devices = array();
		if ( WalletPass::configured() ) {
			$table = $wpdb->prefix . Activator::WALLET_DEVICES_TABLE;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom registrations table, name from a constant.
			$rows = $wpdb->get_results( "SELECT serial, COUNT(*) AS phones FROM {$table} GROUP BY serial" );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$devices[ (string) $row->serial ] = (int) $row->phones;
			}
		}

		$saved = array();
		if ( GoogleWallet::configured() ) {
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read of one meta key; a meta_query would load posts.
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", GoogleWallet::META_OBJECT )
			);
			foreach ( $ids as $id ) {
				$saved[ (int) $id ] = true;
			}
		}

		if ( array() === $devices && array() === $saved ) {
			return array();
		}

		$members = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every card's key in one read; get_posts() would load each post and its meta.
			$wpdb->prepare(
				"SELECT p.ID AS id, k.meta_value AS member_key FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s WHERE p.post_type = %s AND p.post_status = 'publish' ORDER BY p.ID ASC",
				Members::META_KEY,
				Members::POST_TYPE
			)
		);

		$cards = array();
		foreach ( is_array( $members ) ? $members : array() as $member ) {
			$id     = (int) $member->id;
			$key    = (string) $member->member_key;
			$wallet = $devices[ $key ] ?? 0;
			$google = isset( $saved[ $id ] ) ? 1 : 0;

			if ( '' === $key || 0 === $wallet + $google ) {
				continue;
			}

			$cards[ $id ] = array(
				'id'     => $id,
				'key'    => $key,
				'code'   => Members::short_code( $key ),
				'sellos' => 0,
				'phones' => $wallet + $google,
				'wallet' => $wallet,
				'google' => $google,
			);
		}

		// One meta read per chunk of cards, not one per card and key.
		foreach ( array_chunk( array_keys( $cards ), self::CHUNK ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
		}

		$goal = Options::loyalty()['goal'];
		foreach ( $cards as $id => $card ) {
			$cards[ $id ]['sellos'] = self::sellos(
				(int) get_post_meta( $id, Members::META_STAMPS, true ),
				(int) get_post_meta( $id, Members::META_SPENT, true ),
				$goal
			);
		}

		return array_values( $cards );
	}

	/**
	 * The cards of one group: those with `from` to `to` sellos lit, narrowed
	 * to the cards to keep when any are named, minus the cards to leave out.
	 * Leaving out wins over keeping.
	 *
	 * `included` and `excluded` say how many cards of THIS range each list
	 * touched — the counts the history keeps, never who they were.
	 *
	 * @param array<int,Card> $cards  Reachable cards (reachable()).
	 * @param int             $from   Fewest sellos lit.
	 * @param int             $to     Most sellos lit.
	 * @param array<int,int>  $only   Member ids to keep; empty keeps the whole range.
	 * @param array<int,int>  $except Member ids to leave out.
	 * @return Pick
	 */
	public static function pick( array $cards, int $from, int $to, array $only = array(), array $except = array() ): array {
		$keep = array_fill_keys( $only, true );
		$out  = array_fill_keys( $except, true );

		$pick = array(
			'cards'    => array(),
			'included' => 0,
			'excluded' => 0,
		);

		foreach ( $cards as $card ) {
			if ( $card['sellos'] < $from || $card['sellos'] > $to ) {
				continue;
			}
			if ( array() !== $keep ) {
				if ( ! isset( $keep[ $card['id'] ] ) ) {
					continue;
				}
				++$pick['included'];
			}
			if ( isset( $out[ $card['id'] ] ) ) {
				++$pick['excluded'];
				continue;
			}
			$pick['cards'][] = $card;
		}

		return $pick;
	}

	/**
	 * Whether any two ranges share a number of sellos. A card shows one
	 * notice, so a card in two groups would keep only the second.
	 *
	 * @param array<int,array{from:int,to:int}> $ranges Ranges, in any order.
	 */
	public static function overlapping( array $ranges ): bool {
		usort( $ranges, static fn( array $a, array $b ): int => $a['from'] <=> $b['from'] );

		$count = count( $ranges );
		for ( $i = 1; $i < $count; $i++ ) {
			if ( $ranges[ $i ]['from'] <= $ranges[ $i - 1 ]['to'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Which of these ids are not a loyalty card. A card that merely has no
	 * phone now is known: it reaches nobody, and that is not an error.
	 *
	 * @param array<int,int> $ids Member ids.
	 * @return array<int,int> The ids that name no card.
	 */
	public static function unknown( array $ids ): array {
		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			return array();
		}

		$known = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$found = get_posts(
				array(
					'post_type'      => Members::POST_TYPE,
					'post_status'    => 'publish',
					'post__in'       => $chunk,
					'posts_per_page' => count( $chunk ),
					'fields'         => 'ids',
					'orderby'        => 'none',
					'no_found_rows'  => true,
				)
			);
			foreach ( $found as $id ) {
				$known[ (int) $id ] = true;
			}
		}

		return array_values( array_filter( $ids, static fn( int $id ): bool => ! isset( $known[ $id ] ) ) );
	}
}
