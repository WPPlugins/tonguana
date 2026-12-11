<?php
/**
 * Languages screen: languages, strings, menus and settings.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

use Tonguana\Content\Menus;
use Tonguana\Content\Strings;
use Tonguana\Language\Language;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's admin screen (top-level "Languages" menu).
 */
final class SettingsPage {

	const SLUG       = 'tonguana';
	const CAPABILITY = 'manage_options';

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
	 * Coverage report.
	 *
	 * @var Coverage
	 */
	private $coverage;

	/**
	 * Machine translation settings.
	 *
	 * @var \Tonguana\MachineTranslation\MachineTranslation
	 */
	private $mt;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry                                     $languages Languages.
	 * @param Settings                                             $settings  Settings.
	 * @param Strings                                              $strings   Strings.
	 * @param Menus                                                $menus     Menus.
	 * @param Coverage|null                                        $coverage  Coverage report.
	 * @param \Tonguana\MachineTranslation\MachineTranslation|null $mt Machine translation.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, Strings $strings, Menus $menus, ?Coverage $coverage = null, ?\Tonguana\MachineTranslation\MachineTranslation $mt = null ) {
		$this->languages = $languages;
		$this->settings  = $settings;
		$this->strings   = $strings;
		$this->menus     = $menus;
		$this->mt        = $mt ? $mt : new \Tonguana\MachineTranslation\MachineTranslation();
		$this->coverage  = $coverage ? $coverage : new Coverage( $languages, $settings, $this->mt );
	}

	/**
	 * Registers admin hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		foreach ( array( 'add_language', 'update_languages', 'save_strings', 'save_menus', 'save_settings', 'save_mt', 'clear_mt_log' ) as $action ) {
			add_action( 'admin_post_tonguana_' . $action, array( $this, 'handle_' . $action ) );
		}
		add_action( 'admin_notices', array( $this, 'setup_notice' ) );
		add_action( 'wp_dashboard_setup', array( $this->coverage, 'add_dashboard_widget' ) );
	}

	/**
	 * Adds the menu page.
	 */
	public function add_menu(): void {
		add_menu_page(
			__( 'Languages', 'tonguana' ),
			__( 'Languages', 'tonguana' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-translation',
			81
		);
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query args.
	 */
	public static function url( string $tab = 'languages', array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Asks new installs to add their languages.
	 */
	public function setup_notice(): void {
		$screen = get_current_screen();
		if ( count( $this->languages->all() ) > 1 || ! current_user_can( self::CAPABILITY ) || ( $screen && 'toplevel_page_' . self::SLUG === $screen->id ) ) {
			return;
		}
		// Only on the Dashboard, Plugins and Tonguana's screens, until dismissed.
		if ( ! Notices::on_allowed_screen() || Notices::is_dismissed( 'setup' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a>%s</p></div>',
			esc_html__( 'Tonguana is active. Add the languages your site will be available in to get started.', 'tonguana' ),
			esc_url( self::url() ),
			esc_html__( 'Add languages', 'tonguana' ),
			Notices::dismiss_link( 'setup' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in dismiss_link().
		);
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tabs = array(
			'languages' => __( 'Languages', 'tonguana' ),
			'strings'   => __( 'Strings', 'tonguana' ),
			'menus'     => __( 'Menus', 'tonguana' ),
			'coverage'  => __( 'Coverage', 'tonguana' ),
			'mt'        => __( 'Machine translation', 'tonguana' ),
			'settings'  => __( 'Settings', 'tonguana' ),
		);
		/**
		 * Filters the tabs of Languages screen: key => label. A tab without a
		 * method of its own is rendered by the action
		 * tonguana_settings_tab_{key}.
		 *
		 * @param array<string, string> $tabs Tabs.
		 */
		$tabs = (array) apply_filters( 'tonguana_settings_tabs', $tabs );
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'languages'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'languages';

		echo '<div class="wrap"><h1>' . esc_html__( 'Languages', 'tonguana' ) . '</h1>';
		$this->render_notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( method_exists( $this, 'render_' . $tab ) ) {
			call_user_func( array( $this, 'render_' . $tab ) );
		} else {
			/**
			 * Renders a tab added with tonguana_settings_tabs.
			 */
			do_action( 'tonguana_settings_tab_' . $tab );
		}
		echo '</div>';
	}

	/**
	 * Languages tab.
	 */
	private function render_languages(): void {
		$default = $this->languages->default_language();
		echo '<h2>' . esc_html__( 'Site languages', 'tonguana' ) . '</h2>';
		if ( ! $this->languages->all() ) {
			echo '<p>' . esc_html__( 'No languages yet. Start with the language your existing content is written in: it becomes the default language, and all existing content is treated as written in it.', 'tonguana' ) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tonguana_update_languages' );
			echo '<input type="hidden" name="action" value="tonguana_update_languages" />';
			echo '<table class="widefat striped tonguana-table"><thead><tr>';
			foreach ( array( __( 'Default', 'tonguana' ), __( 'Language', 'tonguana' ), __( 'Native name', 'tonguana' ), __( 'Code', 'tonguana' ), __( 'Locale', 'tonguana' ), __( 'Right to left', 'tonguana' ), __( 'Order', 'tonguana' ), __( 'Remove', 'tonguana' ) ) as $heading ) {
				echo '<th scope="col">' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$position = 0;
			foreach ( $this->languages->all() as $code => $language ) {
				$is_default = $default && $default->code() === $code;
				$field      = 'languages[' . $code . ']';
				printf(
					'<tr><td><input type="radio" name="default" value="%1$s" %2$s aria-label="%3$s" /></td><td>%4$s</td><td><input type="text" name="%5$s[native_name]" value="%6$s" aria-label="%7$s" /></td><td><code>%1$s</code></td><td><input type="text" name="%5$s[locale]" value="%8$s" size="8" class="code" aria-label="%9$s" /></td><td><input type="checkbox" name="%5$s[rtl]" value="1" %10$s aria-label="%11$s" /></td><td><input type="number" name="%5$s[order]" value="%12$d" class="small-text" min="0" aria-label="%13$s" /></td><td>%14$s</td></tr>',
					esc_attr( $code ),
					checked( $is_default, true, false ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Make %s the default language', 'tonguana' ), $language->name() ) ),
					esc_html( $language->name() ),
					esc_attr( $field ),
					esc_attr( $language->native_name() ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Native name of %s', 'tonguana' ), $language->name() ) ),
					esc_attr( $language->locale() ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Locale of %s', 'tonguana' ), $language->name() ) ),
					checked( $language->is_rtl(), true, false ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( '%s is written right to left', 'tonguana' ), $language->name() ) ),
					(int) ++$position,
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Position of %s', 'tonguana' ), $language->name() ) ),
					$is_default ? '&mdash;' : sprintf(
						'<input type="checkbox" name="remove[]" value="%s" aria-label="%s" />',
						esc_attr( $code ),
						/* translators: %s: language name. */
						esc_attr( sprintf( __( 'Remove %s', 'tonguana' ), $language->name() ) )
					)
				);
			}//end foreach
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'Removing a language keeps its content; it just stops being shown on the site.', 'tonguana' ) . '</p>';
			submit_button( __( 'Save languages', 'tonguana' ) );
			echo '</form>';
		}//end if

		echo '<h2>' . esc_html__( 'Add a language', 'tonguana' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_add_language' );
		echo '<input type="hidden" name="action" value="tonguana_add_language" />';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="tonguana-preset">' . esc_html__( 'Language', 'tonguana' ) . '</label></th><td><select name="preset" id="tonguana-preset"><option value="">' . esc_html__( '— Choose a language —', 'tonguana' ) . '</option>';
		$site_locale = $this->languages->all() ? '' : get_locale();
		foreach ( LanguagePresets::all() as $locale => $preset ) {
			if ( $this->languages->exists( $preset['code'] ) ) {
				continue;
			}
			printf( '<option value="%s" %s>%s</option>', esc_attr( $locale ), selected( $locale, $site_locale, false ), esc_html( $preset['name'] . ' — ' . $preset['native_name'] ) );
		}
		echo '<option value="custom">' . esc_html__( 'Other (enter below)', 'tonguana' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Other language', 'tonguana' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Other language', 'tonguana' ) . '</legend>';
		printf( '<p><label>%s <input type="text" name="custom[name]" class="regular-text" /></label></p>', esc_html__( 'Name', 'tonguana' ) );
		printf( '<p><label>%s <input type="text" name="custom[native_name]" class="regular-text" /></label></p>', esc_html__( 'Native name', 'tonguana' ) );
		printf( '<p><label>%s <input type="text" name="custom[code]" class="small-text" placeholder="fr" /></label> <label>%s <input type="text" name="custom[locale]" size="8" class="code" placeholder="fr_FR" /></label> <label><input type="checkbox" name="custom[rtl]" value="1" /> %s</label></p>', esc_html__( 'Code', 'tonguana' ), esc_html__( 'Locale', 'tonguana' ), esc_html__( 'Right to left', 'tonguana' ) );
		echo '<p class="description">' . esc_html__( 'The code appears in URLs (example.com/fr/) and cannot be changed later.', 'tonguana' ) . '</p></fieldset></td></tr></table>';
		submit_button( __( 'Add language', 'tonguana' ), 'secondary' );
		echo '</form>';
	}

	/**
	 * Strings tab.
	 */
	private function render_strings(): void {
		$others = $this->non_default_languages();
		if ( ! $others ) {
			echo '<p>' . esc_html__( 'Add a second language to translate site strings.', 'tonguana' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Translations of the site title, tagline, and text registered by your theme or plugins. Leave a field empty to use the default language text.', 'tonguana' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_save_strings' );
		echo '<input type="hidden" name="action" value="tonguana_save_strings" />';
		$group = null;
		foreach ( $this->strings->registered() as $name => $string ) {
			if ( $group !== $string['group'] ) {
				if ( null !== $group ) {
					echo '</tbody></table>';
				}
				$group = $string['group'];
				echo '<h2>' . esc_html( $group ) . '</h2><table class="form-table" role="presentation"><tbody>';
			}
			echo '<tr><th scope="row">' . esc_html( $string['label'] ) . '<p class="description">' . esc_html( $string['default'] ) . '</p></th><td>';
			foreach ( $others as $code => $language ) {
				$id    = 'tonguana-string-' . $name . '-' . $code;
				$value = $this->strings->get( $name, $code );
				printf( '<p><label for="%1$s">%2$s</label><br />', esc_attr( $id ), esc_html( $language->name() ) );
				if ( $string['multiline'] ) {
					printf( '<textarea id="%1$s" name="strings[%2$s][%3$s]" rows="3" class="large-text" lang="%2$s" dir="%5$s">%4$s</textarea></p>', esc_attr( $id ), esc_attr( $code ), esc_attr( $name ), esc_textarea( $value ), $language->is_rtl() ? 'rtl' : 'ltr' );
				} else {
					printf( '<input type="text" id="%1$s" name="strings[%2$s][%3$s]" value="%4$s" class="regular-text" lang="%2$s" dir="%5$s" /></p>', esc_attr( $id ), esc_attr( $code ), esc_attr( $name ), esc_attr( $value ), $language->is_rtl() ? 'rtl' : 'ltr' );
				}
			}
			echo '</td></tr>';
		}//end foreach
		echo '</tbody></table>';
		submit_button( __( 'Save strings', 'tonguana' ) );
		echo '</form>';
	}

	/**
	 * Menus tab.
	 */
	private function render_menus(): void {
		$others = $this->non_default_languages();
		$block  = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
		echo '<p>' . esc_html__( 'Add a "Language switcher" item to any menu from Appearance → Menus (Custom Links URL: #tonguana-switcher), or use the Language switcher block.', 'tonguana' ) . '</p>';
		if ( $block ) {
			echo '<p>' . esc_html__( 'Block theme: translate each Navigation menu like a page (Appearance → Editor → Navigation, then the Language box). Each language then shows its own menu automatically.', 'tonguana' ) . '</p>';
		}
		$locations = get_registered_nav_menus();
		if ( ! $locations || ! $others ) {
			if ( ! $block ) {
				echo '<p>' . esc_html__( 'Your theme has no menu locations, or the site has only one language.', 'tonguana' ) . '</p>';
			}
			return;
		}
		$menus       = wp_get_nav_menus();
		$assignments = $this->menus->assignments();
		$defaults    = get_nav_menu_locations();
		echo '<h2>' . esc_html__( 'Menu for each language', 'tonguana' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_save_menus' );
		echo '<input type="hidden" name="action" value="tonguana_save_menus" />';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Location', 'tonguana' ) . '</th>';
		foreach ( $others as $language ) {
			echo '<th scope="col">' . esc_html( $language->name() ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $locations as $location => $description ) {
			$default_menu = isset( $defaults[ $location ] ) ? wp_get_nav_menu_object( $defaults[ $location ] ) : null;
			echo '<tr><th scope="row">' . esc_html( $description ) . '</th>';
			foreach ( $others as $code => $language ) {
				$current = isset( $assignments[ $code ][ $location ] ) ? (int) $assignments[ $code ][ $location ] : 0;
				printf(
					'<td><select name="menus[%s][%s]" aria-label="%s"><option value="0">%s</option>',
					esc_attr( $code ),
					esc_attr( $location ),
					/* translators: 1: menu location, 2: language name. */
					esc_attr( sprintf( __( '%1$s menu in %2$s', 'tonguana' ), $description, $language->name() ) ),
					/* translators: %s: menu name. */
					esc_html( $default_menu ? sprintf( __( 'Same as default (%s)', 'tonguana' ), $default_menu->name ) : __( 'Same as default', 'tonguana' ) )
				);
				foreach ( $menus as $menu ) {
					printf( '<option value="%d" %s>%s</option>', (int) $menu->term_id, selected( $current, (int) $menu->term_id, false ), esc_html( $menu->name ) );
				}
				echo '</select></td>';
			}
			echo '</tr>';
		}//end foreach
		echo '</tbody></table>';
		submit_button( __( 'Save menus', 'tonguana' ) );
		echo '</form>';
	}

	/**
	 * Coverage tab.
	 */
	private function render_coverage(): void {
		$this->coverage->render();
	}

	/**
	 * Machine translation tab.
	 */
	private function render_mt(): void {
		$settings  = $this->mt->settings();
		$providers = $this->mt->providers();
		$active    = $this->mt->active();
		echo '<p>' . esc_html__( 'Fill in translations automatically, one page or product at a time, from the Translate screen. You use your own account with the service, and pay it directly; Tonguana adds no fees or word limits.', 'tonguana' ) . '</p>';
		if ( '' !== $settings['provider'] && ! $active ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The chosen service is not ready yet: add its key below, or connect a provider under Settings → Connectors.', 'tonguana' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_save_mt' );
		echo '<input type="hidden" name="action" value="tonguana_save_mt" />';
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Service', 'tonguana' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Service', 'tonguana' ) . '</legend>';
		printf( '<p><label><input type="radio" name="provider" value="" %s /> %s</label></p>', checked( '', $settings['provider'], false ), esc_html__( 'None (translate by hand)', 'tonguana' ) );
		foreach ( $providers as $id => $provider ) {
			// Only the chosen service is asked whether it is ready: checking an
			// AI connector can contact its provider, and nothing is contacted
			// before the site owner chooses it.
			$ready = $id === $settings['provider'] && $provider->is_ready();
			printf(
				'<p><label><input type="radio" name="provider" value="%s" %s /> %s</label> %s</p>',
				esc_attr( $id ),
				checked( $id, $settings['provider'], false ),
				esc_html( $provider->label() ),
				$ready ? '<span class="tonguana-mt-ready">✓ ' . esc_html__( 'ready', 'tonguana' ) . '</span>' : ''
			);
		}
		echo '</fieldset></td></tr>';

		// WordPress AI connectors.
		echo '<tr><th scope="row"><label for="tonguana-mt-connector">' . esc_html__( 'WordPress AI provider', 'tonguana' ) . '</label></th><td>';
		if ( \Tonguana\MachineTranslation\WordPressAi::available() && function_exists( 'wp_get_connectors' ) ) {
			echo '<select name="connector" id="tonguana-mt-connector"><option value="">' . esc_html__( 'WordPress default', 'tonguana' ) . '</option>';
			foreach ( wp_get_connectors() as $connector_id => $connector ) {
				if ( 'ai_provider' !== ( $connector['type'] ?? '' ) ) {
					continue;
				}
				printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $connector_id ), selected( (string) $connector_id, $settings['connector'], false ), esc_html( (string) ( $connector['name'] ?? $connector_id ) ) );
			}
			echo '</select>';
			printf(
				'<p class="description">%s <a href="%s">%s</a></p>',
				esc_html__( 'Connect Anthropic (Claude), Google (Gemini), OpenAI or another provider with your own key in WordPress, then choose it here. With Anthropic, Claude Opus 5.5 is used.', 'tonguana' ),
				esc_url( admin_url( 'options-connectors.php' ) ),
				esc_html__( 'Settings → Connectors', 'tonguana' )
			);
		} else {
			echo '<p class="description">' . esc_html__( 'Needs WordPress 7.0 or later, with AI features enabled.', 'tonguana' ) . '</p>';
		}
		echo '</td></tr>';

		foreach ( array(
			'deepl_key'  => array( __( 'DeepL API key', 'tonguana' ), __( 'From your DeepL account (free or Pro). Free keys end in “:fx”.', 'tonguana' ) ),
			'google_key' => array( __( 'Google Cloud Translation API key', 'tonguana' ), __( 'A Google Cloud API key with the Cloud Translation API enabled.', 'tonguana' ) ),
		) as $field => $text ) {
			$saved = (string) $settings[ $field ];
			echo '<tr><th scope="row"><label for="tonguana-mt-' . esc_attr( $field ) . '">' . esc_html( $text[0] ) . '</label></th><td>';
			printf(
				'<input type="password" id="tonguana-mt-%1$s" name="%1$s" value="" class="regular-text" autocomplete="off" placeholder="%2$s" />',
				esc_attr( $field ),
				esc_attr( '' !== $saved ? sprintf( /* translators: %s: last characters of the saved key. */ __( 'Saved key ending in %s', 'tonguana' ), substr( $saved, -4 ) ) : '' )
			);
			if ( '' !== $saved ) {
				printf( ' <label><input type="checkbox" name="%s_clear" value="1" /> %s</label>', esc_attr( $field ), esc_html__( 'Remove', 'tonguana' ) );
			}
			echo '<p class="description">' . esc_html( $text[1] ) . ' ' . esc_html__( 'Leave empty to keep the saved key.', 'tonguana' ) . '</p></td></tr>';
		}
		echo '</table>';
		submit_button( __( 'Save', 'tonguana' ) );
		echo '</form>';
		$this->render_mt_log( $providers );
	}

	/**
	 * What was sent to machine translation services.
	 *
	 * @param array $providers Providers by id.
	 */
	private function render_mt_log( array $providers ): void {
		echo '<h2>' . esc_html__( 'Data sent to services', 'tonguana' ) . '</h2>';
		echo '<p>' . esc_html__( 'Nothing is sent anywhere until you choose a service above. After that, text is sent only when someone clicks "Translate automatically" (or runs the translate command): the passages of that one page that have no translation yet, and nothing about your visitors. Each request is listed here, without its text.', 'tonguana' ) . '</p>';
		$entries = $this->mt->log()->entries();
		if ( ! $entries ) {
			echo '<p><em>' . esc_html__( 'No requests yet.', 'tonguana' ) . '</em></p>';
			return;
		}
		echo '<table class="widefat striped tonguana-mt-log"><thead><tr>';
		foreach ( array( __( 'Date', 'tonguana' ), __( 'Service', 'tonguana' ), __( 'Languages', 'tonguana' ), __( 'Content', 'tonguana' ), __( 'Passages', 'tonguana' ), __( 'Characters', 'tonguana' ), __( 'By', 'tonguana' ), __( 'Result', 'tonguana' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $entries, 0, 50 ) as $entry ) {
			$object = '';
			if ( 'post' === ( $entry['object_type'] ?? '' ) && ! empty( $entry['object_id'] ) ) {
				$post   = get_post( (int) $entry['object_id'] );
				$link   = $post ? get_edit_post_link( $post->ID ) : '';
				$title  = $post ? get_the_title( $post ) : '';
				$title  = '' !== $title ? $title : '#' . (int) $entry['object_id'];
				$object = $link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( $title ) ) : esc_html( $title );
			}
			$user = ! empty( $entry['user'] ) ? get_userdata( (int) $entry['user'] ) : false;
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s → %s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] ) ),
				esc_html( isset( $providers[ $entry['provider'] ] ) ? $providers[ $entry['provider'] ]->label() : (string) $entry['provider'] ),
				esc_html( strtoupper( (string) $entry['from'] ) ),
				esc_html( strtoupper( (string) $entry['to'] ) ),
				$object ? $object : '&mdash;', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( number_format_i18n( (int) $entry['passages'] ) ),
				esc_html( number_format_i18n( (int) $entry['characters'] ) ),
				esc_html( $user ? $user->display_name : '—' ),
				! empty( $entry['ok'] ) ? esc_html__( 'Translated', 'tonguana' ) : esc_html__( 'Failed', 'tonguana' )
			);
		}//end foreach
		echo '</tbody></table>';
		/* translators: %d: number of requests kept. */
		echo '<p class="description">' . esc_html( sprintf( __( 'The latest %d requests are kept. Monthly totals stay on the Coverage tab after the list is cleared.', 'tonguana' ), \Tonguana\MachineTranslation\UsageLog::MAX_ENTRIES ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_clear_mt_log' );
		echo '<input type="hidden" name="action" value="tonguana_clear_mt_log" />';
		submit_button( __( 'Clear this list', 'tonguana' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Clears the list of requests sent to services.
	 */
	public function handle_clear_mt_log(): void {
		$this->verify( 'tonguana_clear_mt_log' );
		$this->mt->log()->clear();
		$this->back( 'mt', 'saved' );
	}

	/**
	 * Settings tab.
	 */
	private function render_settings(): void {
		$mode = $this->settings->get( 'url_mode' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tonguana_save_settings' );
		echo '<input type="hidden" name="action" value="tonguana_save_settings" />';
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Language in URLs', 'tonguana' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Language in URLs', 'tonguana' ) . '</legend>';
		printf( '<p><label><input type="radio" name="url_mode" value="%s" %s /> %s</label></p>', esc_attr( Settings::URL_DIRECTORY ), checked( Settings::URL_DIRECTORY, $mode, false ), esc_html__( 'Folder: example.com/fr/about/ (recommended)', 'tonguana' ) );
		printf( '<p><label><input type="radio" name="url_mode" value="%s" %s /> %s</label></p>', esc_attr( Settings::URL_QUERY ), checked( Settings::URL_QUERY, $mode, false ), esc_html__( 'Query: example.com/about/?lang=fr', 'tonguana' ) );
		echo '<p class="description">' . esc_html__( 'The default language never has a prefix, so existing URLs keep working. Without pretty permalinks the query form is always used.', 'tonguana' ) . '</p></fieldset></td></tr>';

		$chosen_types = (array) $this->settings->get( 'post_types' );
		$active_types = $this->settings->post_types();
		echo '<tr><th scope="row">' . esc_html__( 'Translate these content types', 'tonguana' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Content types', 'tonguana' ) . '</legend>';
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( 'attachment', 'wp_template', 'wp_template_part' ), true ) ) {
				continue;
			}
			printf( '<label><input type="checkbox" name="post_types[]" value="%s" %s /> %s</label><br />', esc_attr( $type->name ), checked( in_array( $type->name, $chosen_types ? $chosen_types : $active_types, true ), true, false ), esc_html( $type->labels->name ) );
		}
		echo '</fieldset></td></tr>';

		$chosen_tax = (array) $this->settings->get( 'taxonomies' );
		$active_tax = $this->settings->taxonomies();
		echo '<tr><th scope="row">' . esc_html__( 'Translate these taxonomies', 'tonguana' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Taxonomies', 'tonguana' ) . '</legend>';
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, array( 'nav_menu', 'post_format', 'wp_theme', 'wp_template_part_area' ), true ) ) {
				continue;
			}
			printf( '<label><input type="checkbox" name="taxonomies[]" value="%s" %s /> %s</label><br />', esc_attr( $taxonomy->name ), checked( in_array( $taxonomy->name, $chosen_tax ? $chosen_tax : $active_tax, true ), true, false ), esc_html( $taxonomy->labels->name ) );
		}
		echo '</fieldset></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Suggest the visitor’s language', 'tonguana' ) . '</th><td>';
		printf(
			'<label><input type="checkbox" name="suggest_language" value="1" %s /> %s</label><p class="description">%s</p>',
			checked( (bool) $this->settings->get( 'suggest_language' ), true, false ),
			esc_html__( 'Show a small, dismissible link to the page in the visitor’s browser language, when a translation exists.', 'tonguana' ),
			esc_html__( 'Visitors are never redirected, so search engines and shared links always get the page they asked for. No cookie is set.', 'tonguana' )
		);
		echo '</td></tr></table>';
		submit_button( __( 'Save settings', 'tonguana' ) );
		echo '</form>';
	}

	// ---------------------------------------------------------------------
	// Form handlers.
	// ---------------------------------------------------------------------

	/**
	 * Adds a language, then tries to install its WordPress language pack.
	 */
	public function handle_add_language(): void {
		$this->verify( 'tonguana_add_language' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$preset = isset( $_POST['preset'] ) ? sanitize_text_field( wp_unslash( $_POST['preset'] ) ) : '';
		$data   = 'custom' === $preset ? ( isset( $_POST['custom'] ) && is_array( $_POST['custom'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['custom'] ) ) : array() ) : LanguagePresets::get( $preset );
		// phpcs:enable
		if ( ! $data ) {
			$this->back( 'languages', 'choose' );
		}
		$language = Language::from_array( $data );
		if ( is_wp_error( $language ) ) {
			$this->back( 'languages', 'invalid', $language->get_error_message() );
		}
		$added = $this->languages->add( $language );
		if ( is_wp_error( $added ) ) {
			$this->back( 'languages', 'invalid', $added->get_error_message() );
		}
		$this->back( 'languages', $this->install_language_pack( $language->locale() ) ? 'added' : 'added_no_pack' );
	}

	/**
	 * Saves default, names, locales, direction, order and removals.
	 */
	public function handle_update_languages(): void {
		$this->verify( 'tonguana_update_languages' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$rows    = isset( $_POST['languages'] ) && is_array( $_POST['languages'] ) ? map_deep( wp_unslash( $_POST['languages'] ), 'sanitize_text_field' ) : array();
		$default = isset( $_POST['default'] ) ? sanitize_key( wp_unslash( $_POST['default'] ) ) : '';
		$remove  = isset( $_POST['remove'] ) && is_array( $_POST['remove'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['remove'] ) ) : array();
		// phpcs:enable

		$order = array();
		foreach ( $this->languages->all() as $code => $language ) {
			if ( isset( $rows[ $code ] ) && is_array( $rows[ $code ] ) ) {
				$row     = $rows[ $code ];
				$updated = Language::from_array(
					array(
						'code'        => $code,
						'locale'      => isset( $row['locale'] ) ? sanitize_text_field( $row['locale'] ) : $language->locale(),
						'name'        => $language->name(),
						'native_name' => isset( $row['native_name'] ) ? sanitize_text_field( $row['native_name'] ) : $language->native_name(),
						'rtl'         => ! empty( $row['rtl'] ),
					)
				);
				if ( is_wp_error( $updated ) ) {
					$this->back( 'languages', 'invalid', $updated->get_error_message() );
				}
				$this->languages->update( $updated );
				$order[ $code ] = isset( $row['order'] ) ? (int) $row['order'] : 0;
			}
		}
		asort( $order );
		$this->languages->reorder( array_keys( $order ) );
		if ( '' !== $default ) {
			$this->languages->set_default( $default );
		}
		foreach ( $remove as $code ) {
			$this->languages->remove( $code );
		}
		$this->back( 'languages', 'saved' );
	}

	/**
	 * Saves string translations.
	 */
	public function handle_save_strings(): void {
		$this->verify( 'tonguana_save_strings' );
		// Multi-line strings keep their line breaks; Strings::save() applies each string's own rule.
		$strings = isset( $_POST['strings'] ) && is_array( $_POST['strings'] ) ? map_deep( wp_unslash( $_POST['strings'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify().
		$this->strings->save( $strings );
		$this->back( 'strings', 'saved' );
	}

	/**
	 * Saves menu assignments.
	 */
	public function handle_save_menus(): void {
		$this->verify( 'tonguana_save_menus' );
		$menus = isset( $_POST['menus'] ) && is_array( $_POST['menus'] ) ? map_deep( wp_unslash( $_POST['menus'] ), 'absint' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify().
		$this->menus->save( $menus );
		$this->back( 'menus', 'saved' );
	}

	/**
	 * Saves machine translation settings.
	 */
	public function handle_save_mt(): void {
		$this->verify( 'tonguana_save_mt' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$values = array();
		foreach ( array( 'provider', 'connector', 'deepl_key', 'google_key', 'deepl_key_clear', 'google_key_clear' ) as $field ) {
			if ( isset( $_POST[ $field ] ) ) {
				$values[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
		}
		// phpcs:enable
		$this->mt->save( $values );
		$this->back( 'mt', 'saved' );
	}

	/**
	 * Saves settings.
	 */
	public function handle_save_settings(): void {
		$this->verify( 'tonguana_save_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$this->settings->update(
			array(
				'url_mode'         => isset( $_POST['url_mode'] ) ? sanitize_key( wp_unslash( $_POST['url_mode'] ) ) : Settings::URL_DIRECTORY,
				'post_types'       => isset( $_POST['post_types'] ) && is_array( $_POST['post_types'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['post_types'] ) ) : array( '__none__' ),
				'taxonomies'       => isset( $_POST['taxonomies'] ) && is_array( $_POST['taxonomies'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['taxonomies'] ) ) : array( '__none__' ),
				'suggest_language' => ! empty( $_POST['suggest_language'] ),
			)
		);
		// phpcs:enable
		$this->back( 'settings', 'saved' );
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	/**
	 * Checks capability and nonce, or stops.
	 *
	 * @param string $action Nonce action.
	 */
	private function verify( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage languages.', 'tonguana' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirects back to a tab with a notice, and stops.
	 *
	 * @param string $tab     Tab.
	 * @param string $notice  Notice code.
	 * @param string $message Optional message.
	 */
	private function back( string $tab, string $notice, string $message = '' ): void {
		// The message is kept for this user, not passed in the address.
		if ( '' !== $message ) {
			set_transient( self::message_key(), $message, MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( $tab, array( 'tonguana_notice' => $notice ) ) );
		exit;
	}

	/**
	 * Transient holding the current user's last message.
	 */
	private static function message_key(): string {
		return 'tonguana_settings_msg_' . get_current_user_id();
	}

	/**
	 * Prints the notice passed back by a handler.
	 */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$code = isset( $_GET['tonguana_notice'] ) ? sanitize_key( wp_unslash( $_GET['tonguana_notice'] ) ) : '';
		// phpcs:enable
		$message = (string) get_transient( self::message_key() );
		delete_transient( self::message_key() );
		$notices = array(
			'saved'         => array( 'success', __( 'Saved.', 'tonguana' ) ),
			'added'         => array( 'success', __( 'Language added, with its WordPress translations.', 'tonguana' ) ),
			'added_no_pack' => array( 'warning', __( 'Language added. Its WordPress translation files could not be installed automatically; install them from Dashboard → Updates, or WordPress text will show in the default language.', 'tonguana' ) ),
			'choose'        => array( 'error', __( 'Choose a language, or select "Other" and fill in its details.', 'tonguana' ) ),
			'invalid'       => array( 'error', '' !== $message ? $message : __( 'That language could not be added.', 'tonguana' ) ),
		);
		if ( isset( $notices[ $code ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notices[ $code ][0] ), esc_html( $notices[ $code ][1] ) );
		}
	}

	/**
	 * Installs the core language pack for a locale, if needed and possible.
	 *
	 * @param string $locale Locale.
	 * @return bool Whether the pack is available afterwards.
	 */
	private function install_language_pack( string $locale ): bool {
		if ( 'en_US' === $locale || in_array( $locale, get_available_languages(), true ) ) {
			return true;
		}
		/**
		 * Filters whether adding a language downloads its WordPress language pack.
		 *
		 * @param bool   $install Whether to install. Default true.
		 * @param string $locale  Locale.
		 */
		if ( ! apply_filters( 'tonguana_install_language_packs', true, $locale ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		if ( ! wp_can_install_language_pack() ) {
			return false;
		}
		return false !== wp_download_language_pack( $locale );
	}

	/**
	 * Languages other than the default.
	 *
	 * @return Language[]
	 */
	private function non_default_languages(): array {
		$default = $this->languages->default_language();
		$all     = $this->languages->all();
		if ( $default ) {
			unset( $all[ $default->code() ] );
		}
		return $all;
	}
}
