<?php
/**
 * Sources whose translations are not separate posts.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A source that keeps one post per page and translates its text as strings
 * (TranslatePress). Importing it creates the translated posts and terms,
 * instead of linking existing ones.
 */
interface CreatesTranslations {

	/**
	 * Items to translate of a kind ('post' or 'term').
	 *
	 * @param string $kind Kind.
	 */
	public function count_items( string $kind ): int;

	/**
	 * Creates or updates the translations of a batch of items.
	 *
	 * @param string $kind   Kind.
	 * @param int    $offset Offset.
	 * @param int    $limit  Limit.
	 * @return array{items: int, created: int, groups: int, skipped: array<string, int>} groups: items that got at least one translation.
	 */
	public function import_items( string $kind, int $offset, int $limit ): array;

	/**
	 * Creates translated copies of the menus in the theme's locations and
	 * assigns them; returns how many were assigned.
	 */
	public function import_menus(): int;

	/**
	 * Notes about what the import changes or cannot carry over.
	 *
	 * @return string[]
	 */
	public function notes(): array;
}
