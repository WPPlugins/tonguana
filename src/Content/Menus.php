<?php
/**
 * Menus per language.
 *
 * @package Tonguana
 */

namespace Tonguana\Content;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shows each language its own menus.
 *
 * - Classic themes: each theme menu location can have a different menu per
 *   language (set on Settings → Languages → Menus). Unset languages use the
 *   location's normal menu.
 * - Block themes: Navigation menus (wp_navigation) and synced patterns
 *   (wp_block) are translated like posts; blocks that reference one are
 *   switched to its translation in the current language.
 */
final class Menus {

	const OPTION = 'tonguana_menu_locations';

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
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param LanguageContext       $context      Context.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, LanguageContext $context, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->context      = $context;
		$this->translations = $translations;
	}

	/**
	 * Registers filters.
	 */
	public function register_hooks(): void {
		add_filter( 'theme_mod_nav_menu_locations', array( $this, 'locations' ) );
		add_filter( 'render_block_data', array( $this, 'translate_block_ref' ) );
	}

	/**
	 * Saved assignments: array<lang, array<location, menu id>>.
	 */
	public function assignments(): array {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Saves assignments for non-default languages.
	 *
	 * @param array $assignments array<lang, array<location, menu id>>.
	 */
	public function save( array $assignments ): void {
		$clean = array();
		foreach ( $assignments as $lang => $locations ) {
			if ( ! $this->languages->exists( (string) $lang ) || ! is_array( $locations ) ) {
				continue;
			}
			foreach ( $locations as $location => $menu_id ) {
				$menu_id = absint( $menu_id );
				if ( $menu_id && is_nav_menu( $menu_id ) ) {
					$clean[ $lang ][ sanitize_key( $location ) ] = $menu_id;
				}
			}
		}
		update_option( self::OPTION, $clean, true );
	}

	/**
	 * Swaps menu locations for the current language on the front end.
	 *
	 * @param mixed $locations Location => menu id.
	 * @return mixed
	 */
	public function locations( $locations ) {
		if ( is_admin() || ! is_array( $locations ) ) {
			return $locations;
		}
		$lang        = $this->context->current_code();
		$assignments = $this->assignments();
		if ( '' === $lang || empty( $assignments[ $lang ] ) ) {
			return $locations;
		}
		return array_merge( $locations, $assignments[ $lang ] );
	}

	/**
	 * Points core/navigation and core/block at their translation.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	public function translate_block_ref( $block ) {
		if ( is_admin() || ! is_array( $block ) || empty( $block['attrs']['ref'] ) || ! in_array( $block['blockName'] ?? '', array( 'core/navigation', 'core/block' ), true ) ) {
			return $block;
		}
		$lang = $this->context->query_language();
		if ( ! $lang ) {
			return $block;
		}
		$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $block['attrs']['ref'], $lang );
		if ( $translated && 'publish' === get_post_status( $translated ) ) {
			$block['attrs']['ref'] = $translated;
		}
		return $block;
	}
}
