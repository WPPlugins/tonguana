<?php
/**
 * Elementor Pro Theme Builder: headers, footers, single and archive
 * templates, popups.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Elementor;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Per-language Theme Builder templates.
 *
 * Display conditions are set on the original template only. Elementor Pro
 * picks the template for each location (header, footer, single…) as usual,
 * and the published translation in the visitor's language is used in its
 * place. A condition that names a page or a category ("only on About") also
 * covers that page's translations.
 *
 * Templates themselves (elementor_library) are never filtered by language in
 * queries: Elementor Pro must always see every template to choose one.
 *
 * The hooks used are Elementor Pro's own:
 * elementor/theme/get_location_templates/template_id and …/condition_sub_id.
 */
final class ThemeBuilder {

	const POST_TYPE       = 'elementor_library';
	const CONDITIONS_META = '_elementor_conditions';

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Request language.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translations.
	 * @param LanguageRegistry      $languages    Languages.
	 * @param LanguageContext       $context      Request language.
	 */
	public function __construct( TranslationRepository $translations, LanguageRegistry $languages, LanguageContext $context ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->context      = $context;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'elementor/theme/get_location_templates/template_id', array( $this, 'template_id' ) );
		add_filter( 'elementor/theme/get_location_templates/condition_sub_id', array( $this, 'condition_sub_id' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( $this, 'shortcode' ), 10, 3 );
		add_action( 'pre_get_posts', array( $this, 'all_languages_for_templates' ), 1 );
		add_filter( 'get_post_metadata', array( $this, 'no_conditions_on_translations' ), 10, 3 );
		add_action( 'tonguana_translations_changed', array( $this, 'refresh_conditions' ), 10, 2 );
	}

	/**
	 * The template to show for a location: its published translation in the
	 * current language, or the template itself.
	 *
	 * @param mixed $template_id Template chosen by Elementor Pro.
	 * @return mixed
	 */
	public function template_id( $template_id ) {
		if ( ! is_numeric( $template_id ) ) {
			return $template_id;
		}
		$translated = $this->in_current_language( TranslationRepository::TYPE_POST, (int) $template_id );
		return $translated ? $translated : $template_id;
	}

	/**
	 * A condition naming one post or term also covers its translation in the
	 * current language.
	 *
	 * @param mixed $sub_id    Post or term id in the condition.
	 * @param mixed $condition Parsed condition (sub_name: post type or taxonomy).
	 * @return mixed
	 */
	public function condition_sub_id( $sub_id, $condition = array() ) {
		if ( ! is_numeric( $sub_id ) || (int) $sub_id <= 0 ) {
			return $sub_id;
		}
		$sub_name = is_array( $condition ) && isset( $condition['sub_name'] ) ? (string) $condition['sub_name'] : '';
		$type     = '' !== $sub_name && taxonomy_exists( $sub_name ) ? TranslationRepository::TYPE_TERM : TranslationRepository::TYPE_POST;
		$mapped   = $this->in_current_language( $type, (int) $sub_id );
		return $mapped ? $mapped : $sub_id;
	}

	/**
	 * [elementor-template id="…"] shows the template's translation.
	 *
	 * @param false|string $output Short-circuit output.
	 * @param string       $tag    Shortcode tag.
	 * @param array|string $attr   Attributes.
	 * @return false|string
	 */
	public function shortcode( $output, $tag, $attr ) {
		if ( 'elementor-template' !== $tag || false !== $output || ! is_array( $attr ) || empty( $attr['id'] ) || ! empty( $attr['tonguana_mapped'] ) ) {
			return $output;
		}
		$translated = $this->in_current_language( TranslationRepository::TYPE_POST, absint( $attr['id'] ) );
		if ( ! $translated ) {
			return $output;
		}
		$attr['id']              = $translated;
		$attr['tonguana_mapped'] = '1';
		$pairs                   = '';
		foreach ( $attr as $name => $value ) {
			$pairs .= sprintf( ' %s="%s"', sanitize_key( (string) $name ), esc_attr( (string) $value ) );
		}
		return do_shortcode( '[elementor-template' . $pairs . ']' );
	}

	/**
	 * Queries for templates see every language: Elementor Pro chooses a
	 * template among all of them, then template_id() swaps in the translation.
	 *
	 * @param \WP_Query $query Query.
	 */
	public function all_languages_for_templates( $query ): void {
		if ( $query instanceof \WP_Query && '' === (string) $query->get( 'lang' ) && array( self::POST_TYPE ) === array_values( (array) $query->get( 'post_type' ) ) ) {
			$query->set( 'lang', 'all' );
		}
	}

	/**
	 * In the admin, a translated template shows no display conditions of its
	 * own: the original's conditions apply to every language.
	 *
	 * @param mixed  $value    Short-circuit value.
	 * @param int    $post_id  Post id.
	 * @param string $meta_key Meta key.
	 * @return mixed
	 */
	public function no_conditions_on_translations( $value, $post_id, $meta_key ) {
		if ( self::CONDITIONS_META !== $meta_key || ! is_admin() || null !== $value || ! $this->is_translation( (int) $post_id ) ) {
			return $value;
		}
		return array( array() );
	}

	/**
	 * Has Elementor Pro rebuild its conditions cache when templates are linked
	 * or unlinked.
	 *
	 * @param string $type 'post' or 'term'.
	 * @param int[]  $ids  Changed objects.
	 */
	public function refresh_conditions( $type, $ids ): void {
		if ( TranslationRepository::TYPE_POST !== $type || ! class_exists( '\ElementorPro\Modules\ThemeBuilder\Module' ) ) {
			return;
		}
		$templates = array_filter(
			(array) $ids,
			static function ( $id ) {
				return self::POST_TYPE === get_post_type( (int) $id );
			}
		);
		if ( ! $templates ) {
			return;
		}
		$module  = \ElementorPro\Modules\ThemeBuilder\Module::instance();
		$manager = is_object( $module ) && method_exists( $module, 'get_conditions_manager' ) ? $module->get_conditions_manager() : null;
		$cache   = is_object( $manager ) && method_exists( $manager, 'get_cache' ) ? $manager->get_cache() : null;
		if ( is_object( $cache ) && method_exists( $cache, 'regenerate' ) ) {
			$cache->regenerate();
		}
	}

	/**
	 * Whether a template is the translation of a template in the default language.
	 *
	 * @param int $post_id Post id.
	 */
	private function is_translation( int $post_id ): bool {
		if ( self::POST_TYPE !== get_post_type( $post_id ) ) {
			return false;
		}
		$default = $this->languages->default_language();
		$lang    = $this->translations->get_language( TranslationRepository::TYPE_POST, $post_id );
		if ( ! $default || null === $lang || $lang === $default->code() ) {
			return false;
		}
		return null !== $this->translations->get_translation( TranslationRepository::TYPE_POST, $post_id, $default->code() );
	}

	/**
	 * The published translation of an object in the current language.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	private function in_current_language( string $type, int $id ): ?int {
		$lang = $this->context->current_code();
		if ( '' === $lang ) {
			return null;
		}
		$translated = $this->translations->get_translation( $type, $id, $lang );
		if ( ! $translated || $translated === $id ) {
			return null;
		}
		if ( TranslationRepository::TYPE_POST === $type && 'publish' !== get_post_status( $translated ) ) {
			return null;
		}
		return $translated;
	}
}
