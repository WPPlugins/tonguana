<?php
/**
 * Bricks as a page builder.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Bricks;

use Tonguana\Settings;
use Tonguana\Translation\LinkMapper;
use Tonguana\Translation\PageBuilder;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Translates pages and templates built with Bricks.
 *
 * The header, content and footer areas are walked (BricksData). Known text
 * and editor controls come from Bricks' element schema (heading, button,
 * rich text, icon box, image, accordion…); other elements are covered by
 * the common text keys. Links to the site's own posts point at their
 * translations.
 */
final class BricksBuilder implements PageBuilder {

	/** Content areas, as Bricks stores them. */
	const AREAS = array( '_bricks_page_header_2', '_bricks_page_content_2', '_bricks_page_footer_2' );

	const EDITOR_MODE   = '_bricks_editor_mode';
	const TEMPLATE_META = '_bricks_template_settings';

	/** Meta copied to a new translation (template conditions are removed). */
	const COPIED = array( '_bricks_editor_mode', '_bricks_page_settings', '_bricks_template_type', '_bricks_template_settings', '_wp_page_template' );

	/**
	 * Text controls of Bricks' elements, from its element schema.
	 */
	const KNOWN = array(
		'heading'    => array( 'text' => 'text' ),
		'button'     => array( 'text' => 'text' ),
		'text'       => array(
			'text'     => 'html',
			'readMore' => 'text',
		),
		'text-basic' => array( 'text' => 'text' ),
		'icon-box'   => array( 'content' => 'html' ),
		'image'      => array(
			'altText'       => 'text',
			'captionCustom' => 'text',
		),
	);

	/** Repeaters of Bricks' elements, from its element schema. */
	const REPEATERS = array(
		'accordion'        => array( 'accordions' ),
		'accordion-nested' => array( 'accordions' ),
		'tabs'             => array( 'tabs' ),
		'list'             => array( 'items' ),
		'slider'           => array( 'items' ),
	);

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
	 * Whether a post has Bricks content (and is not set back to the WordPress editor).
	 *
	 * @param \WP_Post $post Post.
	 */
	public function handles( \WP_Post $post ): bool {
		return 'WordPress' !== get_post_meta( $post->ID, self::EDITOR_MODE, true ) && (bool) array_filter( $this->areas( $post->ID ) );
	}

	/**
	 * Texts of the header, content and footer areas.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public function passages( \WP_Post $post ): array {
		$passages = array();
		foreach ( $this->areas( $post->ID ) as $elements ) {
			$passages = array_merge( $passages, BricksData::passages( $elements, array( $this, 'fields_for' ) ) );
		}
		return $passages;
	}

	/**
	 * The source's areas with translated texts and links.
	 *
	 * @param \WP_Post $source    Source.
	 * @param callable $translate Text translation.
	 * @param string   $lang      Language.
	 * @return array<string, array> Meta key => elements.
	 */
	public function rebuild( \WP_Post $source, callable $translate, string $lang ) {
		return $this->map( $this->areas( $source->ID ), $lang, $translate );
	}

	/**
	 * Saves the areas to a translation.
	 *
	 * @param int   $target Translation.
	 * @param mixed $data   Meta key => elements.
	 */
	public function save( int $target, $data ): void {
		foreach ( (array) $data as $key => $elements ) {
			if ( in_array( $key, self::AREAS, true ) && is_array( $elements ) ) {
				update_post_meta( $target, $key, wp_slash( $elements ) );
			}
		}
		if ( '' === (string) get_post_meta( $target, self::EDITOR_MODE, true ) ) {
			update_post_meta( $target, self::EDITOR_MODE, 'bricks' );
		}
		/**
		 * Fires after Tonguana saved a Bricks translation, so cached CSS
		 * files can be regenerated.
		 *
		 * @param int $target Translation.
		 */
		do_action( 'tonguana_bricks_saved', $target );
	}

	/**
	 * Gives a new translation the source's areas and settings, links pointed
	 * at translations, texts as the source's. A template's display
	 * conditions are not copied: they stay on the original.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Translation.
	 * @param string $lang      Its language.
	 */
	public function fill_new( $source_id, $target_id, $lang ): void {
		$source_id = (int) $source_id;
		$target_id = (int) $target_id;
		$source    = get_post( $source_id );
		if ( ! $source || ! $this->handles( $source ) ) {
			return;
		}
		foreach ( self::COPIED as $key ) {
			$value = get_post_meta( $source_id, $key, true );
			if ( self::TEMPLATE_META === $key && is_array( $value ) ) {
				unset( $value['templateConditions'] );
			}
			if ( '' !== $value && array() !== $value ) {
				update_post_meta( $target_id, $key, wp_slash( $value ) );
			}
		}
		$this->save( $target_id, $this->map( $this->areas( $source_id ), (string) $lang, null ) );
	}

	/**
	 * What an element holds.
	 *
	 * @param string $name Element name.
	 * @return array{text: array, repeaters: string[]}
	 */
	public function fields_for( string $name ): array {
		$text = array();
		foreach ( self::KNOWN[ $name ] ?? array() as $key => $format ) {
			$text[ $key ] = array(
				'format' => $format,
				'label'  => ucfirst( $key ),
			);
		}
		/**
		 * Filters what Tonguana translates in a Bricks element. Keys
		 * in COMMON_TEXT (text, title, content…) are translated in every element.
		 *
		 * @param array  $fields text (setting => format, label), repeaters (setting names).
		 * @param string $name   Element name.
		 */
		return (array) apply_filters(
			'tonguana_bricks_fields',
			array(
				'text'      => $text,
				'repeaters' => self::REPEATERS[ $name ] ?? array(),
			),
			$name
		);
	}

	/**
	 * The areas of a post: meta key => elements.
	 *
	 * @param int $post_id Post.
	 * @return array<string, array>
	 */
	private function areas( int $post_id ): array {
		$areas = array();
		foreach ( self::AREAS as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( is_array( $value ) && $value ) {
				$areas[ $key ] = $value;
			}
		}
		return $areas;
	}

	/**
	 * Areas with links mapped and texts translated (when a translator is given).
	 *
	 * @param array         $areas     Meta key => elements.
	 * @param string        $lang      Language.
	 * @param callable|null $translate Translation, or null to keep texts.
	 */
	private function map( array $areas, string $lang, ?callable $translate ): array {
		$links = new LinkMapper( $this->translations, $this->settings );
		foreach ( $areas as $key => $elements ) {
			$areas[ $key ] = BricksData::walk(
				$elements,
				array( $this, 'fields_for' ),
				static function ( string $text, string $format ) use ( $translate ) {
					return $translate ? $translate( $text, $format ) : $text;
				},
				static function ( array $link ) use ( $links, $lang ) {
					if ( isset( $link['postId'] ) && is_numeric( $link['postId'] ) && (int) $link['postId'] > 0 ) {
						$mapped         = $links->post_id( (int) $link['postId'], $lang );
						$link['postId'] = is_string( $link['postId'] ) ? (string) $mapped : $mapped;
					}
					if ( isset( $link['url'] ) && is_string( $link['url'] ) ) {
						$link['url'] = $links->url( $link['url'], $lang );
					}
					return $link;
				}
			);
		}
		return $areas;
	}
}
