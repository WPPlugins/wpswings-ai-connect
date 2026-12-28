<?php
/**
 * REST copies of the discovery documents, for hosts where /.well-known does not reach WordPress.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET wps-ai/v1/oauth/protected-resource, GET wps-ai/v1/oauth/authorization-server and the empty key set
 * at GET wps-ai/v1/oauth/jwks.
 *
 * @since 0.1.0
 */
final class MetadataController {

	/**
	 * Add the hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the public routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			Urls::REST_NAMESPACE,
			'/oauth/protected-resource',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'protected_resource' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			Urls::REST_NAMESPACE,
			'/oauth/authorization-server',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'authorization_server' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			Urls::REST_NAMESPACE,
			'/oauth/jwks',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'jwks' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The empty JSON Web Key Set.
	 *
	 * @since 0.1.0
	 */
	public function jwks(): WP_REST_Response {
		return $this->respond( Metadata::jwks() );
	}

	/**
	 * Protected Resource Metadata.
	 *
	 * @since 0.1.0
	 */
	public function protected_resource(): WP_REST_Response {
		return $this->respond( Metadata::protected_resource() );
	}

	/**
	 * Authorization Server Metadata.
	 *
	 * @since 0.1.0
	 */
	public function authorization_server(): WP_REST_Response {
		return $this->respond( Metadata::authorization_server() );
	}

	/**
	 * A response carrying the document and the shared headers.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $document Metadata document.
	 */
	private function respond( array $document ): WP_REST_Response {
		return new WP_REST_Response( $document, 200, Metadata::headers() );
	}
}
