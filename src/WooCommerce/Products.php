<?php
/**
 * Product translations: create, link variations, keep shared data in sync.
 *
 * @package Tonguana
 */

namespace Tonguana\WooCommerce;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Each language version of a product is its own WooCommerce product, linked
 * to the others. Variations are linked one to one across languages.
 *
 * Shared (kept identical in every language, whichever one is edited): SKU,
 * GTIN, prices and sale dates, tax, stock, weight and dimensions, shipping
 * class, images, linked products, categories and tags (mapped to their
 * translations), global attributes, and the variations themselves.
 *
 * Translated (per language): name, descriptions, slug, purchase note,
 * custom attribute names and values, variation descriptions, status.
 *
 * Structure (which attributes and variations exist, and each variation's
 * attribute values) belongs to the default-language product. Translations
 * follow it, with their own custom attribute names and values matched by
 * position. Prices, stock and other shared data sync from whichever
 * language was edited.
 */
final class Products {

	/**
	 * Product properties kept identical across translations.
	 */
	const SHARED_PROPS = array(
		'sku',
		'global_unique_id',
		'regular_price',
		'sale_price',
		'date_on_sale_from',
		'date_on_sale_to',
		'tax_status',
		'tax_class',
		'manage_stock',
		'stock_quantity',
		'stock_status',
		'backorders',
		'low_stock_amount',
		'sold_individually',
		'weight',
		'length',
		'width',
		'height',
		'shipping_class_id',
		'virtual',
		'downloadable',
		'downloads',
		'download_limit',
		'download_expiry',
		'image_id',
		'gallery_image_ids',
		'featured',
		'catalog_visibility',
		'menu_order',
		'reviews_allowed',
	);

	/**
	 * Variation properties kept identical across translations.
	 */
	const SHARED_VARIATION_PROPS = array(
		'sku',
		'global_unique_id',
		'regular_price',
		'sale_price',
		'date_on_sale_from',
		'date_on_sale_to',
		'tax_class',
		'manage_stock',
		'stock_quantity',
		'stock_status',
		'backorders',
		'low_stock_amount',
		'weight',
		'length',
		'width',
		'height',
		'shipping_class_id',
		'virtual',
		'downloadable',
		'downloads',
		'download_limit',
		'download_expiry',
		'image_id',
		'menu_order',
		'status',
	);

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * True while this class is writing, so its own saves do not trigger more syncing.
	 *
	 * @var bool
	 */
	private $syncing = false;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->translations = $translations;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'tonguana_add_translation_url', array( $this, 'translation_url' ), 10, 3 );
		add_action( 'admin_post_tonguana_translate_product', array( $this, 'handle_translate' ) );
		add_filter( 'tonguana_create_translation', array( $this, 'create_translation' ), 10, 3 );

		add_action( 'woocommerce_update_product', array( $this, 'product_saved' ), 20, 2 );
		add_action( 'woocommerce_new_product_variation', array( $this, 'variation_saved' ), 20, 2 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'variation_saved' ), 20, 2 );
		add_action( 'woocommerce_before_delete_product_variation', array( $this, 'variation_deleted' ) );
		add_action( 'woocommerce_product_set_stock', array( $this, 'stock_changed' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'stock_changed' ) );

		add_filter( 'wc_product_pre_has_unique_sku', array( $this, 'unique_sku' ), 10, 3 );
		add_filter( 'wc_product_pre_has_global_unique_id', array( $this, 'unique_global_id' ), 10, 3 );
	}

	// ---------------------------------------------------------------------
	// Creating translations.
	// ---------------------------------------------------------------------

	/**
	 * "Add translation" for a product starts from a full copy.
	 *
	 * @param string   $url  Default link.
	 * @param \WP_Post $post Source post.
	 * @param string   $lang Target language.
	 * @return string
	 */
	public function translation_url( $url, $post, $lang ) {
		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return $url;
		}
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'tonguana_translate_product',
					'product' => $post->ID,
					'lang'    => $lang,
				),
				admin_url( 'admin-post.php' )
			),
			'tonguana_translate_product_' . $post->ID
		);
	}

	/**
	 * Products translated side by side start as a full copy too.
	 *
	 * @param int|null|\WP_Error $id     Translation id so far.
	 * @param \WP_Post           $source Source post.
	 * @param string             $lang   Target language.
	 * @return int|null|\WP_Error
	 */
	public function create_translation( $id, $source, $lang ) {
		if ( null !== $id || ! $source instanceof \WP_Post || 'product' !== $source->post_type ) {
			return $id;
		}
		return $this->translate( $source->ID, (string) $lang );
	}

	/**
	 * Handles the "Add translation" link for products.
	 */
	public function handle_translate(): void {
		$product_id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified next.
		check_admin_referer( 'tonguana_translate_product_' . $product_id );
		if ( ! current_user_can( 'edit_post', $product_id ) || ! current_user_can( 'edit_products' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			wp_die( esc_html__( 'You are not allowed to translate this product.', 'tonguana' ), '', array( 'response' => 403 ) );
		}
		$lang   = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
		$result = $this->translate( $product_id, $lang );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		wp_safe_redirect( (string) get_edit_post_link( $result, 'raw' ) );
		exit;
	}

	/**
	 * Creates the translation of a product into a language, as a draft copy
	 * with every variation, linked to the original. Returns the existing
	 * translation if there is one.
	 *
	 * @param int    $product_id Source product.
	 * @param string $lang       Target language.
	 * @return int|\WP_Error New product id.
	 */
	public function translate( int $product_id, string $lang ) {
		$source = wc_get_product( $product_id );
		if ( ! $source || $source->is_type( 'variation' ) ) {
			return new \WP_Error( 'tonguana_not_a_product', __( 'That is not a product.', 'tonguana' ) );
		}
		if ( ! $this->languages->exists( $lang ) ) {
			return new \WP_Error( 'tonguana_unknown_language', __( 'That language does not exist.', 'tonguana' ) );
		}
		$this->ensure_language( $product_id );
		$existing = $this->translations->get_translation( TranslationRepository::TYPE_POST, $product_id, $lang );
		if ( $existing ) {
			return $existing;
		}

		if ( ! class_exists( '\WC_Admin_Duplicate_Product' ) ) {
			include_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
		}
		$this->syncing = true;
		try {
			$copy = ( new \WC_Admin_Duplicate_Product() )->product_duplicate( $source );
			$id   = (int) $copy->get_id();
			if ( ! $id ) {
				return new \WP_Error( 'tonguana_copy_failed', __( 'The product could not be copied.', 'tonguana' ) );
			}
			$this->translations->set_language( TranslationRepository::TYPE_POST, $id, $lang );
			$linked = $this->translations->link( TranslationRepository::TYPE_POST, $product_id, $id );
			if ( is_wp_error( $linked ) ) {
				return $linked;
			}
			/** This action is documented in src/Translation/Translator.php */
			do_action( 'tonguana_translation_created', $product_id, $id, $lang );

			// Link each variation of the copy to the variation it was copied from (same order).
			$source_children = array_values( array_map( 'intval', $source->get_children() ) );
			$copy_children   = array_values( array_map( 'intval', wc_get_product( $id )->get_children() ) );
			foreach ( $source_children as $i => $source_child ) {
				if ( isset( $copy_children[ $i ] ) ) {
					$this->link_variation( $source_child, $copy_children[ $i ], $lang );
				}
			}

			$copy = wc_get_product( $id );
			$copy->set_name( $source->get_name( 'edit' ) );
			$copy->set_slug( (string) get_post_field( 'post_name', $product_id ) );
			// The object's slug can be stale right after creation.
			$copy->save();
		} finally {
			$this->syncing = false;
		}//end try

		$this->sync_product( $source );
		return $id;
	}

	// ---------------------------------------------------------------------
	// Keeping shared data in sync.
	// ---------------------------------------------------------------------

	/**
	 * After a product is saved, copies its shared data to its translations.
	 *
	 * @param int         $product_id Product id.
	 * @param \WC_Product $product    Product.
	 */
	public function product_saved( $product_id, $product = null ): void {
		if ( $this->syncing ) {
			return;
		}
		$product = $product instanceof \WC_Product ? $product : wc_get_product( $product_id );
		if ( $product ) {
			$this->sync_product( $product );
		}
	}

	/**
	 * After a variation is created or saved, updates its counterpart in
	 * every translation of the parent product (creating it if needed).
	 *
	 * @param int                   $variation_id Variation id.
	 * @param \WC_Product_Variation $variation    Variation.
	 */
	public function variation_saved( $variation_id, $variation = null ): void {
		if ( $this->syncing ) {
			return;
		}
		$variation = $variation instanceof \WC_Product_Variation ? $variation : wc_get_product( $variation_id );
		$parent    = $variation ? wc_get_product( $variation->get_parent_id() ) : null;
		if ( ! $parent ) {
			return;
		}
		$siblings = $this->siblings( $parent->get_id() );
		if ( ! $siblings ) {
			return;
		}
		$this->syncing = true;
		try {
			foreach ( $siblings as $lang => $sibling_id ) {
				$target = wc_get_product( $sibling_id );
				if ( $target && $target->is_type( 'variable' ) ) {
					$this->sync_variation( $variation, $target, $lang );
				}
			}
			$this->sync_structure( $parent );
		} finally {
			$this->syncing = false;
		}
	}

	/**
	 * Deleting a variation deletes its counterparts in the other languages.
	 *
	 * @param int $variation_id Variation id.
	 */
	public function variation_deleted( $variation_id ): void {
		if ( $this->syncing ) {
			return;
		}
		$others = $this->siblings( (int) $variation_id );
		if ( ! $others ) {
			return;
		}
		$this->syncing = true;
		try {
			foreach ( $others as $other_id ) {
				$other = wc_get_product( $other_id );
				if ( $other ) {
					$other->delete( true );
				}
			}
		} finally {
			$this->syncing = false;
		}
	}

	/**
	 * Shares stock: when a product's stock changes (a purchase, a refund, an
	 * admin edit), every translation gets the same quantity.
	 *
	 * @param \WC_Product $product Product or variation whose stock was set.
	 */
	public function stock_changed( $product ): void {
		if ( $this->syncing || ! $product instanceof \WC_Product || ! $product->managing_stock() ) {
			return;
		}
		$quantity = $product->get_stock_quantity();
		$siblings = $this->siblings( $product->get_id() );
		if ( null === $quantity || ! $siblings ) {
			return;
		}
		$this->syncing = true;
		try {
			foreach ( $siblings as $sibling_id ) {
				$sibling = wc_get_product( $sibling_id );
				if ( $sibling && $sibling->managing_stock() && (float) $sibling->get_stock_quantity() !== (float) $quantity ) {
					wc_update_product_stock( $sibling, $quantity, 'set' );
				}
			}
		} finally {
			$this->syncing = false;
		}
	}

	/**
	 * Copies shared data from a product to all its translations, then makes
	 * every translation follow the default-language product's structure.
	 *
	 * @param \WC_Product $source Product that was edited.
	 */
	public function sync_product( \WC_Product $source ): void {
		$siblings = $this->siblings( $source->get_id() );
		if ( ! $siblings || $source->is_type( 'variation' ) ) {
			return;
		}
		$this->syncing = true;
		try {
			foreach ( $siblings as $lang => $sibling_id ) {
				$target = wc_get_product( $sibling_id );
				if ( ! $target || $target->get_type() !== $source->get_type() ) {
					continue;
					// A different product type is a deliberate choice; leave it.
				}
				$this->copy_props( $source, $target, $this->shared_props( false ) );
				$target->set_category_ids( $this->map_terms( $source->get_category_ids( 'edit' ), $lang ) );
				$target->set_tag_ids( $this->map_terms( $source->get_tag_ids( 'edit' ), $lang ) );
				$target->set_upsell_ids( $this->map_posts( $source->get_upsell_ids( 'edit' ), $lang ) );
				$target->set_cross_sell_ids( $this->map_posts( $source->get_cross_sell_ids( 'edit' ), $lang ) );
				if ( $source->is_type( 'grouped' ) ) {
					$target->set_children( $this->map_posts( $source->get_children( 'edit' ), $lang ) );
				}
				$target->save();

				if ( $source->is_type( 'variable' ) ) {
					foreach ( $source->get_children() as $child_id ) {
						$child = wc_get_product( $child_id );
						if ( $child instanceof \WC_Product_Variation ) {
							$this->sync_variation( $child, $target, $lang );
						}
					}
				}
			}//end foreach
			$this->sync_structure( $source );
		} finally {
			$this->syncing = false;
		}//end try
	}

	/**
	 * Makes every translation of a product follow the default-language
	 * product's attributes and variation values (mapped to each
	 * translation's own custom attribute names and values).
	 *
	 * @param \WC_Product $product Any member of the translation group.
	 */
	private function sync_structure( \WC_Product $product ): void {
		$origin = $this->origin( $product );
		foreach ( $this->siblings( $origin->get_id() ) as $lang => $target_id ) {
			$target = wc_get_product( $target_id );
			if ( ! $target || $target->get_type() !== $origin->get_type() ) {
				continue;
			}
			$map = $this->sync_attributes( $origin, $target );
			if ( $origin->is_type( 'variable' ) ) {
				$target->set_default_attributes( $this->map_variation_values( $origin->get_default_attributes( 'edit' ), $map ) );
			}
			$target->save();
			if ( ! $origin->is_type( 'variable' ) ) {
				continue;
			}
			foreach ( $origin->get_children() as $child_id ) {
				$counterpart = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $child_id, $lang );
				$variation   = $counterpart ? wc_get_product( $counterpart ) : null;
				$original    = wc_get_product( $child_id );
				if ( $variation instanceof \WC_Product_Variation && $original instanceof \WC_Product_Variation ) {
					$variation->set_attributes( $this->map_variation_values( $original->get_attributes( 'edit' ), $map ) );
					$variation->save();
				}
			}
		}//end foreach
	}

	/**
	 * The default-language member of a product's translation group (the
	 * product itself when there is none).
	 *
	 * @param \WC_Product $product Product.
	 */
	private function origin( \WC_Product $product ): \WC_Product {
		$default = $this->languages->default_language();
		$id      = $default ? $this->translations->get_translation( TranslationRepository::TYPE_POST, $product->get_id(), $default->code() ) : null;
		$origin  = $id && $id !== $product->get_id() ? wc_get_product( $id ) : null;
		return $origin instanceof \WC_Product ? $origin : $product;
	}

	/**
	 * Copies a variation to its counterpart under a translated parent,
	 * creating and linking the counterpart if it does not exist yet.
	 *
	 * Attribute values are set by sync_structure(); a new counterpart gets
	 * the source's values mapped to the parent so it is usable at once.
	 *
	 * @param \WC_Product_Variation $source Variation.
	 * @param \WC_Product           $target_parent Translated parent product.
	 * @param string                $lang          Parent's language.
	 */
	private function sync_variation( \WC_Product_Variation $source, \WC_Product $target_parent, string $lang ): void {
		$this->ensure_language( $source->get_id() );
		$target_id = $this->translations->get_translation( TranslationRepository::TYPE_POST, $source->get_id(), $lang );
		$target    = $target_id ? wc_get_product( $target_id ) : null;
		if ( ! $target instanceof \WC_Product_Variation || $target->get_parent_id() !== $target_parent->get_id() ) {
			// Create and link first: the shared SKU only passes WooCommerce's
			// uniqueness check once the two variations are translations.
			$target = new \WC_Product_Variation();
			$target->set_parent_id( $target_parent->get_id() );
			$target->set_description( $source->get_description( 'edit' ) );
			$target->save();
			$this->link_variation( $source->get_id(), $target->get_id(), $lang );
			$source_parent = wc_get_product( $source->get_parent_id() );
			if ( $source_parent ) {
				$target->set_attributes( $this->map_variation_values( $source->get_attributes( 'edit' ), $this->attribute_map( $source_parent, $target_parent ) ) );
			}
		}
		$this->copy_props( $source, $target, $this->shared_props( true ) );
		$target->save();
	}

	/**
	 * Copies the source's attributes to the target. Global attributes
	 * (taxonomies) are copied as they are, since their terms are shared
	 * across languages and translated by name. Custom attributes keep the
	 * target's own (translated) name and values when the number of values
	 * matches, so "Red | Blue" can be "Rouge | Bleu".
	 *
	 * @param \WC_Product $source Source.
	 * @param \WC_Product $target Target.
	 * @return array Attribute map (see attribute_map()).
	 */
	private function sync_attributes( \WC_Product $source, \WC_Product $target ): array {
		$map        = $this->attribute_map( $source, $target );
		$attributes = array();
		foreach ( $source->get_attributes( 'edit' ) as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}
			$copy = clone $attribute;
			if ( ! $attribute->is_taxonomy() && isset( $map[ $key ] ) ) {
				$copy->set_name( $map[ $key ]['name'] );
				$copy->set_options( array_values( $map[ $key ]['values'] ) );
			}
			$attributes[] = $copy;
		}
		$target->set_attributes( $attributes );
		return $map;
	}

	/**
	 * How each source attribute appears on the target.
	 *
	 * @param \WC_Product $source Source.
	 * @param \WC_Product $target Target.
	 * @return array<string, array{key: string, name: string, values: array<string, string>}>
	 *               Source attribute key => target key, target name, and source value => target value.
	 */
	public function attribute_map( \WC_Product $source, \WC_Product $target ): array {
		$target_custom = array_values(
			array_filter(
				$target->get_attributes( 'edit' ),
				static function ( $attribute ) {
					return $attribute instanceof \WC_Product_Attribute && ! $attribute->is_taxonomy();
				}
			)
		);
		$map           = array();
		$index         = 0;
		foreach ( $source->get_attributes( 'edit' ) as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}
			if ( $attribute->is_taxonomy() ) {
				$map[ $key ] = array(
					'key'    => $key,
					'name'   => $attribute->get_name(),
					'values' => array(),
				);
				continue;
			}
			$options     = array_values( $attribute->get_options() );
			$counterpart = isset( $target_custom[ $index ] ) ? $target_custom[ $index ] : null;
			++$index;
			$name   = $attribute->get_name();
			$values = $options;
			if ( $counterpart && count( $counterpart->get_options() ) === count( $options ) ) {
				$name   = $counterpart->get_name();
				$values = array_values( $counterpart->get_options() );
			}
			$map[ $key ] = array(
				'key'    => sanitize_title( $name ),
				'name'   => $name,
				'values' => $options ? array_combine( $options, $values ) : array(),
			);
		}//end foreach
		return $map;
	}

	/**
	 * Translates variation attribute values (attribute key => value) with an attribute map.
	 *
	 * @param array $values Source values.
	 * @param array $map    Attribute map.
	 * @return array
	 */
	private function map_variation_values( array $values, array $map ): array {
		$out = array();
		foreach ( $values as $key => $value ) {
			if ( ! isset( $map[ $key ] ) ) {
				$out[ $key ] = $value;
				continue;
			}
			$entry = $map[ $key ];
			if ( '' === $value || ! $entry['values'] ) {
				$out[ $entry['key'] ] = $value;
				// "Any" or a global attribute's shared term slug.
				continue;
			}
			$mapped = $value;
			foreach ( $entry['values'] as $from => $to ) {
				if ( 0 === strcasecmp( (string) $from, (string) $value ) || sanitize_title( (string) $from ) === $value ) {
					$mapped = $to;
					break;
				}
			}
			$out[ $entry['key'] ] = $mapped;
		}
		return $out;
	}

	/**
	 * Copies properties with WooCommerce getters and setters.
	 *
	 * @param \WC_Product $source Source.
	 * @param \WC_Product $target Target.
	 * @param string[]    $props  Property names.
	 */
	private function copy_props( \WC_Product $source, \WC_Product $target, array $props ): void {
		foreach ( $props as $prop ) {
			$getter = 'get_' . $prop;
			$setter = 'set_' . $prop;
			if ( ! is_callable( array( $source, $getter ) ) || ! is_callable( array( $target, $setter ) ) ) {
				continue;
			}
			try {
				$target->$setter( $source->$getter( 'edit' ) );
			} catch ( \WC_Data_Exception $e ) {
				// A value WooCommerce rejects (e.g. a SKU used by an unrelated product) is left as it was.
				continue;
			}
		}
	}

	/**
	 * Shared property names, filterable.
	 *
	 * @param bool $variation Whether for variations.
	 * @return string[]
	 */
	private function shared_props( bool $variation ): array {
		/**
		 * Filters which product or variation properties are kept identical
		 * across translations. Remove one to translate it per language.
		 *
		 * @param string[] $props     Property names (WC_Product getter/setter suffixes).
		 * @param bool     $variation Whether these are variation properties.
		 */
		return (array) apply_filters( 'tonguana_wc_shared_props', $variation ? self::SHARED_VARIATION_PROPS : self::SHARED_PROPS, $variation );
	}

	// ---------------------------------------------------------------------
	// SKU and GTIN uniqueness.
	// ---------------------------------------------------------------------

	/**
	 * Lets translations of a product share its SKU.
	 *
	 * @param bool|null $unique     Short-circuit value.
	 * @param int       $product_id Product id.
	 * @param string    $sku        SKU.
	 * @return bool|null
	 */
	public function unique_sku( $unique, $product_id, $sku ) {
		return null === $unique ? $this->unique_meta( '_sku', (int) $product_id, (string) $sku ) : $unique;
	}

	/**
	 * Lets translations of a product share its GTIN/UPC/EAN/ISBN.
	 *
	 * @param bool|null $unique     Short-circuit value.
	 * @param int       $product_id Product id.
	 * @param string    $id         Global unique id.
	 * @return bool|null
	 */
	public function unique_global_id( $unique, $product_id, $id ) {
		return null === $unique ? $this->unique_meta( '_global_unique_id', (int) $product_id, (string) $id ) : $unique;
	}

	/**
	 * Whether no other product, apart from translations of this one, uses a value.
	 * Returns null (let WooCommerce decide) for products without translations.
	 *
	 * @param string $meta_key   Meta key.
	 * @param int    $product_id Product id.
	 * @param string $value      Value.
	 * @return bool|null
	 */
	private function unique_meta( string $meta_key, int $product_id, string $value ): ?bool {
		if ( '' === $value || ! $product_id ) {
			return null;
		}
		$own = $this->translations->get_translations( TranslationRepository::TYPE_POST, $product_id );
		if ( count( $own ) < 2 ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uniqueness check, like WooCommerce's own.
		$users = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
				WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status != 'trash' AND m.meta_key = %s AND m.meta_value = %s AND p.ID <> %d",
				$meta_key,
				$value,
				$product_id
			)
		);
		return ! array_diff( array_map( 'intval', $users ), array_map( 'intval', $own ) );
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	/**
	 * Translations of a product or variation, excluding itself: language => id.
	 *
	 * @param int $id Product or variation id.
	 * @return array<string, int>
	 */
	private function siblings( int $id ): array {
		$all = $this->translations->get_translations( TranslationRepository::TYPE_POST, $id );
		return array_filter(
			$all,
			static function ( $other ) use ( $id ) {
				return (int) $other !== $id;
			}
		);
	}

	/**
	 * Links a copied variation to its source variation.
	 *
	 * @param int    $source_id Source variation.
	 * @param int    $copy_id   Copy.
	 * @param string $lang      Copy's language.
	 */
	private function link_variation( int $source_id, int $copy_id, string $lang ): void {
		$this->ensure_language( $source_id );
		$this->translations->set_language( TranslationRepository::TYPE_POST, $copy_id, $lang );
		$this->translations->link( TranslationRepository::TYPE_POST, $source_id, $copy_id );
	}

	/**
	 * Gives an untagged product or variation its parent's language, or the default.
	 *
	 * @param int $id Product or variation id.
	 */
	private function ensure_language( int $id ): void {
		if ( $this->translations->get_language( TranslationRepository::TYPE_POST, $id ) ) {
			return;
		}
		$parent = (int) wp_get_post_parent_id( $id );
		$lang   = $parent ? $this->translations->get_language( TranslationRepository::TYPE_POST, $parent ) : null;
		if ( ! $lang ) {
			$default = $this->languages->default_language();
			$lang    = $default ? $default->code() : null;
		}
		if ( $lang ) {
			$this->translations->set_language( TranslationRepository::TYPE_POST, $id, $lang );
		}
	}

	/**
	 * Term ids mapped to their translation (untranslated terms are kept).
	 *
	 * @param int[]  $ids  Term ids.
	 * @param string $lang Language.
	 * @return int[]
	 */
	private function map_terms( array $ids, string $lang ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$translated                                   = $this->translations->get_translation( TranslationRepository::TYPE_TERM, (int) $id, $lang );
			$out[ $translated ? $translated : (int) $id ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Post ids mapped to their translation (untranslated posts are kept).
	 *
	 * @param int[]  $ids  Post ids.
	 * @param string $lang Language.
	 * @return int[]
	 */
	private function map_posts( array $ids, string $lang ): array {
		$this->translations->prime( TranslationRepository::TYPE_POST, array_map( 'intval', $ids ) );
		$out = array();
		foreach ( $ids as $id ) {
			$translated                                   = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $id, $lang );
			$out[ $translated ? $translated : (int) $id ] = true;
		}
		return array_keys( $out );
	}
}
