<?php
/**
 * Where the current page is in each language.
 *
 * @package Tonguana
 */

namespace Tonguana\Frontend;

use Tonguana\Language\Language;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;
use Tonguana\Routing\UrlBuilder;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Works out each language's version of the page being viewed. Used by the
 * language switcher and the hreflang tags.
 */
final class Alternates {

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
	 * One entry per configured language, in display order.
	 *
	 * Each entry: language (Language), url (string), current (bool), and
	 * translated (bool: true when this page really exists in that language;
	 * false when url is a fallback to that language's home page).
	 *
	 * @return array<int, array{language: Language, url: string, current: bool, translated: bool}>
	 */
	public function all(): array {
		$current = $this->context->current_code();
		$found   = $this->find();
		$entries = array();
		foreach ( $this->languages->all() as $code => $language ) {
			$translated = isset( $found[ $code ] );
			$entries[]  = array(
				'language'   => $language,
				'url'        => $translated ? $found[ $code ] : $this->home( $code ),
				'current'    => $code === $current,
				'translated' => $translated,
			);
		}
		/**
		 * Filters the language versions of the current page.
		 *
		 * @param array $entries Entries (language, url, current, translated).
		 */
		return (array) apply_filters( 'tonguana_alternates', $entries );
	}

	/**
	 * Code of the language the current page is in.
	 */
	public function current_code(): string {
		return $this->context->current_code();
	}

	/**
	 * Home page URL of a language.
	 *
	 * @param string $code Language code.
	 */
	public function home( string $code ): string {
		return $this->urls->with_language( trailingslashit( (string) get_option( 'home' ) ), $code );
	}

	/**
	 * URLs of the current page in each language it exists in.
	 *
	 * @return array<string, string> Language code => URL.
	 */
	private function find(): array {
		if ( is_404() ) {
			return array();
		}
		if ( is_front_page() && 'page' === get_option( 'show_on_front' ) ) {
			// Translations of the front page link to each language's home (see Links::page_link()).
			$post = get_queried_object();
			return $post instanceof \WP_Post ? $this->for_post( $post ) : array();
		}
		if ( is_front_page() || ( is_home() && 'posts' === get_option( 'show_on_front' ) ) ) {
			$urls = array();
			foreach ( $this->languages->codes() as $code ) {
				$urls[ $code ] = $this->home( $code );
			}
			return $urls;
		}
		if ( is_singular() || is_home() ) {
			$post = get_queried_object();
			return $post instanceof \WP_Post ? $this->for_post( $post ) : array();
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			return $term instanceof \WP_Term ? $this->for_term( $term ) : array();
		}
		if ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$type = is_array( $type ) ? reset( $type ) : $type;
			$link = $type ? get_post_type_archive_link( (string) $type ) : false;
			return $link ? $this->in_every_language( $link ) : array();
		}
		if ( is_search() || is_date() || is_author() ) {
			return $this->in_every_language( $this->current_url() );
		}
		return array();
	}

	/**
	 * Published translations of a post (the post itself included).
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, string>
	 */
	public function for_post( \WP_Post $post ): array {
		if ( ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return $this->in_every_language( (string) get_permalink( $post ) );
		}
		$translations = $this->translations->get_translations( TranslationRepository::TYPE_POST, $post->ID );
		if ( ! $translations ) {
			$default = $this->languages->default_language();
			return $default ? array( $default->code() => (string) get_permalink( $post ) ) : array();
		}
		_prime_post_caches( array_map( 'intval', array_values( $translations ) ), false, false );
		// One query for all versions.
		$urls = array();
		foreach ( $translations as $code => $id ) {
			$translation = get_post( $id );
			if ( $translation && ( (int) $id === $post->ID || 'publish' === $translation->post_status ) && $this->languages->exists( $code ) ) {
				$urls[ $code ] = (string) get_permalink( $translation );
			}
		}
		return $urls;
	}

	/**
	 * Translations of a term archive.
	 *
	 * @param \WP_Term $term Term.
	 * @return array<string, string>
	 */
	public function for_term( \WP_Term $term ): array {
		if ( ! $this->settings->is_translated_taxonomy( $term->taxonomy ) ) {
			$link = get_term_link( $term );
			return is_string( $link ) ? $this->in_every_language( $link ) : array();
		}
		$translations = $this->translations->get_translations( TranslationRepository::TYPE_TERM, $term->term_id );
		if ( ! $translations ) {
			$default = $this->languages->default_language();
			$link    = get_term_link( $term );
			return $default && is_string( $link ) ? array( $default->code() => $link ) : array();
		}
		_prime_term_caches( array_map( 'intval', array_values( $translations ) ), false );
		$urls = array();
		foreach ( $translations as $code => $id ) {
			$link = get_term_link( (int) $id, $term->taxonomy );
			if ( is_string( $link ) && $this->languages->exists( $code ) ) {
				$urls[ $code ] = $link;
			}
		}
		return $urls;
	}

	/**
	 * The same URL with each language's marker.
	 *
	 * @param string $url URL.
	 * @return array<string, string>
	 */
	private function in_every_language( string $url ): array {
		$urls = array();
		foreach ( $this->languages->codes() as $code ) {
			$urls[ $code ] = $this->urls->with_language( $url, $code );
		}
		return $urls;
	}

	/**
	 * Absolute URL of the current request.
	 */
	private function current_url(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( (string) get_option( 'home' ) );
		$base = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return $base . $uri;
	}
}
