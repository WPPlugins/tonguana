<?php
/**
 * Shared HTTP helpers for API-based providers.
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

defined( 'ABSPATH' ) || exit;

/**
 * JSON POST with WordPress's HTTP API, with readable errors.
 */
abstract class HttpProvider implements Provider {

	/**
	 * Posts JSON and decodes the response.
	 *
	 * @param string $url     URL.
	 * @param array  $body    Body.
	 * @param array  $headers Headers.
	 * @return array|\WP_Error
	 */
	protected function post_json( string $url, array $body, array $headers = array() ) {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 60,
				'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			/* translators: 1: service name, 2: HTTP status code. */
			$message = sprintf( __( '%1$s returned an error (HTTP %2$d).', 'tonguana' ), $this->label(), $code );
			$detail  = is_array( $data ) ? ( $data['message'] ?? ( $data['error']['message'] ?? '' ) ) : '';
			if ( 403 === $code || 401 === $code ) {
				$message .= ' ' . __( 'Check the API key.', 'tonguana' );
			} elseif ( 456 === $code || 429 === $code ) {
				$message .= ' ' . __( 'The account’s quota or rate limit was reached.', 'tonguana' );
			}
			if ( is_string( $detail ) && '' !== $detail ) {
				$message .= ' ' . sanitize_text_field( $detail );
			}
			return new \WP_Error( 'tonguana_mt_http', $message, array( 'status' => $code ) );
		}
		return $data;
	}

	/**
	 * Splits items into batches of at most $size passages and $chars characters.
	 *
	 * @param array $items Items by key.
	 * @param int   $size  Max passages per batch.
	 * @param int   $chars Max characters per batch.
	 * @return array<int, array> Batches (keys kept).
	 */
	protected static function batches( array $items, int $size, int $chars ): array {
		$batches = array();
		$current = array();
		$length  = 0;
		foreach ( $items as $key => $item ) {
			$item_length = strlen( (string) $item['text'] );
			if ( $current && ( count( $current ) >= $size || $length + $item_length > $chars ) ) {
				$batches[] = $current;
				$current   = array();
				$length    = 0;
			}
			$current[ $key ] = $item;
			$length         += $item_length;
		}
		if ( $current ) {
			$batches[] = $current;
		}
		return $batches;
	}
}
