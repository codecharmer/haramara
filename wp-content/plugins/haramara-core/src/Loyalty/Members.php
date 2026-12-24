<?php
/**
 * Lealtad Haramara — members, stamps, and the QR card.
 *
 * A member is an anonymous, device-registered identity: no account, no phone,
 * no email. The card is a signed token; staff scan its QR at the bar and stamp
 * it. These surfaces carry the same card:
 *
 *  - The web card (`/lealtad`, see CardPage): the page a guest reaches from the
 *    QR poster at the bar. The browser registers with a random device id it
 *    keeps in localStorage; a long-lived first-party cookie carries the token
 *    too, so a browser that purges script storage (Safari ITP) keeps its card.
 *  - Apple Wallet (WalletPass / WalletWebService).
 *  - Google Wallet (GoogleWallet), once its credentials are configured.
 *  - The customer app's Lealtad tab.
 *
 * The web card's QR encodes the card URL (`…/lealtad/#card=<token>`), not the
 * bare token, so ANY phone camera can scan it: a team member lands on the card
 * page with the bar controls. Every endpoint accepts either form — the bare
 * token the app and the Wallet pass carry stays valid.
 *
 * The reward rule is an owner setting (Options::loyalty()). With goal 0 the
 * API only counts and no surface promises a reward (PRODUCT.md). With a goal,
 * a redeem spends that many stamps.
 *
 * Storage: a private CPT (`haramara_member`) with counters in meta. `stamps`
 * and `redeemed` are lifetime totals and never decrease on a redeem; `spent`
 * records the stamps consumed by redemptions, so the balance survives a later
 * change of the goal. The card token is `member_key.hmac` (wp_salt-keyed), so
 * forged QRs are rejected without a lookup. Every stamp / redeem / undo is
 * appended to the loyalty ledger with who applied it.
 *
 * Routes (namespace haramara/v1):
 *   POST /app/loyalty/register  {device}  → card
 *   GET  /app/loyalty/card      ?token=   → card
 *   GET  /app/loyalty/qr        ?token=   → image/svg+xml
 *   POST /pos/loyalty/stamp     {token}   → card   (staff cap)
 *   POST /pos/loyalty/redeem    {token}   → card   (staff cap)
 *   POST /pos/loyalty/undo      {token}   → card   (staff cap)
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Rest\Idempotency;
use Haramara\Core\Setup\Activator;
use Haramara\Core\Setup\Options;
use Haramara\Core\Staff\BarAccount;
use Haramara\Core\Staff\Operators;
use Haramara\Core\Support\Mutex;
use Haramara\Core\Support\QrCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loyalty members: storage, card tokens, and the REST surface.
 */
final class Members implements Bootable {

	private const NS = 'haramara/v1';

	/** Private storage post type. */
	public const POST_TYPE = 'haramara_member';

	/** Meta keys. */
	public const META_KEY      = '_haramara_member_key';
	public const META_DEVICE   = '_haramara_device_hash';
	public const META_STAMPS   = '_haramara_stamps';
	public const META_REDEEMED = '_haramara_redeemed';
	public const META_SPENT    = '_haramara_stamps_spent';

	/** Slug of the seeded card page (data/pages.php). Same slug under /en/. */
	public const PAGE_PATH = 'lealtad';

	/** First-party cookie that mirrors the card token for the web client. */
	public const COOKIE = 'hm_card';

	/**
	 * New cards one address may create per hour before answering 429. Sized
	 * for a full bar on the café's own Wi-Fi (one public address for everyone)
	 * while still stopping a script from filling the table.
	 */
	private const REGISTER_LIMIT = 60;

	/** Lifetime of the card cookie, in seconds (400 days — the browser cap). */
	private const COOKIE_TTL = 34560000;

	/** Window of the new-card allowance, in seconds (one hour). */
	private const REGISTER_WINDOW = 3600;

	/** Shape of a card token: `member_key.hmac_sha256`. */
	private const TOKEN_PATTERN = '/([a-z0-9]{8,64}\.[a-f0-9]{64})/';

	/** Bone plate / noche modules (DESIGN.md) — dark-on-light, as scanners expect. */
	private const QR_DARK  = '#0d0c0a';
	private const QR_LIGHT = '#efe8dc';

	/**
	 * Hook storage and routes.
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'register_storage' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Hidden CPT that holds one post per member.
	 */
	public function register_storage(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => array( 'title' ),
				'labels'              => array( 'name' => __( 'Miembros de lealtad', 'haramara-core' ) ),
			)
		);
	}

	/**
	 * REST surface: card (public, token-authenticated) + bar (staff capability).
	 */
	public function register_routes(): void {
		$token_arg = array(
			'required'          => true,
			'type'              => 'string',
			'description'       => __( 'Token firmado de la tarjeta de lealtad (o el enlace del QR que lo contiene).', 'haramara-core' ),
			'sanitize_callback' => static fn( $value ): string => self::normalize_token( (string) $value ),
		);

		register_rest_route(
			self::NS,
			'/app/loyalty/register',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'register_member' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'device' => array(
						'required'          => true,
						'type'              => 'string',
						'description'       => __( 'Identificador estable del dispositivo.', 'haramara-core' ),
						'sanitize_callback' => static fn( $value ): string => sanitize_text_field( (string) $value ),
						// An empty or trivial id would hand every such caller
						// the same card.
						'validate_callback' => static fn( $value ): bool => is_string( $value ) && strlen( $value ) >= 8 && strlen( $value ) <= 128,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/app/loyalty/card',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_card' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token'    => $token_arg,
					'remember' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Guardar esta tarjeta en la cookie del navegador (solo la tarjeta propia).', 'haramara-core' ),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/app/loyalty/qr',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_qr' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'token' => $token_arg ),
			)
		);

		foreach ( array( 'stamp', 'redeem', 'undo' ) as $action ) {
			register_rest_route(
				self::NS,
				'/pos/loyalty/' . $action,
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $action ),
					'permission_callback' => array( $this, 'pos_permission' ),
					'args'                => array(
						'token'           => $token_arg,
						'idempotency_key' => Idempotency::arg(),
					),
				)
			);
		}
	}

	/**
	 * Staff-only gate: the capability the POS order board uses, or the bar
	 * account's (wp-admin → Tarjetas y avisos).
	 *
	 * @return true|\WP_Error
	 */
	public function pos_permission() {
		if ( BarAccount::allowed() ) {
			return true;
		}
		return new \WP_Error(
			'haramara_pos_forbidden',
			__( 'Necesitas iniciar sesión con una cuenta del equipo.', 'haramara-core' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	// ---------------------------------------------------------------------
	// Handlers.
	// ---------------------------------------------------------------------

	/**
	 * Register (or re-fetch) the member for a device. Idempotent per device.
	 *
	 * @param \WP_REST_Request $request Incoming request with the device id.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function register_member( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$device_hash = hash_hmac( 'sha256', (string) $request['device'], wp_salt( 'auth' ) );

		$member_id = $this->find_member_by_meta( self::META_DEVICE, $device_hash );

		if ( 0 === $member_id ) {
			if ( $this->register_throttled() ) {
				return new \WP_Error(
					'haramara_loyalty_throttled',
					__( 'Demasiadas tarjetas nuevas desde esta conexión. Inténtalo de nuevo más tarde.', 'haramara-core' ),
					array( 'status' => 429 )
				);
			}

			$member_key = strtolower( wp_generate_password( 20, false, false ) );
			$member_id  = wp_insert_post(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => 'member-' . $member_key,
					'meta_input'  => array(
						self::META_KEY      => $member_key,
						self::META_DEVICE   => $device_hash,
						self::META_STAMPS   => 0,
						self::META_REDEEMED => 0,
						self::META_SPENT    => 0,
					),
				),
				true
			);
			if ( is_wp_error( $member_id ) ) {
				return new \WP_Error(
					'haramara_loyalty_create_failed',
					__( 'No se pudo crear la tarjeta.', 'haramara-core' ),
					array( 'status' => 500 )
				);
			}
		}

		$member_key = (string) get_post_meta( $member_id, self::META_KEY, true );

		// A registration is always the caller's own card.
		return $this->respond( $member_id, $member_key, true );
	}

	/**
	 * Current card state for a signed token.
	 *
	 * @param \WP_REST_Request $request Incoming request with the card token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_card( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$member_id = $this->resolve_token( (string) $request['token'] );
		if ( is_wp_error( $member_id ) ) {
			return $member_id;
		}
		$member_key = (string) get_post_meta( $member_id, self::META_KEY, true );

		// The cookie is only written when the client says this is the card it
		// keeps — a team member looking up a scanned card must not end up
		// carrying the guest's card in their own browser.
		return $this->respond( $member_id, $member_key, (bool) $request['remember'] );
	}

	/**
	 * The card's QR as an SVG image. Encodes the card URL so any camera can
	 * scan it; the token inside is what the bar endpoints validate.
	 *
	 * @param \WP_REST_Request $request Incoming request with the card token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_qr( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$member_id = $this->resolve_token( (string) $request['token'] );
		if ( is_wp_error( $member_id ) ) {
			return $member_id;
		}

		$svg = QrCode::svg( self::card_url( (string) $request['token'] ), self::QR_DARK, self::QR_LIGHT );
		if ( '' === $svg ) {
			return new \WP_Error(
				'haramara_loyalty_qr_failed',
				__( 'No se pudo generar el código QR.', 'haramara-core' ),
				array( 'status' => 500 )
			);
		}

		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', 'image/svg+xml; charset=utf-8' );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		// The REST server would JSON-encode the markup, so emit it ourselves.
		// Just-in-time filter with an identity guard: every other response —
		// including our own WP_Error paths — is untouched.
		add_filter(
			'rest_pre_serve_request',
			static function ( bool $served, \WP_HTTP_Response $result ) use ( $svg, $response ): bool {
				if ( $result !== $response ) {
					return $served;
				}
				echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built by QrCode from a validated token; no user markup.
				return true;
			},
			10,
			2
		);

		return $response;
	}

	/**
	 * Add one stamp (staff).
	 *
	 * @param \WP_REST_Request $request Incoming staff request with the card token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function stamp( \WP_REST_Request $request ) {
		return $this->guarded( $request, 'stamp' );
	}

	/**
	 * Record a redemption (staff). With a goal configured it spends that many
	 * stamps and refuses when the card has not earned them; with no goal it
	 * only tallies — the mechanics stay the café's call.
	 *
	 * @param \WP_REST_Request $request Incoming staff request with the card token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function redeem( \WP_REST_Request $request ) {
		return $this->guarded( $request, 'redeem' );
	}

	/**
	 * Take back one stamp (staff) — the correction for a mis-tap. Never eats
	 * into stamps already spent on a reward.
	 *
	 * @param \WP_REST_Request $request Incoming staff request with the card token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( \WP_REST_Request $request ) {
		return $this->guarded( $request, 'undo' );
	}

	// ---------------------------------------------------------------------
	// Seams for sibling services (Wallet pass, web service, admin).
	// ---------------------------------------------------------------------

	/**
	 * Card lookup without the REST envelope. Same validation and error
	 * semantics as the card route.
	 *
	 * @param string $token Signed card token (`key.hmac`) or the QR URL.
	 * @return array<string,int|string>|\WP_Error
	 */
	public function card_for_token( string $token ): array|\WP_Error {
		$member_id = $this->resolve_token( self::normalize_token( $token ) );
		if ( is_wp_error( $member_id ) ) {
			return $member_id;
		}
		$member_key = (string) get_post_meta( $member_id, self::META_KEY, true );

		return $this->card_payload( $member_id, $member_key );
	}

	/**
	 * Member post ID for a bare member key (no signature). The wallet web
	 * service authenticates serials with its own ApplePass token instead of
	 * the signed card token.
	 *
	 * @param string $member_key The member's public key.
	 */
	public function member_id_for_key( string $member_key ): int {
		return $this->find_member_by_meta( self::META_KEY, $member_key );
	}

	/**
	 * Card payload for a bare member key. The caller must have authenticated
	 * the key already — this does no signature check.
	 *
	 * @param string $member_key The member's public key.
	 * @return array<string,int|string>|\WP_Error
	 */
	public function card_for_member_key( string $member_key ): array|\WP_Error {
		$member_id = $this->member_id_for_key( $member_key );
		if ( 0 === $member_id ) {
			return new \WP_Error( 'haramara_loyalty_unknown', __( 'Tarjeta no encontrada.', 'haramara-core' ), array( 'status' => 404 ) );
		}
		return $this->card_payload( $member_id, $member_key );
	}

	/**
	 * How many cards exist.
	 */
	public static function count(): int {
		$counts = wp_count_posts( self::POST_TYPE );
		return (int) ( $counts->publish ?? 0 );
	}

	/**
	 * Canonical URL of the card page in a language. Built from the stored home
	 * URL rather than home_url() so it is the same whichever request (an /en/
	 * page, the REST API, wp-admin) asks for it.
	 *
	 * @param string $lang 'es' or 'en'.
	 */
	public static function page_url( string $lang = 'es' ): string {
		$base = untrailingslashit( (string) get_option( 'home' ) );
		return $base . ( 'en' === $lang ? '/en/' : '/' ) . self::PAGE_PATH . '/';
	}

	/**
	 * Public URL of a card — what the web card's QR encodes. The token rides
	 * in the fragment so it never reaches access logs or the page cache key.
	 *
	 * @param string $token Signed card token.
	 */
	public static function card_url( string $token ): string {
		return self::page_url() . '#card=' . $token;
	}

	/**
	 * Pull the signed token out of whatever a scanner produced: the bare
	 * `key.hmac`, or the card URL that carries it.
	 *
	 * @param string $raw Scanner / client input.
	 */
	public static function normalize_token( string $raw ): string {
		$raw = trim( rawurldecode( $raw ) );
		if ( 1 === preg_match( self::TOKEN_PATTERN, $raw, $m ) ) {
			return $m[1];
		}
		return sanitize_text_field( $raw );
	}

	/**
	 * A card's short code, the handle the team reads a card by ("AB12CD34").
	 * It is the start of the member key, not a token: nothing can be done to
	 * a card with it.
	 *
	 * @param string $member_key The member's public key.
	 */
	public static function short_code( string $member_key ): string {
		return strtoupper( substr( $member_key, 0, 8 ) );
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * Run a bar action through operator resolution and the replay guard.
	 *
	 * Guarded like a sale: a redeem is free product, and a double-tap or a
	 * retried request must not consume the card twice.
	 *
	 * @param \WP_REST_Request $request Incoming staff request.
	 * @param string           $action  stamp | redeem | undo.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function guarded( \WP_REST_Request $request, string $action ) {
		return Idempotency::guard(
			$request,
			'pos/loyalty',
			fn( $operator ) => $this->apply_action( $request, $action, $operator )
		);
	}

	/**
	 * Apply one action to one card, one writer at a time.
	 *
	 * The replay guard stops the SAME press from landing twice; it does not
	 * stop two different presses (two tablets, or a tablet and a phone) from
	 * interleaving. The redeem check is read-then-write, so it runs under a
	 * per-card mutex.
	 *
	 * @param \WP_REST_Request         $request  Incoming staff request.
	 * @param string                   $action   stamp | redeem | undo.
	 * @param array<string,mixed>|null $operator Resolved counter operator.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function apply_action( \WP_REST_Request $request, string $action, $operator ) {
		$member_id = $this->resolve_token( (string) $request['token'] );
		if ( is_wp_error( $member_id ) ) {
			return $member_id;
		}

		$lock = 'haramara_card_lock_' . $member_id;
		if ( ! Mutex::acquire( $lock, 30 ) ) {
			return new \WP_Error(
				'haramara_loyalty_busy',
				__( 'Esta tarjeta se está actualizando. Inténtalo de nuevo.', 'haramara-core' ),
				array( 'status' => 409 )
			);
		}

		try {
			$applied = $this->apply( $member_id, $action );
			if ( is_wp_error( $applied ) ) {
				return $applied;
			}
			$this->log_action( $member_id, $action, is_array( $operator ) ? $operator : null );
		} finally {
			Mutex::release( $lock );
		}

		$member_key = (string) get_post_meta( $member_id, self::META_KEY, true );

		/**
		 * Fires after a card counter changed.
		 *
		 * @param int    $member_id  Member post ID.
		 * @param string $member_key The member's public key.
		 * @param string $action     stamp | redeem | undo.
		 */
		do_action( 'haramara_loyalty_card_updated', $member_id, $member_key, $action );

		return $this->respond( $member_id, $member_key );
	}

	/**
	 * Mutate the counters for one action.
	 *
	 * @param int    $member_id Member post ID.
	 * @param string $action    stamp | redeem | undo.
	 * @return true|\WP_Error
	 */
	private function apply( int $member_id, string $action ) {
		$stamps = (int) get_post_meta( $member_id, self::META_STAMPS, true );
		$spent  = (int) get_post_meta( $member_id, self::META_SPENT, true );
		$goal   = Options::loyalty()['goal'];

		if ( 'stamp' === $action ) {
			update_post_meta( $member_id, self::META_STAMPS, $stamps + 1 );
			return true;
		}

		if ( 'undo' === $action ) {
			if ( $stamps - $spent < 1 ) {
				return new \WP_Error(
					'haramara_loyalty_nothing_to_undo',
					__( 'Esta tarjeta no tiene sellos que quitar.', 'haramara-core' ),
					array( 'status' => 409 )
				);
			}
			update_post_meta( $member_id, self::META_STAMPS, $stamps - 1 );
			return true;
		}

		// Redeem.
		if ( $goal > 0 ) {
			if ( $stamps - $spent < $goal ) {
				return new \WP_Error(
					'haramara_loyalty_not_enough',
					__( 'Esta tarjeta aún no junta los sellos para la recompensa.', 'haramara-core' ),
					array( 'status' => 409 )
				);
			}
			update_post_meta( $member_id, self::META_SPENT, $spent + $goal );
		}
		update_post_meta( $member_id, self::META_REDEEMED, (int) get_post_meta( $member_id, self::META_REDEEMED, true ) + 1 );
		return true;
	}

	/**
	 * Append the action to the ledger and note who served the card. Loyalty
	 * stays anonymous on the guest's side — this attributes the STAFF action:
	 * the POS operator when the tablet sent one, else the signed-in account.
	 *
	 * @param int                      $member_id Member post ID.
	 * @param string                   $action    stamp | redeem | undo.
	 * @param array<string,mixed>|null $operator  Resolved counter operator.
	 */
	private function log_action( int $member_id, string $action, ?array $operator ): void {
		global $wpdb;

		$user          = wp_get_current_user();
		$operator_key  = '';
		$operator_name = '';

		if ( null !== $operator ) {
			$shape         = Operators::public_shape( $operator );
			$operator_key  = $shape['key'];
			$operator_name = $shape['name'];
		}

		$served_by = '' !== $operator_name ? $operator_name : ( $user->exists() ? (string) $user->display_name : '' );
		if ( '' !== $served_by ) {
			update_post_meta( $member_id, '_haramara_last_staff', $served_by );
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom ledger table.
			self::log_table(),
			array(
				'created_at'    => ( new \DateTimeImmutable( 'now', Options::timezone() ) )->format( 'Y-m-d H:i:s' ),
				'member_id'     => $member_id,
				'action'        => $action,
				'user_id'       => (int) $user->ID,
				'operator_key'  => substr( $operator_key, 0, 32 ),
				'operator_name' => mb_substr( $operator_name, 0, 80 ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s' )
		);
	}

	/** Fully-qualified ledger table name. */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . Activator::LOYALTY_LOG_TABLE;
	}

	/**
	 * Card response with caching disabled. The card mutates at the bar and
	 * production sits behind a proxy that caches any GET without explicit
	 * cache headers — a stored copy would keep serving pre-stamp counters.
	 *
	 * @param int    $member_id  Member post ID.
	 * @param string $member_key The member's public key.
	 * @param bool   $set_cookie Mirror the token into the card cookie.
	 */
	private function respond( int $member_id, string $member_key, bool $set_cookie = false ): \WP_REST_Response {
		$payload = $this->card_payload( $member_id, $member_key );

		if ( $set_cookie && ! headers_sent() ) {
			// Server-set so it outlives the 7-day cap Safari puts on script
			// storage. Readable by the page script on purpose (not HttpOnly):
			// the token only identifies a card — it cannot stamp one.
			setcookie(
				self::COOKIE,
				(string) $payload['token'],
				array(
					'expires'  => time() + self::COOKIE_TTL,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => false,
					'samesite' => 'Lax',
				)
			);
		}

		$response = new \WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Validate `key.hmac` and return the member post ID.
	 *
	 * @param string $token Signed card token from the request.
	 * @return int|\WP_Error
	 */
	private function resolve_token( string $token ) {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! hash_equals( $this->sign( $parts[0] ), $parts[1] ) ) {
			return new \WP_Error( 'haramara_loyalty_bad_token', __( 'Tarjeta no válida.', 'haramara-core' ), array( 'status' => 403 ) );
		}

		$member_id = $this->find_member_by_meta( self::META_KEY, $parts[0] );
		if ( 0 === $member_id ) {
			return new \WP_Error( 'haramara_loyalty_unknown', __( 'Tarjeta no encontrada.', 'haramara-core' ), array( 'status' => 404 ) );
		}
		return $member_id;
	}

	/**
	 * HMAC signature for a member key (wp_salt-keyed).
	 *
	 * @param string $member_key The member's public key.
	 */
	private function sign( string $member_key ): string {
		return hash_hmac( 'sha256', $member_key, wp_salt( 'auth' ) );
	}

	/**
	 * The card shape every route answers with. `memberKey`, `token`, `stamps`
	 * and `redeemed` are the original contract (customer app, POS, Wallet
	 * pass); the rest is additive.
	 *
	 * @param int    $member_id  Member post ID.
	 * @param string $member_key The member's public key.
	 * @return array<string,int|string>
	 */
	private function card_payload( int $member_id, string $member_key ): array {
		$stamps  = (int) get_post_meta( $member_id, self::META_STAMPS, true );
		$spent   = (int) get_post_meta( $member_id, self::META_SPENT, true );
		$goal    = Options::loyalty()['goal'];
		$balance = max( 0, $stamps - $spent );
		$token   = $member_key . '.' . $this->sign( $member_key );

		return array(
			'memberKey' => $member_key,
			'token'     => $token,
			'stamps'    => $stamps,
			'redeemed'  => (int) get_post_meta( $member_id, self::META_REDEEMED, true ),
			// Stamps not yet spent on a reward, the goal they count toward
			// (0 = no rule announced) and the rewards ready to claim.
			'balance'   => $balance,
			'goal'      => $goal,
			'available' => $goal > 0 ? intdiv( $balance, $goal ) : 0,
			'url'       => self::card_url( $token ),
		);
	}

	/**
	 * Look up a member post by one of its meta values.
	 *
	 * @param string $meta_key Meta key to match.
	 * @param string $value    Meta value to match.
	 */
	private function find_member_by_meta( string $meta_key, string $value ): int {
		$found = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $value,    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return isset( $found[0] ) ? (int) $found[0] : 0;
	}

	/**
	 * Count this address against the hourly new-card allowance. The register
	 * route is public and creates a post per card; without a ceiling a script
	 * could fill the table. Returns true when the allowance is used up.
	 */
	private function register_throttled(): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

		// Only a public address identifies a visitor. Behind a reverse proxy
		// that does not pass the client address through, every request would
		// share one loopback/private IP and the ceiling would become
		// site-wide — locking real guests out on a busy morning. No usable
		// address, no throttle.
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$key   = 'hm_loy_reg_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::REGISTER_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, self::REGISTER_WINDOW );
		return false;
	}
}
