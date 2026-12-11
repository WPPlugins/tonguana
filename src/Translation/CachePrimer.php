<?php
/**
 * Lazy batch-loading of translation data for queried objects.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Queues every post and term WordPress queries, so the first language or
 * translation lookup for any of them loads the whole list at once.
 *
 * Queuing runs no query. A page that never asks for translation data pays
 * nothing; one that does pays at most two queries per list.
 */
final class CachePrimer {

	/**
	 * Repository.
	 *
	 * @var TranslationRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $repository Repository.
	 */
	public function __construct( TranslationRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Registers filters.
	 */
	public function register_hooks(): void {
		add_filter( 'the_posts', array( $this, 'queue_posts' ), 10, 1 );
		add_filter( 'get_terms', array( $this, 'queue_terms' ), 10, 1 );
	}

	/**
	 * Queues queried posts.
	 *
	 * @param array $posts Posts (WP_Post objects or ids).
	 * @return array Unchanged posts.
	 */
	public function queue_posts( $posts ) {
		if ( is_array( $posts ) && $posts ) {
			$this->repository->queue( TranslationRepository::TYPE_POST, self::ids( $posts, 'ID' ) );
		}
		return $posts;
	}

	/**
	 * Queues queried terms.
	 *
	 * @param array $terms Terms (WP_Term objects, ids, or other field values).
	 * @return array Unchanged terms.
	 */
	public function queue_terms( $terms ) {
		if ( is_array( $terms ) && $terms ) {
			$this->repository->queue( TranslationRepository::TYPE_TERM, self::ids( $terms, 'term_id' ) );
		}
		return $terms;
	}

	/**
	 * Extracts ids from objects or numeric values; ignores anything else.
	 *
	 * @param array  $items    Items.
	 * @param string $property Id property on objects.
	 * @return int[]
	 */
	private static function ids( array $items, string $property ): array {
		$ids = array();
		foreach ( $items as $item ) {
			if ( is_object( $item ) && isset( $item->$property ) ) {
				$ids[] = (int) $item->$property;
			} elseif ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) {
				$ids[] = (int) $item;
			}
		}
		return $ids;
	}
}
