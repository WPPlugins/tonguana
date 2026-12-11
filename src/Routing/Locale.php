<?php
/**
 * Front-end locale and text direction.
 *
 * @package Tonguana
 */

namespace Tonguana\Routing;

defined( 'ABSPATH' ) || exit;

/**
 * Switches WordPress to the current language's locale on the front end, so
 * core, theme and plugin translations (.mo/.l10n.php files) load in that
 * language, and sets the text direction for right-to-left languages.
 *
 * The admin keeps each user's own locale.
 */
final class Locale {

	/**
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext $context Context.
	 */
	public function __construct( LanguageContext $context ) {
		$this->context = $context;
	}

	/**
	 * Registers filters.
	 */
	public function register_hooks(): void {
		add_filter( 'locale', array( $this, 'locale' ) );
		add_action( 'after_setup_theme', array( $this, 'text_direction' ), 0 );
		add_action( 'init', array( $this, 'text_direction' ), 0 );
	}

	/**
	 * Locale of the current language on front-end requests.
	 *
	 * @param string $locale Site locale.
	 * @return string
	 */
	public function locale( $locale ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $locale;
		}
		if ( ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) && ! $this->context->is_explicit() ) {
			return $locale;
		}
		$current = $this->context->current();
		return $current ? $current->locale() : $locale;
	}

	/**
	 * Applies the language's direction even when no language pack is
	 * installed (WordPress otherwise reads it from the translation files).
	 */
	public function text_direction(): void {
		global $wp_locale;
		if ( is_admin() || ! ( $wp_locale instanceof \WP_Locale ) ) {
			return;
		}
		$current = $this->context->current();
		if ( $current ) {
			$wp_locale->text_direction = $current->is_rtl() ? 'rtl' : 'ltr';
		}
	}
}
