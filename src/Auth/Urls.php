<?php
/**
 * URLs every OAuth piece agrees on (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Static helpers for the resource, issuer and endpoint URLs.
 *
 * @since 0.1.0
 */
final class Urls {

	/**
	 * REST namespace of the plugin.
	 *
	 * @since 0.1.0
	 */
	const REST_NAMESPACE = 'wps-ai/v1';

	/**
	 * The MCP URL: the protected resource and the audience of every token. No trailing slash.
	 *
	 * @since 0.1.0
	 */
	public static function resource(): string {
		return untrailingslashit( rest_url( self::REST_NAMESPACE . '/mcp' ) );
	}

	/**
	 * The authorization server issuer: the site URL, path kept for subdirectory installs. No trailing slash.
	 *
	 * @since 0.1.0
	 */
	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	/**
	 * Authorization endpoint.
	 *
	 * @since 0.1.0
	 */
	public static function authorize(): string {
		return self::route( 'oauth/authorize' );
	}

	/**
	 * Token endpoint.
	 *
	 * @since 0.1.0
	 */
	public static function token(): string {
		return self::route( 'oauth/token' );
	}

	/**
	 * Dynamic Client Registration endpoint.
	 *
	 * @since 0.1.0
	 */
	public static function register(): string {
		return self::route( 'oauth/register' );
	}

	/**
	 * Revocation endpoint (RFC 7009).
	 *
	 * @since 0.1.0
	 */
	public static function revoke(): string {
		return self::route( 'oauth/revoke' );
	}

	/**
	 * Empty JSON Web Key Set, named by the OpenID Connect Discovery copy of the metadata.
	 *
	 * @since 0.1.0
	 */
	public static function jwks(): string {
		return self::route( 'oauth/jwks' );
	}

	/**
	 * REST copy of the protected resource metadata.
	 *
	 * @since 0.1.0
	 */
	public static function protected_resource_rest(): string {
		return self::route( 'oauth/protected-resource' );
	}

	/**
	 * REST copy of the authorization server metadata.
	 *
	 * @since 0.1.0
	 */
	public static function authorization_server_rest(): string {
		return self::route( 'oauth/authorization-server' );
	}

	/**
	 * The path-suffixed well-known URL of the protected resource metadata (RFC 9728, section 3.1).
	 *
	 * @since 0.1.0
	 */
	public static function protected_resource_wellknown(): string {
		$path = (string) wp_parse_url( self::resource(), PHP_URL_PATH );
		return home_url( '/.well-known/oauth-protected-resource' ) . $path;
	}

	/**
	 * The metadata URL to put in the 401 challenge: the well-known URL when it reaches
	 * WordPress on this host, else the REST copy.
	 *
	 * @since 0.1.0
	 */
	public static function protected_resource_metadata(): string {
		return WellKnown::works() ? self::protected_resource_wellknown() : self::protected_resource_rest();
	}

	/**
	 * Full URL of a route in the plugin's REST namespace.
	 *
	 * @since 0.1.0
	 * @param string $path Route path after the namespace, without a leading slash.
	 */
	private static function route( string $path ): string {
		return untrailingslashit( rest_url( self::REST_NAMESPACE . '/' . $path ) );
	}
}
