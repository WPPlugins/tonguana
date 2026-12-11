<?php
/**
 * Translation coverage report.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

use Tonguana\Install\Schema;
use Tonguana\Language\LanguageRegistry;
use Tonguana\MachineTranslation\MachineTranslation;
use Tonguana\MachineTranslation\UsageLog;
use Tonguana\Settings;
use Tonguana\Translation\Translator;

defined( 'ABSPATH' ) || exit;

/**
 * Counts content per language, default-language content that has no
 * translation yet in each other language, translations that are out of
 * date, and what machine translation has been used. Shown on
 * Languages → Coverage, with a summary on the WordPress dashboard.
 *
 * Content without a language row counts as the default language, as on the
 * front end. A few grouped queries cover every type at once (one per
 * language for the "missing" counts), whatever the size of the site.
 */
final class Coverage {

	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Machine translation.
	 *
	 * @var MachineTranslation|null
	 */
	private $mt;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry        $languages Languages.
	 * @param Settings                $settings  Settings.
	 * @param MachineTranslation|null $mt        Machine translation, for the usage table.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, ?MachineTranslation $mt = null ) {
		$this->languages = $languages;
		$this->settings  = $settings;
		$this->mt        = $mt;
	}

	/**
	 * Percentage of default-language items that have a translation.
	 *
	 * @param int $total   Items in the default language.
	 * @param int $missing Of those, items with no translation.
	 */
	public static function percent( int $total, int $missing ): int {
		if ( $total <= 0 ) {
			return 100;
		}
		$done = max( 0, $total - $missing );
		// Round down, so 100% only shows when nothing is missing.
		return (int) floor( 100 * $done / $total );
	}

	/**
	 * Report rows for post types and taxonomies.
	 *
	 * @return array{posts: array, terms: array} Each row: name, label,
	 *               counts (lang => n), missing (lang => n, non-default languages only),
	 *               outdated (lang => n; posts only, translations whose source changed).
	 */
	public function report(): array {
		$post_types = array_values(
			array_filter(
				$this->settings->post_types(),
				static function ( $type ) {
					$object = get_post_type_object( $type );
					return $object && $object->show_ui;
				}
			)
		);
		$taxonomies = array_values(
			array_filter(
				$this->settings->taxonomies(),
				static function ( $taxonomy ) {
					$object = get_taxonomy( $taxonomy );
					return $object && $object->show_ui;
				}
			)
		);
		return array(
			'posts' => $this->rows( 'post', $post_types ),
			'terms' => $this->rows( 'term', $taxonomies ),
		);
	}

	/**
	 * Rows for one object type.
	 *
	 * @param string   $object_type 'post' or 'term'.
	 * @param string[] $names       Post types or taxonomies.
	 * @return array
	 */
	private function rows( string $object_type, array $names ): array {
		$default = $this->languages->default_language();
		if ( ! $names || ! $default ) {
			return array();
		}
		global $wpdb;
		$table = Schema::translations_table();
		$in    = implode( ',', array_map( static fn( $name ) => $wpdb->prepare( '%s', $name ), $names ) );

		if ( 'post' === $object_type ) {
			$statuses = implode( ',', array_map( static fn( $status ) => $wpdb->prepare( '%s', $status ), self::STATUSES ) );
			$from     = "{$wpdb->posts} o LEFT JOIN {$table} t ON t.object_type = 'post' AND t.object_id = o.ID";
			$where    = "o.post_type IN ({$in}) AND o.post_status IN ({$statuses})";
			$name_col = 'o.post_type';
		} else {
			$from     = "{$wpdb->term_taxonomy} o LEFT JOIN {$table} t ON t.object_type = 'term' AND t.object_id = o.term_id";
			$where    = "o.taxonomy IN ({$in})";
			$name_col = 'o.taxonomy';
		}

		$rows = array();
		foreach ( $names as $name ) {
			$rows[ $name ] = array(
				'name'     => $name,
				'label'    => $this->label( $object_type, $name ),
				'counts'   => array_fill_keys( $this->languages->codes(), 0 ),
				'missing'  => array(),
				'outdated' => array(),
			);
		}

		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- built from prepared parts; admin report.
		$counts = $wpdb->get_results( "SELECT {$name_col} AS name, COALESCE( t.lang, '' ) AS lang, COUNT(*) AS n FROM {$from} WHERE {$where} GROUP BY {$name_col}, t.lang" );
		foreach ( (array) $counts as $count ) {
			$lang = '' === $count->lang ? $default->code() : $count->lang;
			if ( isset( $rows[ $count->name ]['counts'][ $lang ] ) ) {
				$rows[ $count->name ]['counts'][ $lang ] += (int) $count->n;
			}
		}

		foreach ( $this->languages->codes() as $code ) {
			if ( $code === $default->code() ) {
				continue;
			}
			foreach ( $rows as $name => $row ) {
				$rows[ $name ]['missing'][ $code ] = 0;
			}
			$missing = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$name_col} AS name, COUNT(*) AS n FROM {$from}
					WHERE {$where} AND ( t.lang = %s OR t.id IS NULL )
					AND NOT EXISTS ( SELECT 1 FROM {$table} t2 WHERE t2.object_type = %s AND t2.group_id = t.group_id AND t2.lang = %s )
					GROUP BY {$name_col}",
					$default->code(),
					$object_type,
					$code
				)
			);
			foreach ( (array) $missing as $count ) {
				if ( isset( $rows[ $count->name ] ) ) {
					$rows[ $count->name ]['missing'][ $code ] = (int) $count->n;
				}
			}
		}//end foreach

		if ( 'post' === $object_type ) {
			$outdated = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$name_col} AS name, t.lang AS lang, COUNT(*) AS n FROM {$from}
					INNER JOIN {$wpdb->postmeta} m ON m.post_id = o.ID AND m.meta_key = %s
					WHERE {$where} AND t.lang IS NOT NULL AND CAST( m.meta_value AS UNSIGNED ) > 0
					GROUP BY {$name_col}, t.lang",
					Translator::META_OUTDATED
				)
			);
			foreach ( (array) $outdated as $count ) {
				if ( isset( $rows[ $count->name ] ) ) {
					$rows[ $count->name ]['outdated'][ $count->lang ] = (int) $count->n;
				}
			}
		}
		// phpcs:enable
		return array_values( $rows );
	}

	/**
	 * Renders the Coverage tab.
	 */
	public function render(): void {
		$default = $this->languages->default_language();
		if ( count( $this->languages->all() ) < 2 || ! $default ) {
			echo '<p>' . esc_html__( 'Add a second language to see how much of your content is translated.', 'tonguana' ) . '</p>';
			return;
		}
		/* translators: %s: default language name. */
		echo '<p>' . esc_html( sprintf( __( 'How much of your content exists in each language. The percentage shows how much %s content (published or not) has a translation in that language, and "missing" counts what has none yet. "Out of date" counts translations whose original changed after they were made.', 'tonguana' ), $default->name() ) ) . '</p>';
		$report = $this->report();
		foreach ( array(
			'posts' => __( 'Content', 'tonguana' ),
			'terms' => __( 'Categories, tags and other taxonomies', 'tonguana' ),
		) as $key => $heading ) {
			if ( ! $report[ $key ] ) {
				continue;
			}
			echo '<h2>' . esc_html( $heading ) . '</h2><table class="widefat striped tonguana-coverage"><thead><tr><th scope="col">' . esc_html__( 'Type', 'tonguana' ) . '</th>';
			foreach ( $this->languages->all() as $language ) {
				echo '<th scope="col">' . esc_html( $language->name() ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $report[ $key ] as $row ) {
				// A type with no content in any language has nothing to report.
				if ( ! array_sum( $row['counts'] ) ) {
					continue;
				}
				echo '<tr><th scope="row">' . esc_html( $row['label'] ) . '</th>';
				foreach ( $this->languages->all() as $code => $language ) {
					echo '<td>' . esc_html( number_format_i18n( $row['counts'][ $code ] ) );
					if ( isset( $row['missing'][ $code ] ) && ! $row['counts'][ $default->code() ] ) {
						// Nothing in the default language to translate.
						echo '</td>';
						continue;
					}
					if ( isset( $row['missing'][ $code ] ) ) {
						$missing = $row['missing'][ $code ];
						echo ' &middot; <strong class="tonguana-coverage-percent">' . esc_html( sprintf( /* translators: %s: percentage. */ __( '%s%%', 'tonguana' ), number_format_i18n( self::percent( (int) $row['counts'][ $default->code() ], $missing ) ) ) ) . '</strong>';
						if ( ! $missing ) {
							echo ' <span class="tonguana-coverage-complete">✓ ' . esc_html__( 'complete', 'tonguana' ) . '</span>';
						} else {
							/* translators: %s: number of items. */
							$text = sprintf( _n( '%s missing', '%s missing', $missing, 'tonguana' ), number_format_i18n( $missing ) );
							if ( 'posts' === $key ) {
								printf( ' &middot; <a href="%s">%s</a>', esc_url( self::missing_url( $row['name'], $code ) ), esc_html( $text ) );
							} else {
								echo ' &middot; ' . esc_html( $text );
							}
						}
					}
					if ( ! empty( $row['outdated'][ $code ] ) ) {
						$outdated = (int) $row['outdated'][ $code ];
						/* translators: %s: number of items. */
						$text = sprintf( _n( '%s out of date', '%s out of date', $outdated, 'tonguana' ), number_format_i18n( $outdated ) );
						printf( ' &middot; <a class="tonguana-coverage-outdated" href="%s">%s</a>', esc_url( self::outdated_url( $row['name'], $code ) ), esc_html( $text ) );
					}
					echo '</td>';
				}//end foreach
				echo '</tr>';
			}//end foreach
			echo '</tbody></table>';
		}//end foreach
		$this->render_usage();
	}

	/**
	 * Machine translation used per month and service, with an estimated cost.
	 */
	private function render_usage(): void {
		if ( ! $this->mt ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Machine translation', 'tonguana' ) . '</h2>';
		$usage = $this->mt->log()->usage();
		if ( ! $usage ) {
			echo '<p>' . esc_html__( 'No text has been sent to a machine translation service yet.', 'tonguana' ) . '</p>';
			return;
		}
		$labels = array();
		foreach ( $this->mt->providers() as $id => $provider ) {
			$labels[ $id ] = $provider->label();
		}
		$prices = $this->mt->prices();
		echo '<table class="widefat striped tonguana-mt-usage"><thead><tr><th scope="col">' . esc_html__( 'Month', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Service', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Requests', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Characters sent', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Estimated cost', 'tonguana' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $usage, 0, 12, true ) as $month => $providers ) {
			$time = strtotime( $month . '-01 00:00:00 UTC' );
			foreach ( (array) $providers as $id => $row ) {
				$cost = UsageLog::estimate( (string) $id, (int) $row['characters'], $prices );
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_html( $time ? date_i18n( 'F Y', $time ) : (string) $month ),
					esc_html( $labels[ $id ] ?? (string) $id ),
					esc_html( number_format_i18n( (int) $row['requests'] ) ),
					esc_html( number_format_i18n( (int) $row['characters'] ) ),
					null === $cost ? esc_html__( 'Billed by your AI provider', 'tonguana' ) : esc_html( '$' . number_format_i18n( $cost, 2 ) )
				);
			}
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Estimates use each service’s list price per character (DeepL API Pro $25 and Google Cloud Translation $20 per million characters; DeepL API Free costs nothing) and may differ from your bill. AI providers bill by tokens: check their dashboard.', 'tonguana' ) . '</p>';
	}

	/**
	 * Adds the coverage summary to the WordPress dashboard.
	 */
	public function add_dashboard_widget(): void {
		if ( ! current_user_can( 'manage_options' ) || count( $this->languages->all() ) < 2 ) {
			return;
		}
		wp_add_dashboard_widget( 'tonguana_coverage', __( 'Translation coverage', 'tonguana' ), array( $this, 'render_dashboard_widget' ) );
	}

	/**
	 * Percentage translated per language, over all translated content types.
	 *
	 * @return array<string, array{percent: int, missing: int, outdated: int}> By language code (non-default languages).
	 */
	public function summary(): array {
		$default = $this->languages->default_language();
		$summary = array();
		if ( ! $default ) {
			return $summary;
		}
		$total = 0;
		$rows  = $this->report()['posts'];
		foreach ( $rows as $row ) {
			$total += (int) $row['counts'][ $default->code() ];
		}
		foreach ( $this->languages->codes() as $code ) {
			if ( $code === $default->code() ) {
				continue;
			}
			$missing  = 0;
			$outdated = 0;
			foreach ( $rows as $row ) {
				$missing  += (int) ( $row['missing'][ $code ] ?? 0 );
				$outdated += (int) ( $row['outdated'][ $code ] ?? 0 );
			}
			$summary[ $code ] = array(
				'percent'  => self::percent( $total, $missing ),
				'missing'  => $missing,
				'outdated' => $outdated,
			);
		}
		return $summary;
	}

	/**
	 * Renders the dashboard widget.
	 */
	public function render_dashboard_widget(): void {
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Language', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Translated', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Missing', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Out of date', 'tonguana' ) . '</th></tr></thead><tbody>';
		foreach ( $this->summary() as $code => $row ) {
			$language = $this->languages->get( $code );
			printf(
				'<tr><th scope="row">%s</th><td><meter min="0" max="100" value="%d" aria-hidden="true"></meter> %s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $language ? $language->name() : $code ),
				(int) $row['percent'],
				esc_html( sprintf( /* translators: %s: percentage. */ __( '%s%%', 'tonguana' ), number_format_i18n( $row['percent'] ) ) ),
				esc_html( number_format_i18n( $row['missing'] ) ),
				esc_html( number_format_i18n( $row['outdated'] ) )
			);
		}
		echo '</tbody></table>';
		printf( '<p><a href="%s">%s</a></p>', esc_url( SettingsPage::url( 'coverage' ) ), esc_html__( 'See coverage by content type', 'tonguana' ) );
	}

	/**
	 * Admin list of translations of a type, in a language, that are out of date.
	 *
	 * @param string $post_type Post type.
	 * @param string $lang      Language code.
	 */
	public static function outdated_url( string $post_type, string $lang ): string {
		return add_query_arg(
			array(
				'post_type'         => $post_type,
				'lang'              => $lang,
				'tonguana_outdated' => 1,
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Admin list of default-language items of a type with no translation in a language.
	 *
	 * @param string $post_type Post type.
	 * @param string $lang      Language code.
	 */
	public static function missing_url( string $post_type, string $lang ): string {
		return add_query_arg(
			array(
				'post_type'        => $post_type,
				'tonguana_missing' => $lang,
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Plural label of a post type or taxonomy.
	 *
	 * @param string $object_type 'post' or 'term'.
	 * @param string $name        Name.
	 */
	private function label( string $object_type, string $name ): string {
		$object = 'post' === $object_type ? get_post_type_object( $name ) : get_taxonomy( $name );
		return $object ? (string) $object->labels->name : $name;
	}
}
