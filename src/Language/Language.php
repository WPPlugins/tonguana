<?php
/**
 * Language value object.
 *
 * @package Tonguana
 */

namespace Tonguana\Language;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable site language.
 */
final class Language {

	/**
	 * Short code used in URLs and stored in the translations table, e.g. "fr" or "pt-br".
	 *
	 * @var string
	 */
	private $code;

	/**
	 * WordPress locale, e.g. "fr_FR".
	 *
	 * @var string
	 */
	private $locale;

	/**
	 * English name, e.g. "French".
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Name in the language itself, e.g. "Français".
	 *
	 * @var string
	 */
	private $native_name;

	/**
	 * Whether the language is written right to left.
	 *
	 * @var bool
	 */
	private $rtl;

	/**
	 * Constructor. Use Language::from_array() for untrusted input.
	 *
	 * @param string $code        Language code.
	 * @param string $locale      WordPress locale.
	 * @param string $name        English name.
	 * @param string $native_name Native name.
	 * @param bool   $rtl         Right-to-left.
	 */
	public function __construct( string $code, string $locale, string $name, string $native_name = '', bool $rtl = false ) {
		$this->code        = $code;
		$this->locale      = $locale;
		$this->name        = $name;
		$this->native_name = '' !== $native_name ? $native_name : $name;
		$this->rtl         = $rtl;
	}

	/**
	 * Validates and builds a language from an array.
	 *
	 * @param array $data Keys: code, locale, name, native_name (optional), rtl (optional).
	 * @return Language|\WP_Error
	 */
	public static function from_array( array $data ) {
		$code   = isset( $data['code'] ) ? strtolower( trim( (string) $data['code'] ) ) : '';
		$locale = isset( $data['locale'] ) ? trim( (string) $data['locale'] ) : '';
		$name   = isset( $data['name'] ) ? trim( wp_strip_all_tags( (string) $data['name'] ) ) : '';

		if ( ! self::is_valid_code( $code ) ) {
			return new \WP_Error( 'tonguana_invalid_code', __( 'Language codes must look like "fr" or "pt-br": 2–3 letters, optionally followed by hyphenated subtags. They are limited to 20 characters.', 'tonguana' ) );
		}
		if ( ! preg_match( '/^[a-z]{2,3}(_[A-Za-z0-9]{2,8})*$/', $locale ) ) {
			return new \WP_Error( 'tonguana_invalid_locale', __( 'Locales must look like "fr_FR" or "pt_BR".', 'tonguana' ) );
		}
		if ( '' === $name ) {
			return new \WP_Error( 'tonguana_invalid_name', __( 'A language needs a name.', 'tonguana' ) );
		}

		return new self(
			$code,
			$locale,
			$name,
			isset( $data['native_name'] ) ? trim( wp_strip_all_tags( (string) $data['native_name'] ) ) : '',
			! empty( $data['rtl'] )
		);
	}

	/**
	 * Whether a string is an acceptable language code.
	 *
	 * @param string $code Candidate code.
	 */
	public static function is_valid_code( string $code ): bool {
		return strlen( $code ) <= 20 && 1 === preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $code );
	}

	/**
	 * Language code.
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * WordPress locale.
	 */
	public function locale(): string {
		return $this->locale;
	}

	/**
	 * English name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Native name.
	 */
	public function native_name(): string {
		return $this->native_name;
	}

	/**
	 * Whether the language is right to left.
	 */
	public function is_rtl(): bool {
		return $this->rtl;
	}

	/**
	 * BCP 47 tag for hreflang and the html lang attribute, e.g. "pt-BR".
	 */
	public function bcp47(): string {
		return str_replace( '_', '-', $this->locale );
	}

	/**
	 * Array form, as stored in the option.
	 */
	public function to_array(): array {
		return array(
			'code'        => $this->code,
			'locale'      => $this->locale,
			'name'        => $this->name,
			'native_name' => $this->native_name,
			'rtl'         => $this->rtl,
		);
	}
}
