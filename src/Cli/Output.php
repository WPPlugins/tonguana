<?php
/**
 * WP-CLI output, in one place.
 *
 * @package Tonguana
 */

namespace Tonguana\Cli;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over WP_CLI so the commands read plainly and can be tested.
 */
final class Output {

	/**
	 * Prints rows in the format asked for.
	 *
	 * @param array    $assoc_args Options (format).
	 * @param array    $rows       Rows.
	 * @param string[] $fields     Columns.
	 */
	public static function items( array $assoc_args, array $rows, array $fields ): void {
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'count' === $format ) {
			self::log( (string) count( $rows ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Success message.
	 *
	 * @param string $message Message.
	 */
	public static function success( string $message ): void {
		\WP_CLI::success( $message );
	}

	/**
	 * Plain line.
	 *
	 * @param string $message Message.
	 */
	public static function log( string $message ): void {
		\WP_CLI::log( $message );
	}

	/**
	 * Error; stops the command.
	 *
	 * @param string $message Message.
	 */
	public static function error( string $message ): void {
		\WP_CLI::error( $message );
	}

	/**
	 * Asks for confirmation unless --yes.
	 *
	 * @param string $question   Question.
	 * @param array  $assoc_args Options.
	 */
	public static function confirm( string $question, array $assoc_args ): void {
		\WP_CLI::confirm( $question, $assoc_args );
	}
}
