<?php
/**
 * Template functions for themes.
 *
 * @package Tonguana
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tonguana_switcher' ) ) {
	/**
	 * Prints (or returns) the language switcher.
	 *
	 * @param array $options style (list|dropdown), display (native|name|code), hideCurrent, hideUntranslated, echo.
	 * @return string
	 */
	function tonguana_switcher( array $options = array() ) {
		$echo = ! isset( $options['echo'] ) || $options['echo'];
		unset( $options['echo'] );
		wp_enqueue_style( 'tonguana-switcher' );
		$html = \Tonguana\Plugin::instance()->switcher()->render( $options );
		if ( $echo ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Switcher::render().
		}
		return $html;
	}
}

if ( ! function_exists( 'tonguana_current' ) ) {
	/**
	 * Code of the language the current page is in, e.g. "fr".
	 */
	function tonguana_current(): string {
		return \Tonguana\Plugin::instance()->context()->current_code();
	}
}

if ( ! function_exists( 'tonguana_translation' ) ) {
	/**
	 * Id of a post's translation in a language, or null.
	 *
	 * @param int    $post_id Post id.
	 * @param string $lang    Language code (defaults to the current language).
	 */
	function tonguana_translation( int $post_id, string $lang = '' ): ?int {
		$lang = '' !== $lang ? $lang : tonguana_current();
		return \Tonguana\Plugin::instance()->translations()->get_translation( 'post', $post_id, $lang );
	}
}

if ( ! function_exists( 'tonguana_register_string' ) ) {
	/**
	 * Registers a string so it can be translated on Languages → Strings.
	 * Call it on "init" or later.
	 *
	 * @param string $name      Unique key, e.g. "mytheme_footer_text".
	 * @param string $text      Text in the default language.
	 * @param string $label     Label on the Strings screen.
	 * @param string $group     Group heading on the Strings screen (e.g. your theme's name).
	 * @param bool   $multiline Whether to show a textarea.
	 */
	function tonguana_register_string( string $name, string $text, string $label = '', string $group = '', bool $multiline = false ): void {
		\Tonguana\Plugin::instance()->strings()->register( $name, $text, $label, $group, $multiline );
	}
}

if ( ! function_exists( 'tonguana_string' ) ) {
	/**
	 * A registered string in the current language (falls back to $text).
	 *
	 * @param string $name String key.
	 * @param string $text Text in the default language.
	 */
	function tonguana_string( string $name, string $text ): string {
		return \Tonguana\Plugin::instance()->strings()->translate( sanitize_key( $name ), $text );
	}
}

// -------------------------------------------------------------------------
// Contract for other Astute plugins (docs: astute-seo-toolkit/docs/portfolio-spec.md §12).
// Callers check function_exists() first, so each plugin also works alone.
// -------------------------------------------------------------------------

if ( ! function_exists( 'tonguana_default' ) ) {
	/**
	 * Code of the default language ('' when none is configured).
	 */
	function tonguana_default(): string {
		$default = \Tonguana\Plugin::instance()->languages()->default_language();
		return $default ? $default->code() : '';
	}
}

if ( ! function_exists( 'tonguana_of_post' ) ) {
	/**
	 * Language code of a post; content with no language counts as the default.
	 *
	 * @param int $post_id Post id.
	 */
	function tonguana_of_post( int $post_id ): string {
		$lang = \Tonguana\Plugin::instance()->translations()->get_language( 'post', $post_id );
		return $lang ? $lang : tonguana_default();
	}
}

if ( ! function_exists( 'tonguana_locale_of_post' ) ) {
	/**
	 * WordPress locale of a post's language, e.g. "fr_FR" ('' when unknown).
	 *
	 * @param int $post_id Post id.
	 */
	function tonguana_locale_of_post( int $post_id ): string {
		$language = \Tonguana\Plugin::instance()->languages()->get( tonguana_of_post( $post_id ) );
		return $language ? $language->locale() : '';
	}
}

if ( ! function_exists( 'tonguana_hreflang_post' ) ) {
	/**
	 * The hreflang code => URL pairs for a post's published translations,
	 * itself and x-default included; [] when fewer than two exist.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, string>
	 */
	function tonguana_hreflang_post( int $post_id ): array {
		$plugin = \Tonguana\Plugin::instance();
		$post   = get_post( $post_id );
		if ( ! $post || ! $plugin->settings()->is_translated_post_type( $post->post_type ) ) {
			return array();
		}
		return ( new \Tonguana\Frontend\Hreflang( $plugin->alternates(), $plugin->languages() ) )->build( $plugin->alternates()->for_post( $post ) );
	}
}

if ( ! function_exists( 'tonguana_hreflang_term' ) ) {
	/**
	 * The hreflang code => URL pairs for a term archive; [] when fewer than two exist.
	 *
	 * @param int $term_id Term id.
	 * @return array<string, string>
	 */
	function tonguana_hreflang_term( int $term_id ): array {
		$plugin = \Tonguana\Plugin::instance();
		$term   = get_term( $term_id );
		if ( ! $term instanceof \WP_Term || ! $plugin->settings()->is_translated_taxonomy( $term->taxonomy ) ) {
			return array();
		}
		return ( new \Tonguana\Frontend\Hreflang( $plugin->alternates(), $plugin->languages() ) )->build( $plugin->alternates()->for_term( $term ) );
	}
}

if ( ! function_exists( 'tonguana_og_locale_alternates' ) ) {
	/**
	 * Locales of the current page's other published translations, for
	 * og:locale:alternate (printed by the SEO plugin that prints og:locale).
	 *
	 * @return string[]
	 */
	function tonguana_og_locale_alternates(): array {
		$plugin  = \Tonguana\Plugin::instance();
		$current = $plugin->context()->current_code();
		$locales = array();
		foreach ( $plugin->alternates()->all() as $entry ) {
			if ( $entry['translated'] && $entry['language']->code() !== $current ) {
				$locales[] = $entry['language']->locale();
			}
		}
		return is_404() || is_search() ? array() : $locales;
	}
}

if ( ! function_exists( 'tonguana_is_rtl' ) ) {
	/**
	 * Whether a language (default: the current one) is written right to left.
	 *
	 * @param string $lang Language code.
	 */
	function tonguana_is_rtl( string $lang = '' ): bool {
		$lang     = '' !== $lang ? $lang : tonguana_current();
		$language = \Tonguana\Plugin::instance()->languages()->get( $lang );
		return $language ? $language->is_rtl() : false;
	}
}

if ( ! function_exists( 'tonguana_rtl_codes' ) ) {
	/**
	 * Codes of the configured right-to-left languages.
	 *
	 * @return string[]
	 */
	function tonguana_rtl_codes(): array {
		$codes = array();
		foreach ( \Tonguana\Plugin::instance()->languages()->all() as $code => $language ) {
			if ( $language->is_rtl() ) {
				$codes[] = $code;
			}
		}
		return $codes;
	}
}

if ( ! function_exists( 'tonguana_home_url' ) ) {
	/**
	 * Home page URL of a language ('' for an unknown language).
	 *
	 * @param string $lang Language code.
	 */
	function tonguana_home_url( string $lang ): string {
		$plugin = \Tonguana\Plugin::instance();
		return $plugin->languages()->exists( $lang ) ? $plugin->alternates()->home( $lang ) : '';
	}
}
