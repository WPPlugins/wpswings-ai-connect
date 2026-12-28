<?php
/**
 * Health module: Authorization header check and fix; the Health screen checks follow in WAIC-37.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

use WPSwings\AIConnect\Core\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Registers health routes and hooks.
 *
 * @since 0.1.0
 */
final class HealthModule implements Module {

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'health';
	}

	/**
	 * Always loads.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		( new AuthEchoController() )->register();

		// Modules are not booted in the activation request, and the echo route is not live until it
		// ends, so the first check runs on the Plugins screen WordPress redirects to afterwards.
		add_action( 'load-plugins.php', array( $this, 'check_after_activation' ) );

		add_action( 'deactivate_' . plugin_basename( WPS_AI_FILE ), array( AuthHeader::class, 'remove_rule' ) );
	}

	/**
	 * Run the Authorization header check once after this plugin was activated.
	 *
	 * WordPress sets the same redirect flag after any plugin's activation, so a marker stops the check
	 * (a loopback request and possibly an .htaccess write) from running again for other plugins. The
	 * marker is cleared on deactivation, with the block, so the next activation checks again.
	 *
	 * @since 0.1.0
	 */
	public function check_after_activation(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads WordPress's own redirect flag, changes nothing based on it.
		if ( ! isset( $_GET['activate'] ) && ! isset( $_GET['activate-multi'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || get_option( AuthHeader::CHECKED_OPTION ) ) {
			return;
		}
		$result = AuthHeader::check();
		if ( 'unknown' !== $result['status'] ) {
			update_option( AuthHeader::CHECKED_OPTION, 1, false );
		}
	}
}
