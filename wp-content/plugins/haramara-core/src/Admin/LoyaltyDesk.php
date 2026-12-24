<?php
/**
 * Tarjetas y avisos — the two things the loyalty program asks of a person
 * every day, on a screen of their own.
 *
 * Haramara → Tarjetas y avisos. Written for whoever is at the bar or in the
 * office, not for whoever set the program up:
 *
 *  - Tarjetas: find a guest's card (scan its QR with this device's camera, or
 *    paste its link) and see it as the guest does — its seals — beside the
 *    figures the bar needs, with one action: put a stamp on it. Scanning the
 *    guest's QR with a signed-in phone and the POS's Lealtad tab do the same;
 *    this is the path that works from any browser.
 *  - Avisos: write a notice, see it as a phone will show it, choose who gets
 *    it (everyone, or one card to try it first) and send it (Loyalty\Notices);
 *    then what was sent, told as outcomes, with the counters one tap away.
 *
 * The program itself — the counts, the reward rule, whether Wallet is live,
 * the flyer — stays on Haramara → Lealtad (Admin\Loyalty).
 *
 * The page works without its script: both sections show and the notice form
 * is a plain POST. The script (assets/js/admin-loyalty.js) adds the tabs, the
 * camera, the card, the preview and the question before a notice goes to
 * every phone.
 *
 * The screen is also what the bar leaves open on a tablet all day, under an
 * account that reaches nothing else (Staff\BarAccount). So it does not rely
 * on having been loaded recently: the script checks in with ajax_session(),
 * which hands it today's keys for the REST routes and the notice form and
 * counts the bar account's session again, and it can hold the screen awake.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Admin;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Loyalty\GoogleWallet;
use Haramara\Core\Loyalty\Members;
use Haramara\Core\Loyalty\Notices;
use Haramara\Core\Loyalty\WalletPass;
use Haramara\Core\Loyalty\WalletWebService;
use Haramara\Core\Plugin;
use Haramara\Core\Setup\Activator;
use Haramara\Core\Setup\Options;
use Haramara\Core\Staff\BarAccount;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screen for stamping cards and sending notices.
 *
 * @phpstan-import-type Entry from Notices
 */
final class LoyaltyDesk implements Bootable {

	public const SLUG = 'haramara-tarjetas';

	/** The two sections, as their tabs and URL fragments name them. */
	public const TAB_CARDS   = 'tarjetas';
	public const TAB_NOTICES = 'avisos';

	private const HANDLE = 'haramara-loyalty-desk';

	private const NOTICE_ACTION = 'haramara_loyalty_send_notice';

	/** admin-ajax action the open screen checks in with. */
	private const SESSION_ACTION = 'haramara_desk_session';

	/** How many past notices the screen lists. */
	private const NOTICE_ROWS = 8;

	/** Seconds a result message waits for the screen it was meant for. */
	private const FLASH_TTL = 120;

	/** Seals on a card's face while the house has announced no goal. */
	private const TRACK = 10;

	/**
	 * Hook the menu, the screen script, the notice form and the check-in.
	 */
	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::NOTICE_ACTION, array( $this, 'handle_send_notice' ) );
		add_action( 'wp_ajax_' . self::SESSION_ACTION, array( $this, 'ajax_session' ) );
		add_action( 'wp_ajax_nopriv_' . self::SESSION_ACTION, array( $this, 'ajax_session' ) );
	}

	/**
	 * Haramara → Tarjetas y avisos, right under Resumen: it is opened daily.
	 *
	 * A bar account cannot open the Haramara menu, and WordPress drops a
	 * submenu whose parent the account cannot open, so for that account the
	 * screen is a menu of its own. Same slug either way: one address.
	 */
	public function register_menu(): void {
		$title = __( 'Tarjetas y avisos', 'haramara-core' );

		if ( current_user_can( Activator::CAP ) ) {
			add_submenu_page( Dashboard::SLUG, $title, $title, Activator::CAP, self::SLUG, array( $this, 'render' ), 1 );
			return;
		}

		add_menu_page( $title, $title, BarAccount::CAP, self::SLUG, array( $this, 'render' ), 'dashicons-tickets-alt', 3 );
	}

	/**
	 * Address of the screen, on one of its sections.
	 *
	 * @param string $tab TAB_CARDS or TAB_NOTICES.
	 */
	public static function url( string $tab = self::TAB_CARDS ): string {
		return admin_url( 'admin.php?page=' . self::SLUG ) . '#' . $tab;
	}

	/**
	 * Screen script (the shared admin stylesheet is loaded by Support\Assets).
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}

		$url   = defined( 'HARAMARA_CORE_URL' ) ? HARAMARA_CORE_URL : plugin_dir_url( dirname( __DIR__, 2 ) . '/haramara-core.php' );
		$ver   = defined( 'HARAMARA_CORE_VERSION' ) ? HARAMARA_CORE_VERSION : '1.10.0';
		$rules = Options::loyalty();

		wp_enqueue_script( self::HANDLE, $url . 'assets/js/admin-loyalty.js', array(), $ver, true );
		wp_localize_script(
			self::HANDLE,
			'haramaraLoyalty',
			array(
				'rest'    => esc_url_raw( rest_url( 'haramara/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'seal'    => self::seal_url(),
				'goal'    => $rules['goal'],
				'reward'  => $rules['reward_es'],
				'reach'   => self::reach(),
				// Where the open screen checks in, and where it sends someone
				// whose session ended.
				'session' => array(
					'url'    => admin_url( 'admin-ajax.php' ),
					'action' => self::SESSION_ACTION,
					'login'  => wp_login_url( self::url() ),
				),
				// The bar's tablet holds its screen awake unless told not to.
				'awake'   => BarAccount::is_bar_account(),
				// Read only by browsers that cannot read a QR themselves.
				'reader'  => array(
					'detector' => $url . 'assets/js/qr-reader/barcode-detector.js?ver=' . rawurlencode( $ver ),
					'wasm'     => $url . 'assets/js/qr-reader/zxing_reader.wasm?ver=' . rawurlencode( $ver ),
				),
				'strings' => array(
					// Finding a card.
					'cameraOpening'  => __( 'Abriendo la cámara…', 'haramara-core' ),
					'cameraDenied'   => __( 'El navegador no dio permiso para usar la cámara. Permítela en la barra de direcciones y vuelve a tocar «Escanear tarjeta», o pega el enlace de la tarjeta.', 'haramara-core' ),
					'cameraMissing'  => __( 'No encontramos una cámara en este equipo. Pega el enlace de la tarjeta.', 'haramara-core' ),
					'cameraFailed'   => __( 'No se pudo preparar el lector de QR. Pega el enlace de la tarjeta.', 'haramara-core' ),
					'notACard'       => __( 'Ese código no es una tarjeta de Haramara.', 'haramara-core' ),
					'notFound'       => __( 'No encontramos esa tarjeta. Vuelve a escanearla.', 'haramara-core' ),
					'offline'        => __( 'No se pudo leer la tarjeta. Revisa la conexión e inténtalo de nuevo.', 'haramara-core' ),
					'reading'        => __( 'Leyendo la tarjeta…', 'haramara-core' ),
					'pickHint'       => __( 'Busca la tarjeta a la que quieres enviar el aviso.', 'haramara-core' ),
					// The card.
					/* translators: %s: short handle of the card. */
					'cardName'       => __( 'Tarjeta %s', 'haramara-core' ),
					/* translators: 1: seals lit on the card's face, 2: seals on the face. */
					'sealsLabel'     => __( '%1$s de %2$s sellos', 'haramara-core' ),
					/* translators: %s: seals on the card's face. Follows the number lit: "4 de 10 sellos". */
					'ofSeals'        => __( 'de %s sellos', 'haramara-core' ),
					/* translators: %s: stamps needed for a reward. */
					'rewardWith'     => __( 'Con %s sellos:', 'haramara-core' ),
					'factStamps'     => __( 'Sellos en total', 'haramara-core' ),
					'factReady'      => __( 'Recompensas listas', 'haramara-core' ),
					'factRedeemed'   => __( 'Recompensas canjeadas', 'haramara-core' ),
					'factWallet'     => __( 'En Wallet', 'haramara-core' ),
					'walletChecking' => __( 'Consultando…', 'haramara-core' ),
					'walletNo'       => __( 'No', 'haramara-core' ),
					'walletOne'      => __( 'Sí, en 1 teléfono', 'haramara-core' ),
					/* translators: %s: phones that hold this card's pass. */
					'walletMany'     => __( 'Sí, en %s teléfonos', 'haramara-core' ),
					'stamp'          => __( 'Poner sello', 'haramara-core' ),
					'redeem'         => __( 'Canjear recompensa', 'haramara-core' ),
					'undo'           => __( 'Quitar un sello', 'haramara-core' ),
					'noticeTo'       => __( 'Enviarle un aviso', 'haramara-core' ),
					'another'        => __( 'Buscar otra tarjeta', 'haramara-core' ),
					'stamped'        => __( 'Sello registrado.', 'haramara-core' ),
					'redeemedDone'   => __( 'Recompensa canjeada.', 'haramara-core' ),
					'undone'         => __( 'Se quitó un sello.', 'haramara-core' ),
					'confirmRedeem'  => __( '¿Canjear una recompensa de esta tarjeta?', 'haramara-core' ),
					'confirmYes'     => __( 'Sí, canjear', 'haramara-core' ),
					'confirmNo'      => __( 'No, volver', 'haramara-core' ),
					'working'        => __( 'Un momento…', 'haramara-core' ),
					'error'          => __( 'No se pudo completar. Inténtalo de nuevo.', 'haramara-core' ),
					'expired'        => __( 'Esta página lleva mucho tiempo abierta. Recárgala para seguir.', 'haramara-core' ),
					'reload'         => __( 'Recargar la página', 'haramara-core' ),
					'signedOut'      => __( 'Se cerró la sesión en este dispositivo. Entra otra vez para seguir.', 'haramara-core' ),
					'signIn'         => __( 'Entrar otra vez', 'haramara-core' ),
					'noticeOffline'  => __( 'No hay conexión. Revisa el wifi y vuelve a enviarlo: tu texto sigue aquí.', 'haramara-core' ),
					'awakeRefused'   => __( 'Este dispositivo no lo permitió. Si la pantalla se apaga sola, alarga su tiempo de espera en los ajustes del dispositivo.', 'haramara-core' ),
					// The notice.
					'previewEmpty'   => __( 'Tu aviso aparecerá aquí.', 'haramara-core' ),
					'send'           => __( 'Enviar aviso', 'haramara-core' ),
					'sendToOne'      => __( 'Enviar a 1 teléfono', 'haramara-core' ),
					/* translators: %s: phones the notice will reach. */
					'sendToAll'      => __( 'Enviar a %s teléfonos', 'haramara-core' ),
					'sendToCard'     => __( 'Enviar a esta tarjeta', 'haramara-core' ),
					'sending'        => __( 'Enviando…', 'haramara-core' ),
					'confirmOne'     => __( 'Vas a enviar este aviso a 1 teléfono.', 'haramara-core' ),
					/* translators: %s: phones the notice will reach. */
					'confirmAll'     => __( 'Vas a enviar este aviso a %s teléfonos.', 'haramara-core' ),
					'confirmSendOne' => __( 'Sí, enviar a 1 teléfono', 'haramara-core' ),
					/* translators: %s: phones the notice will reach. */
					'confirmSendAll' => __( 'Sí, enviar a %s teléfonos', 'haramara-core' ),
					'nobody'         => __( 'Todavía nadie tiene la tarjeta en Wallet: no hay teléfonos a los que avisar.', 'haramara-core' ),
					'pickCard'       => __( 'Elige la tarjeta a la que se lo envías.', 'haramara-core' ),
					'cardNoWallet'   => __( 'Esa tarjeta no está en Wallet: no hay teléfono al que avisar.', 'haramara-core' ),
					'cardGone'       => __( 'No encontramos esa tarjeta. Elige otra.', 'haramara-core' ),
					'cardOnePhone'   => __( 'en 1 teléfono', 'haramara-core' ),
					/* translators: %s: phones that hold this card's pass. */
					'cardPhones'     => __( 'en %s teléfonos', 'haramara-core' ),
					'cardLast'       => __( 'la última que usaste', 'haramara-core' ),
					// What was sent (kept in step with self::outcome()).
					/* translators: 1: phones reached so far, 2: phones to reach. */
					'outcomeSending' => __( 'Enviando… %1$s de %2$s', 'haramara-core' ),
					'outcomeFailed'  => __( 'No se pudo enviar', 'haramara-core' ),
					'outcomeOne'     => __( 'Enviado a 1 teléfono', 'haramara-core' ),
					/* translators: %s: phones reached. */
					'outcomeAll'     => __( 'Enviado a los %s teléfonos', 'haramara-core' ),
					/* translators: 1: phones reached, 2: phones to reach. */
					'outcomePartial' => __( 'Enviado a %1$s de %2$s teléfonos', 'haramara-core' ),
				),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Screen.
	// ---------------------------------------------------------------------

	/**
	 * Render the screen.
	 */
	public function render(): void {
		if ( ! BarAccount::allowed() ) {
			wp_die( esc_html__( 'No tienes permiso para ver esta página.', 'haramara-core' ) );
		}

		// A delivery whose cron event was lost goes back on the queue here.
		Notices::resume_stalled();
		?>
		<div class="wrap haramara-wrap haramara-desk" data-hm-desk>
			<h1 class="haramara-title">
				<span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span>
				<?php esc_html_e( 'Tarjetas y avisos', 'haramara-core' ); ?>
			</h1>
			<p class="haramara-subtitle"><?php esc_html_e( 'Pon un sello en la tarjeta de un cliente, o envía un aviso a los teléfonos que la tienen.', 'haramara-core' ); ?></p>

			<div class="notice notice-warning inline haramara-desk__session" data-hm-session role="alert" hidden>
				<p>
					<strong><?php esc_html_e( 'Se cerró la sesión en este dispositivo.', 'haramara-core' ); ?></strong>
					<?php esc_html_e( 'Entra otra vez para seguir sellando tarjetas y enviando avisos.', 'haramara-core' ); ?>
				</p>
				<p><a class="button button-primary" href="<?php echo esc_url( wp_login_url( self::url() ) ); ?>"><?php esc_html_e( 'Entrar otra vez', 'haramara-core' ); ?></a></p>
			</div>

			<nav class="nav-tab-wrapper haramara-desk__tabs" aria-label="<?php esc_attr_e( 'Secciones', 'haramara-core' ); ?>" data-hm-tabs>
				<a class="nav-tab" id="hm-tab-tarjetas" href="#<?php echo esc_attr( self::TAB_CARDS ); ?>" data-hm-tab="<?php echo esc_attr( self::TAB_CARDS ); ?>"><?php esc_html_e( 'Tarjetas', 'haramara-core' ); ?></a>
				<a class="nav-tab" id="hm-tab-avisos" href="#<?php echo esc_attr( self::TAB_NOTICES ); ?>" data-hm-tab="<?php echo esc_attr( self::TAB_NOTICES ); ?>"><?php esc_html_e( 'Avisos', 'haramara-core' ); ?></a>
			</nav>

			<?php
			$this->cards_pane();
			$this->notices_pane();
			$this->device_strip();
			?>
		</div>
		<?php
	}

	/**
	 * What holds for this device rather than for a card or a notice: the
	 * screen kept awake (offered by the script where the browser can do it),
	 * and, for a bar account, that it stays signed in.
	 */
	private function device_strip(): void {
		$bar = BarAccount::is_bar_account();
		?>
		<footer class="haramara-desk__device" data-hm-device<?php echo $bar ? '' : ' hidden'; ?>>
			<p class="haramara-desk__awake" data-hm-awake-row hidden>
				<label for="hm-awake">
					<input type="checkbox" id="hm-awake" data-hm-awake>
					<?php esc_html_e( 'Mantener la pantalla encendida mientras esta página esté abierta', 'haramara-core' ); ?>
				</label>
				<span class="haramara-desk__awake-note" data-hm-awake-note role="status" aria-live="polite"></span>
			</p>
			<?php if ( $bar ) : ?>
			<p class="haramara-desk__stays">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<?php esc_html_e( 'Esta cuenta se queda con la sesión iniciada en este dispositivo: no hace falta volver a entrar cada día.', 'haramara-core' ); ?>
			</p>
			<?php endif; ?>
		</footer>
		<?php
	}

	// ---------------------------------------------------------------------
	// Tarjetas.
	// ---------------------------------------------------------------------

	/**
	 * The Tarjetas section: how to find a card, and where it shows.
	 */
	private function cards_pane(): void {
		$seal = self::seal_url();
		?>
		<section class="haramara-desk__pane" id="<?php echo esc_attr( self::TAB_CARDS ); ?>" data-hm-pane="<?php echo esc_attr( self::TAB_CARDS ); ?>">
			<h2 class="haramara-desk__heading"><?php esc_html_e( 'Sellar una tarjeta', 'haramara-core' ); ?></h2>

			<div class="haramara-desk__cols">
				<div class="haramara-panel haramara-desk__find">
					<p class="haramara-desk__lead"><?php esc_html_e( 'Pídele al cliente que abra su tarjeta y te muestre el QR.', 'haramara-core' ); ?></p>

					<p class="haramara-desk__scan-row">
						<button type="button" class="button button-primary button-hero haramara-desk__scan" data-hm-scan hidden>
							<span class="dashicons dashicons-camera" aria-hidden="true"></span>
							<?php esc_html_e( 'Escanear tarjeta', 'haramara-core' ); ?>
						</button>
					</p>

					<div class="haramara-desk__camera" data-hm-camera hidden>
						<div class="haramara-desk__viewfinder">
							<video data-hm-video playsinline muted></video>
							<span class="haramara-desk__reticle" aria-hidden="true"></span>
						</div>
						<p class="haramara-desk__camera-hint"><?php esc_html_e( 'Apunta al QR de la tarjeta', 'haramara-core' ); ?></p>
						<button type="button" class="button" data-hm-scan-stop><?php esc_html_e( 'Cancelar', 'haramara-core' ); ?></button>
					</div>

					<form class="haramara-desk__paste" data-hm-lookup>
						<label for="hm-card-code" data-hm-paste-label data-with-camera="<?php esc_attr_e( '¿Sin cámara? Pega aquí el enlace de la tarjeta', 'haramara-core' ); ?>"><?php esc_html_e( 'Pega aquí el enlace de la tarjeta', 'haramara-core' ); ?></label>
						<div class="haramara-desk__paste-row">
							<input type="text" id="hm-card-code" class="regular-text" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="hm-card-code-help">
							<button type="submit" class="button"><?php esc_html_e( 'Buscar', 'haramara-core' ); ?></button>
						</div>
						<p class="description" id="hm-card-code-help"><?php esc_html_e( 'El cliente lo copia desde su tarjeta, con «Guardar el enlace de mi tarjeta».', 'haramara-core' ); ?></p>
					</form>

					<p class="haramara-desk__message" data-hm-find-message role="status" aria-live="polite"></p>

					<noscript><p class="haramara-desk__message is-error"><?php esc_html_e( 'Esta pantalla necesita JavaScript para buscar y sellar tarjetas.', 'haramara-core' ); ?></p></noscript>

					<p class="haramara-desk__tip">
						<span class="dashicons dashicons-smartphone" aria-hidden="true"></span>
						<?php esc_html_e( 'Desde tu teléfono es todavía más rápido: con tu sesión iniciada, apunta la cámara al QR del cliente y su tarjeta se abre lista para sellar.', 'haramara-core' ); ?>
					</p>
				</div>

				<div class="haramara-panel haramara-desk__stage" data-hm-stage>
					<div class="haramara-desk__plate is-idle">
						<?php if ( '' !== $seal ) : ?>
						<ol class="haramara-desk__seals" aria-hidden="true">
							<?php for ( $n = 0; $n < self::TRACK; $n++ ) : ?>
							<li><img src="<?php echo esc_url( $seal ); ?>" alt="" width="96" height="96" loading="lazy"></li>
							<?php endfor; ?>
						</ol>
						<?php endif; ?>
						<p class="haramara-desk__plate-note"><?php esc_html_e( 'Aquí aparece la tarjeta del cliente, con sus sellos.', 'haramara-core' ); ?></p>
					</div>
				</div>
			</div>
		</section>
		<?php
	}

	// ---------------------------------------------------------------------
	// Avisos.
	// ---------------------------------------------------------------------

	/**
	 * The Avisos section: who a notice reaches, the form with its preview,
	 * and what was sent.
	 */
	private function notices_pane(): void {
		$wallet_on = WalletPass::configured();
		$google_on = GoogleWallet::configured();
		$devices   = $wallet_on ? WalletWebService::device_count() : 0;
		$passes    = $wallet_on ? WalletWebService::pass_count() : 0;
		$gpasses   = $google_on ? GoogleWallet::object_count() : 0;
		$cards     = Members::count();
		$reachable = $devices + $gpasses;
		$web_only  = max( 0, $cards - $passes - $gpasses );
		$max       = Notices::MAX_LENGTH;
		$seal      = self::seal_url();
		// The result of the notice just sent, shown where the screen lands.
		$flash = get_transient( self::flash_key() );
		if ( is_array( $flash ) ) {
			delete_transient( self::flash_key() );
		}
		?>
		<section class="haramara-desk__pane" id="<?php echo esc_attr( self::TAB_NOTICES ); ?>" data-hm-pane="<?php echo esc_attr( self::TAB_NOTICES ); ?>"<?php echo is_array( $flash ) ? ' data-hm-flash' : ''; ?>>
			<h2 class="haramara-desk__heading"><?php esc_html_e( 'Enviar un aviso', 'haramara-core' ); ?></h2>

			<?php if ( is_array( $flash ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === ( $flash['type'] ?? '' ) ? 'error' : 'success' ); ?> inline haramara-desk__flash" role="status"><p><?php echo esc_html( (string) ( $flash['message'] ?? '' ) ); ?></p></div>
			<?php endif; ?>

			<p class="haramara-desk__lead haramara-desk__lead--wide">
				<?php
				if ( ! $wallet_on && ! $google_on ) {
					esc_html_e( 'Un aviso llega a la tarjeta que el cliente guarda en Wallet, y Wallet todavía no está activado en este sitio. Pídele a quien administra el sitio que lo active.', 'haramara-core' );
				} elseif ( 0 === $reachable ) {
					esc_html_e( 'Un aviso aparece en la pantalla de bloqueo de quien guardó su tarjeta en Wallet. Todavía nadie la ha guardado: invita a tus clientes a tocar «Agregar a Apple Wallet» en su tarjeta.', 'haramara-core' );
				} else {
					echo esc_html(
						sprintf(
							/* translators: %d: phones that hold the pass. */
							_n(
								'Tu aviso aparece en la pantalla de bloqueo de quien guardó su tarjeta en Wallet: hoy, %d teléfono.',
								'Tu aviso aparece en la pantalla de bloqueo de quien guardó su tarjeta en Wallet: hoy, %d teléfonos.',
								$reachable,
								'haramara-core'
							),
							$reachable
						)
					);
				}
				if ( $reachable > 0 && $web_only > 0 ) {
					echo ' ';
					echo esc_html(
						sprintf(
							/* translators: 1: cards that are not in a wallet, 2: cards created. */
							_n(
								'%1$d de tus %2$d tarjetas no está en Wallet y no lo recibe.',
								'%1$d de tus %2$d tarjetas no están en Wallet y no lo reciben.',
								$web_only,
								'haramara-core'
							),
							$web_only,
							$cards
						)
					);
				}
				?>
			</p>

			<div class="haramara-desk__cols haramara-desk__cols--notice">
				<form class="haramara-panel haramara-desk__compose" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-hm-notice-form>
					<input type="hidden" name="action" value="<?php echo esc_attr( self::NOTICE_ACTION ); ?>">
					<?php wp_nonce_field( self::NOTICE_ACTION ); ?>

					<div class="haramara-desk__field">
						<label for="hm-notice-es"><?php esc_html_e( '¿Qué quieres decirles?', 'haramara-core' ); ?></label>
						<textarea id="hm-notice-es" name="notice_es" rows="3" maxlength="<?php echo esc_attr( (string) $max ); ?>" required aria-describedby="hm-notice-es-help" data-hm-count data-hm-preview-source></textarea>
						<p class="description" id="hm-notice-es-help">
							<span class="haramara-desk__count">
								<?php
								printf(
									/* translators: 1: characters typed, 2: characters allowed. */
									esc_html__( '%1$s de %2$s', 'haramara-core' ),
									'<span data-hm-count-for="hm-notice-es">0</span>',
									esc_html( (string) $max )
								);
								?>
							</span>
							<?php esc_html_e( 'Corto y concreto: es lo que se lee en la pantalla de bloqueo.', 'haramara-core' ); ?>
						</p>
					</div>

					<?php if ( $google_on ) : ?>
					<details class="haramara-desk__english">
						<summary><?php esc_html_e( 'Agregar versión en inglés', 'haramara-core' ); ?></summary>
						<div class="haramara-desk__field">
							<label for="hm-notice-en"><?php esc_html_e( 'El aviso en inglés (opcional)', 'haramara-core' ); ?></label>
							<textarea id="hm-notice-en" name="notice_en" rows="2" maxlength="<?php echo esc_attr( (string) $max ); ?>" aria-describedby="hm-notice-en-help" data-hm-count></textarea>
							<p class="description" id="hm-notice-en-help">
								<span class="haramara-desk__count">
									<?php
									printf(
										/* translators: 1: characters typed, 2: characters allowed. */
										esc_html__( '%1$s de %2$s', 'haramara-core' ),
										'<span data-hm-count-for="hm-notice-en">0</span>',
										esc_html( (string) $max )
									);
									?>
								</span>
								<?php esc_html_e( 'Lo leen los teléfonos en inglés con la tarjeta en Google Wallet. En Apple Wallet siempre se ve el texto en español.', 'haramara-core' ); ?>
							</p>
						</div>
					</details>
					<?php endif; ?>

					<fieldset class="haramara-desk__field haramara-desk__to">
						<legend><?php esc_html_e( '¿A quién se lo envías?', 'haramara-core' ); ?></legend>

						<label class="haramara-desk__choice">
							<input type="radio" name="notice_to" value="all" checked>
							<span>
								<strong><?php esc_html_e( 'A todos', 'haramara-core' ); ?></strong>
								<span class="haramara-desk__choice-note">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %d: phones that hold the pass. */
											_n( '%d teléfono con la tarjeta en Wallet', '%d teléfonos con la tarjeta en Wallet', $reachable, 'haramara-core' ),
											$reachable
										)
									);
									?>
								</span>
							</span>
						</label>

						<label class="haramara-desk__choice">
							<input type="radio" name="notice_to" value="card">
							<span>
								<strong><?php esc_html_e( 'Solo a una tarjeta', 'haramara-core' ); ?></strong>
								<span class="haramara-desk__choice-note"><?php esc_html_e( 'Para probarlo en un teléfono antes de mandarlo a todos', 'haramara-core' ); ?></span>
							</span>
						</label>

						<div class="haramara-desk__one" data-hm-notice-card>
							<p class="haramara-desk__chip" data-hm-one-chip hidden>
								<span class="dashicons dashicons-id" aria-hidden="true"></span>
								<span data-hm-one-name></span>
								<button type="button" class="button-link" data-hm-one-change><?php esc_html_e( 'Cambiar', 'haramara-core' ); ?></button>
							</p>
							<div data-hm-one-pick>
								<label for="hm-notice-card"><?php esc_html_e( 'Enlace de la tarjeta', 'haramara-core' ); ?></label>
								<div class="haramara-desk__paste-row">
									<input type="text" id="hm-notice-card" name="notice_card" class="regular-text" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="hm-notice-card-help">
									<button type="button" class="button" data-hm-one-find hidden><?php esc_html_e( 'Buscarla con la cámara', 'haramara-core' ); ?></button>
								</div>
								<p class="description" id="hm-notice-card-help"><?php esc_html_e( 'Usa tu propia tarjeta: ábrela en tu teléfono y copia su enlace con «Guardar el enlace de mi tarjeta».', 'haramara-core' ); ?></p>
							</div>
						</div>
					</fieldset>

					<div class="haramara-desk__send" data-hm-send>
						<button type="submit" class="button button-primary button-hero" data-hm-send-button<?php disabled( 0, $reachable ); ?>><?php esc_html_e( 'Enviar aviso', 'haramara-core' ); ?></button>
						<p class="haramara-desk__send-note" data-hm-send-note role="status" aria-live="polite"><?php echo 0 === $reachable ? esc_html__( 'Todavía nadie tiene la tarjeta en Wallet: no hay teléfonos a los que avisar.', 'haramara-core' ) : ''; ?></p>
					</div>

					<div class="haramara-desk__confirm" data-hm-confirm hidden>
						<p>
							<strong data-hm-confirm-text></strong>
							<?php esc_html_e( 'Aparece en su pantalla de bloqueo y no se puede deshacer.', 'haramara-core' ); ?>
						</p>
						<div class="haramara-desk__confirm-actions">
							<button type="submit" class="button button-primary button-hero" data-hm-confirm-yes><?php esc_html_e( 'Sí, enviar', 'haramara-core' ); ?></button>
							<button type="button" class="button button-hero" data-hm-confirm-no><?php esc_html_e( 'Seguir editando', 'haramara-core' ); ?></button>
						</div>
					</div>
				</form>

				<aside class="haramara-desk__preview" aria-label="<?php esc_attr_e( 'Vista previa del aviso', 'haramara-core' ); ?>">
					<p class="haramara-desk__preview-title"><?php esc_html_e( 'Así se verá en el teléfono', 'haramara-core' ); ?></p>
					<div class="haramara-desk__phone">
						<div class="haramara-desk__bubble">
							<?php if ( '' !== $seal ) : ?>
							<img class="haramara-desk__bubble-seal" src="<?php echo esc_url( $seal ); ?>" alt="" width="64" height="64">
							<?php endif; ?>
							<div class="haramara-desk__bubble-body">
								<p class="haramara-desk__bubble-head">
									<span>Haramara Café</span>
									<span><?php esc_html_e( 'ahora', 'haramara-core' ); ?></span>
								</p>
								<p class="haramara-desk__bubble-text is-empty" data-hm-preview><?php esc_html_e( 'Tu aviso aparecerá aquí.', 'haramara-core' ); ?></p>
							</div>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'Vista aproximada de la pantalla de bloqueo. El mismo texto queda en el reverso de la tarjeta, bajo «Aviso».', 'haramara-core' ); ?></p>
				</aside>
			</div>

			<h2 class="haramara-desk__heading haramara-desk__heading--sent"><?php esc_html_e( 'Avisos enviados', 'haramara-core' ); ?></h2>
			<?php $this->notices_sent( $google_on ); ?>
		</section>
		<?php
	}

	/**
	 * The last notices, each with how its delivery went.
	 *
	 * @param bool $google_on Google Wallet has credentials (adds its line to the detail).
	 */
	private function notices_sent( bool $google_on ): void {
		$entries = array_slice( Notices::history(), 0, self::NOTICE_ROWS );
		if ( array() === $entries ) {
			echo '<p class="haramara-empty">' . esc_html__( 'Aún no has enviado ningún aviso. El primero aparece aquí, con los teléfonos a los que llegó.', 'haramara-core' ) . '</p>';
			return;
		}

		echo '<ol class="haramara-desk__sent" data-hm-sent>';

		foreach ( $entries as $entry ) {
			$outcome = self::outcome( $entry );
			$meta    = array( self::when( $entry['time'] ), self::sent_to( $entry ) );
			$sender  = self::sender( $entry );
			if ( '' !== $sender ) {
				$meta[] = $sender;
			}

			printf(
				'<li class="haramara-desk__sent-item is-%1$s" data-hm-notice="%2$d"%3$s>',
				esc_attr( $outcome['state'] ),
				(int) $entry['id'],
				$entry['done'] ? '' : ' data-hm-pending'
			);
			echo '<span class="haramara-desk__sent-mark dashicons ' . esc_attr( $outcome['icon'] ) . '" aria-hidden="true" data-hm-mark></span>';

			echo '<div class="haramara-desk__sent-body">';
			echo '<p class="haramara-desk__sent-text">' . esc_html( $entry['es'] ) . '</p>';
			if ( '' !== $entry['en'] ) {
				echo '<p class="haramara-desk__sent-en" lang="en">' . esc_html( $entry['en'] ) . '</p>';
			}
			echo '<p class="haramara-desk__sent-meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>';
			echo '</div>';

			echo '<div class="haramara-desk__sent-result">';
			echo '<p class="haramara-desk__sent-outcome" data-hm-outcome>' . esc_html( $outcome['text'] ) . '</p>';
			if ( 'error' === $outcome['state'] ) {
				echo '<p class="haramara-desk__sent-help">' . esc_html__( 'Quedó guardado en la tarjeta: lo verán cuando se actualice, por ejemplo con su próximo sello. Para reintentarlo, envíalo con otro texto.', 'haramara-core' ) . '</p>';
			}
			$this->notice_detail( $entry, $google_on || $entry['google_total'] > 0 );
			echo '</div>';

			echo '</li>';
		}

		echo '</ol>';
	}

	/**
	 * The counters behind one notice's outcome, folded away.
	 *
	 * @param Entry $entry  History entry.
	 * @param bool  $google Whether to show the Google Wallet line.
	 */
	private function notice_detail( array $entry, bool $google ): void {
		$rows = array();

		if ( $entry['wallet_total'] > 0 || ! $google ) {
			/* translators: 1: phones Apple accepted the notice for, 2: phones that held the pass when it was sent. */
			$rows[ __( 'Teléfonos con Apple Wallet avisados', 'haramara-core' ) ] = sprintf( __( '%1$d de %2$d', 'haramara-core' ), $entry['wallet'], $entry['wallet_total'] );
			if ( $entry['wallet_failed'] > 0 ) {
				$rows[ __( 'No se les pudo avisar', 'haramara-core' ) ] = (string) $entry['wallet_failed'];
			}
			// A group's count is of its own cards, not of every card that
			// updated since: other groups went out at the same moment.
			$rows[ __( 'Tarjetas que ya lo muestran', 'haramara-core' ) ] = (string) WalletWebService::fetched_since( $entry['time'], $entry['card'], null !== $entry['audience'] ? $entry['id'] : 0 );
		}
		if ( $google ) {
			/* translators: 1: Google Wallet passes the notice was added to, 2: passes saved when it was sent. */
			$rows[ __( 'Tarjetas en Google Wallet', 'haramara-core' ) ] = sprintf( __( '%1$d de %2$d', 'haramara-core' ), $entry['google'], $entry['google_total'] );
		}

		echo '<details class="haramara-desk__detail"><summary>' . esc_html__( 'Detalle', 'haramara-core' ) . '</summary><dl>';
		foreach ( $rows as $label => $value ) {
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '</dl><p>' . esc_html__( '¿A alguien no le apareció? Si su tarjeta ya lo muestra pero el teléfono no avisó, tiene apagadas las notificaciones de la tarjeta en Wallet.', 'haramara-core' ) . '</p></details>';
	}

	/**
	 * How a notice's delivery went, in one line (kept in step with the
	 * `outcome*` strings the script uses while a delivery is still running).
	 *
	 * @param Entry $entry History entry.
	 * @return array{state:string,icon:string,text:string}
	 */
	private static function outcome( array $entry ): array {
		$sent  = $entry['wallet'] + $entry['google'];
		$total = $entry['wallet_total'] + $entry['google_total'];

		if ( ! $entry['done'] ) {
			return array(
				'state' => 'sending',
				'icon'  => 'dashicons-update',
				/* translators: 1: phones reached so far, 2: phones to reach. */
				'text'  => sprintf( __( 'Enviando… %1$s de %2$s', 'haramara-core' ), $sent, $total ),
			);
		}
		if ( 0 === $sent ) {
			return array(
				'state' => 'error',
				'icon'  => 'dashicons-warning',
				'text'  => __( 'No se pudo enviar', 'haramara-core' ),
			);
		}
		if ( $sent >= $total ) {
			return array(
				'state' => 'ok',
				'icon'  => 'dashicons-yes-alt',
				'text'  => 1 === $total
					? __( 'Enviado a 1 teléfono', 'haramara-core' )
					/* translators: %s: phones reached. */
					: sprintf( __( 'Enviado a los %s teléfonos', 'haramara-core' ), $total ),
			);
		}
		return array(
			'state' => 'partial',
			'icon'  => 'dashicons-warning',
			/* translators: 1: phones reached, 2: phones to reach. */
			'text'  => sprintf( __( 'Enviado a %1$s de %2$s teléfonos', 'haramara-core' ), $sent, $total ),
		);
	}

	/**
	 * When a notice was sent, the way a person would say it.
	 *
	 * @param int $time Unix time.
	 */
	private static function when( int $time ): string {
		$zone = Options::timezone();
		$day  = (string) wp_date( 'Y-m-d', $time, $zone );
		$hour = (string) wp_date( 'H:i', $time, $zone );

		if ( (string) wp_date( 'Y-m-d', time(), $zone ) === $day ) {
			/* translators: %s: time of day. */
			return sprintf( __( 'Hoy, %s', 'haramara-core' ), $hour );
		}
		if ( (string) wp_date( 'Y-m-d', time() - 86400, $zone ) === $day ) {
			/* translators: %s: time of day. */
			return sprintf( __( 'Ayer, %s', 'haramara-core' ), $hour );
		}

		$same_year = (string) wp_date( 'Y', time(), $zone ) === (string) wp_date( 'Y', $time, $zone );

		return (string) wp_date( $same_year ? 'j M, H:i' : 'j M Y, H:i', $time, $zone );
	}

	/**
	 * Who sent a notice: the counter names itself ("POS · Ana"); from this
	 * screen it is the account that was signed in.
	 *
	 * @param Entry $entry History entry.
	 */
	private static function sender( array $entry ): string {
		if ( '' !== $entry['by'] ) {
			return $entry['by'];
		}
		$user = $entry['user'] > 0 ? get_userdata( $entry['user'] ) : false;

		return $user instanceof \WP_User ? (string) $user->display_name : '';
	}

	/**
	 * A card's short handle, as every staff surface shows it.
	 *
	 * @param string $member_key The card's key.
	 */
	private static function handle( string $member_key ): string {
		return Members::short_code( $member_key );
	}

	/**
	 * Who a sent notice went to, in a few words. A notice to a group of cards
	 * must never read "A todos": it names its range of sellos.
	 *
	 * @param Entry $entry History entry.
	 */
	private static function sent_to( array $entry ): string {
		if ( null !== $entry['audience'] ) {
			$from = $entry['audience']['from'];
			$to   = $entry['audience']['to'];

			return $from === $to
				/* translators: %d: seals lit on the cards it went to. */
				? sprintf( _n( 'A tarjetas con %d sello', 'A tarjetas con %d sellos', $from, 'haramara-core' ), $from )
				/* translators: 1: fewest seals lit, 2: most seals lit, on the cards it went to. */
				: sprintf( __( 'A tarjetas con %1$d a %2$d sellos', 'haramara-core' ), $from, $to );
		}
		if ( '' !== $entry['card'] ) {
			/* translators: %s: short handle of the card. */
			return sprintf( __( 'Solo a la tarjeta %s', 'haramara-core' ), self::handle( $entry['card'] ) );
		}
		return __( 'A todos', 'haramara-core' );
	}

	/**
	 * Phones a notice to everyone would reach now.
	 */
	private static function reach(): int {
		$reach = Notices::reach();

		return is_wp_error( $reach ) ? 0 : $reach;
	}

	/**
	 * The brand seal the card is drawn with, or '' under another theme.
	 */
	private static function seal_url(): string {
		return is_readable( get_theme_file_path( 'assets/images/logo-haramara.webp' ) )
			? (string) get_theme_file_uri( 'assets/images/logo-haramara.webp' )
			: '';
	}

	// ---------------------------------------------------------------------
	// The open screen checking in.
	// ---------------------------------------------------------------------

	/**
	 * Hand the open screen today's keys, or tell it the session ended.
	 *
	 * The keys WordPress gives a page stop working after twelve to twenty-four
	 * hours, and a screen left open at the bar outlives them. Only a signed-in
	 * team account gets an answer with keys in it — the same ones a reload of
	 * the screen would give it; anyone else is told `signedIn: false`, with
	 * nothing to probe. For a bar account this is also what counts its
	 * session again from today.
	 */
	public function ajax_session(): void {
		nocache_headers();

		if ( ! BarAccount::allowed() ) {
			wp_send_json_success( array( 'signedIn' => false ) );
		}

		BarAccount::keep_signed_in();

		wp_send_json_success(
			array(
				'signedIn' => true,
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'form'     => wp_create_nonce( self::NOTICE_ACTION ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Sending.
	// ---------------------------------------------------------------------

	/**
	 * Send a notice (admin-post): to every pass, or to one card. Any other
	 * choice is refused.
	 */
	public function handle_send_notice(): void {
		if ( ! BarAccount::allowed() ) {
			wp_die( esc_html__( 'No tienes permiso para enviar avisos.', 'haramara-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NOTICE_ACTION );

		$es       = isset( $_POST['notice_es'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notice_es'] ) ) : '';
		$en       = isset( $_POST['notice_en'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notice_en'] ) ) : '';
		$to       = isset( $_POST['notice_to'] ) ? sanitize_key( wp_unslash( (string) $_POST['notice_to'] ) ) : '';
		$one_card = 'card' === $to;
		$card     = $one_card && isset( $_POST['notice_card'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['notice_card'] ) ) : '';

		if ( 'all' !== $to && ! $one_card ) {
			// A choice this version does not know — a newer screen left open
			// across a rollback, a form that lost its field — sends nothing.
			// Anything that is not "all" must never be read as everyone.
			$result = new \WP_Error( 'haramara_notice_target_unknown', __( 'No reconocimos a quién iba este aviso, así que no se envió. Actualiza la página y vuelve a intentarlo.', 'haramara-core' ) );
		} elseif ( $one_card && '' === trim( $card ) ) {
			// Never fall back to "everyone" when one card was meant.
			$result = new \WP_Error( 'haramara_notice_card_missing', __( 'Elegiste una sola tarjeta, pero no dijiste cuál. Búscala en «Tarjetas» y toca «Enviarle un aviso», o pega su enlace.', 'haramara-core' ) );
		} else {
			$notices = Plugin::instance()->get( Notices::class ) ?? new Notices();
			$result  = $notices->send( $es, $en, $card );
		}

		set_transient( self::flash_key(), self::notice_flash( $result ), self::FLASH_TTL );

		wp_safe_redirect( self::url( self::TAB_NOTICES ) );
		exit;
	}

	/**
	 * What to tell the sender about the notice they just sent.
	 *
	 * @param array<string,mixed>|\WP_Error $result Result of Notices::send().
	 * @return array{type:string,message:string}
	 */
	private static function notice_flash( array|\WP_Error $result ): array {
		if ( is_wp_error( $result ) ) {
			return array(
				'type'    => 'error',
				'message' => $result->get_error_message(),
			);
		}

		$sent  = (int) $result['wallet'] + (int) $result['google'];
		$total = (int) $result['wallet_total'] + (int) $result['google_total'];

		if ( empty( $result['done'] ) ) {
			return array(
				'type'    => 'success',
				/* translators: 1: phones reached so far, 2: phones to reach. */
				'message' => sprintf( __( 'Tu aviso va en camino: %1$d de %2$d teléfonos hasta ahora. El resto sale solo en los próximos minutos; aquí abajo se va actualizando.', 'haramara-core' ), $sent, $total ),
			);
		}

		if ( 0 === $sent ) {
			// Recorded, but nothing took it: say so instead of "sent".
			return array(
				'type'    => 'error',
				'message' => __( 'El aviso quedó guardado en la tarjeta, pero no se pudo entregar a ningún teléfono ahora. Lo verán cuando su tarjeta se actualice (por ejemplo, con su próximo sello). Para volver a intentarlo, envíalo con otro texto.', 'haramara-core' ),
			);
		}

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: 1: phones reached, 2: phones to reach. */
				_n(
					'Aviso enviado a %1$d de %2$d teléfono. Si en un par de minutos no le aparece, abre «Detalle» aquí abajo.',
					'Aviso enviado a %1$d de %2$d teléfonos. Si en un par de minutos a alguien no le aparece, abre «Detalle» aquí abajo.',
					$total,
					'haramara-core'
				),
				$sent,
				$total
			),
		);
	}

	/**
	 * Transient that carries the result of a send to the next screen load.
	 */
	private static function flash_key(): string {
		return 'haramara_loyalty_flash_' . get_current_user_id();
	}
}
