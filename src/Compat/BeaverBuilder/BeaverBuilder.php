<?php
/**
 * Beaver Builder integration.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\BeaverBuilder;

use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the Beaver Builder integration when Beaver Builder (Lite or the
 * full version) is active. Without it nothing here runs.
 */
final class BeaverBuilder {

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
	 * @var BeaverBuilderBuilder|null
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
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		if ( did_action( 'plugins_loaded' ) ) {
			$this->start();
			return;
		}
		add_action( 'plugins_loaded', array( $this, 'start' ), 20 );
	}

	/**
	 * Starts the integration if Beaver Builder is active.
	 */
	public function start(): void {
		if ( $this->builder || ! class_exists( '\FLBuilderModel' ) ) {
			return;
		}
		$this->builder = new BeaverBuilderBuilder( $this->translations, $this->settings );
		add_filter( 'tonguana_page_builders', array( $this, 'add_builder' ) );
		add_action( 'tonguana_translation_created', array( $this->builder, 'fill_new' ), 10, 3 );
	}

	/**
	 * Adds Beaver Builder to the page builders.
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
	 * The builder (null without Beaver Builder).
	 */
	public function builder(): ?BeaverBuilderBuilder {
		return $this->builder;
	}
}
