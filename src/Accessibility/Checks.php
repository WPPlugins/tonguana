<?php
/**
 * Accessibility checks on HTML.
 *
 * @package Tonguana
 */

namespace Tonguana\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Checks that take HTML as input and return what they found, so they can
 * be tested without fetching pages.
 *
 * - lang_matches(): the page's <html lang> names the language it is in,
 *   so screen readers read it with the right voice.
 * - language_links(): links to the site's other languages have text a
 *   screen reader can say (not just a flag image), and a lang attribute
 *   so a name such as "Deutsch" is pronounced in German.
 * - untranslated_alts(): alt text in a translation that is the same as
 *   in the original, so visitors who cannot see the image get it in the
 *   wrong language.
 */
final class Checks {

	/**
	 * The lang attribute of the <html> element, or null when it has none.
	 *
	 * @param string $html Page HTML.
	 */
	public static function html_lang( string $html ): ?string {
		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag( 'html' ) ) {
			return null;
		}
		$lang = $tags->get_attribute( 'lang' );
		return is_string( $lang ) && '' !== trim( $lang ) ? trim( $lang ) : null;
	}

	/**
	 * Whether a lang attribute names the expected language. Case and the
	 * separator are ignored; "fr" matches "fr-FR" and the other way round,
	 * but "fr-CA" does not match "fr-FR".
	 *
	 * @param string|null $lang     Attribute value.
	 * @param string      $expected BCP 47 tag, e.g. "fr-FR".
	 */
	public static function lang_matches( ?string $lang, string $expected ): bool {
		if ( null === $lang ) {
			return false;
		}
		$lang     = strtolower( str_replace( '_', '-', trim( $lang ) ) );
		$expected = strtolower( str_replace( '_', '-', trim( $expected ) ) );
		if ( $lang === $expected ) {
			return true;
		}
		$primary = static function ( string $tag ): string {
			return explode( '-', $tag )[0];
		};
		// One side gives only the language: compare languages.
		if ( false === strpos( $lang, '-' ) || false === strpos( $expected, '-' ) ) {
			return $primary( $lang ) === $primary( $expected );
		}
		return false;
	}

	/**
	 * Problems with links to the site's languages.
	 *
	 * @param string   $html    Page HTML.
	 * @param string[] $urls    The site's home URL in each language.
	 * @param string   $current The URL of the page's own language: a link to
	 *                          it needs text, but no lang attribute.
	 * @return array<int, array{href: string, problem: string}> problem is
	 *         'no_text' (nothing a screen reader can say, e.g. a flag image
	 *         without alt text) or 'no_lang' (text without a lang attribute).
	 */
	public static function language_links( string $html, array $urls, string $current = '' ): array {
		$targets = array();
		foreach ( $urls as $url ) {
			$targets[ self::normalize_url( (string) $url ) ] = true;
		}
		$current = '' !== $current ? self::normalize_url( $current ) : '';
		$found   = array();
		$tags    = new \WP_HTML_Tag_Processor( $html );
		$link    = null;
		while ( $tags->next_token() ) {
			$type = $tags->get_token_type();
			if ( '#tag' === $type ) {
				$name = $tags->get_tag();
				if ( 'A' === $name && $tags->is_tag_closer() ) {
					if ( $link ) {
						$problem = self::link_problem( $link );
						if ( $problem ) {
							$found[] = array(
								'href'    => $link['href'],
								'problem' => $problem,
							);
						}
					}
					$link = null;
					continue;
				}
				if ( $tags->is_tag_closer() ) {
					continue;
				}
				if ( 'A' === $name ) {
					$href = $tags->get_attribute( 'href' );
					$link = is_string( $href ) && isset( $targets[ self::normalize_url( $href ) ] )
						? array(
							'href'  => $href,
							'text'  => '',
							'label' => trim( (string) $tags->get_attribute( 'aria-label' ) . ' ' . (string) $tags->get_attribute( 'title' ) ),
							'lang'  => is_string( $tags->get_attribute( 'lang' ) ) || self::normalize_url( $href ) === $current,
					// hreflang names the target page's language, not the link text's.
						)
						: null;
					continue;
				}
				if ( $link && ( 'IMG' === $name || 'SVG' === $name ) ) {
					$alt            = 'IMG' === $name ? $tags->get_attribute( 'alt' ) : $tags->get_attribute( 'aria-label' );
					$link['label'] .= is_string( $alt ) ? ' ' . $alt : '';
				} elseif ( $link && in_array( $name, array( 'SPAN', 'DIV', 'BDI' ), true ) && is_string( $tags->get_attribute( 'lang' ) ) ) {
					$link['lang'] = true;
				}
			} elseif ( $link && '#text' === $type ) {
				$link['text'] .= $tags->get_modifiable_text();
			}//end if
		}//end while
		return $found;
	}

	/**
	 * What is wrong with one language link, if anything.
	 *
	 * @param array $link Collected link: text, label, lang.
	 */
	private static function link_problem( array $link ): string {
		$text = trim( html_entity_decode( (string) $link['text'], ENT_QUOTES, 'UTF-8' ) );
		// Flags drawn with regional-indicator emoji are not names either.
		$text = trim( (string) preg_replace( '/[\x{1F1E6}-\x{1F1FF}\s]+/u', ' ', $text ) );
		if ( '' === $text && '' === trim( (string) $link['label'] ) ) {
			return 'no_text';
		}
		if ( '' !== $text && ! $link['lang'] ) {
			return 'no_lang';
		}
		return '';
	}

	/**
	 * Alt texts of a translation that are the same as the original's.
	 *
	 * @param string $source Original content HTML.
	 * @param string $target Translated content HTML.
	 * @return string[] The repeated alt texts, once each.
	 */
	public static function untranslated_alts( string $source, string $target ): array {
		$original = array_flip( self::alts( $source ) );
		$repeated = array();
		foreach ( self::alts( $target ) as $alt ) {
			if ( isset( $original[ $alt ] ) ) {
				$repeated[ $alt ] = true;
			}
		}
		return array_keys( $repeated );
	}

	/**
	 * Alt texts of the images in some HTML that contain words (not just
	 * numbers or symbols), in order.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	public static function alts( string $html ): array {
		$alts = array();
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'img' ) ) {
			$alt = $tags->get_attribute( 'alt' );
			if ( is_string( $alt ) && preg_match( '/\p{L}{2,}/u', $alt ) ) {
				$alts[] = trim( $alt );
			}
		}
		return $alts;
	}

	/**
	 * A URL reduced for comparison: no scheme, no trailing slash.
	 *
	 * @param string $url URL.
	 */
	private static function normalize_url( string $url ): string {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES, 'UTF-8' );
		$url = (string) preg_replace( '#^https?:#i', '', $url );
		return rtrim( strtolower( $url ), '/' );
	}
}
