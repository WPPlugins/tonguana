<?php
/**
 * Site language configuration.
 *
 * @package Tonguana
 */

namespace Tonguana\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the site's languages in one autoloaded option.
 *
 * The list is small and read on every request, so an autoloaded option costs
 * no extra query. Order in the option is display order; the first entry is not
 * special. The default language is stored separately.
 */
final class LanguageRegistry {

	/**
	 * Option name. Shape: array{ default: string, languages: array<int, array> }.
	 */
	const OPTION = 'tonguana_languages';

	/**
	 * Parsed languages keyed by code, or null when not loaded yet.
	 *
	 * @var Language[]|null
	 */
	private $languages = null;

	/**
	 * Default language code.
	 *
	 * @var string
	 */
	private $default = '';

	/**
	 * Site the in-memory copy was loaded for (languages are per site on multisite).
	 *
	 * @var int
	 */
	private $loaded_for = 0;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'update_option_' . self::OPTION, array( $this, 'reset' ) );
		add_action( 'add_option_' . self::OPTION, array( $this, 'reset' ) );
		add_action( 'delete_option_' . self::OPTION, array( $this, 'reset' ) );
	}

	/**
	 * Clears the in-memory copy so the next read reloads the option.
	 */
	public function reset(): void {
		$this->languages = null;
		$this->default   = '';
	}

	/**
	 * All languages keyed by code, in display order.
	 *
	 * @return Language[]
	 */
	public function all(): array {
		$this->load();
		return $this->languages;
	}

	/**
	 * Language codes in display order.
	 *
	 * @return string[]
	 */
	public function codes(): array {
		return array_keys( $this->all() );
	}

	/**
	 * Looks up a language by code.
	 *
	 * @param string $code Language code.
	 */
	public function get( string $code ): ?Language {
		$all = $this->all();
		return isset( $all[ $code ] ) ? $all[ $code ] : null;
	}

	/**
	 * Whether a language code is configured.
	 *
	 * @param string $code Language code.
	 */
	public function exists( string $code ): bool {
		return null !== $this->get( $code );
	}

	/**
	 * The default language, or null when none are configured.
	 */
	public function default_language(): ?Language {
		$this->load();
		return '' !== $this->default ? $this->get( $this->default ) : null;
	}

	/**
	 * Adds a language. The first language added becomes the default.
	 *
	 * @param Language $language Language to add.
	 * @return true|\WP_Error
	 */
	public function add( Language $language ) {
		$all = $this->all();
		if ( isset( $all[ $language->code() ] ) ) {
			return new \WP_Error( 'tonguana_language_exists', __( 'That language has already been added.', 'tonguana' ) );
		}
		$all[ $language->code() ] = $language;
		$this->save( $all, '' !== $this->default ? $this->default : $language->code() );
		return true;
	}

	/**
	 * Replaces a language's settings. The code cannot change because it is
	 * stored against every translated object.
	 *
	 * @param Language $language Updated language.
	 * @return true|\WP_Error
	 */
	public function update( Language $language ) {
		$all = $this->all();
		if ( ! isset( $all[ $language->code() ] ) ) {
			return new \WP_Error( 'tonguana_unknown_language', __( 'That language does not exist.', 'tonguana' ) );
		}
		$all[ $language->code() ] = $language;
		$this->save( $all, $this->default );
		return true;
	}

	/**
	 * Removes a language from the configuration. Content in that language is
	 * kept; removing it is a separate, explicit operation.
	 *
	 * @param string $code Language code.
	 * @return true|\WP_Error
	 */
	public function remove( string $code ) {
		$all = $this->all();
		if ( ! isset( $all[ $code ] ) ) {
			return new \WP_Error( 'tonguana_unknown_language', __( 'That language does not exist.', 'tonguana' ) );
		}
		if ( $code === $this->default && count( $all ) > 1 ) {
			return new \WP_Error( 'tonguana_remove_default', __( 'Choose another default language before removing this one.', 'tonguana' ) );
		}
		unset( $all[ $code ] );
		$this->save( $all, $code === $this->default ? '' : $this->default );
		return true;
	}

	/**
	 * Sets the default language.
	 *
	 * @param string $code Language code.
	 * @return true|\WP_Error
	 */
	public function set_default( string $code ) {
		if ( ! $this->exists( $code ) ) {
			return new \WP_Error( 'tonguana_unknown_language', __( 'That language does not exist.', 'tonguana' ) );
		}
		$this->save( $this->all(), $code );
		return true;
	}

	/**
	 * Reorders languages. Codes not listed keep their relative order at the end.
	 *
	 * @param string[] $codes Codes in the new order.
	 */
	public function reorder( array $codes ): void {
		$all     = $this->all();
		$ordered = array();
		foreach ( $codes as $code ) {
			if ( isset( $all[ $code ] ) ) {
				$ordered[ $code ] = $all[ $code ];
			}
		}
		$this->save( $ordered + $all, $this->default );
	}

	/**
	 * Reads and parses the option once per request.
	 */
	private function load(): void {
		if ( null !== $this->languages && get_current_blog_id() === $this->loaded_for ) {
			return;
		}
		$this->loaded_for = get_current_blog_id();
		$this->languages  = array();
		$stored           = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return;
		}
		foreach ( isset( $stored['languages'] ) && is_array( $stored['languages'] ) ? $stored['languages'] : array() as $data ) {
			$language = is_array( $data ) ? Language::from_array( $data ) : null;
			if ( $language instanceof Language ) {
				$this->languages[ $language->code() ] = $language;
			}
		}
		$default       = isset( $stored['default'] ) ? (string) $stored['default'] : '';
		$this->default = isset( $this->languages[ $default ] ) ? $default : (string) array_key_first( $this->languages );
	}

	/**
	 * Writes the option.
	 *
	 * @param Language[] $languages    Languages keyed by code.
	 * @param string     $default_code Default code.
	 */
	private function save( array $languages, string $default_code ): void {
		$value = array(
			'default'   => $default_code,
			'languages' => array_values(
				array_map(
					static function ( Language $language ) {
						return $language->to_array();
					},
					$languages
				)
			),
		);
		update_option( self::OPTION, $value, true );
		$this->reset();
	}
}
