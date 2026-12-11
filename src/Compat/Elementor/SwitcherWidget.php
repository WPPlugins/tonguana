<?php
/**
 * Elementor widget: language switcher.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * The language switcher as an Elementor widget, with the same options as
 * the block: a list or a dropdown, and how languages are named.
 */
final class SwitcherWidget extends \Elementor\Widget_Base {

	/**
	 * Name.
	 */
	public function get_name() {
		return 'tonguana-switcher';
	}

	/**
	 * Title.
	 */
	public function get_title() {
		return __( 'Language switcher', 'tonguana' );
	}

	/**
	 * Icon.
	 */
	public function get_icon() {
		return 'eicon-globe';
	}

	/**
	 * Categories.
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Keywords.
	 */
	public function get_keywords() {
		return array( 'language', 'translation', 'switcher', 'multilingual' );
	}

	/**
	 * Styles the widget needs.
	 */
	public function get_style_depends() {
		return array( 'tonguana-switcher' );
	}

	/**
	 * Controls.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_switcher',
			array(
				'label' => __( 'Language switcher', 'tonguana' ),
			)
		);
		$this->add_control(
			'switcher_style',
			array(
				'label'   => __( 'Style', 'tonguana' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'list',
				'options' => array(
					'list'     => __( 'List', 'tonguana' ),
					'dropdown' => __( 'Dropdown', 'tonguana' ),
				),
			)
		);
		$this->add_control(
			'display',
			array(
				'label'   => __( 'Show', 'tonguana' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'native',
				'options' => array(
					'native' => __( 'Name in the language (Français)', 'tonguana' ),
					'name'   => __( 'English name (French)', 'tonguana' ),
					'code'   => __( 'Code (FR)', 'tonguana' ),
				),
			)
		);
		$this->add_control(
			'hide_current',
			array(
				'label' => __( 'Hide the current language', 'tonguana' ),
				'type'  => \Elementor\Controls_Manager::SWITCHER,
			)
		);
		$this->add_control(
			'hide_untranslated',
			array(
				'label' => __( 'Hide languages this page is not translated into', 'tonguana' ),
				'type'  => \Elementor\Controls_Manager::SWITCHER,
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Prints the switcher.
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		tonguana_switcher(
			array(
				'style'            => 'dropdown' === ( $settings['switcher_style'] ?? '' ) ? 'dropdown' : 'list',
				'display'          => in_array( $settings['display'] ?? '', array( 'native', 'name', 'code' ), true ) ? $settings['display'] : 'native',
				'hideCurrent'      => 'yes' === ( $settings['hide_current'] ?? '' ),
				'hideUntranslated' => 'yes' === ( $settings['hide_untranslated'] ?? '' ),
			)
		);
	}
}
