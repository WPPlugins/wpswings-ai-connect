<?php
/**
 * REST route for the MCP endpoint.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Registers POST /wps-ai/v1/mcp and adapts the REST server to Streamable HTTP.
 *
 * @since 0.1.0
 */
final class Controller {

	/**
	 * REST namespace.
	 *
	 * @since 0.1.0
	 */
	const ROUTE_NAMESPACE = 'wps-ai/v1';

	/**
	 * Route within the namespace.
	 *
	 * @since 0.1.0
	 */
	const ROUTE = '/mcp';

	/**
	 * Register the route: POST goes to the server, GET and DELETE get 405.
	 *
	 * @since 0.1.0
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'handle' ),
					// Authentication happens inside Server, so the 401 can carry our WWW-Authenticate header.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'GET, PUT, PATCH, DELETE',
					'callback'            => array( self::class, 'method_not_allowed' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * POST: a fresh Server per request, so nothing carries over in a long-lived PHP worker.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request The MCP request.
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		return ( new Server() )->handle( $request );
	}

	/**
	 * Headers a browser client on an allowed origin may send to the MCP route.
	 *
	 * @since 0.1.0
	 * @param string[]              $headers Allowed request headers.
	 * @param \WP_REST_Request|null $request The request.
	 * @return string[]
	 */
	public static function cors_allowed_headers( $headers, $request = null ) {
		if ( is_array( $headers ) && self::is_mcp_request( $request ) ) {
			$headers[] = 'MCP-Protocol-Version';
			// 2026-07-28 request headers.
			$headers[] = 'Mcp-Method';
			$headers[] = 'Mcp-Name';
		}
		return $headers;
	}

	/**
	 * Response headers a browser client may read: the OAuth challenge on a 401.
	 *
	 * @since 0.1.0
	 * @param string[]              $headers Exposed response headers.
	 * @param \WP_REST_Request|null $request The request.
	 * @return string[]
	 */
	public static function cors_exposed_headers( $headers, $request = null ) {
		if ( is_array( $headers ) && self::is_mcp_request( $request ) ) {
			$headers[] = 'WWW-Authenticate';
		}
		return $headers;
	}

	/**
	 * GET, PUT, PATCH and DELETE: POST only, with no SSE streams and no sessions.
	 *
	 * @since 0.1.0
	 */
	public static function method_not_allowed(): \WP_REST_Response {
		return Server::http( array( 'error' => 'method_not_allowed' ), 405, array( 'Allow' => 'POST' ) );
	}

	/**
	 * Let invalid JSON reach the server, which answers it with JSON-RPC -32700.
	 *
	 * Core rejects a body that fails to parse as JSON before any callback runs.
	 *
	 * @since 0.1.0
	 * @param mixed            $response Response so far, or a WP_Error.
	 * @param array<mixed>     $handler  Matched route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function allow_invalid_json( $response, $handler, $request ) {
		if ( $response instanceof \WP_Error && 'rest_invalid_json' === $response->get_error_code() && self::is_mcp_request( $request ) ) {
			return null;
		}
		return $response;
	}

	/**
	 * Keep "Allow: POST" on the route; core lists every registered method there.
	 *
	 * @since 0.1.0
	 * @param mixed            $response Response.
	 * @param \WP_REST_Server  $server   REST server.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function set_allow_header( $response, $server, $request ) {
		if ( $response instanceof \WP_HTTP_Response && self::is_mcp_request( $request ) ) {
			$response->header( 'Allow', 'POST' );
		}
		return $response;
	}

	/**
	 * Send 202 Accepted with an empty body; core would print "null".
	 *
	 * @since 0.1.0
	 * @param bool             $served  Whether the request was already served.
	 * @param mixed            $result  Response being sent (status and headers are already out).
	 * @param \WP_REST_Request $request The request.
	 */
	public static function send_empty_accepted( $served, $result, $request ): bool {
		if ( ! $served && $result instanceof \WP_HTTP_Response && 202 === $result->get_status() && self::is_mcp_request( $request ) ) {
			return true;
		}
		return (bool) $served;
	}

	/**
	 * Whether a request targets the MCP route.
	 *
	 * @since 0.1.0
	 * @param mixed $request The request.
	 */
	private static function is_mcp_request( $request ): bool {
		return $request instanceof \WP_REST_Request && '/' . self::ROUTE_NAMESPACE . self::ROUTE === $request->get_route();
	}
}
