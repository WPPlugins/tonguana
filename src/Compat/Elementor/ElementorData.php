<?php
/**
 * Walks Elementor's element tree.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Finds and replaces the readable texts, links and content ids in
 * Elementor data (the decoded _elementor_data tree). Pure: what each widget
 * holds comes from the $fields_for callback, so this runs without Elementor.
 *
 * Two kinds of element are understood:
 * - classic widgets, whose settings are plain values named by their controls;
 * - atomic elements (Elementor 4), whose settings are typed values such as
 *   {"$$type": "escaped-html", "value": "Hello"}, recognised by their type.
 *
 * Settings driven by a dynamic tag (__dynamic__) are left alone: their value
 * is computed when the page is shown.
 */
final class ElementorData {

	/** Atomic value types holding readable text => passage format. */
	const ATOMIC_TEXT = array(
		'escaped-html' => 'text',
		'html'         => 'html',
		'html-v2'      => 'html',
		'html-v3'      => 'html',
	);

	/**
	 * Returns the tree with every text, link and id passed through the visitors.
	 *
	 * @param array    $elements   Elements.
	 * @param callable $fields_for Widget type => what it holds: array{
	 *                                 text: array<string, array{format: string, label: string}>,
	 *                                 repeaters: array<string, array{text: array, urls: string[]}>,
	 *                                 urls: string[],
	 *                                 ids: string[]
	 *                             } (names of settings; repeaters describe their rows the same way).
	 * @param callable $text       ( string $text, string $format, string $label ): string.
	 * @param callable $url        ( string $url ): string.
	 * @param callable $id         ( int $id ): int.
	 * @return array
	 */
	public static function walk( array $elements, callable $fields_for, callable $text, callable $url, callable $id ): array {
		foreach ( $elements as $index => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
				$settings = $element['settings'];
				if ( ! empty( $element['widgetType'] ) && is_string( $element['widgetType'] ) ) {
					$settings = self::classic( $settings, (array) $fields_for( $element['widgetType'] ), $text, $url, $id );
				}
				$element['settings'] = self::atomic( $settings, $text, $url, '' );
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$element['elements'] = self::walk( $element['elements'], $fields_for, $text, $url, $id );
			}
			$elements[ $index ] = $element;
		}
		return $elements;
	}

	/**
	 * The texts of a tree, in reading order, without duplicates.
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
			static function ( string $value ) {
				return $value;
			},
			static function ( int $value ) {
				return $value;
			}
		);
		return array_values( $found );
	}

	/**
	 * Whether a value is worth translating: it holds at least one letter.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_text( $value ): bool {
		return is_string( $value ) && '' !== trim( $value ) && 1 === preg_match( '/\p{L}/u', wp_strip_all_tags( $value ) );
	}

	/**
	 * A classic widget's settings.
	 *
	 * @param array    $settings Settings.
	 * @param array    $fields   What the widget holds (see walk()).
	 * @param callable $text     Text visitor.
	 * @param callable $url      URL visitor.
	 * @param callable $id       Id visitor.
	 */
	private static function classic( array $settings, array $fields, callable $text, callable $url, callable $id ): array {
		$dynamic = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : array();
		foreach ( (array) ( $fields['text'] ?? array() ) as $name => $field ) {
			if ( ! isset( $dynamic[ $name ] ) && isset( $settings[ $name ] ) && self::is_text( $settings[ $name ] ) ) {
				$settings[ $name ] = $text( $settings[ $name ], (string) $field['format'], (string) $field['label'] );
			}
		}
		foreach ( (array) ( $fields['repeaters'] ?? array() ) as $name => $row_fields ) {
			if ( isset( $settings[ $name ] ) && is_array( $settings[ $name ] ) ) {
				foreach ( $settings[ $name ] as $row => $item ) {
					if ( is_array( $item ) ) {
						$settings[ $name ][ $row ] = self::classic( $item, (array) $row_fields, $text, $url, $id );
					}
				}
			}
		}
		foreach ( (array) ( $fields['urls'] ?? array() ) as $name ) {
			if ( ! isset( $dynamic[ $name ] ) && isset( $settings[ $name ]['url'] ) && is_string( $settings[ $name ]['url'] ) && '' !== $settings[ $name ]['url'] ) {
				$settings[ $name ]['url'] = $url( $settings[ $name ]['url'] );
			}
		}
		foreach ( (array) ( $fields['ids'] ?? array() ) as $name ) {
			if ( isset( $settings[ $name ] ) && is_numeric( $settings[ $name ] ) && (int) $settings[ $name ] > 0 ) {
				$mapped            = $id( (int) $settings[ $name ] );
				$settings[ $name ] = is_string( $settings[ $name ] ) ? (string) $mapped : $mapped;
			}
		}
		return $settings;
	}

	/**
	 * Typed (atomic) values anywhere in a settings array.
	 *
	 * @param array    $value Settings, or part of them.
	 * @param callable $text  Text visitor.
	 * @param callable $url   URL visitor.
	 * @param string   $name  Name of the setting being visited (for labels).
	 */
	private static function atomic( array $value, callable $text, callable $url, string $name ): array {
		if ( isset( $value['$$type'] ) && is_string( $value['$$type'] ) && array_key_exists( 'value', $value ) ) {
			$type   = $value['$$type'];
			$label  = '' !== $name ? ucfirst( str_replace( '_', ' ', $name ) ) : 'Text';
			$format = self::ATOMIC_TEXT[ $type ] ?? '';
			if ( '' !== $format && self::is_text( $value['value'] ) ) {
				$value['value'] = $text( $value['value'], $format, $label );
				return $value;
			}
			if ( 'html-v2' === $type && isset( $value['value']['content'] ) && self::is_text( $value['value']['content'] ) ) {
				$value['value']['content'] = $text( $value['value']['content'], 'html', $label );
				return $value;
			}
			if ( 'html-v3' === $type && isset( $value['value']['content']['value'] ) && self::is_text( $value['value']['content']['value'] ) ) {
				$value['value']['content']['value'] = $text( $value['value']['content']['value'], 'html', $label );
				return $value;
			}
			if ( 'url' === $type && is_string( $value['value'] ) && '' !== $value['value'] ) {
				$value['value'] = $url( $value['value'] );
				return $value;
			}
		}//end if
		foreach ( $value as $key => $child ) {
			if ( is_array( $child ) && '__dynamic__' !== $key ) {
				$value[ $key ] = self::atomic( $child, $text, $url, is_string( $key ) ? $key : $name );
			}
		}
		return $value;
	}
}
