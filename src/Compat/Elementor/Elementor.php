<?php
/**
 * Elementor integration.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Elementor;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the Elementor integration once Elementor has loaded: pages built
 * with Elementor are translated passage by passage, new translations get
 * the same layout, a Language switcher widget is added, and Elementor Pro
 * Theme Builder templates are shown in the visitor's language. Without
 * Elementor nothing here runs.
 */
final class Elementor {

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
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Request language.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * The builder, once started.
	 *
	 * @var ElementorBuilder|null
	 */
	private $builder = null;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translations.
	 * @param Settings              $settings     Settings.
	 * @param LanguageRegistry      $languages    Languages.
	 * @param LanguageContext       $context      Request language.
	 */
	public function __construct( TranslationRepository $translations, Settings $settings, LanguageRegistry $languages, LanguageContext $context ) {
		$this->translations = $translations;
		$this->settings     = $settings;
		$this->languages    = $languages;
		$this->context      = $context;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		if ( did_action( 'elementor/loaded' ) ) {
			$this->start();
			return;
		}
		add_action( 'elementor/loaded', array( $this, 'start' ) );
	}

	/**
	 * Starts the integration.
	 */
	public function start(): void {
		if ( $this->builder ) {
			return;
		}
		$this->builder = new ElementorBuilder( $this->translations, $this->settings );
		add_filter( 'tonguana_page_builders', array( $this, 'add_builder' ) );
		add_action( 'tonguana_translation_created', array( $this->builder, 'fill_new' ), 10, 3 );
		add_action( 'elementor/widgets/register', array( $this, 'register_widgets' ) );
		// Elementor Pro's Theme Builder; its hooks simply never fire without Pro.
		( new ThemeBuilder( $this->translations, $this->languages, $this->context ) )->register_hooks();
	}

	/**
	 * Adds Elementor to the page builders.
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
	 * Registers the Language switcher widget.
	 *
	 * @param \Elementor\Widgets_Manager $manager Widgets manager.
	 */
	public function register_widgets( $manager ): void {
		if ( is_object( $manager ) && method_exists( $manager, 'register' ) ) {
			$manager->register( new SwitcherWidget() );
		}
	}

	/**
	 * The builder (null before Elementor has loaded).
	 */
	public function builder(): ?ElementorBuilder {
		return $this->builder;
	}
}
