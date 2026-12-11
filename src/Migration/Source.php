<?php
/**
 * A multilingual plugin whose data can be imported.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Reads another plugin's multilingual data straight from the database, so
 * it works whether that plugin is still active or already deactivated.
 *
 * A "unit" is one translation group, language code => post or term id; an
 * item that exists in one language only is a unit of one.
 */
interface Source {

	/**
	 * Id, e.g. "polylang".
	 */
	public function id(): string;

	/**
	 * Name shown to people, e.g. "Polylang".
	 */
	public function label(): string;

	/**
	 * Whether the site holds data from this plugin.
	 */
	public function has_data(): bool;

	/**
	 * Languages, in the plugin's order.
	 *
	 * @return array<int, array{code: string, locale: string, name: string, native_name: string, rtl: bool}>
	 */
	public function languages(): array;

	/**
	 * Default language code ('' when unknown).
	 */
	public function default_language(): string;

	/**
	 * URL mode for Tonguana ('directory' or 'query'), with notes about
	 * anything that cannot be carried over (domains per language, for example).
	 *
	 * @return array{mode: string, notes: string[]}
	 */
	public function url_mode(): array;

	/**
	 * Number of units of a kind.
	 *
	 * @param string $kind 'post' or 'term'.
	 */
	public function count_units( string $kind ): int;

	/**
	 * A batch of units.
	 *
	 * @param string $kind   'post' or 'term'.
	 * @param int    $offset Units to skip.
	 * @param int    $limit  Units to return.
	 * @return array<int, array<string, int>>
	 */
	public function units( string $kind, int $offset, int $limit ): array;

	/**
	 * Translations of the site title and tagline: lang => [blogname, blogdescription].
	 *
	 * @return array<string, array<string, string>>
	 */
	public function site_strings(): array;

	/**
	 * Menus per language: lang => [theme location => menu id], every language included.
	 *
	 * @return array<string, array<string, int>>
	 */
	public function menu_locations(): array;
}
