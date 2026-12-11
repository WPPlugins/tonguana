<?php
/**
 * Standing down for Tonguana Pro.
 *
 * Tonguana Pro includes this plugin. When both are active, Pro's copy
 * runs and this one does nothing, so the code is never loaded twice. Both
 * use the same data, so nothing is lost by switching either way.
 *
 * Loaded before the autoloader; also loaded by Pro's copy, hence the guard.
 *
 * @package Tonguana
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tonguana_pro_includes_core' ) ) {
	/**
	 * Whether an active Tonguana Pro brings its own copy of this
	 * plugin. Pure: the caller passes the active plugins and a file check.
	 *
	 * A Pro without its copy (a development checkout) relies on this plugin
	 * instead, so this plugin keeps running.
	 *
	 * @param string[] $active   Active plugins (option active_plugins).
	 * @param string[] $sitewide Network-active plugins (keys of active_sitewide_plugins).
	 * @param callable $exists   Checks a path relative to the plugins folder.
	 */
	function tonguana_pro_includes_core( array $active, array $sitewide, callable $exists ): bool {
		foreach ( array_merge( $active, $sitewide ) as $plugin ) {
			$plugin = (string) $plugin;
			if ( 'tonguana-pro.php' === basename( $plugin ) && $exists( dirname( $plugin ) . '/core/tonguana.php' ) ) {
				return true;
			}
		}
		return false;
	}
}//end if

if ( ! function_exists( 'tonguana_stands_down' ) ) {
	/**
	 * Whether this copy should stand down because Pro runs its own.
	 */
	function tonguana_stands_down(): bool {
		$sitewide = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		return tonguana_pro_includes_core(
			(array) get_option( 'active_plugins', array() ),
			$sitewide,
			static function ( $relative ) {
				return is_readable( WP_PLUGIN_DIR . '/' . $relative );
			}
		);
	}
}
