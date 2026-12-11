<?php
/**
 * Languages → Import.
 *
 * @package Tonguana
 */

namespace Tonguana\Migration;

use Tonguana\Admin\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * The Import tab: what each detected plugin's data would bring, an Import
 * button, and progress while a large site is imported in batches. Also
 * warns when another multilingual plugin is still active.
 */
final class ImportScreen {

	/** Option holding a running or finished import. */
	const STATE_OPTION = 'tonguana_import_state';

	/** Seconds of work per request before the page reloads to continue. */
	const SECONDS_PER_REQUEST = 15;

	/**
	 * Migrator.
	 *
	 * @var Migrator
	 */
	private $migrator;

	/**
	 * Constructor.
	 *
	 * @param Migrator $migrator Migrator.
	 */
	public function __construct( Migrator $migrator ) {
		$this->migrator = $migrator;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'tonguana_settings_tabs', array( $this, 'add_tab' ) );
		add_action( 'tonguana_settings_tab_import', array( $this, 'render' ) );
		add_action( 'admin_post_tonguana_import', array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'conflict_notice' ) );
	}

	/**
	 * Adds the tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_tab( $tabs ): array {
		$tabs           = (array) $tabs;
		$tabs['import'] = __( 'Import', 'tonguana' );
		return $tabs;
	}

	/**
	 * Another multilingual plugin that is active, if any. Pure.
	 *
	 * @param callable $defined Checks whether a constant is defined.
	 * @return string Its name, or ''.
	 */
	public static function active_rival( callable $defined ): string {
		if ( $defined( 'POLYLANG_VERSION' ) ) {
			return 'Polylang';
		}
		if ( $defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return 'WPML';
		}
		return '';
	}

	/**
	 * Warns that two multilingual plugins are active.
	 */
	public function conflict_notice(): void {
		$rival = self::active_rival( 'defined' );
		if ( '' === $rival || ! current_user_can( SettingsPage::CAPABILITY ) ) {
			return;
		}
		// Always on Tonguana's screens; on the Dashboard and Plugins until dismissed; nowhere else.
		$own = \Tonguana\Admin\Notices::on_own_screen();
		if ( ! $own && ( ! \Tonguana\Admin\Notices::on_allowed_screen() || \Tonguana\Admin\Notices::is_dismissed( 'conflict' ) ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: plugin name, e.g. Polylang. */
					__( '%s and Tonguana are both active. Two multilingual plugins filter the same pages and links, so the site may show the wrong language. Import its data into Tonguana, then deactivate it.', 'tonguana' ),
					$rival
				)
			),
			esc_url( SettingsPage::url( 'import' ) ),
			esc_html__( 'Import', 'tonguana' ),
			$own ? '' : \Tonguana\Admin\Notices::dismiss_link( 'conflict' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in dismiss_link().
		);
	}

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		if ( $state && 'done' !== $state['step'] ) {
			$this->render_progress( $state );
			return;
		}
		echo '<p>' . esc_html__( 'Move your languages and translations from another multilingual plugin. Your posts, pages, products and their addresses stay as they are: Tonguana only records which language each one is in and which ones are translations of each other. You can import again at any time; nothing is duplicated.', 'tonguana' ) . '</p>';
		if ( $state ) {
			$this->render_result( $state );
		}
		$found = false;
		foreach ( Migrator::sources() as $source ) {
			if ( ! $source->has_data() ) {
				continue;
			}
			$found = true;
			$this->render_source( $source );
		}
		if ( ! $found ) {
			echo '<p><em>' . esc_html__( 'No data from WPML, Polylang or TranslatePress was found on this site.', 'tonguana' ) . '</em></p>';
		}
	}

	/**
	 * Runs import steps for up to SECONDS_PER_REQUEST seconds, then returns to
	 * the tab, which continues if there is more to do.
	 */
	public function handle(): void {
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'tonguana' ), 403 );
		}
		check_admin_referer( 'tonguana_import' );
		$sources = Migrator::sources();
		$state   = get_option( self::STATE_OPTION, array() );
		$state   = is_array( $state ) ? $state : array();
		$start   = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		if ( '' !== $start ) {
			if ( ! isset( $sources[ $start ] ) ) {
				wp_die( esc_html__( 'Unknown source.', 'tonguana' ), 400 );
			}
			$state = Migrator::start( $sources[ $start ] );
		}
		if ( ! $state || ! isset( $sources[ $state['source'] ] ) ) {
			wp_safe_redirect( SettingsPage::url( 'import' ) );
			exit;
		}
		$deadline = microtime( true ) + self::SECONDS_PER_REQUEST;
		do {
			$state = $this->migrator->step( $sources[ $state['source'] ], $state );
		} while ( 'done' !== $state['step'] && microtime( true ) < $deadline );
		update_option( self::STATE_OPTION, $state, false );
		wp_safe_redirect( SettingsPage::url( 'import' ) );
		exit;
	}

	/**
	 * One source: what it holds and the Import button.
	 *
	 * @param Source $source Source.
	 */
	private function render_source( Source $source ): void {
		$summary = $this->migrator->summary( $source );
		$names   = array();
		foreach ( $summary['languages'] as $language ) {
			$names[] = $language['name'] . ' (' . $language['code'] . ')' . ( $language['code'] === $summary['default'] ? ' – ' . __( 'default', 'tonguana' ) : '' );
		}
		echo '<div class="card" style="max-width:48em">';
		/* translators: %s: plugin name. */
		echo '<h2>' . esc_html( sprintf( __( 'From %s', 'tonguana' ), $source->label() ) ) . '</h2><ul>';
		/* translators: %s: list of languages. */
		echo '<li>' . esc_html( sprintf( __( 'Languages: %s', 'tonguana' ), implode( ', ', $names ) ) ) . '</li>';
		/* translators: %d: number of groups. */
		echo '<li>' . esc_html( sprintf( _n( '%d post, page or product (with its translations)', '%d posts, pages or products (with their translations)', $summary['posts'], 'tonguana' ), $summary['posts'] ) ) . '</li>';
		/* translators: %d: number of groups. */
		echo '<li>' . esc_html( sprintf( _n( '%d category, tag or other term (with its translations)', '%d categories, tags or other terms (with their translations)', $summary['terms'], 'tonguana' ), $summary['terms'] ) ) . '</li>';
		/* translators: 1: number of site title/tagline translations, 2: number of menus. */
		echo '<li>' . esc_html( sprintf( __( 'Site title and tagline translations: %1$d. Menus per language: %2$d.', 'tonguana' ), $summary['strings'], $summary['menus'] ) ) . '</li>';
		echo '<li>' . esc_html( 'query' === $summary['url_mode']['mode'] ? __( 'Addresses: ?lang=fr', 'tonguana' ) : __( 'Addresses: example.com/fr/', 'tonguana' ) ) . '</li></ul>';
		foreach ( $summary['url_mode']['notes'] as $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tonguana_import"><input type="hidden" name="source" value="' . esc_attr( $source->id() ) . '">';
		wp_nonce_field( 'tonguana_import' );
		/* translators: %s: plugin name. */
		submit_button( sprintf( __( 'Import from %s', 'tonguana' ), $source->label() ), 'primary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * A running import, which continues by itself.
	 *
	 * @param array $state State.
	 */
	private function render_progress( array $state ): void {
		$labels = array(
			'languages' => __( 'Languages and settings', 'tonguana' ),
			'post'      => __( 'Posts, pages and products', 'tonguana' ),
			'term'      => __( 'Categories, tags and other terms', 'tonguana' ),
			'extras'    => __( 'Site title, tagline and menus', 'tonguana' ),
		);
		$total  = isset( $state['total'][ $state['step'] ] ) ? (int) $state['total'][ $state['step'] ] : 0;
		$done   = $total ? min( $total, (int) $state['offset'] ) : 0;
		echo '<h2>' . esc_html__( 'Importing…', 'tonguana' ) . '</h2>';
		echo '<p>' . esc_html( $labels[ $state['step'] ] ?? '' );
		if ( $total ) {
			/* translators: 1: done, 2: total. */
			echo esc_html( sprintf( __( ': %1$d of %2$d', 'tonguana' ), $done, $total ) );
		}
		echo '</p><p>' . esc_html__( 'Keep this page open; it continues by itself.', 'tonguana' ) . '</p>';
		echo '<form id="tonguana-import-continue" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tonguana_import">';
		wp_nonce_field( 'tonguana_import' );
		submit_button( __( 'Continue', 'tonguana' ), 'secondary', 'submit', false );
		echo '</form>';
		// Printed in the admin footer, after the form.
		wp_enqueue_script( 'tonguana-import', plugins_url( 'assets/js/import.js', TONGUANA_FILE ), array(), TONGUANA_VERSION, true );
	}

	/**
	 * The last import's result.
	 *
	 * @param array $state State.
	 */
	private function render_result( array $state ): void {
		$sources = Migrator::sources();
		$label   = isset( $sources[ $state['source'] ] ) ? $sources[ $state['source'] ]->label() : (string) $state['source'];
		$i       = $state['imported'];
		echo '<div class="notice notice-success inline"><p><strong>';
		/* translators: %s: plugin name. */
		echo esc_html( sprintf( __( 'Imported from %s.', 'tonguana' ), $label ) ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: 1: languages, 2: posts, 3: groups of posts, 4: terms, 5: groups of terms, 6: strings, 7: menus. */
				__( '%1$d new languages; %2$d posts, pages and products in %3$d translation groups; %4$d terms in %5$d groups; %6$d site title and tagline translations; %7$d menus.', 'tonguana' ),
				$i['languages'],
				$i['posts'],
				$i['post_groups'],
				$i['terms'],
				$i['term_groups'],
				$i['strings'],
				$i['menus']
			)
		);
		echo '</p>';
		if ( '' !== self::active_rival( 'defined' ) ) {
			/* translators: %s: plugin name. */
			echo '<p>' . esc_html( sprintf( __( 'Deactivate %s now: Tonguana takes over.', 'tonguana' ), $label ) ) . '</p>';
		}
		echo '</div>';
		if ( $state['skipped'] ) {
			echo '<p>' . esc_html__( 'Not imported:', 'tonguana' ) . '</p><ul>';
			foreach ( $state['skipped'] as $reason => $count ) {
				echo '<li>' . esc_html( $reason . ': ' . $count ) . '</li>';
			}
			echo '</ul>';
		}
		foreach ( $state['notes'] as $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}
	}
}
