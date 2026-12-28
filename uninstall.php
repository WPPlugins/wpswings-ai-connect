<?php
/**
 * Uninstall: the plugin is not loaded here, so register the autoloader and hand over to Core\Uninstaller.
 *
 * @package WPSwings\AIConnect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Same PSR-4 autoloader as the main plugin file.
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

// The bundled Action Scheduler starts here (or another plugin's newer copy already has), so the
// plugin's scheduled actions can be removed.
if ( is_readable( __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
}

\WPSwings\AIConnect\Core\Uninstaller::run();
