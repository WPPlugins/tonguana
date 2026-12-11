<?php
/**
 * Walks Bricks element arrays.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Bricks;

defined( 'ABSPATH' ) || exit;

/**
 * Finds and replaces the readable texts and links of a Bricks content area
 * (_bricks_page_content_2, _header_2, _footer_2): a flat array of elements
 * { id, name, parent (0 at the root), children, settings }. Pure.
 *
 * What an element holds comes from $fields_for( name ): known text and
 * editor controls, and repeaters. Settings starting with "_" are styles and
 * meta (classes, conditions, attributes) and are never touched. Any link
 * object ({ type, url, postId, … }) is passed to the link visitor.
 */
final class BricksData {

	/** Setting keys that hold prose in any element (and repeater row). */
	const COMMON_TEXT = array( 'text', 'title', 'subtitle', 'content', 'label', 'description', 'caption', 'captionCustom', 'altText', 'buttonText', 'readMore', 'placeholder', 'meta', 'heading' );

	/**
	 * Returns the area with every text and link passed through the visitors.
	 *
	 * @param array    $elements   Elements.
	 * @param callable $fields_for Element name => array{text: array<string, array{format: string, label: string}>, repeaters: string[]}.
	 * @param callable $text       ( string $text, string $format, string $label ): string.
	 * @param callable $link       ( array $link ): array.
	 * @return array
	 */
	public static function walk( array $elements, callable $fields_for, callable $text, callable $link ): array {
		foreach ( self::ordered( $elements ) as $index ) {
			$element = $elements[ $index ];
			if ( ! is_array( $element ) || ! isset( $element['settings'] ) || ! is_array( $element['settings'] ) ) {
				continue;
			}
			$fields                         = (array) $fields_for( (string) ( $element['name'] ?? '' ) );
			$elements[ $index ]['settings'] = self::settings( $element['settings'], $fields, $text, $link, 0 );
		}
		return $elements;
	}

	/**
	 * Texts of an area in page order, without duplicates.
	 *
	 * @param array    $elements   Elements.
	 * @param callable $fields_for See walk().
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public static function passages( array $elements, callable $fields_for ): array {
		$found = array();
		self::walk(
			$elements,
			$fields_for,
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
			static function ( array $value ) {
				return $value;
			}
		);
		return array_values( $found );
	}

	/**
	 * Whether a value is prose: letters outside dynamic data tags ({post_title}),
	 * and not a URL.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_text( $value ): bool {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return false;
		}
		$plain = trim( (string) preg_replace( '/\{[^{}\s]+\}/', '', wp_strip_all_tags( $value ) ) );
		if ( preg_match( '#^(https?:)?//|^mailto:|^tel:#i', $plain ) ) {
			return false;
		}
		return 1 === preg_match( '/\p{L}/u', $plain );
	}

	/**
	 * Whether a value is a Bricks link object.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_link( $value ): bool {
		return is_array( $value ) && isset( $value['type'] ) && is_string( $value['type'] ) && ( isset( $value['url'] ) || isset( $value['postId'] ) );
	}

	/**
	 * An element's (or repeater row's) settings.
	 *
	 * @param array    $settings Settings.
	 * @param array    $fields   What they hold.
	 * @param callable $text     Text visitor.
	 * @param callable $link     Link visitor.
	 * @param int      $depth    Nesting depth.
	 */
	private static function settings( array $settings, array $fields, callable $text, callable $link, int $depth ): array {
		$known     = (array) ( $fields['text'] ?? array() );
		$repeaters = array_map( 'strval', (array) ( $fields['repeaters'] ?? array() ) );
		foreach ( $settings as $key => $value ) {
			$key = (string) $key;
			if ( '' === $key || '_' === $key[0] ) {
				continue;
			}
			if ( self::is_link( $value ) ) {
				$settings[ $key ] = $link( $value );
				continue;
			}
			if ( is_string( $value ) && ( isset( $known[ $key ] ) || in_array( $key, self::COMMON_TEXT, true ) ) && self::is_text( $value ) ) {
				$format           = isset( $known[ $key ] ) ? (string) $known[ $key ]['format'] : ( wp_strip_all_tags( $value ) !== $value ? 'html' : 'text' );
				$label            = isset( $known[ $key ] ) ? (string) $known[ $key ]['label'] : ucfirst( $key );
				$settings[ $key ] = $text( $value, $format, $label );
				continue;
			}
			// Repeaters: lists of rows (accordion items, tabs, list items, slides…).
			if ( is_array( $value ) && $depth < 3 && ( in_array( $key, $repeaters, true ) || self::is_rows( $value ) ) ) {
				foreach ( $value as $row => $item ) {
					if ( is_array( $item ) ) {
						$value[ $row ] = self::settings( $item, array(), $text, $link, $depth + 1 );
					}
				}
				$settings[ $key ] = $value;
			}
		}//end foreach
		return $settings;
	}

	/**
	 * Whether a value looks like repeater rows: a list of arrays.
	 *
	 * @param array $value Value.
	 */
	private static function is_rows( array $value ): bool {
		if ( ! $value || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) || self::is_link( $item ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Indexes of elements in page order (depth first, following children).
	 *
	 * @param array $elements Elements.
	 * @return int[]|string[]
	 */
	private static function ordered( array $elements ): array {
		$by_id = array();
		foreach ( $elements as $index => $element ) {
			if ( is_array( $element ) && isset( $element['id'] ) ) {
				$by_id[ (string) $element['id'] ] = $index;
			}
		}
		$order = array();
		$visit = static function ( $index ) use ( &$visit, &$order, $elements, $by_id ) {
			if ( isset( $order[ $index ] ) ) {
				return;
			}
			$order[ $index ] = true;
			foreach ( (array) ( $elements[ $index ]['children'] ?? array() ) as $child ) {
				if ( isset( $by_id[ (string) $child ] ) ) {
					$visit( $by_id[ (string) $child ] );
				}
			}
		};
		foreach ( $elements as $index => $element ) {
			$parent = is_array( $element ) ? ( $element['parent'] ?? 0 ) : 0;
			if ( empty( $parent ) || ! isset( $by_id[ (string) $parent ] ) ) {
				$visit( $index );
			}
		}
		foreach ( array_keys( $elements ) as $index ) {
			$order[ $index ] = true;
			// Anything unreachable, at the end.
		}
		return array_keys( $order );
	}
}
