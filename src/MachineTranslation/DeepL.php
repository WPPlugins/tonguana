<?php
/**
 * DeepL.
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

use Tonguana\Language\Language;

defined( 'ABSPATH' ) || exit;

/**
 * DeepL API (free and paid keys). HTML passages are sent with HTML tag
 * handling, so markup comes back untouched.
 */
final class DeepL extends HttpProvider {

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
		return 'deepl';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return 'DeepL';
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
		// Free-plan keys end in ":fx" and use a separate host.
		$url = ( ':fx' === substr( $this->key, -3 ) ? 'https://api-free.deepl.com' : 'https://api.deepl.com' ) . '/v2/translate';
		$out = array();
		foreach ( array( 'html', 'text' ) as $format ) {
			$group = array_filter(
				$items,
				static function ( $item ) use ( $format ) {
					return $format === $item['format'];
				}
			);
			foreach ( self::batches( $group, 50, 100000 ) as $batch ) {
				$body = array(
					'text'        => array_values( wp_list_pluck( $batch, 'text' ) ),
					'source_lang' => self::source_code( $from ),
					'target_lang' => self::target_code( $to ),
				);
				if ( 'html' === $format ) {
					$body['tag_handling'] = 'html';
				}
				/**
				 * Filters a DeepL request, e.g. to add "formality" or choose
				 * another regional variant in "target_lang". Tonguana
				 * Pro's tone and style settings use it.
				 *
				 * @param array    $body   Request body.
				 * @param Language $from   Source language.
				 * @param Language $to     Target language.
				 * @param string   $format 'html' or 'text'.
				 */
				$body = (array) apply_filters( 'tonguana_deepl_request', $body, $from, $to, $format );
				$data = $this->post_json( $url, $body, array( 'Authorization' => 'DeepL-Auth-Key ' . $this->key ) );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				$texts = wp_list_pluck( (array) ( $data['translations'] ?? array() ), 'text' );
				if ( count( $texts ) !== count( $batch ) ) {
					return new \WP_Error( 'tonguana_mt_response', __( 'DeepL returned an unexpected response.', 'tonguana' ) );
				}
				$out += array_combine( array_keys( $batch ), array_map( 'strval', $texts ) );
			}//end foreach
		}//end foreach
		return $out;
	}

	/**
	 * DeepL source language code, e.g. "EN".
	 *
	 * @param Language $language Language.
	 */
	public static function source_code( Language $language ): string {
		return strtoupper( (string) strtok( $language->code(), '-' ) );
	}

	/**
	 * DeepL target language code: regional variants where DeepL needs them.
	 *
	 * @param Language $language Language.
	 */
	public static function target_code( Language $language ): string {
		$locale  = $language->locale();
		$primary = self::source_code( $language );
		if ( 'EN' === $primary ) {
			return 'en_GB' === $locale ? 'EN-GB' : 'EN-US';
		}
		if ( 'PT' === $primary ) {
			return 'pt_BR' === $locale ? 'PT-BR' : 'PT-PT';
		}
		if ( 'ZH' === $primary ) {
			return in_array( $locale, array( 'zh_TW', 'zh_HK' ), true ) ? 'ZH-HANT' : 'ZH-HANS';
		}
		return $primary;
	}
}
