<?php
/**
 * Suggests the visitor's browser language, without redirecting.
 *
 * @package Tonguana
 */

namespace Tonguana\Frontend;

use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * When enabled, prints the current page's translations as JSON and a small
 * script that compares them with the visitor's browser languages
 * (navigator.languages). If a better match exists, it shows a dismissible
 * link to that translation.
 *
 * Nothing happens on the server per visitor, so full-page caches keep
 * working, crawlers always get the URL they asked for, and no cookie is
 * set (a dismissal is remembered in localStorage).
 */
final class LanguageSuggestion {

	/**
	 * Alternates.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Alternates $alternates Alternates.
	 * @param Settings   $settings   Settings.
	 */
	public function __construct( Alternates $alternates, Settings $settings ) {
		$this->alternates = $alternates;
		$this->settings   = $settings;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		// Before wp_print_footer_scripts (wp_footer priority 20), so the script
		// and stylesheet enqueued here are printed in the same footer.
		add_action( 'wp_footer', array( $this, 'render' ), 5 );
	}

	/**
	 * Data for the script, or null when there is nothing to suggest.
	 *
	 * @return array{current: string, options: array, labels: array}|null
	 */
	public function data(): ?array {
		if ( ! $this->settings->get( 'suggest_language' ) || is_admin() || is_feed() || is_embed() ) {
			return null;
		}
		$options = array();
		foreach ( $this->alternates->all() as $entry ) {
			if ( $entry['translated'] && ! $entry['current'] ) {
				$options[] = array(
					'code'  => $entry['language']->code(),
					'url'   => $entry['url'],
					'label' => $entry['language']->native_name(),
					'dir'   => $entry['language']->is_rtl() ? 'rtl' : 'ltr',
				);
			}
		}
		if ( ! $options ) {
			return null;
		}
		return array(
			'current' => $this->alternates->current_code(),
			'options' => $options,
			'labels'  => array(
				'region' => __( 'Language suggestion', 'tonguana' ),
				'close'  => __( 'Close', 'tonguana' ),
			),
		);
	}

	/**
	 * Enqueues the script with its data.
	 */
	public function render(): void {
		$data = $this->data();
		if ( ! $data ) {
			return;
		}
		wp_enqueue_style( 'tonguana-suggest', plugins_url( 'assets/css/suggest.css', TONGUANA_FILE ), array(), TONGUANA_VERSION );
		wp_enqueue_script( 'tonguana-suggest', plugins_url( 'assets/js/suggest.js', TONGUANA_FILE ), array(), TONGUANA_VERSION, true );
		wp_add_inline_script( 'tonguana-suggest', 'window.tonguanaSuggest = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}
}
