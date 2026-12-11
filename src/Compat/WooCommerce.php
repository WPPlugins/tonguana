<?php
/**
 * WooCommerce feature compatibility.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Declares compatibility with WooCommerce features.
 *
 * - custom_order_tables (HPOS): the plugin never reads or writes orders as
 *   posts. Order language (phase 2) will be stored through the WC_Order CRUD
 *   API, which works with both HPOS and legacy storage.
 * - cart_checkout_blocks: the plugin does not alter cart or checkout markup.
 */
final class WooCommerce {

	/**
	 * Registers hooks. Harmless when WooCommerce is not installed.
	 */
	public function register_hooks(): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
	}

	/**
	 * Declares feature compatibility.
	 */
	public function declare_compatibility(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature, TONGUANA_PLUGIN_FILE, true );
		}
	}
}
