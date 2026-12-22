<?php
/**
 * The bar's account: a login that only reaches Tarjetas y avisos.
 *
 * The bar keeps one tablet open on wp-admin → Tarjetas y avisos all day. That
 * tablet should not hold the owner's login, so this adds a role, «Equipo de
 * barra», whose accounts:
 *
 *  - can stamp, redeem and send notices (capability CAP), and nothing else in
 *    wp-admin: every other screen sends them back to Tarjetas y avisos, and
 *    the menu and the toolbar are trimmed to match;
 *  - cannot change themselves. The login sits on a shared device, so its
 *    password, its email and its application passwords are the owner's to
 *    set (Usuarios), not whoever is holding the tablet;
 *  - stay signed in on the device. WordPress closes a session after two days
 *    (fourteen with «Recuérdame») whether it is used or not; an account of
 *    this role gets SESSION_LIFE instead, counted again from each day the
 *    screen is used, so a tablet in daily use is never asked to sign in and a
 *    lost or retired one lapses on its own. Other accounts keep WordPress's
 *    lifetimes: only the account that can do the least holds the long one.
 *
 * Ending a session by hand stays what it is in WordPress: Usuarios → the
 * account → «Cerrar sesión en todos los sitios», or a new password.
 *
 * @package Haramara\Core
 */

declare( strict_types=1 );

namespace Haramara\Core\Staff;

use Haramara\Core\Admin\LoyaltyDesk;
use Haramara\Core\Contracts\Bootable;
use Haramara\Core\Setup\Activator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Role, confinement and session of the bar's account.
 */
final class BarAccount implements Bootable {

	/** The role, as wp-admin → Usuarios lists it. */
	public const ROLE = 'haramara_bar';

	/** May use Tarjetas y avisos (Activator::CAP holders may too). */
	public const CAP = 'haramara_loyalty_desk';

	/** Seconds a bar account stays signed in after the last day it was used. */
	public const SESSION_LIFE = 30 * 86400;

	/** Session key that says this device already holds the long-lived cookie. */
	private const KEPT = 'haramara_kept';

	/**
	 * Hook the session length, the confinement and the trimmed chrome.
	 */
	public function boot(): void {
		add_filter( 'auth_cookie_expiration', array( $this, 'session_length' ), 10, 2 );
		add_filter( 'login_redirect', array( $this, 'land_on_desk' ), 20, 3 );
		add_filter( 'map_meta_cap', array( $this, 'lock_own_account' ), 10, 4 );
		add_action( 'admin_init', array( $this, 'confine' ), 1 );
		add_action( 'admin_page_access_denied', array( $this, 'back_to_desk' ) );
		add_action( 'admin_menu', array( $this, 'trim_menu' ), 999 );
		// After WordPress adds the account's own item (priority 9991).
		add_action( 'admin_bar_menu', array( $this, 'trim_toolbar' ), PHP_INT_MAX );
	}

	// ---------------------------------------------------------------------
	// Who.
	// ---------------------------------------------------------------------

	/**
	 * Create the role. Safe to call again: an existing role is left as is.
	 */
	public static function install_role(): void {
		if ( null !== get_role( self::ROLE ) ) {
			return;
		}

		add_role(
			self::ROLE,
			'Equipo de barra',
			array(
				'read'                 => true,
				// WooCommerce turns away from wp-admin anyone without this.
				'view_admin_dashboard' => true,
				self::CAP              => true,
			)
		);
	}

	/**
	 * Whether the signed-in account may stamp cards and send notices.
	 */
	public static function allowed(): bool {
		return current_user_can( Activator::CAP ) || current_user_can( self::CAP );
	}

	/**
	 * Whether an account is a bar account and nothing more.
	 *
	 * An account that also runs the house (Activator::CAP) is not confined and
	 * keeps WordPress's own session length.
	 *
	 * @param \WP_User|null $user Account to test; the signed-in one when null.
	 */
	public static function is_bar_account( ?\WP_User $user = null ): bool {
		$user = $user ?? wp_get_current_user();

		return $user->exists()
			&& in_array( self::ROLE, (array) $user->roles, true )
			&& ! $user->has_cap( Activator::CAP );
	}

	/**
	 * A bar account may not edit itself.
	 *
	 * WordPress lets every account change its own password and email and
	 * issue itself application passwords (all of them the `edit_user`
	 * permission on its own id), from Perfil or straight through the REST
	 * API. On a login left open at the bar that would let anyone holding the
	 * tablet take the account elsewhere.
	 *
	 * @param string[]|mixed $caps    Capabilities WordPress would ask for.
	 * @param string|mixed   $cap     Permission being checked.
	 * @param int|mixed      $user_id Account being checked.
	 * @param mixed[]|mixed  $args    The object of the permission.
	 * @return string[]|mixed
	 */
	public function lock_own_account( $caps, $cap, $user_id, $args ) {
		if ( 'edit_user' !== $cap || ! is_array( $args ) || (int) ( $args[0] ?? 0 ) !== (int) $user_id ) {
			return $caps;
		}

		$user = get_userdata( (int) $user_id );

		return $user instanceof \WP_User && self::is_bar_account( $user ) ? array( 'do_not_allow' ) : $caps;
	}

	// ---------------------------------------------------------------------
	// Staying signed in.
	// ---------------------------------------------------------------------

	/**
	 * How long a bar account's login lasts.
	 *
	 * @param int|mixed $length  Seconds WordPress would give.
	 * @param int|mixed $user_id Account signing in.
	 */
	public function session_length( $length, $user_id ): int {
		$user = get_userdata( (int) $user_id );

		return $user instanceof \WP_User && self::is_bar_account( $user ) ? self::SESSION_LIFE : (int) $length;
	}

	/**
	 * Count the bar account's session again from today.
	 *
	 * Called when Tarjetas y avisos loads and each time the open screen checks
	 * in. Works at most once a day per device, and keeps the device's session
	 * (same token), so nothing the open page holds stops working. The first
	 * call after a login also turns a browser-session cookie («Recuérdame» left
	 * unticked) into one that survives closing the browser.
	 */
	public static function keep_signed_in(): void {
		$user = wp_get_current_user();
		if ( headers_sent() || ! self::is_bar_account( $user ) ) {
			return;
		}

		$token = wp_get_session_token();
		if ( '' === $token ) {
			return;
		}

		$sessions = \WP_Session_Tokens::get_instance( $user->ID );
		$session  = $sessions->get( $token );
		if ( ! is_array( $session ) ) {
			return;
		}

		$left = (int) ( $session['expiration'] ?? 0 ) - time();
		if ( ! empty( $session[ self::KEPT ] ) && $left > self::SESSION_LIFE - 86400 ) {
			return;
		}

		$session['expiration'] = time() + self::SESSION_LIFE;
		$session[ self::KEPT ] = 1;
		$sessions->update( $token, $session );

		wp_set_auth_cookie( $user->ID, true, '', $token );
	}

	// ---------------------------------------------------------------------
	// One screen only.
	// ---------------------------------------------------------------------

	/**
	 * After signing in, a bar account lands on its screen.
	 *
	 * @param string|mixed             $redirect_to Where WordPress would go.
	 * @param string|mixed             $requested   Where the login asked to go.
	 * @param \WP_User|\WP_Error|mixed $user        Who signed in.
	 */
	public function land_on_desk( $redirect_to, $requested, $user ): string {
		unset( $requested );

		return $user instanceof \WP_User && self::is_bar_account( $user ) ? LoyaltyDesk::url() : (string) $redirect_to;
	}

	/**
	 * Any other wp-admin screen sends a bar account back to its own.
	 *
	 * Background requests and form posts pass: each checks its own permission.
	 */
	public function confine(): void {
		if ( wp_doing_ajax() || ! self::is_bar_account() ) {
			return;
		}

		global $pagenow;
		if ( 'admin-post.php' === $pagenow ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads which screen was asked for; changes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( 'admin.php' === $pagenow && LoyaltyDesk::SLUG === $page ) {
			self::keep_signed_in();
			return;
		}

		wp_safe_redirect( LoyaltyDesk::url() );
		exit;
	}

	/**
	 * A screen WordPress itself refuses (it does so before `admin_init`)
	 * would leave a bar account on an error page with no way on.
	 */
	public function back_to_desk(): void {
		if ( ! self::is_bar_account() ) {
			return;
		}

		wp_safe_redirect( LoyaltyDesk::url() );
		exit;
	}

	/**
	 * Escritorio and Perfil would only bounce: take them off the menu. And
	 * «WordPress x.y is available, notify the administrator» is not news the
	 * bar can act on.
	 */
	public function trim_menu(): void {
		if ( ! self::is_bar_account() ) {
			return;
		}

		remove_menu_page( 'index.php' );
		remove_menu_page( 'profile.php' );

		remove_action( 'admin_notices', 'update_nag', 3 );
		remove_action( 'admin_notices', 'maintenance_nag', 10 );
	}

	/**
	 * Leave the toolbar with the account's name and «Salir».
	 *
	 * @param \WP_Admin_Bar $bar The toolbar.
	 */
	public function trim_toolbar( \WP_Admin_Bar $bar ): void {
		if ( ! self::is_bar_account() ) {
			return;
		}

		foreach ( array( 'wp-logo', 'site-name', 'comments', 'new-content', 'updates', 'search', 'command-palette', 'edit-profile' ) as $node ) {
			$bar->remove_node( $node );
		}

		// The name stays as the way to «Salir», without leading to Perfil.
		foreach ( array( 'my-account', 'user-info' ) as $node ) {
			if ( $bar->get_node( $node ) ) {
				$bar->add_node(
					array(
						'id'   => $node,
						'href' => '',
					)
				);
			}
		}
	}
}
