<?php
/**
 * The web loyalty card — `[haramara_lealtad]`.
 *
 * The card the customer app renders in its Lealtad tab also lives on the web
 * (`/lealtad`, `/en/lealtad`): it is where the QR poster at the bar sends a
 * guest, so nothing has to be installed. This class owns the two server-side
 * pieces the page needs beyond the Members routes:
 *
 *  - The shortcode: an empty, IDENTICAL-FOR-EVERYONE shell plus the script.
 *    Production sits behind a proxy cache, so nothing personal may ever be
 *    rendered into the HTML — the card is drawn in the browser from the
 *    token-authenticated, no-store REST routes (Members).
 *  - The bar hand-off: when a team member scans a card QR with a phone camera
 *    they land on this page. `haramara_staff_session` (admin-ajax,
 *    cookie-authenticated) tells the script they are staff and hands it the
 *    REST nonce, which unlocks the stamp / redeem controls for the scanned
 *    card. Asked for over AJAX — never inlined — so it works even when the
 *    page itself came from the cache.
 *
 * The facts that can change without a deploy (Apple / Google Wallet
 * configured?, the reward rule) come from `GET /app/config` (Rest\AppRoutes),
 * not from the page.
 *
 * Presentation is the theme's (assets/css/theme.css, `.hm-tarjeta`); this
 * plugin ships markup hooks and behaviour only.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Loyalty;

use Haramara\Core\Contracts\Bootable;
use Haramara\Core\I18n\SiteLanguage;
use Haramara\Core\Setup\Activator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode and staff-session probe for the web card.
 */
final class CardPage implements Bootable {

	private const NS = 'haramara/v1';

	public const SHORTCODE = 'haramara_lealtad';

	private const HANDLE = 'haramara-loyalty';

	private const STAFF_ACTION = 'haramara_staff_session';

	/**
	 * Hook the shortcode and the staff probe.
	 */
	public function boot(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::STAFF_ACTION, array( $this, 'ajax_staff_session' ) );
		add_action( 'wp_ajax_nopriv_' . self::STAFF_ACTION, array( $this, 'ajax_staff_session' ) );
	}

	/**
	 * Tell the card script whether the visitor is staff. Answers `staff:false`
	 * for everyone else — no error, nothing to probe.
	 */
	public function ajax_staff_session(): void {
		nocache_headers();

		if ( ! current_user_can( Activator::CAP ) ) {
			wp_send_json_success( array( 'staff' => false ) );
		}

		wp_send_json_success(
			array(
				'staff' => true,
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'name'  => wp_get_current_user()->display_name,
			)
		);
	}

	/**
	 * Shortcode output: the card shell. Everything else is drawn client-side.
	 */
	public function render(): string {
		$lang = 'en' === SiteLanguage::current() ? 'en' : 'es';

		$this->enqueue( $lang );

		$nojs    = 'en' === $lang
			? 'Your loyalty card needs JavaScript to load. You can also ask for your stamp at the bar.'
			: 'Tu tarjeta de lealtad necesita JavaScript para cargar. También puedes pedir tu sello en barra.';
		$loading = 'en' === $lang ? 'Getting your card ready…' : 'Preparando tu tarjeta…';

		return sprintf(
			'<div class="hm-tarjeta" data-hm-loyalty data-lang="%1$s"><noscript><p class="hm-tarjeta__nota">%2$s</p></noscript><p class="hm-tarjeta__nota" data-hm-loading aria-live="polite">%3$s</p></div>',
			esc_attr( $lang ),
			esc_html( $nojs ),
			esc_html( $loading )
		);
	}

	/**
	 * Enqueue the card script with its (non-personal) boot data.
	 *
	 * @param string $lang 'es' or 'en'.
	 */
	private function enqueue( string $lang ): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}

		$url  = defined( 'HARAMARA_CORE_URL' ) ? HARAMARA_CORE_URL : plugin_dir_url( dirname( __DIR__, 2 ) . '/haramara-core.php' );
		$ver  = defined( 'HARAMARA_CORE_VERSION' ) ? HARAMARA_CORE_VERSION : '1.6.0';
		$file = dirname( __DIR__, 2 ) . '/assets/js/loyalty.js';
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && is_readable( $file ) ) {
			$ver = (string) filemtime( $file );
		}

		wp_enqueue_script(
			self::HANDLE,
			$url . 'assets/js/loyalty.js',
			array(),
			$ver,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		// add_query_arg() drops the `=` of an empty value, and the script needs
		// a prefix it can append the return URL to.
		$login  = wp_login_url();
		$login .= ( str_contains( $login, '?' ) ? '&' : '?' ) . 'redirect_to=';

		// The brand seal the card's face is made of. It belongs to the theme;
		// without it the script draws plain rings instead.
		$seal = is_readable( get_theme_file_path( 'assets/images/logo-haramara.webp' ) )
			? get_theme_file_uri( 'assets/images/logo-haramara.webp' )
			: '';

		$boot = array(
			'rest'   => esc_url_raw( rest_url( self::NS . '/' ) ),
			'ajax'   => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'action' => self::STAFF_ACTION,
			// The script appends the (encoded) current URL, fragment included,
			// so a team member lands back on the card they scanned.
			'login'  => esc_url_raw( $login ),
			'cookie' => Members::COOKIE,
			'seal'   => esc_url_raw( $seal ),
			// Google's own button artwork for this language (see google_button()).
			'google' => self::google_button( $url, $lang ),
			'lang'   => $lang,
			'pages'  => array(
				'es' => esc_url_raw( Members::page_url( 'es' ) ),
				'en' => esc_url_raw( Members::page_url( 'en' ) ),
			),
			'i18n'   => self::strings( $lang ),
		);

		wp_add_inline_script( self::HANDLE, 'window.hmLoyalty = ' . wp_json_encode( $boot ) . ';', 'before' );
	}

	/**
	 * Google's official "Add to Google Wallet" button for a language, or null
	 * when the artwork is missing — the card then shows no button at all.
	 *
	 * Google's brand guidelines allow only its own artwork, in its own
	 * translation: no redrawn, recoloured or re-worded button. The files in
	 * `assets/wallet/google/` are Google's, byte for byte (the condensed
	 * badge: the one-line button is wider than a phone at its minimum height).
	 * https://developers.google.com/wallet/retail/loyalty-cards/resources/brand-guidelines
	 *
	 * @param string $plugin_url Plugin base URL.
	 * @param string $lang       'es' or 'en'.
	 * @return array{src:string,width:int,height:int}|null
	 */
	private static function google_button( string $plugin_url, string $lang ): ?array {
		// Spanish (Latin America) and English (United States), at the
		// artwork's own size.
		$button = 'en' === $lang
			? array( 'add-to-google-wallet-en-US.svg', 199 )
			: array( 'add-to-google-wallet-es-419.svg', 239 );

		$relative = 'assets/wallet/google/' . $button[0];
		if ( ! is_readable( trailingslashit( dirname( __DIR__, 2 ) ) . $relative ) ) {
			return null;
		}

		return array(
			'src'    => esc_url_raw( $plugin_url . $relative ),
			'width'  => $button[1],
			'height' => 55,
		);
	}

	/**
	 * Interface copy for the card script, in the page's language.
	 *
	 * Authored per language here rather than through the /en/ dictionary: the
	 * card is drawn by script after the page's translation pass has run, so
	 * the dictionary never sees it. Copy rules (PRODUCT.md): never promise a
	 * reward or what earns a stamp; those lines come from the owner's settings.
	 *
	 * @param string $lang 'es' or 'en'.
	 * @return array<string,string>
	 */
	private static function strings( string $lang ): array {
		$es = array(
			'loading'       => 'Preparando tu tarjeta…',
			'introBody'     => 'Tu tarjeta vive en este teléfono: sin cuenta, sin contraseña, sin apps.',
			'create'        => 'Crear mi tarjeta',
			'creating'      => 'Creando tu tarjeta…',
			'cardTitle'     => 'Tu tarjeta',
			'qrAlt'         => 'Código QR de tu tarjeta de lealtad',
			'qrHint'        => 'Muéstralo en barra al pagar.',
			'stamps'        => 'Sellos',
			'stampsOf'      => '%1$s de %2$s',
			'sealsLabel'    => '%1$s de %2$s sellos encendidos',
			'redeemed'      => 'Recompensas canjeadas',
			'ready'         => 'Recompensas listas',
			'readyOne'      => 'Tienes una recompensa lista. Pídela en barra.',
			'readyMany'     => 'Tienes %s recompensas listas. Pídelas en barra.',
			'rewardWith'    => 'Con %s sellos',
			'stamped'       => 'Sello registrado. Gracias por venir.',
			'wallet'        => 'Agregar a Apple Wallet',
			'walletHint'    => 'En Wallet la tarjeta se actualiza sola con cada sello, y ahí te llegan los avisos de Haramara.',
			// Read aloud in place of Google's artwork, so it says what the
			// artwork says: its Latin American button names the product
			// "Billetera de Google". The lines around it do not name it at all.
			'gwallet'       => 'Agregar a la Billetera de Google',
			'gwalletHint'   => 'Ahí la tarjeta se actualiza sola con cada sello.',
			'gwalletError'  => 'No pudimos preparar tu pase. Inténtalo de nuevo en un momento.',
			'save'          => 'Guardar el enlace de mi tarjeta',
			'saveHint'      => 'Por si cambias de teléfono: abrirlo recupera tu tarjeta.',
			'copied'        => 'Enlace copiado.',
			'shareTitle'    => 'Mi tarjeta Haramara',
			'errorLoad'     => 'No pudimos cargar tu tarjeta. Revisa tu conexión e inténtalo de nuevo.',
			'errorCreate'   => 'No pudimos crear tu tarjeta. Inténtalo de nuevo en un momento.',
			'errorInvalid'  => 'Ese enlace de tarjeta no es válido.',
			'adoptTitle'    => '¿Recuperar esta tarjeta?',
			'adoptBody'     => 'Abriste el enlace de una tarjeta guardada. Sellos en esa tarjeta: %s.',
			'adoptReplace'  => 'Este teléfono ya tiene otra tarjeta: si recuperas esta, la otra deja de mostrarse aquí.',
			'adoptYes'      => 'Recuperar esta tarjeta',
			'adoptKeep'     => 'Conservar la mía',
			'adoptNo'       => 'No, gracias',
			'staffLogin'    => '¿Eres del equipo? Inicia sesión para poner sellos.',
			'retry'         => 'Reintentar',
			'restored'      => 'Tarjeta recuperada en este teléfono.',
			'staffTitle'    => 'Tarjeta escaneada',
			'staffAs'       => 'Sesión del equipo: %s',
			'staffStamp'    => 'Poner sello',
			'staffRedeem'   => 'Canjear recompensa',
			'staffUndo'     => 'Quitar un sello',
			'staffStamped'  => 'Sello registrado.',
			'staffRedeemed' => 'Recompensa canjeada.',
			'staffUndone'   => 'Se quitó un sello.',
			'staffError'    => 'No se pudo completar la acción.',
			'staffConfirm'  => '¿Canjear una recompensa de esta tarjeta?',
			'working'       => 'Un momento…',
		);

		if ( 'en' !== $lang ) {
			return $es;
		}

		return array(
			'loading'       => 'Getting your card ready…',
			'introBody'     => 'Your card lives on this phone: no account, no password, no app.',
			'create'        => 'Create my card',
			'creating'      => 'Creating your card…',
			'cardTitle'     => 'Your card',
			'qrAlt'         => 'QR code of your loyalty card',
			'qrHint'        => 'Show it at the bar when you pay.',
			'stamps'        => 'Stamps',
			'stampsOf'      => '%1$s of %2$s',
			'sealsLabel'    => '%1$s of %2$s seals lit',
			'redeemed'      => 'Rewards redeemed',
			'ready'         => 'Rewards ready',
			'readyOne'      => 'You have a reward ready. Ask for it at the bar.',
			'readyMany'     => 'You have %s rewards ready. Ask for them at the bar.',
			'rewardWith'    => 'With %s stamps',
			'stamped'       => 'Stamp added. Thank you for coming.',
			'wallet'        => 'Add to Apple Wallet',
			'walletHint'    => 'In Wallet the card updates itself with every stamp, and Haramara\'s notices reach you there.',
			'gwallet'       => 'Add to Google Wallet',
			'gwalletHint'   => 'In Google Wallet the card updates itself with every stamp.',
			'gwalletError'  => 'We could not get your pass ready. Please try again in a moment.',
			'save'          => 'Save my card link',
			'saveHint'      => 'In case you change phones: opening it brings your card back.',
			'copied'        => 'Link copied.',
			'shareTitle'    => 'My Haramara card',
			'errorLoad'     => 'We could not load your card. Check your connection and try again.',
			'errorCreate'   => 'We could not create your card. Please try again in a moment.',
			'errorInvalid'  => 'That card link is not valid.',
			'adoptTitle'    => 'Restore this card?',
			'adoptBody'     => 'You opened the link of a saved card. Stamps on that card: %s.',
			'adoptReplace'  => 'This phone already has a different card: restoring this one replaces it here.',
			'adoptYes'      => 'Restore this card',
			'adoptKeep'     => 'Keep mine',
			'adoptNo'       => 'No, thanks',
			'staffLogin'    => 'On the team? Sign in to add stamps.',
			'retry'         => 'Try again',
			'restored'      => 'Card restored on this phone.',
			'staffTitle'    => 'Scanned card',
			'staffAs'       => 'Team session: %s',
			'staffStamp'    => 'Add stamp',
			'staffRedeem'   => 'Redeem reward',
			'staffUndo'     => 'Remove a stamp',
			'staffStamped'  => 'Stamp added.',
			'staffRedeemed' => 'Reward redeemed.',
			'staffUndone'   => 'A stamp was removed.',
			'staffError'    => 'The action could not be completed.',
			'staffConfirm'  => 'Redeem one reward from this card?',
			'working'       => 'One moment…',
		);
	}
}
