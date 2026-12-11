<?php
/**
 * Removes all plugin data when the plugin is deleted.
 *
 * @package Tonguana
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Tonguana Pro includes this plugin and uses the same data: while it is
// installed, deleting this copy must not delete the languages and translations.
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
foreach ( array_keys( get_plugins() ) as $tonguana_plugin ) {
	if ( 'tonguana-pro.php' === basename( $tonguana_plugin ) ) {
		return;
	}
}

define( 'TONGUANA_FILE', __DIR__ . '/tonguana.php' );
require_once __DIR__ . '/src/autoload.php';

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $tonguana_site_id ) {
		switch_to_blog( (int) $tonguana_site_id );
		\Tonguana\Install\Installer::uninstall_site();
		restore_current_blog();
	}
} else {
	\Tonguana\Install\Installer::uninstall_site();
}
