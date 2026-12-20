<?php
/**
 * Lealtad — the loyalty program's operations screen.
 *
 * Haramara → Lealtad. Four jobs, in the order the bar needs them:
 *
 *  - Barra: look a card up (paste its code or link, or scan it with the camera
 *    where the browser can read QR codes) and stamp / redeem it. The usual
 *    path needs none of this — scanning the guest's QR with any phone camera
 *    opens the card page with the same controls, and the POS has its own
 *    Lealtad tab — but this screen is the fallback that always works.
 *  - Estado: the reward rule in force and whether Apple Wallet and Google
 *    Wallet are live.
 *  - Avisos: write a notice and send it to the passes in guests' wallets —
 *    all of them, or one card to try it on a single phone (Loyalty\Notices) —
 *    with what was sent, how many phones Apple took it for and how many
 *    passes have come for it since.
 *  - Volante: the QR flyer for the bar, as a print-ready page of its own.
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
use Haramara\Core\Support\QrCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screen for the loyalty program.
 */
final class Loyalty implements Bootable {

	public const SLUG = 'haramara-lealtad';

	private const HANDLE = 'haramara-loyalty-admin';

	private const POSTER_ACTION = 'haramara_loyalty_poster';

	private const NOTICE_ACTION = 'haramara_loyalty_send_notice';

	/** Anchor of the Avisos panel: where the screen lands after sending. */
	private const NOTICE_ANCHOR = 'hm-avisos';

	/** How many past notices the screen lists. */
	private const NOTICE_ROWS = 8;

	/** Seconds a result message waits for the screen it was meant for. */
	private const FLASH_TTL = 120;

	/**
	 * Hook the menu, the screen script, the notice form, and the poster page.
	 */
	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::NOTICE_ACTION, array( $this, 'handle_send_notice' ) );
		add_action( 'admin_post_' . self::POSTER_ACTION, array( $this, 'render_poster' ) );
	}

	/**
	 * Haramara → Lealtad.
	 */
	public function register_menu(): void {
		add_submenu_page(
			Dashboard::SLUG,
			__( 'Lealtad', 'haramara-core' ),
			__( 'Lealtad', 'haramara-core' ),
			Activator::CAP,
			self::SLUG,
			array( $this, 'render' )
		);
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

		$url = defined( 'HARAMARA_CORE_URL' ) ? HARAMARA_CORE_URL : plugin_dir_url( dirname( __DIR__, 2 ) . '/haramara-core.php' );
		$ver = defined( 'HARAMARA_CORE_VERSION' ) ? HARAMARA_CORE_VERSION : '1.6.0';

		wp_enqueue_script( self::HANDLE, $url . 'assets/js/admin-loyalty.js', array(), $ver, true );
		wp_localize_script(
			self::HANDLE,
			'haramaraLoyalty',
			array(
				'rest'    => esc_url_raw( rest_url( 'haramara/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'strings' => array(
					'noticeTo'      => __( 'Enviarle un aviso', 'haramara-core' ),
					'noticeConfirm' => __( '¿Enviar este aviso a todos los pases? Aparece en la pantalla de bloqueo de cada teléfono y no se puede deshacer.', 'haramara-core' ),
					'notFound'      => __( 'No encontramos esa tarjeta. Revisa el código.', 'haramara-core' ),
					'stamps'        => __( 'Sellos', 'haramara-core' ),
					/* translators: 1: stamps toward the next reward, 2: stamps needed. */
					'stampsOf'      => __( '%1$s de %2$s', 'haramara-core' ),
					'ready'         => __( 'Recompensas listas', 'haramara-core' ),
					'redeemed'      => __( 'Canjeadas', 'haramara-core' ),
					'stamp'         => __( 'Poner sello', 'haramara-core' ),
					'redeem'        => __( 'Canjear recompensa', 'haramara-core' ),
					'undo'          => __( 'Quitar un sello', 'haramara-core' ),
					'stamped'       => __( 'Sello registrado.', 'haramara-core' ),
					'redeemedDone'  => __( 'Recompensa canjeada.', 'haramara-core' ),
					'undone'        => __( 'Se quitó un sello.', 'haramara-core' ),
					'confirmRedeem' => __( '¿Canjear una recompensa de esta tarjeta?', 'haramara-core' ),
					'working'       => __( 'Un momento…', 'haramara-core' ),
					'error'         => __( 'No se pudo completar la acción.', 'haramara-core' ),
					'scanStop'      => __( 'Detener cámara', 'haramara-core' ),
					'scanStart'     => __( 'Escanear con la cámara', 'haramara-core' ),
					'scanDenied'    => __( 'No se pudo abrir la cámara. Pega el código de la tarjeta.', 'haramara-core' ),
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
		if ( ! current_user_can( Activator::CAP ) ) {
			wp_die( esc_html__( 'No tienes permiso para ver esta página.', 'haramara-core' ) );
		}

		// A delivery whose cron event was lost goes back on the queue here.
		Notices::resume_stalled();

		$rules      = Options::loyalty();
		$wallet     = WalletPass::config();
		$wallet_on  = ! is_wp_error( $wallet );
		$devices    = $wallet_on ? WalletWebService::device_count() : 0;
		$google     = GoogleWallet::config();
		$google_on  = ! is_wp_error( $google );
		$gpasses    = $google_on ? GoogleWallet::object_count() : 0;
		$google_err = $google_on ? GoogleWallet::last_error() : null;
		if ( ! $google_on ) {
			$google_badge = __( 'Pendiente de credenciales', 'haramara-core' );
		} elseif ( GoogleWallet::demo() ) {
			$google_badge = __( 'En pruebas', 'haramara-core' );
		} else {
			$google_badge = __( 'Activo', 'haramara-core' );
		}
		$passes     = $wallet_on ? WalletWebService::pass_count() : 0;
		$cards      = Members::count();
		$now        = new \DateTimeImmutable( 'now', Options::timezone() );
		$today      = $now->setTime( 0, 0 )->format( 'Y-m-d H:i:s' );
		$month      = $now->modify( '-30 days' )->format( 'Y-m-d H:i:s' );
		$page_url   = Members::page_url();
		$rules_url  = admin_url( 'admin.php?page=haramara-ajustes&tab=loyalty' );
		$poster_url = admin_url( 'admin-post.php?action=' . self::POSTER_ACTION );
		?>
		<div class="wrap haramara-wrap haramara-loyalty">
			<h1 class="haramara-title">
				<span class="dashicons dashicons-awards" aria-hidden="true"></span>
				<?php esc_html_e( 'Lealtad', 'haramara-core' ); ?>
			</h1>
			<p class="haramara-subtitle"><?php esc_html_e( 'Tarjetas de sellos, barra, avisos y el volante con el QR.', 'haramara-core' ); ?></p>

			<div class="haramara-cards">
				<?php
				$this->stat_card( (string) $cards, __( 'Tarjetas creadas', 'haramara-core' ), 'dashicons-id' );
				$this->stat_card( (string) $this->count_actions( 'stamp', $today ), __( 'Sellos hoy', 'haramara-core' ), 'dashicons-yes-alt', 'is-good' );
				$this->stat_card( (string) $this->count_actions( 'stamp', $month ), __( 'Sellos (30 días)', 'haramara-core' ), 'dashicons-chart-bar' );
				$this->stat_card( (string) $this->count_actions( 'redeem', $month ), __( 'Canjes (30 días)', 'haramara-core' ), 'dashicons-awards' );
				$this->stat_card( (string) $devices, __( 'Pases en Apple Wallet', 'haramara-core' ), 'dashicons-smartphone' );
				$this->stat_card( (string) $gpasses, __( 'Pases en Google Wallet', 'haramara-core' ), 'dashicons-smartphone' );
				?>
			</div>

			<div class="haramara-grid">
				<section class="haramara-panel">
					<h2 class="haramara-panel__title"><?php esc_html_e( 'Barra', 'haramara-core' ); ?></h2>
					<p><?php esc_html_e( 'Lo más rápido: escanea el QR del cliente con la cámara del teléfono (con tu sesión iniciada) y toca «Poner sello». Si no se puede, busca la tarjeta aquí.', 'haramara-core' ); ?></p>
					<form class="haramara-loyalty__lookup" data-hm-lookup>
						<label class="screen-reader-text" for="hm-card-code"><?php esc_html_e( 'Código o enlace de la tarjeta', 'haramara-core' ); ?></label>
						<input type="text" id="hm-card-code" class="regular-text" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Código o enlace de la tarjeta', 'haramara-core' ); ?>">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Buscar tarjeta', 'haramara-core' ); ?></button>
						<button type="button" class="button" data-hm-scan hidden><?php esc_html_e( 'Escanear con la cámara', 'haramara-core' ); ?></button>
					</form>
					<video class="haramara-loyalty__video" data-hm-video playsinline muted hidden></video>
					<div class="haramara-loyalty__result" data-hm-result aria-live="polite"></div>
				</section>

				<section class="haramara-panel">
					<h2 class="haramara-panel__title"><?php esc_html_e( 'Estado', 'haramara-core' ); ?></h2>
					<ul class="haramara-list">
						<li>
							<span><?php esc_html_e( 'Regla de recompensa', 'haramara-core' ); ?></span>
							<span class="haramara-badge">
								<?php
								if ( $rules['goal'] > 0 ) {
									/* translators: %d: stamps needed for a reward. */
									echo esc_html( sprintf( __( '%d sellos', 'haramara-core' ), $rules['goal'] ) . ( '' !== $rules['reward_es'] ? ' = ' . $rules['reward_es'] : '' ) );
								} else {
									esc_html_e( 'Sin regla anunciada', 'haramara-core' );
								}
								?>
							</span>
						</li>
						<li>
							<span><?php esc_html_e( 'Apple Wallet', 'haramara-core' ); ?></span>
							<span class="haramara-badge"><?php echo esc_html( $wallet_on ? __( 'Activo', 'haramara-core' ) : __( 'Pendiente de certificado', 'haramara-core' ) ); ?></span>
						</li>
						<li>
							<span><?php esc_html_e( 'Google Wallet', 'haramara-core' ); ?></span>
							<span class="haramara-badge"><?php echo esc_html( $google_badge ); ?></span>
						</li>
					</ul>
					<?php if ( 0 === $rules['goal'] ) : ?>
						<p class="description"><?php esc_html_e( 'Mientras no haya regla, la tarjeta solo cuenta sellos y no promete nada.', 'haramara-core' ); ?></p>
					<?php endif; ?>
					<?php if ( is_wp_error( $wallet ) ) : ?>
						<p class="description"><?php echo esc_html( $wallet->get_error_message() . ' (' . $wallet->get_error_code() . ')' ); ?></p>
					<?php endif; ?>
					<?php if ( is_wp_error( $google ) ) : ?>
						<p class="description"><?php echo esc_html( $google->get_error_message() . ' (' . $google->get_error_code() . ')' ); ?></p>
					<?php elseif ( GoogleWallet::demo() ) : ?>
						<p class="description">
							<?php esc_html_e( 'Google Wallet está en pruebas: los clientes no ven el botón. Para probarlo, abre en un teléfono Android:', 'haramara-core' ); ?>
							<code><?php echo esc_html( add_query_arg( 'google-wallet', '1', $page_url ) ); ?></code>
						</p>
					<?php endif; ?>
					<?php if ( null !== $google_err ) : ?>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: date and time, 2: what Google answered. */
									__( 'Último error de Google Wallet (%1$s): %2$s', 'haramara-core' ),
									wp_date( 'j M Y, H:i', $google_err['time'], Options::timezone() ),
									$google_err['message']
								)
							);
							?>
						</p>
					<?php endif; ?>
					<p>
						<a class="button" href="<?php echo esc_url( $rules_url ); ?>"><?php esc_html_e( 'Definir la regla', 'haramara-core' ); ?></a>
						<a class="button" href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Ver la página', 'haramara-core' ); ?></a>
					</p>
				</section>

				<?php $this->notices_panel( $wallet_on, $devices, $passes, $cards, $google_on, $gpasses ); ?>

				<section class="haramara-panel haramara-panel--wide">
					<h2 class="haramara-panel__title"><?php esc_html_e( 'Volante para la barra', 'haramara-core' ); ?></h2>
					<div class="haramara-loyalty__poster">
						<div class="haramara-loyalty__poster-qr">
							<?php
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built by QrCode from our own page URL.
							echo QrCode::svg( $page_url );
							?>
						</div>
						<div>
							<p><?php esc_html_e( 'Este QR lleva a la página donde cada cliente crea su tarjeta y la agrega a su Wallet. Imprime el volante y ponlo en la barra, junto a la caja.', 'haramara-core' ); ?></p>
							<p><code><?php echo esc_html( $page_url ); ?></code></p>
							<p>
								<a class="button button-primary" href="<?php echo esc_url( $poster_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Volante oscuro', 'haramara-core' ); ?></a>
								<a class="button" href="<?php echo esc_url( add_query_arg( 'tono', 'papel', $poster_url ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Volante claro (poca tinta)', 'haramara-core' ); ?></a>
							</p>
							<p class="description"><?php esc_html_e( 'Salen dos por hoja carta, en media carta; dentro puedes cambiar a una sola hoja carta. Si defines una regla de recompensa, aparece sola en el volante.', 'haramara-core' ); ?></p>
						</div>
					</div>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * One stat card.
	 *
	 * @param string $value    Figure.
	 * @param string $label    Caption.
	 * @param string $icon     Dashicon class.
	 * @param string $modifier Optional state class.
	 */
	private function stat_card( string $value, string $label, string $icon, string $modifier = '' ): void {
		printf(
			'<div class="haramara-card %1$s"><span class="dashicons %2$s" aria-hidden="true"></span><span class="haramara-card__value">%3$s</span><span class="haramara-card__label">%4$s</span></div>',
			esc_attr( $modifier ),
			esc_attr( $icon ),
			esc_html( $value ),
			esc_html( $label )
		);
	}

	// ---------------------------------------------------------------------
	// Avisos.
	// ---------------------------------------------------------------------

	/**
	 * The Avisos panel: who a notice reaches, the form, and what was sent.
	 *
	 * @param bool $wallet_on Apple Wallet can sign and push.
	 * @param int  $devices   Phones with the pass in Apple Wallet.
	 * @param int  $passes    Cards whose pass is in at least one Apple Wallet.
	 * @param int  $cards     Cards created.
	 * @param bool $google_on Google Wallet has credentials.
	 * @param int  $gpasses   Cards with a pass in Google Wallet.
	 */
	private function notices_panel( bool $wallet_on, int $devices, int $passes, int $cards, bool $google_on, int $gpasses ): void {
		$reachable = $devices + $gpasses;
		$web_only  = max( 0, $cards - $passes - $gpasses );
		$max       = Notices::MAX_LENGTH;
		// The result of the notice just sent: shown here, where the screen
		// lands after sending, not at the top of the page.
		$flash = get_transient( self::flash_key() );
		?>
		<section class="haramara-panel haramara-panel--wide" id="<?php echo esc_attr( self::NOTICE_ANCHOR ); ?>">
			<h2 class="haramara-panel__title"><?php esc_html_e( 'Avisos', 'haramara-core' ); ?></h2>
			<?php if ( is_array( $flash ) ) : ?>
				<?php delete_transient( self::flash_key() ); ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === ( $flash['type'] ?? '' ) ? 'error' : 'success' ); ?> inline haramara-loyalty__flash" role="status"><p><?php echo esc_html( (string) ( $flash['message'] ?? '' ) ); ?></p></div>
			<?php endif; ?>
			<p>
				<?php
				if ( ! $wallet_on && ! $google_on ) {
					esc_html_e( 'Un aviso llega al pase que el cliente guarda en Apple Wallet, y Apple Wallet aún no está configurado en este servidor.', 'haramara-core' );
				} elseif ( 0 === $reachable ) {
					esc_html_e( 'Un aviso aparece en la pantalla de bloqueo de quien agregó su tarjeta a Apple Wallet. Todavía nadie la ha agregado.', 'haramara-core' );
				} else {
					echo esc_html(
						sprintf(
							/* translators: %d: phones with the pass in Apple Wallet. */
							_n(
								'Un aviso aparece en la pantalla de bloqueo de quien agregó su tarjeta a Apple Wallet: hoy, %d teléfono.',
								'Un aviso aparece en la pantalla de bloqueo de quien agregó su tarjeta a Apple Wallet: hoy, %d teléfonos.',
								$devices,
								'haramara-core'
							),
							$devices
						)
					);
					if ( $gpasses > 0 ) {
						echo ' ';
						echo esc_html(
							sprintf(
								/* translators: %d: passes saved in Google Wallet. */
								_n( 'También llega a %d pase de Google Wallet.', 'También llega a %d pases de Google Wallet.', $gpasses, 'haramara-core' ),
								$gpasses
							)
						);
					}
				}
				if ( $web_only > 0 ) {
					echo ' ';
					echo esc_html(
						sprintf(
							/* translators: 1: cards that only live in a browser, 2: cards created. */
							__( 'Las tarjetas que solo viven en el navegador (%1$d de %2$d) no reciben avisos.', 'haramara-core' ),
							$web_only,
							$cards
						)
					);
				}
				?>
			</p>

			<form class="haramara-loyalty__notice" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-hm-notice-form>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::NOTICE_ACTION ); ?>">
				<?php wp_nonce_field( self::NOTICE_ACTION ); ?>

				<div class="haramara-loyalty__field">
					<label for="hm-notice-es"><?php esc_html_e( 'Aviso', 'haramara-core' ); ?></label>
					<textarea id="hm-notice-es" name="notice_es" rows="3" maxlength="<?php echo esc_attr( (string) $max ); ?>" required aria-describedby="hm-notice-es-help" data-hm-count></textarea>
					<p class="description" id="hm-notice-es-help">
						<span data-hm-count-for="hm-notice-es">0</span> / <?php echo esc_html( (string) $max ); ?> ·
						<?php esc_html_e( 'Corto y concreto: es lo que se lee en la pantalla de bloqueo.', 'haramara-core' ); ?>
					</p>
				</div>

				<?php if ( $google_on ) : ?>
				<div class="haramara-loyalty__field">
					<label for="hm-notice-en"><?php esc_html_e( 'En inglés (opcional)', 'haramara-core' ); ?></label>
					<textarea id="hm-notice-en" name="notice_en" rows="2" maxlength="<?php echo esc_attr( (string) $max ); ?>" aria-describedby="hm-notice-en-help" data-hm-count></textarea>
					<p class="description" id="hm-notice-en-help">
						<span data-hm-count-for="hm-notice-en">0</span> / <?php echo esc_html( (string) $max ); ?> ·
						<?php esc_html_e( 'Lo leen los teléfonos en inglés con el pase de Google Wallet. El pase de Apple siempre muestra el texto en español.', 'haramara-core' ); ?>
					</p>
				</div>
				<?php endif; ?>

				<fieldset class="haramara-loyalty__field">
					<legend><?php esc_html_e( 'Para', 'haramara-core' ); ?></legend>
					<label class="haramara-loyalty__choice">
						<input type="radio" name="notice_to" value="all" checked>
						<?php esc_html_e( 'Todos los pases', 'haramara-core' ); ?>
					</label>
					<label class="haramara-loyalty__choice">
						<input type="radio" name="notice_to" value="card" aria-describedby="hm-notice-card-help">
						<?php esc_html_e( 'Solo una tarjeta', 'haramara-core' ); ?>
					</label>
					<div class="haramara-loyalty__one" data-hm-notice-card>
						<label class="screen-reader-text" for="hm-notice-card"><?php esc_html_e( 'Código o enlace de la tarjeta', 'haramara-core' ); ?></label>
						<input type="text" id="hm-notice-card" name="notice_card" class="regular-text" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Código o enlace de la tarjeta', 'haramara-core' ); ?>">
						<p class="description" id="hm-notice-card-help"><?php esc_html_e( 'Para probar un aviso en un solo teléfono antes de mandarlo a todos. Busca la tarjeta arriba, en «Barra», y toca «Enviarle un aviso»; o pega aquí su código o su enlace.', 'haramara-core' ); ?></p>
					</div>
				</fieldset>

				<p class="haramara-loyalty__send">
					<button type="submit" class="button button-primary"<?php disabled( 0, $reachable ); ?>><?php esc_html_e( 'Enviar aviso', 'haramara-core' ); ?></button>
				</p>
			</form>

			<h3 class="haramara-loyalty__subtitle"><?php esc_html_e( 'Últimos avisos', 'haramara-core' ); ?></h3>
			<?php $this->notices_history( $google_on ); ?>
		</section>
		<?php
	}

	/**
	 * Table of the last notices and how their delivery went.
	 *
	 * @param bool $google_on Google Wallet has credentials (adds its column).
	 */
	private function notices_history( bool $google_on ): void {
		$entries = array_slice( Notices::history(), 0, self::NOTICE_ROWS );
		if ( array() === $entries ) {
			echo '<p class="haramara-empty">' . esc_html__( 'Aún no se ha enviado ningún aviso. El primero que envíes aparece aquí con los teléfonos a los que llegó.', 'haramara-core' ) . '</p>';
			return;
		}

		// Counts for whichever column is absent still belong to a sent notice.
		foreach ( $entries as $entry ) {
			$google_on = $google_on || $entry['google_total'] > 0;
		}

		echo '<table class="widefat striped haramara-table haramara-loyalty__history"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Fecha', 'haramara-core' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Aviso', 'haramara-core' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Para', 'haramara-core' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Teléfonos avisados', 'haramara-core' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Pases actualizados', 'haramara-core' ) . '</th>';
		if ( $google_on ) {
			echo '<th scope="col">' . esc_html__( 'Google Wallet', 'haramara-core' ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Estado', 'haramara-core' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			$one_card = '' !== $entry['card'];
			$to       = $one_card
				/* translators: %s: short handle of the card. */
				? sprintf( __( 'Una tarjeta · %s', 'haramara-core' ), strtoupper( substr( $entry['card'], 0, 8 ) ) )
				: __( 'Todos los pases', 'haramara-core' );

			/* translators: 1: phones Apple accepted the notice for, 2: phones registered when it was sent. */
			$phones = sprintf( __( '%1$d de %2$d', 'haramara-core' ), $entry['wallet'], $entry['wallet_total'] );
			if ( $entry['wallet_failed'] > 0 ) {
				/* translators: %d: phones the notice could not be handed over for. */
				$phones .= ' · ' . sprintf( _n( '%d falló', '%d fallaron', $entry['wallet_failed'], 'haramara-core' ), $entry['wallet_failed'] );
			}

			if ( ! $entry['done'] ) {
				$state = __( 'Enviando…', 'haramara-core' );
			} elseif ( 0 === $entry['wallet'] + $entry['google'] ) {
				$state = __( 'Sin entregar', 'haramara-core' );
			} else {
				$state = __( 'Enviado', 'haramara-core' );
			}

			echo '<tr>';
			echo '<td class="haramara-loyalty__when">' . esc_html( (string) wp_date( 'j M Y, H:i', $entry['time'], Options::timezone() ) );
			if ( '' !== $entry['by'] ) {
				// Sent at the counter: the POS names itself and, with NIPs, the person.
				echo '<br><span class="description">' . esc_html( $entry['by'] ) . '</span>';
			}
			echo '</td>';
			echo '<td>' . esc_html( $entry['es'] );
			if ( '' !== $entry['en'] ) {
				echo '<br><span class="description" lang="en">EN: ' . esc_html( $entry['en'] ) . '</span>';
			}
			echo '</td>';
			echo '<td>' . esc_html( $to ) . '</td>';
			echo '<td>' . esc_html( $phones ) . '</td>';
			echo '<td>' . esc_html( (string) WalletWebService::fetched_since( $entry['time'], $entry['card'] ) ) . '</td>';
			if ( $google_on ) {
				/* translators: 1: Google Wallet passes the notice was added to, 2: passes saved when it was sent. */
				echo '<td>' . esc_html( sprintf( __( '%1$d de %2$d', 'haramara-core' ), $entry['google'], $entry['google_total'] ) ) . '</td>';
			}
			echo '<td>' . esc_html( $state ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( '«Teléfonos avisados» son los teléfonos para los que Apple recibió el aviso. «Pases actualizados» son las tarjetas cuyo teléfono ya vino por él: si un pase se actualizó y el teléfono no mostró nada, ese teléfono tiene apagadas las notificaciones de la tarjeta en Wallet.', 'haramara-core' ) . '</p>';
	}

	/**
	 * Send a notice (admin-post): to every pass, or to one card.
	 */
	public function handle_send_notice(): void {
		if ( ! current_user_can( Activator::CAP ) ) {
			wp_die( esc_html__( 'No tienes permiso para enviar avisos.', 'haramara-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NOTICE_ACTION );

		$es       = isset( $_POST['notice_es'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notice_es'] ) ) : '';
		$en       = isset( $_POST['notice_en'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notice_en'] ) ) : '';
		$one_card = isset( $_POST['notice_to'] ) && 'card' === sanitize_key( wp_unslash( (string) $_POST['notice_to'] ) );
		$card     = $one_card && isset( $_POST['notice_card'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['notice_card'] ) ) : '';

		if ( $one_card && '' === trim( $card ) ) {
			// Never fall back to "everyone" when one card was meant.
			$result = new \WP_Error( 'haramara_notice_card_missing', __( 'Elegiste una sola tarjeta: pega su código o su enlace, o búscala en «Barra».', 'haramara-core' ) );
		} else {
			$notices = Plugin::instance()->get( Notices::class ) ?? new Notices();
			$result  = $notices->send( $es, $en, $card );
		}

		set_transient( self::flash_key(), self::notice_flash( $result ), self::FLASH_TTL );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) . '#' . self::NOTICE_ANCHOR );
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
				'message' => sprintf( __( 'Aviso en camino: %1$d de %2$d teléfonos hasta ahora. El resto sale solo en los próximos minutos; vuelve a abrir esta página para ver cómo va.', 'haramara-core' ), $sent, $total ),
			);
		}

		if ( 0 === $sent ) {
			// Recorded, but nothing took it: say so instead of "sent".
			return array(
				'type'    => 'error',
				'message' => __( 'El aviso quedó guardado en la tarjeta, pero no se pudo entregar a ningún teléfono ahora. Lo verán cuando su pase se actualice (por ejemplo, con su próximo sello). Para volver a intentarlo, envíalo con otro texto.', 'haramara-core' ),
			);
		}

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: 1: phones reached, 2: phones to reach. */
				_n(
					'Aviso enviado a %1$d de %2$d teléfono. Si en un par de minutos no aparece en su pantalla de bloqueo, mira «Pases actualizados» aquí abajo.',
					'Aviso enviado a %1$d de %2$d teléfonos. Si en un par de minutos no aparece en alguno, mira «Pases actualizados» aquí abajo.',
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

	// ---------------------------------------------------------------------
	// Poster.
	// ---------------------------------------------------------------------

	/**
	 * The bar flyer as a standalone, print-ready page (admin-post, staff only).
	 *
	 * One composition, the card's own: the voice line, ten seals with the first
	 * few lit, the QR. Two tones — `noche` (the house's dark ground, for a
	 * print shop or a good printer) and `papel` (ink on white, for any office
	 * printer) — and two formats: `media`, two half-letter flyers on a
	 * landscape letter sheet to cut down the middle, and `carta`, one flyer on
	 * a portrait letter sheet. Every measure inside the flyer is in `em` of one
	 * unit, so the formats are the same drawing at two scales.
	 *
	 * The only promise on it is the owner's own rule, and only once one is set.
	 */
	public function render_poster(): void {
		if ( ! current_user_can( Activator::CAP ) ) {
			wp_die( esc_html__( 'No tienes permiso para ver esta página.', 'haramara-core' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- view switches on a read-only page.
		$tone   = isset( $_GET['tono'] ) && 'papel' === sanitize_key( wp_unslash( $_GET['tono'] ) ) ? 'papel' : 'noche';
		$format = isset( $_GET['formato'] ) && 'carta' === sanitize_key( wp_unslash( $_GET['formato'] ) ) ? 'carta' : 'media';
		// phpcs:enable

		$fonts  = trailingslashit( get_theme_file_uri( 'assets/fonts' ) );
		$self   = admin_url( 'admin-post.php?action=' . self::POSTER_ACTION );
		$copies = 'media' === $format ? 2 : 1;
		$switch = array(
			'tono'    => array(
				'noche' => __( 'Oscuro', 'haramara-core' ),
				'papel' => __( 'Claro', 'haramara-core' ),
			),
			'formato' => array(
				'media' => __( 'Media carta ×2', 'haramara-core' ),
				'carta' => __( 'Carta', 'haramara-core' ),
			),
		);
		$now    = array(
			'tono'    => $tone,
			'formato' => $format,
		);

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php esc_html_e( 'Volante de Lealtad Haramara', 'haramara-core' ); ?></title>
<style>
@font-face { font-family: "Italiana"; src: url("<?php echo esc_url( $fonts . 'Italiana-Regular.woff2' ); ?>") format("woff2"); font-display: block; }
@font-face { font-family: "Petrona"; src: url("<?php echo esc_url( $fonts . 'Petrona-Roman.woff2' ); ?>") format("woff2"); font-weight: 100 900; font-display: block; }
@font-face { font-family: "Petrona"; src: url("<?php echo esc_url( $fonts . 'Petrona-Italic.woff2' ); ?>") format("woff2"); font-weight: 100 900; font-style: italic; font-display: block; }
@page { size: <?php echo 'media' === $format ? '11in 8.5in' : '8.5in 11in'; ?>; margin: 0; }
* { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
html, body { margin: 0; padding: 0; background: #2b2723; }
body { font-family: "Petrona", Georgia, "Times New Roman", serif; font-weight: 380; }

/* Screen-only controls. */
.barra { display: flex; flex-wrap: wrap; gap: 10px 22px; align-items: center; justify-content: center; padding: 16px; font-family: -apple-system, "Segoe UI", sans-serif; font-size: 14px; color: #d6ccbd; }
.barra__grupo { display: flex; gap: 6px; align-items: center; }
.barra a, .barra button { font: inherit; padding: 7px 14px; border: 1px solid #6b6257; background: transparent; color: #efe8dc; text-decoration: none; cursor: pointer; }
.barra a[aria-current="true"] { border-color: #c8a566; color: #c8a566; }
.barra button { border-color: #c8a566; background: #c8a566; color: #0d0c0a; }
.barra__nota { flex-basis: 100%; margin: 0; text-align: center; color: #a29888; }

/* Tones. */
.pliego { --fondo: #0d0c0a; --tinta: #efe8dc; --cuerpo: #d6ccbd; --suave: #a29888; --linea: rgba(239, 232, 220, 0.2); --aro: rgba(200, 165, 102, 0.5); --marca: rgba(239, 232, 220, 0.55); }
.pliego--papel { --fondo: #fff; --tinta: #0d0c0a; --cuerpo: #0d0c0a; --suave: #4a443b; --linea: rgba(13, 12, 10, 0.3); --aro: rgba(13, 12, 10, 0.3); --marca: rgba(13, 12, 10, 0.45); }

/* The sheet. */
.pliego { position: relative; display: flex; justify-content: center; margin: 0 auto 28px; background: var(--fondo); }
.pliego--media { width: 11in; height: 8.5in; }
.pliego--carta { width: 8.5in; height: 11in; }
/* Where to cut a sheet of two. */
.pliego--media::before, .pliego--media::after { content: ""; position: absolute; left: 50%; width: 1px; height: 0.13in; background: var(--marca); z-index: 2; }
.pliego--media::before { top: 0; }
.pliego--media::after { bottom: 0; }

/* The flyer: 100 × 154.5 units, every inner measure in em of that unit. */
.volante { --u: 0.055in; position: relative; display: flex; flex-direction: column; width: 100em; height: 154.5em; padding: 10.5em 9em 7.5em; font-size: var(--u); color: var(--cuerpo); overflow: hidden; }
.pliego--carta .volante { --u: calc(11in / 154.5); }
/* Candlelight from below, on the dark ground only. */
.pliego--noche .volante::before { content: ""; position: absolute; inset: 0; background: radial-gradient(95% 40% at 50% 106%, rgba(200, 165, 102, 0.17), rgba(200, 165, 102, 0) 72%); pointer-events: none; }
.volante > * { position: relative; }

.voz { margin: 0; font-family: "Italiana", "Times New Roman", serif; font-weight: 400; font-size: 12.6em; line-height: 1.03; letter-spacing: 0.012em; color: var(--tinta); text-wrap: balance; }

.sellos { display: grid; grid-template-columns: repeat(5, 1fr); gap: 2.6em; margin: 6.8em 0 0; padding: 0; list-style: none; }
.sellos li { aspect-ratio: 1; border-radius: 50%; box-shadow: 0 0 0 1px var(--linea); }
.sellos img { display: block; width: 100%; height: 100%; border-radius: 50%; filter: saturate(0.3) brightness(0.45); }
.pliego--papel .sellos img { filter: none; opacity: 0.13; }
.sellos li.on { box-shadow: 0 0 0 1px var(--aro); }
.sellos li.on img { filter: none; opacity: 1; }

.filete { width: 100%; margin: 7em 0; border: 0; border-top: 1px solid var(--linea); }

.escanea { display: grid; grid-template-columns: 36em minmax(0, 1fr); gap: 5.6em; align-items: center; }
.qr svg { display: block; width: 100%; height: auto; }
/* On white the sheet itself is the quiet zone: seat the modules on the left edge. */
.pliego--papel .qr { margin: -3.9em 0 -3.9em -3.9em; }
.paso { margin: 0; font-size: 4.55em; font-weight: 400; line-height: 1.26; color: var(--tinta); }
.nota { margin: 1.1em 0 0; font-size: 2.95em; line-height: 1.38; color: var(--suave); }
.nota em { display: block; margin-top: 0.5em; }

.regla { margin: 5em 0 0; font-size: 3.3em; line-height: 1.42; color: var(--cuerpo); }
.regla strong { font-weight: 500; color: var(--tinta); }

.pie { display: flex; justify-content: space-between; gap: 2em; margin-top: auto; padding-top: 3.2em; border-top: 1px solid var(--linea); font-size: 2.25em; font-weight: 500; letter-spacing: 0.2em; text-transform: uppercase; color: var(--suave); }
.pie span:last-child { color: var(--tinta); }

@media print {
	html, body { background: var(--fondo, #fff); }
	.barra { display: none; }
	.pliego { margin: 0; }
}
</style>
</head>
<body>
<div class="barra">
		<?php foreach ( $switch as $param => $choices ) : ?>
	<div class="barra__grupo">
			<?php foreach ( $choices as $value => $label ) : ?>
		<a href="<?php echo esc_url( add_query_arg( array_merge( $now, array( $param => $value ) ), $self ) ); ?>" aria-current="<?php echo esc_attr( $now[ $param ] === $value ? 'true' : 'false' ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</div>
	<?php endforeach; ?>
	<button type="button" onclick="window.print()"><?php esc_html_e( 'Imprimir', 'haramara-core' ); ?></button>
	<p class="barra__nota">
		<?php
		echo esc_html(
			'media' === $format
				? __( 'Hoja carta horizontal con dos volantes: corta por las marcas del centro. Imprime sin márgenes y al 100 %.', 'haramara-core' )
				: __( 'Hoja carta vertical con un volante. Imprime sin márgenes y al 100 %.', 'haramara-core' )
		);
		echo ' ';
		echo esc_html(
			'noche' === $tone
				? __( 'El tono oscuro luce mejor en imprenta; activa «Gráficos de fondo» si tu navegador lo pide.', 'haramara-core' )
				: __( 'El tono claro gasta poca tinta y sale bien en cualquier impresora.', 'haramara-core' )
		);
		?>
	</p>
</div>
<main class="pliego pliego--<?php echo esc_attr( $format ); ?> pliego--<?php echo esc_attr( $tone ); ?>">
		<?php
		for ( $i = 0; $i < $copies; $i++ ) {
			$this->flyer( $tone );
		}
		?>
</main>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * One flyer. Printed twice on a `media` sheet.
	 *
	 * @param string $tone `noche` or `papel`: the QR is drawn in that tone's ink.
	 */
	private function flyer( string $tone ): void {
		$rules    = Options::loyalty();
		$page_url = Members::page_url();
		$shown    = (string) preg_replace( '#^https?://#', '', untrailingslashit( $page_url ) );
		$seal     = is_readable( get_theme_file_path( 'assets/images/logo-haramara.webp' ) )
			? get_theme_file_uri( 'assets/images/logo-haramara.webp' )
			: '';
		// A card three visits in: enough lit to read as "they light up".
		$lit = 3;
		?>
	<article class="volante">
		<h1 class="voz">Cada visita deja huella.</h1>
		<?php if ( '' !== $seal ) : ?>
		<ol class="sellos" aria-hidden="true">
			<?php for ( $n = 0; $n < 10; $n++ ) : ?>
			<li<?php echo $n < $lit ? ' class="on"' : ''; ?>><img src="<?php echo esc_url( $seal ); ?>" alt="" width="240" height="240"></li>
			<?php endfor; ?>
		</ol>
		<?php endif; ?>
		<hr class="filete">
		<div class="escanea">
			<div class="qr">
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built by QrCode from our own page URL.
				echo 'noche' === $tone ? QrCode::svg( $page_url, '#0d0c0a', '#efe8dc' ) : QrCode::svg( $page_url );
				?>
			</div>
			<div>
				<p class="paso">Escanea.<br>Crea tu tarjeta.<br>Muéstrala en barra.</p>
				<p class="nota">Sin app, sin cuenta.<em lang="en">Scan, get your card, show it at the bar. No app, no account.</em></p>
			</div>
		</div>
		<?php if ( $rules['goal'] > 0 && '' !== $rules['reward_es'] ) : ?>
		<p class="regla">
			<?php
			/* translators: %d: stamps needed for a reward. */
			echo esc_html( sprintf( __( 'Con %d sellos:', 'haramara-core' ), $rules['goal'] ) );
			?>
			<strong><?php echo esc_html( $rules['reward_es'] ); ?></strong><?php echo '' !== $rules['rule_es'] ? esc_html( ' · ' . $rules['rule_es'] ) : ''; ?>
		</p>
		<?php endif; ?>
		<footer class="pie">
			<span>Haramara Café</span>
			<span><?php echo esc_html( $shown ); ?></span>
		</footer>
	</article>
		<?php
	}

	// ---------------------------------------------------------------------
	// Data.
	// ---------------------------------------------------------------------

	/**
	 * Ledger rows for an action since a café-local timestamp.
	 *
	 * @param string $action stamp | redeem | undo.
	 * @param string $since  `Y-m-d H:i:s`, café-local like the ledger itself.
	 */
	private function count_actions( string $action, string $since ): int {
		global $wpdb;
		$table = Members::log_table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom ledger table.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE action = %s AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a constant.
				$action,
				$since
			)
		);
	}
}
