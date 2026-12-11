<?php
/**
 * The hreflang link tags.
 *
 * @package Tonguana
 */

namespace Tonguana\Frontend;

use Tonguana\Language\LanguageRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Prints <link rel="alternate" hreflang> tags in the page head.
 *
 * Follows Google's rules for localized versions: every version lists itself
 * and all others (so links are reciprocal), and x-default points to the
 * default language. Only versions that really exist are listed. Paginated,
 * search and 404 pages get no tags.
 */
final class Hreflang {

	/**
	 * Alternates.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param Alternates       $alternates Alternates.
	 * @param LanguageRegistry $languages  Languages.
	 */
	public function __construct( Alternates $alternates, LanguageRegistry $languages ) {
		$this->alternates = $alternates;
		$this->languages  = $languages;
	}

	/**
	 * Registers the head hook.
	 */
	public function register_hooks(): void {
		add_action( 'wp_head', array( $this, 'print_tags' ), 1 );
	}

	/**
	 * Tags for the current page: hreflang code => URL, x-default last.
	 *
	 * @return array<string, string>
	 */
	public function tags(): array {
		if ( count( $this->languages->all() ) < 2 || is_404() || is_search() || is_paged() || is_feed() ) {
			return array();
		}
		$urls = array();
		foreach ( $this->alternates->all() as $entry ) {
			if ( $entry['translated'] ) {
				$urls[ $entry['language']->code() ] = $entry['url'];
			}
		}
		$tags = $this->build( $urls );
		/**
		 * Filters the hreflang tags for the current page.
		 *
		 * @param array<string, string> $tags hreflang code => URL.
		 */
		return (array) apply_filters( 'tonguana_hreflang', $tags );
	}

	/**
	 * The hreflang tags for a set of language versions: every version listed (so the set
	 * is the same, reciprocal, on each of them) plus x-default for the
	 * default language. Empty when fewer than two versions exist.
	 *
	 * @param array<string, string> $urls Language code => URL.
	 * @return array<string, string> hreflang code => URL.
	 */
	public function build( array $urls ): array {
		$tags = array();
		foreach ( $this->languages->codes() as $code ) {
			if ( isset( $urls[ $code ] ) ) {
				$tags[ self::hreflang_code( $code ) ] = $urls[ $code ];
			}
		}
		if ( count( $tags ) < 2 ) {
			return array();
		}
		$default = $this->languages->default_language();
		$x       = $default ? self::hreflang_code( $default->code() ) : '';
		if ( isset( $tags[ $x ] ) ) {
			$tags['x-default'] = $tags[ $x ];
		}
		return $tags;
	}

	/**
	 * Prints the tags.
	 */
	public function print_tags(): void {
		$tags = $this->tags();
		foreach ( $tags as $code => $url ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $code ), esc_url( $url ) );
		}
		foreach ( $this->og_locale_alternates( $tags ) as $locale ) {
			printf( '<meta property="og:locale:alternate" content="%s" />' . "\n", esc_attr( $locale ) );
		}
	}

	/**
	 * Open Graph locales of the page's other language versions. Printed only
	 * when an SEO plugin that writes og:locale (Yoast SEO, Rank Math) is
	 * active, since og:locale:alternate needs og:locale alongside it.
	 *
	 * @param array<string, string> $tags Current hreflang tags.
	 * @return string[] Locales such as "fr_FR".
	 */
	public function og_locale_alternates( array $tags ): array {
		$enabled = defined( 'WPSEO_VERSION' ) || class_exists( '\RankMath' );
		/**
		 * Filters whether og:locale:alternate tags are printed.
		 *
		 * @param bool $enabled Default: true when Yoast SEO or Rank Math is active.
		 */
		if ( ! $tags || ! apply_filters( 'tonguana_og_locale_alternates', $enabled ) ) {
			return array();
		}
		$current = $this->alternates->current_code();
		$locales = array();
		foreach ( $this->languages->all() as $code => $language ) {
			if ( isset( $tags[ self::hreflang_code( $code ) ] ) && $code !== $current ) {
				$locales[] = $language->locale();
			}
		}
		return $locales;
	}

	/**
	 * The hreflang value for a language code: "fr" stays "fr", "pt-br" becomes "pt-BR".
	 *
	 * The plain language is used rather than the locale's region, so "fr"
	 * reaches French speakers everywhere, not only in France.
	 *
	 * @param string $code Language code.
	 */
	public static function hreflang_code( string $code ): string {
		$parts = explode( '-', $code );
		foreach ( $parts as $i => $part ) {
			if ( $i > 0 ) {
				$parts[ $i ] = 2 === strlen( $part ) ? strtoupper( $part ) : ( 4 === strlen( $part ) ? ucfirst( $part ) : $part );
			}
		}
		return implode( '-', $parts );
	}
}
