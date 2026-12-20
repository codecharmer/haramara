<?php
/**
 * Avisos from the counter — the staff routes the POS sends notices through.
 *
 *   GET  haramara/v1/pos/loyalty/notices   who a notice would reach, and the last ones sent
 *   POST haramara/v1/pos/loyalty/notice    send one: to every pass, or to the scanned card
 *
 * Storage and delivery are Notices'; this file only decides who may ask.
 *
 * The account the tablet signs in with holds the same capability the wp-admin
 * screen asks for. But the tablet is shared, and a notice lands on guests'
 * lock screens under the house's name, so where the café uses NIPs the person
 * sending must be a supervisor: signed in as one, or approved by one through
 * the step-up the POS already uses for voids (bound to the `notice` action).
 * A café with no NIPs yet has no person to ask — there the account's
 * capability is the whole check, exactly as it is in wp-admin.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Plugin;
use Haramara\Core\Rest\Idempotency;
use Haramara\Core\Setup\Activator;
use Haramara\Core\Staff\Operators;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Staff REST surface for notices.
 *
 * @phpstan-import-type Entry from Notices
 * @phpstan-type Row array{id:int,text:string,text_en:string,time:int,card:string,sent:int,failed:int,total:int,done:bool,by:string}
 */
final class NoticeRoutes implements Bootable {

	private const NS = 'haramara/v1';

	/** The action a supervisor's step-up is bound to (Staff\Operators::authorize). */
	public const AUTH_ACTION = 'notice';

	/** How many past notices the counter is shown. */
	private const ROWS = 6;

	/**
	 * Hook the routes.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register both routes.
	 */
	public function register_routes(): void {
		$card_arg = array(
			'type'              => 'string',
			'default'           => '',
			'description'       => __( 'Token o enlace de UNA tarjeta; vacío = todos los pases.', 'haramara-core' ),
			'sanitize_callback' => static fn( $value ): string => Members::normalize_token( (string) $value ),
		);

		register_rest_route(
			self::NS,
			'/pos/loyalty/notices',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'token' => $card_arg ),
			)
		);

		register_rest_route(
			self::NS,
			'/pos/loyalty/notice',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'text'            => array(
						'required'          => true,
						'type'              => 'string',
						'description'       => __( 'El aviso, en español.', 'haramara-core' ),
						'sanitize_callback' => static fn( $value ): string => sanitize_textarea_field( (string) $value ),
					),
					'text_en'         => array(
						'type'              => 'string',
						'default'           => '',
						'description'       => __( 'El mismo aviso en inglés (opcional).', 'haramara-core' ),
						'sanitize_callback' => static fn( $value ): string => sanitize_textarea_field( (string) $value ),
					),
					'token'           => $card_arg,
					'authorization'   => array(
						'type'              => 'string',
						'default'           => '',
						'description'       => __( 'Autorización de un supervisor, cuando hace falta.', 'haramara-core' ),
						'sanitize_callback' => static fn( $value ): string => sanitize_text_field( (string) $value ),
					),
					'idempotency_key' => Idempotency::arg(),
				),
			)
		);
	}

	/**
	 * Staff-only gate, same capability the wp-admin Avisos panel asks for.
	 *
	 * @return true|\WP_Error
	 */
	public function permission() {
		if ( current_user_can( Activator::CAP ) ) {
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
	 * GET pos/loyalty/notices — what the counter needs before anyone types.
	 *
	 * @param \WP_REST_Request $request Incoming staff request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function overview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$card  = (string) $request['token'];
		$reach = Notices::reach( $card );
		if ( is_wp_error( $reach ) ) {
			return $reach;
		}

		// A delivery whose cron event was lost must not sit at "Enviando…".
		Notices::resume_stalled();

		$rows = array();
		foreach ( array_slice( Notices::history(), 0, self::ROWS ) as $entry ) {
			$rows[] = self::row( $entry );
		}

		$operator = self::operator_quietly( $request );

		$response = new \WP_REST_Response(
			array(
				'max_length'       => Notices::MAX_LENGTH,
				'reach'            => $reach,
				'needs_supervisor' => self::pins_in_use() && ! ( is_array( $operator ) && Operators::is_supervisor( $operator ) ),
				'notices'          => $rows,
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * POST pos/loyalty/notice — send one notice.
	 *
	 * Guarded like a sale: the request that timed out on the tablet may well
	 * have gone out, and a retry must answer with that send, not refuse it as
	 * a duplicate text.
	 *
	 * @param \WP_REST_Request $request Incoming staff request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send( \WP_REST_Request $request ) {
		return Idempotency::guard(
			$request,
			'pos/loyalty/notice',
			fn( $operator ) => $this->deliver( $request, is_array( $operator ) ? $operator : null )
		);
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * Check who is sending, then hand the notice to Notices.
	 *
	 * @param \WP_REST_Request         $request  Incoming staff request.
	 * @param array<string,mixed>|null $operator Resolved counter operator.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function deliver( \WP_REST_Request $request, ?array $operator ): \WP_REST_Response|\WP_Error {
		$by = self::sender( $operator, (string) $request['authorization'] );
		if ( is_wp_error( $by ) ) {
			return $by;
		}

		$notices = Plugin::instance()->get( Notices::class );
		if ( ! $notices instanceof Notices ) {
			$notices = new Notices();
		}

		// Recorded as the history shows it, so wp-admin can tell a notice sent
		// at the counter from one of its own.
		$from = '' === $by ? 'POS' : 'POS · ' . $by;

		$entry = $notices->send( (string) $request['text'], (string) $request['text_en'], (string) $request['token'], $from );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		$response = new \WP_REST_Response( self::row( $entry ), 200 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Whether the person at the counter may send, and the name the notice is
	 * recorded under.
	 *
	 * @param array<string,mixed>|null $operator      Resolved counter operator.
	 * @param string                   $authorization Supervisor step-up, when one was asked for.
	 * @return string|\WP_Error Name for the record ('' when the café has no NIPs yet).
	 */
	private static function sender( ?array $operator, string $authorization ): string|\WP_Error {
		$name = is_array( $operator ) ? (string) ( $operator['name'] ?? '' ) : '';

		if ( ! self::pins_in_use() ) {
			return $name;
		}

		if ( is_array( $operator ) && Operators::is_supervisor( $operator ) ) {
			return $name;
		}

		if ( '' === trim( $authorization ) ) {
			// The code the POS already answers with its supervisor sheet.
			return new \WP_Error(
				'haramara_authorization_required',
				__( 'Enviar un aviso necesita la autorización de un supervisor.', 'haramara-core' ),
				array( 'status' => 403 )
			);
		}

		$supervisor = Operators::check_authorization( $authorization, self::AUTH_ACTION );
		if ( is_wp_error( $supervisor ) ) {
			return $supervisor;
		}

		$approved_by = (string) $supervisor['name'];
		if ( '' === $name || $name === $approved_by ) {
			return $approved_by;
		}

		/* translators: 1: person who sent the notice, 2: supervisor who approved it. */
		return sprintf( __( '%1$s (autorizó %2$s)', 'haramara-core' ), $name, $approved_by );
	}

	/**
	 * Whether the café identifies people at the counter: at least one person
	 * can sign in with a NIP. Until then there is nobody to ask for.
	 */
	private static function pins_in_use(): bool {
		return array() !== Operators::roster();
	}

	/**
	 * The operator header, without failing the request: the overview is a
	 * read, and a stale session must not blank the screen.
	 *
	 * @param \WP_REST_Request $request Incoming staff request.
	 * @return array<string,mixed>|null
	 */
	private static function operator_quietly( \WP_REST_Request $request ): ?array {
		$token = trim( (string) $request->get_header( 'x-pos-operator' ) );
		if ( '' === $token ) {
			return null;
		}

		$operator = Operators::resolve_token( $token );

		return is_array( $operator ) ? $operator : null;
	}

	/**
	 * One sent notice as the counter sees it.
	 *
	 * @param Entry $entry History entry.
	 * @return Row
	 */
	private static function row( array $entry ): array {
		return array(
			'id'      => $entry['id'],
			'text'    => $entry['es'],
			'text_en' => $entry['en'],
			'time'    => $entry['time'],
			'card'    => $entry['card'],
			'sent'    => $entry['wallet'] + $entry['google'],
			'failed'  => $entry['wallet_failed'] + $entry['google_failed'],
			'total'   => $entry['wallet_total'] + $entry['google_total'],
			'done'    => $entry['done'],
			'by'      => $entry['by'],
		);
	}
}
