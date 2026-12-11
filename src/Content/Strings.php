<?php
/**
 * Translations of site strings (title, tagline, registered strings).
 *
 * @package Tonguana
 */

namespace Tonguana\Content;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;

defined( 'ABSPATH' ) || exit;

/**
 * Stores translations of short strings that are not posts or terms.
 *
 * Built in: the site title and tagline. Themes and plugins can register
 * their own strings with tonguana_register_string() and print them
 * with tonguana_string().
 *
 * Theme and plugin interface text (__(), _e()) is not stored here: it comes
 * from the language packs WordPress loads for the current locale.
 */
final class Strings {

	const OPTION = 'tonguana_strings';

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Registered strings: name => array{ label: string, group: string, default: string, multiline: bool }.
	 *
	 * @var array
	 */
	private $registered = array();

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry $languages Languages.
	 * @param LanguageContext  $context   Context.
	 */
	public function __construct( LanguageRegistry $languages, LanguageContext $context ) {
		$this->languages = $languages;
		$this->context   = $context;
	}

	/**
	 * Registers filters.
	 */
	public function register_hooks(): void {
		add_filter( 'option_blogname', array( $this, 'blogname' ) );
		add_filter( 'option_blogdescription', array( $this, 'blogdescription' ) );
	}

	/**
	 * Registers a translatable string.
	 *
	 * @param string $name      Unique key, e.g. "mytheme_footer_text".
	 * @param string $text      Text in the default language.
	 * @param string $label     Label shown on the Strings screen.
	 * @param string $group     Group shown on the Strings screen.
	 * @param bool   $multiline Whether to show a textarea.
	 */
	public function register( string $name, string $text, string $label = '', string $group = '', bool $multiline = false ): void {
		$this->registered[ sanitize_key( $name ) ] = array(
			'label'     => '' !== $label ? $label : $name,
			'group'     => '' !== $group ? $group : __( 'Other', 'tonguana' ),
			'default'   => $text,
			'multiline' => $multiline,
		);
	}

	/**
	 * Every string shown on the Strings screen, the built-in ones first.
	 *
	 * @return array
	 */
	public function registered(): array {
		$site = __( 'Site', 'tonguana' );
		return array(
			'blogname'        => array(
				'label'     => __( 'Site title', 'tonguana' ),
				'group'     => $site,
				'default'   => $this->raw_option( 'blogname' ),
				'multiline' => false,
			),
			'blogdescription' => array(
				'label'     => __( 'Tagline', 'tonguana' ),
				'group'     => $site,
				'default'   => $this->raw_option( 'blogdescription' ),
				'multiline' => false,
			),
		) + $this->registered;
	}

	/**
	 * The translation of a string in a language, or '' when there is none.
	 *
	 * @param string $name String key.
	 * @param string $lang Language code.
	 */
	public function get( string $name, string $lang ): string {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && isset( $all[ $lang ][ $name ] ) && is_string( $all[ $lang ][ $name ] ) ? $all[ $lang ][ $name ] : '';
	}

	/**
	 * A string in the current language, falling back to the default text.
	 *
	 * @param string $name     String key.
	 * @param string $fallback Text to use when there is no translation.
	 */
	public function translate( string $name, string $fallback ): string {
		$current = $this->context->current();
		$default = $this->languages->default_language();
		if ( ! $current || ( $default && $current->code() === $default->code() ) ) {
			return $fallback;
		}
		$translated = $this->get( $name, $current->code() );
		return '' !== $translated ? $translated : $fallback;
	}

	/**
	 * Saves translations: array<lang, array<name, text>>. Empty text removes a translation.
	 *
	 * @param array $translations Translations.
	 */
	public function save( array $translations ): void {
		$all   = get_option( self::OPTION, array() );
		$all   = is_array( $all ) ? $all : array();
		$known = $this->registered();
		foreach ( $translations as $lang => $strings ) {
			if ( ! $this->languages->exists( (string) $lang ) || ! is_array( $strings ) ) {
				continue;
			}
			foreach ( $strings as $name => $text ) {
				if ( ! isset( $known[ $name ] ) ) {
					continue;
				}
				$text = $known[ $name ]['multiline'] ? sanitize_textarea_field( (string) $text ) : sanitize_text_field( (string) $text );
				if ( '' === $text ) {
					unset( $all[ $lang ][ $name ] );
				} else {
					$all[ $lang ][ $name ] = $text;
				}
			}
		}
		update_option( self::OPTION, array_filter( $all ), true );
	}

	/**
	 * Site title in the current language (front end only).
	 *
	 * @param string $value Stored title.
	 * @return string
	 */
	public function blogname( $value ) {
		return is_admin() ? $value : $this->translate( 'blogname', (string) $value );
	}

	/**
	 * Tagline in the current language (front end only).
	 *
	 * @param string $value Stored tagline.
	 * @return string
	 */
	public function blogdescription( $value ) {
		return is_admin() ? $value : $this->translate( 'blogdescription', (string) $value );
	}

	/**
	 * An option's stored value without this class's filters.
	 *
	 * @param string $name Option name.
	 */
	private function raw_option( string $name ): string {
		$all = wp_load_alloptions();
		return isset( $all[ $name ] ) ? (string) $all[ $name ] : '';
	}
}
