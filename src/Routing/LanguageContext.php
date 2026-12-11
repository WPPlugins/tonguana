<?php
/**
 * The language of the current request.
 *
 * @package Tonguana
 */

namespace Tonguana\Routing;

use Tonguana\Language\Language;
use Tonguana\Language\LanguageRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Holds which language this request is in, and whether the URL said so.
 *
 * "Explicit" matters for REST and AJAX: the block editor talks to the REST
 * API without any language marker and must see content in every language,
 * so those requests are only filtered when a language was asked for.
 */
final class LanguageContext {

	/**
	 * Language registry.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Requested language code, or null when the URL had none.
	 *
	 * @var string|null
	 */
	private $requested = null;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry $languages Language registry.
	 */
	public function __construct( LanguageRegistry $languages ) {
		$this->languages = $languages;
	}

	/**
	 * Records the language found in the request.
	 *
	 * @param string|null $code Language code, or null.
	 */
	public function set_requested( ?string $code ): void {
		$this->requested = null !== $code && $this->languages->exists( $code ) ? $code : null;
	}

	/**
	 * Whether the request URL named a language.
	 */
	public function is_explicit(): bool {
		return null !== $this->requested;
	}

	/**
	 * The current language: the requested one, else the default.
	 */
	public function current(): ?Language {
		if ( null !== $this->requested ) {
			return $this->languages->get( $this->requested );
		}
		return $this->languages->default_language();
	}

	/**
	 * Current language code, or '' when no languages are configured.
	 */
	public function current_code(): string {
		$current = $this->current();
		return $current ? $current->code() : '';
	}

	/**
	 * The language queries should be limited to, or null for no limit.
	 *
	 * - Admin screens, cron and WP-CLI: no limit (admin lists filter on their own).
	 * - XML sitemaps: no limit; they list every language, each URL with its own prefix.
	 * - REST and AJAX: only when the request named a language.
	 * - Everything else (front-end pages, feeds): the current language.
	 */
	public function query_language(): ?string {
		if ( ! $this->languages->all() || $this->is_sitemap_request() ) {
			return null;
		}
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return null;
		}
		$is_rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_serving_rest_request();
		if ( $is_rest || wp_doing_ajax() ) {
			return $this->requested;
		}
		if ( is_admin() ) {
			return null;
		}
		return $this->current_code();
	}

	/**
	 * Whether this request serves an XML sitemap (WordPress core, Yoast SEO,
	 * Rank Math, SEOPress, All in One SEO, Astute SEO Toolkit / Astute Speed Pro).
	 */
	public function is_sitemap_request(): bool {
		global $wp;
		$vars    = ( $wp instanceof \WP && is_array( $wp->query_vars ) ) ? $wp->query_vars : array();
		$sitemap = false;
		foreach ( array( 'sitemap', 'sitemap-stylesheet', 'seopress_sitemap', 'seopress_cpt', 'aiosp_sitemap_path', 'tonguana_sitemap' ) as $var ) {
			if ( ! empty( $vars[ $var ] ) ) {
				$sitemap = true;
				break;
			}
		}
		/**
		 * Filters whether the current request is an XML sitemap. Sitemaps are
		 * never limited to one language.
		 *
		 * @param bool $sitemap Whether a sitemap is being served.
		 */
		return (bool) apply_filters( 'tonguana_is_sitemap', $sitemap );
	}
}
