<?php
/**
 * Points links to the site's own content at their translations.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Used by the page-builder integrations: a link to one of the site's posts
 * becomes a link to its published translation in a language. Other links,
 * anchors and links to untranslated content are kept.
 */
final class LinkMapper {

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
	 * The link in a language.
	 *
	 * @param string $url  URL.
	 * @param string $lang Language.
	 */
	public function url( string $url, string $lang ): string {
		if ( '' === $lang || '' === $url || '#' === $url[0] ) {
			return $url;
		}
		$post_id = url_to_postid( $url );
		if ( $post_id <= 0 || ! $this->settings->is_translated_post_type( (string) get_post_type( $post_id ) ) ) {
			return $url;
		}
		$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, $post_id, $lang );
		if ( ! $translated || 'publish' !== get_post_status( $translated ) ) {
			return $url;
		}
		$fragment = (string) wp_parse_url( $url, PHP_URL_FRAGMENT );
		return (string) get_permalink( $translated ) . ( '' !== $fragment ? '#' . $fragment : '' );
	}

	/**
	 * A post id in a language (the id itself without a translation).
	 *
	 * @param int    $id   Post id.
	 * @param string $lang Language.
	 */
	public function post_id( int $id, string $lang ): int {
		$translated = $this->translations->get_translation( TranslationRepository::TYPE_POST, $id, $lang );
		return $translated ? $translated : $id;
	}
}
