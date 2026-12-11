<?php
/**
 * Imports another multilingual plugin's data.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

use Tonguana\Admin\LanguagePresets;
use Tonguana\Content\Menus;
use Tonguana\Content\Strings;
use Tonguana\Language\Language;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Runs an import in steps, so a large site can be imported over several
 * requests: languages and settings, then posts and terms in batches, then
 * the site title, tagline and menus. Every step can run again: groups are
 * written whole, so importing twice gives the same result.
 *
 * Content and URLs are not touched: the same posts get languages and links,
 * and language codes are kept, so /fr/ addresses stay the same.
 */
final class Migrator {

	/** Translation groups per batch. */
	const BATCH = 200;

	const STEPS = array( 'languages', 'post', 'term', 'extras', 'done' );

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
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Strings.
	 *
	 * @var Strings
	 */
	private $strings;

	/**
	 * Menus.
	 *
	 * @var Menus
	 */
	private $menus;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param Settings              $settings     Settings.
	 * @param TranslationRepository $translations Translations.
	 * @param Strings               $strings      Strings.
	 * @param Menus                 $menus        Menus.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, TranslationRepository $translations, Strings $strings, Menus $menus ) {
		$this->languages    = $languages;
		$this->settings     = $settings;
		$this->translations = $translations;
		$this->strings      = $strings;
		$this->menus        = $menus;
	}

	/**
	 * Every source that can be imported from.
	 *
	 * @return array<string, Source>
	 */
	public static function sources(): array {
		/**
		 * Filters the plugins Tonguana can import from.
		 *
		 * @param Source[] $sources Sources.
		 */
		$sources = (array) apply_filters( 'tonguana_import_sources', array( new PolylangSource(), new WpmlSource(), new TranslatePressSource() ) );
		$by_id   = array();
		foreach ( $sources as $source ) {
			if ( $source instanceof Source ) {
				$by_id[ $source->id() ] = $source;
			}
		}
		return $by_id;
	}

	/**
	 * What an import would bring, without changing anything.
	 *
	 * @param Source $source Source.
	 * @return array{languages: array, default: string, url_mode: array, posts: int, terms: int, strings: int, menus: int}
	 */
	public function summary( Source $source ): array {
		$strings = 0;
		foreach ( $source->site_strings() as $names ) {
			$strings += count( $names );
		}
		$menus = 0;
		foreach ( $source->menu_locations() as $locations ) {
			$menus += count( $locations );
		}
		return array(
			'languages' => $this->complete_languages( $source->languages() ),
			'default'   => $source->default_language(),
			'url_mode'  => $source->url_mode(),
			'posts'     => $source instanceof CreatesTranslations ? $source->count_items( TranslationRepository::TYPE_POST ) : $source->count_units( TranslationRepository::TYPE_POST ),
			'terms'     => $source instanceof CreatesTranslations ? $source->count_items( TranslationRepository::TYPE_TERM ) : $source->count_units( TranslationRepository::TYPE_TERM ),
			'strings'   => $strings,
			'menus'     => $menus,
		);
	}

	/**
	 * A new import's state.
	 *
	 * @param Source $source Source.
	 */
	public static function start( Source $source ): array {
		$creates = $source instanceof CreatesTranslations;
		return array(
			'source'   => $source->id(),
			// Sources that create translations do terms first, so new posts get translated terms.
			'steps'    => $creates ? array( 'languages', 'term', 'post', 'extras', 'done' ) : self::STEPS,
			'step'     => 'languages',
			'offset'   => 0,
			'imported' => array(
				'languages'   => 0,
				'post_groups' => 0,
				'posts'       => 0,
				'term_groups' => 0,
				'terms'       => 0,
				'strings'     => 0,
				'menus'       => 0,
			),
			'skipped'  => array(),
			'notes'    => array(),
			'total'    => array(
				'post' => $creates ? $source->count_items( TranslationRepository::TYPE_POST ) : $source->count_units( TranslationRepository::TYPE_POST ),
				'term' => $creates ? $source->count_items( TranslationRepository::TYPE_TERM ) : $source->count_units( TranslationRepository::TYPE_TERM ),
			),
		);
	}

	/**
	 * Runs the next step (or batch) and returns the new state.
	 *
	 * @param Source $source Source.
	 * @param array  $state  State from start() or a previous step.
	 * @param int    $batch  Translation groups per batch.
	 */
	public function step( Source $source, array $state, int $batch = self::BATCH ): array {
		$restore = $source instanceof CreatesTranslations ? self::act_as_administrator() : null;
		try {
			return $this->run_step( $source, $state, $batch );
		} finally {
			if ( null !== $restore ) {
				wp_set_current_user( $restore );
			}
		}
	}

	/**
	 * Runs one step.
	 *
	 * @param Source $source Source.
	 * @param array  $state  State.
	 * @param int    $batch  Batch size.
	 */
	private function run_step( Source $source, array $state, int $batch ): array {
		switch ( $state['step'] ) {
			case 'languages':
				$state = $this->import_languages( $source, $state );
				return self::next( $state );
			case TranslationRepository::TYPE_POST:
			case TranslationRepository::TYPE_TERM:
				return $this->import_batch( $source, $state, max( 1, $batch ) );
			case 'extras':
				$state = $this->import_extras( $source, $state );
				return self::next( $state );
		}
		$state['step'] = 'done';
		return $state;
	}

	/**
	 * Runs an import to the end.
	 *
	 * @param Source        $source   Source.
	 * @param callable|null $progress Called with the state after each step.
	 * @param int           $batch    Translation groups per batch.
	 */
	public function run( Source $source, ?callable $progress = null, int $batch = self::BATCH ): array {
		$state = self::start( $source );
		while ( 'done' !== $state['step'] ) {
			$state = $this->step( $source, $state, $batch );
			if ( $progress ) {
				$progress( $state );
			}
		}
		return $state;
	}

	/**
	 * Fills in a source's languages from the locale presets: English name,
	 * name in the language, direction. Pure apart from the presets.
	 *
	 * @param array $languages Languages from a source.
	 * @return array
	 */
	public function complete_languages( array $languages ): array {
		foreach ( $languages as $index => $language ) {
			$preset = '' !== $language['locale'] ? LanguagePresets::get( $language['locale'] ) : null;
			if ( '' === $language['name'] ) {
				$language['name'] = $preset ? (string) $preset['name'] : ( '' !== $language['native_name'] ? $language['native_name'] : $language['code'] );
			}
			if ( '' === $language['native_name'] && $preset ) {
				$language['native_name'] = (string) $preset['native_name'];
			}
			$languages[ $index ] = $language;
		}
		return $languages;
	}

	/**
	 * Adds missing languages, sets the default, order and URL mode.
	 *
	 * @param Source $source Source.
	 * @param array  $state  State.
	 */
	private function import_languages( Source $source, array $state ): array {
		$order = array();
		foreach ( $this->complete_languages( $source->languages() ) as $data ) {
			$order[] = $data['code'];
			if ( $this->languages->exists( $data['code'] ) ) {
				continue;
			}
			$language = Language::from_array( $data );
			$added    = is_wp_error( $language ) ? $language : $this->languages->add( $language );
			if ( is_wp_error( $added ) ) {
				/* translators: 1: language code, 2: reason. */
				$state['notes'][] = sprintf( __( 'Language "%1$s" was not imported: %2$s', 'tonguana' ), $data['code'], $added->get_error_message() );
				continue;
			}
			++$state['imported']['languages'];
		}
		$this->languages->reorder( array_merge( $order, array_diff( $this->languages->codes(), $order ) ) );
		$default = $source->default_language();
		if ( '' !== $default && $this->languages->exists( $default ) ) {
			$this->languages->set_default( $default );
		}
		$url            = $source->url_mode();
		$state['notes'] = array_merge( $state['notes'], $url['notes'], $source instanceof CreatesTranslations ? $source->notes() : array() );
		$this->settings->update( array( 'url_mode' => $url['mode'] ) );
		return $state;
	}

	/**
	 * Imports one batch of posts or terms.
	 *
	 * @param Source $source Source.
	 * @param array  $state  State.
	 * @param int    $batch  Groups per batch.
	 */
	private function import_batch( Source $source, array $state, int $batch ): array {
		$kind = (string) $state['step'];
		if ( $source instanceof CreatesTranslations ) {
			$result                                  = $source->import_items( $kind, (int) $state['offset'], $batch );
			$state['imported'][ $kind . 's' ]       += $result['created'];
			$state['imported'][ $kind . '_groups' ] += $result['groups'];
			foreach ( $result['skipped'] as $reason => $count ) {
				self::skip( $state, (string) $reason, (int) $count );
			}
			$state['offset'] += $batch;
			if ( $state['offset'] >= (int) $state['total'][ $kind ] || 0 === $result['items'] ) {
				$state = self::next( $state );
			}
			return $state;
		}
		$units = $source->units( $kind, (int) $state['offset'], $batch );
		$ids   = array();
		foreach ( $units as $unit ) {
			$ids = array_merge( $ids, array_values( $unit ) );
		}
		if ( TranslationRepository::TYPE_POST === $kind && $ids ) {
			_prime_post_caches( array_map( 'intval', $ids ), false, false );
		}
		foreach ( $units as $unit ) {
			$valid = $this->valid_members( $kind, $unit, $state );
			if ( ! $valid ) {
				continue;
			}
			$result = 1 === count( $valid )
				? $this->translations->set_language( $kind, (int) reset( $valid ), (string) key( $valid ) )
				: $this->translations->save_group( $kind, $valid );
			if ( is_wp_error( $result ) ) {
				self::skip( $state, $result->get_error_message(), count( $valid ) );
				continue;
			}
			$state['imported'][ $kind . 's' ] += count( $valid );
			if ( count( $valid ) > 1 ) {
				++$state['imported'][ $kind . '_groups' ];
			}
		}
		$state['offset'] += $batch;
		if ( $state['offset'] >= (int) $state['total'][ $kind ] || ! $units ) {
			$state = self::next( $state );
		}
		return $state;
	}

	/**
	 * The members of a unit that can be imported: a known language, an
	 * existing item of a translated type. Others are counted as skipped.
	 *
	 * @param string $kind  Kind.
	 * @param array  $unit  Language code => id.
	 * @param array  $state State (skips are counted in it).
	 * @return array<string, int>
	 */
	private function valid_members( string $kind, array $unit, array &$state ): array {
		$valid = array();
		foreach ( $unit as $lang => $id ) {
			$lang = (string) $lang;
			$id   = (int) $id;
			if ( ! $this->languages->exists( $lang ) ) {
				/* translators: %s: language code. */
				self::skip( $state, sprintf( __( 'In a language that was not imported (%s)', 'tonguana' ), $lang ) );
				continue;
			}
			if ( TranslationRepository::TYPE_POST === $kind ) {
				$post = get_post( $id );
				if ( ! $post || 'revision' === $post->post_type ) {
					self::skip( $state, __( 'No longer exists', 'tonguana' ) );
					continue;
				}
				if ( ! $this->settings->is_translated_post_type( $post->post_type ) ) {
					/* translators: %s: post type. */
					self::skip( $state, sprintf( __( 'Post type "%s" is not translated (enable it in Settings and import again)', 'tonguana' ), $post->post_type ) );
					continue;
				}
			} else {
				$term = get_term( $id );
				if ( ! $term instanceof \WP_Term ) {
					self::skip( $state, __( 'No longer exists', 'tonguana' ) );
					continue;
				}
				if ( ! $this->settings->is_translated_taxonomy( $term->taxonomy ) ) {
					/* translators: %s: taxonomy. */
					self::skip( $state, sprintf( __( 'Taxonomy "%s" is not translated (enable it in Settings and import again)', 'tonguana' ), $term->taxonomy ) );
					continue;
				}
			}//end if
			$valid[ $lang ] = $id;
		}//end foreach
		return $valid;
	}

	/**
	 * Site title, tagline and menus.
	 *
	 * @param Source $source Source.
	 * @param array  $state  State.
	 */
	private function import_extras( Source $source, array $state ): array {
		$default = $this->languages->default_language();
		$strings = array();
		foreach ( $source->site_strings() as $lang => $names ) {
			if ( $this->languages->exists( $lang ) && ( ! $default || $lang !== $default->code() ) ) {
				$strings[ $lang ]              = $names;
				$state['imported']['strings'] += count( $names );
			}
		}
		if ( $strings ) {
			$this->strings->save( $strings );
		}

		$assignments = $this->menus->assignments();
		$locations   = get_nav_menu_locations();
		foreach ( $source->menu_locations() as $lang => $menus ) {
			if ( ! $this->languages->exists( $lang ) ) {
				continue;
			}
			foreach ( $menus as $location => $menu_id ) {
				if ( ! is_nav_menu( $menu_id ) ) {
					continue;
				}
				if ( $default && $lang === $default->code() ) {
					if ( empty( $locations[ $location ] ) ) {
						$locations[ $location ] = $menu_id;
					}
				} else {
					$assignments[ $lang ][ $location ] = $menu_id;
				}
				++$state['imported']['menus'];
			}
		}
		set_theme_mod( 'nav_menu_locations', $locations );
		$this->menus->save( $assignments );
		if ( $source instanceof CreatesTranslations ) {
			$state['imported']['menus'] += $source->import_menus();
		}
		return $state;
	}

	/**
	 * Moves to the next step.
	 *
	 * @param array $state State.
	 */
	private static function next( array $state ): array {
		$steps           = isset( $state['steps'] ) && is_array( $state['steps'] ) ? array_values( $state['steps'] ) : self::STEPS;
		$index           = array_search( $state['step'], $steps, true );
		$state['step']   = $steps[ min( count( $steps ) - 1, false === $index ? 0 : $index + 1 ) ];
		$state['offset'] = 0;
		return $state;
	}

	/**
	 * Creating posts needs a user who may create and publish them. When
	 * nobody is logged in (WP-CLI, cron), act as the first administrator.
	 *
	 * @return int|null The user to restore, or null when nothing changed.
	 */
	private static function act_as_administrator(): ?int {
		if ( current_user_can( 'publish_pages' ) && current_user_can( 'publish_posts' ) ) {
			return null;
		}
		$current = get_current_user_id();
		$admins  = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		if ( ! $admins && is_multisite() ) {
			$supers = get_super_admins();
			$user   = $supers ? get_user_by( 'login', $supers[0] ) : false;
			$admins = $user ? array( $user->ID ) : array();
		}
		if ( ! $admins ) {
			return null;
		}
		wp_set_current_user( (int) $admins[0] );
		return $current;
	}

	/**
	 * Counts skipped items by reason.
	 *
	 * @param array  $state  State.
	 * @param string $reason Reason.
	 * @param int    $count  Items.
	 */
	private static function skip( array &$state, string $reason, int $count = 1 ): void {
		$state['skipped'][ $reason ] = ( $state['skipped'][ $reason ] ?? 0 ) + $count;
	}
}
