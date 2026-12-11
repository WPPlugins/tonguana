<?php
/**
 * Accessibility checks screen.
 *
 * @package Tonguana
 */

namespace Tonguana\Accessibility;

use Tonguana\Admin\SettingsPage;
use Tonguana\Frontend\Alternates;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Translation\TranslationRepository;
use Tonguana\Translation\Translator;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the checks in Checks on the site and shows them on
 * Languages → Accessibility.
 *
 * The page checks load the home page in each language from the site
 * itself (a request to this site, never to another service), so they run
 * only when someone clicks "Run checks". The result is saved until the
 * next run.
 */
final class Report {

	const OPTION = 'tonguana_accessibility';

	/**
	 * Translations checked for alt text, newest first.
	 */
	const ALT_LIMIT = 500;

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Alternates.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param Alternates            $alternates   Alternates.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, Alternates $alternates, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->alternates   = $alternates;
		$this->translations = $translations;
	}

	/**
	 * Registers admin hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'tonguana_settings_tabs', array( $this, 'add_tab' ) );
		add_action( 'tonguana_settings_tab_accessibility', array( $this, 'render' ) );
		add_action( 'admin_post_tonguana_accessibility', array( $this, 'handle' ) );
	}

	/**
	 * Adds the tab after Coverage.
	 *
	 * @param array $tabs Tabs.
	 */
	public function add_tab( $tabs ): array {
		$tabs   = (array) $tabs;
		$result = array();
		foreach ( $tabs as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'coverage' === $key ) {
				$result['accessibility'] = __( 'Accessibility', 'tonguana' );
			}
		}
		if ( ! isset( $result['accessibility'] ) ) {
			$result['accessibility'] = __( 'Accessibility', 'tonguana' );
		}
		return $result;
	}

	/**
	 * Runs every check and saves the result.
	 *
	 * @return array{time: int, pages: array, alts: array}
	 */
	public function run(): array {
		$result = array(
			'time'  => time(),
			'pages' => $this->check_pages(),
			'alts'  => $this->check_alts(),
		);
		update_option( self::OPTION, $result, false );
		return $result;
	}

	/**
	 * The last saved result, if any.
	 */
	public function last(): ?array {
		$saved = get_option( self::OPTION );
		return is_array( $saved ) && isset( $saved['pages'], $saved['alts'] ) ? $saved : null;
	}

	/**
	 * Loads the home page in each language and checks its lang attribute
	 * and its links to the other languages.
	 *
	 * @return array<string, array> By language code: url, error, lang, expected, lang_ok, links.
	 */
	public function check_pages(): array {
		$homes = array();
		foreach ( $this->languages->codes() as $code ) {
			$homes[ $code ] = $this->alternates->home( $code );
		}
		$pages = array();
		foreach ( $this->languages->all() as $code => $language ) {
			$url      = $homes[ $code ];
			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => 20,
					// The site's own certificate may be self-signed on local and staging sites.
					'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
					'headers'   => array( 'Accept' => 'text/html' ),
				)
			);
			$page     = array(
				'url'      => $url,
				'error'    => '',
				'lang'     => null,
				'expected' => $language->bcp47(),
				'lang_ok'  => false,
				'links'    => array(),
			);
			$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( is_wp_error( $response ) ) {
				$page['error'] = $response->get_error_message();
			} elseif ( $status < 200 || $status >= 300 ) {
				/* translators: %d: HTTP status code. */
				$page['error'] = sprintf( __( 'The page returned HTTP %d.', 'tonguana' ), $status );
			} else {
				$html            = (string) wp_remote_retrieve_body( $response );
				$page['lang']    = Checks::html_lang( $html );
				$page['lang_ok'] = Checks::lang_matches( $page['lang'], $page['expected'] );
				$page['links']   = Checks::language_links( $html, array_values( $homes ), $url );
			}
			$pages[ $code ] = $page;
		}//end foreach
		return $pages;
	}

	/**
	 * Translations whose images still have the original's alt text.
	 *
	 * @return array<int, array{post: int, lang: string, alts: string[]}>
	 */
	public function check_alts(): array {
		$query = new \WP_Query(
			array(
				'post_type'              => 'any',
				'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'lang'                   => 'all',
				'meta_key'               => Translator::META_SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin check, run on demand.
				'posts_per_page'         => self::ALT_LIMIT,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		$found = array();
		foreach ( $query->posts as $post ) {
			$source = get_post( (int) get_post_meta( $post->ID, Translator::META_SOURCE, true ) );
			if ( ! $source ) {
				continue;
			}
			$alts = Checks::untranslated_alts( (string) $source->post_content, (string) $post->post_content );
			if ( $alts ) {
				$found[] = array(
					'post' => $post->ID,
					'lang' => (string) $this->translations->get_language( TranslationRepository::TYPE_POST, $post->ID ),
					'alts' => $alts,
				);
			}
		}
		return $found;
	}

	/**
	 * Runs the checks from the form.
	 */
	public function handle(): void {
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage languages.', 'tonguana' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tonguana_accessibility' );
		$this->run();
		wp_safe_redirect( SettingsPage::url( 'accessibility' ) );
		exit;
	}

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		echo '<p>' . esc_html__( 'Checks that visitors using screen readers hear each language correctly: that every page says which language it is in, that language links have a name that can be read out (not only a flag), and that image descriptions (alt text) were translated.', 'tonguana' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_accessibility' );
		echo '<input type="hidden" name="action" value="tonguana_accessibility" />';
		submit_button( __( 'Run checks', 'tonguana' ), 'primary', 'submit', false );
		echo ' <span class="description">' . esc_html__( 'Loads your home page in each language from this site. Nothing is sent to another service.', 'tonguana' ) . '</span>';
		echo '</form>';

		$result = $this->last();
		if ( ! $result ) {
			return;
		}
		/* translators: %s: date and time. */
		echo '<p><em>' . esc_html( sprintf( __( 'Last run: %s', 'tonguana' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $result['time'] ) ) ) . '</em></p>';
		$this->render_pages( (array) $result['pages'] );
		$this->render_alts( (array) $result['alts'] );
	}

	/**
	 * Page checks.
	 *
	 * @param array $pages Pages by language code.
	 */
	private function render_pages( array $pages ): void {
		echo '<h2>' . esc_html__( 'Pages', 'tonguana' ) . '</h2>';
		echo '<table class="widefat striped tonguana-a11y-pages"><thead><tr><th scope="col">' . esc_html__( 'Language', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Page language (lang attribute)', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Language links', 'tonguana' ) . '</th></tr></thead><tbody>';
		foreach ( $pages as $code => $page ) {
			$language = $this->languages->get( (string) $code );
			echo '<tr><th scope="row"><a href="' . esc_url( (string) $page['url'] ) . '">' . esc_html( $language ? $language->name() : (string) $code ) . '</a></th>';
			if ( '' !== (string) $page['error'] ) {
				/* translators: %s: error message. */
				echo '<td colspan="2">' . esc_html( sprintf( __( 'Could not load the page: %s', 'tonguana' ), (string) $page['error'] ) ) . '</td></tr>';
				continue;
			}
			echo '<td>';
			if ( $page['lang_ok'] ) {
				echo '✓ <code>' . esc_html( (string) $page['lang'] ) . '</code>';
			} elseif ( null === $page['lang'] ) {
				echo '<strong>' . esc_html__( 'Missing.', 'tonguana' ) . '</strong> ' . esc_html( sprintf( /* translators: %s: language tag. */ __( 'The theme’s <html> element has no lang attribute; it should be "%s". Themes add it with language_attributes() in header.php.', 'tonguana' ), (string) $page['expected'] ) );
			} else {
				echo '<strong>' . esc_html__( 'Wrong.', 'tonguana' ) . '</strong> ' . esc_html( sprintf( /* translators: 1: lang attribute found, 2: expected language tag. */ __( 'The page says "%1$s", but it is in "%2$s".', 'tonguana' ), (string) $page['lang'], (string) $page['expected'] ) );
			}
			echo '</td><td>';
			if ( ! $page['links'] ) {
				echo '✓ ' . esc_html__( 'No problems found.', 'tonguana' );
			} else {
				echo '<ul>';
				foreach ( $page['links'] as $link ) {
					$message = 'no_text' === $link['problem']
						/* translators: %s: link address. */
						? __( 'A link to %s has nothing a screen reader can say, such as a flag with no alt text. Show the language name, or give the image alt text with the name.', 'tonguana' )
						/* translators: %s: link address. */
						: __( 'A link to %s has no lang attribute, so its name is read with the page’s pronunciation. Add lang="…" to the link.', 'tonguana' );
					echo '<li>' . esc_html( sprintf( $message, (string) $link['href'] ) ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</td></tr>';
		}//end foreach
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'The language switcher included with Tonguana always shows names as text, with lang attributes. Problems in this column usually come from a theme’s or another plugin’s switcher.', 'tonguana' ) . '</p>';
	}

	/**
	 * Alt text checks.
	 *
	 * @param array $alts Found items.
	 */
	private function render_alts( array $alts ): void {
		echo '<h2>' . esc_html__( 'Image descriptions', 'tonguana' ) . '</h2>';
		if ( ! $alts ) {
			/* translators: %d: number of translations. */
			echo '<p>✓ ' . esc_html( sprintf( __( 'Every image description was translated, in the latest %d translations.', 'tonguana' ), self::ALT_LIMIT ) ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'These translations have images whose alt text is the same as in the original. Translate them on the Translate screen, or ignore those that are names that stay the same in every language.', 'tonguana' ) . '</p>';
		echo '<table class="widefat striped tonguana-a11y-alts"><thead><tr><th scope="col">' . esc_html__( 'Translation', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Language', 'tonguana' ) . '</th><th scope="col">' . esc_html__( 'Alt text', 'tonguana' ) . '</th></tr></thead><tbody>';
		foreach ( $alts as $item ) {
			$post     = get_post( (int) $item['post'] );
			$title    = $post ? get_the_title( $post ) : '';
			$title    = '' !== $title ? $title : '#' . (int) $item['post'];
			$link     = $post ? get_edit_post_link( $post->ID ) : '';
			$language = $this->languages->get( (string) $item['lang'] );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
				$link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
				esc_html( $language ? $language->name() : (string) $item['lang'] ),
				esc_html( implode( ' · ', array_map( 'strval', (array) $item['alts'] ) ) )
			);
		}
		echo '</tbody></table>';
	}
}
