<?php
/**
 * Global product attributes per language.
 *
 * @package Tonguana
 */

namespace Tonguana\WooCommerce;

use Tonguana\Content\Strings;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;

defined( 'ABSPATH' ) || exit;

/**
 * Global attributes (Products → Attributes, taxonomies named pa_*) keep one
 * set of terms shared by every language, so variations, filters, stock and
 * the cart stay the same everywhere. What changes per language is the text:
 *
 * - the attribute's label ("Color" → "Couleur") is a string on Languages → Strings;
 * - each term's name ("Red" → "Rouge") is set on the term's edit screen.
 */
final class Attributes {

	const TERM_META_PREFIX = 'tonguana_name_';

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
	 * Strings.
	 *
	 * @var Strings
	 */
	private $strings;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry $languages Languages.
	 * @param LanguageContext  $context   Context.
	 * @param Strings          $strings   Strings.
	 */
	public function __construct( LanguageRegistry $languages, LanguageContext $context, Strings $strings ) {
		$this->languages = $languages;
		$this->context   = $context;
		$this->strings   = $strings;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'tonguana_taxonomies', array( $this, 'exclude_attribute_taxonomies' ) );
		add_action( 'init', array( $this, 'register_labels' ), 20 );
		add_filter( 'woocommerce_attribute_label', array( $this, 'label' ), 10, 2 );
		add_filter( 'get_term', array( $this, 'term_name' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'register_term_fields' ) );
		add_action( 'edited_term', array( $this, 'save_term_fields' ), 10, 3 );
		add_action( 'created_term', array( $this, 'save_term_fields' ), 10, 3 );
	}

	/**
	 * Attribute terms are shared across languages, not translated as separate terms.
	 *
	 * @param string[] $taxonomies Translated taxonomies.
	 * @return string[]
	 */
	public function exclude_attribute_taxonomies( $taxonomies ) {
		return array_values(
			array_filter(
				(array) $taxonomies,
				static function ( $taxonomy ) {
					return 0 !== strpos( (string) $taxonomy, 'pa_' );
				}
			)
		);
	}

	/**
	 * Registers each global attribute's label on the Strings screen.
	 */
	public function register_labels(): void {
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return;
		}
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$this->strings->register( 'wc_attribute_' . $attribute->attribute_name, (string) $attribute->attribute_label, (string) $attribute->attribute_label, __( 'WooCommerce attributes', 'tonguana' ) );
		}
	}

	/**
	 * Attribute label in the current language.
	 *
	 * @param string $label Label.
	 * @param string $name  Attribute name, e.g. "pa_color" or a custom attribute name.
	 * @return string
	 */
	public function label( $label, $name ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $label;
		}
		$name = (string) $name;
		if ( 0 !== strpos( $name, 'pa_' ) ) {
			return $label;
		}
		return $this->strings->translate( 'wc_attribute_' . substr( $name, 3 ), (string) $label );
	}

	/**
	 * Attribute term name in the current language.
	 *
	 * @param \WP_Term $term     Term.
	 * @param string   $taxonomy Taxonomy.
	 * @return \WP_Term
	 */
	public function term_name( $term, $taxonomy ) {
		if ( ! $term instanceof \WP_Term || 0 !== strpos( (string) $taxonomy, 'pa_' ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $term;
		}
		$lang    = $this->context->current_code();
		$default = $this->languages->default_language();
		if ( '' === $lang || ( $default && $default->code() === $lang ) ) {
			return $term;
		}
		$name = get_term_meta( $term->term_id, self::TERM_META_PREFIX . $lang, true );
		if ( is_string( $name ) && '' !== $name ) {
			$term->name = $name;
		}
		return $term;
	}

	/**
	 * Adds per-language name fields to every attribute's term screens.
	 */
	public function register_term_fields(): void {
		if ( ! function_exists( 'wc_get_attribute_taxonomy_names' ) ) {
			return;
		}
		foreach ( wc_get_attribute_taxonomy_names() as $taxonomy ) {
			add_action( "{$taxonomy}_add_form_fields", array( $this, 'add_fields' ) );
			add_action( "{$taxonomy}_edit_form_fields", array( $this, 'edit_fields' ) );
		}
	}

	/**
	 * Fields on the "Add new" form.
	 */
	public function add_fields(): void {
		foreach ( $this->other_languages() as $code => $language ) {
			echo '<div class="form-field">';
			$this->field( $code, $language->name(), '' );
			echo '</div>';
		}
		wp_nonce_field( 'tonguana_attribute_names', 'tonguana_attribute_nonce' );
	}

	/**
	 * Fields on the edit form.
	 *
	 * @param \WP_Term $term Term.
	 */
	public function edit_fields( $term ): void {
		foreach ( $this->other_languages() as $code => $language ) {
			echo '<tr class="form-field"><th scope="row">';
			/* translators: %s: language name. */
			echo '<label for="tonguana-attribute-name-' . esc_attr( $code ) . '">' . esc_html( sprintf( __( 'Name in %s', 'tonguana' ), $language->name() ) ) . '</label></th><td>';
			$this->field( $code, '', (string) get_term_meta( $term->term_id, self::TERM_META_PREFIX . $code, true ) );
			echo '</td></tr>';
		}
		wp_nonce_field( 'tonguana_attribute_names', 'tonguana_attribute_nonce' );
	}

	/**
	 * Saves the per-language names.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function save_term_fields( $term_id, $tt_id, $taxonomy ): void {
		if ( 0 !== strpos( (string) $taxonomy, 'pa_' ) || ! isset( $_POST['tonguana_attribute_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['tonguana_attribute_nonce'] ) ), 'tonguana_attribute_names' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_term', (int) $term_id ) ) {
			return;
		}
		$names = isset( $_POST['tonguana_names'] ) && is_array( $_POST['tonguana_names'] ) ? map_deep( wp_unslash( $_POST['tonguana_names'] ), 'sanitize_text_field' ) : array();
		foreach ( $this->other_languages() as $code => $language ) {
			$name = isset( $names[ $code ] ) ? sanitize_text_field( (string) $names[ $code ] ) : '';
			if ( '' === $name ) {
				delete_term_meta( (int) $term_id, self::TERM_META_PREFIX . $code );
			} else {
				update_term_meta( (int) $term_id, self::TERM_META_PREFIX . $code, $name );
			}
		}
	}

	/**
	 * Prints one name field.
	 *
	 * @param string $code  Language code.
	 * @param string $label Label for the add form ('' on the edit form, which has its own).
	 * @param string $value Current value.
	 */
	private function field( string $code, string $label, string $value ): void {
		$language = $this->languages->get( $code );
		if ( '' !== $label ) {
			/* translators: %s: language name. */
			echo '<label for="tonguana-attribute-name-' . esc_attr( $code ) . '">' . esc_html( sprintf( __( 'Name in %s', 'tonguana' ), $label ) ) . '</label>';
		}
		printf(
			'<input type="text" id="tonguana-attribute-name-%1$s" name="tonguana_names[%1$s]" value="%2$s" lang="%1$s" dir="%3$s" />',
			esc_attr( $code ),
			esc_attr( $value ),
			$language && $language->is_rtl() ? 'rtl' : 'ltr'
		);
	}

	/**
	 * Languages other than the default.
	 *
	 * @return \Tonguana\Language\Language[]
	 */
	private function other_languages(): array {
		$all     = $this->languages->all();
		$default = $this->languages->default_language();
		if ( $default ) {
			unset( $all[ $default->code() ] );
		}
		return $all;
	}
}
