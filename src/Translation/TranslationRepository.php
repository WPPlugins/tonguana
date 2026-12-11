<?php
/**
 * Language assignments and translation groups.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

use Tonguana\Install\Schema;
use Tonguana\Language\LanguageRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the tonguana_translations table.
 *
 * Model (see docs/adr/0001-translation-storage.md):
 * - Every translated object (post of any type, or term) is a normal WordPress
 *   object with one row here giving its language and its translation group.
 * - All translations of the same content share a group_id.
 *
 * Invariant: a group's group_id is always the row id of one of its live
 * members. A new row's id therefore never equals an existing group id, even
 * if the database reuses auto-increment values after a restart. When the
 * member whose id names the group leaves it, the remaining members are
 * re-keyed to another member's id.
 *
 * Reads are cached in the object cache and loaded in batches: ids passed to
 * queue() are fetched together the first time any of them is looked up, in
 * at most two queries (rows, then groups) however many objects are queued.
 */
final class TranslationRepository {

	const CACHE_GROUP = 'tonguana_translations';

	const TYPE_POST = 'post';
	const TYPE_TERM = 'term';

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Language registry.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Object ids waiting to be loaded, by type: array<string, array<int, true>>.
	 *
	 * @var array
	 */
	private $pending_objects = array();

	/**
	 * Group ids waiting to be loaded, by type: array<string, array<int, true>>.
	 *
	 * @var array
	 */
	private $pending_groups = array();

	/**
	 * Objects and groups changed during this request, by type, announced
	 * once at the end of the request (see announce_changes()).
	 *
	 * @var array<string, array{ids: array<int, true>, groups: array<int, true>}>
	 */
	private $changed = array();

	/**
	 * Constructor.
	 *
	 * @param \wpdb            $db        Database handle.
	 * @param LanguageRegistry $languages Language registry.
	 */
	public function __construct( \wpdb $db, LanguageRegistry $languages ) {
		$this->db        = $db;
		$this->languages = $languages;
	}

	/**
	 * Object types that can be translated.
	 *
	 * @return string[]
	 */
	public static function object_types(): array {
		return array( self::TYPE_POST, self::TYPE_TERM );
	}

	// ---------------------------------------------------------------------
	// Reads.
	// ---------------------------------------------------------------------

	/**
	 * Language code of an object, or null when it has none.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	public function get_language( string $type, int $id ): ?string {
		$row = $this->get_row( $type, $id );
		return $row ? $row['lang'] : null;
	}

	/**
	 * All translations of an object, including the object itself.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @return array<string, int> Language code => object id. Empty when the object has no language.
	 */
	public function get_translations( string $type, int $id ): array {
		$row = $this->get_row( $type, $id );
		if ( ! $row ) {
			return array();
		}
		return $this->get_group( $type, $row['group'] );
	}

	/**
	 * The translation of an object into a language, or null when there is none.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @param string $lang Language code.
	 */
	public function get_translation( string $type, int $id, string $lang ): ?int {
		$translations = $this->get_translations( $type, $id );
		return isset( $translations[ $lang ] ) ? $translations[ $lang ] : null;
	}

	/**
	 * Registers ids to load together on the next cache miss. Costs nothing
	 * until something is looked up.
	 *
	 * @param string $type Object type.
	 * @param int[]  $ids  Object ids.
	 */
	public function queue( string $type, array $ids ): void {
		if ( ! $this->is_valid_type( $type ) ) {
			return;
		}
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$this->pending_objects[ $this->pending_key( $type ) ][ $id ] = true;
			}
		}
	}

	/**
	 * Loads rows and groups for many objects now (at most two queries).
	 *
	 * @param string $type Object type.
	 * @param int[]  $ids  Object ids.
	 */
	public function prime( string $type, array $ids ): void {
		$this->queue( $type, $ids );
		$this->load_pending_objects( $type );
		$this->load_pending_groups( $type );
	}

	// ---------------------------------------------------------------------
	// Writes.
	// ---------------------------------------------------------------------

	/**
	 * Sets an object's language. An object without a language gets a new,
	 * single-member group.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @param string $lang Language code.
	 * @return true|\WP_Error
	 */
	public function set_language( string $type, int $id, string $lang ) {
		$error = $this->validate( $type, $id, $lang );
		if ( $error ) {
			return $error;
		}

		$row = $this->get_row( $type, $id );
		if ( $row && $row['lang'] === $lang ) {
			return true;
		}

		if ( ! $row ) {
			return $this->insert( $type, $id, $lang );
		}

		$group = $this->get_group( $type, $row['group'] );
		if ( isset( $group[ $lang ] ) ) {
			return new \WP_Error(
				'tonguana_language_taken',
				__( 'Another translation of this content already uses that language.', 'tonguana' ),
				array( 'object_id' => $group[ $lang ] )
			);
		}

		$updated = $this->db->update( $this->table(), array( 'lang' => $lang ), array( 'id' => $row['id'] ), array( '%s' ), array( '%d' ) );
		if ( false === $updated ) {
			return $this->db_error();
		}
		$this->forget_object( $type, $id );
		$this->forget_group( $type, $row['group'] );
		return true;
	}

	/**
	 * Makes $target_id a translation of $source_id. Both must already have
	 * different languages. The target leaves any group it was in.
	 *
	 * @param string $type      Object type.
	 * @param int    $source_id Object whose group to join.
	 * @param int    $target_id Object joining the group.
	 * @return true|\WP_Error
	 */
	public function link( string $type, int $source_id, int $target_id ) {
		if ( ! $this->is_valid_type( $type ) ) {
			return $this->invalid_type_error();
		}
		$source = $this->get_row( $type, $source_id );
		$target = $this->get_row( $type, $target_id );
		if ( ! $source || ! $target ) {
			return new \WP_Error( 'tonguana_no_language', __( 'Both items need a language before they can be linked as translations.', 'tonguana' ) );
		}
		if ( $source['group'] === $target['group'] ) {
			return true;
		}
		$group = $this->get_group( $type, $source['group'] );
		if ( isset( $group[ $target['lang'] ] ) ) {
			return new \WP_Error(
				'tonguana_language_taken',
				__( 'This content already has a translation in that language.', 'tonguana' ),
				array( 'object_id' => $group[ $target['lang'] ] )
			);
		}

		$result = $this->detach( $type, $target );
		if ( true === $result ) {
			$updated = $this->db->update( $this->table(), array( 'group_id' => $source['group'] ), array( 'id' => $target['id'] ), array( '%d' ), array( '%d' ) );
			$result  = false === $updated ? $this->db_error() : true;
		}

		$this->forget_object( $type, $target_id );
		$this->forget_group( $type, $source['group'] );
		return $result;
	}

	/**
	 * Sets languages for several objects and links them as one group, e.g.
	 * when importing. Existing links of the listed objects are replaced.
	 *
	 * @param string             $type         Object type.
	 * @param array<string, int> $translations Language code => object id.
	 * @return true|\WP_Error
	 */
	public function save_group( string $type, array $translations ) {
		if ( count( $translations ) !== count( array_unique( array_map( 'intval', $translations ) ) ) ) {
			return new \WP_Error( 'tonguana_duplicate_object', __( 'Each item can only appear once in a translation group.', 'tonguana' ) );
		}
		foreach ( $translations as $lang => $id ) {
			$error = $this->validate( $type, (int) $id, (string) $lang );
			if ( $error ) {
				return $error;
			}
		}
		// Detach everything first so languages can be reassigned without
		// colliding with each object's old group.
		foreach ( $translations as $id ) {
			$result = $this->unlink( $type, (int) $id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		$source_id = null;
		foreach ( $translations as $lang => $id ) {
			$result = $this->set_language( $type, (int) $id, (string) $lang );
			if ( true === $result && null !== $source_id ) {
				$result = $this->link( $type, $source_id, (int) $id );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$source_id = null === $source_id ? (int) $id : $source_id;
		}
		return true;
	}

	/**
	 * Removes an object from its translation group. It keeps its language.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @return true|\WP_Error
	 */
	public function unlink( string $type, int $id ) {
		if ( ! $this->is_valid_type( $type ) ) {
			return $this->invalid_type_error();
		}
		$row = $this->get_row( $type, $id );
		if ( ! $row || ( $row['group'] === $row['id'] && 1 === count( $this->get_group( $type, $row['group'] ) ) ) ) {
			return true;
		}

		$result = $this->detach( $type, $row );
		if ( true === $result ) {
			$updated = $this->db->update( $this->table(), array( 'group_id' => $row['id'] ), array( 'id' => $row['id'] ), array( '%d' ), array( '%d' ) );
			$result  = false === $updated ? $this->db_error() : true;
		}

		$this->forget_object( $type, $id );
		$this->forget_group( $type, $row['id'] );
		return $result;
	}

	/**
	 * Deletes an object's language and group membership. Called when the
	 * object itself is deleted.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @return true|\WP_Error
	 */
	public function delete( string $type, int $id ) {
		if ( ! $this->is_valid_type( $type ) ) {
			return $this->invalid_type_error();
		}
		$row = $this->get_row( $type, $id );
		if ( ! $row ) {
			return true;
		}

		$result = $this->detach( $type, $row );
		if ( true === $result ) {
			$deleted = $this->db->delete( $this->table(), array( 'id' => $row['id'] ), array( '%d' ) );
			$result  = false === $deleted ? $this->db_error() : true;
		}

		$this->forget_object( $type, $id );
		return $result;
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * Cached row for an object: array{ id: int, lang: string, group: int } or null.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	private function get_row( string $type, int $id ): ?array {
		if ( ! $this->is_valid_type( $type ) || $id <= 0 ) {
			return null;
		}
		$cached = wp_cache_get( $this->object_key( $type, $id ), self::CACHE_GROUP );
		if ( false === $cached ) {
			$this->pending_objects[ $this->pending_key( $type ) ][ $id ] = true;
			$this->load_pending_objects( $type );
			$cached = wp_cache_get( $this->object_key( $type, $id ), self::CACHE_GROUP );
		}
		return is_array( $cached ) && $cached ? $cached : null;
	}

	/**
	 * Cached members of a group: language code => object id.
	 *
	 * @param string $type  Object type.
	 * @param int    $group Group id.
	 * @return array<string, int>
	 */
	private function get_group( string $type, int $group ): array {
		$cached = wp_cache_get( $this->group_key( $type, $group ), self::CACHE_GROUP );
		if ( false === $cached ) {
			$this->pending_groups[ $this->pending_key( $type ) ][ $group ] = true;
			$this->load_pending_groups( $type );
			$cached = wp_cache_get( $this->group_key( $type, $group ), self::CACHE_GROUP );
		}
		return is_array( $cached ) ? $cached : array();
	}

	/**
	 * Loads every pending object of a type: one cache round trip and at most
	 * one query. Their groups are queued for loading.
	 *
	 * @param string $type Object type.
	 */
	private function load_pending_objects( string $type ): void {
		$pending = $this->pending_key( $type );
		if ( empty( $this->pending_objects[ $pending ] ) ) {
			return;
		}
		$ids                               = array_keys( $this->pending_objects[ $pending ] );
		$this->pending_objects[ $pending ] = array();

		$keys    = array();
		$missing = array();
		foreach ( $ids as $id ) {
			$keys[ $this->object_key( $type, $id ) ] = $id;
		}
		foreach ( wp_cache_get_multiple( array_keys( $keys ), self::CACHE_GROUP ) as $key => $value ) {
			if ( false === $value ) {
				$missing[] = $keys[ $key ];
			} elseif ( $value ) {
				$this->pending_groups[ $pending ][ $value['group'] ] = true;
			}
		}
		if ( ! $missing ) {
			return;
		}

		$found = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema; ids are cast to int.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id, object_id, lang, group_id FROM {$this->table()} WHERE object_type = %s AND object_id IN (" . implode( ',', array_map( 'intval', $missing ) ) . ')', $type ) );
		foreach ( (array) $rows as $row ) {
			$value = array(
				'id'    => (int) $row->id,
				'lang'  => (string) $row->lang,
				'group' => null === $row->group_id ? (int) $row->id : (int) $row->group_id,
			);

			$found[ $this->object_key( $type, (int) $row->object_id ) ] = $value;
			$this->pending_groups[ $pending ][ $value['group'] ]        = true;
		}
		foreach ( $missing as $id ) {
			$key = $this->object_key( $type, $id );
			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ] = array();
				// Cache "no language" too, so misses are not re-queried.
			}
		}
		wp_cache_set_multiple( $found, self::CACHE_GROUP );
	}

	/**
	 * Loads every pending group of a type: one cache round trip and at most one query.
	 *
	 * @param string $type Object type.
	 */
	private function load_pending_groups( string $type ): void {
		$pending = $this->pending_key( $type );
		if ( empty( $this->pending_groups[ $pending ] ) ) {
			return;
		}
		$groups                           = array_keys( $this->pending_groups[ $pending ] );
		$this->pending_groups[ $pending ] = array();

		$keys    = array();
		$missing = array();
		foreach ( $groups as $group ) {
			$keys[ $this->group_key( $type, $group ) ] = $group;
		}
		foreach ( wp_cache_get_multiple( array_keys( $keys ), self::CACHE_GROUP ) as $key => $value ) {
			if ( false === $value ) {
				$missing[] = $keys[ $key ];
			}
		}
		if ( ! $missing ) {
			return;
		}

		$found = array();
		foreach ( $missing as $group ) {
			$found[ $this->group_key( $type, $group ) ] = array();
		}
		$in = implode( ',', array_map( 'intval', $missing ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema; ids are cast to int.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id, object_id, lang, group_id FROM {$this->table()} WHERE object_type = %s AND ( group_id IN ({$in}) OR ( group_id IS NULL AND id IN ({$in}) ) )", $type ) );
		foreach ( (array) $rows as $row ) {
			$group = null === $row->group_id ? (int) $row->id : (int) $row->group_id;

			$found[ $this->group_key( $type, $group ) ][ (string) $row->lang ] = (int) $row->object_id;

			// The same rows describe each member, so cache them as objects too:
			// looking up a sibling (e.g. for a language switcher) costs nothing.
			$found[ $this->object_key( $type, (int) $row->object_id ) ] = array(
				'id'    => (int) $row->id,
				'lang'  => (string) $row->lang,
				'group' => $group,
			);
		}
		$order = array_flip( $this->languages->codes() );
		foreach ( $found as $key => &$members ) {
			if ( false === strpos( $key, ':g:' ) ) {
				continue;
			}
			uksort(
				$members,
				static function ( $a, $b ) use ( $order ) {
					$a_pos = isset( $order[ $a ] ) ? $order[ $a ] : PHP_INT_MAX;
					$b_pos = isset( $order[ $b ] ) ? $order[ $b ] : PHP_INT_MAX;
					return $a_pos === $b_pos ? strcmp( $a, $b ) : $a_pos <=> $b_pos;
				}
			);
		}
		unset( $members );
		wp_cache_set_multiple( $found, self::CACHE_GROUP );
	}

	/**
	 * Inserts a row for an object that has no language, in a new group.
	 *
	 * The row is inserted with a NULL group (NULLs never collide in the unique
	 * key) and then given its own id as group id.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @param string $lang Language code.
	 * @return true|\WP_Error
	 */
	private function insert( string $type, int $id, string $lang ) {
		$inserted = $this->db->insert(
			$this->table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'lang'        => $lang,
			),
			array( '%s', '%d', '%s' )
		);
		if ( false === $inserted ) {
			return $this->db_error();
		}
		$row_id = (int) $this->db->insert_id;
		if ( false === $this->db->update( $this->table(), array( 'group_id' => $row_id ), array( 'id' => $row_id ), array( '%d' ), array( '%d' ) ) ) {
			return $this->db_error();
		}
		$this->forget_object( $type, $id );
		$this->forget_group( $type, $row_id );
		return true;
	}

	/**
	 * Prepares an object to leave its group. If the group is named after this
	 * object's row and other members remain, the rest are re-keyed to another
	 * member's row id, keeping the class invariant.
	 *
	 * Does not move the row itself. Writes are not wrapped in a transaction:
	 * WordPress may already be inside one (the core test suite is), and a
	 * nested START TRANSACTION would commit it. The unique keys guard
	 * integrity, and a row left with a NULL group by a failed write reads as
	 * its own single-member group.
	 *
	 * @param string $type Object type.
	 * @param array  $row  Row from get_row().
	 * @return true|\WP_Error
	 */
	private function detach( string $type, array $row ) {
		$this->forget_group( $type, $row['group'] );
		if ( $row['group'] !== $row['id'] ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
		$others = $this->db->get_results( $this->db->prepare( "SELECT id, object_id FROM {$this->table()} WHERE object_type = %s AND group_id = %d AND id <> %d ORDER BY id", $type, $row['group'], $row['id'] ) );
		if ( ! $others ) {
			return true;
		}
		$new_group = (int) $others[0]->id;
		$updated   = $this->db->update( $this->table(), array( 'group_id' => $new_group ), array( 'group_id' => $row['group'] ), array( '%d' ), array( '%d' ) );
		if ( false === $updated ) {
			return $this->db_error();
		}
		// Move the leaving row back out of the re-keyed group; the caller sets its final group.
		$this->db->update( $this->table(), array( 'group_id' => null ), array( 'id' => $row['id'] ), null, array( '%d' ) );
		foreach ( $others as $other ) {
			$this->forget_object( $type, (int) $other->object_id );
		}
		$this->forget_group( $type, $new_group );
		return true;
	}

	/**
	 * Validates a write.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @param string $lang Language code.
	 */
	private function validate( string $type, int $id, string $lang ): ?\WP_Error {
		if ( ! $this->is_valid_type( $type ) ) {
			return $this->invalid_type_error();
		}
		if ( $id <= 0 ) {
			return new \WP_Error( 'tonguana_invalid_object', __( 'Invalid object id.', 'tonguana' ) );
		}
		if ( ! $this->languages->exists( $lang ) ) {
			return new \WP_Error( 'tonguana_unknown_language', __( 'That language does not exist.', 'tonguana' ) );
		}
		return null;
	}

	/**
	 * Whether a type is supported.
	 *
	 * @param string $type Object type.
	 */
	private function is_valid_type( string $type ): bool {
		return in_array( $type, self::object_types(), true );
	}

	/**
	 * Error for unsupported types.
	 */
	private function invalid_type_error(): \WP_Error {
		return new \WP_Error( 'tonguana_invalid_type', __( 'Unsupported object type.', 'tonguana' ) );
	}

	/**
	 * Error for failed queries.
	 */
	private function db_error(): \WP_Error {
		return new \WP_Error( 'tonguana_db_error', __( 'The translation could not be saved.', 'tonguana' ), array( 'db_error' => $this->db->last_error ) );
	}

	/**
	 * Drops an object's cached row.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	private function forget_object( string $type, int $id ): void {
		wp_cache_delete( $this->object_key( $type, $id ), self::CACHE_GROUP );
		$this->record_change( $type, array( $id ), 0 );
	}

	/**
	 * Drops a group's cached members.
	 *
	 * @param string $type  Object type.
	 * @param int    $group Group id.
	 */
	private function forget_group( string $type, int $group ): void {
		// Members before the change also need to know: an unlinked page loses its alternates.
		$before = wp_cache_get( $this->group_key( $type, $group ), self::CACHE_GROUP );
		wp_cache_delete( $this->group_key( $type, $group ), self::CACHE_GROUP );
		$this->record_change( $type, is_array( $before ) ? array_map( 'intval', array_values( $before ) ) : array(), $group );
	}

	/**
	 * Remembers what changed, and announces it once, when the request ends.
	 *
	 * @param string $type  Object type.
	 * @param int[]  $ids   Object ids.
	 * @param int    $group Group id, or 0.
	 */
	private function record_change( string $type, array $ids, int $group ): void {
		if ( ! $this->changed ) {
			add_action( 'shutdown', array( $this, 'announce_changes' ), 0 );
		}
		if ( ! isset( $this->changed[ $type ] ) ) {
			$this->changed[ $type ] = array(
				'ids'    => array(),
				'groups' => array(),
			);
		}
		foreach ( $ids as $id ) {
			if ( $id > 0 ) {
				$this->changed[ $type ]['ids'][ $id ] = true;
			}
		}
		if ( $group > 0 ) {
			$this->changed[ $type ]['groups'][ $group ] = true;
		}
	}

	/**
	 * Fires tonguana_translations_changed for every object whose
	 * translations changed in this request: page caches use it to empty the
	 * pages whose hreflang tags and language switcher are now different.
	 * Runs on shutdown; safe to call earlier (it then starts afresh).
	 */
	public function announce_changes(): void {
		$changed       = $this->changed;
		$this->changed = array();
		remove_action( 'shutdown', array( $this, 'announce_changes' ), 0 );
		foreach ( $changed as $type => $entry ) {
			$ids = $entry['ids'];
			foreach ( array_keys( $entry['groups'] ) as $group ) {
				foreach ( $this->get_group( $type, (int) $group ) as $member ) {
					$ids[ (int) $member ] = true;
				}
			}
			$ids = array_keys( $ids );
			sort( $ids );
			/**
			 * Fires once per request and object type after translations were
			 * linked, unlinked or given a language.
			 *
			 * @param string $type 'post' or 'term'.
			 * @param int[]  $ids  Every object whose language versions changed,
			 *                     members both before and after the change.
			 */
			do_action( 'tonguana_translations_changed', $type, $ids );
		}
	}

	/**
	 * Cache key for an object row.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	private function object_key( string $type, int $id ): string {
		return get_current_blog_id() . ':o:' . $type . ':' . $id;
	}

	/**
	 * Cache key for a group.
	 *
	 * @param string $type  Object type.
	 * @param int    $group Group id.
	 */
	private function group_key( string $type, int $group ): string {
		return get_current_blog_id() . ':g:' . $type . ':' . $group;
	}

	/**
	 * Key for the pending queues, so ids queued on one site of a network are
	 * never loaded from another site's table.
	 *
	 * @param string $type Object type.
	 */
	private function pending_key( string $type ): string {
		return get_current_blog_id() . ':' . $type;
	}

	/**
	 * Current site's table name (follows switch_to_blog()).
	 */
	private function table(): string {
		return Schema::translations_table();
	}
}
