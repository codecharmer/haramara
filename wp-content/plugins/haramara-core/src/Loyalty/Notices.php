<?php
/**
 * Avisos — notices sent straight to loyalty cardholders.
 *
 * The card is anonymous (no phone, no email), so the card itself is the
 * channel. A notice reaches a guest through the pass they keep in a wallet:
 *
 *  - Apple Wallet: the notice becomes the pass's "Aviso" back field. Every
 *    registered device gets an APNs nudge (WalletWebService), re-fetches its
 *    pass, and iOS shows the new text on the lock screen — the field's
 *    changeMessage. iOS only announces a VALUE that changed, which is why an
 *    identical notice is refused instead of being sent silently.
 *  - Google Wallet: the notice is added to each saved pass as a message that
 *    also notifies (GoogleWallet). Inert until that integration has
 *    credentials, and not yet run against Google.
 *
 * A guest who only has the web card receives nothing: there is no channel to
 * a browser tab. (Web Push is a recorded follow-up.)
 *
 * A notice goes to every pass, to ONE card — the way to try a notice on a
 * single phone before everybody gets it — or to GROUPS of cards chosen by the
 * sellos lit on them, each group with its own text (send_groups(), Audience).
 * What a pass shows is the newer of the last broadcast and the last notice
 * written to that card.
 *
 * A broadcast lives in one option every pass reads, so it cannot leave a card
 * out: skipping a card's push would only postpone the text to its next stamp,
 * when iOS would announce it. A group's notice is therefore written to each
 * of its cards, exactly like a notice to one card, BEFORE the first push. The
 * group is fixed at that moment: a card that earns another sello while the
 * delivery is still running keeps the notice it was given.
 *
 * Delivery never depends on one long request: sending starts a small first
 * batch inline — enough that the screen shows real numbers — and hands the
 * rest to WP-Cron. Each batch records how far it got, so a run that dies is
 * resumed from there, not from the top. A cron run keeps sending until a
 * time budget is spent rather than one batch per run: behind the page cache
 * few requests reach PHP, so "the next cron spawn" can be far off.
 *
 * Nothing here writes the text of a notice: it is the house's own, typed in
 * wp-admin or at the counter (NoticeRoutes, the POS). The pass's placeholder
 * promises nothing either (PRODUCT.md).
 *
 * Storage: the broadcast in force in one option, a card's own notice in its
 * meta (with the notice's id beside it as a plain number, which is how a
 * group's delivery finds its cards), and the last KEEP notices with their
 * delivery counts in a second option that only the admin screen and the
 * dispatcher read. A send to groups stores one entry per group; of who was in
 * a group it keeps counts, never the cards.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Plugin;
use Haramara\Core\Support\Mutex;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notices to cardholders: storage and batched delivery.
 *
 * @phpstan-type Notice array{id:int,es:string,en:string,time:int}
 * @phpstan-type Group array{from:int,to:int,included:int,excluded:int,cards:int,skipped:int}
 * @phpstan-type Entry array{id:int,es:string,en:string,time:int,user:int,by:string,card:string,batch:int,audience:Group|null,wallet:int,wallet_failed:int,wallet_total:int,google:int,google_failed:int,google_total:int,cursor:array{0:int,1:int},done:bool}
 * @phpstan-type Progress array{wallet:int,wallet_failed:int,google:int,google_failed:int,cursor:array{0:int,1:int},done:bool}
 * @phpstan-type Wanted array{from:int,to:int,es:string,en:string}
 * @phpstan-type Planned array{es:string,en:string,audience:Group,targets:array<int,int>,wallet_total:int,google_total:int}
 */
final class Notices implements Bootable {

	/** Option: the broadcast every pass carries (id, es, en, time). */
	public const OPTION_CURRENT = 'haramara_loyalty_notice';

	/** Option: what was sent and how its delivery went, newest first. */
	public const OPTION_HISTORY = 'haramara_loyalty_notices';

	/** Member meta: the last notice written to this card — its own, or its group's (id, es, en, time). */
	public const META_NOTICE = '_haramara_notice';

	/**
	 * Member meta: that notice's id as a plain number. A group's delivery
	 * finds its cards by it (WalletWebService::push_audience()), which the
	 * serialized notice beside it cannot be searched for.
	 */
	public const META_NOTICE_ID = '_haramara_notice_id';

	/** Longest notice text. A lock-screen notification truncates near here. */
	public const MAX_LENGTH = 160;

	/** Most groups in one send. */
	public const MAX_GROUPS = 5;

	/** Most cards a send may name to keep, and to leave out. */
	public const MAX_CHOSEN = 1000;

	/** How many past notices to keep. */
	private const KEEP = 30;

	/** Cron hook that continues a delivery. */
	private const HOOK = 'haramara_loyalty_notice_continue';

	/**
	 * Batch sizes and time budgets, in seconds. The inline batch must fit an
	 * admin request on a server where PHP is slow to start; a cron run must
	 * fit a 30 s PHP limit.
	 */
	private const INLINE_BATCH  = 40;
	private const INLINE_BUDGET = 5.0;
	private const CRON_BATCH    = 60;
	private const CRON_BUDGET   = 20.0;

	/** Seconds after which cron restarts a delivery whose request died. */
	private const RESTART_AFTER = 300;

	/** Seconds a delivery lock is honoured before it counts as abandoned. */
	private const LOCK_TTL = 120;

	/** Sentinel cursor: this channel has nothing left to send. */
	private const DONE = -1;

	/**
	 * Hook the cron continuation.
	 */
	public function boot(): void {
		add_action( self::HOOK, array( $this, 'continue_dispatch' ) );
	}

	// ---------------------------------------------------------------------
	// Reading.
	// ---------------------------------------------------------------------

	/**
	 * What was sent, newest first, with each notice's delivery counts.
	 *
	 * @return array<int,Entry>
	 */
	public static function history(): array {
		$stored = get_option( self::OPTION_HISTORY, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$entries = array();
		foreach ( $stored as $entry ) {
			if ( is_array( $entry ) ) {
				$entries[] = self::entry( $entry );
			}
		}
		return $entries;
	}

	/**
	 * The broadcast in force, or null when none was ever sent.
	 *
	 * @return Notice|null
	 */
	public static function broadcast(): ?array {
		return self::notice( get_option( self::OPTION_CURRENT ) );
	}

	/**
	 * The notice a card's pass carries: the last broadcast, or a newer notice
	 * sent to this card alone. Null when the card has never been sent one.
	 *
	 * @param int $member_id Member post ID.
	 * @return Notice|null
	 */
	public static function for_member( int $member_id ): ?array {
		$broadcast = self::broadcast();
		$own       = $member_id > 0 ? self::notice( get_post_meta( $member_id, self::META_NOTICE, true ) ) : null;

		if ( null === $own ) {
			return $broadcast;
		}
		// Ids only grow, so the larger one is the newer notice.
		return null === $broadcast || $own['id'] > $broadcast['id'] ? $own : $broadcast;
	}

	/**
	 * The notice a card's pass carries, by member key (= pass serial).
	 *
	 * @param string $member_key The member's public key.
	 * @return Notice|null
	 */
	public static function for_member_key( string $member_key ): ?array {
		return self::for_member( self::members()->member_id_for_key( $member_key ) );
	}

	/**
	 * When the notice on a card's pass was sent (0 = never). The pass counts
	 * as changed at that moment (WalletWebService::last_updated()).
	 *
	 * @param int $member_id Member post ID.
	 */
	public static function time_for_member( int $member_id ): int {
		$notice = self::for_member( $member_id );
		return null === $notice ? 0 : $notice['time'];
	}

	// ---------------------------------------------------------------------
	// Sending.
	// ---------------------------------------------------------------------

	/**
	 * Record a notice and start delivering it.
	 *
	 * @param string $es   Spanish text (required).
	 * @param string $en   English text (optional; Spanish is used when empty).
	 * @param string $card Card code or card link to notify one card only; '' for every pass.
	 * @param string $by   Where it was sent from when not wp-admin, as the history shows it ("POS · Ana"); '' from wp-admin.
	 * @return Entry|\WP_Error The stored notice with the first batch's counts.
	 */
	public function send( string $es, string $en = '', string $card = '', string $by = '' ): array|\WP_Error {
		$es = self::clean( $es );
		$en = self::clean( $en );
		$by = self::clean( $by );

		$refused = self::text_refused( $es, $en );
		if ( null !== $refused ) {
			return $refused;
		}

		$member_id  = 0;
		$member_key = '';
		if ( '' !== trim( $card ) ) {
			$payload = self::members()->card_for_token( $card );
			if ( is_wp_error( $payload ) ) {
				return new \WP_Error( 'haramara_notice_card_unknown', __( 'No encontramos esa tarjeta. Revisa el código o el enlace.', 'haramara-core' ), array( 'status' => 404 ) );
			}
			$member_key = (string) $payload['memberKey'];
			$member_id  = self::members()->member_id_for_key( $member_key );
		}

		$wallet_total = self::wallet_reach( $member_key );
		$google_total = self::google_reach( $member_id );
		if ( 0 === $wallet_total + $google_total ) {
			return new \WP_Error(
				'haramara_notice_nobody',
				'' !== $member_key
					? __( 'Esa tarjeta no está en Apple Wallet: no hay teléfono al que avisar.', 'haramara-core' )
					: __( 'Todavía nadie tiene la tarjeta en Wallet: no hay teléfonos a los que avisar.', 'haramara-core' ),
				array( 'status' => 409 )
			);
		}

		// Wallet only notifies when the field's VALUE changes: the same text
		// again would update in silence. Refuse it instead.
		$showing = '' !== $member_key ? self::for_member( $member_id ) : self::broadcast();
		if ( null !== $showing && $showing['es'] === $es ) {
			return new \WP_Error( 'haramara_notice_duplicate', __( 'Ese aviso es idéntico al que la tarjeta ya muestra. Cambia el texto para que vuelva a notificarse.', 'haramara-core' ), array( 'status' => 409 ) );
		}

		$user  = get_current_user_id();
		$entry = self::with_history(
			static function ( array $history ) use ( $es, $en, $member_key, $wallet_total, $google_total, $user, $by ): array {
				$last  = $history[0] ?? null;
				$entry = array(
					'id'            => null === $last ? 1 : $last['id'] + 1,
					'es'            => $es,
					'en'            => $en,
					// Never the same second as the notice before it: a device
					// asks for "passes changed SINCE" the last moment it knows.
					'time'          => null === $last ? time() : max( time(), $last['time'] + 1 ),
					'user'          => $user,
					'by'            => $by,
					'card'          => $member_key,
					'batch'         => 0,
					'audience'      => null,
					'wallet'        => 0,
					'wallet_failed' => 0,
					'wallet_total'  => $wallet_total,
					'google'        => 0,
					'google_failed' => 0,
					'google_total'  => $google_total,
					'cursor'        => array( $wallet_total > 0 ? 0 : self::DONE, $google_total > 0 ? 0 : self::DONE ),
					'done'          => false,
				);

				array_unshift( $history, $entry );
				return array( array_slice( $history, 0, self::KEEP ), $entry );
			}
		);

		// The text must be in place before any phone is told to come for it.
		$notice = array(
			'id'   => $entry['id'],
			'es'   => $es,
			'en'   => $en,
			'time' => $entry['time'],
		);
		if ( '' !== $member_key ) {
			self::put_on_card( $member_id, $notice );
		} else {
			update_option( self::OPTION_CURRENT, $notice, false );
		}

		$this->start( array( $entry['id'] ) );

		return self::find( $entry['id'] ) ?? $entry;
	}

	/**
	 * Record one notice per group of cards and start delivering them.
	 *
	 * A group is the cards with `from` to `to` sellos lit (Audience::sellos())
	 * that a phone holds, narrowed to the cards to keep when any are named,
	 * minus the cards to leave out. Everything is checked before anything is
	 * stored, so a send never goes out half valid.
	 *
	 * A card that already shows a group's exact text is skipped and counted:
	 * iOS would update it in silence. A group left with no card is answered
	 * with id 0 and is not stored; the others go out.
	 *
	 * @param array<mixed> $groups One per group: from, to, text, and optionally text_en.
	 * @param array<mixed> $only   Member ids to keep; empty keeps every card of each range.
	 * @param array<mixed> $except Member ids to leave out. Wins over $only.
	 * @param string       $by     Where it was sent from when not wp-admin ("POS · Ana"); '' from wp-admin.
	 * @return array<int,Entry>|\WP_Error One per group, in the order asked, with the first batch's counts.
	 */
	public function send_groups( array $groups, array $only = array(), array $except = array(), string $by = '' ): array|\WP_Error {
		$by = self::clean( $by );

		$wanted = self::groups_wanted( $groups );
		if ( is_wp_error( $wanted ) ) {
			return $wanted;
		}

		$only   = self::chosen( $only );
		$except = self::chosen( $except );
		if ( is_wp_error( $only ) ) {
			return $only;
		}
		if ( is_wp_error( $except ) ) {
			return $except;
		}
		if ( array() !== Audience::unknown( array_merge( $only, $except ) ) ) {
			return new \WP_Error( 'haramara_notice_cards_unknown', __( 'Una de las tarjetas elegidas ya no existe. Actualiza la lista y vuelve a elegir.', 'haramara-core' ), array( 'status' => 400 ) );
		}

		// Who each group reaches, decided once: the same list answers every
		// group, so no card can be counted under two readings of "now".
		$cards   = Audience::reachable();
		$planned = array();
		$reached = 0;
		$skipped = 0;

		foreach ( $wanted as $group ) {
			$pick    = Audience::pick( $cards, $group['from'], $group['to'], $only, $except );
			$targets = array();
			$wallet  = 0;
			$google  = 0;
			$same    = 0;

			foreach ( $pick['cards'] as $card ) {
				// Wallet only notifies when the field's VALUE changes.
				$showing = self::for_member( $card['id'] );
				if ( null !== $showing && $showing['es'] === $group['es'] ) {
					++$same;
					continue;
				}
				$targets[] = $card['id'];
				$wallet   += $card['wallet'];
				$google   += $card['google'];
			}

			$reached  += count( $targets );
			$skipped  += $same;
			$planned[] = array(
				'es'           => $group['es'],
				'en'           => $group['en'],
				'audience'     => array(
					'from'     => $group['from'],
					'to'       => $group['to'],
					'included' => $pick['included'],
					'excluded' => $pick['excluded'],
					'cards'    => count( $targets ),
					'skipped'  => $same,
				),
				'targets'      => $targets,
				'wallet_total' => $wallet,
				'google_total' => $google,
			);
		}

		if ( 0 === $reached ) {
			return $skipped > 0
				? new \WP_Error( 'haramara_notice_duplicate', __( 'Esas tarjetas ya muestran ese mismo aviso. Cambia el texto para que vuelva a notificarse.', 'haramara-core' ), array( 'status' => 409 ) )
				: new \WP_Error( 'haramara_notice_nobody', __( 'Ninguna tarjeta de esos grupos está en Wallet: no hay teléfonos a los que avisar.', 'haramara-core' ), array( 'status' => 409 ) );
		}

		$user   = get_current_user_id();
		$stored = self::with_history(
			static function ( array $history ) use ( $planned, $user, $by ): array {
				$last  = $history[0] ?? null;
				$next  = null === $last ? 1 : $last['id'] + 1;
				$batch = $next;
				// One moment for the whole send, later than the notice before
				// it: a device asks for "passes changed SINCE" the last moment
				// it knows. The groups share no card, so they need no order.
				$time    = null === $last ? time() : max( time(), $last['time'] + 1 );
				$entries = array();

				foreach ( $planned as $index => $group ) {
					if ( array() === $group['targets'] ) {
						continue;
					}
					$entry = array(
						'id'            => $next,
						'es'            => $group['es'],
						'en'            => $group['en'],
						'time'          => $time,
						'user'          => $user,
						'by'            => $by,
						'card'          => '',
						'batch'         => $batch,
						'audience'      => $group['audience'],
						'wallet'        => 0,
						'wallet_failed' => 0,
						'wallet_total'  => $group['wallet_total'],
						'google'        => 0,
						'google_failed' => 0,
						'google_total'  => $group['google_total'],
						'cursor'        => array( $group['wallet_total'] > 0 ? 0 : self::DONE, $group['google_total'] > 0 ? 0 : self::DONE ),
						'done'          => false,
					);
					++$next;

					array_unshift( $history, $entry );
					$entries[ $index ] = $entry;
				}

				return array( array_slice( $history, 0, self::KEEP ), $entries );
			}
		);

		// Every card of every group carries its text before any phone is told
		// to come for it: a phone that holds two of these cards fetches both
		// on the first push it gets.
		foreach ( $stored as $index => $entry ) {
			$notice = array(
				'id'   => $entry['id'],
				'es'   => $entry['es'],
				'en'   => $entry['en'],
				'time' => $entry['time'],
			);
			foreach ( $planned[ $index ]['targets'] as $member_id ) {
				self::put_on_card( $member_id, $notice );
			}
		}

		$this->start( array_values( array_column( $stored, 'id' ) ) );

		$first   = reset( $stored );
		$results = array();
		foreach ( $planned as $index => $group ) {
			if ( isset( $stored[ $index ] ) ) {
				$results[] = self::find( $stored[ $index ]['id'] ) ?? $stored[ $index ];
				continue;
			}
			// Reached nobody: reported, never stored.
			$results[] = array(
				'id'            => 0,
				'es'            => $group['es'],
				'en'            => $group['en'],
				'time'          => false === $first ? time() : $first['time'],
				'user'          => $user,
				'by'            => $by,
				'card'          => '',
				'batch'         => false === $first ? 0 : $first['batch'],
				'audience'      => $group['audience'],
				'wallet'        => 0,
				'wallet_failed' => 0,
				'wallet_total'  => 0,
				'google'        => 0,
				'google_failed' => 0,
				'google_total'  => 0,
				'cursor'        => array( self::DONE, self::DONE ),
				'done'          => true,
			);
		}

		return $results;
	}

	/**
	 * Deliver the first batches of the notices just stored, inside one shared
	 * time budget, and leave whatever remains to cron.
	 *
	 * @param array<int,int> $notice_ids Notices to start, in order.
	 */
	private function start( array $notice_ids ): void {
		// Safety net: if this request dies mid-batch (timeout, fatal), cron
		// resumes from the last batch that recorded itself. A repeated send is
		// harmless: Apple Wallet only notifies on a changed value, and Google
		// is given the same message id.
		foreach ( $notice_ids as $notice_id ) {
			wp_schedule_single_event( time() + self::RESTART_AFTER, self::HOOK, array( $notice_id ) );
		}

		$deadline = microtime( true ) + self::INLINE_BUDGET;
		foreach ( $notice_ids as $notice_id ) {
			$left = $deadline - microtime( true );
			if ( $left <= 0 ) {
				break; // Out of time: cron takes the notices not started.
			}
			$this->run( $notice_id, self::INLINE_BATCH, $left );
		}

		$pending = false;
		foreach ( $notice_ids as $notice_id ) {
			wp_clear_scheduled_hook( self::HOOK, array( $notice_id ) );

			$after = self::find( $notice_id );
			if ( null !== $after && ! $after['done'] ) {
				wp_schedule_single_event( time(), self::HOOK, array( $notice_id ) );
				$pending = true;
			}
		}
		if ( $pending ) {
			spawn_cron();
		}
	}

	/**
	 * Cron continuation of a delivery: keep sending batches until every
	 * channel is done or the time budget is spent, then hand over.
	 *
	 * @param int|string $notice_id Notice being delivered.
	 */
	public function continue_dispatch( $notice_id ): void {
		$notice_id = (int) $notice_id;

		$this->run( $notice_id, self::CRON_BATCH, self::CRON_BUDGET );

		$after = self::find( $notice_id );
		if ( null !== $after && ! $after['done'] ) {
			wp_schedule_single_event( time(), self::HOOK, array( $notice_id ) );
		}
	}

	/**
	 * Put any unfinished delivery back on the cron queue. Called when the
	 * admin screen is opened: a delivery whose cron event was lost must not
	 * sit at "Enviando…" forever.
	 */
	public static function resume_stalled(): void {
		foreach ( self::history() as $entry ) {
			if ( ! $entry['done'] && false === wp_next_scheduled( self::HOOK, array( $entry['id'] ) ) ) {
				wp_schedule_single_event( time(), self::HOOK, array( $entry['id'] ) );
			}
		}
	}

	/**
	 * Deliver batches of one notice until it is done or the budget is spent.
	 * One runner per notice: a second caller leaves at once.
	 *
	 * @param int   $notice_id Notice being delivered.
	 * @param int   $limit     Batch size per channel.
	 * @param float $budget    Seconds this run may keep sending.
	 */
	private function run( int $notice_id, int $limit, float $budget ): void {
		$lock = 'haramara_notice_lock_' . $notice_id;
		if ( ! Mutex::acquire( $lock, self::LOCK_TTL ) ) {
			return;
		}

		try {
			$deadline = microtime( true ) + $budget;

			do {
				$entry = self::find( $notice_id );
				if ( null === $entry || $entry['done'] ) {
					return;
				}
				$progress = $this->deliver( $entry, $limit, $deadline );
				self::record( $notice_id, $progress );
			} while ( ! $progress['done'] && microtime( true ) < $deadline );
		} finally {
			Mutex::release( $lock );
		}
	}

	/**
	 * Deliver one batch per channel.
	 *
	 * @param Entry $entry    Notice being delivered.
	 * @param int   $limit    Batch size per channel.
	 * @param float $deadline microtime() after which no new push is started.
	 * @return Progress What this batch did and where each channel stands.
	 */
	private function deliver( array $entry, int $limit, float $deadline ): array {
		list( $wallet_after, $google_after ) = $entry['cursor'];

		$progress = array(
			'wallet'        => 0,
			'wallet_failed' => 0,
			'google'        => 0,
			'google_failed' => 0,
			'cursor'        => array( $wallet_after, $google_after ),
			'done'          => false,
		);
		$one_card = '' !== $entry['card'];
		// A group's entry must never be read as "everyone": it goes only to
		// the cards that carry its id. Tested before the broadcast branch on
		// purpose, and entry() keeps `audience` for exactly this.
		$group = null !== $entry['audience'];

		if ( self::DONE !== $wallet_after ) {
			if ( $group ) {
				$result       = $this->wallet()->push_audience( $entry['id'], $wallet_after, $limit, $deadline );
				$wallet_after = $result['done'] ? self::DONE : $result['last_id'];
			} elseif ( $one_card ) {
				$result       = $this->wallet()->push_serial( $entry['card'] );
				$wallet_after = self::DONE;
			} else {
				$result       = $this->wallet()->push_batch( $wallet_after, $limit, $deadline );
				$wallet_after = $result['done'] ? self::DONE : $result['last_id'];
			}
			$progress['wallet']        = $result['sent'];
			$progress['wallet_failed'] = $result['failed'];
		}

		if ( self::DONE !== $google_after ) {
			if ( $group ) {
				$result       = $this->google()->message_audience( $entry, $entry['id'], $google_after, $limit, $deadline );
				$google_after = $result['done'] ? self::DONE : $result['last_id'];
			} elseif ( $one_card ) {
				$result       = $this->google()->message_member( $entry, self::members()->member_id_for_key( $entry['card'] ) );
				$google_after = self::DONE;
			} else {
				$result       = $this->google()->message_batch( $entry, $google_after, $limit, $deadline );
				$google_after = $result['done'] ? self::DONE : $result['last_id'];
			}
			$progress['google']        = $result['sent'];
			$progress['google_failed'] = $result['failed'];
		}

		$progress['cursor'] = array( $wallet_after, $google_after );
		$progress['done']   = self::DONE === $wallet_after && self::DONE === $google_after;

		return $progress;
	}

	// ---------------------------------------------------------------------
	// Support.
	// ---------------------------------------------------------------------

	/**
	 * How many phones a notice would reach if it were sent now: what the
	 * counter shows before anyone types.
	 *
	 * @param string $card Card code or card link for one card; '' for every pass.
	 * @return int|\WP_Error
	 */
	public static function reach( string $card = '' ): int|\WP_Error {
		if ( '' === trim( $card ) ) {
			return self::wallet_reach( '' ) + self::google_reach( 0 );
		}

		$payload = self::members()->card_for_token( $card );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$member_key = (string) $payload['memberKey'];

		return self::wallet_reach( $member_key ) + self::google_reach( self::members()->member_id_for_key( $member_key ) );
	}

	/**
	 * Phones a notice can reach through Apple Wallet.
	 *
	 * @param string $member_key One card's key, or '' for every pass.
	 */
	private static function wallet_reach( string $member_key ): int {
		if ( ! WalletPass::configured() ) {
			return 0;
		}
		return '' !== $member_key ? WalletWebService::device_count_for( $member_key ) : WalletWebService::device_count();
	}

	/**
	 * Passes a notice can reach through Google Wallet.
	 *
	 * @param int $member_id One card's post ID, or 0 for every pass.
	 */
	private static function google_reach( int $member_id ): int {
		if ( ! GoogleWallet::configured() ) {
			return 0;
		}
		if ( $member_id > 0 ) {
			return get_post_meta( $member_id, GoogleWallet::META_OBJECT, true ) ? 1 : 0;
		}
		return GoogleWallet::object_count();
	}

	/**
	 * Single-line, tag-free notice text.
	 *
	 * @param string $text Raw input.
	 */
	private static function clean( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $text ) ) );
	}

	/**
	 * Why a notice's text cannot be sent, or null when it can.
	 *
	 * @param string $es Spanish text, already cleaned.
	 * @param string $en English text, already cleaned.
	 */
	private static function text_refused( string $es, string $en ): ?\WP_Error {
		if ( '' === $es ) {
			return new \WP_Error( 'haramara_notice_empty', __( 'Escribe el aviso antes de enviarlo.', 'haramara-core' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $es ) > self::MAX_LENGTH || mb_strlen( $en ) > self::MAX_LENGTH ) {
			return new \WP_Error(
				'haramara_notice_too_long',
				/* translators: %d: maximum number of characters. */
				sprintf( __( 'El aviso no puede pasar de %d caracteres.', 'haramara-core' ), self::MAX_LENGTH ),
				array( 'status' => 400 )
			);
		}
		return null;
	}

	/**
	 * The groups of a send, checked whole: how many, each range, each text,
	 * and that no two ranges share a number of sellos.
	 *
	 * @param array<mixed> $groups Raw groups: from, to, text, text_en.
	 * @return array<int,Wanted>|\WP_Error
	 */
	private static function groups_wanted( array $groups ): array|\WP_Error {
		if ( array() === $groups ) {
			return new \WP_Error( 'haramara_notice_groups_empty', __( 'Agrega al menos un grupo antes de enviar.', 'haramara-core' ), array( 'status' => 400 ) );
		}
		if ( count( $groups ) > self::MAX_GROUPS ) {
			return new \WP_Error(
				'haramara_notice_groups_many',
				/* translators: %d: maximum number of groups. */
				sprintf( __( 'Un envío admite hasta %d grupos.', 'haramara-core' ), self::MAX_GROUPS ),
				array( 'status' => 400 )
			);
		}

		$size   = Audience::size();
		$wanted = array();

		foreach ( $groups as $group ) {
			$from = is_array( $group ) ? self::whole( $group['from'] ?? null ) : null;
			$to   = is_array( $group ) ? self::whole( $group['to'] ?? null ) : null;

			if ( ! is_array( $group ) || null === $from || null === $to || $from > $to || $to > $size ) {
				return new \WP_Error(
					'haramara_notice_group_range',
					/* translators: %d: seals on a full card. */
					sprintf( __( 'Cada grupo va de un número de sellos a otro, entre 0 y %d.', 'haramara-core' ), $size ),
					array( 'status' => 400 )
				);
			}

			$es = self::clean( is_scalar( $group['text'] ?? null ) ? (string) $group['text'] : '' );
			$en = self::clean( is_scalar( $group['text_en'] ?? null ) ? (string) $group['text_en'] : '' );

			$refused = self::text_refused( $es, $en );
			if ( null !== $refused ) {
				return $refused;
			}

			$wanted[] = array(
				'from' => $from,
				'to'   => $to,
				'es'   => $es,
				'en'   => $en,
			);
		}

		if ( Audience::overlapping( $wanted ) ) {
			return new \WP_Error( 'haramara_notice_groups_overlap', __( 'Dos grupos comparten un número de sellos. Una tarjeta solo muestra un aviso: sepáralos para que cada tarjeta quede en un solo grupo.', 'haramara-core' ), array( 'status' => 400 ) );
		}

		return $wanted;
	}

	/**
	 * A list of cards named by a send, as member ids — or a refusal when it
	 * holds anything that is not one. Never quietly dropped: a send asked to
	 * leave a card out must not go ahead without knowing which.
	 *
	 * @param array<mixed> $ids Raw ids.
	 * @return array<int,int>|\WP_Error
	 */
	private static function chosen( array $ids ): array|\WP_Error {
		$refusal = new \WP_Error( 'haramara_notice_cards_invalid', __( 'La lista de tarjetas elegidas no se entiende. Actualiza la pantalla y vuelve a elegir.', 'haramara-core' ), array( 'status' => 400 ) );

		if ( count( $ids ) > self::MAX_CHOSEN ) {
			return $refusal;
		}

		$chosen = array();
		foreach ( $ids as $id ) {
			$id = self::whole( $id );
			if ( null === $id || $id < 1 ) {
				return $refusal;
			}
			$chosen[ $id ] = $id;
		}

		return array_values( $chosen );
	}

	/**
	 * A whole number of zero or more as it arrives from a form or JSON, or
	 * null when the value is not one ("2" and 2 are; "2.5", "dos" and -1 are not).
	 *
	 * @param mixed $value Raw value.
	 */
	private static function whole( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^\d{1,9}$/', $value ) ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * Write a notice on one card: the text its pass shows, and the notice's
	 * id beside it. The only writer of the pair, for a card of its own and
	 * for every card of a group alike.
	 *
	 * @param int    $member_id Member post ID.
	 * @param Notice $notice    Notice the card now carries.
	 */
	private static function put_on_card( int $member_id, array $notice ): void {
		update_post_meta( $member_id, self::META_NOTICE, $notice );
		update_post_meta( $member_id, self::META_NOTICE_ID, $notice['id'] );
	}

	/**
	 * A stored notice in its exact shape, or null when the value is not one.
	 *
	 * @param mixed $stored Option or meta value.
	 * @return Notice|null
	 */
	private static function notice( $stored ): ?array {
		if ( ! is_array( $stored ) || empty( $stored['es'] ) || ! is_string( $stored['es'] ) ) {
			return null;
		}
		return array(
			'id'   => (int) ( $stored['id'] ?? 0 ),
			'es'   => $stored['es'],
			'en'   => is_string( $stored['en'] ?? null ) ? $stored['en'] : '',
			'time' => (int) ( $stored['time'] ?? 0 ),
		);
	}

	/**
	 * A history entry in its exact shape, whatever was stored.
	 *
	 * @param array<mixed> $stored Stored entry.
	 * @return Entry
	 */
	private static function entry( array $stored ): array {
		$cursor = is_array( $stored['cursor'] ?? null ) ? array_values( $stored['cursor'] ) : array();
		$group  = $stored['audience'] ?? null;

		return array(
			'id'            => (int) ( $stored['id'] ?? 0 ),
			'es'            => is_string( $stored['es'] ?? null ) ? $stored['es'] : '',
			'en'            => is_string( $stored['en'] ?? null ) ? $stored['en'] : '',
			'time'          => (int) ( $stored['time'] ?? 0 ),
			'user'          => (int) ( $stored['user'] ?? 0 ),
			'by'            => is_string( $stored['by'] ?? null ) ? $stored['by'] : '',
			'card'          => is_string( $stored['card'] ?? null ) ? $stored['card'] : '',
			// Kept on purpose: this function drops what it does not name, and
			// an entry that lost `audience` would be delivered to everyone.
			'batch'         => (int) ( $stored['batch'] ?? 0 ),
			'audience'      => is_array( $group )
				? array(
					'from'     => (int) ( $group['from'] ?? 0 ),
					'to'       => (int) ( $group['to'] ?? 0 ),
					'included' => (int) ( $group['included'] ?? 0 ),
					'excluded' => (int) ( $group['excluded'] ?? 0 ),
					'cards'    => (int) ( $group['cards'] ?? 0 ),
					'skipped'  => (int) ( $group['skipped'] ?? 0 ),
				)
				: null,
			'wallet'        => (int) ( $stored['wallet'] ?? 0 ),
			'wallet_failed' => (int) ( $stored['wallet_failed'] ?? 0 ),
			'wallet_total'  => (int) ( $stored['wallet_total'] ?? 0 ),
			'google'        => (int) ( $stored['google'] ?? 0 ),
			'google_failed' => (int) ( $stored['google_failed'] ?? 0 ),
			'google_total'  => (int) ( $stored['google_total'] ?? 0 ),
			'cursor'        => array( (int) ( $cursor[0] ?? self::DONE ), (int) ( $cursor[1] ?? self::DONE ) ),
			'done'          => ! empty( $stored['done'] ),
		);
	}

	/**
	 * A history entry by id.
	 *
	 * @param int $notice_id Notice id.
	 * @return Entry|null
	 */
	private static function find( int $notice_id ): ?array {
		// A batch spends seconds on the network: read what the database holds
		// now, not this request's cached copy.
		wp_cache_delete( self::OPTION_HISTORY, 'options' );

		foreach ( self::history() as $entry ) {
			if ( $entry['id'] === $notice_id ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Add a batch's delivery counts to a stored notice.
	 *
	 * @param int      $notice_id Notice id.
	 * @param Progress $progress  What the batch did.
	 */
	private static function record( int $notice_id, array $progress ): void {
		self::with_history(
			static function ( array $history ) use ( $notice_id, $progress ): array {
				foreach ( $history as $i => $entry ) {
					if ( $entry['id'] !== $notice_id ) {
						continue;
					}
					$history[ $i ]['wallet']        = $entry['wallet'] + $progress['wallet'];
					$history[ $i ]['wallet_failed'] = $entry['wallet_failed'] + $progress['wallet_failed'];
					$history[ $i ]['google']        = $entry['google'] + $progress['google'];
					$history[ $i ]['google_failed'] = $entry['google_failed'] + $progress['google_failed'];
					$history[ $i ]['cursor']        = $progress['cursor'];
					$history[ $i ]['done']          = $progress['done'];
					break;
				}
				return array( $history, null );
			}
		);
	}

	/**
	 * Change the history under a short lock, from what the database holds now.
	 * Two requests write here at once whenever a notice is sent while another
	 * is still being delivered; without the lock one would overwrite the
	 * other's entry.
	 *
	 * @template T
	 * @param callable(array<int,Entry>): array{0:array<int,Entry>,1:T} $change Returns the new history and a result.
	 * @return T
	 */
	private static function with_history( callable $change ) {
		$lock = 'haramara_notices_history_lock';

		// Writers hold it for one read and one write. Wait up to a second; a
		// lock nobody released in ten is taken over (Mutex).
		$held = false;
		for ( $try = 0; $try < 20 && ! $held; $try++ ) {
			$held = Mutex::acquire( $lock, 10 );
			if ( ! $held ) {
				usleep( 50000 );
			}
		}

		try {
			wp_cache_delete( self::OPTION_HISTORY, 'options' );
			list( $history, $result ) = $change( self::history() );
			update_option( self::OPTION_HISTORY, $history, false );
			return $result;
		} finally {
			if ( $held ) {
				Mutex::release( $lock );
			}
		}
	}

	/**
	 * The booted Members service (or a fresh one — Members is stateless).
	 */
	private static function members(): Members {
		return Plugin::instance()->get( Members::class ) ?? new Members();
	}

	/**
	 * The booted wallet web service.
	 */
	private function wallet(): WalletWebService {
		return Plugin::instance()->get( WalletWebService::class ) ?? new WalletWebService();
	}

	/**
	 * The booted Google Wallet service.
	 */
	private function google(): GoogleWallet {
		return Plugin::instance()->get( GoogleWallet::class ) ?? new GoogleWallet();
	}
}
