<?php
/**
 * Walks Beaver Builder layout data.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\BeaverBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Finds and replaces the readable texts and links of a Beaver Builder layout
 * (_fl_builder_data): a flat list of nodes – rows, column groups, columns,
 * modules – each with a settings object. Only modules hold content; what a
 * module holds comes from the $fields_for callback, so this runs without
 * Beaver Builder. Nodes and settings are objects, and stay objects.
 */
final class BeaverData {

	/**
	 * Returns the layout with every text and link passed through the visitors.
	 *
	 * @param array    $nodes      Node id => node (object or array).
	 * @param callable $fields_for Module slug => array{text: array<string, array{format: string, label: string}>, repeaters: array<string, array>, urls: string[]}.
	 * @param callable $text       ( string $text, string $format, string $label ): string.
	 * @param callable $url        ( string $url ): string.
	 * @return array
	 */
	public static function walk( array $nodes, callable $fields_for, callable $text, callable $url ): array {
		$out = array();
		foreach ( self::ordered( $nodes ) as $id => $node ) {
			$node = is_object( $node ) ? clone $node : $node;
			if ( 'module' === self::get( $node, 'type' ) ) {
				$settings = self::get( $node, 'settings' );
				$slug     = (string) self::get( $settings, 'type' );
				if ( '' !== $slug && ( is_object( $settings ) || is_array( $settings ) ) ) {
					$node = self::set( $node, 'settings', self::settings( $settings, (array) $fields_for( $slug ), $text, $url ) );
				}
			}
			$out[ $id ] = $node;
		}
		// Keep the stored order of keys.
		return array_replace( array_intersect_key( $nodes, $out ), $out );
	}

	/**
	 * The texts of a layout in reading order (rows, then columns, then
	 * modules by position), without duplicates.
	 *
	 * @param array    $nodes      Nodes.
	 * @param callable $fields_for See walk().
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public static function passages( array $nodes, callable $fields_for ): array {
		$found = array();
		self::walk(
			$nodes,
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
			}
		);
		return array_values( $found );
	}

	/**
	 * Whether a value is prose worth translating: it has a letter and is not a URL.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_text( $value ): bool {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return false;
		}
		$plain = trim( wp_strip_all_tags( $value ) );
		if ( preg_match( '#^(https?:)?//|^/[^\s]*$|^mailto:|^tel:#i', $plain ) ) {
			return false;
		}
		return 1 === preg_match( '/\p{L}/u', $plain );
	}

	/**
	 * A module's (or repeater row's) settings.
	 *
	 * @param object|array $settings Settings.
	 * @param array        $fields   What they hold.
	 * @param callable     $text     Text visitor.
	 * @param callable     $url      URL visitor.
	 * @return object|array
	 */
	private static function settings( $settings, array $fields, callable $text, callable $url ) {
		$settings = is_object( $settings ) ? clone $settings : $settings;
		foreach ( (array) ( $fields['text'] ?? array() ) as $name => $field ) {
			$value = self::get( $settings, $name );
			if ( is_array( $value ) ) {
				// Fields with "multiple" hold a list of texts.
				foreach ( $value as $index => $item ) {
					if ( self::is_text( $item ) ) {
						$value[ $index ] = $text( $item, (string) $field['format'], (string) $field['label'] );
					}
				}
				$settings = self::set( $settings, $name, $value );
			} elseif ( self::is_text( $value ) ) {
				$settings = self::set( $settings, $name, $text( $value, (string) $field['format'], (string) $field['label'] ) );
			}
		}
		foreach ( (array) ( $fields['repeaters'] ?? array() ) as $name => $row_fields ) {
			$rows = self::get( $settings, $name );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $index => $row ) {
					if ( is_object( $row ) || is_array( $row ) ) {
						$rows[ $index ] = self::settings( $row, (array) $row_fields, $text, $url );
					}
				}
				$settings = self::set( $settings, $name, $rows );
			}
		}
		foreach ( (array) ( $fields['urls'] ?? array() ) as $name ) {
			$value = self::get( $settings, $name );
			if ( is_string( $value ) && '' !== $value ) {
				$settings = self::set( $settings, $name, $url( $value ) );
			}
		}
		return $settings;
	}

	/**
	 * Nodes sorted for reading: by depth, then position.
	 *
	 * @param array $nodes Nodes.
	 * @return array
	 */
	private static function ordered( array $nodes ): array {
		$keys = array_keys( $nodes );
		usort(
			$keys,
			static function ( $a, $b ) use ( $nodes ) {
				return self::path( $nodes, $a ) <=> self::path( $nodes, $b );
			}
		);
		$sorted = array();
		foreach ( $keys as $key ) {
			$sorted[ $key ] = $nodes[ $key ];
		}
		return $sorted;
	}

	/**
	 * Positions from the root down to a node, for sorting in page order.
	 *
	 * @param array      $nodes Nodes.
	 * @param int|string $id    Node id.
	 * @return int[]
	 */
	private static function path( array $nodes, $id ): array {
		$path = array();
		$seen = array();
		// Rows have no parent (null): stop there instead of using null as a key.
		while ( ( is_int( $id ) || ( is_string( $id ) && '' !== $id ) ) && isset( $nodes[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			array_unshift( $path, (int) self::get( $nodes[ $id ], 'position' ) );
			$id = self::get( $nodes[ $id ], 'parent' );
		}
		return $path;
	}

	/**
	 * A property of an object or key of an array.
	 *
	 * @param mixed  $holder Object or array.
	 * @param string $name   Name.
	 * @return mixed
	 */
	private static function get( $holder, string $name ) {
		if ( is_object( $holder ) ) {
			return $holder->$name ?? null;
		}
		return is_array( $holder ) ? ( $holder[ $name ] ?? null ) : null;
	}

	/**
	 * Sets a property of an object or key of an array.
	 *
	 * @param object|array $holder Object or array.
	 * @param string       $name   Name.
	 * @param mixed        $value  Value.
	 * @return object|array
	 */
	private static function set( $holder, string $name, $value ) {
		if ( is_object( $holder ) ) {
			$holder->$name = $value;
		} else {
			$holder[ $name ] = $value;
		}
		return $holder;
	}
}
