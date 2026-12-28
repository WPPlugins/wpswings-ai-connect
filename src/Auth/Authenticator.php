<?php
/**
 * Contract: turn an incoming MCP request into a Context, or explain how to sign in.
 *
 * The MCP transport calls authenticate() once per request. A null result means
 * HTTP 401 with challenge() as the WWW-Authenticate header.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

interface Authenticator {

	/**
	 * Resolve the caller. Must not send output or headers.
	 *
	 * @param \WP_REST_Request $request The MCP request.
	 * @return Context|null Null when the request is not authenticated (missing, expired or revoked credentials).
	 */
	public function authenticate( \WP_REST_Request $request ): ?Context;

	/**
	 * Value for the WWW-Authenticate header of a 401 response.
	 *
	 * @param string $error Optional RFC 6750 error code, e.g. "invalid_token".
	 */
	public function challenge( string $error = '' ): string;
}
