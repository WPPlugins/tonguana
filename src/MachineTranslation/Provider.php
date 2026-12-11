<?php
/**
 * Machine translation provider contract.
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

use Tonguana\Language\Language;

defined( 'ABSPATH' ) || exit;

/**
 * A machine translation service. Add one with the
 * tonguana_mt_providers filter.
 */
interface Provider {

	/**
	 * Unique id, e.g. "deepl".
	 */
	public function id(): string;

	/**
	 * Name shown in the admin.
	 */
	public function label(): string;

	/**
	 * Whether the provider can be used now (key saved, service available).
	 */
	public function is_ready(): bool;

	/**
	 * Translates passages.
	 *
	 * @param array<string, array{text: string, format: string}> $items Passages by key; format is 'html' or 'text'.
	 * @param Language                                           $from  Source language.
	 * @param Language                                           $to    Target language.
	 * @return array<string, string>|\WP_Error Translations by key.
	 */
	public function translate( array $items, Language $from, Language $to );
}
