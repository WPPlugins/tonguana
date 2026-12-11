<?php
/**
 * Divi 5 layouts: divi/* blocks.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Divi;

defined( 'ABSPATH' ) || exit;

/**
 * Finds and replaces the readable texts and links of a Divi 5 layout, which
 * Divi stores in post_content as divi/* blocks with JSON attributes. Pure.
 *
 * In Divi 5 a module's content lives under "<part>.innerContent", per
 * breakpoint and state ("desktop": {"value": …, "hover": …}), as Divi's
 * conversion outlines show (title.innerContent.*.text,
 * button.innerContent.*.linkUrl, content.innerContent.*). A value is either
 * the text itself, or an object whose text, title and alt are prose and
 * whose url and linkUrl are links (src, an image, is left alone).
 */
final class DiviBlocks {

	/** Keys of innerContent objects holding prose. */
	const TEXT_KEYS = array( 'text', 'title', 'alt', 'label', 'currency', 'per', 'subtitle' );

	/** Keys of innerContent objects holding links. */
	const URL_KEYS = array( 'url', 'linkUrl' );

	/**
	 * Whether content is a Divi 5 layout.
	 *
	 * @param string $content Post content.
	 */
	public static function is_layout( string $content ): bool {
		return false !== strpos( $content, '<!-- wp:divi/' );
	}

	/**
	 * Returns the blocks with every text and link passed through the visitors.
	 *
	 * @param array    $blocks Parsed blocks.
	 * @param callable $text   ( string $text, string $format, string $label ): string.
	 * @param callable $url    ( string $url ): string.
	 * @return array
	 */
	public static function walk( array $blocks, callable $text, callable $url ): array {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( isset( $block['blockName'] ) && is_string( $block['blockName'] ) && 0 === strpos( $block['blockName'], 'divi/' ) && ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
				foreach ( $block['attrs'] as $part => $value ) {
					if ( is_array( $value ) && isset( $value['innerContent'] ) && is_array( $value['innerContent'] ) ) {
						$label                                   = ucfirst( (string) $part );
						$format                                  = 'content' === $part ? 'html' : '';
						$block['attrs'][ $part ]['innerContent'] = self::breakpoints( $value['innerContent'], $text, $url, $label, $format );
					}
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::walk( $block['innerBlocks'], $text, $url );
			}
			$blocks[ $index ] = $block;
		}
		return $blocks;
	}

	/**
	 * The texts of a layout in reading order, without duplicates.
	 *
	 * @param string $content Post content.
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public static function passages( string $content ): array {
		$found = array();
		self::walk(
			parse_blocks( $content ),
			static function ( string $value, string $format, string $label ) use ( &$found ) {
				$key = $format . "\0" . trim( $value );
				if ( ! isset( $found[ $key ] ) ) {
					$found[ $key ] = array(
						'text'   => $value,
						'format' => $format,
						'label'  => $label,
					);
				}
				return $value;
			},
			static function ( string $value ) {
				return $value;
			}
		);
		return array_values( $found );
	}

	/**
	 * The values of an innerContent, per breakpoint and state.
	 *
	 * @param array    $inner  Breakpoint => state => value.
	 * @param callable $text   Text visitor.
	 * @param callable $url    URL visitor.
	 * @param string   $label  Label.
	 * @param string   $format 'html', or '' to decide from the value.
	 */
	private static function breakpoints( array $inner, callable $text, callable $url, string $label, string $format ): array {
		foreach ( $inner as $breakpoint => $states ) {
			if ( ! is_array( $states ) ) {
				continue;
			}
			foreach ( $states as $state => $value ) {
				$inner[ $breakpoint ][ $state ] = self::value( $value, $text, $url, $label, $format );
			}
		}
		return $inner;
	}

	/**
	 * One value: prose itself, or an object of prose and links.
	 *
	 * @param mixed    $value  Value.
	 * @param callable $text   Text visitor.
	 * @param callable $url    URL visitor.
	 * @param string   $label  Label.
	 * @param string   $format Format, or ''.
	 * @return mixed
	 */
	private static function value( $value, callable $text, callable $url, string $label, string $format ) {
		if ( is_string( $value ) ) {
			return DiviShortcodes::is_text( $value ) ? $text( $value, '' !== $format ? $format : self::format( $value ), $label ) : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( in_array( $key, self::TEXT_KEYS, true ) && is_string( $item ) && DiviShortcodes::is_text( $item ) ) {
				$value[ $key ] = $text( $item, self::format( $item ), $label );
			} elseif ( in_array( $key, self::URL_KEYS, true ) && is_string( $item ) && '' !== $item ) {
				$value[ $key ] = $url( $item );
			}
		}
		return $value;
	}

	/**
	 * 'html' when the value holds tags.
	 *
	 * @param string $value Value.
	 */
	private static function format( string $value ): string {
		return wp_strip_all_tags( $value ) !== $value ? 'html' : 'text';
	}
}
