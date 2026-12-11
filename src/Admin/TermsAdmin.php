<?php
/**
 * Language tools on category, tag and other taxonomy screens.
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
 * Adds a language field to term forms and a translations column to term lists.
 * "Add" links open the same screen with the language preselected and the
 * source term remembered, so the new term is linked when saved.
 */
final class TermsAdmin {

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
	 * Registers hooks for each translated taxonomy.
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_taxonomy_hooks' ) );
		add_action( 'edited_term', array( $this, 'save_edit_form' ), 10, 3 );
	}

	/**
	 * Hooks into each translated taxonomy's screens.
	 */
	public function register_taxonomy_hooks(): void {
		if ( ! $this->languages->all() ) {
			return;
		}
		foreach ( $this->settings->taxonomies() as $taxonomy ) {
			add_action( "{$taxonomy}_add_form_fields", array( $this, 'add_form_field' ) );
			add_action( "{$taxonomy}_edit_form_fields", array( $this, 'edit_form_field' ), 10, 2 );
			add_filter( "manage_edit-{$taxonomy}_columns", array( $this, 'add_column' ) );
			add_filter( "manage_{$taxonomy}_custom_column", array( $this, 'render_column' ), 10, 3 );
		}
	}

	/**
	 * Language field on the "Add new" form.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function add_form_field( $taxonomy ): void {
		// From an "Add translation" link, which carries a nonce.
		$linked  = isset( $_GET['tonguana_nonce'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_GET['tonguana_nonce'] ) ), ContentLanguage::NONCE );
		$lang    = $linked && isset( $_GET['tonguana_lang'] ) ? sanitize_key( wp_unslash( $_GET['tonguana_lang'] ) ) : '';
		$from    = $linked && isset( $_GET['tonguana_from'] ) ? absint( $_GET['tonguana_from'] ) : 0;
		$default = $this->languages->default_language();
		$lang    = $this->languages->exists( $lang ) ? $lang : ( $default ? $default->code() : '' );
		echo '<div class="form-field term-language-wrap"><label for="tonguana-term-language">' . esc_html__( 'Language', 'tonguana' ) . '</label>';
		$this->select( 'tonguana_lang', 'tonguana-term-language', $lang );
		wp_nonce_field( ContentLanguage::NONCE, 'tonguana_nonce', false );
		if ( $from ) {
			$source = get_term( $from, (string) $taxonomy );
			if ( $source instanceof \WP_Term ) {
				printf( '<input type="hidden" name="tonguana_from" value="%d" />', (int) $from );
				/* translators: %s: term name. */
				echo '<p>' . esc_html( sprintf( __( 'This will be a translation of “%s”.', 'tonguana' ), $source->name ) ) . '</p>';
			}
		}
		echo '</div>';
	}

	/**
	 * Language field on the edit form.
	 *
	 * @param \WP_Term $term     Term.
	 * @param string   $taxonomy Taxonomy.
	 */
	public function edit_form_field( $term, $taxonomy ): void {
		$own = $this->language_of( (int) $term->term_id );
		echo '<tr class="form-field term-language-wrap"><th scope="row"><label for="tonguana-term-language">' . esc_html__( 'Language', 'tonguana' ) . '</label></th><td>';
		wp_nonce_field( 'tonguana_term_' . $term->term_id, 'tonguana_term_nonce' );
		$this->select( 'tonguana_term_lang', 'tonguana-term-language', $own );
		echo '<p class="description">' . wp_kses(
			$this->links( $term, (string) $taxonomy ),
			array(
				'a'      => array(
					'href'  => true,
					'title' => true,
					'class' => true,
				),
				'strong' => array(
					'class' => true,
					'title' => true,
				),
				'span'   => array( 'class' => true ),
			)
		) . '</p></td></tr>';
	}

	/**
	 * Saves the edit form's language.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function save_edit_form( $term_id, $tt_id, $taxonomy ): void {
		if ( ! isset( $_POST['tonguana_term_nonce'], $_POST['tonguana_term_lang'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['tonguana_term_nonce'] ) ), 'tonguana_term_' . $term_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_term', (int) $term_id ) || ! $this->settings->is_translated_taxonomy( (string) $taxonomy ) ) {
			return;
		}
		$this->translations->set_language( TranslationRepository::TYPE_TERM, (int) $term_id, sanitize_key( wp_unslash( $_POST['tonguana_term_lang'] ) ) );
	}

	/**
	 * Adds the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'name' === $key ) {
				$out['tonguana'] = esc_html__( 'Languages', 'tonguana' );
			}
		}
		return $out;
	}

	/**
	 * Renders the column.
	 *
	 * @param string $content Existing content.
	 * @param string $column  Column.
	 * @param int    $term_id Term id.
	 * @return string
	 */
	public function render_column( $content, $column, $term_id ) {
		if ( 'tonguana' !== $column ) {
			return $content;
		}
		$term = get_term( (int) $term_id );
		return $term instanceof \WP_Term ? $this->links( $term, $term->taxonomy ) : $content;
	}

	/**
	 * Per-language links for a term.
	 *
	 * @param \WP_Term $term     Term.
	 * @param string   $taxonomy Taxonomy.
	 */
	private function links( \WP_Term $term, string $taxonomy ): string {
		$own          = $this->language_of( (int) $term->term_id );
		$translations = $this->translations->get_translations( TranslationRepository::TYPE_TERM, (int) $term->term_id );
		$links        = array();
		foreach ( $this->languages->all() as $code => $language ) {
			$label = strtoupper( $code );
			if ( $code === $own ) {
				$links[] = sprintf( '<strong class="tonguana-own" title="%s">%s</strong>', esc_attr( $language->name() ), esc_html( $label ) );
			} elseif ( isset( $translations[ $code ] ) ) {
				$links[] = sprintf( '<a class="tonguana-exists" href="%s" title="%s">%s</a>', esc_url( (string) get_edit_term_link( $translations[ $code ], $taxonomy ) ), esc_attr( $language->name() ), esc_html( $label ) );
			} else {
				$url     = add_query_arg(
					array( 'taxonomy' => $taxonomy ) + ContentLanguage::request_args( $code, $term->term_id ),
					admin_url( 'edit-tags.php' )
				);
				$links[] = sprintf(
					'<a class="tonguana-missing" href="%s" title="%s">+%s</a>',
					esc_url( $url ),
					/* translators: %s: language name. */
					esc_attr( sprintf( __( 'Add a %s translation', 'tonguana' ), $language->name() ) ),
					esc_html( $label )
				);
			}//end if
		}//end foreach
		return '<span class="tonguana-links">' . implode( ' ', $links ) . '</span>';
	}

	/**
	 * Prints a language select.
	 *
	 * @param string $name     Field name.
	 * @param string $id       Field id.
	 * @param string $selected Selected code.
	 */
	private function select( string $name, string $id, string $selected ): void {
		printf( '<select name="%s" id="%s">', esc_attr( $name ), esc_attr( $id ) );
		foreach ( $this->languages->all() as $code => $language ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $code ), selected( $selected, $code, false ), esc_html( $language->name() ) );
		}
		echo '</select>';
	}

	/**
	 * Language of a term; untagged terms count as the default language.
	 *
	 * @param int $term_id Term id.
	 */
	private function language_of( int $term_id ): string {
		$lang    = $this->translations->get_language( TranslationRepository::TYPE_TERM, $term_id );
		$default = $this->languages->default_language();
		return $lang ? $lang : ( $default ? $default->code() : '' );
	}
}
