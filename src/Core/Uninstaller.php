<?php
/**
 * Removes plugin data on uninstall when the site owner opted in (docs/ARCHITECTURE.md, section 14).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Core;

use WPSwings\AIConnect\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Runs from uninstall.php, where the plugin itself is not loaded, so it relies on no module hooks.
 *
 * @since 0.1.0
 */
final class Uninstaller {

	/**
	 * Name prefix of everything the plugin stores.
	 *
	 * @since 0.1.0
	 */
	const PREFIX = 'wps_ai_';

	/**
	 * Remove the .htaccess block always; remove all data only when delete_data is on.
	 *
	 * @since 0.1.0
	 */
	public static function run(): void {
		$auth_header = 'WPSwings\\AIConnect\\Health\\AuthHeader';
		if ( class_exists( $auth_header ) ) {
			$auth_header::remove_rule();
		}

		if ( true !== Settings::get( 'delete_data' ) ) {
			return;
		}

		self::drop_tables();
		self::delete_options();
		self::delete_user_meta();
		self::unschedule_events();

		/**
		 * Fires after the plugin's data was deleted on uninstall. Add-ons remove their own data here.
		 *
		 * @since 0.1.0
		 */
		do_action( 'wps_ai_uninstall' );
	}

	/**
	 * Drop every plugin table.
	 *
	 * @since 0.1.0
	 */
	private static function drop_tables(): void {
		global $wpdb;
		foreach ( Schema::tables() as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table->table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own tables.
		}
	}

	/**
	 * Delete options, transients and site transients whose names start with the prefix.
	 *
	 * @since 0.1.0
	 */
	private static function delete_options(): void {
		global $wpdb;
		$prefixes = array( '', '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' );
		foreach ( $prefixes as $prefix ) {
			$like  = $wpdb->esc_like( $prefix . self::PREFIX ) . '%';
			$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- names are needed to clear their cache entries.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one bulk delete per prefix.
			foreach ( $names as $name ) {
				wp_cache_delete( $name, 'options' );
			}
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Delete user meta whose keys start with the prefix.
	 *
	 * @since 0.1.0
	 */
	private static function delete_user_meta(): void {
		global $wpdb;
		$like     = $wpdb->esc_like( self::PREFIX ) . '%';
		$user_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ids are needed to clear their cache entries.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one bulk delete.
		foreach ( $user_ids as $user_id ) {
			wp_cache_delete( (int) $user_id, 'user_meta' );
		}
	}

	/**
	 * Unschedule every cron event whose hook starts with the prefix, and the plugin's Action Scheduler actions.
	 *
	 * @since 0.1.0
	 */
	private static function unschedule_events(): void {
		$hooks = array();
		foreach ( _get_cron_array() as $events ) {
			foreach ( array_keys( $events ) as $hook ) {
				if ( 0 === strpos( (string) $hook, self::PREFIX ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_unschedule_hook( (string) $hook );
		}
		// Action Scheduler is loaded by uninstall.php; its tables are shared with other plugins and stay.
		\WPSwings\AIConnect\Jobs\Jobs::unschedule_all();
	}
}
