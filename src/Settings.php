<?php
/**
 * Plugin settings.
 *
 * @package Tonguana
 */

namespace Tonguana;

defined( 'ABSPATH' ) || exit;

/**
 * Site-wide settings, stored in one autoloaded option.
 */
final class Settings {

	const OPTION = 'tonguana_settings';

	/** Language as the first path segment: /fr/about/. The default language has no prefix. */
	const URL_DIRECTORY = 'directory';

	/** Language as a query argument: /about/?lang=fr. Works without pretty permalinks. */
	const URL_QUERY = 'query';

	/**
	 * Parsed settings, or null before the first read.
	 *
	 * @var array|null
	 */
	private $values = null;

	/**
	 * Site the cached copy belongs to.
	 *
	 * @var int
	 */
	private $loaded_for = 0;

	/**
	 * Constructor.
	 */
	public function __construct() {
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . self::OPTION, array( $this, 'reset' ) );
		}
	}

	/**
	 * Default values.
	 */
	public static function defaults(): array {
		return array(
			'url_mode'         => self::URL_DIRECTORY,
			// Empty means "all public types/taxonomies except attachments and nav menus".
			'post_types'       => array(),
			'taxonomies'       => array(),
			// Offer visitors their browser's language with a banner (never a redirect).
			'suggest_language' => false,
		);
	}

	/**
	 * Clears the cached copy.
	 */
	public function reset(): void {
		$this->values = null;
	}

	/**
	 * A setting value.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public function get( string $key ) {
		if ( null === $this->values || get_current_blog_id() !== $this->loaded_for ) {
			$this->loaded_for = get_current_blog_id();
			$stored           = get_option( self::OPTION, array() );
			$this->values     = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return isset( $this->values[ $key ] ) ? $this->values[ $key ] : null;
	}

	/**
	 * Saves validated settings.
	 *
	 * @param array $values New values (unknown keys are ignored).
	 */
	public function update( array $values ): void {
		$current = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$current[ $key ] = $this->get( $key );
		}
		if ( isset( $values['url_mode'] ) && in_array( $values['url_mode'], array( self::URL_DIRECTORY, self::URL_QUERY ), true ) ) {
			$current['url_mode'] = $values['url_mode'];
		}
		foreach ( array( 'post_types', 'taxonomies' ) as $key ) {
			if ( isset( $values[ $key ] ) && is_array( $values[ $key ] ) ) {
				$current[ $key ] = array_values( array_filter( array_map( 'sanitize_key', $values[ $key ] ) ) );
			}
		}
		if ( array_key_exists( 'suggest_language', $values ) ) {
			$current['suggest_language'] = (bool) $values['suggest_language'];
		}
		update_option( self::OPTION, $current, true );
		$this->reset();
	}

	/**
	 * URL mode, falling back to query arguments when pretty permalinks are off.
	 */
	public function url_mode(): string {
		if ( ! get_option( 'permalink_structure' ) ) {
			return self::URL_QUERY;
		}
		return self::URL_QUERY === $this->get( 'url_mode' ) ? self::URL_QUERY : self::URL_DIRECTORY;
	}

	/**
	 * Post types whose content is translated.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		$chosen = (array) $this->get( 'post_types' );
		if ( ! $chosen ) {
			$chosen = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
			// Navigation menus and synced patterns are rendered by id, so they can be
			// swapped for their translation. Templates and template parts are left out
			// on purpose: filtering them would make an untranslated customized template
			// fall back to the theme file (per-language templates are a later feature).
			$chosen = array_merge( $chosen, array( 'wp_navigation', 'wp_block' ) );
		}
		/**
		 * Filters the post types that are translated.
		 *
		 * @param string[] $post_types Post type names.
		 */
		return array_values( array_unique( (array) apply_filters( 'tonguana_post_types', $chosen ) ) );
	}

	/**
	 * Taxonomies whose terms are translated.
	 *
	 * @return string[]
	 */
	public function taxonomies(): array {
		$chosen = (array) $this->get( 'taxonomies' );
		if ( ! $chosen ) {
			$chosen = array_values( array_diff( get_taxonomies( array( 'public' => true ) ), array( 'post_format', 'nav_menu' ) ) );
		}
		/**
		 * Filters the taxonomies that are translated.
		 *
		 * @param string[] $taxonomies Taxonomy names.
		 */
		return array_values( array_unique( (array) apply_filters( 'tonguana_taxonomies', $chosen ) ) );
	}

	/**
	 * Whether a post type is translated.
	 *
	 * @param string $post_type Post type.
	 */
	public function is_translated_post_type( string $post_type ): bool {
		return in_array( $post_type, $this->post_types(), true );
	}

	/**
	 * Whether a taxonomy is translated.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function is_translated_taxonomy( string $taxonomy ): bool {
		return in_array( $taxonomy, $this->taxonomies(), true );
	}
}
