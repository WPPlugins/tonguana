<?php
/**
 * Page builders that keep a page's content outside post_content.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * A page builder (Elementor, later Bricks and others) whose layout and
 * texts live in its own data rather than in post_content. Register one
 * with the tonguana_page_builders filter.
 *
 * For a post a builder handles, the side-by-side screen and machine
 * translation work on the builder's texts, and the translation is rebuilt
 * from the source's layout, as with blocks.
 */
interface PageBuilder {

	/**
	 * Whether the post is built with this builder.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function handles( \WP_Post $post ): bool;

	/**
	 * The post's readable texts, in reading order.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<int, array{text: string, format: string, label: string}> Format is 'text' or 'html'.
	 */
	public function passages( \WP_Post $post ): array;

	/**
	 * The builder data for a translation: the source's layout with each text
	 * replaced by $translate( $text, $format ).
	 *
	 * @param \WP_Post $source    Source post.
	 * @param callable $translate Returns the translation of a text (the text itself when there is none).
	 * @param string   $lang      Target language (for links to other content).
	 * @return mixed Data for save().
	 */
	public function rebuild( \WP_Post $source, callable $translate, string $lang );

	/**
	 * Saves rebuilt data to the translation.
	 *
	 * @param int   $target Translation post id.
	 * @param mixed $data   What rebuild() returned.
	 */
	public function save( int $target, $data ): void;
}
