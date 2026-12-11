<?php
/**
 * Passage-by-passage translation of posts.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

use Tonguana\Language\LanguageRegistry;
use Tonguana\MachineTranslation\MachineTranslation;
use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a translation in step with its source, passage by passage.
 *
 * The translated post stores its passages (segment key => translated text)
 * and the id of the post it was translated from. Saving rebuilds its title,
 * excerpt and content from the source's current structure, so blocks added,
 * moved or removed in the source follow automatically. Passages whose source
 * text changed have no translation yet; their number is stored on the
 * translation, so lists can flag it as out of date.
 */
final class Translator {

	const META_SEGMENTS = '_tonguana_segments';
	const META_SOURCE   = '_tonguana_source';
	const META_OUTDATED = '_tonguana_outdated';

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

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
	 * Segmenter.
	 *
	 * @var Segmenter
	 */
	private $segmenter;

	/**
	 * Machine translation.
	 *
	 * @var MachineTranslation
	 */
	private $mt;

	/**
	 * True while this class saves a translation (so it does not react to its own save).
	 *
	 * @var bool
	 */
	private $saving = false;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param TranslationRepository $translations Translations.
	 * @param Settings              $settings     Settings.
	 * @param Segmenter             $segmenter    Segmenter.
	 * @param MachineTranslation    $mt           Machine translation.
	 */
	public function __construct( LanguageRegistry $languages, TranslationRepository $translations, Settings $settings, Segmenter $segmenter, MachineTranslation $mt ) {
		$this->languages    = $languages;
		$this->translations = $translations;
		$this->settings     = $settings;
		$this->segmenter    = $segmenter;
		$this->mt           = $mt;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'save_post', array( $this, 'source_saved' ), 30, 2 );
	}

	/**
	 * Language of a post (untagged content counts as the default language).
	 *
	 * @param int $post_id Post id.
	 */
	public function language_of( int $post_id ): string {
		$lang = $this->translations->get_language( TranslationRepository::TYPE_POST, $post_id );
		if ( $lang ) {
			return $lang;
		}
		$default = $this->languages->default_language();
		return $default ? $default->code() : '';
	}

	/**
	 * The current translation of a source post into a language, if any.
	 *
	 * @param int    $source_id Source post.
	 * @param string $lang      Language.
	 */
	public function target( int $source_id, string $lang ): ?int {
		return $this->translations->get_translation( TranslationRepository::TYPE_POST, $source_id, $lang );
	}

	/**
	 * Passages of a source post with their stored translations.
	 *
	 * @param \WP_Post $source Source post.
	 * @param int|null $target Translation, if it exists.
	 * @return array{segments: array, translations: array<string, string>, missing: string[], translated_by_hand: bool}
	 */
	public function status( \WP_Post $source, ?int $target ): array {
		$segments     = $this->segmenter->segments( $source );
		$stored       = $target ? Segmenter::upgrade_keys( $this->stored( $target ), $segments ) : array();
		$translations = array_intersect_key( $stored, $segments );
		return array(
			'segments'           => $segments,
			'translations'       => $translations,
			'missing'            => array_keys( array_diff_key( $segments, $translations ) ),
			// A translation written in the block editor, never through this screen.
			'translated_by_hand' => $target && ! $stored && '' !== trim( (string) get_post_field( 'post_content', $target ) ),
		);
	}

	/**
	 * Translated passages as posted, cleaned by each passage's format (as
	 * save() stores them); keys the source does not have are dropped.
	 *
	 * @param \WP_Post $source Source post.
	 * @param array    $posted Passage key => text, unslashed.
	 * @return array<string, string>
	 */
	public function sanitize_passages( \WP_Post $source, array $posted ): array {
		$segments = $this->segmenter->segments( $source );
		$clean    = array();
		foreach ( $posted as $key => $text ) {
			$key = (string) $key;
			if ( isset( $segments[ $key ] ) && is_scalar( $text ) ) {
				$clean[ $key ] = $this->clean( (string) $text, $segments[ $key ] );
			}
		}
		return $clean;
	}

	/**
	 * Saves translations of passages and rebuilds the translated post.
	 *
	 * @param \WP_Post              $source       Source post.
	 * @param string                $lang         Target language.
	 * @param array<string, string> $translations Passage key => translated text. Empty text removes a translation.
	 * @param string                $status       '' keeps the translation's status (new ones are drafts); 'publish' publishes.
	 * @return int|\WP_Error Translation id.
	 */
	public function save( \WP_Post $source, string $lang, array $translations, string $status = '' ) {
		$target = $this->ensure_target( $source, $lang );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$segments = $this->segmenter->segments( $source );
		$stored   = Segmenter::upgrade_keys( $this->stored( $target ), $segments );
		foreach ( $translations as $key => $text ) {
			if ( ! isset( $segments[ $key ] ) ) {
				continue;
			}
			$text = $this->clean( (string) $text, $segments[ $key ] );
			if ( '' === $text ) {
				unset( $stored[ $key ] );
			} else {
				$stored[ $key ] = $text;
			}
		}
		// Keep only passages the source still has.
		$stored = array_intersect_key( $stored, $segments );

		$built   = $this->segmenter->rebuild( $source, $stored, $lang );
		$meta    = $built['meta'];
		$builder = $built['builder'];
		unset( $built['meta'], $built['builder'] );
		$built['ID'] = $target;
		if ( 'publish' === $status && current_user_can( 'publish_post', $target ) ) {
			$built['post_status'] = 'publish';
		}
		$this->saving = true;
		try {
			$result = wp_update_post( wp_slash( $built ), true );
		} finally {
			$this->saving = false;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $meta as $meta_key => $value ) {
			update_post_meta( $target, $meta_key, wp_slash( $value ) );
		}
		if ( $builder ) {
			$builder['builder']->save( $target, $builder['data'] );
		}
		update_post_meta( $target, self::META_SEGMENTS, $stored );
		update_post_meta( $target, self::META_SOURCE, $source->ID );
		update_post_meta( $target, self::META_OUTDATED, count( array_diff_key( $segments, $stored ) ) );
		/**
		 * Fires after translated passages are saved, from the side-by-side
		 * screen or machine translation. A translation memory can learn from
		 * them.
		 *
		 * @param array<string, array> $segments     Source passages by key (text, format, kind, label).
		 * @param array<string, string> $translations Saved translations by key.
		 * @param string                $from         Source language code.
		 * @param string                $to           Target language code.
		 * @param int                   $target       Translation post id.
		 */
		do_action( 'tonguana_translation_saved', array_intersect_key( $segments, $stored ), $stored, $this->language_of( $source->ID ), $lang, $target );
		return $target;
	}

	/**
	 * Machine-translates the passages that have no translation yet, then saves.
	 *
	 * @param \WP_Post $source Source post.
	 * @param string   $lang   Target language.
	 * @return array{target: int, filled: int}|\WP_Error
	 */
	public function machine_translate( \WP_Post $source, string $lang ) {
		$from = $this->languages->get( $this->language_of( $source->ID ) );
		$to   = $this->languages->get( $lang );
		if ( ! $from || ! $to ) {
			return new \WP_Error( 'tonguana_unknown_language', __( 'That language does not exist.', 'tonguana' ) );
		}
		$target = $this->target( $source->ID, $lang );
		$status = $this->status( $source, $target );
		$items  = array();
		foreach ( $status['missing'] as $key ) {
			$items[ $key ] = array(
				'text'   => $status['segments'][ $key ]['text'],
				'format' => $status['segments'][ $key ]['format'],
			);
		}
		if ( ! $items ) {
			return array(
				'target' => (int) $target,
				'filled' => 0,
			);
		}
		$result = $this->mt->translate(
			$items,
			$from,
			$to,
			array(
				'object_type' => 'post',
				'object_id'   => $source->ID,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$saved = $this->save( $source, $lang, $result );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return array(
			'target' => (int) $saved,
			'filled' => count( array_intersect_key( $result, $items ) ),
		);
	}

	/**
	 * The translation post, created as a draft (linked to the source) when missing.
	 *
	 * @param \WP_Post $source Source post.
	 * @param string   $lang   Target language.
	 * @return int|\WP_Error
	 */
	public function ensure_target( \WP_Post $source, string $lang ) {
		if ( ! $this->languages->exists( $lang ) || $lang === $this->language_of( $source->ID ) ) {
			return new \WP_Error( 'tonguana_bad_target', __( 'Choose a language other than the content’s own.', 'tonguana' ) );
		}
		$existing = $this->target( $source->ID, $lang );
		if ( $existing ) {
			return $existing;
		}
		$type = get_post_type_object( $source->post_type );
		if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) {
			return new \WP_Error( 'tonguana_forbidden', __( 'You are not allowed to create this translation.', 'tonguana' ) );
		}

		// Products start as a full copy (prices, stock, variations…) through the WooCommerce integration.
		/**
		 * Filters the creation of a translation. Return a post id to use it.
		 *
		 * @param int|null|\WP_Error $id     Translation id, or null to use the default.
		 * @param \WP_Post           $source Source post.
		 * @param string             $lang   Target language.
		 */
		$created = apply_filters( 'tonguana_create_translation', null, $source, $lang );
		if ( null !== $created ) {
			return $created;
		}

		if ( ! $this->translations->get_language( TranslationRepository::TYPE_POST, $source->ID ) ) {
			$this->translations->set_language( TranslationRepository::TYPE_POST, $source->ID, $this->language_of( $source->ID ) );
		}
		$parent = $source->post_parent ? $this->target( (int) $source->post_parent, $lang ) : null;
		$id     = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => $source->post_type,
					'post_status'    => 'draft',
					'post_title'     => $source->post_title,
					'post_name'      => $source->post_name,
					'post_parent'    => $parent ? $parent : 0,
					'menu_order'     => $source->menu_order,
					'comment_status' => $source->comment_status,
					'ping_status'    => $source->ping_status,
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->translations->set_language( TranslationRepository::TYPE_POST, (int) $id, $lang );
		$linked = $this->translations->link( TranslationRepository::TYPE_POST, $source->ID, (int) $id );
		if ( is_wp_error( $linked ) ) {
			return $linked;
		}
		// The slug was checked before the language was set; now translations may share it.
		if ( '' !== $source->post_name ) {
			$this->saving = true;
			wp_update_post(
				array(
					'ID'        => (int) $id,
					'post_name' => $source->post_name,
				)
			);
			$this->saving = false;
		}

		/**
		 * Fires after a translation was created from its source (custom
		 * fields are filled in here, see Content\MetaFields).
		 *
		 * @param int    $source Source post id.
		 * @param int    $id     New translation's id.
		 * @param string $lang   Its language.
		 */
		do_action( 'tonguana_translation_created', $source->ID, (int) $id, $lang );

		// Featured image, page template, and terms mapped to their translations.
		$thumbnail = get_post_thumbnail_id( $source );
		if ( $thumbnail ) {
			set_post_thumbnail( (int) $id, $thumbnail );
		}
		$template = get_page_template_slug( $source );
		if ( $template ) {
			update_post_meta( (int) $id, '_wp_page_template', $template );
		}
		foreach ( get_object_taxonomies( $source->post_type ) as $taxonomy ) {
			if ( ! $this->settings->is_translated_taxonomy( $taxonomy ) ) {
				continue;
			}
			$terms = array();
			foreach ( wp_get_object_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) ) as $term_id ) {
				$translated = $this->translations->get_translation( TranslationRepository::TYPE_TERM, (int) $term_id, $lang );
				if ( $translated ) {
					$terms[] = $translated;
				}
			}
			if ( $terms ) {
				wp_set_object_terms( (int) $id, $terms, $taxonomy );
			}
		}
		return (int) $id;
	}

	/**
	 * When a source post is saved, recounts the changed passages of each
	 * translation made from it.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 */
	public function source_saved( $post_id, $post ): void {
		if ( $this->saving || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return;
		}
		$segments = null;
		foreach ( $this->translations->get_translations( TranslationRepository::TYPE_POST, (int) $post_id ) as $other ) {
			if ( (int) $other === (int) $post_id || (int) get_post_meta( (int) $other, self::META_SOURCE, true ) !== (int) $post_id ) {
				continue;
			}
			$segments = null === $segments ? $this->segmenter->segments( $post ) : $segments;
			$stored   = Segmenter::upgrade_keys( $this->stored( (int) $other ), $segments );
			update_post_meta( (int) $other, self::META_OUTDATED, count( array_diff_key( $segments, $stored ) ) );
		}
	}

	/**
	 * Stored passages of a translation.
	 *
	 * @param int $target Translation id.
	 * @return array<string, string>
	 */
	public function stored( int $target ): array {
		$stored = get_post_meta( $target, self::META_SEGMENTS, true );
		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * Number of passages changed in the source since a translation was made
	 * (0 when it is up to date or was not made through the Translate screen).
	 *
	 * @param int $target Translation id.
	 */
	public function outdated( int $target ): int {
		return (int) get_post_meta( $target, self::META_OUTDATED, true );
	}

	/**
	 * Cleans one translated passage for storage.
	 *
	 * @param string $text    Text.
	 * @param array  $segment Segment.
	 */
	private function clean( string $text, array $segment ): string {
		$text = trim( $text );
		if ( 'html' === $segment['format'] ) {
			return current_user_can( 'unfiltered_html' ) ? $text : wp_kses_post( $text );
		}
		return Segmenter::KIND_EXCERPT === $segment['kind'] ? sanitize_textarea_field( $text ) : sanitize_text_field( $text );
	}
}
