<?php
/**
 * "Language switcher" box on Appearance → Menus.
 *
 * @package Tonguana
 */

namespace Tonguana\Admin;

use Tonguana\Frontend\Switcher;

defined( 'ABSPATH' ) || exit;

/**
 * Lets site owners add the language switcher to a classic menu in one click.
 * It adds a custom link with the placeholder URL that Switcher expands.
 */
final class NavMenusAdmin {

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_head-nav-menus.php', array( $this, 'add_meta_box' ) );
	}

	/**
	 * Adds the box.
	 */
	public function add_meta_box(): void {
		add_meta_box( 'tonguana-switcher', __( 'Language switcher', 'tonguana' ), array( $this, 'render' ), 'nav-menus', 'side', 'low' );
	}

	/**
	 * Renders the box, using the markup core's menu screen script expects.
	 */
	public function render(): void {
		?>
		<div id="posttype-tonguana" class="posttypediv">
			<div id="tabs-panel-tonguana" class="tabs-panel tabs-panel-active">
				<ul id="tonguana-checklist" class="categorychecklist form-no-clear">
					<li>
						<label class="menu-item-title">
							<input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1" />
							<?php esc_html_e( 'One link per language', 'tonguana' ); ?>
						</label>
						<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom" />
						<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="<?php esc_attr_e( 'Languages', 'tonguana' ); ?>" />
						<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="<?php echo esc_attr( Switcher::MENU_PLACEHOLDER ); ?>" />
					</li>
				</ul>
			</div>
			<p class="button-controls">
				<span class="add-to-menu">
					<button type="submit" class="button submit-add-to-menu right" value="<?php esc_attr_e( 'Add to menu', 'tonguana' ); ?>" name="add-post-type-menu-item" id="submit-posttype-tonguana"><?php esc_html_e( 'Add to menu', 'tonguana' ); ?></button>
					<span class="spinner"></span>
				</span>
			</p>
		</div>
		<?php
	}
}
