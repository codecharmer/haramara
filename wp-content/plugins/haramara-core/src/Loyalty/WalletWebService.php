<?php
/**
 * Apple Wallet pass web service — Phase 2: automatic pass updates.
 *
 * Implements the PassKit Web Service protocol so installed passes refresh
 * themselves: devices register here (the pass carries webServiceURL +
 * authenticationToken, see WalletPass::pass_definition()), every stamp or
 * redeem fires an APNs push, and Wallet silently re-fetches the latest pass.
 * A notice (Notices) nudges devices the same way — every registered one,
 * those of a single card, or those of the cards in one group; the re-fetched
 * pass carries the new "Aviso" field, whose changeMessage is what iOS shows
 * on the lock screen.
 * The push channel authenticates with the SAME Pass Type ID certificate that
 * signs the passes — no new configuration beyond Phase 1's constants.
 *
 * Apple appends /v1/… to webServiceURL (rest_url('haramara/v1/wallet')), so
 * the surface is:
 *   POST   /wallet/v1/devices/{device}/registrations/{passType}/{serial}
 *   DELETE /wallet/v1/devices/{device}/registrations/{passType}/{serial}
 *   GET    /wallet/v1/devices/{device}/registrations/{passType}?passesUpdatedSince=
 *   GET    /wallet/v1/passes/{passType}/{serial}
 *   POST   /wallet/v1/log
 *
 * Auth is Apple's `Authorization: ApplePass <token>` header, where the token
 * is an HMAC over the serial (member key) in a DIFFERENT context from the card
 * token, so neither secret derives the other. The registrations/{passType}
 * listing and /log carry no auth by protocol design.
 *
 * Passes added before this shipped carry no webServiceURL — each starts
 * updating after being re-added once (same serial, replaces in place).
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Plugin;
use Haramara\Core\Setup\Activator;
use Haramara\Core\Setup\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Device registrations, pass re-serves, and APNs pushes.
 *
 * @phpstan-type ApnsConfig array{pass_type_id:string,team_id:string,cert_path:string,cert_password:string,wwdr_path:string}
 */
final class WalletWebService implements Bootable {

	private const NS = 'haramara/v1';

	/** When a card last changed (unix time) — drives Last-Modified and passesUpdatedSince. */
	public const META_UPDATED = '_haramara_wallet_updated';

	/** When a device last downloaded this card's pass from here (unix time). */
	public const META_FETCHED = '_haramara_wallet_fetched';

	/**
	 * When EVERY pass last changed at once, and for which design:
	 * {design:int,time:int}. A new look (WalletPass::DESIGN) or a new goal
	 * redraws all of them, and no card's own clock knows it.
	 */
	private const OPTION_REFRESH = 'haramara_wallet_refresh';

	/** Cron hook that nudges the registered phones after such a change, batch by batch. */
	private const REFRESH_HOOK = 'haramara_wallet_refresh';

	private const REFRESH_BATCH  = 60;
	private const REFRESH_BUDGET = 20.0;

	/** APNs HTTP/2 endpoint; the device push token is appended. */
	private const APNS_ENDPOINT = 'https://api.push.apple.com/3/device/';

	/** Route fragments shared by the registration endpoints. */
	private const DEVICE_PATTERN = '(?P<device_id>[A-Za-z0-9]{8,64})';
	private const SERIAL_PATTERN = '(?P<serial>[a-z0-9]{8,64})';

	/**
	 * Hook the REST surface and the card-change listener.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'haramara_loyalty_card_updated', array( $this, 'on_card_updated' ), 10, 2 );

		// Changes that redraw every pass: a new design, or the owner's goal.
		add_action( 'init', array( $this, 'maybe_refresh_design' ) );
		add_action( 'update_option_' . Options::LOYALTY, array( $this, 'on_rule_changed' ), 10, 2 );
		add_action( 'add_option_' . Options::LOYALTY, array( $this, 'refresh_all' ), 10, 0 );
		add_action( self::REFRESH_HOOK, array( $this, 'refresh_batch' ) );
	}

	/**
	 * The PassKit web service endpoints. Auth happens inside the handlers —
	 * Apple's protocol mixes authenticated and open routes on one surface.
	 */
	public function register_routes(): void {
		$registration = '/wallet/v1/devices/' . self::DEVICE_PATTERN . '/registrations/(?P<pass_type>[^/]+)';

		register_rest_route(
			self::NS,
			$registration . '/' . self::SERIAL_PATTERN,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'register_device' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unregister_device' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		register_rest_route(
			self::NS,
			$registration,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_registrations' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/wallet/v1/passes/(?P<pass_type>[^/]+)/' . self::SERIAL_PATTERN,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_updated_pass' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/wallet/v1/log',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'log_messages' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Per-pass web-service secret. Deterministic (no storage), keyed like the
	 * card token but in a distinct HMAC context.
	 *
	 * @param string $member_key The member's public key (= pass serial).
	 */
	public static function auth_token( string $member_key ): string {
		return hash_hmac( 'sha256', 'wallet-pass:' . $member_key, wp_salt( 'auth' ) );
	}

	// ---------------------------------------------------------------------
	// Handlers.
	// ---------------------------------------------------------------------

	/**
	 * POST registration — Wallet announces a device shows this pass.
	 * 201 created, 200 already registered, 401 bad auth.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function register_device( \WP_REST_Request $request ): \WP_REST_Response {
		$serial = (string) $request['serial'];
		if ( ! $this->authorized( $request, $serial ) || 0 === $this->members()->member_id_for_key( $serial ) ) {
			return self::status( 401 );
		}

		$push_token = sanitize_text_field( (string) $request['pushToken'] );
		if ( '' === $push_token || strlen( $push_token ) > 200 ) {
			return self::status( 400 );
		}

		global $wpdb;
		$table    = self::table();
		$existing = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom registrations table.
			$wpdb->prepare(
				"SELECT id, push_token FROM {$table} WHERE device_id = %s AND serial = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				(string) $request['device_id'],
				$serial
			)
		);

		if ( null !== $existing ) {
			if ( (string) $existing->push_token !== $push_token ) {
				$wpdb->update( $table, array( 'push_token' => $push_token ), array( 'id' => (int) $existing->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom registrations table.
			}
			return self::status( 200 );
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom registrations table.
			$table,
			array(
				'device_id'  => (string) $request['device_id'],
				'push_token' => $push_token,
				'serial'     => $serial,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return self::status( 201 );
	}

	/**
	 * DELETE registration — the pass was removed from the device.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function unregister_device( \WP_REST_Request $request ): \WP_REST_Response {
		$serial = (string) $request['serial'];
		if ( ! $this->authorized( $request, $serial ) ) {
			return self::status( 401 );
		}

		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom registrations table.
			self::table(),
			array(
				'device_id' => (string) $request['device_id'],
				'serial'    => $serial,
			)
		);

		return self::status( 200 );
	}

	/**
	 * GET serials for a device, optionally only those changed since a tag.
	 * 200 with {lastUpdated, serialNumbers}, or 204 when nothing applies.
	 * Unauthenticated by protocol design — it only reveals opaque serials the
	 * device already shows.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function list_registrations( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom registrations table.
			$wpdb->prepare(
				"SELECT serial FROM {$table} WHERE device_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				(string) $request['device_id']
			)
		);

		if ( array() === $rows ) {
			return self::status( 204 );
		}

		$since   = absint( (string) $request->get_param( 'passesUpdatedSince' ) );
		$serials = array();
		$latest  = 0;

		foreach ( $rows as $serial ) {
			$member_id = $this->members()->member_id_for_key( (string) $serial );
			if ( 0 === $member_id ) {
				continue; // Member gone; stale registration.
			}
			$updated = $this->last_updated( $member_id );
			$latest  = max( $latest, $updated );
			if ( $updated > $since ) {
				$serials[] = (string) $serial;
			}
		}

		if ( array() === $serials ) {
			return self::status( 204 );
		}

		$response = new \WP_REST_Response(
			array(
				'lastUpdated'   => (string) $latest,
				'serialNumbers' => $serials,
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * GET the latest pass for a serial. Honors If-Modified-Since with a 304 so
	 * devices skip unchanged rebuilds.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_updated_pass( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$serial = (string) $request['serial'];
		if ( ! $this->authorized( $request, $serial ) ) {
			return self::status( 401 );
		}

		$member_id = $this->members()->member_id_for_key( $serial );
		if ( 0 === $member_id ) {
			return self::status( 404 );
		}

		$config = WalletPass::config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$updated  = $this->last_updated( $member_id );
		$modified = strtotime( (string) $request->get_header( 'if_modified_since' ) );
		if ( false !== $modified && $modified >= $updated ) {
			return self::status( 304 );
		}

		$card = $this->members()->card_for_member_key( $serial );
		if ( is_wp_error( $card ) ) {
			return $card;
		}

		$zip = $this->wallet_pass()->build_pkpass( $card, $config );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}

		// Only a phone with this pass asks for it here: the one sign that a
		// change (a stamp, a notice) reached the device, whatever iOS then
		// chose to show. The admin screen counts on it.
		update_post_meta( $member_id, self::META_FETCHED, time() );

		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', 'application/vnd.apple.pkpass' );
		$response->header( 'Last-Modified', gmdate( 'D, d M Y H:i:s', $updated ) . ' GMT' );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Content-Length', (string) strlen( $zip ) );

		// Same binary-emission pattern as WalletPass::get_pass(): the REST
		// server would JSON-encode the bytes; the identity guard spares every
		// other response.
		add_filter(
			'rest_pre_serve_request',
			static function ( bool $served, \WP_HTTP_Response $result ) use ( $zip, $response ): bool {
				if ( $result !== $response ) {
					return $served;
				}
				echo $zip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- signed binary .pkpass bytes.
				return true;
			},
			10,
			2
		);

		return $response;
	}

	/**
	 * POST /log — device-reported errors. Surfaced in the debug log only; the
	 * endpoint always answers 200 so devices never retry-loop.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function log_messages( \WP_REST_Request $request ): \WP_REST_Response {
		$logs = $request['logs'];
		if ( is_array( $logs ) ) {
			foreach ( $logs as $entry ) {
				if ( is_string( $entry ) ) {
					$this->log( 'Wallet device log: ' . $entry );
				}
			}
		}
		return self::status( 200 );
	}

	// ---------------------------------------------------------------------
	// Card-change and notice fanout.
	// ---------------------------------------------------------------------

	/**
	 * A stamp or redeem happened: mark the card changed and nudge every device
	 * showing its pass. Runs inline in the POS request — registrations per
	 * member are typically one device, and the APNs timeout is short.
	 *
	 * @param int    $member_id  Member post ID.
	 * @param string $member_key The member's public key (= pass serial).
	 */
	public function on_card_updated( int $member_id, string $member_key ): void {
		update_post_meta( $member_id, self::META_UPDATED, time() );

		$this->push_serial( $member_key );
	}

	/**
	 * A deploy brought a new pass design: have the passes already on phones
	 * fetch it. Runs on `init`, so it is settled before any device asks, and
	 * costs one autoloaded option read on every other request.
	 */
	public function maybe_refresh_design(): void {
		$state = get_option( self::OPTION_REFRESH );
		if ( is_array( $state ) && WalletPass::DESIGN === (int) ( $state['design'] ?? 0 ) ) {
			return;
		}
		$this->refresh_all();
	}

	/**
	 * The owner changed the reward rule. Only the goal is drawn on the pass
	 * (it sets how many seals the face has), so only a new goal redraws it.
	 *
	 * @param mixed $previous Stored value before the save.
	 * @param mixed $current  Stored value after it.
	 */
	public function on_rule_changed( mixed $previous, mixed $current ): void {
		$before = is_array( $previous ) ? (int) ( $previous['goal'] ?? 0 ) : 0;
		$after  = is_array( $current ) ? (int) ( $current['goal'] ?? 0 ) : 0;
		if ( $before !== $after ) {
			$this->refresh_all();
		}
	}

	/**
	 * Every pass changed at once: move the clock every card is compared
	 * against, then nudge the registered phones in the background. Nothing in
	 * a pass's "Aviso" changes, so no phone shows a notification.
	 */
	public function refresh_all(): void {
		update_option(
			self::OPTION_REFRESH,
			array(
				'design' => WalletPass::DESIGN,
				'time'   => time(),
			)
		);

		if ( WalletPass::configured() && self::device_count() > 0 && false === wp_next_scheduled( self::REFRESH_HOOK, array( 0 ) ) ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK, array( 0 ) );
		}
	}

	/**
	 * One batch of that nudge; schedules the next while phones remain. A
	 * phone that is missed still gets the new pass with its next stamp.
	 *
	 * @param int $after_id Only registrations with a larger id.
	 */
	public function refresh_batch( int $after_id = 0 ): void {
		$result = $this->push_batch( $after_id, self::REFRESH_BATCH, microtime( true ) + self::REFRESH_BUDGET );
		$next   = max( $after_id, $result['last_id'] );

		// No row attempted means the clock ran out before the first push:
		// stop here rather than loop on the same batch.
		if ( ! $result['done'] && $next > $after_id ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK, array( $next ) );
		}
	}

	/**
	 * Nudge every device that shows one card's pass. Used for a stamp, and by
	 * Notices for a notice sent to a single card.
	 *
	 * @param string $serial Pass serial (= member key).
	 * @return array{sent:int,failed:int}
	 */
	public function push_serial( string $serial ): array {
		$result = array(
			'sent'   => 0,
			'failed' => 0,
		);

		$config = WalletPass::config();
		if ( is_wp_error( $config ) ) {
			return $result; // Unconfigured install: nothing is registered, nothing to push.
		}

		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom registrations table.
			$wpdb->prepare(
				"SELECT id, push_token FROM {$table} WHERE serial = %s ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				$serial
			)
		);

		$counts           = $this->push_rows( is_array( $rows ) ? $rows : array(), $config );
		$result['sent']   = $counts['sent'];
		$result['failed'] = $counts['failed'];

		return $result;
	}

	/**
	 * Nudge one batch of registered devices, whatever card they hold. Used by
	 * Notices for a broadcast: every pass re-fetches and shows the new notice.
	 *
	 * @param int   $after_id Only registrations with a larger id.
	 * @param int   $limit    Batch size.
	 * @param float $deadline microtime() after which no new push is started (0 = none).
	 * @return array{sent:int,failed:int,last_id:int,done:bool}
	 */
	public function push_batch( int $after_id, int $limit, float $deadline = 0.0 ): array {
		global $wpdb;
		$table = self::table();

		return $this->push_page(
			$wpdb->prepare(
				"SELECT id, push_token FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				$after_id,
				$limit
			),
			$after_id,
			$limit,
			$deadline
		);
	}

	/**
	 * Nudge one batch of the devices that hold a card of ONE group: the cards
	 * a notice was written to (Notices::META_NOTICE_ID). Used by Notices for
	 * a send to groups. The same paging as push_batch(), by registration id,
	 * so a delivery that stops resumes after the last phone it tried.
	 *
	 * A card given a newer notice since then no longer matches and is left
	 * alone: that notice's own delivery nudges it.
	 *
	 * @param int   $notice_id The group's notice.
	 * @param int   $after_id  Only registrations with a larger id.
	 * @param int   $limit     Batch size.
	 * @param float $deadline  microtime() after which no new push is started (0 = none).
	 * @return array{sent:int,failed:int,last_id:int,done:bool}
	 */
	public function push_audience( int $notice_id, int $after_id, int $limit, float $deadline = 0.0 ): array {
		if ( $notice_id <= 0 ) {
			// No group named: nobody, never everybody.
			return array(
				'sent'    => 0,
				'failed'  => 0,
				'last_id' => $after_id,
				'done'    => true,
			);
		}

		global $wpdb;
		$table = self::table();

		return $this->push_page(
			$wpdb->prepare(
				// DISTINCT: a card must nudge each of its phones once even if a meta row were ever doubled.
				"SELECT DISTINCT d.id, d.push_token FROM {$table} d INNER JOIN {$wpdb->postmeta} k ON k.meta_key = %s AND k.meta_value = d.serial INNER JOIN {$wpdb->postmeta} n ON n.post_id = k.post_id AND n.meta_key = %s AND n.meta_value = %s WHERE d.id > %d ORDER BY d.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				Members::META_KEY,
				Notices::META_NOTICE_ID,
				(string) $notice_id,
				$after_id,
				$limit
			),
			$after_id,
			$limit,
			$deadline
		);
	}

	/**
	 * Push one page of registrations, selected by a prepared query that
	 * returns (id, push_token) in ascending id order, at most $limit rows.
	 *
	 * @param string $query    Prepared SELECT.
	 * @param int    $after_id The cursor the query started after.
	 * @param int    $limit    The query's LIMIT.
	 * @param float  $deadline microtime() after which no new push is started (0 = none).
	 * @return array{sent:int,failed:int,last_id:int,done:bool}
	 */
	private function push_page( string $query, int $after_id, int $limit, float $deadline ): array {
		$result = array(
			'sent'    => 0,
			'failed'  => 0,
			'last_id' => $after_id,
			'done'    => true,
		);

		$config = WalletPass::config();
		if ( is_wp_error( $config ) ) {
			return $result;
		}

		global $wpdb;
		$rows = $wpdb->get_results( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom registrations table; prepared by the two callers above.

		if ( ! is_array( $rows ) || array() === $rows ) {
			return $result;
		}

		$counts            = $this->push_rows( $rows, $config, $deadline );
		$result['sent']    = $counts['sent'];
		$result['failed']  = $counts['failed'];
		$result['last_id'] = $counts['last_id'];
		// A short page is the end of the table — unless the clock cut it short.
		$result['done'] = $counts['complete'] && count( $rows ) < $limit;

		return $result;
	}

	/**
	 * Push "this pass changed" to a set of registrations over ONE reused
	 * connection, pruning the ones APNs reports gone (410).
	 *
	 * @param array<int,object> $rows     Registration rows (id, push_token), ascending by id.
	 * @param ApnsConfig        $config   Signing config (WalletPass::config()).
	 * @param float             $deadline microtime() after which no new push is started (0 = none).
	 * @return array{sent:int,failed:int,last_id:int,complete:bool} `last_id` is the last row attempted; `complete` is false when the clock stopped the batch early.
	 */
	private function push_rows( array $rows, array $config, float $deadline = 0.0 ): array {
		$counts = array(
			'sent'     => 0,
			'failed'   => 0,
			'last_id'  => 0,
			'complete' => true,
		);

		global $wpdb;
		$table       = self::table();
		$ch          = null;
		$unreachable = 0;

		foreach ( $rows as $row ) {
			// Out of time: leave the rest for the next run. Always after at
			// least one row, so every call moves the cursor.
			if ( $deadline > 0 && $counts['last_id'] > 0 && microtime( true ) >= $deadline ) {
				$counts['complete'] = false;
				break;
			}
			$counts['last_id'] = (int) $row->id;

			// Three transport failures in a row means APNs is unreachable, not
			// that these tokens are bad: stop instead of burning a timeout per
			// device (a batch would otherwise outlive the request).
			if ( $unreachable >= 3 ) {
				++$counts['failed'];
				continue;
			}

			$status = $this->push_update( $ch, (string) $row->push_token, $config );
			if ( 200 === $status ) {
				++$counts['sent'];
				$unreachable = 0;
				continue;
			}
			++$counts['failed'];
			$unreachable = 0 === $status ? $unreachable + 1 : 0;
			if ( 410 === $status ) {
				$wpdb->delete( $table, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- APNs says the token is gone.
			}
		}

		if ( null !== $ch ) {
			curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- see push_update().
		}

		return $counts;
	}

	/**
	 * Empty APNs push: "this pass changed, come fetch it". Authenticated with
	 * the pass certificate itself (client cert), topic = the pass type ID.
	 * wp_remote_post() can't send HTTP/2 with a client certificate, so this is
	 * raw curl by necessity; the handle is reused so a batch rides one
	 * connection.
	 *
	 * @param \CurlHandle|null $ch         Reusable curl handle, opened on first use.
	 * @param string           $push_token Device push token from registration.
	 * @param ApnsConfig       $config     Signing config (WalletPass::config()).
	 * @return int HTTP status from APNs, or 0 on transport failure.
	 */
	private function push_update( ?\CurlHandle &$ch, string $push_token, array $config ): int {
		/**
		 * Answers an APNs push without sending it, the way `pre_http_request`
		 * does for the HTTP API (which this push cannot use). For a staging
		 * site or a local copy, where no real device should be nudged.
		 *
		 * @param int|null $status     HTTP status to report, or null to send the push.
		 * @param string   $push_token Device push token.
		 */
		$pre = apply_filters( 'haramara_wallet_pre_push', null, $push_token );
		if ( is_int( $pre ) ) {
			return $pre;
		}

		if ( ! function_exists( 'curl_init' ) || ! defined( 'CURL_HTTP_VERSION_2TLS' ) ) {
			$this->log( 'Wallet push skipped: curl with HTTP/2 unavailable.' );
			return 0;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions -- APNs requires HTTP/2 + client certs; the WP HTTP API supports neither.
		if ( null === $ch ) {
			$opened = curl_init();
			if ( false === $opened ) {
				return 0;
			}
			$ch = $opened;
		}

		curl_setopt_array(
			$ch,
			array(
				CURLOPT_URL            => self::APNS_ENDPOINT . rawurlencode( $push_token ),
				CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2TLS,
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => '{"aps":{}}',
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 3,
				CURLOPT_TIMEOUT        => 5,
				CURLOPT_SSLCERT        => $config['cert_path'],
				CURLOPT_HTTPHEADER     => array(
					'apns-topic: ' . $config['pass_type_id'],
					'apns-push-type: alert',
					'Content-Type: application/json',
				),
			)
		);
		if ( '' !== $config['cert_password'] ) {
			curl_setopt( $ch, CURLOPT_KEYPASSWD, $config['cert_password'] );
		}

		$body   = curl_exec( $ch );
		$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		if ( false === $body || ( 200 !== $status && 410 !== $status ) ) {
			$this->log( sprintf( 'Wallet push failed (%d): %s', $status, false === $body ? curl_error( $ch ) : (string) $body ) );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return $status;
	}

	// ---------------------------------------------------------------------
	// Support.
	// ---------------------------------------------------------------------

	/**
	 * When this member's pass content last changed: its own last stamp or
	 * redeem, the notice its pass now carries (a broadcast rewrites every
	 * pass), or the last change that redrew every pass (a new design, a new
	 * goal), whichever is newest. Falls back to the member's registration
	 * time for cards never stamped since Phase 2 shipped.
	 *
	 * This is the whole "has it changed?" test: it is the `lastUpdated` tag a
	 * device is handed, what `passesUpdatedSince` is compared against, and
	 * the pass's Last-Modified. A notice that did not move it would be pushed
	 * and then answered "nothing new".
	 *
	 * @param int $member_id Member post ID.
	 */
	private function last_updated( int $member_id ): int {
		$updated = (int) get_post_meta( $member_id, self::META_UPDATED, true );
		if ( $updated <= 0 ) {
			$updated = (int) get_post_time( 'U', true, $member_id );
		}
		$refresh = get_option( self::OPTION_REFRESH );

		return max(
			$updated,
			Notices::time_for_member( $member_id ),
			is_array( $refresh ) ? (int) ( $refresh['time'] ?? 0 ) : 0
		);
	}

	/**
	 * Validate Apple's `Authorization: ApplePass <token>` header for a serial.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $serial  Pass serial (= member key).
	 */
	private function authorized( \WP_REST_Request $request, string $serial ): bool {
		$header = trim( (string) $request->get_header( 'authorization' ) );
		if ( 0 !== stripos( $header, 'ApplePass ' ) ) {
			return false;
		}
		return hash_equals( self::auth_token( $serial ), trim( substr( $header, strlen( 'ApplePass ' ) ) ) );
	}

	/**
	 * How many device registrations exist — the passes currently installed in
	 * Apple Wallet (a pass on two devices counts twice).
	 */
	public static function device_count(): int {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, name from a constant.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * How many devices show one card's pass.
	 *
	 * @param string $serial Pass serial (= member key).
	 */
	public static function device_count_for( string $serial ): int {
		global $wpdb;
		$table = self::table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom registrations table.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE serial = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				$serial
			)
		);
	}

	/**
	 * How many cards have their pass in at least one Apple Wallet.
	 */
	public static function pass_count(): int {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, name from a constant.
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT serial) FROM {$table}" );
	}

	/**
	 * How many cards had their pass downloaded by a device since a moment —
	 * the passes that already carry whatever changed then.
	 *
	 * @param int    $since     Unix time.
	 * @param string $serial    Count this one card only ('' = every card).
	 * @param int    $notice_id Count only the cards that carry this notice — one group of a send to groups (0 = every card).
	 */
	public static function fetched_since( int $since, string $serial = '', int $notice_id = 0 ): int {
		if ( '' !== $serial ) {
			$member_id = ( Plugin::instance()->get( Members::class ) ?? new Members() )->member_id_for_key( $serial );
			return $member_id > 0 && (int) get_post_meta( $member_id, self::META_FETCHED, true ) >= $since ? 1 : 0;
		}

		global $wpdb;

		if ( $notice_id > 0 ) {
			return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one count over two meta keys; a meta_query would load posts.
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} f INNER JOIN {$wpdb->postmeta} n ON n.post_id = f.post_id AND n.meta_key = %s AND n.meta_value = %s WHERE f.meta_key = %s AND f.meta_value + 0 >= %d",
					Notices::META_NOTICE_ID,
					(string) $notice_id,
					self::META_FETCHED,
					$since
				)
			);
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one count over one meta key; a meta_query would load posts.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value + 0 >= %d",
				self::META_FETCHED,
				$since
			)
		);
	}

	/**
	 * Prefixed registrations table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . Activator::WALLET_DEVICES_TABLE;
	}

	/**
	 * Status-only response — Apple's protocol reads codes, not bodies.
	 * Always no-store: production sits behind a caching proxy that stores any
	 * GET without explicit cache headers, and a stale registrations listing
	 * makes devices skip real updates (observed on first prod verification).
	 *
	 * @param int $code HTTP status.
	 */
	private static function status( int $code ): \WP_REST_Response {
		$response = new \WP_REST_Response( null, $code );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The booted Members service (or a fresh one — Members is stateless).
	 */
	private function members(): Members {
		return Plugin::instance()->get( Members::class ) ?? new Members();
	}

	/**
	 * The booted WalletPass service (or a fresh one — it is stateless too).
	 */
	private function wallet_pass(): WalletPass {
		return Plugin::instance()->get( WalletPass::class ) ?? new WalletPass();
	}

	/**
	 * Debug-only diagnostics.
	 *
	 * @param string $message What went wrong.
	 */
	private function log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[haramara-core] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostics.
		}
	}
}
