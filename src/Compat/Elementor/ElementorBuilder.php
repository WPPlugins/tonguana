<?php
/**
 * Elementor as a page builder.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Elementor;

use Tonguana\Settings;
use Tonguana\Translation\PageBuilder;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Translates pages built with Elementor.
 *
 * What a widget holds is read from its own controls (text, textarea and
 * WYSIWYG controls are texts, URL controls are links, repeaters are walked
 * row by row), so third-party widgets work too. Style and Advanced tab
 * controls, and ids such as the CSS ID, are never treated as text.
 *
 * Links to the site's own posts and terms, and template ids, are pointed at
 * their translations. The translation is saved through Elementor's
 * document API, which also refreshes its CSS and the plain-text copy in
 * post_content.
 */
final class ElementorBuilder implements PageBuilder {

	const DATA_META = '_elementor_data';
	const MODE_META = '_elementor_edit_mode';

	/** Meta Elementor needs on a translation to treat it as an Elementor page. */
	const COPIED_META = array( '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_elementor_pro_version', '_elementor_page_settings', '_wp_page_template' );

	/** Text controls that hold ids or code, never prose. */
	const NOT_TEXT = array( 'anchor', 'css_id', 'css_classes', 'element_id', 'shortcode', 'html_tag', 'custom_css' );

	/** Controls whose value is the id of another post (a template). */
	const ID_CONTROLS = array( 'template_id' );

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
	 * Fields by widget type.
	 *
	 * @var array<string, array>
	 */
	private $fields = array();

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
	 * Whether a post is an Elementor page with content.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function handles( \WP_Post $post ): bool {
		return 'builder' === get_post_meta( $post->ID, self::MODE_META, true ) && (bool) $this->elements( $post->ID );
	}

	/**
	 * Texts of the page.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public function passages( \WP_Post $post ): array {
		return ElementorData::passages( $this->elements( $post->ID ), array( $this, 'fields_for' ) );
	}

	/**
	 * The source's layout with translated texts and links.
	 *
	 * @param \WP_Post $source    Source.
	 * @param callable $translate Text translation.
	 * @param string   $lang      Target language.
	 * @return array Elements.
	 */
	public function rebuild( \WP_Post $source, callable $translate, string $lang ) {
		return $this->map(
			$this->elements( $source->ID ),
			$lang,
			static function ( string $text, string $format ) use ( $translate ) {
				return $translate( $text, $format );
			}
		);
	}

	/**
	 * Saves elements to a translation.
	 *
	 * @param int   $target Translation.
	 * @param mixed $data   Elements.
	 */
	public function save( int $target, $data ): void {
		if ( ! is_array( $data ) ) {
			return;
		}
		$document = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ? \Elementor\Plugin::$instance->documents->get( $target, false ) : null;
		try {
			if ( $document && $document->save( array( 'elements' => $data ) ) ) {
				return;
			}
		} catch ( \Throwable $error ) {
			// Elementor refused the data (it validates atomic elements); keep the translation anyway.
			unset( $error );
		}
		// Without Elementor's API (or rights to it): write the data and drop the cached CSS.
		update_post_meta( $target, self::DATA_META, wp_slash( (string) wp_json_encode( $data ) ) );
		delete_post_meta( $target, '_elementor_css' );
	}

	/**
	 * Gives a new translation of an Elementor page the same layout, settings
	 * and template, with links and template ids pointing at translations.
	 * Texts start as the source's, ready to be translated.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Translation.
	 * @param string $lang      Its language.
	 */
	public function fill_new( $source_id, $target_id, $lang ): void {
		$source_id = (int) $source_id;
		$target_id = (int) $target_id;
		if ( 'builder' !== get_post_meta( $source_id, self::MODE_META, true ) ) {
			return;
		}
		foreach ( self::COPIED_META as $key ) {
			$value = get_post_meta( $source_id, $key, true );
			if ( '' !== $value && array() !== $value ) {
				update_post_meta( $target_id, $key, is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
		// Elementor's own template taxonomies (type: header, footer, popup…; category).
		foreach ( array( 'elementor_library_type', 'elementor_library_category' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) && ! $this->settings->is_translated_taxonomy( $taxonomy ) ) {
				$terms = wp_get_object_terms( $source_id, $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_array( $terms ) && $terms ) {
					wp_set_object_terms( $target_id, array_map( 'intval', $terms ), $taxonomy );
				}
			}
		}
		$elements = $this->elements( $source_id );
		if ( $elements ) {
			update_post_meta( $target_id, self::DATA_META, wp_slash( (string) wp_json_encode( $this->map( $elements, (string) $lang, null ) ) ) );
			delete_post_meta( $target_id, '_elementor_css' );
		}
	}

	/**
	 * What a widget type holds, from its controls.
	 *
	 * @param string $widget_type Widget type, e.g. "heading".
	 * @return array{text: array, repeaters: array, urls: string[], ids: string[]}
	 */
	public function fields_for( string $widget_type ): array {
		if ( isset( $this->fields[ $widget_type ] ) ) {
			return $this->fields[ $widget_type ];
		}
		$controls = array();
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
			$widget   = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $widget_type );
			$controls = $widget ? (array) $widget->get_controls() : array();
		}
		$fields = self::fields_from_controls( $controls );
		/**
		 * Filters what Tonguana translates in an Elementor widget.
		 *
		 * @param array  $fields      text (name => format, label), repeaters (name => fields of a row), urls and ids (names).
		 * @param string $widget_type Widget type.
		 */
		$this->fields[ $widget_type ] = (array) apply_filters( 'tonguana_elementor_fields', $fields, $widget_type );
		return $this->fields[ $widget_type ];
	}

	/**
	 * What a set of Elementor controls holds. Pure.
	 *
	 * @param array $controls Controls (name => control array with type, label, tab, fields).
	 * @return array{text: array, repeaters: array, urls: string[], ids: string[]}
	 */
	public static function fields_from_controls( array $controls ): array {
		$fields = array(
			'text'      => array(),
			'repeaters' => array(),
			'urls'      => array(),
			'ids'       => array(),
		);
		foreach ( $controls as $key => $control ) {
			if ( ! is_array( $control ) ) {
				continue;
			}
			$name = isset( $control['name'] ) ? (string) $control['name'] : (string) $key;
			$type = isset( $control['type'] ) ? (string) $control['type'] : '';
			$tab  = isset( $control['tab'] ) ? (string) $control['tab'] : 'content';
			if ( '' === $name || '_' === $name[0] || in_array( $tab, array( 'style', 'advanced' ), true ) ) {
				continue;
			}
			if ( in_array( $name, self::ID_CONTROLS, true ) ) {
				$fields['ids'][] = $name;
				continue;
			}
			if ( in_array( $name, self::NOT_TEXT, true ) ) {
				continue;
			}
			$label = isset( $control['label'] ) && is_string( $control['label'] ) && '' !== $control['label'] ? wp_strip_all_tags( $control['label'] ) : $name;
			if ( 'text' === $type || 'textarea' === $type ) {
				$fields['text'][ $name ] = array(
					'format' => 'text',
					'label'  => $label,
				);
			} elseif ( 'wysiwyg' === $type ) {
				$fields['text'][ $name ] = array(
					'format' => 'html',
					'label'  => $label,
				);
			} elseif ( 'url' === $type ) {
				$fields['urls'][] = $name;
			} elseif ( 'repeater' === $type && isset( $control['fields'] ) && is_array( $control['fields'] ) ) {
				$fields['repeaters'][ $name ] = self::fields_from_controls( $control['fields'] );
			}
		}//end foreach
		return $fields;
	}

	/**
	 * Link mapper.
	 */
	private function links(): \Tonguana\Translation\LinkMapper {
		return new \Tonguana\Translation\LinkMapper( $this->translations, $this->settings );
	}

	/**
	 * Decoded elements of a post.
	 *
	 * @param int $post_id Post.
	 */
	private function elements( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::DATA_META, true );
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Elements with links and ids mapped to a language, and texts translated
	 * when a translator is given.
	 *
	 * @param array         $elements  Elements.
	 * @param string        $lang      Language.
	 * @param callable|null $translate ( text, format ): string, or null to keep texts.
	 */
	private function map( array $elements, string $lang, ?callable $translate ): array {
		return ElementorData::walk(
			$elements,
			array( $this, 'fields_for' ),
			static function ( string $text, string $format ) use ( $translate ) {
				return $translate ? $translate( $text, $format ) : $text;
			},
			function ( string $url ) use ( $lang ) {
				return $this->links()->url( $url, $lang );
			},
			function ( int $id ) use ( $lang ) {
				return $this->links()->post_id( $id, $lang );
			}
		);
	}
}
