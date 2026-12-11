<?php
/**
 * Translating passages from a string dictionary.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Translates a passage from a dictionary of original => translation, the
 * way TranslatePress stores them. Pure.
 *
 * TranslatePress translates text nodes: "We bake with <strong>love</strong>."
 * is three strings, "We bake with", "love" and "." – unless someone merged
 * them into one "translation block", which holds the whole inner HTML. So a
 * passage is looked up whole, then as the inside of its outer tag, then text
 * node by text node, keeping the tags and the white space around them.
 */
final class StringMatcher {

	/**
	 * The strings to look up for a passage.
	 *
	 * @param string $text   Passage.
	 * @param string $format 'html' or 'text'.
	 * @return string[]
	 */
	public static function candidates( string $text, string $format ): array {
		$found = array( trim( $text ) );
		if ( 'html' === $format ) {
			$inner = self::inner( $text );
			if ( null !== $inner ) {
				$found[] = trim( $inner['inner'] );
			}
			foreach ( self::text_nodes( $text ) as $node ) {
				$found[] = trim( $node );
			}
		}
		$all = array();
		foreach ( $found as $candidate ) {
			if ( '' !== $candidate ) {
				$all[] = $candidate;
				$all[] = html_entity_decode( $candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * Translates a passage, or returns null when the dictionary has nothing for it.
	 *
	 * @param string                $text       Passage.
	 * @param string                $format     'html' or 'text'.
	 * @param array<string, string> $dictionary Original => translation.
	 */
	public static function translate( string $text, string $format, array $dictionary ): ?string {
		$whole = self::lookup( trim( $text ), $dictionary );
		if ( null !== $whole ) {
			return self::keep_space( $text, $whole );
		}
		if ( 'html' !== $format ) {
			return null;
		}
		$inner = self::inner( $text );
		if ( null !== $inner ) {
			$translated = self::lookup( trim( $inner['inner'] ), $dictionary );
			if ( null !== $translated ) {
				return $inner['open'] . self::keep_space( $inner['inner'], $translated ) . $inner['close'];
			}
		}
		$pieces = preg_split( '/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $pieces ) ) {
			return null;
		}
		$changed = 0;
		foreach ( $pieces as $index => $piece ) {
			if ( '' === trim( $piece ) || '<' === $piece[0] ) {
				continue;
			}
			$translated = self::lookup( trim( $piece ), $dictionary );
			if ( null !== $translated ) {
				$pieces[ $index ] = self::keep_space( $piece, $translated );
				++$changed;
			}
		}
		return $changed ? implode( '', $pieces ) : null;
	}

	/**
	 * A translation, trying the text as stored and with entities decoded.
	 *
	 * @param string                $text       Text.
	 * @param array<string, string> $dictionary Dictionary.
	 */
	private static function lookup( string $text, array $dictionary ): ?string {
		if ( '' === $text ) {
			return null;
		}
		if ( isset( $dictionary[ $text ] ) && '' !== $dictionary[ $text ] ) {
			return $dictionary[ $text ];
		}
		$decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return isset( $dictionary[ $decoded ] ) && '' !== $dictionary[ $decoded ] ? $dictionary[ $decoded ] : null;
	}

	/**
	 * Puts the original's leading and trailing white space around a translation.
	 *
	 * @param string $original    Original.
	 * @param string $translation Translation.
	 */
	private static function keep_space( string $original, string $translation ): string {
		preg_match( '/^\s*/u', $original, $lead );
		preg_match( '/\s*$/u', $original, $trail );
		return ( $lead[0] ?? '' ) . trim( $translation ) . ( $trail[0] ?? '' );
	}

	/**
	 * Splits "<p class="x">inside</p>" into its tags and inside, when the
	 * passage is one element.
	 *
	 * @param string $html HTML.
	 * @return array{open: string, inner: string, close: string}|null
	 */
	private static function inner( string $html ): ?array {
		if ( preg_match( '/^(\s*<([a-z][a-z0-9]*)\b[^>]*>)(.*)(<\/\2>\s*)$/is', $html, $m ) ) {
			return array(
				'open'  => $m[1],
				'inner' => $m[3],
				'close' => $m[4],
			);
		}
		return null;
	}

	/**
	 * Text between tags that holds letters or digits.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function text_nodes( string $html ): array {
		$pieces = preg_split( '/<[^>]*>/', $html );
		return array_values(
			array_filter(
				is_array( $pieces ) ? $pieces : array(),
				static function ( $piece ) {
					return 1 === preg_match( '/[\p{L}\p{N}]/u', $piece );
				}
			)
		);
	}
}
