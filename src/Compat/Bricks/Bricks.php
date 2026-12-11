<?php
/**
 * Bricks integration.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Bricks;

use Tonguana\Routing\LanguageContext;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the Bricks integration when the Bricks theme is active:
 * pages and templates are translated passage by passage, and the header,
 * footer, content and popup templates Bricks chooses are shown in the
 * visitor's language (bricks/active_templates). Display conditions stay on
 * the original template; template queries see every language.
 */
final class Bricks {

	const TEMPLATE_TYPE = 'bricks_template';

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Request language.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * The builder, once started.
	 *
	 * @var BricksBuilder|null
	 */
	private $builder = null;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translations.
	 * @param Settings              $settings     Settings.
	 * @param LanguageContext       $context      Request language.
	 */
	public function __construct( TranslationRepository $translations, Settings $settings, LanguageContext $context ) {
		$this->translations = $translations;
		$this->settings     = $settings;
		$this->context      = $context;
	}

	/**
	 * Registers hooks: Bricks is a theme, known once themes are set up.
	 */
	public function register_hooks(): void {
		if ( did_action( 'after_setup_theme' ) ) {
			$this->maybe_start();
			return;
		}
		add_action( 'after_setup_theme', array( $this, 'maybe_start' ), 20 );
	}

	/**
	 * Starts when Bricks is the active theme.
	 */
	public function maybe_start(): void {
		if ( defined( 'BRICKS_VERSION' ) ) {
			$this->start();
		}
	}

	/**
	 * Starts the integration.
	 */
	public function start(): void {
		// Registering twice is harmless: WordPress keeps one copy of each callback.
		if ( ! $this->builder ) {
			$this->builder = new BricksBuilder( $this->translations, $this->settings );
		}
		add_filter( 'tonguana_page_builders', array( $this, 'add_builder' ) );
		add_action( 'tonguana_translation_created', array( $this->builder, 'fill_new' ), 10, 3 );
		add_filter( 'tonguana_post_types', array( $this, 'translate_templates' ) );
		add_filter( 'bricks/active_templates', array( $this, 'active_templates' ), 20 );
		add_action( 'pre_get_posts', array( $this, 'all_languages_for_templates' ), 1 );
	}

	/**
	 * Adds Bricks to the page builders.
	 *
	 * @param array $builders Builders.
	 * @return array
	 */
	public function add_builder( $builders ): array {
		$builders   = (array) $builders;
		$builders[] = $this->builder;
		return $builders;
	}

	/**
	 * Bricks templates can be translated.
	 *
	 * @param array $post_types Post types.
	 * @return array
	 */
	public function translate_templates( $post_types ): array {
		$post_types   = (array) $post_types;
		$post_types[] = self::TEMPLATE_TYPE;
		return $post_types;
	}

	/**
	 * The templates Bricks chose for this page, each replaced by its
	 * published translation in the current language.
	 *
	 * @param mixed $templates Location => template id (or ids, for popups).
	 * @return mixed
	 */
	public function active_templates( $templates ) {
		if ( ! is_array( $templates ) ) {
			return $templates;
		}
		$current = get_queried_object_id();
		foreach ( $templates as $location => $value ) {
			if ( is_array( $value ) ) {
				$templates[ $location ] = array_map( array( $this, 'in_current_language' ), $value );
			} elseif ( is_numeric( $value ) && (int) $value > 0 && ( 'content' !== $location || (int) $value !== $current ) ) {
				// content = the current post itself means "no template": leave it.
				$mapped                 = $this->in_current_language( $value );
				$templates[ $location ] = is_string( $value ) ? (string) $mapped : $mapped;
			}
		}
		return $templates;
	}

	/**
	 * A template id in the current language (published translations only).
	 *
	 * @param mixed $id Template id.
	 * @return mixed
	 */
	public function in_current_language( $id ) {
		$lang = $this->context->current_code();
		if ( ! is_numeric( $id ) || '' === $lang ) {
			return $id;
		}
		$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, (int) $id, $lang );
		return $translated && 'publish' === get_post_status( $translated ) ? $translated : (int) $id;
	}

	/**
	 * Queries for Bricks templates see every language: Bricks chooses among
	 * all of them, then active_templates() swaps in the translation.
	 *
	 * @param \WP_Query $query Query.
	 */
	public function all_languages_for_templates( $query ): void {
		if ( $query instanceof \WP_Query && '' === (string) $query->get( 'lang' ) && array( self::TEMPLATE_TYPE ) === array_values( (array) $query->get( 'post_type' ) ) ) {
			$query->set( 'lang', 'all' );
		}
	}

	/**
	 * The builder (null without Bricks).
	 */
	public function builder(): ?BricksBuilder {
		return $this->builder;
	}
}
