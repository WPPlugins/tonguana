<?php
/**
 * Routes language-prefixed requests.
 *
 * @package Tonguana
 */

namespace Tonguana\Routing;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Detects the request language and lets WordPress route /fr/... URLs with
 * its normal rewrite rules.
 *
 * The prefix is removed from REQUEST_URI only while WP::parse_request()
 * matches rules, then restored, so every rule (pages, products, WooCommerce
 * endpoints, feeds, pagination) works in every language without duplicate
 * rules, and redirect_canonical() still sees the real URL.
 */
final class RequestRouter {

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
	 * Request context.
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
	 * REQUEST_URI as received, while it is temporarily rewritten.
	 *
	 * @var string|null
	 */
	private $original_uri = null;

	/**
	 * PATH_INFO as received, while it is temporarily rewritten.
	 *
	 * @var string|null
	 */
	private $original_path_info = null;

	/**
	 * Whether the URL carried the default language's prefix (redirected away).
	 *
	 * @var bool
	 */
	private $default_prefixed = false;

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
	 * Detects the language and registers hooks.
	 */
	public function register_hooks(): void {
		$this->detect();

		add_filter( 'do_parse_request', array( $this, 'strip_prefix' ), PHP_INT_MAX );
		add_action( 'parse_request', array( $this, 'restore_uri' ), 0 );
		add_filter( 'request', array( $this, 'resolve_page_path' ) );
		add_action( 'template_redirect', array( $this, 'redirect_default_prefix' ), 0 );
		add_filter( 'redirect_canonical', array( $this, 'keep_language_on_canonical' ), 10, 2 );

		foreach ( array( 'page_on_front', 'page_for_posts' ) as $option ) {
			add_filter( 'option_' . $option, array( $this, 'translate_page_option' ) );
		}
	}

	/**
	 * Reads the language from REQUEST_URI (path prefix or ?lang=).
	 */
	public function detect(): void {
		$uri     = self::request_uri();
		$lang    = $this->urls->language_of( $uri );
		$default = $this->languages->default_language();

		/**
		 * Filters the language of the current request, as read from its URL.
		 *
		 * @param string|null $lang Language code, or null when the URL has none.
		 * @param string      $uri  Request URI.
		 */
		$lang = apply_filters( 'tonguana_request_language', $lang, $uri );
		$lang = is_string( $lang ) && $this->languages->exists( $lang ) ? $lang : null;

		// REST calls made by front-end scripts (the checkout block uses the
		// Store API) carry the page's language in a header; see Frontend\RestLanguage.
		if ( null === $lang && isset( $_SERVER['HTTP_X_TONGUANA'] ) ) {
			$header = sanitize_key( wp_unslash( $_SERVER['HTTP_X_TONGUANA'] ) );
			$lang   = $this->languages->exists( $header ) ? $header : null;
		}

		$this->default_prefixed = null !== $lang && $default && $lang === $default->code()
			&& Settings::URL_DIRECTORY === $this->settings->url_mode()
			&& null === $this->query_arg_language( $uri );
		$this->context->set_requested( $lang );
	}

	/**
	 * The request URI, sanitized ("/" when there is none).
	 */
	private static function request_uri(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return '' !== $uri ? $uri : '/';
	}

	/**
	 * Removes the language prefix before rewrite rules are matched.
	 *
	 * @param bool $parse Whether WordPress should parse the request.
	 * @return bool Unchanged.
	 */
	public function strip_prefix( $parse ) {
		if ( ! $parse || Settings::URL_DIRECTORY !== $this->settings->url_mode() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return $parse;
		}
		$uri = self::request_uri();
		if ( null === $this->urls->language_of( $uri ) ) {
			return $parse;
		}
		// $_SERVER is slashed by WordPress: keep it that way.
		$this->original_uri     = wp_slash( $uri );
		$_SERVER['REQUEST_URI'] = wp_slash( $this->urls->without_language( $uri ) );

		// PATHINFO permalinks (/index.php/fr/about/): WordPress routes on PATH_INFO.
		if ( isset( $_SERVER['PATH_INFO'] ) && is_string( $_SERVER['PATH_INFO'] ) ) {
			$path_info = esc_url_raw( wp_unslash( $_SERVER['PATH_INFO'] ) );
			$lang      = $this->urls->language_of( $uri );
			if ( null !== $lang && ( 0 === strpos( $path_info, '/' . $lang . '/' ) || '/' . $lang === $path_info ) ) {
				$this->original_path_info = wp_slash( $path_info );
				$_SERVER['PATH_INFO']     = wp_slash( (string) substr( $path_info, strlen( '/' . $lang ) ) );
			}
		}
		return $parse;
	}

	/**
	 * Puts the original REQUEST_URI back once rules are matched.
	 */
	public function restore_uri(): void {
		if ( null !== $this->original_uri ) {
			$_SERVER['REQUEST_URI'] = $this->original_uri;
			$this->original_uri     = null;
		}
		if ( null !== $this->original_path_info ) {
			$_SERVER['PATH_INFO']     = $this->original_path_info;
			$this->original_path_info = null;
		}
		// "lang" is deliberately not a public query var: adding it to the main
		// query would stop WordPress treating /fr/ as the (static) front page.
		// QueryFilter reads the language from the request context instead.
	}

	/**
	 * Resolves hierarchical page paths in the requested language.
	 *
	 * WordPress turns "pagename=about" into a page id with get_page_by_path(),
	 * which ignores language. With "about" in two languages it could pick the
	 * wrong one, so the path is resolved here and passed on as a page id.
	 *
	 * @param array $query_vars Query vars.
	 * @return array
	 */
	public function resolve_page_path( $query_vars ) {
		$lang = $this->context->query_language();
		if ( ! $lang || ! is_array( $query_vars ) || empty( $query_vars['pagename'] ) || ! $this->settings->is_translated_post_type( 'page' ) ) {
			return $query_vars;
		}
		$page_id = $this->find_page_by_path( (string) $query_vars['pagename'], $lang );
		if ( $page_id ) {
			unset( $query_vars['pagename'] );
			$query_vars['page_id'] = $page_id;
		}
		return $query_vars;
	}

	/**
	 * Finds a page by its full path in one language.
	 *
	 * @param string $path Page path, e.g. "about/team".
	 * @param string $lang Language code.
	 */
	public function find_page_by_path( string $path, string $lang ): int {
		$segments = array_values( array_filter( explode( '/', trim( rawurldecode( $path ), '/' ) ) ) );
		if ( ! $segments ) {
			return 0;
		}
		$candidates = get_posts(
			array(
				'post_type'        => 'page',
				'name'             => sanitize_title_for_query( end( $segments ) ),
				'post_status'      => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'lang'             => $lang,
				'fields'           => 'ids',
				'posts_per_page'   => 20,
				'suppress_filters' => false,
				'no_found_rows'    => true,
			)
		);
		foreach ( $candidates as $candidate ) {
			$uri = get_page_uri( $candidate );
			if ( is_string( $uri ) && rawurldecode( $uri ) === implode( '/', $segments ) ) {
				return (int) $candidate;
			}
		}
		return 0;
	}

	/**
	 * Sends /en/about/ to /about/ when English is the default language.
	 */
	public function redirect_default_prefix(): void {
		if ( ! $this->default_prefixed || is_admin() ) {
			return;
		}
		wp_safe_redirect( $this->urls->without_language( self::request_uri() ), 301, 'Tonguana' );
		exit;
	}

	/**
	 * Keeps the language when WordPress redirects to a canonical URL built
	 * without our filters (e.g. adding a trailing slash).
	 *
	 * @param string|false $redirect_url  Target URL, or false.
	 * @param string       $requested_url Requested URL.
	 * @return string|false
	 */
	public function keep_language_on_canonical( $redirect_url, $requested_url ) {
		if ( ! is_string( $redirect_url ) || '' === $redirect_url ) {
			return $redirect_url;
		}
		$lang = $this->urls->language_of( (string) $requested_url );
		if ( null !== $lang && null === $this->urls->language_of( $redirect_url ) ) {
			$redirect_url = $this->urls->with_language( $redirect_url, $lang );
		}
		// Never redirect to the URL that was asked for.
		return untrailingslashit( $redirect_url ) === untrailingslashit( (string) $requested_url ) ? false : $redirect_url;
	}

	/**
	 * Returns the translation of the front page / posts page for the current language.
	 *
	 * @param mixed $page_id Stored page id.
	 * @return mixed
	 */
	public function translate_page_option( $page_id ) {
		$lang = $this->context->query_language();
		if ( ! $lang || ! $page_id ) {
			return $page_id;
		}
		$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $page_id, $lang );
		return $translated ? $translated : $page_id;
	}

	/**
	 * Language given as ?lang= in a URI, if any.
	 *
	 * @param string $uri URI.
	 */
	private function query_arg_language( string $uri ): ?string {
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		parse_str( $query, $args );
		return isset( $args['lang'] ) && is_string( $args['lang'] ) && $this->languages->exists( $args['lang'] ) ? $args['lang'] : null;
	}
}
