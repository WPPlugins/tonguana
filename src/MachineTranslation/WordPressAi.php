<?php
/**
 * Translation through WordPress's AI client (Settings → Connectors).
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

use Tonguana\Language\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the AI provider the site owner connected in WordPress (7.0+):
 * Anthropic (Claude), Google (Gemini), OpenAI or any other connector.
 * The plugin never sees or stores those keys.
 *
 * Each batch is sent as JSON with a strict output schema, and the reply is
 * checked: every passage must come back, and HTML passages must keep their tags.
 */
final class WordPressAi implements Provider {

	/**
	 * Preferred model per connector. Others use the connector's default model.
	 */
	const MODEL_PREFERENCES = array(
		'anthropic' => 'claude-opus-5-5',
	);

	/**
	 * Connector id ('' = WordPress's default).
	 *
	 * @var string
	 */
	private $connector;

	/**
	 * Sends one prompt: fn( string $system, string $prompt, array $schema, string $connector ): string|WP_Error.
	 *
	 * @var callable
	 */
	private $generate;

	/**
	 * Constructor.
	 *
	 * @param string        $connector Connector id, or '' for the default.
	 * @param callable|null $generate  Prompt sender (tests replace it).
	 */
	public function __construct( string $connector = '', ?callable $generate = null ) {
		$this->connector = $connector;
		$this->generate  = $generate ? $generate : array( $this, 'generate_with_wordpress' );
	}

	/**
	 * Id.
	 */
	public function id(): string {
		return 'wordpress-ai';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'WordPress AI (Settings → Connectors)', 'tonguana' );
	}

	/**
	 * Whether WordPress can generate text with the chosen connector.
	 */
	public function is_ready(): bool {
		if ( ! self::available() ) {
			return false;
		}
		try {
			$builder = wp_ai_client_prompt( 'ping' );
			if ( '' !== $this->connector ) {
				$builder = $builder->using_provider( $this->connector );
			}
			return true === $builder->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Whether this WordPress has the AI client at all.
	 */
	public static function available(): bool {
		return function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai();
	}

	/**
	 * Translates passages, a batch at a time.
	 *
	 * @param array    $items Items.
	 * @param Language $from  Source.
	 * @param Language $to    Target.
	 * @return array<string, string>|\WP_Error
	 */
	public function translate( array $items, Language $from, Language $to ) {
		$system = sprintf(
			'You are a professional translator. Translate each item from %1$s (%2$s) to %3$s (%4$s) for a website. '
			. 'Keep the meaning, tone and formatting. For items with format "html", translate only human-readable text: '
			. 'keep every HTML tag, attribute name, URL, class, entity and shortcode (text in square brackets) exactly as it is, '
			. 'and translate the values of alt, title, placeholder and aria-label attributes. '
			. 'Do not add, drop, merge or reorder items. Return every item id with its translation.',
			$from->name(),
			$from->bcp47(),
			$to->name(),
			$to->bcp47()
		);
		/**
		 * Filters the instruction given to the AI provider, e.g. to add a tone
		 * or style for the target language. Tonguana Pro's tone and
		 * style settings use it.
		 *
		 * @param string   $system Instruction.
		 * @param Language $from   Source language.
		 * @param Language $to     Target language.
		 */
		$system = (string) apply_filters( 'tonguana_ai_instructions', $system, $from, $to );
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'items' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'   => array( 'type' => 'string' ),
							'text' => array( 'type' => 'string' ),
						),
						'required'             => array( 'id', 'text' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'items' ),
			'additionalProperties' => false,
		);

		$out = array();
		foreach ( self::batches( $items ) as $batch ) {
			$payload = array();
			foreach ( $batch as $key => $item ) {
				$payload[] = array(
					'id'     => (string) $key,
					'format' => $item['format'],
					'text'   => $item['text'],
				);
			}
			$reply = call_user_func( $this->generate, $system, (string) wp_json_encode( array( 'items' => $payload ), JSON_UNESCAPED_UNICODE ), $schema, $this->connector );
			if ( is_wp_error( $reply ) ) {
				return $reply;
			}
			$parsed = $this->parse( (string) $reply, $batch );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			$out += $parsed;
		}
		return $out;
	}

	/**
	 * Checks and unpacks a reply.
	 *
	 * @param string $reply JSON text.
	 * @param array  $batch Items sent.
	 * @return array<string, string>|\WP_Error
	 */
	private function parse( string $reply, array $batch ) {
		$reply = trim( $reply );
		// Some models wrap JSON in a code fence despite the schema.
		$reply = (string) preg_replace( '/^```(?:json)?\s*|\s*```$/', '', $reply );
		$data  = json_decode( $reply, true );
		if ( ! is_array( $data ) || ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return new \WP_Error( 'tonguana_mt_response', __( 'The AI provider returned a reply that could not be read. Try again.', 'tonguana' ) );
		}
		$out = array();
		foreach ( $data['items'] as $item ) {
			if ( is_array( $item ) && isset( $item['id'], $item['text'] ) && isset( $batch[ $item['id'] ] ) && is_string( $item['text'] ) ) {
				$out[ (string) $item['id'] ] = $item['text'];
			}
		}
		foreach ( $batch as $key => $item ) {
			if ( ! isset( $out[ $key ] ) ) {
				return new \WP_Error( 'tonguana_mt_response', __( 'The AI provider left out part of the text. Try again.', 'tonguana' ) );
			}
			if ( 'html' === $item['format'] && self::tags( $item['text'] ) !== self::tags( $out[ $key ] ) ) {
				// Changed markup could break the block; keep the passage untranslated.
				unset( $out[ $key ] );
			}
		}
		return $out;
	}

	/**
	 * The sequence of tag names in HTML, to check markup survived.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function tags( string $html ): array {
		preg_match_all( '#</?([a-z][a-z0-9-]*)#i', $html, $matches );
		return array_map( 'strtolower', $matches[1] );
	}

	/**
	 * Batches of roughly 40 passages / 12,000 characters.
	 *
	 * @param array $items Items.
	 * @return array<int, array>
	 */
	private static function batches( array $items ): array {
		$batches = array();
		$current = array();
		$length  = 0;
		foreach ( $items as $key => $item ) {
			if ( $current && ( count( $current ) >= 40 || $length + strlen( $item['text'] ) > 12000 ) ) {
				$batches[] = $current;
				$current   = array();
				$length    = 0;
			}
			$current[ $key ] = $item;
			$length         += strlen( $item['text'] );
		}
		if ( $current ) {
			$batches[] = $current;
		}
		return $batches;
	}

	/**
	 * Default prompt sender: WordPress's AI client.
	 *
	 * @param string $system    System instruction.
	 * @param string $prompt    Prompt.
	 * @param array  $schema    JSON schema of the reply.
	 * @param string $connector Connector id or ''.
	 * @return string|\WP_Error
	 */
	public function generate_with_wordpress( string $system, string $prompt, array $schema, string $connector ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'tonguana_mt_unavailable', __( 'This WordPress has no AI client (WordPress 7.0 or later is needed).', 'tonguana' ) );
		}
		try {
			$builder = wp_ai_client_prompt( $prompt )
				->using_system_instruction( $system )
				->as_json_response( $schema );
			if ( '' !== $connector ) {
				$builder = $builder->using_provider( $connector );
				if ( isset( self::MODEL_PREFERENCES[ $connector ] ) ) {
					$builder = $builder->using_model_preference( array( $connector, self::MODEL_PREFERENCES[ $connector ] ) );
				}
			}
			$text = $builder->generate_text();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'tonguana_mt_ai', $e->getMessage() );
		}
		return is_wp_error( $text ) ? $text : (string) $text;
	}
}
