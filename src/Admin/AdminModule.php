<?php
/**
 * The admin module: menu, React app and admin REST endpoints.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin;

use WPSwings\AIConnect\Core\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Registers everything in src/Admin/.
 *
 * @since 0.1.0
 */
final class AdminModule implements Module {

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'admin';
	}

	/**
	 * Loads in wp-admin and for REST requests (the admin screens' endpoints) only.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return is_admin() || self::is_rest_request();
	}

	/**
	 * Add hooks only.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		( new Menu() )->register();
		( new Assets() )->register();
		( new Rest\ConnectController() )->register();
		( new Rest\ConnectionsController() )->register();
		( new Rest\HealthController() )->register();
		( new Rest\ChatController() )->register();
		( new Rest\ActivityController() )->register();
		( new Rest\SettingsController() )->register();
		( new Rest\ApprovalsController() )->register();
		( new Rest\PermissionsController() )->register();
	}

	/**
	 * Whether this looks like a REST request. REST_REQUEST is defined only later, at parse_request.
	 *
	 * @since 0.1.0
	 */
	private static function is_rest_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only.
		if ( isset( $_GET['rest_route'] ) ) {
			return true;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return false !== strpos( $uri, '/' . rest_get_url_prefix() . '/' );
	}
}
