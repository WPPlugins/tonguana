<?php
/**
 * WooCommerce integration bootstrap.
 *
 * @package Tonguana
 */

namespace Tonguana\WooCommerce;

use Tonguana\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the WooCommerce features when WooCommerce is active.
 */
final class Integration {

	/**
	 * Product translations.
	 *
	 * @var Products|null
	 */
	private $products = null;

	/**
	 * Orders.
	 *
	 * @var Orders|null
	 */
	private $orders = null;

	/**
	 * Registers the loader.
	 */
	public function register_hooks(): void {
		if ( did_action( 'woocommerce_loaded' ) ) {
			$this->load();
		} else {
			add_action( 'woocommerce_loaded', array( $this, 'load' ) );
		}
	}

	/**
	 * Creates and hooks the WooCommerce services.
	 */
	public function load(): void {
		if ( null !== $this->products ) {
			return;
		}
		$plugin         = Plugin::instance();
		$this->products = new Products( $plugin->languages(), $plugin->translations() );
		$this->orders   = new Orders( $plugin->languages(), $plugin->context() );
		$this->products->register_hooks();
		$this->orders->register_hooks();
		( new Attributes( $plugin->languages(), $plugin->context(), $plugin->strings() ) )->register_hooks();
		( new Shop( $plugin->languages(), $plugin->context(), $plugin->translations() ) )->register_hooks();
		if ( is_admin() ) {
			( new PagesAdmin( $plugin->languages(), $plugin->translations() ) )->register_hooks();
		}
	}

	/**
	 * Product translations (null until WooCommerce has loaded).
	 */
	public function products(): ?Products {
		return $this->products;
	}

	/**
	 * Orders (null until WooCommerce has loaded).
	 */
	public function orders(): ?Orders {
		return $this->orders;
	}
}
