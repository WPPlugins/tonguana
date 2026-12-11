<?php
/**
 * One-click translations of the WooCommerce pages.
 *
 * @package Tonguana
 */

namespace Tonguana\WooCommerce;

use Tonguana\Admin\SettingsPage;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * On the Languages screen, lists WooCommerce pages (shop, cart, checkout,
 * my account, terms) that have no translation yet, with a button that
 * creates them all. Each copy keeps the original's content (so the cart and
 * checkout blocks or shortcodes come along) and slug: the shop page's slug
 * is what WooCommerce's product archive is routed by, so it must stay the
 * same in every language. Titles and other slugs can be translated afterwards.
 */
final class PagesAdmin {

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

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
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->translations = $translations;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_tonguana_wc_pages', array( $this, 'handle' ) );
	}

	/**
	 * WooCommerce pages missing a translation: array of [ page id, language code ].
	 *
	 * @return array<int, array{0: int, 1: string}>
	 */
	public function missing(): array {
		$missing = array();
		$default = $this->languages->default_language();
		foreach ( Shop::PAGES as $page ) {
			$id = (int) get_option( 'woocommerce_' . $page . '_page_id' );
			if ( $id <= 0 || 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			$translations = $this->translations->get_translations( TranslationRepository::TYPE_POST, $id );
			foreach ( $this->languages->codes() as $code ) {
				$own = $translations ? array_search( $id, $translations, true ) : ( $default ? $default->code() : '' );
				if ( $code !== $own && ! isset( $translations[ $code ] ) ) {
					$missing[] = array( $id, $code );
				}
			}
		}
		return $missing;
	}

	/**
	 * Creates every missing translation.
	 *
	 * @return int Number of pages created.
	 */
	public function create_missing(): int {
		$created = 0;
		$default = $this->languages->default_language();
		foreach ( $this->missing() as list( $id, $code ) ) {
			$source = get_post( $id );
			if ( ! $source ) {
				continue;
			}
			if ( $default && ! $this->translations->get_language( TranslationRepository::TYPE_POST, $id ) ) {
				$this->translations->set_language( TranslationRepository::TYPE_POST, $id, $default->code() );
			}
			$copy = wp_insert_post(
				wp_slash(
					array(
						'post_type'      => 'page',
						'post_status'    => 'publish',
						'post_title'     => $source->post_title,
						'post_content'   => $source->post_content,
						'post_parent'    => $source->post_parent,
						'comment_status' => 'closed',
					)
				),
				true
			);
			if ( is_wp_error( $copy ) ) {
				continue;
			}
			$this->translations->set_language( TranslationRepository::TYPE_POST, (int) $copy, $code );
			$this->translations->link( TranslationRepository::TYPE_POST, $id, (int) $copy );
			// Same slug as the original (allowed across languages).
			wp_update_post(
				array(
					'ID'        => (int) $copy,
					'post_name' => $source->post_name,
				)
			);
			++$created;
		}//end foreach
		return $created;
	}

	/**
	 * Shows the notice on the Languages screen.
	 */
	public function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'toplevel_page_' . SettingsPage::SLUG !== $screen->id || ! current_user_can( SettingsPage::CAPABILITY ) || count( $this->languages->all() ) < 2 ) {
			return;
		}
		$count = count( $this->missing() );
		if ( ! $count ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		/* translators: %d: number of pages. */
		echo esc_html( sprintf( _n( 'WooCommerce: %d shop page (cart, checkout, my account…) has no translation yet, so shoppers would see it in the default language.', 'WooCommerce: %d shop pages (cart, checkout, my account…) have no translation yet, so shoppers would see them in the default language.', $count, 'tonguana' ), $count ) );
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tonguana_wc_pages" />';
		wp_nonce_field( 'tonguana_wc_pages' );
		submit_button( __( 'Create the missing translations', 'tonguana' ), 'secondary', 'submit', false );
		echo '</form><p></p></div>';
	}

	/**
	 * Handles the button.
	 */
	public function handle(): void {
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage languages.', 'tonguana' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tonguana_wc_pages' );
		$this->create_missing();
		wp_safe_redirect( SettingsPage::url( 'languages', array( 'tonguana_notice' => 'saved' ) ) );
		exit;
	}
}
