<?php
/**
 * Divi 4 layouts: et_pb_* shortcodes.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Divi;

defined( 'ABSPATH' ) || exit;

/**
 * Finds and replaces the readable texts and links of a Divi 4 layout, which
 * Divi stores in post_content as nested et_pb_* shortcodes. Pure.
 *
 * - Text attributes (title, button_text, alt, subtitle…) and links
 *   (url, button_url…), as listed in Divi's own Divi 4 → Divi 5 conversion
 *   outlines. Divi stores "[" and "]" in attribute values as %91 and %93,
 *   and a double quote as %22; values are decoded for translation and
 *   encoded again when written back.
 * - The content of a module that holds no other module (a Text module, the
 *   body of a Blurb, a Toggle or a Tab) is one HTML passage.
 *
 * Only the changed attribute values are rewritten; everything else in the
 * shortcode is left byte for byte.
 */
final class DiviShortcodes {

	/** Attributes holding prose. */
	const TEXT_ATTRIBUTES = array( 'title', 'button_text', 'button_one_text', 'button_two_text', 'alt', 'title_text', 'subtitle', 'subhead', 'heading', 'author', 'job_title', 'company_name', 'position', 'currency', 'per', 'more_text', 'read_more_text', 'description', 'caption', 'name_field_text', 'email_field_text', 'submit_button_text', 'success_message', 'footer_content', 'header_content', 'label' );

	/** Attributes holding links. */
	const URL_ATTRIBUTES = array( 'url', 'button_url', 'button_one_url', 'button_two_url', 'link_option_url', 'title_url', 'link_url' );

	/**
	 * Returns the layout with every text and link passed through the visitors.
	 *
	 * @param string   $content Layout (post_content).
	 * @param callable $text    ( string $text, string $format, string $label ): string.
	 * @param callable $url     ( string $url ): string.
	 */
	public static function walk( string $content, callable $text, callable $url ): string {
		if ( false === strpos( $content, '[et_pb_' ) ) {
			return $content;
		}
		preg_match_all( '/\[(et_pb_[a-zA-Z0-9_]+)/', $content, $tags );
		$tags  = array_values( array_unique( $tags[1] ) );
		$regex = '/' . get_shortcode_regex( $tags ) . '/s';
		return (string) preg_replace_callback(
			$regex,
			static function ( $m ) use ( $text, $url ) {
				// $m: 1 [ escape, 2 tag, 3 attributes, 4 self-closing /, 5 content, 6 ] escape.
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return $m[0];
				}
				$tag     = $m[2];
				$attrs   = self::attributes( $m[3], $text, $url );
				$content = $m[5];
				if ( '' !== $content ) {
					$content = false !== strpos( $content, '[et_pb_' )
						? self::walk( $content, $text, $url )
						: ( self::is_text( $content ) ? self::keep_space( $content, $text( trim( $content ), 'html', self::label( $tag ) ) ) : $content );
				}
				$closer = '[/' . $tag . ']';
				$closed = '' === $m[4] && substr( $m[0], -strlen( $closer ) ) === $closer;
				return '[' . $tag . $attrs . $m[4] . ']' . ( $closed ? $content . '[/' . $tag . ']' : '' );
			},
			$content
		);
	}

	/**
	 * The texts of a layout in reading order, without duplicates.
	 *
	 * @param string $content Layout.
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public static function passages( string $content ): array {
		$found = array();
		self::walk(
			$content,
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
	 * Decodes an attribute value as Divi stores it.
	 *
	 * @param string $value Stored value.
	 */
	public static function decode( string $value ): string {
		return str_replace( array( '%22', '%91', '%93' ), array( '"', '[', ']' ), $value );
	}

	/**
	 * Encodes a value for a Divi shortcode attribute.
	 *
	 * @param string $value Value.
	 */
	public static function encode( string $value ): string {
		return str_replace( array( '"', '[', ']' ), array( '%22', '%91', '%93' ), $value );
	}

	/**
	 * Whether a value holds prose (a letter, outside tags).
	 *
	 * @param string $value Value.
	 */
	public static function is_text( string $value ): bool {
		$plain = trim( wp_strip_all_tags( $value ) );
		return '' !== $plain && ! preg_match( '#^(https?:)?//|^mailto:|^tel:#i', $plain ) && 1 === preg_match( '/\p{L}/u', $plain );
	}

	/**
	 * Rewrites the translatable values of an attribute string, leaving the rest as is.
	 *
	 * @param string   $attrs Attribute string (with its leading space).
	 * @param callable $text  Text visitor.
	 * @param callable $url   URL visitor.
	 */
	private static function attributes( string $attrs, callable $text, callable $url ): string {
		return (string) preg_replace_callback(
			'/(\s)([a-zA-Z0-9_\-]+)="([^"]*)"/',
			static function ( $m ) use ( $text, $url ) {
				$name  = $m[2];
				$value = self::decode( $m[3] );
				if ( in_array( $name, self::TEXT_ATTRIBUTES, true ) && self::is_text( $value ) ) {
					$value = $text( $value, wp_strip_all_tags( $value ) !== $value ? 'html' : 'text', ucfirst( str_replace( '_', ' ', $name ) ) );
				} elseif ( in_array( $name, self::URL_ATTRIBUTES, true ) && '' !== $value ) {
					$value = $url( $value );
				} else {
					return $m[0];
				}
				return $m[1] . $name . '="' . self::encode( $value ) . '"';
			},
			$attrs
		);
	}

	/**
	 * A label for a module's content.
	 *
	 * @param string $tag Shortcode tag.
	 */
	private static function label( string $tag ): string {
		return ucfirst( str_replace( '_', ' ', substr( $tag, 6 ) ) );
	}

	/**
	 * Puts the original's surrounding white space around a translation.
	 *
	 * @param string $original    Original.
	 * @param string $translation Translation.
	 */
	private static function keep_space( string $original, string $translation ): string {
		preg_match( '/^\s*/', $original, $lead );
		preg_match( '/\s*$/', $original, $trail );
		return ( $lead[0] ?? '' ) . $translation . ( $trail[0] ?? '' );
	}
}
