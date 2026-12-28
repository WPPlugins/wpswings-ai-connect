<?php
/**
 * Stub Authenticator used until the OAuth module lands.
 *
 * WordPress core has already validated cookies and Application Passwords for REST
 * requests before our route runs, so this only reads the current user.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticator used until OAuth lands: WordPress login and Application Passwords only.
 *
 * @since 0.1.0
 */
final class FallbackAuthenticator implements Authenticator {

	/**
	 * {@inheritdoc}
	 *
	 * @param \WP_REST_Request $request The MCP request.
	 */
	public function authenticate( \WP_REST_Request $request ): ?Context {
		$user_id = (int) get_current_user_id();
		if ( 0 === $user_id ) {
			return null;
		}
		$method = null !== rest_get_authenticated_app_password() ? Context::METHOD_APP_PASSWORD : Context::METHOD_COOKIE;
		return new FallbackContext( $user_id, $method );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $error Optional RFC 6750 error code (unused by the stub).
	 */
	public function challenge( string $error = '' ): string {
		return 'Basic realm="WordPress"';
	}
}
