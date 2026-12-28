<?php
/**
 * Whether a connection is still allowed to act (docs/ARCHITECTURE.md, section 4).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Answers "may work started by this connection still run?" for deferred work such as approved jobs
 * and bulk jobs, which run after the request that started them has ended.
 *
 * @since 0.1.0
 */
class Connections {

	/**
	 * Whether the connection that started some work is still live.
	 *
	 * - oauth: the user still has a live grant for the client (a refresh token neither revoked nor expired).
	 * - app_password: the Application Password with this UUID still exists for the user.
	 * - cookie: the user still exists (a browser session is not tracked after the request).
	 *
	 * Always false when the user no longer exists or the method is unknown. Capabilities and scopes are
	 * not checked here; callers re-check those as usual.
	 *
	 * @since 0.1.0
	 * @param int    $user_id     User the work runs as.
	 * @param string $auth_method One of the Context::METHOD_* values.
	 * @param string $client_id   OAuth client id (oauth only).
	 * @param string $credential  Application Password UUID (app_password only).
	 */
	public static function is_live( int $user_id, string $auth_method, string $client_id = '', string $credential = '' ): bool {
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return false;
		}

		if ( Context::METHOD_OAUTH === $auth_method ) {
			return '' !== $client_id && ( new TokenService() )->has_live_grant( $user_id, $client_id );
		}

		if ( Context::METHOD_APP_PASSWORD === $auth_method ) {
			if ( '' === $credential || ! class_exists( '\WP_Application_Passwords' ) ) {
				return false;
			}
			return null !== \WP_Application_Passwords::get_user_application_password( $user_id, $credential );
		}

		return Context::METHOD_COOKIE === $auth_method;
	}

	/**
	 * The credential to store with deferred work started by the current request: the UUID of the
	 * Application Password it used, or '' for OAuth and cookie requests. Pass it to is_live() later.
	 *
	 * @since 0.1.0
	 */
	public static function credential(): string {
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return '';
		}
		$uuid = rest_get_authenticated_app_password();
		return is_string( $uuid ) ? $uuid : '';
	}
}
