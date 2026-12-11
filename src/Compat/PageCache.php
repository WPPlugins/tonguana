<?php
/**
 * Page cache integration.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat;

use Tonguana\Frontend\RestLanguage;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps page caches right for a multilingual site.
 *
 * Every language has its own URL (/fr/… or ?lang=fr), so caches already
 * store each language separately; nothing is decided by a cookie or by the
 * browser's language. What remains:
 *
 * - When translations are linked or unlinked, the hreflang tags and the
 *   language switcher change on every page of the group, so those pages are
 *   emptied from WP Rocket, LiteSpeed Cache and W3 Total Cache. Anything
 *   else can listen to tonguana_translations_changed.
 * - When languages or URL settings change, every page changes: the whole
 *   cache is emptied (tonguana_cache_flush_all for other caches).
 * - REST responses can depend on the X-Tonguana header, so they say
 *   so with Vary.
 * - With ?lang= URLs, WP Rocket is told to cache each language.
 */
final class PageCache {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'tonguana_translations_changed', array( $this, 'purge_objects' ), 10, 2 );
		foreach ( array( LanguageRegistry::OPTION, Settings::OPTION ) as $option ) {
			add_action( "update_option_{$option}", array( $this, 'purge_all' ) );
			add_action( "add_option_{$option}", array( $this, 'purge_all' ) );
		}
		add_filter( 'rest_post_dispatch', array( $this, 'vary_rest' ) );
		add_filter( 'rocket_cache_query_strings', array( $this, 'rocket_query_strings' ) );
	}

	/**
	 * Empties the cached pages of objects whose translations changed.
	 *
	 * @param string $type 'post' or 'term'.
	 * @param int[]  $ids  Object ids.
	 */
	public function purge_objects( $type, $ids ): void {
		foreach ( (array) $ids as $id ) {
			$id = (int) $id;
			if ( 'post' === $type ) {
				if ( function_exists( 'rocket_clean_post' ) ) {
					rocket_clean_post( $id );
				}
				if ( function_exists( 'w3tc_flush_post' ) ) {
					w3tc_flush_post( $id );
				}
				do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook.
				continue;
			}
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			if ( function_exists( 'rocket_clean_term' ) ) {
				rocket_clean_term( $term->term_id, $term->taxonomy );
			}
			$link = get_term_link( $term );
			if ( is_string( $link ) ) {
				if ( function_exists( 'w3tc_flush_url' ) ) {
					w3tc_flush_url( $link );
				}
				do_action( 'litespeed_purge_url', $link ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook.
			}
		}//end foreach
	}

	/**
	 * Empties the whole page cache.
	 */
	public function purge_all(): void {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook.
		/**
		 * Fires when every cached page should be emptied: languages or URL
		 * settings changed.
		 */
		do_action( 'tonguana_cache_flush_all' );
	}

	/**
	 * Adds Vary: X-Tonguana to REST responses.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public function vary_rest( $response ) {
		if ( $response instanceof \WP_HTTP_Response ) {
			$headers = $response->get_headers();
			$vary    = isset( $headers['Vary'] ) ? (string) $headers['Vary'] : '';
			if ( false === stripos( $vary, RestLanguage::HEADER ) ) {
				$response->header( 'Vary', '' !== $vary ? $vary . ', ' . RestLanguage::HEADER : RestLanguage::HEADER );
			}
		}
		return $response;
	}

	/**
	 * Has WP Rocket cache ?lang= pages.
	 *
	 * @param mixed $query_strings Query strings WP Rocket caches.
	 * @return array
	 */
	public function rocket_query_strings( $query_strings ): array {
		$query_strings = (array) $query_strings;
		if ( Settings::URL_QUERY === $this->settings->url_mode() && ! in_array( 'lang', $query_strings, true ) ) {
			$query_strings[] = 'lang';
		}
		return $query_strings;
	}
}
