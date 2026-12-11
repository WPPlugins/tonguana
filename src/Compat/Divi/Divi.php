<?php
/**
 * Divi integration.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Divi;

use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the Divi integration when the Divi theme, Extra or the Divi
 * Builder plugin is active. Without them nothing here runs.
 */
final class Divi {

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
	 * The builder, once started.
	 *
	 * @var DiviBuilder|null
	 */
	private $builder = null;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translations.
	 * @param Settings              $settings     Settings.
	 */
	public function __construct( TranslationRepository $translations, Settings $settings ) {
		$this->translations = $translations;
		$this->settings     = $settings;
	}

	/**
	 * Registers hooks: Divi may be a theme, known once themes are set up.
	 */
	public function register_hooks(): void {
		if ( did_action( 'after_setup_theme' ) ) {
			$this->maybe_start();
			return;
		}
		add_action( 'after_setup_theme', array( $this, 'maybe_start' ), 20 );
	}

	/**
	 * Starts when Divi's builder is present.
	 */
	public function maybe_start(): void {
		if ( defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_BUILDER_PLUGIN_VERSION' ) || defined( 'ET_CORE_VERSION' ) ) {
			$this->start();
		}
	}

	/**
	 * Starts the integration (registering twice is harmless).
	 */
	public function start(): void {
		if ( ! $this->builder ) {
			$this->builder = new DiviBuilder( $this->translations, $this->settings );
		}
		add_filter( 'tonguana_page_builders', array( $this, 'add_builder' ) );
		add_action( 'tonguana_translation_created', array( $this->builder, 'fill_new' ), 10, 3 );
	}

	/**
	 * Adds Divi to the page builders.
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
	 * The builder (null without Divi).
	 */
	public function builder(): ?DiviBuilder {
		return $this->builder;
	}
}
