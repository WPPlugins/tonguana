<?php
/**
 * Adds and removes the language part of URLs.
 *
 * @package Tonguana
 */

namespace Tonguana\Routing;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pure URL arithmetic. Every method is idempotent: it first removes any
 * language marker, then adds the one wanted, so links built from an
 * already-prefixed home URL never end up with two prefixes.
 */
final class UrlBuilder {

	/**
	 * Language registry.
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
	 * Constructor.
	 *
	 * @param LanguageRegistry $languages Language registry.
	 * @param Settings         $settings  Settings.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings ) {
		$this->languages = $languages;
		$this->settings  = $settings;
	}

	/**
	 * Path of the site's home URL, with a trailing slash, e.g. "/" or "/blog/".
	 */
	public function home_path(): string {
		$path = (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH );
		return trailingslashit( '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Returns $url pointing at $lang. The default language gets no marker.
	 * URLs outside the site, and admin, login, REST and content URLs, are
	 * returned unchanged.
	 *
	 * @param string $url  Absolute or root-relative URL.
	 * @param string $lang Language code.
	 */
	public function with_language( string $url, string $lang ): string {
		if ( ! $this->is_localizable( $url ) ) {
			return $url;
		}
		$url     = $this->without_language( $url );
		$default = $this->languages->default_language();
		if ( ! $this->languages->exists( $lang ) || ( $default && $default->code() === $lang ) ) {
			return $url;
		}

		/**
		 * Short-circuits building a language URL. Return a URL to use it
		 * instead of the folder or ?lang= form.
		 *
		 * @param string|null $pre  Null to build the URL as usual.
		 * @param string      $url  URL without a language marker.
		 * @param string      $lang Language code (never the default language).
		 */
		$pre = apply_filters( 'tonguana_pre_language_url', null, $url, $lang );
		if ( is_string( $pre ) && '' !== $pre ) {
			return $pre;
		}
		if ( Settings::URL_QUERY === $this->settings->url_mode() ) {
			return add_query_arg( 'lang', $lang, $url );
		}

		$parts = $this->split( $url );
		return $parts['base'] . $this->home_path() . $this->index_prefix() . $lang . '/' . $this->without_index( $parts['rest'] );
	}

	/**
	 * "index.php/" when the site uses PATHINFO permalinks (/index.php/about/),
	 * which WordPress falls back to on servers without URL rewriting.
	 */
	public function index_prefix(): string {
		// Read the option directly: the request language is detected while
		// plugins load, before WordPress creates $wp_rewrite.
		return 1 === preg_match( '#^/*index\.php#', (string) get_option( 'permalink_structure' ) ) ? 'index.php/' : '';
	}

	/**
	 * Removes a leading "index.php/" from a path relative to the home path.
	 *
	 * @param string $rest Path.
	 */
	private function without_index( string $rest ): string {
		$index = $this->index_prefix();
		if ( '' !== $index && 0 === strpos( $rest, $index ) ) {
			return (string) substr( $rest, strlen( $index ) );
		}
		return $rest;
	}

	/**
	 * Removes any language marker from a URL.
	 *
	 * @param string $url URL.
	 */
	public function without_language( string $url ): string {
		$url = remove_query_arg( 'lang', $url );
		/**
		 * Filters a URL while its language marker is removed, so that a
		 * plugin that adds its own marker (see tonguana_pre_language_url)
		 * can remove it too.
		 *
		 * @param string $url URL without the ?lang= argument.
		 */
		$url = (string) apply_filters( 'tonguana_url_without_language', $url );
		if ( Settings::URL_QUERY === $this->settings->url_mode() ) {
			return $url;
		}
		$parts     = $this->split( $url );
		$rest      = $this->without_index( $parts['rest'] );
		$had_index = $rest !== $parts['rest'];
		$lang      = $this->language_in_path( $rest );
		if ( null === $lang ) {
			return $url;
		}
		$rest = (string) substr( $rest, strlen( $lang ) + 1 );
		return $parts['base'] . $this->home_path() . ( $had_index ? $this->index_prefix() : '' ) . $rest;
	}

	/**
	 * Language code a URL points at, or null when it has no marker.
	 *
	 * @param string $url URL or request URI.
	 */
	public function language_of( string $url ): ?string {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $args );
			if ( isset( $args['lang'] ) && is_string( $args['lang'] ) && $this->languages->exists( $args['lang'] ) ) {
				return $args['lang'];
			}
		}
		$lang = Settings::URL_QUERY === $this->settings->url_mode()
			? null
			: $this->language_in_path( $this->without_index( $this->split( $url )['rest'] ) );
		/**
		 * Filters the language a URL points at (no ?lang= argument).
		 *
		 * @param string|null $lang Language code, or null for none.
		 * @param string      $url  URL or request URI.
		 */
		$lang = apply_filters( 'tonguana_url_language', $lang, $url );
		return is_string( $lang ) && $this->languages->exists( $lang ) ? $lang : null;
	}

	/**
	 * Language code at the start of a path relative to the home path.
	 *
	 * @param string $rest Path after the home path, e.g. "fr/about/".
	 */
	private function language_in_path( string $rest ): ?string {
		$segment = strtok( $rest, '/?#' );
		if ( false === $segment || '' === $segment ) {
			return null;
		}
		$segment = strtolower( $segment );
		return $this->languages->exists( $segment ) ? $segment : null;
	}

	/**
	 * Splits a URL into "scheme://host" (or "") and the remainder after the home path.
	 *
	 * @param string $url URL.
	 * @return array{base: string, rest: string}
	 */
	private function split( string $url ): array {
		$base = '';
		if ( preg_match( '#^(https?:)?//[^/?\#]+#i', $url, $match ) ) {
			$base = $match[0];
			$url  = (string) substr( $url, strlen( $base ) );
		}
		$home = $this->home_path();
		$path = '/' . ltrim( $url, '/' );
		if ( 0 === strpos( $path, $home ) ) {
			$rest = (string) substr( $path, strlen( $home ) );
		} elseif ( rtrim( $home, '/' ) === $path ) {
			$rest = '';
		} else {
			$rest = ltrim( $url, '/' );
		}
		return array(
			'base' => $base,
			'rest' => $rest,
		);
	}

	/**
	 * The site's own host name.
	 */
	public function home_host(): string {
		return strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );
	}

	/**
	 * Whether a URL is a front-end URL on this site that can carry a language.
	 *
	 * @param string $url URL.
	 */
	private function is_localizable( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		/**
		 * Filters the host names that serve this site's pages, besides the
		 * site address.
		 *
		 * @param string[] $hosts Host names, lower case.
		 */
		$hosts = array_map( 'strtolower', (array) apply_filters( 'tonguana_site_hosts', array() ) );
		if ( $host && strtolower( $host ) !== $this->home_host() && ! in_array( strtolower( $host ), $hosts, true ) ) {
			return false;
		}
		$rest = $this->split( $url )['rest'];
		foreach ( array( 'wp-admin', 'wp-login.php', 'wp-content', 'wp-includes', 'wp-json', 'xmlrpc.php', 'wp-cron.php', 'wp-sitemap' ) as $prefix ) {
			if ( 0 === strpos( $rest, $prefix ) ) {
				return false;
			}
		}
		return true;
	}
}
