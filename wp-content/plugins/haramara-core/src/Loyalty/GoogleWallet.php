<?php
/**
 * Google Wallet pass for the Lealtad Haramara card.
 *
 * The Android twin of WalletPass: the same card in Google Wallet. Where Apple
 * hands the phone a signed file and later asks OUR server for updates, Google
 * keeps the pass on ITS servers — we create a "loyalty object" there through
 * the Google Wallet REST API and change it the same way. So this class is an
 * API client, not a file builder:
 *
 *  - GET /app/loyalty/google-wallet?token= makes sure the program's class and
 *    this card's object exist at Google, then answers with the "Add to Google
 *    Wallet" link: a JWT signed with the service-account key that names the
 *    object. Nothing personal travels in it — the card is anonymous here and
 *    it is anonymous there.
 *  - Every stamp / redeem / undo (`haramara_loyalty_card_updated`) rewrites
 *    the object, so the pass in the phone shows the new count. Silently, like
 *    the Apple pass: no lock-screen notification is requested.
 *  - A notice (Notices) is added to each saved pass with `addMessage` as a
 *    TEXT_AND_NOTIFY message: text on the pass's details screen plus an
 *    Android notification. Google allows three such notifications per pass
 *    in 24 hours. The object itself also carries the notice in force as a
 *    plain message, because every rewrite REPLACES the object: without it
 *    the next stamp would wipe the notice off the pass.
 *
 * The pass's face is the card's: the track of brand seals the web card and
 * the Apple pass show, lit ones for the card's sellos, as the object's hero
 * image. Google fetches a picture from a public address instead of taking
 * its bytes, so SealImage keeps one PNG per seal state under uploads and the
 * object names the one for its state; a stamp rewrites the object with the
 * next. The count stays beside it as text — it is what a screen reader
 * reads, and what is left where the picture cannot be drawn or Google will
 * not take it (sync_card() then sends the card again without it).
 *
 * Content policy (PRODUCT.md), as on every other surface: with no goal set
 * the pass shows the seals, the stamp count and nothing else — no reward
 * line, no "rewards" counter. The reward text is the owner's own, and only
 * appears once a goal exists.
 *
 * Configuration is constants-only, like Apple's and Twilio's:
 * `HARAMARA_GOOGLE_WALLET_ISSUER_ID` and `HARAMARA_GOOGLE_WALLET_KEY_PATH`,
 * the latter pointing at the service-account JSON key OUTSIDE the webroot
 * (deploys rsync --delete and chmod 644 this tree). Until both exist the
 * route answers 503, /app/config reports google_wallet=false and the card
 * page shows no button: the feature is inert. Setup: docs/google-wallet.md.
 *
 * A new Issuer account starts in Google's demo mode: only its own test
 * accounts can save a pass until Google grants publishing access. For that
 * stretch `HARAMARA_GOOGLE_WALLET_DEMO` (true) keeps everything working but
 * unannounced — /app/config still says google_wallet=false, so no guest is
 * offered a button that would fail for them, while the team reaches it at
 * `/lealtad/?google-wallet=1`.
 *
 * Which cards have a pass is tracked with one meta flag, set when their object
 * is first created. It means "an object exists at Google", not "the guest
 * finished saving it".
 *
 * Shapes follow Google's published API (discovery document revision 20261218
 * and the loyalty-card guides, read December 2026):
 * https://developers.google.com/wallet/retail/loyalty-cards
 * The first real pass was saved and stamped in December 2026, in demo mode.
 * Not yet run against Google: the notice path (`loyaltyobject.addmessage`,
 * the `Message` type and the object's `messages[]`, read in the reference
 * the same month) and the seals (`heroImage`, revision 20261220) — see the
 * runbook.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Plugin;
use Haramara\Core\Setup\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Wallet REST client for the loyalty card.
 *
 * @phpstan-type GoogleConfig array{issuer_id:string,client_email:string,private_key:string}
 * @phpstan-type ApiResult array{status:int,body:array<string,mixed>}
 */
final class GoogleWallet implements Bootable {

	private const NS = 'haramara/v1';

	/** Google Wallet REST base and the OAuth pieces it needs. */
	private const API       = 'https://walletobjects.googleapis.com/walletobjects/v1';
	private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	private const SCOPE     = 'https://www.googleapis.com/auth/wallet_object.issuer';

	/** The signed JWT is appended to this. */
	public const SAVE_URL = 'https://pay.google.com/gp/v/save/';

	/** Member meta: a loyalty object was created at Google for this card. */
	public const META_OBJECT = '_haramara_gwallet';

	/** Identifier suffix of the one loyalty class (`{issuerId}.{suffix}`). */
	private const CLASS_SUFFIX = 'haramara_lealtad';

	/** Option: the class definition Google last accepted (hash + when). */
	private const CLASS_OPTION = 'haramara_gwallet_class';

	/** Option: the last thing Google refused, for the admin Estado block. */
	private const ERROR_OPTION = 'haramara_gwallet_last_error';

	/** Seconds one outbound call may take. */
	private const TIMEOUT = 8;

	/** Seconds: how often the class is re-asserted, and an access token's life. */
	private const DAY  = 86400;
	private const HOUR = 3600;

	/**
	 * Copy that goes on the pass, per language. Authored here (like
	 * CardPage::strings()) rather than through gettext: the pass carries both
	 * languages at once and Google picks by the phone's locale.
	 *
	 * Copy rules (PRODUCT.md): nothing here promises a reward or says what
	 * earns a stamp — those lines are the owner's settings.
	 */
	private const COPY = array(
		'es' => array(
			'program' => 'Lealtad Haramara',
			'stamps'  => 'Sellos',
			'rewards' => 'Recompensas',
			'card'    => 'Tarjeta',
			'seals'   => '%1$d de %2$d sellos encendidos', // The picture's description, as on the web card.
			'with'    => 'Con %d sellos', // %d: stamps needed for the reward.
			'how'     => 'Cómo funciona',
			'show'    => 'Muestra este código en barra al pagar.',
			'link'    => 'Tu tarjeta en la web',
		),
		'en' => array(
			'program' => 'Haramara Loyalty',
			'stamps'  => 'Stamps',
			'rewards' => 'Rewards',
			'card'    => 'Card',
			'seals'   => '%1$d of %2$d seals lit',
			'with'    => 'With %d stamps',
			'how'     => 'How it works',
			'show'    => 'Show this code at the bar when you pay.',
			'link'    => 'Your card on the web',
		),
	);

	/** Header of a notice on the pass: the house's name, as on the Apple pass. */
	private const NOTICE_HEADER = 'Haramara';

	/**
	 * Hook the REST route and the card-change listener.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'haramara_loyalty_card_updated', array( $this, 'on_card_updated' ), 15, 2 );
	}

	/**
	 * GET /app/loyalty/google-wallet — token-authenticated, like the Apple route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NS,
			'/app/loyalty/google-wallet',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_save_link' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'description'       => __( 'Token firmado de la tarjeta de lealtad (o el enlace del QR que lo contiene).', 'haramara-core' ),
						'sanitize_callback' => static fn( $value ): string => Members::normalize_token( (string) $value ),
					),
				),
			)
		);
	}

	/**
	 * Whether this install can talk to Google Wallet (constants + key file).
	 * Cheap enough for get_config: two constant reads and one small file.
	 */
	public static function configured(): bool {
		return ! is_wp_error( self::config() );
	}

	/**
	 * Whether the pass is being tried out before Google's approval: it works,
	 * but guests are not offered it (see the class comment).
	 */
	public static function demo(): bool {
		return defined( 'HARAMARA_GOOGLE_WALLET_DEMO' ) && (bool) constant( 'HARAMARA_GOOGLE_WALLET_DEMO' );
	}

	/**
	 * Whether clients should offer "Add to Google Wallet" — the flag
	 * /app/config reports.
	 */
	public static function offered(): bool {
		return self::configured() && ! self::demo();
	}

	/**
	 * How many cards have an object at Google — an upper bound on saved
	 * passes: the object is created when the button is tapped, before the
	 * guest confirms in Google Wallet.
	 */
	public static function object_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed count; a meta_query would load posts.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_OBJECT )
		);
	}

	/**
	 * The last call Google refused, for the admin screen — production runs
	 * without WP_DEBUG, so the debug log alone would hide a first failure.
	 *
	 * @return array{time:int,message:string}|null
	 */
	public static function last_error(): ?array {
		$stored = get_option( self::ERROR_OPTION );
		if ( ! is_array( $stored ) || empty( $stored['message'] ) ) {
			return null;
		}
		return array(
			'time'    => (int) ( $stored['time'] ?? 0 ),
			'message' => (string) $stored['message'],
		);
	}

	// ---------------------------------------------------------------------
	// Save link.
	// ---------------------------------------------------------------------

	/**
	 * Create (or refresh) the card's object at Google and answer with the
	 * "Add to Google Wallet" link.
	 *
	 * Token validation runs FIRST so unconfigured installs still answer
	 * 403/404 for bad tokens, exactly like the Apple route.
	 *
	 * @param \WP_REST_Request $request Incoming request with the card token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_save_link( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$card = $this->members()->card_for_token( (string) $request['token'] );
		if ( is_wp_error( $card ) ) {
			return $card;
		}

		$config = self::config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$member_id = $this->members()->member_id_for_key( (string) $card['memberKey'] );
		$known     = $member_id > 0 && (bool) get_post_meta( $member_id, self::META_OBJECT, true );

		$synced = $this->sync_card( $card, $config, $known, true );
		if ( is_wp_error( $synced ) ) {
			return $synced;
		}
		if ( $member_id > 0 && ! $known ) {
			update_post_meta( $member_id, self::META_OBJECT, 1 );
		}

		$jwt = self::sign_jwt( self::save_claims( (string) $card['memberKey'], $config ), $config['private_key'] );
		if ( '' === $jwt ) {
			return new \WP_Error(
				'haramara_google_wallet_sign_failed',
				__( 'No se pudo firmar el pase de Google Wallet.', 'haramara-core' ),
				array( 'status' => 500 )
			);
		}

		$response = new \WP_REST_Response( array( 'save_url' => self::SAVE_URL . $jwt ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Claims of the save link's JWT.
	 *
	 * The object already exists at Google, so the token only has to NAME it —
	 * the form Google's own samples use for existing objects — which keeps the
	 * link far below the 1800 characters browsers are trusted with.
	 *
	 * Public and static so the claims can be inspected without credentials.
	 *
	 * @param string       $member_key The member's public key.
	 * @param GoogleConfig $config     API config (see config()).
	 * @return array<string,mixed>
	 */
	public static function save_claims( string $member_key, array $config ): array {
		return array(
			'iss'     => $config['client_email'],
			'aud'     => 'google',
			'typ'     => 'savetowallet',
			'iat'     => time(),
			'origins' => array( self::site_origin() ),
			'payload' => array(
				'loyaltyObjects' => array(
					array( 'id' => self::object_id( $member_key, $config ) ),
				),
			),
		);
	}

	// ---------------------------------------------------------------------
	// Card-change fanout.
	// ---------------------------------------------------------------------

	/**
	 * A stamp, redeem or undo happened: refresh the card's object at Google.
	 *
	 * Deferred to shutdown so the bar's screen answers immediately — a slow
	 * API call must never hold up the counter.
	 *
	 * @param int    $member_id  Member post ID.
	 * @param string $member_key The member's public key.
	 */
	public function on_card_updated( int $member_id, string $member_key ): void {
		if ( ! get_post_meta( $member_id, self::META_OBJECT, true ) ) {
			return; // This card was never sent to Google Wallet.
		}

		$config = self::config();
		if ( is_wp_error( $config ) ) {
			return;
		}

		add_action(
			'shutdown',
			function () use ( $member_id, $member_key, $config ): void {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
				// Read at the last moment: two quick stamps send the final count.
				$card = $this->members()->card_for_member_key( $member_key );
				if ( is_wp_error( $card ) ) {
					return;
				}
				$synced = $this->sync_card( $card, $config, true, false );
				if ( is_wp_error( $synced ) && 'haramara_google_wallet_gone' === $synced->get_error_code() ) {
					delete_post_meta( $member_id, self::META_OBJECT ); // Google no longer has this object.
				}
			}
		);
	}

	// ---------------------------------------------------------------------
	// Notices.
	// ---------------------------------------------------------------------

	/**
	 * Add a notice to one batch of saved passes. Used by Notices for a
	 * broadcast. Does nothing — and reports the channel finished — while the
	 * integration has no credentials.
	 *
	 * @param array{id:int,es:string,en:string} $notice   Notice being delivered.
	 * @param int                               $after_id Only members with a larger post ID.
	 * @param int                               $limit    Batch size.
	 * @param float                             $deadline microtime() after which no new call is started (0 = none).
	 * @return array{sent:int,failed:int,last_id:int,done:bool}
	 */
	public function message_batch( array $notice, int $after_id, int $limit, float $deadline = 0.0 ): array {
		$result = array(
			'sent'    => 0,
			'failed'  => 0,
			'last_id' => $after_id,
			'done'    => true,
		);

		$config = self::config();
		if ( is_wp_error( $config ) ) {
			return $result;
		}

		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- keyset pagination over one meta key; WP_Query cannot express `post_id > n` cheaply.
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d",
				self::META_OBJECT,
				$after_id,
				$limit
			)
		);
		if ( array() === $ids ) {
			return $result;
		}

		$unreachable = 0;
		$complete    = true;

		foreach ( $ids as $id ) {
			// Out of time: leave the rest for the next run. Always after at
			// least one card, so every call moves the cursor.
			if ( $deadline > 0 && $result['last_id'] > $after_id && microtime( true ) >= $deadline ) {
				$complete = false;
				break;
			}
			$member_id         = (int) $id;
			$result['last_id'] = $member_id;

			// Three transport failures in a row means Google is unreachable
			// from here: stop spending a timeout per card.
			if ( $unreachable >= 3 ) {
				++$result['failed'];
				continue;
			}

			$status = $this->add_message( $notice, $member_id, $config );
			if ( 200 === $status ) {
				++$result['sent'];
				$unreachable = 0;
				continue;
			}
			++$result['failed'];
			$unreachable = 0 === $status ? $unreachable + 1 : 0;
		}

		$result['done'] = $complete && count( $ids ) < $limit;

		return $result;
	}

	/**
	 * Add a notice to one card's saved pass. Used by Notices for a notice
	 * sent to a single card.
	 *
	 * @param array{id:int,es:string,en:string} $notice    Notice being delivered.
	 * @param int                               $member_id Member post ID.
	 * @return array{sent:int,failed:int}
	 */
	public function message_member( array $notice, int $member_id ): array {
		$result = array(
			'sent'   => 0,
			'failed' => 0,
		);

		$config = self::config();
		if ( is_wp_error( $config ) || $member_id <= 0 || ! get_post_meta( $member_id, self::META_OBJECT, true ) ) {
			return $result;
		}

		if ( 200 === $this->add_message( $notice, $member_id, $config ) ) {
			++$result['sent'];
		} else {
			++$result['failed'];
		}
		return $result;
	}

	/**
	 * One `addMessage` call: the notice on this card's pass, with an Android
	 * notification.
	 *
	 * @param array{id:int,es:string,en:string} $notice    Notice being delivered.
	 * @param int                               $member_id Member post ID.
	 * @param GoogleConfig                      $config    API config.
	 * @return int HTTP status, 0 when Google could not be reached.
	 */
	private function add_message( array $notice, int $member_id, array $config ): int {
		$member_key = (string) get_post_meta( $member_id, Members::META_KEY, true );
		if ( '' === $member_key ) {
			return 404;
		}

		$response = $this->request(
			'POST',
			'/loyaltyObject/' . rawurlencode( self::object_id( $member_key, $config ) ) . '/addMessage',
			array( 'message' => self::notice_message( $notice, true ) ),
			$config
		);

		if ( 404 === $response['status'] ) {
			delete_post_meta( $member_id, self::META_OBJECT ); // Google no longer has this object.
		}
		return $response['status'];
	}

	/**
	 * A notice as a Google Wallet `Message`.
	 *
	 * Sent through `addMessage` it notifies (TEXT_AND_NOTIFY). On the object
	 * itself it is plain TEXT: the object is rewritten at every stamp, and a
	 * stamp must never announce an old notice again. Same id both ways.
	 *
	 * Public and static so the shape can be inspected without credentials.
	 *
	 * @param array{id:int,es:string,en:string} $notice Notice.
	 * @param bool                              $notify Ask Google to notify the phone.
	 * @return array<string,mixed>
	 */
	public static function notice_message( array $notice, bool $notify ): array {
		return array(
			'id'            => 'hm-notice-' . $notice['id'],
			'header'        => self::NOTICE_HEADER,
			'body'          => $notice['es'],
			'localizedBody' => self::localized_pair( $notice['es'], $notice['en'] ),
			'messageType'   => $notify ? 'TEXT_AND_NOTIFY' : 'TEXT',
		);
	}

	// ---------------------------------------------------------------------
	// Class + object sync.
	// ---------------------------------------------------------------------

	/**
	 * Make Google's copy of a card match ours.
	 *
	 * The object is REPLACED (PUT), never patched: its content depends on the
	 * owner's rule, and a patch would leave the reward line of a rule that has
	 * since been removed on every pass. A replace means what we send is what
	 * the pass shows.
	 *
	 * @param array<string,int|string> $card   Card payload (Members).
	 * @param GoogleConfig             $config API config (see config()).
	 * @param bool                     $known  We believe the object exists (try the update first).
	 * @param bool                     $create Create the object when Google does not have it.
	 * @return true|\WP_Error
	 */
	private function sync_card( array $card, array $config, bool $known, bool $create ) {
		$class = $this->ensure_class( $config );
		if ( is_wp_error( $class ) ) {
			return $class;
		}

		$object   = self::object_definition( $card, $config );
		$response = $this->write_object( $object, $config, $known, $create );

		// The seals are the one part of a card Google has to come and fetch
		// from us, and nothing says what it answers when it cannot. If it
		// turns the card down with them, send it once more without: a pass
		// that shows its count is worth more than a pass that would not save.
		if ( isset( $object['heroImage'] ) && self::refused( $response['status'] ) ) {
			$said = is_array( $response['body']['error'] ?? null ) ? (string) ( $response['body']['error']['message'] ?? '' ) : '';
			unset( $object['heroImage'] );
			$response = $this->write_object( $object, $config, $known, $create );
			if ( 200 === $response['status'] ) {
				// Synced, but not as meant: this stays on the Estado screen
				// until a card goes through with its seals.
				self::remember_error( trim( 'Google no aceptó la imagen de los sellos; el pase quedó solo con el número. ' . $said ) );
				return true;
			}
		}

		if ( 404 === $response['status'] && $known && ! $create ) {
			return new \WP_Error( 'haramara_google_wallet_gone', __( 'Google Wallet ya no tiene esta tarjeta.', 'haramara-core' ), array( 'status' => 404 ) );
		}

		if ( 200 !== $response['status'] ) {
			return self::api_error( $response );
		}

		self::forget_error();
		return true;
	}

	/**
	 * Create or replace one object at Google, leading with the call most
	 * likely to succeed; each falls back to the other.
	 *
	 * @param array<string,mixed> $definition Object definition.
	 * @param GoogleConfig        $config     API config.
	 * @param bool                $known      We believe the object exists (try the update first).
	 * @param bool                $create     Create the object when Google does not have it.
	 * @return ApiResult
	 */
	private function write_object( array $definition, array $config, bool $known, bool $create ): array {
		$path = '/loyaltyObject/' . rawurlencode( (string) $definition['id'] );

		if ( $known ) {
			$response = $this->request( 'PUT', $path, $definition, $config );
			if ( 404 === $response['status'] && $create ) {
				$response = $this->request( 'POST', '/loyaltyObject', $definition, $config );
			}
			return $response;
		}

		$response = $this->request( 'POST', '/loyaltyObject', $definition, $config );
		if ( 409 === $response['status'] ) {
			// Already there: an earlier tap, or a concurrent one.
			$response = $this->request( 'PUT', $path, $definition, $config );
		}
		return $response;
	}

	/**
	 * Whether Google turned a card down for what it says — as opposed to who
	 * is asking (401, 403), how often (429), or the two answers that are
	 * steps of a create-or-replace (404, 409).
	 *
	 * @param int $status HTTP status of the answer.
	 */
	private static function refused( int $status ): bool {
		return $status >= 400 && $status < 500 && ! in_array( $status, array( 401, 403, 404, 409, 429 ), true );
	}

	/**
	 * Create or update the program's loyalty class. The definition Google last
	 * accepted is remembered by hash, so the usual cost is one option read; it
	 * is re-asserted once a day so a class edited from elsewhere (another
	 * install pointed at the same issuer) heals by itself.
	 *
	 * PATCHed, not replaced: the class has no conditional fields, and a merge
	 * keeps whatever the owner adds to it from the Google Wallet console.
	 *
	 * @param GoogleConfig $config API config.
	 * @return true|\WP_Error
	 */
	private function ensure_class( array $config ) {
		$definition = self::class_definition( $config );
		$hash       = md5( (string) wp_json_encode( $definition ) );
		$accepted   = get_option( self::CLASS_OPTION );

		if ( is_array( $accepted ) && ( $accepted['hash'] ?? '' ) === $hash && (int) ( $accepted['time'] ?? 0 ) > time() - self::DAY ) {
			return true;
		}

		$path     = '/loyaltyClass/' . rawurlencode( (string) $definition['id'] );
		$response = $this->request( 'PATCH', $path, $definition, $config );

		if ( 404 === $response['status'] ) {
			$response = $this->request( 'POST', '/loyaltyClass', $definition, $config );
			if ( 409 === $response['status'] ) {
				// Created by a concurrent request between our two calls.
				$response = $this->request( 'PATCH', $path, $definition, $config );
			}
		}

		if ( 200 !== $response['status'] ) {
			return self::api_error( $response );
		}

		update_option(
			self::CLASS_OPTION,
			array(
				'hash' => $hash,
				'time' => time(),
			),
			false
		);
		return true;
	}

	/**
	 * The loyalty class: what every card shares — issuer, program, logo, colour.
	 *
	 * Brand palette (DESIGN.md): noche ground, the same as the Apple pass;
	 * Google picks the text colour from the background's luminance.
	 *
	 * Public and static so the definition can be inspected without credentials.
	 *
	 * @param GoogleConfig $config API config.
	 * @return array<string,mixed>
	 */
	public static function class_definition( array $config ): array {
		$url = defined( 'HARAMARA_CORE_URL' ) ? HARAMARA_CORE_URL : plugin_dir_url( dirname( __DIR__, 2 ) . '/haramara-core.php' );

		return array(
			'id'                                     => self::class_id( $config ),
			'issuerName'                             => 'Haramara Café',
			'programName'                            => self::COPY['es']['program'],
			'localizedProgramName'                   => self::localized( 'program' ),
			// Fetched by Google's servers, so it must be a public static file.
			// 660 px square, full-bleed, the seal inside the circular mask's
			// safe area (Google's logo guidelines).
			'programLogo'                            => array(
				'sourceUri'          => array( 'uri' => $url . 'assets/wallet/google-logo.png' ),
				'contentDescription' => array(
					'defaultValue' => array(
						'language' => 'es-MX',
						'value'    => 'Haramara',
					),
				),
			),
			'accountIdLabel'                         => self::COPY['es']['card'],
			'localizedAccountIdLabel'                => self::localized( 'card' ),
			'hexBackgroundColor'                     => '#0d0c0a',
			'countryCode'                            => 'MX',
			// A class is only usable once it leaves DRAFT. UNDER_REVIEW is the
			// status an issuer sets — and keeps sending on every update;
			// Google moves it to APPROVED by itself.
			'reviewStatus'                           => 'UNDER_REVIEW',
			// The card is a bearer link on the web and a shareable file in
			// Apple Wallet; the same holds here. Pinning it to the first
			// Google account that saves it would lock out a guest who changes
			// accounts, with nobody able to release it.
			'multipleDevicesAndHoldersAllowedStatus' => 'MULTIPLE_HOLDERS',
		);
	}

	/**
	 * The loyalty object: one card.
	 *
	 * Its face is the track of seals (seal_image()). With no goal: the seals,
	 * the stamp count, how to use the card, and nothing else. With a goal:
	 * progress toward it, the rewards ready to claim, and the owner's reward
	 * line when one is written.
	 *
	 * Public and static so the definition can be inspected without credentials.
	 *
	 * @param array<string,int|string> $card   Card payload (Members).
	 * @param GoogleConfig             $config API config.
	 * @return array<string,mixed>
	 */
	public static function object_definition( array $card, array $config ): array {
		$rules   = Options::loyalty();
		$goal    = (int) $card['goal'];
		$balance = (int) $card['balance'];
		$handle  = strtoupper( substr( (string) $card['memberKey'], 0, 8 ) );

		if ( $goal > 0 ) {
			// A card that just completed the goal reads full, not empty — the
			// same rule the web card draws its squares by.
			$toward = $balance % $goal;
			if ( 0 === $toward && $balance > 0 ) {
				$toward = $goal;
			}
			// Language-neutral on purpose: a balance string cannot be translated.
			$points = array( 'string' => $toward . '/' . $goal );
		} else {
			$points = array( 'int' => (int) $card['stamps'] );
		}

		$object = array(
			'id'              => self::object_id( (string) $card['memberKey'], $config ),
			'classId'         => self::class_id( $config ),
			'state'           => 'ACTIVE',
			// A short, non-secret handle so a guest can tell two cards apart.
			// It also keeps Google from printing the whole card link under
			// the QR, which is what it shows when nothing else is given.
			'accountId'       => $handle,
			// The card LINK, like the web card's QR: any phone camera opens
			// it, and every endpoint accepts it (Members::normalize_token).
			'barcode'         => array(
				'type'          => 'QR_CODE',
				'value'         => (string) $card['url'],
				'alternateText' => $handle,
			),
			'loyaltyPoints'   => array(
				'label'          => self::COPY['es']['stamps'],
				'localizedLabel' => self::localized( 'stamps' ),
				'balance'        => $points,
			),
			'textModulesData' => array(),
			'linksModuleData' => array(
				'uris' => array(
					array(
						'id'                   => 'card',
						'uri'                  => (string) $card['url'],
						'description'          => self::COPY['es']['link'],
						'localizedDescription' => self::localized( 'link' ),
					),
				),
			),
		);

		if ( $goal > 0 ) {
			$object['secondaryLoyaltyPoints'] = array(
				'label'          => self::COPY['es']['rewards'],
				'localizedLabel' => self::localized( 'rewards' ),
				'balance'        => array( 'int' => (int) $card['available'] ),
			);

			if ( '' !== $rules['reward_es'] ) {
				$object['textModulesData'][] = array(
					'id'              => 'reward',
					'header'          => sprintf( self::COPY['es']['with'], $goal ),
					'localizedHeader' => self::localized_pair( sprintf( self::COPY['es']['with'], $goal ), sprintf( self::COPY['en']['with'], $goal ) ),
					'body'            => $rules['reward_es'],
					'localizedBody'   => self::localized_pair( $rules['reward_es'], $rules['reward_en'] ),
				);
			}
		}

		// The owner's own line on how the card works rides along when written.
		$how_es = trim( self::COPY['es']['show'] . ' ' . $rules['rule_es'] );
		$how_en = trim( self::COPY['en']['show'] . ' ' . ( '' !== $rules['rule_en'] ? $rules['rule_en'] : $rules['rule_es'] ) );

		$object['textModulesData'][] = array(
			'id'              => 'how',
			'header'          => self::COPY['es']['how'],
			'localizedHeader' => self::localized( 'how' ),
			'body'            => $how_es,
			'localizedBody'   => self::localized_pair( $how_es, $how_en ),
		);

		// The card's face. The count above stays whether or not there is a
		// picture: it is the text a screen reader and a slow phone have.
		$seals = self::seal_image( $card );
		if ( null !== $seals ) {
			$object['heroImage'] = $seals;
		}

		// The notice in force rides on the object, or the replace (PUT) that
		// follows the next stamp would take it off the pass. Plain TEXT: only
		// addMessage announces a notice (see notice_message()).
		$notice = Notices::for_member_key( (string) $card['memberKey'] );
		if ( null !== $notice ) {
			$object['messages'] = array( self::notice_message( $notice, false ) );
		}

		return $object;
	}

	/**
	 * The card's seals as the pass's hero image: the picture for this card's
	 * seal state (SealImage), described the way the web card names its track.
	 * Null where the picture cannot be had; the pass then shows its count.
	 *
	 * The picture is seals and nothing else — no figure, no word — so with no
	 * goal it promises what the web card's ten seals promise: nothing.
	 *
	 * @param array<string,int|string> $card Card payload (Members).
	 * @return array<string,mixed>|null
	 */
	private static function seal_image( array $card ): ?array {
		$face = SealStrip::track( $card );
		$url  = SealImage::url( $face['size'], $face['on'] );
		if ( null === $url ) {
			return null;
		}

		return array(
			'sourceUri'          => array( 'uri' => $url ),
			'contentDescription' => self::localized_pair(
				sprintf( self::COPY['es']['seals'], $face['on'], $face['size'] ),
				sprintf( self::COPY['en']['seals'], $face['on'], $face['size'] )
			),
		);
	}

	/**
	 * A LocalizedString for one of the COPY entries: Spanish by default,
	 * English for English phones.
	 *
	 * @param string $key COPY key.
	 * @return array<string,mixed>
	 */
	private static function localized( string $key ): array {
		return self::localized_pair( self::COPY['es'][ $key ], self::COPY['en'][ $key ] );
	}

	/**
	 * A LocalizedString from a Spanish text and its English pair. An empty
	 * English text (the owner wrote only the Spanish line) leaves Spanish as
	 * the only value rather than showing English phones a blank.
	 *
	 * @param string $es Spanish text.
	 * @param string $en English text, or ''.
	 * @return array<string,mixed>
	 */
	private static function localized_pair( string $es, string $en ): array {
		$string = array(
			'defaultValue' => array(
				'language' => 'es-MX',
				'value'    => $es,
			),
		);
		if ( '' !== $en ) {
			$string['translatedValues'] = array(
				array(
					'language' => 'en',
					'value'    => $en,
				),
			);
		}
		return $string;
	}

	/**
	 * Resource ID of the program class.
	 *
	 * @param GoogleConfig $config API config.
	 */
	private static function class_id( array $config ): string {
		return $config['issuer_id'] . '.' . self::CLASS_SUFFIX;
	}

	/**
	 * Resource ID of a card's object. The member key is lowercase
	 * alphanumeric, so it is already a legal identifier.
	 *
	 * @param string       $member_key The member's public key.
	 * @param GoogleConfig $config     API config.
	 */
	private static function object_id( string $member_key, array $config ): string {
		return $config['issuer_id'] . '.hm-' . $member_key;
	}

	/**
	 * This site's origin (`scheme://host[:port]`), from the stored home URL so
	 * it is the same whichever request asks.
	 */
	private static function site_origin(): string {
		$home = (string) get_option( 'home' );
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		if ( '' === $host ) {
			return untrailingslashit( $home );
		}
		$scheme = (string) wp_parse_url( $home, PHP_URL_SCHEME );
		$port   = wp_parse_url( $home, PHP_URL_PORT );

		return ( '' !== $scheme ? $scheme : 'https' ) . '://' . $host . ( is_int( $port ) ? ':' . $port : '' );
	}

	// ---------------------------------------------------------------------
	// Configuration.
	// ---------------------------------------------------------------------

	/**
	 * API configuration from wp-config constants + the service-account key
	 * file, or the 503 explaining what is missing. Never stored in the
	 * database, mirroring WalletPass::config().
	 *
	 * @return GoogleConfig|\WP_Error
	 */
	public static function config(): array|\WP_Error {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$cache = self::read_config();
		return $cache;
	}

	/**
	 * Uncached body of config().
	 *
	 * @return GoogleConfig|\WP_Error
	 */
	private static function read_config(): array|\WP_Error {
		$issuer_id = defined( 'HARAMARA_GOOGLE_WALLET_ISSUER_ID' ) ? trim( (string) constant( 'HARAMARA_GOOGLE_WALLET_ISSUER_ID' ) ) : '';
		$key_path  = defined( 'HARAMARA_GOOGLE_WALLET_KEY_PATH' ) ? (string) constant( 'HARAMARA_GOOGLE_WALLET_KEY_PATH' ) : '';

		if ( 1 !== preg_match( '/^\d{5,30}$/', $issuer_id ) || '' === $key_path ) {
			return new \WP_Error(
				'haramara_google_wallet_not_configured',
				__( 'Google Wallet no está configurado en este servidor.', 'haramara-core' ),
				array( 'status' => 503 )
			);
		}

		if ( ! function_exists( 'openssl_sign' ) ) {
			return new \WP_Error(
				'haramara_google_wallet_unavailable',
				__( 'El servidor no puede firmar pases de Google Wallet.', 'haramara-core' ),
				array( 'status' => 503 )
			);
		}

		$json = is_readable( $key_path )
			? file_get_contents( $key_path ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- service-account key outside the webroot.
			: false;
		if ( false === $json ) {
			return new \WP_Error(
				'haramara_google_wallet_key_unreadable',
				__( 'No se pudo leer la llave de Google Wallet.', 'haramara-core' ),
				array( 'status' => 503 )
			);
		}

		$key   = json_decode( $json, true );
		$email = is_array( $key ) && is_string( $key['client_email'] ?? null ) ? $key['client_email'] : '';
		$pem   = is_array( $key ) && is_string( $key['private_key'] ?? null ) ? $key['private_key'] : '';

		// A key that parses is the difference between "Activo" and a save
		// button that fails for every guest.
		if ( '' === $email || '' === $pem || false === openssl_pkey_get_private( $pem ) ) {
			return new \WP_Error(
				'haramara_google_wallet_key_invalid',
				__( 'La llave de Google Wallet no es una llave de cuenta de servicio válida.', 'haramara-core' ),
				array( 'status' => 503 )
			);
		}

		return array(
			'issuer_id'    => $issuer_id,
			'client_email' => $email,
			'private_key'  => $pem,
		);
	}

	// ---------------------------------------------------------------------
	// HTTP + auth.
	// ---------------------------------------------------------------------

	/**
	 * One authenticated call to the Google Wallet REST API.
	 *
	 * @param string              $method HTTP verb.
	 * @param string              $path   Path under the API base, starting with '/'.
	 * @param array<string,mixed> $body   JSON body.
	 * @param GoogleConfig        $config API config.
	 * @return ApiResult status 0 = could not reach Google or authenticate.
	 */
	private function request( string $method, string $path, array $body, array $config ): array {
		$failed = array(
			'status' => 0,
			'body'   => array(),
		);

		$token = $this->access_token( $config );
		if ( '' === $token ) {
			return $failed;
		}

		$response = wp_remote_request(
			self::API . $path,
			array(
				'method'      => $method,
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'        => (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			)
		);
		if ( is_wp_error( $response ) ) {
			self::remember_error( 'Sin conexión con Google Wallet (' . $response->get_error_code() . ').' );
			return $failed;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			delete_transient( self::token_key( $config ) ); // Stale or revoked: the next call fetches a new one.
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		// "Not there yet" on an update and "already there" on a create are the
		// expected steps of an upsert, not failures.
		$expected = ( 404 === $status && 'POST' !== $method ) || ( 409 === $status && 'POST' === $method );

		if ( $status >= 400 && ! $expected ) {
			// The line names the resource kind (loyaltyClass / loyaltyObject)
			// and carries Google's own message — never a token or a key.
			$error = is_array( $decoded['error'] ?? null ) ? $decoded['error'] : array();
			$kind  = strtok( ltrim( $path, '/' ), '/' );
			self::remember_error( sprintf( '%s %s → %d %s', $method, false === $kind ? $path : $kind, $status, (string) ( $error['message'] ?? '' ) ) );
		}

		return array(
			'status' => $status,
			'body'   => $decoded,
		);
	}

	/**
	 * OAuth access token for the service account (JWT-bearer grant), cached
	 * for most of its hour. '' when Google refuses or cannot be reached.
	 *
	 * @param GoogleConfig $config API config.
	 */
	private function access_token( array $config ): string {
		$cached = get_transient( self::token_key( $config ) );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$now       = time();
		$assertion = self::sign_jwt(
			array(
				'iss'   => $config['client_email'],
				'scope' => self::SCOPE,
				'aud'   => self::TOKEN_URL,
				'iat'   => $now,
				'exp'   => $now + self::HOUR,
			),
			$config['private_key']
		);
		if ( '' === $assertion ) {
			self::remember_error( 'La llave de la cuenta de servicio no pudo firmar.' );
			return '';
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'body'        => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			self::remember_error( 'Sin conexión con Google (' . $response->get_error_code() . ').' );
			return '';
		}

		$data  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data  = is_array( $data ) ? $data : array();
		$token = is_string( $data['access_token'] ?? null ) ? $data['access_token'] : '';
		if ( '' === $token ) {
			self::remember_error( sprintf( 'Google rechazó la cuenta de servicio (%d): %s', (int) wp_remote_retrieve_response_code( $response ), (string) ( $data['error_description'] ?? $data['error'] ?? '' ) ) );
			return '';
		}

		$ttl = (int) ( $data['expires_in'] ?? self::HOUR );
		set_transient( self::token_key( $config ), $token, max( 60, $ttl - 300 ) );

		return $token;
	}

	/**
	 * Transient name for the cached access token — per service account, so
	 * swapping the key never reuses the old account's token.
	 *
	 * @param GoogleConfig $config API config.
	 */
	private static function token_key( array $config ): string {
		return 'haramara_gwallet_token_' . substr( md5( $config['client_email'] ), 0, 12 );
	}

	/**
	 * Compact RS256 JWT. '' when the key cannot be parsed or cannot sign.
	 *
	 * @param array<string,mixed> $claims      JWT claims.
	 * @param string              $private_key PEM private key of the service account.
	 */
	private static function sign_jwt( array $claims, string $private_key ): string {
		$header = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		$input  = self::b64url( (string) wp_json_encode( $header ) ) . '.' . self::b64url( (string) wp_json_encode( $claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

		$key = openssl_pkey_get_private( $private_key );
		if ( false === $key ) {
			return '';
		}

		$signature = '';
		if ( ! openssl_sign( $input, $signature, $key, OPENSSL_ALGO_SHA256 ) || ! is_string( $signature ) || '' === $signature ) {
			return '';
		}

		return $input . '.' . self::b64url( $signature );
	}

	/**
	 * Unpadded base64url.
	 *
	 * @param string $bytes Raw bytes.
	 */
	private static function b64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT segments are base64url by specification.
	}

	// ---------------------------------------------------------------------
	// Support.
	// ---------------------------------------------------------------------

	/**
	 * Uniform 502 for a call Google did not accept. The detail is kept for the
	 * admin screen (see remember_error()), never sent to the guest.
	 *
	 * @param ApiResult $response Result of request().
	 */
	private static function api_error( array $response ): \WP_Error {
		if ( 404 === $response['status'] || 409 === $response['status'] ) {
			// An upsert that ended on one of its own stepping stones: request()
			// did not record it, and it is worth knowing about.
			self::remember_error( sprintf( 'Respuesta inesperada de Google Wallet (%d).', $response['status'] ) );
		}

		return new \WP_Error(
			'haramara_google_wallet_api_failed',
			0 === $response['status']
				? __( 'No se pudo conectar con Google Wallet. Inténtalo de nuevo.', 'haramara-core' )
				: __( 'Google Wallet no aceptó la tarjeta. Inténtalo de nuevo más tarde.', 'haramara-core' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * The booted Members service (or a fresh one — Members is stateless).
	 */
	private function members(): Members {
		return Plugin::instance()->get( Members::class ) ?? new Members();
	}

	/**
	 * Keep the latest failure where the team can see it (wp-admin → Lealtad →
	 * Estado), and in the debug log. Never holds tokens, keys or card tokens.
	 *
	 * @param string $message What went wrong.
	 */
	private static function remember_error( string $message ): void {
		$message = mb_substr( trim( $message ), 0, 300 );

		update_option(
			self::ERROR_OPTION,
			array(
				'time'    => time(),
				'message' => $message,
			),
			false
		);

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[haramara-core] Google Wallet: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostics.
		}
	}

	/**
	 * A card synced: whatever failed before is no longer the news.
	 */
	private static function forget_error(): void {
		if ( false !== get_option( self::ERROR_OPTION ) ) {
			delete_option( self::ERROR_OPTION );
		}
	}
}
