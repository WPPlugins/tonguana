<?php
/**
 * Shop pages, cart and product lists per language.
 *
 * @package Tonguana
 */

namespace Tonguana\WooCommerce;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * - WooCommerce pages (shop, cart, checkout, my account, terms) resolve to
 *   their translation in the current language.
 * - Cart items switch to the current language's version of each product, so
 *   a shopper who changes language sees the cart in that language. Stock is
 *   shared, so it is the same purchase.
 * - Related products show each product in the current language, once.
 */
final class Shop {

	const PAGES = array( 'shop', 'cart', 'checkout', 'myaccount', 'terms', 'refund_returns' );

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param LanguageContext       $context      Context.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, LanguageContext $context, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->context      = $context;
		$this->translations = $translations;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		foreach ( self::PAGES as $page ) {
			add_filter( "woocommerce_get_{$page}_page_id", array( $this, 'page_id' ) );
		}
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'cart_item' ), 20, 1 );
		add_filter( 'woocommerce_related_products', array( $this, 'related_products' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_permalink', array( $this, 'cart_item_permalink' ), 10, 2 );
	}

	/**
	 * A WooCommerce page's translation in the current language.
	 *
	 * @param mixed $page_id Page id from the settings.
	 * @return mixed
	 */
	public function page_id( $page_id ) {
		$lang = $this->context->query_language();
		if ( ! $lang || (int) $page_id <= 0 ) {
			return $page_id;
		}
		$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $page_id, $lang );
		return $translated && 'publish' === get_post_status( $translated ) ? $translated : $page_id;
	}

	/**
	 * Switches a cart item to the current language's product and variation.
	 *
	 * @param array $item Cart item (with 'data' set to the product).
	 * @return array
	 */
	public function cart_item( $item ) {
		$lang = $this->context->query_language();
		if ( ! $lang || ! is_array( $item ) || empty( $item['product_id'] ) ) {
			return $item;
		}
		$product_id   = (int) $item['product_id'];
		$variation_id = empty( $item['variation_id'] ) ? 0 : (int) $item['variation_id'];

		$new_product   = $this->translations->get_translation( TranslationRepository::TYPE_POST, $product_id, $lang );
		$new_variation = $variation_id ? $this->translations->get_translation( TranslationRepository::TYPE_POST, $variation_id, $lang ) : 0;
		if ( ! $new_product || ( $new_product === $product_id && ( ! $variation_id || $new_variation === $variation_id ) ) ) {
			return $item;
		}
		if ( $variation_id && ! $new_variation ) {
			return $item;
			// The variation has no counterpart yet: keep the original.
		}
		$product = wc_get_product( $variation_id ? $new_variation : $new_product );
		if ( ! $product || ! $product->exists() || 'trash' === $product->get_status() ) {
			return $item;
		}
		$item['product_id'] = $new_product;
		$item['data']       = $product;
		if ( $variation_id ) {
			$item['variation_id'] = $new_variation;
			if ( $product instanceof \WC_Product_Variation ) {
				$selected = array();
				foreach ( $product->get_variation_attributes() as $key => $value ) {
					// "Any" attributes keep the shopper's choice.
					$selected[ $key ] = '' === $value && isset( $item['variation'][ $key ] ) ? $item['variation'][ $key ] : $value;
				}
				$item['variation'] = $selected;
			}
		}
		return $item;
	}

	/**
	 * Cart item links point at the product in the current language.
	 *
	 * @param string $url  Link.
	 * @param array  $item Cart item.
	 * @return string
	 */
	public function cart_item_permalink( $url, $item ) {
		if ( '' === (string) $url || empty( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
			return $url;
		}
		return (string) $item['data']->get_permalink( $item );
	}

	/**
	 * Related products in the current language, without the product's own translations.
	 *
	 * @param int[] $ids        Related product ids.
	 * @param int   $product_id Product being viewed.
	 * @return int[]
	 */
	public function related_products( $ids, $product_id ) {
		$lang = $this->context->query_language();
		if ( ! $lang || ! is_array( $ids ) ) {
			return $ids;
		}
		$own   = array_map( 'intval', $this->translations->get_translations( TranslationRepository::TYPE_POST, (int) $product_id ) );
		$own[] = (int) $product_id;
		$this->translations->prime( TranslationRepository::TYPE_POST, array_map( 'intval', $ids ) );
		$out = array();
		foreach ( $ids as $id ) {
			$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $id, $lang );
			$id         = $translated ? $translated : (int) $id;
			if ( ! in_array( $id, $own, true ) ) {
				$out[ $id ] = true;
			}
		}
		return array_keys( $out );
	}
}
