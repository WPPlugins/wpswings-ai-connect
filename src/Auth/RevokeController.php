<?php
/**
 * POST wps-ai/v1/oauth/revoke (RFC 7009).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Token revocation. Always 200 with an empty body, so callers learn nothing about unknown tokens.
 *
 * @since 0.1.0
 */
class RevokeController {

	/**
	 * Route path inside the namespace.
	 *
	 * @since 0.1.0
	 */
	const ROUTE = '/oauth/revoke';

	/**
	 * Token storage.
	 *
	 * @var TokenService
	 */
	private $tokens;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param TokenService $tokens Token storage.
	 */
	public function __construct( TokenService $tokens ) {
		$this->tokens = $tokens;
	}

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'send_empty_body' ), 10, 3 );
	}

	/**
	 * Register the public route.
	 *
	 * @since 0.1.0
	 */
	public function register_route(): void {
		register_rest_route(
			Urls::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Revoke the token when it is ours. A refresh token revokes its whole family.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$params = $request->get_body_params();
		$token  = isset( $params['token'] ) && is_string( $params['token'] ) ? $params['token'] : '';
		if ( '' === $token ) {
			$response = new \WP_REST_Response(
				array(
					'error'             => 'invalid_request',
					'error_description' => 'token is required.',
				),
				400
			);
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}

		// Public clients identify themselves (RFC 7009 section 2.1): a token is revoked only for its own client.
		$client_id = isset( $params['client_id'] ) && is_string( $params['client_id'] ) ? $params['client_id'] : '';
		if ( '' === $client_id ) {
			$response = new \WP_REST_Response(
				array(
					'error'             => 'invalid_request',
					'error_description' => 'client_id is required.',
				),
				400
			);
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}
		$this->tokens->revoke_token( $token, $client_id );

		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Send the 200 response of the revoke route with an empty body instead of "null".
	 *
	 * @since 0.1.0
	 * @param bool              $served  Whether the request was already served.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public static function send_empty_body( $served, $result, $request ): bool {
		if ( $served || ! $request instanceof \WP_REST_Request || ! $result instanceof \WP_HTTP_Response ) {
			return (bool) $served;
		}
		if ( '/' . Urls::REST_NAMESPACE . self::ROUTE !== $request->get_route() || 200 !== $result->get_status() ) {
			return false;
		}
		return true;
	}
}
