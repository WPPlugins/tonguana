<?php
/**
 * Custom fields: ACF and plain post meta.
 *
 * @package Tonguana
 */

namespace Tonguana\Content;

use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Decides what happens to each custom field of a translated post:
 *
 * - translate: the text differs per language. It is offered as a passage on
 *   the side-by-side screen and to machine translation, and a new
 *   translation starts with the source text.
 * - copy: the value is the same in every language (a date, a number, an
 *   image). It is copied to new translations and kept in sync whenever any
 *   language version is saved.
 * - map: the value points at posts or terms (a related product, a
 *   category). It is kept in sync like copy, but each id is replaced by its
 *   translation in the version's language, when there is one.
 * - ignore: left alone. Fields nobody described are ignored, so nothing
 *   changes unless a site or plugin asks for it.
 *
 * ACF fields get a "Translation" setting, with a default by field type.
 * Plain meta is described with the tonguana_meta_fields filter.
 */
final class MetaFields {

	const TRANSLATE = 'translate';
	const COPY      = 'copy';
	const MAP       = 'map';
	const IGNORE    = 'ignore';

	/** The ACF field setting. */
	const ACF_SETTING = 'tonguana_translation';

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
	 * Whether a sync is writing, so it does not start another.
	 *
	 * @var bool
	 */
	private $syncing = false;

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
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		// After ACF (acf/save_post runs on save_post at priority 10) and after the translator.
		add_action( 'save_post', array( $this, 'sync_from' ), 40, 2 );
		add_filter( 'tonguana_meta_passages', array( $this, 'passages' ), 10, 2 );
		add_action( 'acf/render_field_settings', array( $this, 'acf_setting' ) );
		add_action( 'tonguana_translation_created', array( $this, 'fill_new' ), 10, 3 );
	}

	/**
	 * The mode for a field type when the field does not say. Pure.
	 *
	 * @param string $type ACF field type.
	 */
	public static function acf_default( string $type ): string {
		if ( in_array( $type, array( 'text', 'textarea', 'wysiwyg' ), true ) ) {
			return self::TRANSLATE;
		}
		if ( in_array( $type, array( 'post_object', 'relationship', 'page_link', 'taxonomy' ), true ) ) {
			return self::MAP;
		}
		return self::COPY;
	}

	/**
	 * The mode of a key in a set of rules. Pure.
	 *
	 * @param string                $meta_key Meta key.
	 * @param array<string, string> $rules    Meta key (a trailing * matches any end) => mode.
	 * @return string|null Null when no rule matches.
	 */
	public static function rule_for( string $meta_key, array $rules ): ?string {
		if ( isset( $rules[ $meta_key ] ) ) {
			return self::valid( (string) $rules[ $meta_key ] );
		}
		$best = null;
		$len  = -1;
		foreach ( $rules as $pattern => $mode ) {
			$pattern = (string) $pattern;
			if ( '*' === substr( $pattern, -1 ) ) {
				$prefix = substr( $pattern, 0, -1 );
				if ( strlen( $prefix ) > $len && 0 === strpos( $meta_key, $prefix ) ) {
					$best = self::valid( (string) $mode );
					$len  = strlen( $prefix );
				}
			}
		}
		return $best;
	}

	/**
	 * Every non-ignored field of a post: meta key => mode, plus ACF details.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, array{mode: string, kind: string, label: string, format: string}>
	 */
	public function fields_of( int $post_id ): array {
		$meta = get_post_meta( $post_id );
		if ( ! is_array( $meta ) || ! $meta ) {
			return array();
		}
		/**
		 * Describes plain custom fields: meta key => 'translate', 'copy', 'map'
		 * or 'ignore'. A key ending in * matches every key that starts with
		 * the rest. ACF fields are described by their own setting instead.
		 *
		 * @param array<string, string> $rules   Rules.
		 * @param int                   $post_id Post id.
		 */
		$rules  = (array) apply_filters( 'tonguana_meta_fields', array(), $post_id );
		$fields = array();
		foreach ( array_keys( $meta ) as $key ) {
			$key = (string) $key;
			if ( '' === $key || '_' === $key[0] ) {
				continue;
				// Internal keys, and ACF's "_name" references (handled with their field).
			}
			$field = $this->acf_field( $key, $meta );
			if ( $field ) {
				$mode           = self::valid( (string) ( $field[ self::ACF_SETTING ] ?? '' ) );
				$mode           = null !== $mode ? $mode : self::acf_default( (string) ( $field['type'] ?? '' ) );
				$kind           = 'taxonomy' === ( $field['type'] ?? '' ) ? TranslationRepository::TYPE_TERM : TranslationRepository::TYPE_POST;
				$type           = (string) ( $field['type'] ?? '' );
				$fields[ $key ] = array(
					'mode'   => $mode,
					'kind'   => $kind,
					'label'  => (string) ( $field['label'] ?? $key ),
					'format' => 'wysiwyg' === $type ? 'html' : 'text',
					'acf'    => '_' . $key,
				);
				continue;
			}
			$mode = self::rule_for( $key, $rules );
			if ( null !== $mode ) {
				$fields[ $key ] = array(
					'mode'   => $mode,
					'kind'   => TranslationRepository::TYPE_POST,
					'label'  => $key,
					'format' => 'text',
					'acf'    => '',
				);
			}
		}//end foreach
		return array_filter(
			$fields,
			static function ( $field ) {
				return self::IGNORE !== $field['mode'];
			}
		);
	}

	/**
	 * Fills a new translation's fields from its source: translate fields
	 * start with the source text; copy and map fields are synced.
	 *
	 * @param int    $source_id Source post.
	 * @param int    $target_id Translation.
	 * @param string $lang      Translation's language.
	 */
	public function fill_new( $source_id, $target_id, $lang ): void {
		$source_id = (int) $source_id;
		$target_id = (int) $target_id;
		$lang      = (string) $lang;
		foreach ( $this->fields_of( $source_id ) as $key => $field ) {
			$this->write( $source_id, $target_id, $lang, $key, $field );
		}
	}

	/**
	 * Keeps copy and map fields the same across a post's language versions.
	 *
	 * @param int      $post_id Saved post.
	 * @param \WP_Post $post    Post.
	 */
	public function sync_from( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $this->syncing || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post || ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return;
		}
		$group = $this->translations->get_translations( TranslationRepository::TYPE_POST, $post_id );
		if ( count( $group ) < 2 ) {
			return;
		}
		$fields = array_filter(
			$this->fields_of( $post_id ),
			static function ( $field ) {
				return self::TRANSLATE !== $field['mode'];
			}
		);
		if ( ! $fields ) {
			return;
		}
		$this->syncing = true;
		try {
			foreach ( $group as $lang => $member ) {
				if ( (int) $member === $post_id ) {
					continue;
				}
				foreach ( $fields as $key => $field ) {
					$this->write( $post_id, (int) $member, (string) $lang, $key, $field );
				}
			}
		} finally {
			$this->syncing = false;
		}
	}

	/**
	 * Translate fields of a post that hold text, as passages: meta key =>
	 * [text, format, label]. Used by the side-by-side screen and machine
	 * translation through the tonguana_meta_passages filter.
	 *
	 * @param array    $passages Passages so far.
	 * @param \WP_Post $post     Post.
	 * @return array<string, array{text: string, format: string, label: string}>
	 */
	public function passages( $passages, $post ): array {
		$passages = (array) $passages;
		if ( ! $post instanceof \WP_Post || ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return $passages;
		}
		foreach ( $this->fields_of( $post->ID ) as $key => $field ) {
			if ( self::TRANSLATE !== $field['mode'] ) {
				continue;
			}
			$value = get_post_meta( $post->ID, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$passages[ $key ] = array(
					'text'   => $value,
					'format' => $field['format'],
					'label'  => $field['label'],
				);
			}
		}
		return $passages;
	}

	/**
	 * Adds the Translation setting to every ACF field.
	 *
	 * @param array $field ACF field.
	 */
	public function acf_setting( $field ): void {
		if ( ! function_exists( 'acf_render_field_setting' ) || ! is_array( $field ) ) {
			return;
		}
		$default = self::acf_default( (string) ( $field['type'] ?? '' ) );
		$names   = array(
			self::TRANSLATE => __( 'Translate', 'tonguana' ),
			self::COPY      => __( 'Copy (same in every language)', 'tonguana' ),
			self::MAP       => __( 'Use the translated item', 'tonguana' ),
			self::IGNORE    => __( 'Ignore', 'tonguana' ),
		);
		acf_render_field_setting(
			$field,
			array(
				'label'        => __( 'Translation', 'tonguana' ),
				/* translators: %s: the default choice, e.g. "Translate". */
				'instructions' => sprintf( __( 'What Tonguana does with this field in other languages. Default for this field type: %s.', 'tonguana' ), $names[ $default ] ),
				'name'         => self::ACF_SETTING,
				'type'         => 'select',
				'choices'      => array( '' => __( 'Default', 'tonguana' ) ) + $names,
			),
			true
		);
	}

	/**
	 * Writes one field from a source to a translation.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Target.
	 * @param string $lang      Target language.
	 * @param string $key       Meta key.
	 * @param array  $field     Field description.
	 */
	private function write( int $source_id, int $target_id, string $lang, string $key, array $field ): void {
		$value = get_post_meta( $source_id, $key, true );
		if ( self::MAP === $field['mode'] ) {
			$value = $this->map_value( $value, (string) $field['kind'], $lang );
		}
		update_post_meta( $target_id, $key, is_string( $value ) ? wp_slash( $value ) : $value );
		if ( '' !== $field['acf'] ) {
			update_post_meta( $target_id, $field['acf'], get_post_meta( $source_id, $field['acf'], true ) );
		}
	}

	/**
	 * Replaces post or term ids with their translations in a language.
	 *
	 * @param mixed  $value An id, a list of ids, or a numeric string.
	 * @param string $kind  'post' or 'term'.
	 * @param string $lang  Language.
	 * @return mixed
	 */
	private function map_value( $value, string $kind, string $lang ) {
		if ( is_array( $value ) ) {
			$ids = array_filter( array_map( 'intval', $value ) );
			$this->translations->prime( $kind, $ids );
			return array_map(
				function ( $item ) use ( $kind, $lang ) {
					return is_numeric( $item ) ? $this->map_id( (int) $item, $kind, $lang, $item ) : $item;
				},
				$value
			);
		}
		return is_numeric( $value ) ? $this->map_id( (int) $value, $kind, $lang, $value ) : $value;
	}

	/**
	 * One id's translation, keeping the value's type.
	 *
	 * @param int    $id       Id.
	 * @param string $kind     Kind.
	 * @param string $lang     Language.
	 * @param mixed  $original Original value.
	 * @return mixed
	 */
	private function map_id( int $id, string $kind, string $lang, $original ) {
		$translated = $id > 0 ? $this->translations->get_translation( $kind, $id, $lang ) : null;
		if ( ! $translated ) {
			return $original;
		}
		return is_string( $original ) ? (string) $translated : $translated;
	}

	/**
	 * The ACF field a meta key belongs to, from its "_key" reference.
	 *
	 * @param string $key  Meta key.
	 * @param array  $meta All meta of the post.
	 * @return array|null
	 */
	private function acf_field( string $key, array $meta ): ?array {
		if ( ! function_exists( 'acf_get_field' ) || empty( $meta[ '_' . $key ][0] ) ) {
			return null;
		}
		$reference = (string) $meta[ '_' . $key ][0];
		if ( 0 !== strpos( $reference, 'field_' ) ) {
			return null;
		}
		$field = acf_get_field( $reference );
		return is_array( $field ) ? $field : null;
	}

	/**
	 * A mode, or null for anything else.
	 *
	 * @param string $mode Mode.
	 */
	private static function valid( string $mode ): ?string {
		return in_array( $mode, array( self::TRANSLATE, self::COPY, self::MAP, self::IGNORE ), true ) ? $mode : null;
	}
}
