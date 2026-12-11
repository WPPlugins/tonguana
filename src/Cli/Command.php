<?php
/**
 * The "wp tonguana" commands.
 *
 * @package Tonguana
 */

namespace Tonguana\Cli;

use Tonguana\Install\Schema;
use Tonguana\Plugin;
use Tonguana\Translation\TranslationRepository;
use Tonguana\Translation\Translator;

defined( 'ABSPATH' ) || exit;

/**
 * Manages content languages and translations from the command line.
 *
 * ## EXAMPLES
 *
 *     wp tonguana language add fr_FR
 *     wp tonguana assign-default
 *     wp tonguana set 42 fr
 *     wp tonguana link 12 42
 *     wp tonguana missing fr --post_type=page
 *     wp tonguana translate 12 --to=fr
 *     wp tonguana import polylang
 */
final class Command {

	/**
	 * Registers the commands.
	 */
	public static function register(): void {
		\WP_CLI::add_command( 'tonguana', self::class );
		\WP_CLI::add_command( 'tonguana language', LanguageCommand::class );
	}

	/**
	 * Shows an item's language and its translations.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Post or term id.
	 *
	 * [--type=<type>]
	 * : post or term.
	 * ---
	 * default: post
	 * options:
	 *   - post
	 *   - term
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function get( $args, $assoc_args ): void {
		$type  = self::type( $assoc_args );
		$id    = (int) $args[0];
		$repo  = Plugin::instance()->translations();
		$group = $repo->get_translations( $type, $id );
		if ( ! $group ) {
			$lang  = $repo->get_language( $type, $id );
			$group = array( null !== $lang ? $lang : '' => $id );
		}
		$rows = array();
		foreach ( $group as $lang => $member ) {
			$rows[] = array(
				'lang'   => '' !== (string) $lang ? $lang : __( '(none: default)', 'tonguana' ),
				'id'     => $member,
				'title'  => self::title( $type, (int) $member ),
				'status' => TranslationRepository::TYPE_POST === $type ? (string) get_post_status( (int) $member ) : '',
			);
		}
		Output::items( $assoc_args, $rows, array( 'lang', 'id', 'title', 'status' ) );
	}

	/**
	 * Sets an item's language.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Post or term id.
	 *
	 * <lang>
	 * : Language code.
	 *
	 * [--type=<type>]
	 * : post or term.
	 * ---
	 * default: post
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function set( $args, $assoc_args ): void {
		$result = Plugin::instance()->translations()->set_language( self::type( $assoc_args ), (int) $args[0], (string) $args[1] );
		self::done( $result, __( 'Language set.', 'tonguana' ) );
	}

	/**
	 * Links an item to another as its translation.
	 *
	 * Both need a language.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Id of an item already in the translation group (or starting it).
	 *
	 * <translation>
	 * : Id of the translation to add to the group.
	 *
	 * [--type=<type>]
	 * : post or term.
	 * ---
	 * default: post
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function link( $args, $assoc_args ): void {
		$result = Plugin::instance()->translations()->link( self::type( $assoc_args ), (int) $args[0], (int) $args[1] );
		self::done( $result, __( 'Linked.', 'tonguana' ) );
	}

	/**
	 * Takes an item out of its translation group. It keeps its language.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Post or term id.
	 *
	 * [--type=<type>]
	 * : post or term.
	 * ---
	 * default: post
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function unlink( $args, $assoc_args ): void {
		$result = Plugin::instance()->translations()->unlink( self::type( $assoc_args ), (int) $args[0] );
		self::done( $result, __( 'Unlinked.', 'tonguana' ) );
	}

	/**
	 * Gives content that has no language the default language.
	 *
	 * Content without a language already counts as the default language, so
	 * this is optional; it makes the data explicit before changing the
	 * default language or importing translations.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<type>]
	 * : Only this translated post type.
	 *
	 * [--dry-run]
	 * : Count only.
	 *
	 * @subcommand assign-default
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function assign_default( $args, $assoc_args ): void {
		global $wpdb;
		$plugin  = Plugin::instance();
		$default = $plugin->languages()->default_language();
		if ( ! $default ) {
			Output::error( __( 'Add a language first.', 'tonguana' ) );
			return;
		}
		$types = $plugin->settings()->post_types();
		if ( isset( $assoc_args['post_type'] ) ) {
			$types = array_intersect( $types, array( (string) $assoc_args['post_type'] ) );
		}
		if ( ! $types ) {
			Output::error( __( 'That post type is not translated.', 'tonguana' ) );
			return;
		}
		$table = Schema::translations_table();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one-off maintenance query on the plugin's table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$table} t ON t.object_type = 'post' AND t.object_id = p.ID WHERE t.id IS NULL AND p.post_status NOT IN ('auto-draft', 'trash', 'inherit') AND p.post_type IN ({$in})", $types ) );
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			/* translators: %d: number of items. */
			Output::log( sprintf( _n( '%d item has no language.', '%d items have no language.', count( $ids ), 'tonguana' ), count( $ids ) ) );
			return;
		}
		$done = 0;
		foreach ( $ids as $id ) {
			if ( true === $plugin->translations()->set_language( TranslationRepository::TYPE_POST, (int) $id, $default->code() ) ) {
				++$done;
			}
		}
		/* translators: 1: number of items, 2: language code. */
		Output::success( sprintf( _n( '%1$d item set to %2$s.', '%1$d items set to %2$s.', $done, 'tonguana' ), $done, $default->code() ) );
	}

	/**
	 * Lists default-language content with no translation in a language.
	 *
	 * ## OPTIONS
	 *
	 * <lang>
	 * : Language code.
	 *
	 * [--post_type=<type>]
	 * : Post type.
	 * ---
	 * default: any
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function missing( $args, $assoc_args ): void {
		$lang = (string) $args[0];
		if ( ! Plugin::instance()->languages()->exists( $lang ) ) {
			/* translators: %s: language code. */
			Output::error( sprintf( __( 'Unknown language "%s".', 'tonguana' ), $lang ) );
			return;
		}
		$query = new \WP_Query(
			array(
				'post_type'        => isset( $assoc_args['post_type'] ) ? (string) $assoc_args['post_type'] : 'any',
				'post_status'      => 'publish',
				'tonguana_missing' => $lang,
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
			)
		);
		self::post_rows( $assoc_args, $query->posts );
	}

	/**
	 * Lists translations with out-of-date passages.
	 *
	 * A passage is out of date when its source changed after it was translated.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<lang>]
	 * : Only translations in this language.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function outdated( $args, $assoc_args ): void {
		$query = new \WP_Query(
			array(
				'post_type'      => 'any',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'lang'           => isset( $assoc_args['lang'] ) ? (string) $assoc_args['lang'] : 'all',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- maintenance command.
					array(
						'key'     => Translator::META_OUTDATED,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
				),
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$rows  = array();
		foreach ( $query->posts as $post ) {
			$rows[] = array(
				'id'       => $post->ID,
				'lang'     => (string) Plugin::instance()->translations()->get_language( TranslationRepository::TYPE_POST, $post->ID ),
				'title'    => $post->post_title,
				'outdated' => (int) get_post_meta( $post->ID, Translator::META_OUTDATED, true ),
				'source'   => (int) get_post_meta( $post->ID, Translator::META_SOURCE, true ),
			);
		}
		self::rows_or_ids( $assoc_args, $rows, array( 'id', 'lang', 'title', 'outdated', 'source' ) );
	}

	/**
	 * Machine-translates a post's untranslated passages.
	 *
	 * Uses the service chosen in Languages → Machine translation. The
	 * translation is created as a draft if it does not exist.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source post id.
	 *
	 * --to=<lang>
	 * : Target language code.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function translate( $args, $assoc_args ): void {
		$post = get_post( (int) $args[0] );
		if ( ! $post ) {
			Output::error( __( 'No such post.', 'tonguana' ) );
			return;
		}
		$result = Plugin::instance()->translator()->machine_translate( $post, (string) $assoc_args['to'] );
		if ( is_wp_error( $result ) ) {
			Output::error( $result->get_error_message() );
			return;
		}
		/* translators: 1: number of passages, 2: post id. */
		Output::success( sprintf( _n( '%1$d passage translated into post %2$d.', '%1$d passages translated into post %2$d.', (int) $result['filled'], 'tonguana' ), (int) $result['filled'], (int) $result['target'] ) );
	}

	/**
	 * Imports languages and translations from another multilingual plugin.
	 *
	 * Posts, pages and their addresses are not changed: each item gets its
	 * language and is linked to its translations. Running it again gives the
	 * same result.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : polylang or wpml.
	 *
	 * [--dry-run]
	 * : Show what would be imported.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tonguana import polylang --dry-run
	 *     wp tonguana import wpml
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function import( $args, $assoc_args ): void {
		$sources = \Tonguana\Migration\Migrator::sources();
		$id      = (string) $args[0];
		if ( ! isset( $sources[ $id ] ) ) {
			/* translators: %s: list of sources. */
			Output::error( sprintf( __( 'Choose one of: %s.', 'tonguana' ), implode( ', ', array_keys( $sources ) ) ) );
			return;
		}
		$source = $sources[ $id ];
		if ( ! $source->has_data() ) {
			/* translators: %s: plugin name. */
			Output::error( sprintf( __( 'No %s data was found on this site.', 'tonguana' ), $source->label() ) );
			return;
		}
		$migrator = Plugin::instance()->migrator();
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$summary = $migrator->summary( $source );
			Output::items(
				array(),
				array_map(
					static function ( $language ) use ( $summary ) {
						return $language + array( 'default' => $language['code'] === $summary['default'] ? 'yes' : '' );
					},
					$summary['languages']
				),
				array( 'code', 'locale', 'name', 'native_name', 'rtl', 'default' )
			);
			/* translators: 1: posts, 2: terms, 3: strings, 4: menus, 5: URL mode. */
			Output::log( sprintf( __( 'Posts (groups and single items): %1$d. Terms: %2$d. Site title and tagline translations: %3$d. Menus: %4$d. URLs: %5$s.', 'tonguana' ), $summary['posts'], $summary['terms'], $summary['strings'], $summary['menus'], $summary['url_mode']['mode'] ) );
			foreach ( $summary['url_mode']['notes'] as $note ) {
				Output::log( $note );
			}
			return;
		}
		$state = $migrator->run(
			$source,
			static function ( $state ) {
				if ( in_array( $state['step'], array( 'post', 'term' ), true ) && $state['offset'] > 0 ) {
					Output::log( sprintf( '%s: %d / %d', $state['step'], min( $state['offset'], $state['total'][ $state['step'] ] ), $state['total'][ $state['step'] ] ) );
				}
			}
		);
		foreach ( $state['notes'] as $note ) {
			Output::log( $note );
		}
		foreach ( $state['skipped'] as $reason => $count ) {
			Output::log( sprintf( '%s: %d', $reason, $count ) );
		}
		$i = $state['imported'];
		/* translators: 1: languages, 2: posts, 3: post groups, 4: terms, 5: term groups, 6: strings, 7: menus. */
		Output::success( sprintf( __( 'Imported %1$d new languages, %2$d posts in %3$d groups, %4$d terms in %5$d groups, %6$d site title and tagline translations and %7$d menus.', 'tonguana' ), $i['languages'], $i['posts'], $i['post_groups'], $i['terms'], $i['term_groups'], $i['strings'], $i['menus'] ) );
	}

	/**
	 * The --type option.
	 *
	 * @param array $assoc_args Options.
	 */
	private static function type( array $assoc_args ): string {
		return isset( $assoc_args['type'] ) && TranslationRepository::TYPE_TERM === $assoc_args['type'] ? TranslationRepository::TYPE_TERM : TranslationRepository::TYPE_POST;
	}

	/**
	 * Title of a post or name of a term.
	 *
	 * @param string $type Type.
	 * @param int    $id   Id.
	 */
	private static function title( string $type, int $id ): string {
		if ( TranslationRepository::TYPE_TERM === $type ) {
			$term = get_term( $id );
			return $term instanceof \WP_Term ? $term->name : '';
		}
		return (string) get_the_title( $id );
	}

	/**
	 * Reports a repository result.
	 *
	 * @param true|\WP_Error $result  Result.
	 * @param string         $message Success message.
	 */
	private static function done( $result, string $message ): void {
		if ( is_wp_error( $result ) ) {
			Output::error( $result->get_error_message() );
			return;
		}
		Output::success( $message );
	}

	/**
	 * Prints posts.
	 *
	 * @param array      $assoc_args Options.
	 * @param \WP_Post[] $posts      Posts.
	 */
	private static function post_rows( array $assoc_args, array $posts ): void {
		$rows = array();
		foreach ( $posts as $post ) {
			$rows[] = array(
				'id'        => $post->ID,
				'post_type' => $post->post_type,
				'title'     => $post->post_title,
			);
		}
		self::rows_or_ids( $assoc_args, $rows, array( 'id', 'post_type', 'title' ) );
	}

	/**
	 * Prints rows, or only their ids for --format=ids.
	 *
	 * @param array    $assoc_args Options.
	 * @param array    $rows       Rows with an 'id'.
	 * @param string[] $fields     Columns.
	 */
	private static function rows_or_ids( array $assoc_args, array $rows, array $fields ): void {
		if ( isset( $assoc_args['format'] ) && 'ids' === $assoc_args['format'] ) {
			Output::log( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );
			return;
		}
		Output::items( $assoc_args, $rows, $fields );
	}
}
