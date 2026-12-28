<?php
/**
 * Base class of the admin screens' REST endpoints (docs/ARCHITECTURE.md, section 9: wps-ai/v1/admin/*).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only, from the admin screens: a valid wp_rest nonce (api-fetch sends it) and no
 * Application Password.
 *
 * @since 0.1.0
 */
abstract class AbstractController {

	/**
	 * REST namespace.
	 *
	 * @since 0.1.0
	 */
	const REST_NAMESPACE = 'wps-ai/v1';

	/**
	 * Route base under the namespace.
	 *
	 * @since 0.1.0
	 */
	const BASE = 'admin';

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the controller's routes with route().
	 *
	 * @since 0.1.0
	 */
	abstract public function register_routes(): void;

	/**
	 * Register one route under wps-ai/v1/admin/, guarded by permission().
	 *
	 * @since 0.1.0
	 * @param string               $path Path after admin/, without a leading slash.
	 * @param array<string, mixed> $args register_rest_route() endpoint arguments; permission_callback is set here.
	 */
	protected function route( string $path, array $args ): void {
		$args['permission_callback'] = array( $this, 'permission' );
		register_rest_route( self::REST_NAMESPACE, '/' . self::BASE . '/' . ltrim( $path, '/' ), $args );
	}

	/**
	 * Only administrators may use the admin endpoints, and only from the admin screens.
	 *
	 * WordPress checks the wp_rest nonce for cookie logins only. A request signed with an Application
	 * Password, or a token from another authentication plugin, carries no nonce, so it is refused here:
	 * otherwise an AI tool holding an administrator's Application Password could approve its own held
	 * requests or change its own permissions.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request|null $request The request (always passed by the REST server).
	 * @return true|\WP_Error
	 */
	public function permission( $request = null ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'Only administrators can manage AI connections.', 'wpswings-ai-connect' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		if ( null !== rest_get_authenticated_app_password() || ! self::has_valid_nonce( $request ) ) {
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'These settings can only be changed from the plugin\'s admin screens. Reload the page and try again.', 'wpswings-ai-connect' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Whether the request carries a valid wp_rest nonce for the current user, in the X-WP-Nonce header
	 * or the _wpnonce parameter, the two places WordPress reads it from.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request|null $request The request.
	 */
	private static function has_valid_nonce( $request ): bool {
		if ( ! $request instanceof \WP_REST_Request ) {
			return false;
		}
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( null === $nonce || '' === $nonce ) {
			$nonce = $request->get_param( '_wpnonce' );
		}
		return is_string( $nonce ) && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Success response.
	 *
	 * @since 0.1.0
	 * @param mixed $data   Response data.
	 * @param int   $status HTTP status.
	 */
	protected function success( $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Error response.
	 *
	 * @since 0.1.0
	 * @param string $code    Error code (wps_ai_*).
	 * @param string $message Message for the administrator.
	 * @param int    $status  HTTP status.
	 */
	protected function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
