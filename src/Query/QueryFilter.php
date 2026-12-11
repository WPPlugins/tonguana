<?php
/**
 * Limits post and term queries to one language.
 *
 * @package Tonguana
 */

namespace Tonguana\Query;

use Tonguana\Install\Schema;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a language condition to WP_Query and WP_Term_Query.
 *
 * The language comes from the "lang" query var when set (any context,
 * including admin), otherwise from LanguageContext::query_language(). Use
 * 'lang' => 'all' to switch the filter off for one query.
 *
 * Content with no language row counts as the default language, so a site
 * that adds the plugin does not need to tag every existing post first.
 * Types that are not translated are never filtered.
 */
final class QueryFilter {

	const ALL = 'all';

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
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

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
	 * @param LanguageContext       $context      Context.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, LanguageContext $context, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->settings     = $settings;
		$this->context      = $context;
		$this->translations = $translations;
	}

	/**
	 * Registers filters.
	 */
	public function register_hooks(): void {
		add_action( 'pre_get_posts', array( $this, 'translate_post_in' ), 20 );
		add_filter( 'posts_clauses', array( $this, 'posts_clauses' ), 10, 2 );
		add_filter( 'terms_clauses', array( $this, 'terms_clauses' ), 10, 3 );
	}

	/**
	 * Swaps posts asked for by id (post__in) for their translation in the
	 * current language: a hand-picked product list or an on-sale list built
	 * from ids then shows each item in the visitor's language, once.
	 * Items with no translation are kept as they are.
	 *
	 * @param \WP_Query $query Query.
	 */
	public function translate_post_in( $query ): void {
		if ( ! ( $query instanceof \WP_Query ) || '' !== (string) $query->get( 'lang' ) ) {
			return;
		}
		$ids  = array_filter( array_map( 'intval', (array) $query->get( 'post__in' ) ) );
		$lang = $ids ? $this->context->query_language() : null;
		if ( ! $lang ) {
			return;
		}
		$this->translations->prime( TranslationRepository::TYPE_POST, $ids );
		$mapped = array();
		foreach ( $ids as $id ) {
			$translated                                = $this->translations->get_translation( TranslationRepository::TYPE_POST, $id, $lang );
			$mapped[ $translated ? $translated : $id ] = true;
		}
		$query->set( 'post__in', array_keys( $mapped ) );
	}

	/**
	 * Adds the language JOIN/WHERE to post queries.
	 *
	 * @param array     $clauses Query clauses.
	 * @param \WP_Query $query   Query.
	 * @return array
	 */
	public function posts_clauses( $clauses, $query ) {
		if ( ! ( $query instanceof \WP_Query ) ) {
			return $clauses;
		}
		// Sitemaps (see LanguageContext::is_sitemap_request()) list every language.
		if ( $query->get( 'sitemap' ) ) {
			return $clauses;
		}
		// 'tonguana_missing' => 'fr': default-language posts with no French translation.
		$missing = (string) $query->get( 'tonguana_missing' );
		$default = $this->languages->default_language();
		$missing = $default && $missing !== $default->code() && $this->languages->exists( $missing ) ? $missing : '';

		$lang = '' !== $missing ? $default->code() : $this->language_for( $query->get( 'lang' ) );
		if ( null === $lang || ( '' === $missing && '' === (string) $query->get( 'lang' ) && $this->names_exact_posts( $query ) ) ) {
			return $clauses;
		}
		$types = $this->settings->post_types();
		if ( ! $types ) {
			return $clauses;
		}
		// Queries that name only untranslated post types (revisions, attachments,
		// templates) cannot be narrowed by language: skip the JOIN.
		$asked = $query->get( 'post_type' );
		if ( '' !== $asked && 'any' !== $asked && ! array_intersect( (array) $asked, $types ) ) {
			return $clauses;
		}

		global $wpdb;
		$table             = Schema::translations_table();
		$clauses['join']  .= " LEFT JOIN {$table} AS tonguana_lang ON tonguana_lang.object_type = 'post' AND tonguana_lang.object_id = {$wpdb->posts}.ID";
		$clauses['where'] .= ' AND ' . $this->condition( "{$wpdb->posts}.post_type", $types, $lang );
		if ( '' !== $missing ) {
			$clauses['where'] .= $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$table} AS tonguana_tr WHERE tonguana_tr.object_type = 'post' AND tonguana_tr.group_id = tonguana_lang.group_id AND tonguana_tr.lang = %s )", $missing ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
		}
		return $clauses;
	}

	/**
	 * Adds the language JOIN/WHERE to term queries.
	 *
	 * @param array    $clauses    Query clauses.
	 * @param string[] $taxonomies Taxonomies.
	 * @param array    $args       Query arguments.
	 * @return array
	 */
	public function terms_clauses( $clauses, $taxonomies, $args ) {
		$requested = is_array( $args ) && isset( $args['lang'] ) ? $args['lang'] : null;
		if ( null === $requested && is_array( $args ) && $this->names_exact_terms( $args ) ) {
			return $clauses;
		}
		$lang  = $this->language_for( $requested );
		$types = $this->settings->taxonomies();
		if ( null === $lang || ! $types || ! array_intersect( (array) $taxonomies, $types ) ) {
			return $clauses;
		}
		$table            = Schema::translations_table();
		$clauses['join'] .= " LEFT JOIN {$table} AS tonguana_lang ON tonguana_lang.object_type = 'term' AND tonguana_lang.object_id = t.term_id";
		$clauses['where'] = ( '' !== trim( (string) $clauses['where'] ) ? $clauses['where'] . ' AND ' : '' ) . $this->condition( 'tt.taxonomy', $types, $lang );
		return $clauses;
	}

	/**
	 * Whether a post query asks for specific posts by id. Those are returned
	 * whatever their language: the caller chose them (a block listing picked
	 * posts, related products, a front page set by id).
	 *
	 * @param \WP_Query $query Query.
	 */
	private function names_exact_posts( \WP_Query $query ): bool {
		return (bool) ( $query->get( 'p' ) || $query->get( 'page_id' ) || $query->get( 'attachment_id' ) || $query->get( 'post__in' ) );
	}

	/**
	 * Whether a term query is a lookup rather than a listing. WordPress uses
	 * these internally (term_exists(), get_term_by(), a post's own terms),
	 * and filtering them would hide terms that exist.
	 *
	 * @param array $args Term query arguments.
	 */
	private function names_exact_terms( array $args ): bool {
		foreach ( array( 'include', 'object_ids', 'slug', 'name', 'term_taxonomy_id' ) as $key ) {
			if ( ! empty( $args[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Language to filter by: an explicit query argument wins over the request context.
	 *
	 * @param mixed $requested Value of the "lang" argument.
	 */
	private function language_for( $requested ): ?string {
		if ( is_string( $requested ) && '' !== $requested ) {
			if ( self::ALL === $requested ) {
				return null;
			}
			return $this->languages->exists( $requested ) ? $requested : null;
		}
		return $this->context->query_language();
	}

	/**
	 * SQL condition: untranslated types pass; others must be in $lang, and
	 * the default language also matches content with no language row.
	 *
	 * @param string   $type_column Column holding the post type or taxonomy.
	 * @param string[] $types       Translated types.
	 * @param string   $lang        Language code.
	 */
	private function condition( string $type_column, array $types, string $lang ): string {
		global $wpdb;
		$in      = implode( ',', array_map( static fn( $type ) => $wpdb->prepare( '%s', $type ), $types ) );
		$default = $this->languages->default_language();
		$match   = $wpdb->prepare( 'tonguana_lang.lang = %s', $lang );
		if ( $default && $default->code() === $lang ) {
			$match = "( {$match} OR tonguana_lang.id IS NULL )";
		}
		return "( {$type_column} NOT IN ({$in}) OR {$match} )";
	}
}
