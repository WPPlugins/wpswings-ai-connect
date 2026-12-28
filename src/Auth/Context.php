<?php
/**
 * Contract: who is making this request, and what may they do.
 *
 * A Context is a value for one request. It is created by an Authenticator (see
 * Authenticator.php) and read by the MCP transport, the abilities and the safety
 * services. Nothing outside src/Auth/ creates one.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

interface Context {

	/** OAuth bearer token issued by this plugin. */
	const METHOD_OAUTH = 'oauth';

	/** WordPress Application Password (HTTP Basic). */
	const METHOD_APP_PASSWORD = 'app_password';

	/** Logged-in browser session (wp-admin chat, tests). */
	const METHOD_COOKIE = 'cookie';

	/**
	 * WordPress user id the request acts as. Always greater than 0: an unauthenticated
	 * request never gets a Context.
	 */
	public function user_id(): int;

	/**
	 * OAuth client id (a URL for Client ID Metadata Documents, an opaque id for DCR clients),
	 * or an empty string for Application Passwords and cookies.
	 */
	public function client_id(): string;

	/**
	 * How the request authenticated: one of the METHOD_* constants.
	 */
	public function auth_method(): string;

	/**
	 * Scopes granted to this request: any of "wps.read", "wps.write", "wps.admin", "wps.customers".
	 *
	 * @return string[]
	 */
	public function scopes(): array;

	/**
	 * Whether the request carries a given scope.
	 *
	 * @param string $scope Scope name.
	 */
	public function has_scope( string $scope ): bool;
}
