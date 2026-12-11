<?php
/**
 * Suggested privacy policy text.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

use Tonguana\MachineTranslation\MachineTranslation;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a section to Settings → Privacy → Policy Guide describing what
 * the plugin stores and sends.
 *
 * The defaults this describes: the language is always in the URL, so no
 * cookie is set to remember it; the language suggestion banner keeps a
 * dismissal in the browser's localStorage only after the visitor clicks
 * to dismiss it; and nothing is sent to another service unless the site
 * owner chooses a machine translation service, and then only content the
 * editors choose to translate.
 */
final class Privacy {

	/**
	 * Machine translation.
	 *
	 * @var MachineTranslation
	 */
	private $mt;

	/**
	 * Constructor.
	 *
	 * @param MachineTranslation $mt Machine translation.
	 */
	public function __construct( MachineTranslation $mt ) {
		$this->mt = $mt;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	/**
	 * Adds the suggested text.
	 */
	public function add_policy_content(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'Tonguana', 'tonguana' ), wp_kses_post( wpautop( $this->policy_text(), false ) ) );
		}
	}

	/**
	 * The suggested text, for the service now chosen.
	 */
	public function policy_text(): string {
		$paragraphs = array(
			'<strong class="privacy-policy-tutorial">' . __( 'Suggested text:', 'tonguana' ) . '</strong> ' . __( 'The language you read this site in is part of the page address. We do not use cookies to remember it.', 'tonguana' ),
			__( 'If your browser prefers a language this site is also available in, a notice may offer a link to it. If you dismiss the notice, your browser stores that choice (in its local storage, not in a cookie) so the notice is not shown again. It is not sent to us.', 'tonguana' ),
		);
		// The saved choice, not a readiness check: this runs on every admin
		// page, and checking an AI connector can contact its provider.
		$id        = (string) $this->mt->settings()['provider'];
		$providers = $this->mt->providers();
		if ( '' !== $id && isset( $providers[ $id ] ) ) {
			$name = 'wordpress-ai' === $id ? __( 'an AI service', 'tonguana' ) : $providers[ $id ]->label();
			/* translators: %s: machine translation service name, e.g. "DeepL". */
			$paragraphs[] = sprintf( __( 'Some of the content on this site is translated with %s. When we translate a page, its text is sent to that service. No information about visitors is sent.', 'tonguana' ), $name );
		}
		return implode( "\n\n", $paragraphs );
	}
}
