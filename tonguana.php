<?php
/**
 * Plugin Name:       Tonguana
 * Plugin URI:        https://tonguana.com/
 * Description:       Multilingual pages, posts and WooCommerce products, with every translation kept in your own database and no per-word fees.
 * Version:           1.0.2
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Write & Grow
 * Author URI:        https://writeandgrow.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tonguana
 * Domain Path:       /languages
 * WC requires at least: 9.0
 *
 * @package Tonguana
 */

defined( 'ABSPATH' ) || exit;

// Already loaded: Tonguana Pro's copy loaded first.
if ( defined( 'TONGUANA_VERSION' ) ) {
	return;
}

// Tonguana Pro includes this plugin; when it is active, its copy runs.
require_once __DIR__ . '/src/standdown.php';
if ( ! defined( 'TONGUANA_BUNDLED' ) && tonguana_stands_down() ) {
	add_action(
		'admin_notices',
		static function () {
			if ( 'plugins' !== ( function_exists( 'get_current_screen' ) && get_current_screen() ? get_current_screen()->base : '' ) || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-info"><p>%s</p></div>',
				esc_html__( 'Tonguana Pro includes everything in Tonguana, so this copy is switched off. You can deactivate and delete it: your languages and translations stay.', 'tonguana' )
			);
		}
	);
	return;
}

define( 'TONGUANA_VERSION', '1.0.2' );
define( 'TONGUANA_FILE', __FILE__ );
// The file WordPress knows as the plugin: this one, or Tonguana Pro's when its copy runs.
if ( ! defined( 'TONGUANA_PLUGIN_FILE' ) ) {
	define( 'TONGUANA_PLUGIN_FILE', __FILE__ );
}
define( 'TONGUANA_DIR', plugin_dir_path( __FILE__ ) );
define( 'TONGUANA_MIN_PHP', '7.4' );
define( 'TONGUANA_MIN_WP', '6.9' );

if ( version_compare( PHP_VERSION, TONGUANA_MIN_PHP, '<' ) || version_compare( get_bloginfo( 'version' ), TONGUANA_MIN_WP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: minimum PHP version, 2: minimum WordPress version. */
						__( 'Tonguana needs PHP %1$s and WordPress %2$s or newer. It has not been loaded.', 'tonguana' ),
						TONGUANA_MIN_PHP,
						TONGUANA_MIN_WP
					)
				)
			);
		}
	);
	return;
}

require_once TONGUANA_DIR . 'src/autoload.php';
require_once TONGUANA_DIR . 'src/functions.php';

register_activation_hook( __FILE__, array( \Tonguana\Install\Installer::class, 'activate' ) );

\Tonguana\Plugin::instance()->boot();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\Tonguana\Cli\Command::register();
}
