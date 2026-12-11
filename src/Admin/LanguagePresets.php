<?php
/**
 * Common languages offered when adding a language.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Built-in list of common languages (code, WordPress locale, English name,
 * native name, right-to-left). Site owners can still enter any language by hand.
 */
final class LanguagePresets {

	/**
	 * Presets keyed by WordPress locale.
	 *
	 * @return array<string, array{code: string, locale: string, name: string, native_name: string, rtl: bool}>
	 */
	public static function all(): array {
		$rows    = array(
			// code, locale, English name, native name, rtl.
			array( 'ar', 'ar', 'Arabic', 'العربية', true ),
			array( 'bg', 'bg_BG', 'Bulgarian', 'Български', false ),
			array( 'bn', 'bn_BD', 'Bengali', 'বাংলা', false ),
			array( 'ca', 'ca', 'Catalan', 'Català', false ),
			array( 'cs', 'cs_CZ', 'Czech', 'Čeština', false ),
			array( 'da', 'da_DK', 'Danish', 'Dansk', false ),
			array( 'de', 'de_DE', 'German', 'Deutsch', false ),
			array( 'de-ch', 'de_CH', 'German (Switzerland)', 'Deutsch (Schweiz)', false ),
			array( 'el', 'el', 'Greek', 'Ελληνικά', false ),
			array( 'en', 'en_US', 'English', 'English', false ),
			array( 'en-gb', 'en_GB', 'English (UK)', 'English (UK)', false ),
			array( 'es', 'es_ES', 'Spanish', 'Español', false ),
			array( 'es-mx', 'es_MX', 'Spanish (Mexico)', 'Español de México', false ),
			array( 'et', 'et', 'Estonian', 'Eesti', false ),
			array( 'fa', 'fa_IR', 'Persian', 'فارسی', true ),
			array( 'fi', 'fi', 'Finnish', 'Suomi', false ),
			array( 'fil', 'tl', 'Filipino', 'Filipino', false ),
			array( 'fr', 'fr_FR', 'French', 'Français', false ),
			array( 'fr-ca', 'fr_CA', 'French (Canada)', 'Français du Canada', false ),
			array( 'he', 'he_IL', 'Hebrew', 'עברית', true ),
			array( 'hi', 'hi_IN', 'Hindi', 'हिन्दी', false ),
			array( 'hr', 'hr', 'Croatian', 'Hrvatski', false ),
			array( 'hu', 'hu_HU', 'Hungarian', 'Magyar', false ),
			array( 'id', 'id_ID', 'Indonesian', 'Bahasa Indonesia', false ),
			array( 'it', 'it_IT', 'Italian', 'Italiano', false ),
			array( 'ja', 'ja', 'Japanese', '日本語', false ),
			array( 'ko', 'ko_KR', 'Korean', '한국어', false ),
			array( 'lt', 'lt_LT', 'Lithuanian', 'Lietuvių', false ),
			array( 'lv', 'lv', 'Latvian', 'Latviešu', false ),
			array( 'ms', 'ms_MY', 'Malay', 'Bahasa Melayu', false ),
			array( 'nb', 'nb_NO', 'Norwegian (Bokmål)', 'Norsk bokmål', false ),
			array( 'nl', 'nl_NL', 'Dutch', 'Nederlands', false ),
			array( 'pl', 'pl_PL', 'Polish', 'Polski', false ),
			array( 'pt', 'pt_PT', 'Portuguese (Portugal)', 'Português', false ),
			array( 'pt-br', 'pt_BR', 'Portuguese (Brazil)', 'Português do Brasil', false ),
			array( 'ro', 'ro_RO', 'Romanian', 'Română', false ),
			array( 'ru', 'ru_RU', 'Russian', 'Русский', false ),
			array( 'sk', 'sk_SK', 'Slovak', 'Slovenčina', false ),
			array( 'sl', 'sl_SI', 'Slovenian', 'Slovenščina', false ),
			array( 'sr', 'sr_RS', 'Serbian', 'Српски језик', false ),
			array( 'sv', 'sv_SE', 'Swedish', 'Svenska', false ),
			array( 'sw', 'sw', 'Swahili', 'Kiswahili', false ),
			array( 'ta', 'ta_IN', 'Tamil', 'தமிழ்', false ),
			array( 'th', 'th', 'Thai', 'ไทย', false ),
			array( 'tr', 'tr_TR', 'Turkish', 'Türkçe', false ),
			array( 'uk', 'uk', 'Ukrainian', 'Українська', false ),
			array( 'ur', 'ur', 'Urdu', 'اردو', true ),
			array( 'vi', 'vi', 'Vietnamese', 'Tiếng Việt', false ),
			array( 'zh-cn', 'zh_CN', 'Chinese (Simplified)', '简体中文', false ),
			array( 'zh-tw', 'zh_TW', 'Chinese (Traditional)', '繁體中文', false ),
		);
		$presets = array();
		foreach ( $rows as $row ) {
			$presets[ $row[1] ] = array(
				'code'        => $row[0],
				'locale'      => $row[1],
				'name'        => $row[2],
				'native_name' => $row[3],
				'rtl'         => $row[4],
			);
		}
		/**
		 * Filters the languages offered in the "Add language" list.
		 *
		 * @param array $presets Presets keyed by locale.
		 */
		return (array) apply_filters( 'tonguana_presets', $presets );
	}

	/**
	 * Preset for a locale, or null.
	 *
	 * @param string $locale WordPress locale.
	 */
	public static function get( string $locale ): ?array {
		$all = self::all();
		return isset( $all[ $locale ] ) ? $all[ $locale ] : null;
	}
}
