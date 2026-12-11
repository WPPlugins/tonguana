<?php
/**
 * Language switcher: block, shortcode, menu item and template function.
 *
 * @package Tonguana
 */

namespace Tonguana\Frontend;

use Tonguana\Routing\LanguageContext;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the language switcher.
 *
 * Accessibility: a labelled <nav> landmark; each link carries lang and
 * hreflang so screen readers pronounce the language names correctly; the
 * current language has aria-current; names are always shown as text (flags
 * alone do not identify a language). The dropdown is a <details> element, so
 * it works by keyboard and without JavaScript.
 */
final class Switcher {

	const MENU_PLACEHOLDER = '#tonguana-switcher';

	/**
	 * Alternates.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Request language.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param Alternates            $alternates   Alternates.
	 * @param LanguageContext       $context      Request language.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( Alternates $alternates, LanguageContext $context, TranslationRepository $translations ) {
		$this->alternates   = $alternates;
		$this->context      = $context;
		$this->translations = $translations;
	}

	/**
	 * Registers the block, shortcode and menu integration.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_block' ) );
		add_shortcode( 'tonguana_switcher', array( $this, 'shortcode' ) );
		add_filter( 'wp_nav_menu_objects', array( $this, 'expand_menu_item' ), 10, 1 );
	}

	/**
	 * Default display options.
	 */
	public static function defaults(): array {
		return array(
			'style'                       => 'list',
			// list | dropdown.
							'display'     => 'native',
			// native | name | code.
							'hideCurrent' => false,
			'hideUntranslated'            => false,
		);
	}

	/**
	 * Registers the dynamic block (editor script is plain JS, no build step).
	 */
	public function register_block(): void {
		$this->register_style();
		wp_register_script(
			'tonguana-switcher-editor',
			plugins_url( 'assets/js/switcher-block.js', TONGUANA_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
			TONGUANA_VERSION,
			true
		);
		wp_set_script_translations( 'tonguana-switcher-editor', 'tonguana' );
		register_block_type(
			'tonguana/switcher',
			array(
				'api_version'     => 3,
				'title'           => __( 'Language switcher', 'tonguana' ),
				'category'        => 'widgets',
				'icon'            => 'translation',
				'editor_script'   => 'tonguana-switcher-editor',
				'style'           => 'tonguana-switcher',
				'attributes'      => array(
					'style'            => array(
						'type'    => 'string',
						'enum'    => array( 'list', 'dropdown' ),
						'default' => 'list',
					),
					'display'          => array(
						'type'    => 'string',
						'enum'    => array( 'native', 'name', 'code' ),
						'default' => 'native',
					),
					'hideCurrent'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'hideUntranslated' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'supports'        => array(
					'align'      => true,
					'spacing'    => array(
						'margin'  => true,
						'padding' => true,
					),
					'typography' => array( 'fontSize' => true ),
					'color'      => array(
						'text'       => true,
						'background' => true,
						'link'       => true,
					),
				),
				'render_callback' => array( $this, 'render_block' ),
			)
		);
	}

	/**
	 * Registers the small stylesheet (only enqueued where a switcher renders).
	 */
	public function register_style(): void {
		wp_register_style( 'tonguana-switcher', plugins_url( 'assets/css/switcher.css', TONGUANA_FILE ), array(), TONGUANA_VERSION );
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 */
	public function render_block( $attributes ): string {
		$wrapper = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes() : '';
		$preview = $this->editor_preview_language();
		if ( null === $preview ) {
			return $this->render( is_array( $attributes ) ? $attributes : array(), $wrapper );
		}
		// In the editor preview, mark the edited post's language as current.
		$previous = $this->context->is_explicit() ? $this->context->current_code() : null;
		$this->context->set_requested( $preview );
		$html = $this->render( is_array( $attributes ) ? $attributes : array(), $wrapper );
		$this->context->set_requested( $previous );
		return $html;
	}

	/**
	 * Language of the post being edited, when the block editor asks the REST
	 * API for a preview (/wp/v2/block-renderer/...?post_id=123).
	 */
	private function editor_preview_language(): ?string {
		$is_rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_serving_rest_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview; REST checks permissions.
		$post_id = $is_rest && isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		return $this->translations->get_language( TranslationRepository::TYPE_POST, $post_id );
	}

	/**
	 * [tonguana_switcher style="dropdown" display="code" hide_current="1" hide_untranslated="1"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 */
	public function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'style'             => 'list',
				'display'           => 'native',
				'hide_current'      => '',
				'hide_untranslated' => '',
			),
			$atts,
			'tonguana_switcher'
		);
		wp_enqueue_style( 'tonguana-switcher' );
		return $this->render(
			array(
				'style'            => $atts['style'],
				'display'          => $atts['display'],
				'hideCurrent'      => (bool) $atts['hide_current'],
				'hideUntranslated' => (bool) $atts['hide_untranslated'],
			)
		);
	}

	/**
	 * Renders the switcher HTML.
	 *
	 * @param array  $options Options (see defaults()).
	 * @param string $wrapper Extra wrapper attributes (from the block editor).
	 */
	public function render( array $options = array(), string $wrapper = '' ): string {
		$options = array_merge( self::defaults(), $options );
		$entries = $this->entries( $options );
		if ( count( $entries ) < ( $options['hideCurrent'] ? 1 : 2 ) ) {
			return '';
		}

		$current = null;
		$items   = '';
		foreach ( $entries as $entry ) {
			if ( $entry['current'] ) {
				$current = $entry;
			}
			$items .= sprintf(
				'<li class="tonguana-switcher__item%1$s"><a class="tonguana-switcher__link" href="%2$s" hreflang="%3$s" lang="%3$s"%4$s>%5$s</a></li>',
				$entry['current'] ? ' is-current' : '',
				esc_url( $entry['url'] ),
				esc_attr( Hreflang::hreflang_code( $entry['language']->code() ) ),
				$entry['current'] ? ' aria-current="true"' : '',
				esc_html( $this->label( $entry, (string) $options['display'] ) )
			);
		}

		$label = esc_attr__( 'Language', 'tonguana' );
		$attrs = '' !== $wrapper ? ' ' . $wrapper : '';
		$class = 'tonguana-switcher tonguana-switcher--' . ( 'dropdown' === $options['style'] ? 'dropdown' : 'list' );
		$attrs = false !== strpos( $attrs, 'class="' ) ? str_replace( 'class="', 'class="' . $class . ' ', $attrs ) : ' class="' . $class . '"' . $attrs;

		if ( 'dropdown' === $options['style'] ) {
			$summary = $current ? $this->label( $current, (string) $options['display'] ) : __( 'Language', 'tonguana' );
			return sprintf(
				'<nav%1$s aria-label="%2$s"><details class="tonguana-switcher__details"><summary class="tonguana-switcher__summary">%3$s</summary><ul class="tonguana-switcher__list">%4$s</ul></details></nav>',
				$attrs,
				$label,
				esc_html( $summary ),
				$items
			);
		}
		return sprintf( '<nav%1$s aria-label="%2$s"><ul class="tonguana-switcher__list">%3$s</ul></nav>', $attrs, $label, $items );
	}

	/**
	 * Turns a "Language switcher" menu item (URL #tonguana-switcher)
	 * into one menu item per language.
	 *
	 * @param array $items Menu item objects.
	 * @return array
	 */
	public function expand_menu_item( $items ) {
		if ( ! is_array( $items ) ) {
			return $items;
		}
		$expanded = array();
		$order    = 0;
		foreach ( $items as $item ) {
			if ( ! isset( $item->url ) || self::MENU_PLACEHOLDER !== $item->url ) {
				$item->menu_order = ++$order;
				$expanded[]       = $item;
				continue;
			}
			foreach ( $this->entries( self::defaults() ) as $entry ) {
				$clone             = clone $item;
				$clone->ID         = (int) $item->ID * 100 + count( $expanded );
				$clone->db_id      = $clone->ID;
				$clone->title      = $this->label( $entry, 'native' );
				$clone->url        = $entry['url'];
				$clone->attr_title = $entry['language']->name();
				$clone->xfn        = '';
				$clone->menu_order = ++$order;
				$clone->classes    = array_merge( (array) $item->classes, array( 'tonguana-switcher__menu-item', 'lang-' . $entry['language']->code() ), $entry['current'] ? array( 'current-lang' ) : array() );
				$expanded[]        = $clone;
			}
		}
		return $expanded;
	}

	/**
	 * Entries to show, after hide options.
	 *
	 * @param array $options Options.
	 * @return array
	 */
	private function entries( array $options ): array {
		$entries = array();
		foreach ( $this->alternates->all() as $entry ) {
			if ( ( $options['hideCurrent'] && $entry['current'] ) || ( $options['hideUntranslated'] && ! $entry['translated'] && ! $entry['current'] ) ) {
				continue;
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	/**
	 * Visible label for an entry.
	 *
	 * @param array  $entry   Entry.
	 * @param string $display native | name | code.
	 */
	private function label( array $entry, string $display ): string {
		if ( 'code' === $display ) {
			return strtoupper( $entry['language']->code() );
		}
		return 'name' === $display ? $entry['language']->name() : $entry['language']->native_name();
	}
}
