<?php
/**
 * Language-aware links.
 *
 * @package Tonguana
 */

namespace Tonguana\Routing;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the right language into every front-end link.
 *
 * - home_url() follows the current language, so theme links (logo, search
 *   form, archives) stay in the language being viewed.
 * - Permalinks follow the linked object's own language, whatever language
 *   the page is in. Content without a language counts as the default.
 */
final class Links {

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * URL builder.
	 *
	 * @var UrlBuilder
	 */
	private $urls;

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
	 * @param Settings              $settings     Settings.
	 * @param LanguageContext       $context      Context.
	 * @param UrlBuilder            $urls         URL builder.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, LanguageContext $context, UrlBuilder $urls, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->settings     = $settings;
		$this->context      = $context;
		$this->urls         = $urls;
		$this->translations = $translations;
	}

	/**
	 * Registers filters.
	 */
	public function register_hooks(): void {
		add_filter( 'home_url', array( $this, 'home_url' ), 10, 4 );
		add_filter( 'post_link', array( $this, 'post_link' ), 20, 2 );
		add_filter( 'post_type_link', array( $this, 'post_link' ), 20, 2 );
		add_filter( 'page_link', array( $this, 'page_link' ), 20, 2 );
		add_filter( 'term_link', array( $this, 'term_link' ), 20, 3 );
	}

	/**
	 * Adds the current language to front-end home URLs.
	 *
	 * @param string      $url         URL.
	 * @param string      $path        Requested path.
	 * @param string|null $scheme      Scheme.
	 * @param int|null    $blog_id     Site id.
	 * @return string
	 */
	public function home_url( $url, $path = '', $scheme = null, $blog_id = null ) {
		if ( ( $blog_id && get_current_blog_id() !== (int) $blog_id ) || 'rest' === $scheme || is_admin() || ! $this->languages->all() ) {
			return $url;
		}
		$lang = $this->context->current_code();
		return '' === $lang ? $url : $this->urls->with_language( (string) $url, $lang );
	}

	/**
	 * Permalinks for posts and custom post types.
	 *
	 * @param string   $url  Permalink.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public function post_link( $url, $post ) {
		$post = get_post( $post );
		if ( ! $post || ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return $url;
		}
		return $this->urls->with_language( (string) $url, $this->post_language( $post->ID ) );
	}

	/**
	 * Permalinks for pages. A translation of the front page links to its language's home.
	 *
	 * @param string $url     Permalink.
	 * @param int    $post_id Page id.
	 * @return string
	 */
	public function page_link( $url, $post_id ) {
		if ( ! $this->settings->is_translated_post_type( 'page' ) ) {
			return $url;
		}
		$lang  = $this->post_language( (int) $post_id );
		$front = 'page' === get_option( 'show_on_front' ) ? (int) $this->raw_option( 'page_on_front' ) : 0;
		if ( $front && in_array( (int) $post_id, $this->translations->get_translations( TranslationRepository::TYPE_POST, $front ), true ) ) {
			$url = trailingslashit( (string) get_option( 'home' ) );
		}
		return $this->urls->with_language( (string) $url, $lang );
	}

	/**
	 * Term archive links.
	 *
	 * @param string   $url      Term link.
	 * @param \WP_Term $term     Term.
	 * @param string   $taxonomy Taxonomy.
	 * @return string
	 */
	public function term_link( $url, $term, $taxonomy ) {
		if ( ! $this->settings->is_translated_taxonomy( (string) $taxonomy ) ) {
			return $url;
		}
		$lang = $this->translations->get_language( TranslationRepository::TYPE_TERM, (int) $term->term_id );
		return $this->urls->with_language( (string) $url, $lang ? $lang : $this->default_code() );
	}

	/**
	 * Language of a post; untagged content counts as the default language.
	 *
	 * @param int $post_id Post id.
	 */
	private function post_language( int $post_id ): string {
		$lang = $this->translations->get_language( TranslationRepository::TYPE_POST, $post_id );
		return $lang ? $lang : $this->default_code();
	}

	/**
	 * Default language code.
	 */
	private function default_code(): string {
		$default = $this->languages->default_language();
		return $default ? $default->code() : '';
	}

	/**
	 * An option's stored value, bypassing option_{name} filters (which
	 * translate the front page id for the current language).
	 *
	 * @param string $name Option name.
	 * @return mixed
	 */
	private function raw_option( string $name ) {
		$all = wp_load_alloptions();
		return isset( $all[ $name ] ) ? $all[ $name ] : get_option( $name );
	}
}
