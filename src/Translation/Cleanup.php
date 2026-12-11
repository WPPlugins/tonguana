<?php
/**
 * Keeps the translations table in step with deleted content.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Removes language rows when their post or term is permanently deleted.
 * Trashing is not deletion, so trashed content keeps its links.
 */
final class Cleanup {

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
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'deleted_post', array( $this, 'post_deleted' ), 10, 1 );
		add_action( 'delete_term', array( $this, 'term_deleted' ), 10, 1 );
	}

	/**
	 * Handles a deleted post (any post type, including products and variations).
	 *
	 * @param int $post_id Post id.
	 */
	public function post_deleted( $post_id ): void {
		$this->repository->delete( TranslationRepository::TYPE_POST, (int) $post_id );
	}

	/**
	 * Handles a deleted term.
	 *
	 * @param int $term_id Term id.
	 */
	public function term_deleted( $term_id ): void {
		$this->repository->delete( TranslationRepository::TYPE_TERM, (int) $term_id );
	}
}
