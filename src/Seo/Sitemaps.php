<?php
/**
 * The hreflang alternates inside Yoast SEO and Rank Math XML sitemaps.
 *
 * @package Tonguana
 */

namespace Tonguana\Seo;

use Tonguana\Frontend\Alternates;
use Tonguana\Frontend\Hreflang;
use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Every translated URL in a Yoast SEO or Rank Math sitemap gets
 * <xhtml:link rel="alternate" hreflang="…"> entries for all its language
 * versions, including itself and x-default, as Google describes for sitemaps.
 *
 * Sitemaps list every language (see LanguageContext::is_sitemap_request()).
 * WordPress's built-in sitemaps list every language too, but their renderer
 * cannot output xhtml:link elements; the hreflang tags in each page's
 * <head> cover those sites (Google treats the two methods as equivalent).
 */
final class Sitemaps {

	const XHTML_NS = 'http://www.w3.org/1999/xhtml';
	const KEY      = 'tonguana_hreflang';

	/**
	 * Alternates.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Hreflang.
	 *
	 * @var Hreflang
	 */
	private $hreflang;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Alternates $alternates Alternates.
	 * @param Hreflang   $hreflang   Hreflang.
	 * @param Settings   $settings   Settings.
	 */
	public function __construct( Alternates $alternates, Hreflang $hreflang, Settings $settings ) {
		$this->alternates = $alternates;
		$this->hreflang   = $hreflang;
		$this->settings   = $settings;
	}

	/**
	 * Registers hooks for both plugins (each is inert when its plugin is absent).
	 */
	public function register_hooks(): void {
		// Yoast SEO.
		add_filter( 'wpseo_sitemap_entry', array( $this, 'entry' ), 10, 3 );
		add_filter( 'wpseo_sitemap_url', array( $this, 'url_xml' ), 10, 2 );
		add_filter( 'wpseo_sitemap_urlset', array( $this, 'urlset' ) );

		// Rank Math.
		add_filter( 'rank_math/sitemap/entry', array( $this, 'entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/url', array( $this, 'url_xml' ), 10, 2 );
		add_action( 'init', array( $this, 'register_rank_math_urlsets' ), 100 );
	}

	/**
	 * Rank Math filters the urlset per sitemap type.
	 */
	public function register_rank_math_urlsets(): void {
		if ( ! class_exists( '\RankMath\Sitemap\Sitemap' ) ) {
			return;
		}
		foreach ( array_merge( $this->settings->post_types(), $this->settings->taxonomies() ) as $type ) {
			add_filter( "rank_math/sitemap/{$type}_urlset", array( $this, 'urlset' ) );
		}
	}

	/**
	 * Attaches the hreflang set to a sitemap entry.
	 *
	 * @param array|false $url     Entry (loc, mod, images), or false when excluded.
	 * @param string      $type    'post', 'term' or 'user'.
	 * @param mixed       $subject The post or term (a database row in Rank Math).
	 * @return array|false
	 */
	public function entry( $url, $type, $subject ) {
		if ( ! is_array( $url ) ) {
			return $url;
		}
		// Rank Math passes database rows, not WP_Post / WP_Term objects.
		if ( 'post' === $type && ! $subject instanceof \WP_Post && is_object( $subject ) && isset( $subject->ID ) ) {
			$subject = get_post( (int) $subject->ID );
		} elseif ( 'term' === $type && ! $subject instanceof \WP_Term && is_object( $subject ) && isset( $subject->term_id ) ) {
			$subject = get_term( (int) $subject->term_id );
		}
		$urls = array();
		if ( 'post' === $type && $subject instanceof \WP_Post && $this->settings->is_translated_post_type( $subject->post_type ) ) {
			$urls = $this->alternates->for_post( $subject );
		} elseif ( 'term' === $type && $subject instanceof \WP_Term && $this->settings->is_translated_taxonomy( $subject->taxonomy ) ) {
			$urls = $this->alternates->for_term( $subject );
		}
		$tags = $this->hreflang->build( $urls );
		/**
		 * Filters the hreflang alternates added to one sitemap entry.
		 *
		 * @param array<string, string> $tags   hreflang code => URL (empty for none).
		 * @param string                $type   'post' or 'term'.
		 * @param mixed                 $subject The post or term.
		 */
		$tags = (array) apply_filters( 'tonguana_sitemap_hreflang', $tags, $type, $subject );
		if ( $tags ) {
			$url[ self::KEY ] = $tags;
		}
		return $url;
	}

	/**
	 * Adds xhtml:link elements to an entry's <url> output.
	 *
	 * @param string $output <url> XML.
	 * @param array  $url    Entry.
	 * @return string
	 */
	public function url_xml( $output, $url ) {
		if ( ! is_string( $output ) || empty( $url[ self::KEY ] ) || false === strpos( $output, '</url>' ) ) {
			return $output;
		}
		$links = '';
		foreach ( $url[ self::KEY ] as $code => $href ) {
			$links .= "\t\t" . sprintf( '<xhtml:link rel="alternate" hreflang="%s" href="%s" />', esc_attr( (string) $code ), esc_url( (string) $href ) ) . "\n";
		}
		// Insert at the start of the line holding the closing </url>.
		$position   = (int) strrpos( $output, '</url>' );
		$line_start = strrpos( substr( $output, 0, $position ), "\n" );
		$insert     = false === $line_start ? $position : $line_start + 1;
		return substr( $output, 0, $insert ) . $links . substr( $output, $insert );
	}

	/**
	 * Declares the xhtml namespace on the <urlset>.
	 *
	 * @param string $urlset Opening <urlset> tag.
	 * @return string
	 */
	public function urlset( $urlset ) {
		if ( ! is_string( $urlset ) || false !== strpos( $urlset, 'xmlns:xhtml=' ) ) {
			return $urlset;
		}
		return (string) preg_replace( '/<urlset\b/', '<urlset xmlns:xhtml="' . self::XHTML_NS . '"', $urlset, 1 );
	}
}
