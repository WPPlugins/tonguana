<?php
/**
 * Plugin service container and bootstrap.
 *
 * @package Tonguana
 */

namespace Tonguana;

use Tonguana\Admin\NavMenusAdmin;
use Tonguana\Admin\PostsAdmin;
use Tonguana\Admin\SettingsPage;
use Tonguana\Admin\TermsAdmin;
use Tonguana\Compat\WooCommerce;
use Tonguana\Content\Menus;
use Tonguana\Content\Strings;
use Tonguana\Content\ContentLanguage;
use Tonguana\Frontend\Alternates;
use Tonguana\Frontend\Hreflang;
use Tonguana\Frontend\Switcher;
use Tonguana\Install\Installer;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Query\QueryFilter;
use Tonguana\Routing\LanguageContext;
use Tonguana\Routing\Links;
use Tonguana\Routing\Locale;
use Tonguana\Routing\RequestRouter;
use Tonguana\Routing\UrlBuilder;
use Tonguana\Translation\CachePrimer;
use Tonguana\Translation\Cleanup;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the plugin's shared services and registers their hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Language registry.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Translation repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Language of the current request.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * URL builder.
	 *
	 * @var UrlBuilder
	 */
	private $urls;

	/**
	 * Request router.
	 *
	 * @var RequestRouter
	 */
	private $router;

	/**
	 * Language versions of the current page.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Elementor integration.
	 *
	 * @var \Tonguana\Compat\Elementor\Elementor|null
	 */
	private $elementor = null;

	/**
	 * Beaver Builder integration.
	 *
	 * @var \Tonguana\Compat\BeaverBuilder\BeaverBuilder|null
	 */
	private $beaver = null;

	/**
	 * Bricks integration.
	 *
	 * @var \Tonguana\Compat\Bricks\Bricks|null
	 */
	private $bricks = null;

	/**
	 * Divi integration.
	 *
	 * @var \Tonguana\Compat\Divi\Divi|null
	 */
	private $divi = null;

	/**
	 * Language switcher.
	 *
	 * @var Switcher
	 */
	private $switcher;

	/**
	 * Site string translations.
	 *
	 * @var Strings
	 */
	private $strings;

	/**
	 * Menus per language.
	 *
	 * @var Menus
	 */
	private $menus;

	/**
	 * Machine translation.
	 *
	 * @var \Tonguana\MachineTranslation\MachineTranslation
	 */
	private $mt;

	/**
	 * Passage-by-passage translator.
	 *
	 * @var \Tonguana\Translation\Translator
	 */
	private $translator;

	/**
	 * WooCommerce integration.
	 *
	 * @var \Tonguana\WooCommerce\Integration
	 */
	private $woocommerce;

	/**
	 * Returns the shared instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Builds the services.
	 */
	private function __construct() {
		global $wpdb;
		$this->languages    = new LanguageRegistry();
		$this->translations = new TranslationRepository( $wpdb, $this->languages );
		$this->settings     = new Settings();
		$this->context      = new LanguageContext( $this->languages );
		$this->urls         = new UrlBuilder( $this->languages, $this->settings );
		$this->router       = new RequestRouter( $this->languages, $this->settings, $this->context, $this->urls, $this->translations );
		$this->alternates   = new Alternates( $this->languages, $this->settings, $this->context, $this->urls, $this->translations );
		$this->switcher     = new Switcher( $this->alternates, $this->context, $this->translations );
		$this->strings      = new Strings( $this->languages, $this->context );
		$this->menus        = new Menus( $this->languages, $this->context, $this->translations );
		$this->woocommerce  = new \Tonguana\WooCommerce\Integration();
		$this->mt           = new \Tonguana\MachineTranslation\MachineTranslation();
		$this->translator   = new \Tonguana\Translation\Translator( $this->languages, $this->translations, $this->settings, new \Tonguana\Translation\Segmenter(), $this->mt );
	}

	/**
	 * Registers all hooks. Safe to call more than once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		Installer::register_hooks();
		( new CachePrimer( $this->translations ) )->register_hooks();
		( new Cleanup( $this->translations ) )->register_hooks();
		( new WooCommerce() )->register_hooks();
		( new \Tonguana\Compat\PageCache( $this->settings ) )->register_hooks();

		$this->router->register_hooks();
		( new Links( $this->languages, $this->settings, $this->context, $this->urls, $this->translations ) )->register_hooks();
		( new Locale( $this->context ) )->register_hooks();
		( new QueryFilter( $this->languages, $this->settings, $this->context, $this->translations ) )->register_hooks();
		( new \Tonguana\Frontend\RestLanguage( $this->context ) )->register_hooks();
		( new \Tonguana\Rest\RestApi( $this->languages, $this->settings, $this->translations, $this->alternates ) )->register_hooks();
		( new ContentLanguage( $this->languages, $this->settings, $this->translations ) )->register_hooks();
		( new \Tonguana\Content\MetaFields( $this->translations, $this->settings ) )->register_hooks();
		$this->elementor = new \Tonguana\Compat\Elementor\Elementor( $this->translations, $this->settings, $this->languages, $this->context );
		$this->elementor->register_hooks();
		$this->beaver = new \Tonguana\Compat\BeaverBuilder\BeaverBuilder( $this->translations, $this->settings );
		$this->beaver->register_hooks();
		$this->bricks = new \Tonguana\Compat\Bricks\Bricks( $this->translations, $this->settings, $this->context );
		$this->bricks->register_hooks();
		$this->divi = new \Tonguana\Compat\Divi\Divi( $this->translations, $this->settings );
		$this->divi->register_hooks();
		$hreflang = new Hreflang( $this->alternates, $this->languages );
		$hreflang->register_hooks();
		( new \Tonguana\Seo\Sitemaps( $this->alternates, $hreflang, $this->settings ) )->register_hooks();
		( new \Tonguana\Frontend\LanguageSuggestion( $this->alternates, $this->settings ) )->register_hooks();
		$this->switcher->register_hooks();
		$this->strings->register_hooks();
		$this->menus->register_hooks();
		$this->woocommerce->register_hooks();

		$this->translator->register_hooks();
		// The tonguana_translate_post capability, also checked outside the admin (REST, other plugins).
		add_filter( 'map_meta_cap', array( \Tonguana\Admin\TranslationEditor::class, 'map_translate_cap' ), 10, 4 );

		if ( is_admin() ) {
			( new SettingsPage( $this->languages, $this->settings, $this->strings, $this->menus, null, $this->mt ) )->register_hooks();
			( new \Tonguana\Admin\TranslationEditor( $this->languages, $this->settings, $this->translator, $this->mt ) )->register_hooks();
			( new \Tonguana\Admin\Privacy( $this->mt ) )->register_hooks();
			( new \Tonguana\Accessibility\Report( $this->languages, $this->alternates, $this->translations ) )->register_hooks();
			( new PostsAdmin( $this->languages, $this->settings, $this->translations ) )->register_hooks();
			\Tonguana\Admin\Notices::register_hooks();
			( new TermsAdmin( $this->languages, $this->settings, $this->translations ) )->register_hooks();
			( new NavMenusAdmin() )->register_hooks();
			( new \Tonguana\Migration\ImportScreen( $this->migrator() ) )->register_hooks();
		}

		/**
		 * Fires after the plugin has registered its core services.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'tonguana_loaded', $this );
	}

	/**
	 * Divi integration (starts only when Divi is active).
	 */
	public function divi(): ?\Tonguana\Compat\Divi\Divi {
		return $this->divi;
	}

	/**
	 * Bricks integration (starts only when the Bricks theme is active).
	 */
	public function bricks(): ?\Tonguana\Compat\Bricks\Bricks {
		return $this->bricks;
	}

	/**
	 * Beaver Builder integration (starts only when Beaver Builder is active).
	 */
	public function beaver_builder(): ?\Tonguana\Compat\BeaverBuilder\BeaverBuilder {
		return $this->beaver;
	}

	/**
	 * Elementor integration (starts only when Elementor loads).
	 */
	public function elementor(): ?\Tonguana\Compat\Elementor\Elementor {
		return $this->elementor;
	}

	/**
	 * Importer for other multilingual plugins' data.
	 */
	public function migrator(): \Tonguana\Migration\Migrator {
		return new \Tonguana\Migration\Migrator( $this->languages, $this->settings, $this->translations, $this->strings, $this->menus );
	}

	/**
	 * Language registry.
	 */
	public function languages(): LanguageRegistry {
		return $this->languages;
	}

	/**
	 * Translation repository.
	 */
	public function translations(): TranslationRepository {
		return $this->translations;
	}

	/**
	 * Settings.
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Language of the current request.
	 */
	public function context(): LanguageContext {
		return $this->context;
	}

	/**
	 * URL builder.
	 */
	public function urls(): UrlBuilder {
		return $this->urls;
	}

	/**
	 * Request router.
	 */
	public function router(): RequestRouter {
		return $this->router;
	}

	/**
	 * Language versions of the current page.
	 */
	public function alternates(): Alternates {
		return $this->alternates;
	}

	/**
	 * Language switcher.
	 */
	public function switcher(): Switcher {
		return $this->switcher;
	}

	/**
	 * Site string translations.
	 */
	public function strings(): Strings {
		return $this->strings;
	}

	/**
	 * Menus per language.
	 */
	public function menus(): Menus {
		return $this->menus;
	}

	/**
	 * Machine translation.
	 */
	public function mt(): \Tonguana\MachineTranslation\MachineTranslation {
		return $this->mt;
	}

	/**
	 * Passage-by-passage translator.
	 */
	public function translator(): \Tonguana\Translation\Translator {
		return $this->translator;
	}

	/**
	 * WooCommerce integration (its services exist once WooCommerce has loaded).
	 */
	public function woocommerce(): \Tonguana\WooCommerce\Integration {
		return $this->woocommerce;
	}
}
