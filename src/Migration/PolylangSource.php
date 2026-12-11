<?php
/**
 * Polylang data.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Polylang's data (checked against Polylang 3.9).
 *
 * - Languages are terms of the "language" taxonomy: slug = code, name = the
 *   name shown, term_group = order, description = serialized locale, rtl.
 * - A post's language is its "language" term; a term's is a "pll_<code>"
 *   term of "term_language".
 * - Groups are "post_translations" / "term_translations" terms whose
 *   description is a serialized array of language code => id.
 * - Translated strings are kept in term meta "_pll_strings_translations" of
 *   each language term: a list of [original, translation].
 * - Settings are in the "polylang" option.
 */
final class PolylangSource implements Source {

	/**
	 * Id.
	 */
	public function id(): string {
		return 'polylang';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return 'Polylang';
	}

	/**
	 * Whether Polylang languages exist.
	 */
	public function has_data(): bool {
		return (bool) $this->language_rows();
	}

	/**
	 * Languages.
	 *
	 * @return array<int, array{code: string, locale: string, name: string, native_name: string, rtl: bool}>
	 */
	public function languages(): array {
		$languages = array();
		foreach ( $this->language_rows() as $row ) {
			$details     = self::unserialize( (string) $row['description'] );
			$details     = is_array( $details ) ? $details : array();
			$languages[] = array(
				'code'        => strtolower( (string) $row['slug'] ),
				'locale'      => (string) ( $details['locale'] ?? '' ),
				'name'        => '',
				'native_name' => (string) $row['name'],
				'rtl'         => ! empty( $details['rtl'] ),
			);
		}
		return $languages;
	}

	/**
	 * Default language.
	 */
	public function default_language(): string {
		$options = $this->options();
		return isset( $options['default_lang'] ) ? strtolower( (string) $options['default_lang'] ) : '';
	}

	/**
	 * URL mode: Polylang's force_lang 0 (from the content, ?lang=), 1
	 * (directory), 2 (subdomains), 3 (domains).
	 *
	 * @return array{mode: string, notes: string[]}
	 */
	public function url_mode(): array {
		$options = $this->options();
		$force   = isset( $options['force_lang'] ) ? (int) $options['force_lang'] : 1;
		$notes   = array();
		if ( in_array( $force, array( 2, 3 ), true ) ) {
			$notes[] = __( 'Polylang used a separate domain or subdomain for each language. Tonguana uses /fr/ folders; domains per language are a Tonguana Pro feature. Set up redirects from the old domains.', 'tonguana' );
		}
		if ( isset( $options['hide_default'] ) && ! $options['hide_default'] ) {
			$notes[] = __( 'Polylang put the default language in the URL too (/en/). Tonguana serves the default language without a prefix; /en/ addresses still open the same pages.', 'tonguana' );
		}
		return array(
			'mode'  => 0 === $force ? 'query' : 'directory',
			'notes' => $notes,
		);
	}

	/**
	 * Units: every group, then every item that is in no group.
	 *
	 * @param string $kind 'post' or 'term'.
	 */
	public function count_units( string $kind ): int {
		global $wpdb;
		$tax = self::taxonomies( $kind );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off import.
		$groups = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $tax['groups'] ) );
		return $groups + $this->count_singles( $kind );
	}

	/**
	 * A batch of units.
	 *
	 * @param string $kind   'post' or 'term'.
	 * @param int    $offset Offset.
	 * @param int    $limit  Limit.
	 * @return array<int, array<string, int>>
	 */
	public function units( string $kind, int $offset, int $limit ): array {
		global $wpdb;
		$tax = self::taxonomies( $kind );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off import.
		$groups = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $tax['groups'] ) );
		$units  = array();
		if ( $offset < $groups ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off import.
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT description FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s ORDER BY term_taxonomy_id LIMIT %d OFFSET %d", $tax['groups'], $limit, $offset ) );
			foreach ( $rows as $description ) {
				$group = self::group( (string) $description );
				if ( $group ) {
					$units[] = $group;
				}
			}
			$limit -= count( $rows );
			$offset = $groups;
		}
		if ( $limit > 0 ) {
			foreach ( $this->singles( $kind, $offset - $groups, $limit ) as $id => $lang ) {
				$units[] = array( $lang => $id );
			}
		}
		return $units;
	}

	/**
	 * Site title and tagline translations.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function site_strings(): array {
		$originals = array(
			'blogname'        => (string) get_option( 'blogname' ),
			'blogdescription' => (string) get_option( 'blogdescription' ),
		);
		$found     = array();
		foreach ( $this->language_rows() as $row ) {
			$pairs = get_term_meta( (int) $row['term_id'], '_pll_strings_translations', true );
			if ( ! is_array( $pairs ) ) {
				continue;
			}
			foreach ( $pairs as $pair ) {
				if ( ! is_array( $pair ) || ! isset( $pair[0], $pair[1] ) || '' === (string) $pair[1] ) {
					continue;
				}
				foreach ( $originals as $name => $original ) {
					if ( '' !== $original && (string) $pair[0] === $original ) {
						$found[ strtolower( (string) $row['slug'] ) ][ $name ] = (string) $pair[1];
					}
				}
			}
		}
		return $found;
	}

	/**
	 * Menus per language for the active theme.
	 *
	 * @return array<string, array<string, int>>
	 */
	public function menu_locations(): array {
		$options = $this->options();
		$theme   = get_stylesheet();
		$menus   = isset( $options['nav_menus'][ $theme ] ) && is_array( $options['nav_menus'][ $theme ] ) ? $options['nav_menus'][ $theme ] : array();
		$by_lang = array();
		foreach ( $menus as $location => $languages ) {
			foreach ( (array) $languages as $lang => $menu_id ) {
				if ( (int) $menu_id > 0 ) {
					$by_lang[ strtolower( (string) $lang ) ][ (string) $location ] = (int) $menu_id;
				}
			}
		}
		return $by_lang;
	}

	/**
	 * A group from a translations term description. Pure.
	 *
	 * @param string $description Serialized array of code => id.
	 * @return array<string, int>
	 */
	public static function group( string $description ): array {
		$data = self::unserialize( $description );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$group = array();
		foreach ( $data as $lang => $id ) {
			if ( is_string( $lang ) && is_numeric( $id ) && (int) $id > 0 ) {
				$group[ strtolower( $lang ) ] = (int) $id;
			}
		}
		return $group;
	}

	/**
	 * Polylang's language terms.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function language_rows(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off import; the taxonomy may not be registered.
		return (array) $wpdb->get_results( "SELECT t.term_id, t.slug, t.name, tt.description FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'language' ORDER BY t.term_group, t.term_id", ARRAY_A );
	}

	/**
	 * Items with a language and no group: id => language code.
	 *
	 * @param string $kind   Kind.
	 * @param int    $offset Offset among singles.
	 * @param int    $limit  Limit.
	 * @return array<int, string>
	 */
	private function singles( string $kind, int $offset, int $limit ): array {
		global $wpdb;
		$tax = self::taxonomies( $kind );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off import.
		$rows   = $wpdb->get_results( $wpdb->prepare( $this->singles_sql( 'tr.object_id, t.slug' ) . ' ORDER BY tr.object_id LIMIT %d OFFSET %d', $tax['language'], $tax['groups'], $limit, $offset ), ARRAY_A );
		$result = array();
		foreach ( (array) $rows as $row ) {
			$code = strtolower( (string) $row['slug'] );
			if ( 'term' === $kind ) {
				$code = 0 === strpos( $code, 'pll_' ) ? substr( $code, 4 ) : $code;
			}
			$result[ (int) $row['object_id'] ] = $code;
		}
		return $result;
	}

	/**
	 * Number of single items.
	 *
	 * @param string $kind Kind.
	 */
	private function count_singles( string $kind ): int {
		global $wpdb;
		$tax = self::taxonomies( $kind );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off import.
		return (int) $wpdb->get_var( $wpdb->prepare( $this->singles_sql( 'COUNT(*)' ), $tax['language'], $tax['groups'] ) );
	}

	/**
	 * SQL selecting items that have a language and are in no group.
	 *
	 * @param string $select Columns.
	 */
	private function singles_sql( string $select ): string {
		global $wpdb;
		return "SELECT {$select} FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
			INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			WHERE NOT EXISTS (
				SELECT 1 FROM {$wpdb->term_relationships} gr
				INNER JOIN {$wpdb->term_taxonomy} gt ON gt.term_taxonomy_id = gr.term_taxonomy_id AND gt.taxonomy = %s
				WHERE gr.object_id = tr.object_id
			)";
	}

	/**
	 * Taxonomies holding languages and groups for a kind.
	 *
	 * @param string $kind Kind.
	 * @return array{language: string, groups: string}
	 */
	private static function taxonomies( string $kind ): array {
		return 'term' === $kind
			? array(
				'language' => 'term_language',
				'groups'   => 'term_translations',
			)
			: array(
				'language' => 'language',
				'groups'   => 'post_translations',
			);
	}

	/**
	 * Polylang's settings.
	 */
	private function options(): array {
		$options = get_option( 'polylang', array() );
		return is_array( $options ) ? $options : array();
	}

	/**
	 * Polylang keeps its data serialized in term descriptions. Read it
	 * without creating objects, so a crafted description cannot run code.
	 *
	 * @param string $value Stored value.
	 * @return mixed Arrays and scalars; anything else as an empty array.
	 */
	private static function unserialize( string $value ) {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- objects are refused.
		$data = unserialize( trim( $value ), array( 'allowed_classes' => false ) );
		return is_array( $data ) || is_scalar( $data ) ? $data : array();
	}
}
