<?php
/**
 * Installs and upgrades the database schema.
 *
 * @package Tonguana
 */

namespace Tonguana\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Creates tables on activation and keeps them up to date.
 *
 * The schema is checked lazily on every load (one autoloaded option read), so
 * sites upgraded without re-activation, and multisite sites added later, still
 * get the right tables.
 */
final class Installer {

	/**
	 * Registers upgrade and multisite hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 1 );
		add_action( 'wp_initialize_site', array( self::class, 'on_new_site' ), 200 );
	}

	/**
	 * Activation callback.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install();
				restore_current_blog();
			}
			return;
		}
		self::install();
	}

	/**
	 * Installs tables for a site created after network activation.
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function on_new_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( TONGUANA_PLUGIN_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Runs install() if the stored schema version is behind.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( Schema::VERSION_OPTION, 0 ) < Schema::VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates tables for the current site.
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::get_sql() );
		update_option( Schema::VERSION_OPTION, Schema::VERSION, true );
	}

	/**
	 * Drops tables and options for the current site. Used by uninstall.php.
	 */
	public static function uninstall_site(): void {
		global $wpdb;
		foreach ( Schema::tables() as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name comes from Schema.
		}
		delete_option( Schema::VERSION_OPTION );
		delete_option( \Tonguana\Language\LanguageRegistry::OPTION );
		// Which notices each user dismissed.
		delete_metadata( 'user', 0, \Tonguana\Admin\Notices::META, '', true );
		// Every other setting, including saved machine translation API keys
		// and the log of what was sent to those services.
		$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'tonguana_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		foreach ( (array) $options as $option ) {
			delete_option( (string) $option );
		}
		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( \Tonguana\Translation\TranslationRepository::CACHE_GROUP );
		} else {
			wp_cache_flush();
		}
	}
}
