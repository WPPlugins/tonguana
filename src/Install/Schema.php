<?php
/**
 * Database schema.
 *
 * @package Tonguana
 */

namespace Tonguana\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Defines the plugin's custom tables. See docs/adr/0001-translation-storage.md.
 */
final class Schema {

	/**
	 * Bump whenever get_sql() changes. Installer::maybe_upgrade() applies the change.
	 */
	const VERSION = 1;

	/**
	 * Option that stores the installed schema version.
	 */
	const VERSION_OPTION = 'tonguana_db_version';

	/**
	 * Full name of the translations table for the current site.
	 */
	public static function translations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tonguana_translations';
	}

	/**
	 * CREATE TABLE statements in the format dbDelta() expects.
	 *
	 * Keys:
	 * - object:     one language per object (an object belongs to at most one group).
	 * - group_lang: at most one object per language in a translation group.
	 *   group_id is NULL only for an instant while a new row is inserted
	 *   (NULLs never collide in a unique key); see TranslationRepository::insert().
	 * - lang:       language-filtered listings, joined to wp_posts / wp_terms on object_id.
	 *
	 * @return string[]
	 */
	public static function get_sql(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$table   = self::translations_table();

		return array(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  lang varchar(20) NOT NULL,
  group_id bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY object (object_type,object_id),
  UNIQUE KEY group_lang (object_type,group_id,lang),
  KEY lang (object_type,lang,object_id)
) {$collate};",
		);
	}

	/**
	 * Names of every table the plugin creates.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array( self::translations_table() );
	}
}
