<?php
/**
 * Sends the page language with front-end REST requests.
 *
 * @package Tonguana
 */

namespace Tonguana\Frontend;

use Tonguana\Routing\LanguageContext;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an X-Tonguana header to every request made with
 * wp.apiFetch on the front end. The WooCommerce cart and checkout blocks talk
 * to the Store API this way; with the header, product names, links, emails
 * and the order language follow the page the shopper is on. No cookie is set.
 */
final class RestLanguage {

	const HEADER = 'X-Tonguana';

	/**
	 * Context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext $context Context.
	 */
	public function __construct( LanguageContext $context ) {
		$this->context = $context;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'add_header' ), 100 );
	}

	/**
	 * Adds the apiFetch middleware when wp-api-fetch is on the page.
	 */
	public function add_header(): void {
		$lang = $this->context->current_code();
		if ( '' === $lang || ! wp_script_is( 'wp-api-fetch', 'registered' ) ) {
			return;
		}
		wp_add_inline_script(
			'wp-api-fetch',
			sprintf(
				'wp.apiFetch.use(function(o,n){o.headers=Object.assign({},o.headers,{%s:%s});return n(o);});',
				wp_json_encode( self::HEADER ),
				wp_json_encode( $lang )
			),
			'after'
		);
	}
}
