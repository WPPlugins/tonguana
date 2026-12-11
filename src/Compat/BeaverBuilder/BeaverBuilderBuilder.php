<?php
/**
 * Beaver Builder as a page builder.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\BeaverBuilder;

use Tonguana\Settings;
use Tonguana\Translation\LinkMapper;
use Tonguana\Translation\PageBuilder;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Translates pages built with Beaver Builder.
 *
 * What a module holds is read from its own settings form: editor fields are
 * HTML passages; text and textarea fields that Beaver Builder lets you
 * connect to text are plain passages; link fields are pointed at the
 * translated page; repeaters ("form" fields) are walked row by row. Style
 * and Advanced tabs, code fields (the HTML module) and ids are left alone.
 *
 * The translation is saved as both the published and the draft layout, its
 * cached CSS and JavaScript are cleared, and post_content gets the rendered
 * text, as Beaver Builder does when it publishes.
 */
final class BeaverBuilderBuilder implements PageBuilder {

	const DATA       = '_fl_builder_data';
	const DRAFT      = '_fl_builder_draft';
	const ENABLED    = '_fl_builder_enabled';
	const COPIED     = array( '_fl_builder_data_settings', '_fl_builder_draft_settings', '_wp_page_template' );
	const TEXT_TYPES = array( 'text', 'textarea' );

	/** Text fields without a text connection that still hold prose. */
	const ALSO_TEXT = array( 'sr_text', 'mobile_title', 'copy_success_message', 'button_group_label' );

	/** Text fields that hold ids or code, never prose. */
	const NOT_TEXT = array( 'popup', 'copy_text', 'id', 'class', 'anchor' );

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
	 * Fields by module slug.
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
	 * Whether a post is built with Beaver Builder.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function handles( \WP_Post $post ): bool {
		return (bool) get_post_meta( $post->ID, self::ENABLED, true ) && (bool) $this->nodes( $post->ID );
	}

	/**
	 * Texts of the layout.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public function passages( \WP_Post $post ): array {
		return BeaverData::passages( $this->nodes( $post->ID ), array( $this, 'fields_for' ) );
	}

	/**
	 * The source's layout with translated texts and links.
	 *
	 * @param \WP_Post $source    Source.
	 * @param callable $translate Text translation.
	 * @param string   $lang      Language.
	 * @return array
	 */
	public function rebuild( \WP_Post $source, callable $translate, string $lang ) {
		return $this->map( $this->nodes( $source->ID ), $lang, $translate );
	}

	/**
	 * Saves the layout to a translation.
	 *
	 * @param int   $target Translation.
	 * @param mixed $data   Nodes.
	 */
	public function save( int $target, $data ): void {
		if ( ! is_array( $data ) ) {
			return;
		}
		update_post_meta( $target, self::ENABLED, true );
		if ( class_exists( '\FLBuilderModel' ) ) {
			\FLBuilderModel::update_layout_data( $data, 'published', $target );
			\FLBuilderModel::update_layout_data( $data, 'draft', $target );
			\FLBuilderModel::delete_all_asset_cache( $target );
			$this->render_content( $target );
			return;
		}
		update_post_meta( $target, self::DATA, $data );
		update_post_meta( $target, self::DRAFT, $data );
	}

	/**
	 * Gives a new translation the source's layout and layout settings, with
	 * links pointed at translations; texts start as the source's.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Translation.
	 * @param string $lang      Its language.
	 */
	public function fill_new( $source_id, $target_id, $lang ): void {
		$source_id = (int) $source_id;
		$target_id = (int) $target_id;
		if ( ! get_post_meta( $source_id, self::ENABLED, true ) ) {
			return;
		}
		foreach ( self::COPIED as $key ) {
			$value = get_post_meta( $source_id, $key, true );
			if ( '' !== $value && array() !== $value ) {
				update_post_meta( $target_id, $key, is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
		$nodes = $this->nodes( $source_id );
		if ( $nodes ) {
			update_post_meta( $target_id, self::ENABLED, true );
			$mapped = $this->map( $nodes, (string) $lang, null );
			update_post_meta( $target_id, self::DATA, $mapped );
			update_post_meta( $target_id, self::DRAFT, $mapped );
		}
	}

	/**
	 * What a module holds, from its settings form.
	 *
	 * @param string $slug Module slug, e.g. "heading".
	 * @return array{text: array, repeaters: array, urls: string[]}
	 */
	public function fields_for( string $slug ): array {
		if ( isset( $this->fields[ $slug ] ) ) {
			return $this->fields[ $slug ];
		}
		$form   = class_exists( '\FLBuilderModel' ) && isset( \FLBuilderModel::$modules[ $slug ] ) ? (array) \FLBuilderModel::$modules[ $slug ]->form : array();
		$fields = self::fields_from_form( $form, array( __CLASS__, 'registered_form' ) );
		/**
		 * Filters what Tonguana translates in a Beaver Builder module.
		 *
		 * @param array  $fields text (name => format, label), repeaters (name => fields of a row), urls (names).
		 * @param string $slug   Module slug.
		 */
		$this->fields[ $slug ] = (array) apply_filters( 'tonguana_beaver_builder_fields', $fields, $slug );
		return $this->fields[ $slug ];
	}

	/**
	 * What a settings form holds. Pure apart from $forms.
	 *
	 * @param array    $form  Tabs => sections => fields.
	 * @param callable $forms Returns the tabs of a registered form by key (for repeaters).
	 * @param int      $depth Nesting depth.
	 * @return array{text: array, repeaters: array, urls: string[]}
	 */
	public static function fields_from_form( array $form, callable $forms, int $depth = 0 ): array {
		$fields = array(
			'text'      => array(),
			'repeaters' => array(),
			'urls'      => array(),
		);
		foreach ( $form as $tab_key => $tab ) {
			if ( in_array( (string) $tab_key, array( 'style', 'advanced', 'auto_style' ), true ) || ! is_array( $tab ) ) {
				continue;
			}
			foreach ( (array) ( $tab['sections'] ?? array() ) as $section ) {
				foreach ( (array) ( $section['fields'] ?? array() ) as $name => $field ) {
					if ( ! is_array( $field ) || ! isset( $field['type'] ) ) {
						continue;
					}
					$name  = (string) $name;
					$type  = (string) $field['type'];
					$label = isset( $field['label'] ) && is_string( $field['label'] ) && '' !== $field['label'] ? wp_strip_all_tags( $field['label'] ) : $name;
					$links = array_map( 'strval', (array) ( $field['connections'] ?? array() ) );
					if ( 'editor' === $type ) {
						$fields['text'][ $name ] = array(
							'format' => 'html',
							'label'  => $label,
						);
					} elseif ( in_array( $type, self::TEXT_TYPES, true ) && ! in_array( $name, self::NOT_TEXT, true ) && ( in_array( 'string', $links, true ) || in_array( 'html', $links, true ) || ( in_array( 'custom_field', $links, true ) && ! in_array( 'url', $links, true ) ) || in_array( $name, self::ALSO_TEXT, true ) ) ) {
						$fields['text'][ $name ] = array(
							'format' => 'text',
							'label'  => $label,
						);
					} elseif ( 'link' === $type ) {
						$fields['urls'][] = $name;
					} elseif ( 'form' === $type && ! empty( $field['form'] ) && $depth < 3 ) {
						$sub                          = (array) $forms( (string) $field['form'] );
						$fields['repeaters'][ $name ] = self::fields_from_form( $sub, $forms, $depth + 1 );
					}
				}//end foreach
			}//end foreach
		}//end foreach
		return $fields;
	}

	/**
	 * Tabs of a form registered with FLBuilder::register_settings_form().
	 *
	 * @param string $key Form key.
	 * @return array
	 */
	public static function registered_form( string $key ): array {
		if ( ! class_exists( '\FLBuilderModel' ) || ! isset( \FLBuilderModel::$settings_forms[ $key ] ) ) {
			return array();
		}
		$form = \FLBuilderModel::$settings_forms[ $key ];
		return isset( $form['tabs'] ) ? (array) $form['tabs'] : array();
	}

	/**
	 * Layout nodes of a post.
	 *
	 * @param int $post_id Post.
	 */
	private function nodes( int $post_id ): array {
		$data = get_post_meta( $post_id, self::DATA, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Nodes with links mapped to a language, and texts translated when a
	 * translator is given.
	 *
	 * @param array         $nodes     Nodes.
	 * @param string        $lang      Language.
	 * @param callable|null $translate Translation, or null to keep texts.
	 */
	private function map( array $nodes, string $lang, ?callable $translate ): array {
		$links = new LinkMapper( $this->translations, $this->settings );
		return BeaverData::walk(
			$nodes,
			array( $this, 'fields_for' ),
			static function ( string $text, string $format ) use ( $translate ) {
				return $translate ? $translate( $text, $format ) : $text;
			},
			static function ( string $url ) use ( $links, $lang ) {
				return $links->url( $url, $lang );
			}
		);
	}

	/**
	 * Writes the rendered layout to post_content, as Beaver Builder does on
	 * publish (search and feeds read it).
	 *
	 * @param int $target Translation.
	 */
	private function render_content( int $target ): void {
		if ( ! class_exists( '\FLBuilder' ) || ! method_exists( '\FLBuilder', 'render_editor_content' ) ) {
			return;
		}
		\FLBuilderModel::set_post_id( $target );
		try {
			$content = (string) \FLBuilder::render_editor_content();
		} catch ( \Throwable $error ) {
			$content = '';
		} finally {
			\FLBuilderModel::reset_post_id();
		}
		if ( '' !== trim( $content ) ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $target,
						'post_content' => $content,
					)
				)
			);
		}
	}
}
