<?php
/**
 * Divi as a page builder.
 *
 * @package Tonguana
 */

namespace Tonguana\Compat\Divi;

use Tonguana\Settings;
use Tonguana\Translation\LinkMapper;
use Tonguana\Translation\PageBuilder;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Translates pages built with Divi 4 (et_pb_* shortcodes) or Divi 5
 * (divi/* blocks). Both keep the layout in post_content: the translation
 * gets the source's layout with translated texts and links, and Divi's
 * cached CSS for it is cleared.
 */
final class DiviBuilder implements PageBuilder {

	/** Meta copied to a new translation. */
	const COPIED = array( '_et_pb_use_builder', '_et_builder_version', '_et_pb_page_layout', '_et_pb_side_nav', '_et_pb_post_hide_nav', '_et_pb_show_title', '_et_pb_built_for_post_type', '_wp_page_template' );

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
	 * Whether a post holds a Divi layout.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function handles( \WP_Post $post ): bool {
		return DiviBlocks::is_layout( $post->post_content ) || ( false !== strpos( $post->post_content, '[et_pb_' ) && 'off' !== get_post_meta( $post->ID, '_et_pb_use_builder', true ) );
	}

	/**
	 * Texts of the layout.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<int, array{text: string, format: string, label: string}>
	 */
	public function passages( \WP_Post $post ): array {
		return DiviBlocks::is_layout( $post->post_content ) ? DiviBlocks::passages( $post->post_content ) : DiviShortcodes::passages( $post->post_content );
	}

	/**
	 * The source's layout with translated texts and links.
	 *
	 * @param \WP_Post $source    Source.
	 * @param callable $translate Text translation.
	 * @param string   $lang      Language.
	 * @return string Post content.
	 */
	public function rebuild( \WP_Post $source, callable $translate, string $lang ) {
		return $this->map( $source->post_content, $lang, $translate );
	}

	/**
	 * Saves the layout to a translation.
	 *
	 * @param int   $target Translation.
	 * @param mixed $data   Post content.
	 */
	public function save( int $target, $data ): void {
		if ( ! is_string( $data ) ) {
			return;
		}
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $target,
					'post_content' => $data,
				)
			)
		);
		if ( false !== strpos( $data, '[et_pb_' ) && '' === (string) get_post_meta( $target, '_et_pb_use_builder', true ) ) {
			update_post_meta( $target, '_et_pb_use_builder', 'on' );
		}
		if ( class_exists( '\ET_Core_PageResource' ) && method_exists( '\ET_Core_PageResource', 'remove_static_resources' ) ) {
			\ET_Core_PageResource::remove_static_resources( $target, 'all' );
		}
		/**
		 * Fires after Tonguana saved a Divi translation.
		 *
		 * @param int $target Translation.
		 */
		do_action( 'tonguana_divi_saved', $target );
	}

	/**
	 * Gives a new translation the source's Divi settings and its layout,
	 * links pointed at translations, texts as the source's.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Translation.
	 * @param string $lang      Its language.
	 */
	public function fill_new( $source_id, $target_id, $lang ): void {
		$source = get_post( (int) $source_id );
		if ( ! $source || ! $this->handles( $source ) ) {
			return;
		}
		foreach ( self::COPIED as $key ) {
			$value = get_post_meta( $source->ID, $key, true );
			if ( '' !== $value && array() !== $value ) {
				update_post_meta( (int) $target_id, $key, is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
		$this->save( (int) $target_id, $this->map( $source->post_content, (string) $lang, null ) );
	}

	/**
	 * A layout with links mapped and texts translated (when a translator is given).
	 *
	 * @param string        $content   Post content.
	 * @param string        $lang      Language.
	 * @param callable|null $translate Translation, or null to keep texts.
	 */
	private function map( string $content, string $lang, ?callable $translate ): string {
		$links = new LinkMapper( $this->translations, $this->settings );
		$text  = static function ( string $value, string $format ) use ( $translate ) {
			return $translate ? $translate( $value, $format ) : $value;
		};
		$url   = static function ( string $value ) use ( $links, $lang ) {
			return $links->url( $value, $lang );
		};
		if ( DiviBlocks::is_layout( $content ) ) {
			return serialize_blocks( DiviBlocks::walk( parse_blocks( $content ), $text, $url ) );
		}
		return DiviShortcodes::walk( $content, $text, $url );
	}
}
