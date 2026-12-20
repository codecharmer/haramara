<?php
/**
 * Lealtad — the loyalty program's operations screen.
 *
 * Haramara → Lealtad. Three jobs, in the order the bar needs them:
 *
 *  - Barra: look a card up (paste its code or link, or scan it with the camera
 *    where the browser can read QR codes) and stamp / redeem it. The usual
 *    path needs none of this — scanning the guest's QR with any phone camera
 *    opens the card page with the same controls, and the POS has its own
 *    Lealtad tab — but this screen is the fallback that always works.
 *  - Estado: the reward rule in force and whether Apple Wallet and Google
 *    Wallet are live.
 *  - Cartel: the QR poster for the bar, as a print-ready page of its own.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Admin;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Loyalty\GoogleWallet;
use Haramara\Core\Loyalty\Members;
use Haramara\Core\Loyalty\WalletPass;
use Haramara\Core\Loyalty\WalletWebService;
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

	/**
	 * Hook the menu, the screen script, and the poster page.
	 */
	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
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
		$ver = defined( 'HARAMARA_CORE_VERSION' ) ? HARAMARA_CORE_VERSION : '1.4.0';

		wp_enqueue_script( self::HANDLE, $url . 'assets/js/admin-loyalty.js', array(), $ver, true );
		wp_localize_script(
			self::HANDLE,
			'haramaraLoyalty',
			array(
				'rest'    => esc_url_raw( rest_url( 'haramara/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'strings' => array(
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
			<p class="haramara-subtitle"><?php esc_html_e( 'Tarjetas de sellos, barra y el cartel con el QR.', 'haramara-core' ); ?></p>

			<div class="haramara-cards">
				<?php
				$this->stat_card( (string) Members::count(), __( 'Tarjetas creadas', 'haramara-core' ), 'dashicons-id' );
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

				<section class="haramara-panel haramara-panel--wide">
					<h2 class="haramara-panel__title"><?php esc_html_e( 'Cartel para la barra', 'haramara-core' ); ?></h2>
					<div class="haramara-loyalty__poster">
						<div class="haramara-loyalty__poster-qr">
							<?php
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built by QrCode from our own page URL.
							echo QrCode::svg( $page_url );
							?>
						</div>
						<div>
							<p><?php esc_html_e( 'Este QR lleva a la página donde cada cliente crea su tarjeta y la agrega a su Wallet. Imprime el cartel y ponlo junto a la caja.', 'haramara-core' ); ?></p>
							<p><code><?php echo esc_html( $page_url ); ?></code></p>
							<p><a class="button button-primary" href="<?php echo esc_url( $poster_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Abrir el cartel para imprimir', 'haramara-core' ); ?></a></p>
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
	// Poster.
	// ---------------------------------------------------------------------

	/**
	 * The bar poster as a standalone, print-ready page (admin-post, staff only).
	 *
	 * Drawn for paper, not for the screen: a white sheet with ink-dark type
	 * and a black QR prints the same on any printer, with or without the
	 * browser's "background graphics" option. The only promise on it is the
	 * owner's own rule, and only once one is set.
	 */
	public function render_poster(): void {
		if ( ! current_user_can( Activator::CAP ) ) {
			wp_die( esc_html__( 'No tienes permiso para ver esta página.', 'haramara-core' ), '', array( 'response' => 403 ) );
		}

		$rules    = Options::loyalty();
		$page_url = Members::page_url();
		$shown    = (string) preg_replace( '#^https?://#', '', untrailingslashit( $page_url ) );
		$fonts    = trailingslashit( get_theme_file_uri( 'assets/fonts' ) );
		$seal     = get_theme_file_uri( 'assets/images/logo-haramara.webp' );
		$has_seal = is_readable( get_theme_file_path( 'assets/images/logo-haramara.webp' ) );

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php esc_html_e( 'Cartel de Lealtad Haramara', 'haramara-core' ); ?></title>
<style>
@font-face { font-family: "Italiana"; src: url("<?php echo esc_url( $fonts . 'Italiana-Regular.woff2' ); ?>") format("woff2"); font-display: block; }
@font-face { font-family: "Petrona"; src: url("<?php echo esc_url( $fonts . 'Petrona-Roman.woff2' ); ?>") format("woff2"); font-weight: 100 900; font-display: block; }
@font-face { font-family: "Petrona"; src: url("<?php echo esc_url( $fonts . 'Petrona-Italic.woff2' ); ?>") format("woff2"); font-weight: 100 900; font-style: italic; font-display: block; }
@page { size: letter portrait; margin: 0; }
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #e9e4da; color: #0d0c0a; }
body { font-family: "Petrona", Georgia, "Times New Roman", serif; font-weight: 380; }
.barra { display: flex; gap: 12px; align-items: center; justify-content: center; padding: 14px; font-family: -apple-system, "Segoe UI", sans-serif; font-size: 14px; }
.barra button { font: inherit; padding: 8px 18px; border: 1px solid #0d0c0a; background: #0d0c0a; color: #fff; cursor: pointer; }
.hoja { width: 8.5in; min-height: 11in; margin: 0 auto 24px; background: #fff; padding: 0.9in 0.95in 0.8in; display: flex; flex-direction: column; align-items: center; text-align: center; }
.sello { width: 1.05in; height: 1.05in; border-radius: 50%; object-fit: cover; }
.voz { font-family: "Italiana", "Times New Roman", serif; font-size: 44pt; line-height: 1.08; letter-spacing: 0.015em; margin: 0.42in 0 0; max-width: 11ch; text-wrap: balance; }
.filete { width: 100%; border: 0; border-top: 1px solid #0d0c0a; margin: 0.4in 0 0; }
.qr { width: 3.7in; height: 3.7in; margin: 0.42in 0 0; }
.qr svg { display: block; width: 100%; height: 100%; }
.paso { font-size: 17pt; line-height: 1.4; margin: 0.36in 0 0; max-width: 24ch; text-wrap: balance; }
.step { font-size: 12.5pt; font-style: italic; line-height: 1.4; margin: 0.1in 0 0; color: #3b352d; max-width: 34ch; text-wrap: balance; }
.regla { font-size: 13pt; line-height: 1.45; margin: 0.26in 0 0; max-width: 34ch; }
.regla strong { font-weight: 500; }
.pie { margin-top: auto; padding-top: 0.34in; width: 100%; }
.pie p { margin: 0.16in 0 0; font-size: 10.5pt; font-weight: 500; letter-spacing: 0.2em; text-transform: uppercase; }
@media print {
	html, body { background: #fff; }
	.barra { display: none; }
	.hoja { margin: 0; width: auto; min-height: 11in; }
}
</style>
</head>
<body>
<div class="barra">
	<span><?php esc_html_e( 'Cartel tamaño carta. Para un tamaño menor, cambia la escala al imprimir.', 'haramara-core' ); ?></span>
	<button type="button" onclick="window.print()"><?php esc_html_e( 'Imprimir', 'haramara-core' ); ?></button>
</div>
<main class="hoja">
		<?php if ( $has_seal ) : ?>
	<img class="sello" src="<?php echo esc_url( $seal ); ?>" alt="Haramara" width="202" height="202">
	<?php endif; ?>
	<h1 class="voz">Cada visita deja huella.</h1>
	<hr class="filete">
	<div class="qr">
		<?php
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built by QrCode from our own page URL.
		echo QrCode::svg( $page_url );
		?>
	</div>
	<p class="paso">Escanea con la cámara y crea tu tarjeta de Lealtad Haramara.</p>
	<p class="step" lang="en">Scan with your camera to get your Haramara loyalty card. No app, no account.</p>
		<?php if ( $rules['goal'] > 0 && '' !== $rules['reward_es'] ) : ?>
	<p class="regla">
			<?php
			/* translators: %d: stamps needed for a reward. */
			echo esc_html( sprintf( __( 'Con %d sellos:', 'haramara-core' ), $rules['goal'] ) );
			?>
		<strong><?php echo esc_html( $rules['reward_es'] ); ?></strong><?php echo '' !== $rules['rule_es'] ? esc_html( ' · ' . $rules['rule_es'] ) : ''; ?>
	</p>
	<?php endif; ?>
	<div class="pie">
		<hr class="filete" style="margin:0">
		<p><?php echo esc_html( $shown ); ?></p>
	</div>
</main>
</body>
</html>
		<?php
		exit;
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
