<?php
/**
 * Plugin bootstrap.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect;

use WPSwings\AIConnect\Core\ModuleRegistry;
use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Db\Schema;
use WPSwings\AIConnect\Jobs\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class: wires hooks once, on plugins_loaded.
 *
 * Modules (MCP transport, tools, admin screens, WooCommerce) are added by later
 * tickets; WooCommerce is a module that loads only when WooCommerce is active.
 */
final class Plugin {

	/**
	 * Daily cron event; each module hooks its own cleanup callback to it.
	 *
	 * @since 0.1.0
	 */
	const CLEANUP_EVENT = 'wps_ai_daily_cleanup';

	/**
	 * Booted instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the plugin, booting it on first call.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Hook target for plugins_loaded (action callbacks must not return a value).
	 */
	public static function load(): void {
		self::instance();
	}

	/**
	 * Hook target for plugins_loaded priority 20: tell integrations the plugin is ready (section 28).
	 *
	 * @since NEXT
	 */
	public static function loaded(): void {
		/**
		 * Fires once the plugin and its modules are loaded. WPSwings plugins hook it to add their integration.
		 *
		 * @since NEXT
		 * @param string $api_version Integration API version, WPS_AI_INTEGRATION_API.
		 */
		do_action( 'wps_ai_loaded', WPS_AI_INTEGRATION_API ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceVersionComment -- NEXT becomes the version at release, as for all new code.
	}

	/**
	 * Activation hook: create tables, add default settings (never overwriting), schedule the daily cleanup.
	 */
	public static function activate(): void {
		Schema::install();
		add_option( Settings::OPTION, Settings::defaults(), '', true );
		if ( ! wp_next_scheduled( self::CLEANUP_EVENT ) ) {
			wp_schedule_event( time(), 'daily', self::CLEANUP_EVENT );
		}
	}

	/**
	 * Deactivation hook: unschedule the daily cleanup and the bulk job batches (jobs left unfinished
	 * resume through wps-ai/job-status after reactivation). Data removal is opt-in and handled on uninstall.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CLEANUP_EVENT );
		Jobs::unschedule_all();
	}

	/**
	 * Schedule the daily cleanup on this site when it is missing (hooked to init). On multisite,
	 * network activation runs activate() on the main site only, and sites are added later; a lost
	 * event also comes back. A cheap check: the cron array is autoloaded.
	 *
	 * @since 0.1.0
	 */
	public static function ensure_cleanup_scheduled(): void {
		if ( ! wp_next_scheduled( self::CLEANUP_EVENT ) ) {
			wp_schedule_event( self::cleanup_slot(), 'daily', self::CLEANUP_EVENT );
		}
	}

	/**
	 * When a missing cleanup is scheduled: the start of the current hour, not time(). Two first
	 * requests that both find the event missing then write the same cron entry instead of two.
	 *
	 * @since 0.1.0
	 */
	public static function cleanup_slot(): int {
		$now = time();
		return $now - $now % HOUR_IN_SECONDS;
	}

	/**
	 * Network deactivation: deactivate() runs on the main site only, so run it on every other site.
	 * Each site is a switch_to_blog() and a cron write; on a very large network (thousands of sites)
	 * this can run into PHP's time limit, and the sites not reached keep a harmless event that no
	 * longer has a callback (the plugin is inactive there) until they are cleaned up.
	 *
	 * @since 0.1.0
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
	 */
	public static function deactivate_network( $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			return;
		}
		$main = get_main_site_id();
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			if ( (int) $site_id === $main ) {
				continue;
			}
			switch_to_blog( (int) $site_id );
			self::deactivate();
			restore_current_blog();
		}
	}

	/**
	 * Register hooks and boot the modules. Schema upgrades are hooked in the main plugin file.
	 */
	private function boot(): void {
		// Translations load on demand from WordPress.org language packs (WordPress 4.6+), so there is no load_plugin_textdomain().
		ModuleRegistry::boot();
	}
}
