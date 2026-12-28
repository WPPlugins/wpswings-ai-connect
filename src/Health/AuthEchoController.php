<?php
/**
 * Loopback target for the Authorization header check (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

defined( 'ABSPATH' ) || exit;

/**
 * POST wps-ai/v1/health/auth-echo: answers only whether the probe header arrived, never any header value.
 *
 * @since 0.1.0
 */
final class AuthEchoController {

	/**
	 * Hook the route.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the route.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			'wps-ai/v1',
			'/health/auth-echo',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'echo_header' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Report whether the probe value reached PHP. Any other value counts as not received.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function echo_header( \WP_REST_Request $request ): \WP_REST_Response {
		$candidates = array( (string) $request->get_header( 'authorization' ) );
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$candidates[] = wp_unslash( $_SERVER[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared to a constant, never stored or output.
			}
		}

		$received = false;
		foreach ( $candidates as $value ) {
			if ( hash_equals( AuthHeader::PROBE, trim( $value ) ) ) {
				$received = true;
				break;
			}
		}

		return new \WP_REST_Response(
			array( 'received' => $received ),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}
}
