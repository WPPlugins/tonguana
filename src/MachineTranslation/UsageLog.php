<?php
/**
 * Record of what was sent to machine translation services.
 *
 * @package Tonguana
 */

namespace Tonguana\MachineTranslation;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps two records, both in options that are not autoloaded:
 *
 * - a log of the most recent requests: when, which service, which
 *   languages, how many passages and characters, for which post, by whom,
 *   and whether it worked. The text itself is never stored.
 * - monthly totals of characters per service, which the Coverage tab turns
 *   into an estimated cost.
 */
final class UsageLog {

	const LOG_OPTION   = 'tonguana_mt_log';
	const USAGE_OPTION = 'tonguana_mt_usage';
	const MAX_ENTRIES  = 500;
	const MAX_MONTHS   = 24;

	/**
	 * Records one request to a service.
	 *
	 * @param string $provider   Provider id.
	 * @param string $from       Source language code.
	 * @param string $to         Target language code.
	 * @param array  $items      Passages sent (text and format).
	 * @param array  $context    object_type and object_id, when known.
	 * @param bool   $succeeded  Whether the service answered.
	 * @param int    $time       Unix time (now by default).
	 */
	public function record( string $provider, string $from, string $to, array $items, array $context, bool $succeeded, int $time = 0 ): void {
		$time  = $time ? $time : time();
		$chars = self::characters( $items );
		$entry = array(
			'time'        => $time,
			'provider'    => $provider,
			'from'        => $from,
			'to'          => $to,
			'passages'    => count( $items ),
			'characters'  => $chars,
			'object_type' => isset( $context['object_type'] ) ? sanitize_key( (string) $context['object_type'] ) : '',
			'object_id'   => isset( $context['object_id'] ) ? (int) $context['object_id'] : 0,
			'user'        => get_current_user_id(),
			'ok'          => $succeeded,
		);
		update_option( self::LOG_OPTION, self::append( $this->entries(), $entry, self::MAX_ENTRIES ), false );
		update_option( self::USAGE_OPTION, self::add_usage( $this->usage(), gmdate( 'Y-m', $time ), $provider, $chars, self::MAX_MONTHS ), false );
	}

	/**
	 * Logged requests, newest first.
	 *
	 * @return array<int, array>
	 */
	public function entries(): array {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? array_values( $log ) : array();
	}

	/**
	 * Monthly totals: [ 'YYYY-MM' => [ provider => [ requests, characters ] ] ], newest month first.
	 *
	 * @return array<string, array<string, array{requests: int, characters: int}>>
	 */
	public function usage(): array {
		$usage = get_option( self::USAGE_OPTION, array() );
		return is_array( $usage ) ? $usage : array();
	}

	/**
	 * Deletes the log of requests. Monthly totals are kept, since they
	 * hold no details of what was sent.
	 */
	public function clear(): void {
		delete_option( self::LOG_OPTION );
	}

	/**
	 * Characters in a set of passages, as most services count them.
	 *
	 * @param array $items Passages.
	 */
	public static function characters( array $items ): int {
		$total = 0;
		foreach ( $items as $item ) {
			$text   = is_array( $item ) ? (string) ( $item['text'] ?? '' ) : (string) $item;
			$total += function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		}
		return $total;
	}

	/**
	 * Adds an entry at the front of a log and keeps the newest $max.
	 *
	 * @param array $log   Entries, newest first.
	 * @param array $entry Entry.
	 * @param int   $max   Entries to keep.
	 */
	public static function append( array $log, array $entry, int $max ): array {
		array_unshift( $log, $entry );
		return array_slice( $log, 0, max( 1, $max ) );
	}

	/**
	 * Adds a request to the monthly totals and keeps the newest $max months.
	 *
	 * @param array  $usage    Totals.
	 * @param string $month    Month, YYYY-MM.
	 * @param string $provider Provider id.
	 * @param int    $chars    Characters sent.
	 * @param int    $max      Months to keep.
	 */
	public static function add_usage( array $usage, string $month, string $provider, int $chars, int $max ): array {
		$row = $usage[ $month ][ $provider ] ?? array(
			'requests'   => 0,
			'characters' => 0,
		);

		$row['requests']              = (int) $row['requests'] + 1;
		$row['characters']            = (int) $row['characters'] + $chars;
		$usage[ $month ][ $provider ] = $row;
		krsort( $usage );
		return array_slice( $usage, 0, max( 1, $max ), true );
	}

	/**
	 * List price per million characters, in US dollars, of services that
	 * charge by the character. Services that charge by tokens (WordPress AI
	 * connectors) have no fixed rate, so no estimate is shown for them.
	 *
	 * @param bool $deepl_free Whether the saved DeepL key is a free one (no charge).
	 * @return array<string, float>
	 */
	public static function prices( bool $deepl_free = false ): array {
		/**
		 * Filters the price per million characters (US dollars) used for cost
		 * estimates on the Coverage tab, by provider id. Set your own rate if
		 * you pay a different one.
		 *
		 * @param array<string, float> $prices Prices by provider id.
		 */
		$prices = (array) apply_filters(
			'tonguana_mt_prices',
			array(
				'deepl'  => $deepl_free ? 0.0 : 25.0,
				'google' => 20.0,
			)
		);
		return array_map( 'floatval', array_filter( $prices, 'is_numeric' ) );
	}

	/**
	 * Estimated cost of a number of characters, or null without a known rate.
	 *
	 * @param string $provider Provider id.
	 * @param int    $chars    Characters.
	 * @param array  $prices   Prices per million characters.
	 */
	public static function estimate( string $provider, int $chars, array $prices ): ?float {
		return isset( $prices[ $provider ] ) ? round( $chars * (float) $prices[ $provider ] / 1000000, 2 ) : null;
	}
}
