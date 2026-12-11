<?php
/**
 * Language of newly created content, and per-language slugs.
 *
 * @package Tonguana
 */

namespace Tonguana\Content;

use Tonguana\Install\Schema;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Gives new posts and terms a language, and lets translations share a slug.
 *
 * New content gets the language passed in the request ("tonguana_lang", e.g.
 * from an "Add translation" link, which also passes "tonguana_from" to link
 * it to its source), otherwise the default language. Both are only used with
 * a valid nonce ("tonguana_nonce", see request_args()), and a source only
 * when the user may edit it.
 */
final class ContentLanguage {

	/**
	 * Nonce action of the language and source passed in a request.
	 */
	const NONCE = 'tonguana_new_content';

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param Settings              $settings     Settings.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->settings     = $settings;
		$this->translations = $translations;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_insert_post', array( $this, 'post_inserted' ), 5, 3 );
		add_action( 'created_term', array( $this, 'term_created' ), 5, 3 );
		add_filter( 'wp_unique_post_slug', array( $this, 'unique_post_slug' ), 10, 6 );
	}

	/**
	 * Assigns a language to a new post of a translated type.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 * @param bool     $update  Whether this is an update.
	 */
	public function post_inserted( $post_id, $post, $update ): void {
		if ( $update || 'revision' === $post->post_type || ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return;
		}
		if ( $this->translations->get_language( TranslationRepository::TYPE_POST, (int) $post_id ) ) {
			return;
		}
		$lang = $this->requested_language();
		if ( '' === $lang ) {
			return;
		}
		$this->translations->set_language( TranslationRepository::TYPE_POST, (int) $post_id, $lang );

		$from = $this->requested_source();
		if ( $from && get_post( $from ) && current_user_can( 'edit_post', $from ) ) {
			$this->ensure_language( TranslationRepository::TYPE_POST, $from );
			if ( true === $this->translations->link( TranslationRepository::TYPE_POST, $from, (int) $post_id ) ) {
				/** This action is documented in src/Translation/Translator.php */
				do_action( 'tonguana_translation_created', $from, (int) $post_id, $lang );
			}
		}
	}

	/**
	 * Assigns a language to a new term of a translated taxonomy.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function term_created( $term_id, $tt_id, $taxonomy ): void {
		if ( ! $this->settings->is_translated_taxonomy( (string) $taxonomy ) ) {
			return;
		}
		$lang = $this->requested_language();
		if ( '' === $lang ) {
			return;
		}
		$this->translations->set_language( TranslationRepository::TYPE_TERM, (int) $term_id, $lang );
		$from = $this->requested_source();
		if ( $from && term_exists( $from, (string) $taxonomy ) && current_user_can( 'edit_term', $from ) ) {
			$this->ensure_language( TranslationRepository::TYPE_TERM, $from );
			$this->translations->link( TranslationRepository::TYPE_TERM, $from, (int) $term_id );
		}
	}

	/**
	 * Lets translations share a slug: /about/ and /fr/about/ can both be "about".
	 *
	 * WordPress appends "-2" when another post of the type already uses the
	 * slug. If every such post is in a different language, the original slug
	 * is given back.
	 *
	 * @param string $slug          Slug WordPress chose.
	 * @param int    $post_id       Post id.
	 * @param string $post_status   Status.
	 * @param string $post_type     Post type.
	 * @param int    $post_parent   Parent id.
	 * @param string $original_slug Slug that was asked for.
	 * @return string
	 */
	public function unique_post_slug( $slug, $post_id, $post_status, $post_type, $post_parent, $original_slug ) {
		if ( $slug === $original_slug || ! $this->settings->is_translated_post_type( (string) $post_type ) || $this->is_reserved_slug( (string) $original_slug ) ) {
			return $slug;
		}
		$lang = $this->translations->get_language( TranslationRepository::TYPE_POST, (int) $post_id );
		$lang = $lang ? $lang : $this->requested_language();
		if ( '' === $lang ) {
			return $slug;
		}
		// Attachments share the slug namespace with every type; never reuse one of theirs.
		global $wpdb;
		$table   = Schema::translations_table();
		$default = $this->languages->default_language();
		$same    = $wpdb->prepare( 't.lang = %s', $lang );
		if ( $default && $default->code() === $lang ) {
			$same = "( {$same} OR t.id IS NULL )";
		}
		$hierarchical = is_post_type_hierarchical( (string) $post_type );
		$sql          = "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$table} t ON t.object_type = 'post' AND t.object_id = p.ID
			WHERE p.post_name = %s AND p.ID <> %d AND ( p.post_type = 'attachment' OR ( p.post_type = %s AND {$same}" . ( $hierarchical ? ' AND p.post_parent = %d' : '' ) . ' ) ) LIMIT 1';
		$args         = array( $original_slug, (int) $post_id, $post_type );
		if ( $hierarchical ) {
			$args[] = (int) $post_parent;
		}
		$conflict = $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- built from prepared parts.
		if ( $conflict ) {
			return $slug;
		}
		// Only undo WordPress's suffix when a post in another language caused it;
		// it also renames slugs for other reasons.
		$other = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND ID <> %d LIMIT 1", $original_slug, $post_type, (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $other ? $original_slug : $slug;
	}

	/**
	 * Slugs WordPress refuses for routing reasons (feeds, embeds, numbers that
	 * clash with date archives or pagination).
	 *
	 * @param string $slug Slug.
	 */
	private function is_reserved_slug( string $slug ): bool {
		global $wp_rewrite;
		$feeds = ( $wp_rewrite instanceof \WP_Rewrite && is_array( $wp_rewrite->feeds ) ) ? $wp_rewrite->feeds : array();
		return in_array( $slug, $feeds, true ) || 'embed' === $slug || 1 === preg_match( '@^(page)?\d+$@', $slug );
	}

	/**
	 * Gives content from before the plugin (no language row) the default
	 * language, so it can be linked to a new translation.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	private function ensure_language( string $type, int $id ): void {
		$default = $this->languages->default_language();
		if ( $default && ! $this->translations->get_language( $type, $id ) ) {
			$this->translations->set_language( $type, $id, $default->code() );
		}
	}

	/**
	 * Request arguments that give new content a language and a source, for
	 * "Add translation" links and forms.
	 *
	 * @param string $lang Language.
	 * @param int    $from Source post or term, or 0.
	 * @return array{tonguana_lang: string, tonguana_from?: int, tonguana_nonce: string}
	 */
	public static function request_args( string $lang, int $from = 0 ): array {
		$args = array( 'tonguana_lang' => $lang );
		if ( $from ) {
			$args['tonguana_from'] = $from;
		}
		$args['tonguana_nonce'] = wp_create_nonce( self::NONCE );
		return $args;
	}

	/**
	 * Whether the request carries a valid nonce for its language and source.
	 */
	private function request_verified(): bool {
		return isset( $_REQUEST['tonguana_nonce'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['tonguana_nonce'] ) ), self::NONCE );
	}

	/**
	 * Language asked for in the current request, else the default language.
	 */
	private function requested_language(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request_verified() checks the nonce.
		$requested = $this->request_verified() && isset( $_REQUEST['tonguana_lang'] ) ? sanitize_key( wp_unslash( $_REQUEST['tonguana_lang'] ) ) : '';
		if ( '' !== $requested && $this->languages->exists( $requested ) ) {
			return $requested;
		}
		$default = $this->languages->default_language();
		return $default ? $default->code() : '';
	}

	/**
	 * Source object id for a new translation, from the request.
	 */
	private function requested_source(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request_verified() checks the nonce.
		return $this->request_verified() && isset( $_REQUEST['tonguana_from'] ) ? absint( $_REQUEST['tonguana_from'] ) : 0;
	}
}
