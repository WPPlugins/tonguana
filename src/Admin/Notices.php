<?php
/**
 * Where Tonguana's admin-wide notices appear, and dismissing them.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Notices about the plugin as a whole (set-up, conflicts) appear only on
 * the Dashboard, the Plugins screen and Tonguana's own screens, and each
 * user can dismiss them. A dismissed notice still shows on Tonguana's own
 * screens when the notice says so, because that is where it is acted on.
 */
final class Notices {

	/**
	 * User meta holding dismissed notice keys.
	 */
	const META = 'tonguana_dismissed_notices';

	/**
	 * The admin-post action that dismisses a notice.
	 */
	const ACTION = 'tonguana_dismiss_notice';

	/**
	 * Registers the dismiss handler.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_dismiss' ) );
	}

	/**
	 * Whether the current screen is one of Tonguana's.
	 */
	public static function on_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && false !== strpos( (string) $screen->id, 'tonguana' );
	}

	/**
	 * Whether a plugin-wide notice may show on the current screen.
	 */
	public static function on_allowed_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && ( in_array( $screen->base, array( 'dashboard', 'plugins' ), true ) || self::on_own_screen() );
	}

	/**
	 * Whether the current user dismissed a notice.
	 *
	 * @param string $key Notice key.
	 */
	public static function is_dismissed( string $key ): bool {
		$dismissed = get_user_meta( get_current_user_id(), self::META, true );
		return is_array( $dismissed ) && in_array( $key, $dismissed, true );
	}

	/**
	 * A "Dismiss" link for a notice.
	 *
	 * @param string $key Notice key.
	 */
	public static function dismiss_link( string $key ): string {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'notice' => $key,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $key
		);
		return sprintf( ' <a href="%s" class="tonguana-dismiss">%s</a>', esc_url( $url ), esc_html__( 'Dismiss', 'tonguana' ) );
	}

	/**
	 * Records a dismissal and goes back.
	 */
	public static function handle_dismiss(): void {
		$key = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified just below.
		check_admin_referer( self::ACTION . '_' . $key );
		self::dismiss( $key );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Remembers that the current user dismissed a notice.
	 *
	 * @param string $key Notice key.
	 */
	public static function dismiss( string $key ): void {
		if ( '' === $key || ! is_user_logged_in() ) {
			return;
		}
		$dismissed   = get_user_meta( get_current_user_id(), self::META, true );
		$dismissed   = is_array( $dismissed ) ? $dismissed : array();
		$dismissed[] = $key;
		update_user_meta( get_current_user_id(), self::META, array_values( array_unique( $dismissed ) ) );
	}
}
