<?php
/**
 * Language tools on post screens.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

use Tonguana\Content\ContentLanguage;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds to every translated post type:
 * - a column with one cell per language: edit the translation, or add it;
 * - a language filter above the list;
 * - a "Language" box in the editor (block and classic) to change the
 *   language and see, edit, add or link translations.
 */
final class PostsAdmin {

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
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param Settings              $settings     Settings.
	 * @param TranslationRepository $translations Translations.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->settings     = $settings;
		$this->translations = $translations;
	}

	/**
	 * Registers admin hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_columns' ) );
		add_action( 'restrict_manage_posts', array( $this, 'language_filter' ), 10, 1 );
		add_action( 'pre_get_posts', array( $this, 'apply_filter' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 1 );
		add_action( 'save_post', array( $this, 'save_meta_box' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'styles' ) );
		add_action( 'admin_notices', array( $this, 'missing_notice' ) );
	}

	/**
	 * Adds the translations column to each translated post type.
	 */
	public function register_columns(): void {
		if ( count( $this->languages->all() ) < 1 ) {
			return;
		}
		foreach ( $this->settings->post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( $this, 'add_column' ) );
			add_action( "manage_{$type}_posts_custom_column", array( $this, 'render_column' ), 10, 2 );
		}
	}

	/**
	 * Inserts the column after the title.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key || 'name' === $key ) {
				$out['tonguana'] = esc_html__( 'Languages', 'tonguana' );
			}
		}
		if ( ! isset( $out['tonguana'] ) ) {
			$out['tonguana'] = esc_html__( 'Languages', 'tonguana' );
		}
		return $out;
	}

	/**
	 * Renders the column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post id.
	 */
	public function render_column( $column, $post_id ): void {
		if ( 'tonguana' !== $column ) {
			return;
		}
		echo $this->translation_links( (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in translation_links().
	}

	/**
	 * One link per language: the post's own language (bold), existing
	 * translations (edit), and missing ones (add).
	 *
	 * @param int $post_id Post id.
	 */
	public function translation_links( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		$own          = $this->language_of( $post_id );
		$translations = $this->translations->get_translations( TranslationRepository::TYPE_POST, $post_id );
		$links        = array();
		foreach ( $this->languages->all() as $code => $language ) {
			$label = strtoupper( $code );
			if ( $code === $own ) {
				$links[] = sprintf( '<strong class="tonguana-own" title="%s">%s</strong>', esc_attr( $language->name() ), esc_html( $label ) );
			} elseif ( isset( $translations[ $code ] ) ) {
				$edit    = get_edit_post_link( $translations[ $code ] );
				$status  = get_post_status( $translations[ $code ] );
				$links[] = sprintf(
					'<a class="tonguana-exists%s" href="%s" title="%s">%s</a>',
					'publish' === $status ? '' : ' is-draft',
					esc_url( (string) $edit ),
					/* translators: 1: language name, 2: post title. */
					esc_attr( sprintf( __( 'Edit the %1$s translation: %2$s', 'tonguana' ), $language->name(), get_the_title( $translations[ $code ] ) ) ),
					esc_html( $label )
				);
			} elseif ( current_user_can( get_post_type_object( $post->post_type )->cap->create_posts ) ) {
				$links[] = sprintf(
					'<a class="tonguana-missing" href="%s" title="%s">+%s</a>',
					esc_url( $this->add_translation_url( $post, $code ) ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Add a %s translation', 'tonguana' ), $language->name() ) ),
					esc_html( $label )
				);
			}//end if
		}//end foreach
		return '<span class="tonguana-links">' . implode( ' ', $links ) . '</span>';
	}

	/**
	 * Link that starts a new translation of a post.
	 *
	 * @param \WP_Post $post Source post.
	 * @param string   $lang Target language.
	 */
	public function add_translation_url( \WP_Post $post, string $lang ): string {
		$url = add_query_arg(
			array( 'post_type' => $post->post_type ) + ContentLanguage::request_args( $lang, $post->ID ),
			admin_url( 'post-new.php' )
		);
		/**
		 * Filters the link that starts a new translation of a post. The
		 * WooCommerce integration uses it to start products as a full copy.
		 *
		 * @param string   $url  Link.
		 * @param \WP_Post $post Source post.
		 * @param string   $lang Target language.
		 */
		return (string) apply_filters( 'tonguana_add_translation_url', $url, $post, $lang );
	}

	/**
	 * Language dropdown above post lists.
	 *
	 * @param string $post_type Post type.
	 */
	public function language_filter( $post_type ): void {
		if ( ! $this->settings->is_translated_post_type( (string) $post_type ) || count( $this->languages->all() ) < 2 ) {
			return;
		}
		$current = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		echo '<label for="tonguana-filter" class="screen-reader-text">' . esc_html__( 'Filter by language', 'tonguana' ) . '</label>';
		echo '<select name="lang" id="tonguana-filter"><option value="">' . esc_html__( 'All languages', 'tonguana' ) . '</option>';
		foreach ( $this->languages->all() as $code => $language ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $code ), selected( $current, $code, false ), esc_html( $language->name() ) );
		}
		echo '</select>';
	}

	/**
	 * Applies the list filter to the admin list query.
	 *
	 * @param \WP_Query $query Query.
	 */
	public function apply_filter( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$missing = isset( $_GET['tonguana_missing'] ) ? sanitize_key( wp_unslash( $_GET['tonguana_missing'] ) ) : '';
		if ( '' !== $missing && $this->languages->exists( $missing ) ) {
			$query->set( 'tonguana_missing', $missing );
			return;
		}
		if ( ! empty( $_GET['tonguana_outdated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
			$query->set(
				'meta_query', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list of out-of-date translations.
				array(
					array(
						'key'     => \Tonguana\Translation\Translator::META_OUTDATED,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
				)
			);
		}
		if ( ! isset( $_GET['lang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
			return;
		}
		$lang = sanitize_key( wp_unslash( $_GET['lang'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $this->languages->exists( $lang ) ) {
			$query->set( 'lang', $lang );
		}
	}

	/**
	 * Explains the list when it shows content missing a translation.
	 */
	public function missing_notice(): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$missing = isset( $_GET['tonguana_missing'] ) ? sanitize_key( wp_unslash( $_GET['tonguana_missing'] ) ) : '';
		$target  = '' !== $missing ? $this->languages->get( $missing ) : null;
		$default = $this->languages->default_language();
		if ( $screen && 'edit' === $screen->base && ! empty( $_GET['tonguana_outdated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Showing translations whose original changed after they were translated. Open "Translate" on each to update the changed passages.', 'tonguana' ),
				esc_url( remove_query_arg( 'tonguana_outdated' ) ),
				esc_html__( 'Show everything', 'tonguana' )
			);
			return;
		}
		if ( ! $screen || 'edit' !== $screen->base || ! $target || ! $default ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			/* translators: 1: default language name, 2: target language name. */
			esc_html( sprintf( __( 'Showing %1$s content with no %2$s translation yet. Use the "+" links to add one.', 'tonguana' ), $default->name(), $target->name() ) ),
			esc_url( remove_query_arg( 'tonguana_missing' ) ),
			esc_html__( 'Show everything', 'tonguana' )
		);
	}

	/**
	 * Adds the Language box.
	 *
	 * @param string $post_type Post type.
	 */
	public function add_meta_box( $post_type ): void {
		if ( ! $this->settings->is_translated_post_type( (string) $post_type ) || ! $this->languages->all() ) {
			return;
		}
		add_meta_box( 'tonguana', __( 'Language', 'tonguana' ), array( $this, 'render_meta_box' ), (string) $post_type, 'side', 'high' );
	}

	/**
	 * Renders the Language box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function render_meta_box( $post ): void {
		wp_nonce_field( 'tonguana_meta_' . $post->ID, 'tonguana_nonce' );
		$own          = $this->language_of( $post->ID );
		$translations = $this->translations->get_translations( TranslationRepository::TYPE_POST, $post->ID );

		echo '<p><label for="tonguana-select"><strong>' . esc_html__( 'This content is in', 'tonguana' ) . '</strong></label><br />';
		echo '<select name="tonguana_post_language" id="tonguana-select" class="widefat">';
		foreach ( $this->languages->all() as $code => $language ) {
			$taken = isset( $translations[ $code ] ) && $translations[ $code ] !== $post->ID;
			printf( '<option value="%s" %s %s>%s</option>', esc_attr( $code ), selected( $own, $code, false ), disabled( $taken, true, false ), esc_html( $language->name() . ( $taken ? ' — ' . __( 'already translated', 'tonguana' ) : '' ) ) );
		}
		echo '</select></p>';

		if ( count( $this->languages->all() ) < 2 ) {
			return;
		}
		echo '<p><strong>' . esc_html__( 'Translations', 'tonguana' ) . '</strong></p><ul class="tonguana-box">';
		foreach ( $this->languages->all() as $code => $language ) {
			if ( $code === $own ) {
				continue;
			}
			echo '<li><span class="tonguana-box__name">' . esc_html( $language->name() ) . '</span> ';
			if ( isset( $translations[ $code ] ) ) {
				printf( '<a href="%s">%s</a>', esc_url( (string) get_edit_post_link( $translations[ $code ] ) ), esc_html( get_the_title( $translations[ $code ] ) ? get_the_title( $translations[ $code ] ) : __( '(no title)', 'tonguana' ) ) );
				printf( ' <a href="%s" class="tonguana-box__translate">%s</a>', esc_url( TranslationEditor::url( $post->ID, $code ) ), esc_html__( 'Side by side', 'tonguana' ) );
				printf( ' <label class="tonguana-box__unlink"><input type="checkbox" name="tonguana_unlink[]" value="%d" /> %s</label>', (int) $translations[ $code ], esc_html__( 'Unlink', 'tonguana' ) );
			} elseif ( 'auto-draft' !== $post->post_status ) {
				printf( '<a href="%s">%s</a>', esc_url( $this->add_translation_url( $post, $code ) ), esc_html__( '+ Add', 'tonguana' ) );
				printf( ' <a href="%s" class="tonguana-box__translate">%s</a>', esc_url( TranslationEditor::url( $post->ID, $code ) ), esc_html__( 'Translate side by side', 'tonguana' ) );
				printf(
					' <label class="screen-reader-text" for="tonguana-link-%1$s">%2$s</label><input type="number" min="1" id="tonguana-link-%1$s" name="tonguana_link[%1$s]" class="small-text" placeholder="%3$s" />',
					esc_attr( $code ),
					/* translators: %s: language name. */
					esc_html( sprintf( __( 'Link an existing %s post by its id', 'tonguana' ), $language->name() ) ),
					esc_attr__( 'ID', 'tonguana' )
				);
			}
			echo '</li>';
		}//end foreach
		echo '</ul>';
	}

	/**
	 * Saves the Language box.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 */
	public function save_meta_box( $post_id, $post ): void {
		if ( ! isset( $_POST['tonguana_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['tonguana_nonce'] ) ), 'tonguana_meta_' . $post_id ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['tonguana_post_language'] ) ) {
			$this->translations->set_language( TranslationRepository::TYPE_POST, (int) $post_id, sanitize_key( wp_unslash( $_POST['tonguana_post_language'] ) ) );
		}
		foreach ( isset( $_POST['tonguana_unlink'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['tonguana_unlink'] ) ) : array() as $other ) {
			if ( $other && current_user_can( 'edit_post', $other ) ) {
				$this->translations->unlink( TranslationRepository::TYPE_POST, $other );
			}
		}
		$links = isset( $_POST['tonguana_link'] ) && is_array( $_POST['tonguana_link'] ) ? map_deep( wp_unslash( $_POST['tonguana_link'] ), 'absint' ) : array();
		foreach ( $links as $lang => $other ) {
			$other      = absint( $other );
			$other_post = $other ? get_post( $other ) : null;
			if ( ! $other_post || $other_post->post_type !== $post->post_type || ! current_user_can( 'edit_post', $other ) ) {
				continue;
			}
			if ( $this->language_of( $other ) === sanitize_key( (string) $lang ) ) {
				$this->translations->link( TranslationRepository::TYPE_POST, (int) $post_id, $other );
			}
		}
	}

	/**
	 * Small styles for the column and box.
	 *
	 * @param string $hook Admin page.
	 */
	public function styles( $hook ): void {
		if ( ! in_array( $hook, array( 'edit.php', 'post.php', 'post-new.php', 'edit-tags.php', 'term.php' ), true ) ) {
			return;
		}
		wp_add_inline_style( 'common', '.tonguana-links a,.tonguana-links strong{display:inline-block;min-width:2.2em;text-align:center}.tonguana-missing{opacity:.7}.tonguana-exists.is-draft{font-style:italic}.tonguana-box{margin:0}.tonguana-box li{margin-bottom:.5em}.tonguana-box__name{display:inline-block;min-width:6em}.column-tonguana{width:12em}' );
	}

	/**
	 * Language of a post, with untagged content counting as the default.
	 *
	 * @param int $post_id Post id.
	 */
	private function language_of( int $post_id ): string {
		$lang = $this->translations->get_language( TranslationRepository::TYPE_POST, $post_id );
		if ( $lang ) {
			return $lang;
		}
		$default = $this->languages->default_language();
		return $default ? $default->code() : '';
	}
}
