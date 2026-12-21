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
 * A notice goes to every pass, or to ONE card — the way to try a notice on a
 * single phone before everybody gets it. What a pass shows is the newer of
 * the last broadcast and the last notice sent to that card alone.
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
 * meta, and the last KEEP notices with their delivery counts in a second
 * option that only the admin screen and the dispatcher read.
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
 * @phpstan-type Entry array{id:int,es:string,en:string,time:int,user:int,by:string,card:string,wallet:int,wallet_failed:int,wallet_total:int,google:int,google_failed:int,google_total:int,cursor:array{0:int,1:int},done:bool}
 * @phpstan-type Progress array{wallet:int,wallet_failed:int,google:int,google_failed:int,cursor:array{0:int,1:int},done:bool}
 */
final class Notices implements Bootable {

	/** Option: the broadcast every pass carries (id, es, en, time). */
	public const OPTION_CURRENT = 'haramara_loyalty_notice';

	/** Option: what was sent and how its delivery went, newest first. */
	public const OPTION_HISTORY = 'haramara_loyalty_notices';

	/** Member meta: the last notice sent to this card alone (id, es, en, time). */
	public const META_NOTICE = '_haramara_notice';

	/** Longest notice text. A lock-screen notification truncates near here. */
	public const MAX_LENGTH = 160;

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
			update_post_meta( $member_id, self::META_NOTICE, $notice );
		} else {
			update_option( self::OPTION_CURRENT, $notice, false );
		}

		// Safety net: if this request dies mid-batch (timeout, fatal), cron
		// resumes from the last batch that recorded itself. A repeated send is
		// harmless: Apple Wallet only notifies on a changed value, and Google
		// is given the same message id.
		$args = array( $entry['id'] );
		wp_schedule_single_event( time() + self::RESTART_AFTER, self::HOOK, $args );

		$this->run( $entry['id'], self::INLINE_BATCH, self::INLINE_BUDGET );

		wp_clear_scheduled_hook( self::HOOK, $args );

		$after = self::find( $entry['id'] ) ?? $entry;
		if ( ! $after['done'] ) {
			wp_schedule_single_event( time(), self::HOOK, $args );
			spawn_cron();
		}

		return $after;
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

		if ( self::DONE !== $wallet_after ) {
			if ( $one_card ) {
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
			if ( $one_card ) {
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

		return array(
			'id'            => (int) ( $stored['id'] ?? 0 ),
			'es'            => is_string( $stored['es'] ?? null ) ? $stored['es'] : '',
			'en'            => is_string( $stored['en'] ?? null ) ? $stored['en'] : '',
			'time'          => (int) ( $stored['time'] ?? 0 ),
			'user'          => (int) ( $stored['user'] ?? 0 ),
			'by'            => is_string( $stored['by'] ?? null ) ? $stored['by'] : '',
			'card'          => is_string( $stored['card'] ?? null ) ? $stored['card'] : '',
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
