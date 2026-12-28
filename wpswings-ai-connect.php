<?php
/**
 * Plugin Name:       WPSwings AI Connect – MCP Server for WooCommerce and WordPress
 * Plugin URI:        https://wpswings.com/
 * Description:       Connect your site to AI assistants through a secure, self-hosted MCP server.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * WC requires at least: 11.1
 * WC tested up to:      11.3
 * Author:            WP Swings
 * Author URI:        https://wpswings.com/
 * Text Domain:       wpswings-ai-connect
 * Domain Path:       /languages
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WPSwings\AIConnect
 */

defined( 'ABSPATH' ) || exit;

define( 'WPS_AI_VERSION', '0.1.0' );
define( 'WPS_AI_FILE', __FILE__ );
define( 'WPS_AI_DIR', plugin_dir_path( __FILE__ ) );
// Version of the integration API that WPSwings plugins build on (section 28).
define( 'WPS_AI_INTEGRATION_API', '1.0' );

// Bundled Action Scheduler for bulk jobs. Loaded before plugins_loaded so it can register its
// version; on plugins_loaded the newest copy on the site (ours, WooCommerce's or another plugin's) starts.
require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';

// PSR-4 autoloader for WPSwings\AIConnect\ to src/ (no Composer needed at runtime).
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'WPSwings\\AIConnect\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \WPSwings\AIConnect\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \WPSwings\AIConnect\Plugin::class, 'deactivate' ) );

// Schema upgrades run before the modules boot. Hooked here because Plugin::load itself runs on
// plugins_loaded at priority 10, too late to add a priority 5 callback for the same request.
add_action( 'plugins_loaded', array( \WPSwings\AIConnect\Db\Schema::class, 'maybe_upgrade' ), 5 );
add_action( 'plugins_loaded', array( \WPSwings\AIConnect\Plugin::class, 'load' ) );
// Integrations wait for wps_ai_loaded, fired after the modules boot (section 28).
add_action( 'plugins_loaded', array( \WPSwings\AIConnect\Plugin::class, 'loaded' ), 20 );

// Every site gets the daily cleanup, also subsites of a network (activation runs on the main site only).
add_action( 'init', array( \WPSwings\AIConnect\Plugin::class, 'ensure_cleanup_scheduled' ) );
register_deactivation_hook( __FILE__, array( \WPSwings\AIConnect\Plugin::class, 'deactivate_network' ) );
