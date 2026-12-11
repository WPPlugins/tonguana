<?php
/**
 * Google Cloud Translation.
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

use Tonguana\Language\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Google Cloud Translation (Basic, v2) with an API key.
 */
final class GoogleTranslate extends HttpProvider {

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Constructor.
	 *
	 * @param string $key API key.
	 */
	public function __construct( string $key ) {
		$this->key = trim( $key );
	}

	/**
	 * Id.
	 */
	public function id(): string {
		return 'google';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return 'Google Cloud Translation';
	}

	/**
	 * Ready when a key is saved.
	 */
	public function is_ready(): bool {
		return '' !== $this->key;
	}

	/**
	 * Translates passages.
	 *
	 * @param array    $items Items.
	 * @param Language $from  Source.
	 * @param Language $to    Target.
	 * @return array<string, string>|\WP_Error
	 */
	public function translate( array $items, Language $from, Language $to ) {
		$url = add_query_arg( 'key', rawurlencode( $this->key ), 'https://translation.googleapis.com/language/translate/v2' );
		$out = array();
		foreach ( array( 'html', 'text' ) as $format ) {
			$group = array_filter(
				$items,
				static function ( $item ) use ( $format ) {
					return $format === $item['format'];
				}
			);
			foreach ( self::batches( $group, 128, 25000 ) as $batch ) {
				$data = $this->post_json(
					$url,
					array(
						'q'      => array_values( wp_list_pluck( $batch, 'text' ) ),
						'source' => self::code( $from ),
						'target' => self::code( $to ),
						'format' => $format,
					)
				);
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				$texts = wp_list_pluck( (array) ( $data['data']['translations'] ?? array() ), 'translatedText' );
				if ( count( $texts ) !== count( $batch ) ) {
					return new \WP_Error( 'tonguana_mt_response', __( 'Google Cloud Translation returned an unexpected response.', 'tonguana' ) );
				}
				// Plain-text results come back HTML-escaped.
				if ( 'text' === $format ) {
					$texts = array_map( 'wp_specialchars_decode', $texts, array_fill( 0, count( $texts ), ENT_QUOTES ) );
				}
				$out += array_combine( array_keys( $batch ), array_map( 'strval', $texts ) );
			}//end foreach
		}//end foreach
		return $out;
	}

	/**
	 * Google language code, e.g. "fr", "pt", "zh-CN", "zh-TW".
	 *
	 * @param Language $language Language.
	 */
	public static function code( Language $language ): string {
		$primary = (string) strtok( $language->code(), '-' );
		if ( 'zh' === $primary ) {
			return in_array( $language->locale(), array( 'zh_TW', 'zh_HK' ), true ) ? 'zh-TW' : 'zh-CN';
		}
		return $primary;
	}
}
