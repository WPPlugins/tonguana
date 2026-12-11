<?php
/**
 * TranslatePress data.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

use Tonguana\Admin\LanguagePresets;
use Tonguana\Plugin;
use Tonguana\Translation\Segmenter;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads TranslatePress's data (checked against TranslatePress 3.3) and
 * turns it into separate translated posts and terms.
 *
 * - The "trp_settings" option: default-language and translation-languages
 *   (locales), url-slugs (locale => code used in URLs),
 *   add-subdirectory-to-default-language.
 * - One table per language, {prefix}trp_dictionary_{default}_{language}
 *   (locales lowercased): original, translated, status (0 not translated,
 *   1 machine, 2 human). Strings are text nodes of the rendered page and are
 *   not tied to a post, so passages are matched by their text.
 *
 * Translations are created as posts of their own, linked to the original
 * and sharing its slug, so /fr/page/ addresses stay the same. A version is
 * created only when at least one of its passages is translated.
 */
final class TranslatePressSource implements Source, CreatesTranslations {

	/**
	 * Translation lookups by language code (cache for one request).
	 *
	 * @var array<string, array<string, string>>
	 */
	private $cache = array();

	/**
	 * Id.
	 */
	public function id(): string {
		return 'translatepress';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return 'TranslatePress';
	}

	/**
	 * Whether TranslatePress settings with a second language exist.
	 */
	public function has_data(): bool {
		return count( $this->locales() ) > 1;
	}

	/**
	 * Languages, in TranslatePress's order.
	 *
	 * @return array<int, array{code: string, locale: string, name: string, native_name: string, rtl: bool}>
	 */
	public function languages(): array {
		$out = array();
		foreach ( $this->locales() as $locale ) {
			$preset = LanguagePresets::get( $locale );
			$out[]  = array(
				'code'        => $this->code_for( $locale ),
				'locale'      => $locale,
				'name'        => $preset ? (string) $preset['name'] : $locale,
				'native_name' => $preset ? (string) $preset['native_name'] : '',
				'rtl'         => $preset ? ! empty( $preset['rtl'] ) : false,
			);
		}
		return $out;
	}

	/**
	 * Default language code.
	 */
	public function default_language(): string {
		$default = (string) ( $this->settings()['default-language'] ?? '' );
		return '' !== $default ? $this->code_for( $default ) : '';
	}

	/**
	 * URL mode: TranslatePress always uses /fr/ folders.
	 *
	 * @return array{mode: string, notes: string[]}
	 */
	public function url_mode(): array {
		$notes = array();
		if ( 'yes' === ( $this->settings()['add-subdirectory-to-default-language'] ?? 'no' ) ) {
			$notes[] = __( 'TranslatePress put the default language in the URL too (/en/). Tonguana serves the default language without a prefix; /en/ addresses still open the same pages.', 'tonguana' );
		}
		return array(
			'mode'  => 'directory',
			'notes' => $notes,
		);
	}

	/**
	 * Groups to link: none, TranslatePress has no separate translations.
	 *
	 * @param string $kind Kind.
	 */
	public function count_units( string $kind ): int {
		return $this->count_items( $kind );
	}

	/**
	 * No existing groups.
	 *
	 * @param string $kind   Kind.
	 * @param int    $offset Offset.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function units( string $kind, int $offset, int $limit ): array {
		return array();
	}

	/**
	 * Site title and tagline translations.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function site_strings(): array {
		$found = array();
		foreach ( $this->target_codes() as $code ) {
			foreach ( array( 'blogname', 'blogdescription' ) as $name ) {
				$original = (string) get_option( $name );
				if ( '' === $original ) {
					continue;
				}
				$translated = StringMatcher::translate( $original, 'text', $this->dictionary( $code, array( $original ) ) );
				if ( null !== $translated ) {
					$found[ $code ][ $name ] = $translated;
				}
			}
		}
		return $found;
	}

	/**
	 * Menus are created by import_menus().
	 *
	 * @return array
	 */
	public function menu_locations(): array {
		return array();
	}

	/**
	 * Notes.
	 *
	 * @return string[]
	 */
	public function notes(): array {
		return array(
			__( 'TranslatePress kept one page for all languages; each language now has its own page, linked to the original and with the same address. Edit translations on the side-by-side screen from now on.', 'tonguana' ),
			__( 'Translated categories and tags get their own slug, from their translated name, so their archive addresses in other languages change (for example /fr/category/actualites/). Add redirects if those pages are linked from elsewhere.', 'tonguana' ),
		);
	}

	/**
	 * Default-language items of translated types.
	 *
	 * @param string $kind 'post' or 'term'.
	 */
	public function count_items( string $kind ): int {
		return count( $this->item_ids( $kind ) );
	}

	/**
	 * Creates the translations of a batch.
	 *
	 * @param string $kind   Kind.
	 * @param int    $offset Offset.
	 * @param int    $limit  Limit.
	 * @return array{items: int, created: int, groups: int, skipped: array<string, int>}
	 */
	public function import_items( string $kind, int $offset, int $limit ): array {
		$ids    = array_slice( $this->item_ids( $kind ), $offset, $limit );
		$result = array(
			'items'   => 0,
			'created' => 0,
			'groups'  => 0,
			'skipped' => array(),
		);
		foreach ( $ids as $id ) {
			++$result['items'];
			$created            = TranslationRepository::TYPE_TERM === $kind ? $this->translate_term( (int) $id, $result['skipped'] ) : $this->translate_post( (int) $id, $result['skipped'] );
			$result['created'] += $created;
			$result['groups']  += $created > 0 ? 1 : 0;
		}
		return $result;
	}

	/**
	 * Translated copies of the theme's menus.
	 */
	public function import_menus(): int {
		$plugin      = Plugin::instance();
		$assignments = $plugin->menus()->assignments();
		$assigned    = 0;
		foreach ( get_nav_menu_locations() as $location => $menu_id ) {
			$menu = wp_get_nav_menu_object( (int) $menu_id );
			if ( ! $menu ) {
				continue;
			}
			$items = (array) wp_get_nav_menu_items( $menu->term_id );
			foreach ( $this->target_codes() as $code ) {
				if ( ! empty( $assignments[ $code ][ $location ] ) && is_nav_menu( $assignments[ $code ][ $location ] ) ) {
					continue;
				}
				$language = $plugin->languages()->get( $code );
				$copy     = wp_create_nav_menu( $menu->name . ' (' . ( $language ? $language->native_name() : $code ) . ')' );
				if ( is_wp_error( $copy ) ) {
					continue;
				}
				$titles  = $this->dictionary( $code, array_map( static fn( $item ) => (string) $item->title, $items ) );
				$new_ids = array();
				foreach ( $items as $item ) {
					$title  = StringMatcher::translate( (string) $item->title, 'text', $titles );
					$object = (int) $item->object_id;
					if ( 'post_type' === $item->type ) {
						$object = (int) ( $plugin->translations()->get_translation( TranslationRepository::TYPE_POST, $object, $code ) ?? $object );
					} elseif ( 'taxonomy' === $item->type ) {
						$object = (int) ( $plugin->translations()->get_translation( TranslationRepository::TYPE_TERM, $object, $code ) ?? $object );
					}
					$new_ids[ $item->ID ] = wp_update_nav_menu_item(
						$copy,
						0,
						array(
							'menu-item-title'     => null !== $title ? $title : (string) $item->title,
							'menu-item-object'    => (string) $item->object,
							'menu-item-object-id' => $object,
							'menu-item-type'      => (string) $item->type,
							'menu-item-url'       => 'custom' === $item->type ? (string) $item->url : '',
							'menu-item-parent-id' => isset( $new_ids[ (int) $item->menu_item_parent ] ) ? (int) $new_ids[ (int) $item->menu_item_parent ] : 0,
							'menu-item-position'  => (int) $item->menu_order,
							'menu-item-status'    => 'publish',
						)
					);
				}//end foreach
				$assignments[ $code ][ $location ] = (int) $copy;
				++$assigned;
			}//end foreach
		}//end foreach
		$plugin->menus()->save( $assignments );
		return $assigned;
	}

	/**
	 * Creates or updates a post's translations.
	 *
	 * @param int   $id      Post id.
	 * @param array $skipped Skipped counts.
	 * @return int Translations created or updated.
	 */
	private function translate_post( int $id, array &$skipped ): int {
		$source = get_post( $id );
		if ( ! $source ) {
			return 0;
		}
		$segments   = ( new Segmenter() )->segments( $source );
		$candidates = array();
		foreach ( $segments as $segment ) {
			$candidates = array_merge( $candidates, StringMatcher::candidates( (string) $segment['text'], (string) $segment['format'] ) );
		}
		$done = 0;
		foreach ( $this->target_codes() as $code ) {
			$dictionary   = $this->dictionary( $code, $candidates );
			$translations = array();
			foreach ( $segments as $key => $segment ) {
				$translated = StringMatcher::translate( (string) $segment['text'], (string) $segment['format'], $dictionary );
				if ( null !== $translated ) {
					$translations[ $key ] = $translated;
				}
			}
			if ( ! $translations ) {
				/* translators: %s: language code. */
				$reason             = sprintf( __( 'Nothing translated in TranslatePress (%s): no version created', 'tonguana' ), $code );
				$skipped[ $reason ] = ( $skipped[ $reason ] ?? 0 ) + 1;
				continue;
			}
			$status = 'publish' === $source->post_status ? 'publish' : '';
			$target = Plugin::instance()->translator()->save( $source, $code, $translations, $status );
			if ( is_wp_error( $target ) ) {
				$skipped[ $target->get_error_message() ] = ( $skipped[ $target->get_error_message() ] ?? 0 ) + 1;
				continue;
			}
			$slug = (string) get_post_meta( $id, '_trp_translated_slug_' . strtolower( $this->locale_for( $code ) ), true );
			if ( '' !== $slug ) {
				wp_update_post(
					array(
						'ID'        => (int) $target,
						'post_name' => sanitize_title( $slug ),
					)
				);
			}
			++$done;
		}//end foreach
		return $done;
	}

	/**
	 * Creates a term's translations from its translated name.
	 *
	 * @param int   $id      Term id.
	 * @param array $skipped Skipped counts.
	 * @return int Translations created.
	 */
	private function translate_term( int $id, array &$skipped ): int {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term ) {
			return 0;
		}
		$repo = Plugin::instance()->translations();
		if ( null === $repo->get_language( TranslationRepository::TYPE_TERM, $id ) ) {
			$repo->set_language( TranslationRepository::TYPE_TERM, $id, $this->default_language() );
		}
		$done = 0;
		foreach ( $this->target_codes() as $code ) {
			if ( $repo->get_translation( TranslationRepository::TYPE_TERM, $id, $code ) ) {
				continue;
			}
			$name = StringMatcher::translate( $term->name, 'text', $this->dictionary( $code, array( $term->name ) ) );
			if ( null === $name ) {
				/* translators: %s: language code. */
				$reason             = sprintf( __( 'Term name not translated in TranslatePress (%s)', 'tonguana' ), $code );
				$skipped[ $reason ] = ( $skipped[ $reason ] ?? 0 ) + 1;
				continue;
			}
			$parent  = $term->parent ? (int) $repo->get_translation( TranslationRepository::TYPE_TERM, (int) $term->parent, $code ) : 0;
			$created = wp_insert_term(
				$name,
				$term->taxonomy,
				array(
					'parent'      => $parent,
					'description' => $term->description,
					'slug'        => sanitize_title( $name ) . ( sanitize_title( $name ) === $term->slug ? '-' . $code : '' ),
				)
			);
			if ( is_wp_error( $created ) ) {
				$skipped[ $created->get_error_message() ] = ( $skipped[ $created->get_error_message() ] ?? 0 ) + 1;
				continue;
			}
			$repo->set_language( TranslationRepository::TYPE_TERM, (int) $created['term_id'], $code );
			$repo->link( TranslationRepository::TYPE_TERM, $id, (int) $created['term_id'] );
			++$done;
		}//end foreach
		return $done;
	}

	/**
	 * Default-language posts or terms of translated types, by id.
	 *
	 * @param string $kind Kind.
	 * @return int[]
	 */
	private function item_ids( string $kind ): array {
		global $wpdb;
		$settings = Plugin::instance()->settings();
		$table    = \Tonguana\Install\Schema::translations_table();
		$default  = $this->default_language();
		if ( TranslationRepository::TYPE_TERM === $kind ) {
			$types = $settings->taxonomies();
			if ( ! $types ) {
				return array();
			}
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- one-off import.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt LEFT JOIN {$table} l ON l.object_type = 'term' AND l.object_id = tt.term_id WHERE tt.taxonomy IN ({$in}) AND ( l.lang IS NULL OR l.lang = %s ) ORDER BY tt.parent, tt.term_id", array_merge( $types, array( $default ) ) ) );
			return array_map( 'intval', $ids );
		}
		$types = array_values( array_diff( $settings->post_types(), array( 'wp_navigation', 'wp_block', 'elementor_library' ) ) );
		if ( ! $types ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- one-off import.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$table} l ON l.object_type = 'post' AND l.object_id = p.ID WHERE p.post_type IN ({$in}) AND p.post_status IN ('publish', 'future', 'draft', 'pending', 'private') AND ( l.lang IS NULL OR l.lang = %s ) ORDER BY p.post_parent, p.ID", array_merge( $types, array( $default ) ) ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * Translations of some strings in a language: original => translated,
	 * human translations winning over machine ones.
	 *
	 * @param string   $code    Language code.
	 * @param string[] $strings Originals.
	 * @return array<string, string>
	 */
	private function dictionary( string $code, array $strings ): array {
		global $wpdb;
		$strings = array_values( array_unique( array_filter( array_map( 'strval', $strings ), static fn( $s ) => '' !== trim( $s ) ) ) );
		$table   = $this->table( $code );
		if ( ! $strings || '' === $table ) {
			return array();
		}
		$cache   = $this->cache[ $code ] ?? array();
		$missing = array_values( array_diff( $strings, array_keys( $cache ) ) );
		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			foreach ( $chunk as $string ) {
				$cache[ $string ] = '';
			}
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- TranslatePress's table; placeholders built above.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM `{$table}` WHERE status IN (1, 2) AND translated <> '' AND original IN ({$in}) ORDER BY status ASC", $chunk ), ARRAY_A );
			foreach ( $rows as $row ) {
				$cache[ (string) $row['original'] ] = (string) $row['translated'];
			}
		}
		$this->cache[ $code ] = $cache;
		return array_intersect_key( $cache, array_flip( $strings ) );
	}

	/**
	 * The dictionary table of a language, or '' when it does not exist.
	 *
	 * @param string $code Language code.
	 */
	private function table( string $code ): string {
		global $wpdb;
		$default = (string) ( $this->settings()['default-language'] ?? '' );
		$locale  = $this->locale_for( $code );
		if ( '' === $default || '' === $locale || ! preg_match( '/^[A-Za-z0-9_\-]+$/', $default . $locale ) ) {
			return '';
		}
		$table = $wpdb->prefix . 'trp_dictionary_' . strtolower( $default ) . '_' . strtolower( $locale );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence check.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ? $table : '';
	}

	/**
	 * Codes of the languages other than the default.
	 *
	 * @return string[]
	 */
	private function target_codes(): array {
		$default = $this->default_language();
		$codes   = array();
		foreach ( $this->locales() as $locale ) {
			$code = $this->code_for( $locale );
			if ( $code !== $default && Plugin::instance()->languages()->exists( $code ) ) {
				$codes[] = $code;
			}
		}
		return $codes;
	}

	/**
	 * URL code of a locale: TranslatePress's url-slugs, else from the locale.
	 *
	 * @param string $locale Locale.
	 */
	private function code_for( string $locale ): string {
		$slugs = (array) ( $this->settings()['url-slugs'] ?? array() );
		$code  = isset( $slugs[ $locale ] ) && '' !== (string) $slugs[ $locale ] ? (string) $slugs[ $locale ] : str_replace( '_', '-', $locale );
		return strtolower( $code );
	}

	/**
	 * Locale of a code.
	 *
	 * @param string $code Code.
	 */
	private function locale_for( string $code ): string {
		foreach ( $this->locales() as $locale ) {
			if ( $this->code_for( $locale ) === $code ) {
				return $locale;
			}
		}
		return '';
	}

	/**
	 * Locales: the default first, then the others.
	 *
	 * @return string[]
	 */
	private function locales(): array {
		$settings = $this->settings();
		$all      = array_values( array_filter( array_map( 'strval', (array) ( $settings['translation-languages'] ?? array() ) ) ) );
		$default  = (string) ( $settings['default-language'] ?? '' );
		if ( '' !== $default && ! in_array( $default, $all, true ) ) {
			array_unshift( $all, $default );
		}
		return $all;
	}

	/**
	 * TranslatePress's settings.
	 */
	private function settings(): array {
		$settings = get_option( 'trp_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}
}
