<?php
/**
 * WPML data.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

use Tonguana\Admin\LanguagePresets;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WPML's data.
 *
 * - {prefix}icl_languages: code, english_name, default_locale, active;
 *   {prefix}icl_languages_translations: names (a language's own name is the
 *   row where language_code = display_language_code); {prefix}icl_locale_map
 *   overrides locales.
 * - {prefix}icl_translations: one row per post or term; element_type is
 *   "post_<post type>" or "tax_<taxonomy>", element_id is the post id or, for
 *   terms, the term_taxonomy_id; rows sharing a trid are translations.
 * - {prefix}icl_strings / icl_string_translations: the site title ("Blog
 *   Title") and tagline ("Tagline").
 * - The "icl_sitepress_settings" option: default_language,
 *   language_negotiation_type (1 directories, 2 domains, 3 ?lang=),
 *   languages_order.
 * - Menus are translated as nav_menu terms (element type tax_nav_menu); the
 *   theme locations hold the default language's menus.
 */
final class WpmlSource implements Source {

	/**
	 * Id.
	 */
	public function id(): string {
		return 'wpml';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return 'WPML';
	}

	/**
	 * Whether WPML's tables and settings exist.
	 */
	public function has_data(): bool {
		return $this->table_exists( 'icl_translations' ) && $this->table_exists( 'icl_languages' ) && (bool) get_option( 'icl_sitepress_settings' );
	}

	/**
	 * Active languages, in WPML's order.
	 *
	 * @return array<int, array{code: string, locale: string, name: string, native_name: string, rtl: bool}>
	 */
	public function languages(): array {
		global $wpdb;
		if ( ! $this->has_data() ) {
			return array();
		}
		$table = $wpdb->prefix . 'icl_languages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, english_name, default_locale FROM %i WHERE active = 1 ORDER BY id', $table ), ARRAY_A );
		$native  = $this->native_names();
		$locales = $this->locale_map();
		$order   = array_values( (array) ( $this->settings()['languages_order'] ?? array() ) );
		$out     = array();
		foreach ( $rows as $row ) {
			$code   = strtolower( (string) $row['code'] );
			$locale = isset( $locales[ $code ] ) ? $locales[ $code ] : (string) $row['default_locale'];
			$preset = '' !== $locale ? LanguagePresets::get( $locale ) : null;
			$out[]  = array(
				'code'        => $code,
				'locale'      => $locale,
				'name'        => (string) $row['english_name'],
				'native_name' => isset( $native[ $code ] ) ? $native[ $code ] : (string) ( $preset['native_name'] ?? '' ),
				// WPML decides direction from a fixed list of codes; the locale presets know the same.
				'rtl'         => $preset ? ! empty( $preset['rtl'] ) : in_array( $code, array( 'ar', 'he', 'fa', 'ur', 'yi', 'ps', 'ug', 'ku', 'dv' ), true ),
			);
		}
		if ( $order ) {
			usort(
				$out,
				static function ( $a, $b ) use ( $order ) {
					$pa = array_search( $a['code'], $order, true );
					$pb = array_search( $b['code'], $order, true );
					return ( false === $pa ? PHP_INT_MAX : $pa ) <=> ( false === $pb ? PHP_INT_MAX : $pb );
				}
			);
		}
		return $out;
	}

	/**
	 * Default language.
	 */
	public function default_language(): string {
		return strtolower( (string) ( $this->settings()['default_language'] ?? '' ) );
	}

	/**
	 * URL mode.
	 *
	 * @return array{mode: string, notes: string[]}
	 */
	public function url_mode(): array {
		$type  = (int) ( $this->settings()['language_negotiation_type'] ?? 1 );
		$notes = array();
		if ( 2 === $type ) {
			$notes[] = __( 'WPML used a separate domain for each language. Tonguana uses /fr/ folders; domains per language are a Tonguana Pro feature. Set up redirects from the old domains.', 'tonguana' );
		}
		if ( ! empty( $this->settings()['urls']['directory_for_default_language'] ) ) {
			$notes[] = __( 'WPML put the default language in the URL too (/en/). Tonguana serves the default language without a prefix; /en/ addresses still open the same pages.', 'tonguana' );
		}
		return array(
			'mode'  => 3 === $type ? 'query' : 'directory',
			'notes' => $notes,
		);
	}

	/**
	 * Number of translation groups of a kind.
	 *
	 * @param string $kind 'post' or 'term'.
	 */
	public function count_units( string $kind ): int {
		global $wpdb;
		if ( ! $this->has_data() ) {
			return 0;
		}
		$table = $wpdb->prefix . 'icl_translations';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT trid) FROM {$table} WHERE " . self::kind_condition( $kind ) );
	}

	/**
	 * A batch of groups.
	 *
	 * @param string $kind   'post' or 'term'.
	 * @param int    $offset Offset.
	 * @param int    $limit  Limit.
	 * @return array<int, array<string, int>>
	 */
	public function units( string $kind, int $offset, int $limit ): array {
		global $wpdb;
		if ( ! $this->has_data() ) {
			return array();
		}
		$table = $wpdb->prefix . 'icl_translations';
		$where = self::kind_condition( $kind );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
		$trids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT trid FROM {$table} WHERE {$where} ORDER BY trid LIMIT %d OFFSET %d", $limit, $offset ) );
		if ( ! $trids ) {
			return array();
		}
		$in = implode( ',', array_map( 'intval', $trids ) );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		$rows = (array) $wpdb->get_results( "SELECT trid, element_id, language_code FROM {$table} WHERE {$where} AND trid IN ({$in}) AND element_id IS NOT NULL ORDER BY trid, translation_id", ARRAY_A );

		$term_ids = 'term' === $kind ? $this->term_ids( array_map( 'intval', wp_list_pluck( $rows, 'element_id' ) ) ) : array();
		$groups   = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['element_id'];
			if ( 'term' === $kind ) {
				$id = isset( $term_ids[ $id ] ) ? $term_ids[ $id ] : 0;
			}
			if ( $id > 0 ) {
				$groups[ (int) $row['trid'] ][ strtolower( (string) $row['language_code'] ) ] = $id;
			}
		}
		return array_values( $groups );
	}

	/**
	 * Site title and tagline translations.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function site_strings(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'icl_strings' ) || ! $this->table_exists( 'icl_string_translations' ) ) {
			return array();
		}
		$strings      = $wpdb->prefix . 'icl_strings';
		$translations = $wpdb->prefix . 'icl_string_translations';
		// Found by their text, as WPML to Polylang does, and by WPML's names for them.
		$originals = array(
			'blogname'        => (string) get_option( 'blogname' ),
			'blogdescription' => (string) get_option( 'blogdescription' ),
		);
		$names     = array(
			'Blog Title'      => 'blogname',
			'blogname'        => 'blogname',
			'Tagline'         => 'blogdescription',
			'blogdescription' => 'blogdescription',
		);
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's tables.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.name, s.value AS original, st.language, st.value FROM {$strings} s INNER JOIN {$translations} st ON st.string_id = s.id WHERE st.value <> '' AND ( s.name IN ('Blog Title', 'Tagline', 'blogname', 'blogdescription') OR s.value IN (%s, %s) )", $originals['blogname'], $originals['blogdescription'] ), ARRAY_A );
		$found = array();
		foreach ( $rows as $row ) {
			$key = '';
			foreach ( $originals as $option => $text ) {
				if ( '' !== $text && (string) $row['original'] === $text ) {
					$key = $option;
				}
			}
			if ( '' === $key && isset( $names[ $row['name'] ] ) ) {
				$key = $names[ $row['name'] ];
			}
			if ( '' !== $key ) {
				$found[ strtolower( (string) $row['language'] ) ][ $key ] = (string) $row['value'];
			}
		}
		return $found;
	}

	/**
	 * Menus per language: the theme's locations hold the default language's
	 * menus; their translations come from WPML's links between menus.
	 *
	 * @return array<string, array<string, int>>
	 */
	public function menu_locations(): array {
		global $wpdb;
		$locations = get_nav_menu_locations();
		$default   = $this->default_language();
		if ( ! $locations || '' === $default || ! $this->has_data() ) {
			return array();
		}
		$table   = $wpdb->prefix . 'icl_translations';
		$by_lang = array();
		foreach ( $locations as $location => $menu_id ) {
			$menu = get_term( (int) $menu_id, 'nav_menu' );
			if ( ! $menu instanceof \WP_Term ) {
				continue;
			}
			$by_lang[ $default ][ (string) $location ] = (int) $menu->term_id;
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
			$trid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT trid FROM {$table} WHERE element_type = 'tax_nav_menu' AND element_id = %d", $menu->term_taxonomy_id ) );
			if ( ! $trid ) {
				continue;
			}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
			$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT element_id, language_code FROM {$table} WHERE element_type = 'tax_nav_menu' AND trid = %d", $trid ), ARRAY_A );
			$term_ids = $this->term_ids( array_map( 'intval', wp_list_pluck( $rows, 'element_id' ) ) );
			foreach ( $rows as $row ) {
				$lang = strtolower( (string) $row['language_code'] );
				if ( $lang !== $default && isset( $term_ids[ (int) $row['element_id'] ] ) ) {
					$by_lang[ $lang ][ (string) $location ] = $term_ids[ (int) $row['element_id'] ];
				}
			}
		}//end foreach
		return $by_lang;
	}

	/**
	 * SQL condition for a kind of element (menus are handled separately).
	 *
	 * @param string $kind Kind.
	 */
	private static function kind_condition( string $kind ): string {
		// Menu items and media: WPML records them, Tonguana does not translate them.
		return 'term' === $kind ? "element_type LIKE 'tax\\_%' AND element_type <> 'tax_nav_menu'" : "element_type LIKE 'post\\_%' AND element_type NOT IN ('post_nav_menu_item', 'post_attachment')";
	}

	/**
	 * Term ids by term_taxonomy_id.
	 *
	 * @param int[] $tt_ids Term taxonomy ids.
	 * @return array<int, int>
	 */
	private function term_ids( array $tt_ids ): array {
		global $wpdb;
		$tt_ids = array_filter( array_unique( $tt_ids ) );
		if ( ! $tt_ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		$rows = (array) $wpdb->get_results( "SELECT term_taxonomy_id, term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN (" . implode( ',', array_map( 'intval', $tt_ids ) ) . ')', ARRAY_A );
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row['term_taxonomy_id'] ] = (int) $row['term_id'];
		}
		return $map;
	}

	/**
	 * Each language's name in itself.
	 *
	 * @return array<string, string>
	 */
	private function native_names(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'icl_languages_translations' ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'icl_languages_translations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT language_code, name FROM %i WHERE language_code = display_language_code', $table ), ARRAY_A );
		$names = array();
		foreach ( $rows as $row ) {
			$names[ strtolower( (string) $row['language_code'] ) ] = (string) $row['name'];
		}
		return $names;
	}

	/**
	 * Locales set in WPML's locale map.
	 *
	 * @return array<string, string>
	 */
	private function locale_map(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'icl_locale_map' ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'icl_locale_map';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off import from WPML's table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, locale FROM %i', $table ), ARRAY_A );
		$map  = array();
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row['locale'] ) {
				$map[ strtolower( (string) $row['code'] ) ] = (string) $row['locale'];
			}
		}
		return $map;
	}

	/**
	 * WPML's settings.
	 */
	private function settings(): array {
		$settings = get_option( 'icl_sitepress_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether a table with the site prefix exists.
	 *
	 * @param string $name Table name without prefix.
	 */
	private function table_exists( string $name ): bool {
		global $wpdb;
		$table = $wpdb->prefix . $name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence check.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
