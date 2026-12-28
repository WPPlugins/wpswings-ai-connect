<?php
/**
 * The Connect screen's data: GET wps-ai/v1/admin/connect.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the Connect screen needs to show the MCP URL, the hosting checks and the client guides.
 *
 * @since 0.1.0
 */
final class ConnectController extends AbstractController {

	/**
	 * Health checks shown as chips on the Connect screen, in display order.
	 *
	 * @since 0.1.0
	 */
	const CHECK_IDS = array( 'https', 'auth_header', 'well_known' );

	/**
	 * Check statuses the screen knows; anything else is shown as not run.
	 *
	 * @since 0.1.0
	 */
	const STATUSES = array( 'pass', 'warn', 'fail' );

	/**
	 * Register GET admin/connect.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'connect',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'get' ),
			)
		);
	}

	/**
	 * The Connect screen's data.
	 *
	 * @since 0.1.0
	 */
	public function get(): \WP_REST_Response {
		$user = wp_get_current_user();
		return $this->success(
			array(
				'mcp_url'                 => self::mcp_url(),
				'is_https'                => wp_is_using_https(),
				'environment'             => wp_get_environment_type(),
				'app_passwords_available' => wp_is_application_passwords_available_for_user( $user ),
				'profile_url'             => admin_url( 'profile.php#application-passwords-section' ),
				'user_login'              => $user->user_login,
				'checks'                  => self::checks(),
				'connector_name'          => \WPSwings\AIConnect\Auth\Metadata::resource_name(),
			)
		);
	}

	/**
	 * The MCP endpoint URL, as clients must use it (no trailing slash).
	 *
	 * @since 0.1.0
	 */
	public static function mcp_url(): string {
		return \WPSwings\AIConnect\Auth\Urls::resource();
	}

	/**
	 * The Connect screen's checks from the cached health results; empty before a check ran.
	 *
	 * @since 0.1.0
	 * @return list<array{id: string, label: string, status: string}>
	 */
	public static function checks(): array {
		$health = \WPSwings\AIConnect\Health\Runner::cached();
		if ( null === $health ) {
			return array();
		}

		$by_id = array();
		foreach ( $health['checks'] as $key => $check ) {
			if ( ! is_array( $check ) ) {
				continue;
			}
			$id = isset( $check['id'] ) ? (string) $check['id'] : (string) $key;
			if ( isset( $check['status'] ) ) {
				$by_id[ $id ] = (string) $check['status'];
			}
		}

		$labels = self::labels();
		$checks = array();
		foreach ( self::CHECK_IDS as $id ) {
			$status   = isset( $by_id[ $id ] ) ? $by_id[ $id ] : '';
			$checks[] = array(
				'id'     => $id,
				'label'  => $labels[ $id ],
				'status' => in_array( $status, self::STATUSES, true ) ? $status : 'not_run',
			);
		}
		return $checks;
	}

	/**
	 * Chip labels.
	 *
	 * @since 0.1.0
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'https'       => __( 'Public HTTPS', 'wpswings-ai-connect' ),
			'auth_header' => __( 'Authorization header', 'wpswings-ai-connect' ),
			'well_known'  => __( 'Sign-in discovery', 'wpswings-ai-connect' ),
		);
	}
}
