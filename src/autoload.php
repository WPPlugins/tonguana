<?php
/**
 * PSR-4 autoloader for the plugin's classes.
 *
 * The released plugin has no Composer runtime dependencies, so it ships this
 * small autoloader instead of vendor/autoload.php.
 *
 * @package Tonguana
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Tonguana\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);
