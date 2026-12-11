<?php
/**
 * Order language and customer emails.
 *
 * @package Tonguana
 */

namespace Tonguana\WooCommerce;

use Tonguana\Language\LanguageRegistry;
use Tonguana\Routing\LanguageContext;

defined( 'ABSPATH' ) || exit;

/**
 * Records the language each order was placed in, and sends the customer's
 * emails in that language: subject, heading, body, footer and links.
 *
 * The language is order meta written through the WC_Order API, so it works
 * with High-Performance Order Storage and with posts storage.
 */
final class Orders {

	const META      = '_tonguana';
	const USER_META = 'tonguana';

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Emails currently switched: spl_object_id => previous requested language (or null).
	 *
	 * @var array
	 */
	private $switched = array();

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry $languages Languages.
	 * @param LanguageContext  $context   Context.
	 */
	public function __construct( LanguageRegistry $languages, LanguageContext $context ) {
		$this->languages = $languages;
		$this->context   = $context;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'set_order_language' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'set_order_language' ) );
		add_action( 'woocommerce_new_order', array( $this, 'new_order' ), 10, 2 );

		add_action( 'woocommerce_email', array( $this, 'hook_emails' ) );
		add_filter( 'woocommerce_email_restore_locale', array( $this, 'restore_email_language' ) );
		// Another plugin may have created WooCommerce's mailer before this one loaded.
		if ( did_action( 'woocommerce_email' ) && function_exists( 'WC' ) ) {
			$this->hook_emails( WC()->mailer() );
		}

		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_column' ), 10, 2 );
	}

	/**
	 * Language of an order ('' when unknown).
	 *
	 * @param \WC_Order|int $order Order.
	 */
	public function order_language( $order ): string {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}
		$lang = (string) $order->get_meta( self::META );
		return $this->languages->exists( $lang ) ? $lang : '';
	}

	/**
	 * Stores the current language on an order being placed (before it is saved).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function set_order_language( $order ): void {
		$lang = $this->context->current_code();
		if ( $order instanceof \WC_Order && '' !== $lang ) {
			$order->update_meta_data( self::META, $lang );
			if ( $order->get_customer_id() ) {
				update_user_meta( $order->get_customer_id(), self::USER_META, $lang );
			}
		}
	}

	/**
	 * Fallback for orders created any other way (admin, REST, other plugins).
	 *
	 * @param int       $order_id Order id.
	 * @param \WC_Order $order    Order.
	 */
	public function new_order( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || '' !== $this->order_language( $order ) ) {
			return;
		}
		$lang = '';
		if ( $order->get_customer_id() ) {
			$lang = (string) get_user_meta( $order->get_customer_id(), self::USER_META, true );
		}
		if ( ! $this->languages->exists( $lang ) ) {
			$lang = $this->context->current_code();
		}
		if ( '' !== $lang ) {
			$order->update_meta_data( self::META, $lang );
			$order->save_meta_data();
		}
	}

	/**
	 * Hooks into each email's recipient filter: the first point where both
	 * the email and its order are known.
	 *
	 * @param \WC_Emails $mailer Mailer.
	 */
	public function hook_emails( $mailer ): void {
		if ( ! is_object( $mailer ) || ! method_exists( $mailer, 'get_emails' ) ) {
			return;
		}
		foreach ( $mailer->get_emails() as $email ) {
			if ( isset( $email->id ) ) {
				add_filter( 'woocommerce_email_recipient_' . $email->id, array( $this, 'switch_email_language' ), 1, 3 );
			}
		}
	}

	/**
	 * Switches to the order's language for a customer email.
	 *
	 * @param string    $recipient Recipient.
	 * @param mixed     $subject   Order (or other object) the email is about.
	 * @param \WC_Email $email     Email.
	 * @return string Unchanged recipient.
	 */
	public function switch_email_language( $recipient, $subject = null, $email = null ) {
		if ( ! $email instanceof \WC_Email || ! $email->is_customer_email() || isset( $this->switched[ spl_object_id( $email ) ] ) ) {
			return $recipient;
		}
		$lang = '';
		if ( $subject instanceof \WC_Order ) {
			$lang = $this->order_language( $subject );
		} elseif ( $subject instanceof \WP_User ) {
			$lang = (string) get_user_meta( $subject->ID, self::USER_META, true );
		}
		$language = '' !== $lang ? $this->languages->get( $lang ) : null;
		if ( ! $language ) {
			return $recipient;
		}
		$this->switched[ spl_object_id( $email ) ] = array(
			'previous' => $this->context->is_explicit() ? $this->context->current_code() : null,
			// switch_to_locale() does nothing (returns false) when the locale is
			// already active; only undo a switch that happened.
			'locale'   => switch_to_locale( $language->locale() ),
		);
		$this->context->set_requested( $lang );
		return $recipient;
	}

	/**
	 * Restores the language after an email has been sent.
	 *
	 * @param bool $restore WooCommerce's own restore flag.
	 * @return bool Unchanged.
	 */
	public function restore_email_language( $restore ) {
		foreach ( $this->switched as $key => $entry ) {
			if ( $entry['locale'] ) {
				restore_previous_locale();
			}
			$this->context->set_requested( $entry['previous'] );
			unset( $this->switched[ $key ] );
		}
		return $restore;
	}

	/**
	 * Adds a Language column to the orders list.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		if ( count( $this->languages->all() ) < 2 ) {
			return $columns;
		}
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['tonguana'] = esc_html__( 'Language', 'tonguana' );
			}
		}
		if ( ! isset( $out['tonguana'] ) ) {
			$out['tonguana'] = esc_html__( 'Language', 'tonguana' );
		}
		return $out;
	}

	/**
	 * Renders the column (HPOS orders screen).
	 *
	 * @param string    $column Column.
	 * @param \WC_Order $order  Order.
	 */
	public function render_column( $column, $order ): void {
		if ( 'tonguana' !== $column ) {
			return;
		}
		$lang     = $this->order_language( $order );
		$language = '' !== $lang ? $this->languages->get( $lang ) : null;
		echo $language ? esc_html( $language->name() ) : '&mdash;';
	}

	/**
	 * Renders the column (posts storage orders screen).
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Order id.
	 */
	public function render_legacy_column( $column, $post_id ): void {
		$this->render_column( $column, wc_get_order( $post_id ) );
	}
}
