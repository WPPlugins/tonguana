<?php
/**
 * Side-by-side translation screen.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

use Tonguana\Language\LanguageRegistry;
use Tonguana\MachineTranslation\MachineTranslation;
use Tonguana\Settings;
use Tonguana\Translation\Segmenter;
use Tonguana\Translation\Translator;

defined( 'ABSPATH' ) || exit;

/**
 * Languages → Translate: the source on the left, the translation on the
 * right, one passage per row. Changed and untranslated passages are
 * highlighted, and one button fills them with machine translation.
 *
 * Reached from the "Translate" row action on post lists and from the
 * editor's Language box.
 */
final class TranslationEditor {

	const SLUG = 'tonguana-translate';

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
	 * Translator.
	 *
	 * @var Translator
	 */
	private $translator;

	/**
	 * Machine translation.
	 *
	 * @var MachineTranslation
	 */
	private $mt;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry   $languages  Languages.
	 * @param Settings           $settings   Settings.
	 * @param Translator         $translator Translator.
	 * @param MachineTranslation $mt         Machine translation.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, Translator $translator, MachineTranslation $mt ) {
		$this->languages  = $languages;
		$this->settings   = $settings;
		$this->translator = $translator;
		$this->mt         = $mt;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_tonguana_save_translation', array( $this, 'handle_save' ) );
		add_action( 'admin_post_tonguana_machine_translate', array( $this, 'handle_machine_translate' ) );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	/**
	 * Registers the screen under Languages.
	 */
	public function add_page(): void {
		// A hidden page (no parent): reached from links, not from the menu.
		$hook = add_submenu_page( '', __( 'Translate', 'tonguana' ), __( 'Translate', 'tonguana' ), 'edit_posts', self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			// Hidden pages get no title from the menu; give the admin header one.
			add_action(
				'load-' . $hook,
				static function () {
					$GLOBALS['title'] = __( 'Translate', 'tonguana' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin page title.
				}
			);
			add_action( 'load-' . $hook, static fn() => add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_styles' ) ) );
		}
	}

	/**
	 * URL of the screen for a post and a language.
	 *
	 * @param int    $post_id Source post.
	 * @param string $lang    Target language.
	 */
	public static function url( int $post_id, string $lang ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'post' => $post_id,
				'lang' => $lang,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The "tonguana_translate_post" capability: may the user translate a post
	 * into a language on the side-by-side screen? Arguments: source post id,
	 * language code. By default it needs edit rights on the original and on
	 * the translation, if there is one. Tonguana Pro's translator role
	 * narrows or widens this with the same filter.
	 *
	 * @param string[] $caps    Primitive capabilities.
	 * @param string   $cap     Capability checked.
	 * @param int      $user_id User.
	 * @param array    $args    Source post id, language.
	 * @return string[]
	 */
	public static function map_translate_cap( $caps, $cap, $user_id, $args ) {
		if ( 'tonguana_translate_post' !== $cap ) {
			return $caps;
		}
		$source = isset( $args[0] ) ? (int) $args[0] : 0;
		$lang   = isset( $args[1] ) ? (string) $args[1] : '';
		if ( ! $source || ! user_can( (int) $user_id, 'edit_post', $source ) ) {
			return array( 'do_not_allow' );
		}
		$target = '' !== $lang ? \Tonguana\Plugin::instance()->translations()->get_translation( 'post', $source, $lang ) : null;
		if ( $target && ! user_can( (int) $user_id, 'edit_post', $target ) ) {
			return array( 'do_not_allow' );
		}
		return array( 'exist' );
	}

	/**
	 * "Translate: FR · DE" row action on post lists.
	 *
	 * @param array    $actions Row actions.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status || ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return $actions;
		}
		$own   = $this->translator->language_of( $post->ID );
		$links = array();
		foreach ( $this->languages->all() as $code => $language ) {
			if ( $code === $own || ! current_user_can( 'tonguana_translate_post', $post->ID, $code ) ) {
				continue;
			}
			$target  = $this->translator->target( $post->ID, $code );
			$stale   = $target ? $this->translator->outdated( $target ) : 0;
			$links[] = sprintf(
				'<a href="%s" aria-label="%s">%s%s</a>',
				esc_url( self::url( $post->ID, $code ) ),
				/* translators: %s: language name. */
				esc_attr( sprintf( __( 'Translate into %s side by side', 'tonguana' ), $language->name() ) ),
				esc_html( strtoupper( $code ) ),
				$stale ? ' <span class="tonguana-stale" title="' . esc_attr( sprintf( /* translators: %d: number of passages. */ _n( '%d passage changed since it was translated', '%d passages changed since they were translated', $stale, 'tonguana' ), $stale ) ) . '">⚠</span>' : ''
			);
		}
		if ( $links ) {
			$actions['tonguana_translate'] = esc_html__( 'Translate:', 'tonguana' ) . ' ' . implode( ' · ', $links );
		}
		return $actions;
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$source = isset( $_GET['post'] ) ? get_post( absint( $_GET['post'] ) ) : null;
		$lang   = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
		// phpcs:enable
		$error = $this->check( $source, $lang );
		echo '<div class="wrap tonguana-translate">';
		if ( is_wp_error( $error ) ) {
			echo '<h1>' . esc_html__( 'Translate', 'tonguana' ) . '</h1><div class="notice notice-error"><p>' . esc_html( $error->get_error_message() ) . '</p></div></div>';
			return;
		}
		$from     = $this->languages->get( $this->translator->language_of( $source->ID ) );
		$to       = $this->languages->get( $lang );
		$target   = $this->translator->target( $source->ID, $lang );
		$status   = $this->translator->status( $source, $target );
		$total    = count( $status['segments'] );
		$done     = $total - count( $status['missing'] );
		$provider = $this->mt->active();

		/* translators: %s: post title. */
		echo '<h1>' . esc_html( sprintf( __( 'Translate “%s”', 'tonguana' ), get_the_title( $source ) ) ) . '</h1>';
		$this->notice();
		echo '<p class="tonguana-translate__meta">';
		/* translators: 1: source language, 2: target language. */
		echo esc_html( sprintf( __( '%1$s → %2$s', 'tonguana' ), $from ? $from->name() : '', $to->name() ) ) . ' &middot; ';
		/* translators: 1: translated passages, 2: all passages. */
		echo '<strong>' . esc_html( sprintf( __( '%1$d of %2$d passages translated', 'tonguana' ), $done, $total ) ) . '</strong>';
		echo ' &middot; <a href="' . esc_url( (string) get_edit_post_link( $source->ID ) ) . '">' . esc_html__( 'Edit the original', 'tonguana' ) . '</a>';
		if ( $target ) {
			echo ' &middot; <a href="' . esc_url( (string) get_edit_post_link( $target ) ) . '">' . esc_html__( 'Open the translation in the editor', 'tonguana' ) . '</a>';
			echo ' &middot; <a href="' . esc_url( (string) get_permalink( $target ) ) . '">' . esc_html__( 'View', 'tonguana' ) . '</a>';
		}
		echo '</p>';

		if ( $status['translated_by_hand'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This translation was written in the editor. Saving here replaces its title, excerpt and content with the passages below; anything that is not translated below falls back to the original text.', 'tonguana' ) . '</p></div>';
		}

		if ( $status['missing'] ) {
			echo '<div class="tonguana-translate__mt">';
			if ( $provider ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				$this->hidden_fields( 'tonguana_machine_translate', $source->ID, $lang );
				/* translators: 1: number of passages, 2: service name. */
				submit_button( sprintf( _n( 'Fill %1$d passage with %2$s', 'Fill %1$d passages with %2$s', count( $status['missing'] ), 'tonguana' ), count( $status['missing'] ), $provider->label() ), 'secondary', 'submit', false );
				echo ' <span class="description">' . esc_html__( 'Only empty and changed passages are filled. Review before publishing.', 'tonguana' ) . '</span></form>';
			} elseif ( current_user_can( SettingsPage::CAPABILITY ) ) {
				printf( '<p class="description">%s <a href="%s">%s</a></p>', esc_html__( 'Want a first draft filled in automatically?', 'tonguana' ), esc_url( SettingsPage::url( 'mt' ) ), esc_html__( 'Set up machine translation', 'tonguana' ) );
			}
			echo '</div>';
		}

		/**
		 * Fires above the side-by-side form, for notes about this translation.
		 *
		 * @param \WP_Post $source Source post.
		 * @param string   $lang   Target language.
		 * @param int|null $target Translation id, if any.
		 */
		do_action( 'tonguana_translate_form_before', $source, $lang, $target );
		/**
		 * Filters the passages shown in the translation column.
		 *
		 * @param array<string, string> $values Passage key => text.
		 * @param \WP_Post              $source Source post.
		 * @param string                $lang   Target language.
		 * @param int|null              $target Translation id, if any.
		 */
		$values = (array) apply_filters( 'tonguana_translate_form_values', $status['translations'], $source, $lang, $target );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden_fields( 'tonguana_save_translation', $source->ID, $lang );
		echo '<table class="widefat tonguana-translate__table"><thead><tr><th scope="col">' . esc_html( $from ? $from->name() : '' ) . '</th><th scope="col">' . esc_html( $to->name() ) . '</th></tr></thead><tbody>';
		foreach ( $status['segments'] as $key => $segment ) {
			$value   = (string) ( $values[ $key ] ?? '' );
			$missing = '' === $value;
			$id      = 'tonguana-seg-' . $key;
			$rows    = max( 2, min( 12, (int) ceil( strlen( $segment['text'] ) / 70 ) ) );
			printf(
				'<tr class="%1$s"><td class="tonguana-translate__source"><span class="tonguana-translate__label">%2$s</span><div lang="%3$s" dir="%4$s">%5$s</div></td><td><label class="screen-reader-text" for="%6$s">%7$s</label><textarea id="%6$s" name="t[%8$s]" rows="%9$d" lang="%10$s" dir="%11$s" class="large-text%12$s">%13$s</textarea>%14$s</td></tr>',
				$missing ? 'is-missing' : 'is-done',
				esc_html( $segment['label'] ),
				esc_attr( $from ? $from->code() : '' ),
				$from && $from->is_rtl() ? 'rtl' : 'ltr',
				esc_html( $segment['text'] ),
				esc_attr( $id ),
				/* translators: %s: passage label, e.g. Paragraph. */
				esc_html( sprintf( __( 'Translation of this %s', 'tonguana' ), $segment['label'] ) ),
				esc_attr( $key ),
				(int) $rows,
				esc_attr( $to->code() ),
				$to->is_rtl() ? 'rtl' : 'ltr',
				'html' === $segment['format'] ? ' code' : '',
				esc_textarea( $value ),
				$missing && $target ? '<span class="tonguana-translate__flag">' . esc_html__( 'Not translated yet, or changed in the original', 'tonguana' ) . '</span>' : ''
			);
		}//end foreach
		echo '</tbody></table><p class="description">' . esc_html__( 'Keep HTML tags as they are and translate the text around them. Empty passages show the original text on the site.', 'tonguana' ) . '</p><p class="submit">';
		submit_button( $target ? __( 'Save translation', 'tonguana' ) : __( 'Save as draft', 'tonguana' ), 'primary', 'save', false );
		$type = get_post_type_object( $source->post_type );
		if ( $type && current_user_can( $type->cap->publish_posts ) && ( ! $target || 'publish' !== get_post_status( $target ) ) ) {
			echo ' ';
			submit_button( __( 'Save and publish', 'tonguana' ), 'secondary', 'publish', false );
		}
		/**
		 * Fires after the side-by-side form's buttons, inside the form.
		 *
		 * @param \WP_Post $source Source post.
		 * @param string   $lang   Target language.
		 * @param int|null $target Translation id, if any.
		 */
		do_action( 'tonguana_translate_form_buttons', $source, $lang, $target );
		echo '</p></form></div>';
	}

	/**
	 * Saves the side-by-side form.
	 */
	public function handle_save(): void {
		list( $source, $lang ) = $this->verify_request();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in verify_request().
		// Each passage is cleaned by its format (HTML through wp_kses_post() unless the user may post unfiltered HTML, text through sanitize_text_field()).
		$posted = isset( $_POST['t'] ) && is_array( $_POST['t'] ) ? $this->translator->sanitize_passages( $source, wp_unslash( $_POST['t'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_passages() cleans every passage.
		$status = isset( $_POST['publish'] ) ? 'publish' : '';
		// phpcs:enable
		/**
		 * Short-circuits saving the side-by-side form, for example to hold the
		 * translation for review. Return a message (string) to show instead of
		 * "saved", or a WP_Error.
		 *
		 * @param null|string|\WP_Error $result       Null to save as usual.
		 * @param \WP_Post              $source       Source post.
		 * @param string                $lang         Target language.
		 * @param array<string, string> $translations Posted passages.
		 * @param string                $status       '' or 'publish'.
		 */
		$pre = apply_filters( 'tonguana_pre_save_translation', null, $source, $lang, $posted, $status );
		if ( null !== $pre ) {
			$this->back( $source->ID, $lang, is_wp_error( $pre ) ? $pre->get_error_message() : (string) $pre, is_wp_error( $pre ) ? 'error' : 'filled' );
		}
		$result = $this->translator->save( $source, $lang, $posted, $status );
		$this->back( $source->ID, $lang, is_wp_error( $result ) ? $result->get_error_message() : '', is_wp_error( $result ) ? 'error' : 'saved' );
	}

	/**
	 * Fills empty passages with machine translation.
	 */
	public function handle_machine_translate(): void {
		list( $source, $lang ) = $this->verify_request();
		$result                = $this->translator->machine_translate( $source, $lang );
		if ( is_wp_error( $result ) ) {
			$this->back( $source->ID, $lang, $result->get_error_message(), 'error' );
		}
		/* translators: %d: number of passages. */
		$this->back( $source->ID, $lang, sprintf( _n( '%d passage filled. Review it before publishing.', '%d passages filled. Review them before publishing.', $result['filled'], 'tonguana' ), $result['filled'] ), 'filled' );
	}

	/**
	 * Checks that a source post and language can be translated by the current user.
	 *
	 * @param \WP_Post|null $source Source.
	 * @param string        $lang   Language.
	 * @return true|\WP_Error
	 */
	private function check( $source, string $lang ) {
		if ( ! $source instanceof \WP_Post || ! $this->settings->is_translated_post_type( $source->post_type ) ) {
			return new \WP_Error( 'tonguana_not_found', __( 'That content cannot be translated.', 'tonguana' ) );
		}
		if ( ! $this->languages->exists( $lang ) || $lang === $this->translator->language_of( $source->ID ) ) {
			return new \WP_Error( 'tonguana_bad_target', __( 'Choose a language other than the content’s own.', 'tonguana' ) );
		}
		if ( ! current_user_can( 'tonguana_translate_post', $source->ID, $lang ) ) {
			return new \WP_Error( 'tonguana_forbidden', __( 'You are not allowed to translate this content into this language.', 'tonguana' ) );
		}
		return true;
	}

	/**
	 * Verifies a form submission and returns [ source post, language ], or stops.
	 *
	 * @return array{0: \WP_Post, 1: string}
	 */
	private function verify_request(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked just below.
		$source = isset( $_POST['post'] ) ? get_post( absint( $_POST['post'] ) ) : null;
		$lang   = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
		// phpcs:enable
		check_admin_referer( 'tonguana_translate_' . ( $source ? $source->ID : 0 ) . '_' . $lang );
		$ok = $this->check( $source, $lang );
		if ( is_wp_error( $ok ) ) {
			wp_die( esc_html( $ok->get_error_message() ), '', array( 'response' => 403 ) );
		}
		return array( $source, $lang );
	}

	/**
	 * Prints the form's hidden fields.
	 *
	 * @param string $action  admin-post action.
	 * @param int    $post_id Source post.
	 * @param string $lang    Language.
	 */
	private function hidden_fields( string $action, int $post_id, string $lang ): void {
		wp_nonce_field( 'tonguana_translate_' . $post_id . '_' . $lang );
		printf( '<input type="hidden" name="action" value="%s" /><input type="hidden" name="post" value="%d" /><input type="hidden" name="lang" value="%s" />', esc_attr( $action ), (int) $post_id, esc_attr( $lang ) );
	}

	/**
	 * Redirects back to the screen with a message, and stops.
	 *
	 * @param int    $post_id Source post.
	 * @param string $lang    Language.
	 * @param string $message Message.
	 * @param string $kind    Notice kind.
	 */
	private function back( int $post_id, string $lang, string $message, string $kind ): void {
		set_transient( 'tonguana_notice_' . get_current_user_id(), array( $kind, $message ), 60 );
		wp_safe_redirect( self::url( $post_id, $lang ) );
		exit;
	}

	/**
	 * Prints the message passed back by a handler.
	 */
	private function notice(): void {
		$key    = 'tonguana_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		list( $kind, $message ) = $notice;
		$class                  = 'error' === $kind ? 'notice-error' : 'notice-success';
		$text                   = '' !== $message ? $message : __( 'Translation saved.', 'tonguana' );
		printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $class ), esc_html( $text ) );
	}

	/**
	 * Styles for the screen.
	 */
	public static function enqueue_styles(): void {
		wp_enqueue_style( 'tonguana-translate', plugins_url( 'assets/css/translate.css', TONGUANA_FILE ), array(), TONGUANA_VERSION );
	}
}
