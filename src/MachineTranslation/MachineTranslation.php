<?php
/**
 * Machine translation settings and provider selection.
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

use Tonguana\Language\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Which provider the site uses, and its credentials.
 *
 * Settings live in one option that is not autoloaded. API keys are never
 * printed back into pages; the settings screen only shows their last four
 * characters.
 */
final class MachineTranslation {

	const OPTION = 'tonguana_mt';

	/**
	 * Record of requests.
	 *
	 * @var UsageLog
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param UsageLog|null $log Record of requests.
	 */
	public function __construct( ?UsageLog $log = null ) {
		$this->log = $log ? $log : new UsageLog();
	}

	/**
	 * Record of what was sent to services.
	 */
	public function log(): UsageLog {
		return $this->log;
	}

	/**
	 * Price per million characters by provider, for cost estimates.
	 *
	 * @return array<string, float>
	 */
	public function prices(): array {
		return UsageLog::prices( ':fx' === substr( (string) $this->settings()['deepl_key'], -3 ) );
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array{provider: string, connector: string, deepl_key: string, google_key: string}
	 */
	public function settings(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'provider'   => '',
				'connector'  => '',
				'deepl_key'  => '',
				'google_key' => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Saves settings. An empty key field keeps the saved key; "clear" removes it.
	 *
	 * @param array $values Submitted values.
	 */
	public function save( array $values ): void {
		$settings = $this->settings();
		$ids      = array_keys( $this->providers() );
		if ( isset( $values['provider'] ) ) {
			$provider             = sanitize_key( (string) $values['provider'] );
			$settings['provider'] = in_array( $provider, $ids, true ) ? $provider : '';
		}
		if ( isset( $values['connector'] ) ) {
			$settings['connector'] = sanitize_key( (string) $values['connector'] );
		}
		foreach ( array( 'deepl_key', 'google_key' ) as $field ) {
			if ( ! empty( $values[ $field . '_clear' ] ) ) {
				$settings[ $field ] = '';
			} elseif ( isset( $values[ $field ] ) && '' !== trim( (string) $values[ $field ] ) ) {
				$settings[ $field ] = sanitize_text_field( (string) $values[ $field ] );
			}
		}
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * Every available provider, by id.
	 *
	 * @return array<string, Provider>
	 */
	public function providers(): array {
		$settings  = $this->settings();
		$providers = array(
			'wordpress-ai' => new WordPressAi( (string) $settings['connector'] ),
			'deepl'        => new DeepL( (string) $settings['deepl_key'] ),
			'google'       => new GoogleTranslate( (string) $settings['google_key'] ),
		);
		/**
		 * Filters the machine translation providers. Add an object that
		 * implements Tonguana\MachineTranslation\Provider.
		 *
		 * @param array<string, Provider> $providers Providers by id.
		 * @param array                   $settings  Saved settings.
		 */
		$providers = (array) apply_filters( 'tonguana_mt_providers', $providers, $settings );
		return array_filter(
			$providers,
			static function ( $provider ) {
				return $provider instanceof Provider;
			}
		);
	}

	/**
	 * The chosen provider, if it is ready to use.
	 */
	public function active(): ?Provider {
		$id        = (string) $this->settings()['provider'];
		$providers = $this->providers();
		return '' !== $id && isset( $providers[ $id ] ) && $providers[ $id ]->is_ready() ? $providers[ $id ] : null;
	}

	/**
	 * Translates passages with the chosen provider.
	 *
	 * Passages go through the tonguana_mt_before filter first (where
	 * a translation memory or glossary can answer some of them, or adjust the
	 * text) and the result through tonguana_mt_after.
	 *
	 * Every request that reaches the provider is recorded (without its text)
	 * in the UsageLog, which the Machine translation and Coverage tabs show.
	 *
	 * @param array<string, array{text: string, format: string}> $items   Passages by key.
	 * @param Language                                           $from    Source language.
	 * @param Language                                           $to      Target language.
	 * @param array                                              $context What is translated: object_type and object_id.
	 * @return array<string, string>|\WP_Error
	 */
	public function translate( array $items, Language $from, Language $to, array $context = array() ) {
		$provider = $this->active();
		if ( ! $provider ) {
			return new \WP_Error( 'tonguana_mt_not_set_up', __( 'Machine translation is not set up. Choose a service on Languages → Machine translation.', 'tonguana' ) );
		}
		/**
		 * Filters passages before machine translation. Return [ 'done' => [key => text], 'todo' => items ]
		 * to answer some passages without calling the provider.
		 *
		 * @param array{done: array<string, string>, todo: array} $work     Passages.
		 * @param Language                                        $from     Source language.
		 * @param Language                                        $to       Target language.
		 * @param Provider                                        $provider Provider.
		 */
		$work = (array) apply_filters(
			'tonguana_mt_before',
			array(
				'done' => array(),
				'todo' => $items,
			),
			$from,
			$to,
			$provider
		);
		$done = isset( $work['done'] ) && is_array( $work['done'] ) ? $work['done'] : array();
		$todo = isset( $work['todo'] ) && is_array( $work['todo'] ) ? $work['todo'] : array();
		if ( $todo ) {
			$result = $provider->translate( $todo, $from, $to );
			$this->log->record( $provider->id(), $from->code(), $to->code(), $todo, $context, ! is_wp_error( $result ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$done += $result;
		}
		/**
		 * Filters machine translations before they are saved.
		 *
		 * @param array<string, string> $done     Translations by key.
		 * @param array                 $items    Passages sent.
		 * @param Language              $from     Source language.
		 * @param Language              $to       Target language.
		 * @param Provider              $provider Provider.
		 */
		return (array) apply_filters( 'tonguana_mt_after', $done, $items, $from, $to, $provider );
	}
}
