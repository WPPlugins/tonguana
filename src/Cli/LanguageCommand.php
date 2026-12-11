<?php
/**
 * The "wp tonguana language" commands.
 *
 * @package Tonguana
 */

namespace Tonguana\Cli;

use Tonguana\Admin\LanguagePresets;
use Tonguana\Language\Language;
use Tonguana\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, adds and removes the site's languages.
 */
final class LanguageCommand {

	/**
	 * Lists the languages.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp tonguana language list
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ): void {
		$languages = Plugin::instance()->languages();
		$default   = $languages->default_language();
		$rows      = array();
		foreach ( $languages->all() as $code => $language ) {
			$rows[] = array(
				'code'        => $code,
				'locale'      => $language->locale(),
				'name'        => $language->name(),
				'native_name' => $language->native_name(),
				'rtl'         => $language->is_rtl() ? 'yes' : 'no',
				'default'     => $default && $default->code() === $code ? 'yes' : 'no',
			);
		}
		Output::items( $assoc_args, $rows, array( 'code', 'locale', 'name', 'native_name', 'rtl', 'default' ) );
	}

	/**
	 * Adds a language, from a WordPress locale or with your own details.
	 *
	 * ## OPTIONS
	 *
	 * <locale>
	 * : WordPress locale, e.g. fr_FR, ar, pt_BR.
	 *
	 * [--code=<code>]
	 * : URL code, e.g. fr. Defaults to the preset's code.
	 *
	 * [--name=<name>]
	 * : English name. Defaults to the preset's name.
	 *
	 * [--native-name=<name>]
	 * : Name in the language itself.
	 *
	 * [--rtl]
	 * : Written right to left (presets know this already).
	 *
	 * [--default]
	 * : Make it the default language.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tonguana language add fr_FR
	 *     wp tonguana language add de_CH --code=de-ch --name="Swiss German"
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function add( $args, $assoc_args ): void {
		$locale = (string) $args[0];
		$data   = LanguagePresets::get( $locale );
		$data   = is_array( $data ) ? $data : array(
			'code'   => strtolower( str_replace( '_', '-', $locale ) ),
			'locale' => $locale,
			'name'   => $locale,
		);
		foreach ( array(
			'code'        => 'code',
			'name'        => 'name',
			'native-name' => 'native_name',
		) as $option => $key ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				$data[ $key ] = (string) $assoc_args[ $option ];
			}
		}
		if ( ! empty( $assoc_args['rtl'] ) ) {
			$data['rtl'] = true;
		}
		$language = Language::from_array( $data );
		if ( is_wp_error( $language ) ) {
			Output::error( $language->get_error_message() );
			return;
		}
		$languages = Plugin::instance()->languages();
		$added     = $languages->add( $language );
		if ( is_wp_error( $added ) ) {
			Output::error( $added->get_error_message() );
			return;
		}
		if ( ! empty( $assoc_args['default'] ) ) {
			$languages->set_default( $language->code() );
		}
		/* translators: 1: language name, 2: language code. */
		Output::success( sprintf( __( 'Added %1$s (%2$s).', 'tonguana' ), $language->name(), $language->code() ) );
	}

	/**
	 * Removes a language. Its content stays, without a language.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Language code.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function remove( $args, $assoc_args ): void {
		$code = (string) $args[0];
		Output::confirm(
			/* translators: %s: language code. */
			sprintf( __( 'Remove the language "%s"?', 'tonguana' ), $code ),
			$assoc_args
		);
		$removed = Plugin::instance()->languages()->remove( $code );
		if ( is_wp_error( $removed ) ) {
			Output::error( $removed->get_error_message() );
			return;
		}
		/* translators: %s: language code. */
		Output::success( sprintf( __( 'Removed %s.', 'tonguana' ), $code ) );
	}

	/**
	 * Makes a language the default (the one without a URL prefix).
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Language code.
	 *
	 * @subcommand set-default
	 *
	 * @param array $args Positional arguments.
	 */
	public function set_default( $args ): void {
		$result = Plugin::instance()->languages()->set_default( (string) $args[0] );
		if ( is_wp_error( $result ) ) {
			Output::error( $result->get_error_message() );
			return;
		}
		/* translators: %s: language code. */
		Output::success( sprintf( __( '%s is now the default language.', 'tonguana' ), (string) $args[0] ) );
	}
}
