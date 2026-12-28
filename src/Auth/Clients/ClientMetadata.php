<?php
/**
 * Validation shared by Client ID Metadata Documents and Dynamic Client Registration.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth\Clients;

defined( 'ABSPATH' ) || exit;

/**
 * Rules for redirect URIs and the optional client fields.
 *
 * @since 0.1.0
 */
final class ClientMetadata {

	/**
	 * Hosts on which plain http redirect URIs are allowed (native and CLI clients).
	 *
	 * @since 0.1.0
	 */
	const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '[::1]' );

	/**
	 * Schemes never accepted as redirect URIs: they run code, read local data or are not a way back to an app.
	 *
	 * @since 0.1.0
	 */
	const BLOCKED_SCHEMES = array( 'javascript', 'vbscript', 'data', 'file', 'blob', 'filesystem', 'about', 'view-source', 'ws', 'wss', 'ftp', 'mailto', 'tel', 'sms' );

	/**
	 * Longest client name kept.
	 *
	 * @since 0.1.0
	 */
	const NAME_MAX = 200;

	/**
	 * Most redirect URIs one client may register. Native apps need two or three (localhost, 127.0.0.1,
	 * [::1]); the cap keeps an anonymous registration small.
	 *
	 * @since 0.1.0
	 */
	const MAX_REDIRECT_URIS = 10;

	/**
	 * Validate a redirect_uris value: a non-empty list of valid URIs.
	 *
	 * @since 0.1.0
	 * @param mixed $value Raw value.
	 * @return string[]|null The URIs, or null when invalid.
	 */
	public static function redirect_uris( $value ): ?array {
		if ( ! is_array( $value ) || array() === $value || array_values( $value ) !== $value || count( $value ) > self::MAX_REDIRECT_URIS ) {
			return null;
		}
		foreach ( $value as $uri ) {
			if ( ! is_string( $uri ) || ! self::is_valid_redirect_uri( $uri ) ) {
				return null;
			}
		}
		return array_values( array_unique( $value ) );
	}

	/**
	 * A redirect URI is absolute and has no fragment or credentials. Allowed: https; http on a loopback
	 * host; or a private-use scheme of a native app (RFC 8252 section 7.1, e.g. `cursor://…` or
	 * `com.example.app:/callback`), which needs no host. Schemes that run code or read local data are refused.
	 *
	 * @since 0.1.0
	 * @param string $uri URI.
	 */
	public static function is_valid_redirect_uri( string $uri ): bool {
		if ( strlen( $uri ) > 2000 || preg_match( '/\s/', $uri ) || false !== strpos( $uri, '#' ) ) {
			return false;
		}
		if ( ! preg_match( '/^([a-z][a-z0-9+.\-]*):(.+)$/i', $uri, $match ) ) {
			return false;
		}
		$scheme = strtolower( $match[1] );
		if ( in_array( $scheme, self::BLOCKED_SCHEMES, true ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( 'https' === $scheme ) {
			return ! empty( $parts['host'] );
		}
		if ( 'http' === $scheme ) {
			return ! empty( $parts['host'] ) && in_array( strtolower( $parts['host'] ), self::LOOPBACK_HOSTS, true );
		}
		// Private-use scheme: something must follow the colon besides slashes.
		return '' !== trim( $match[2], '/' );
	}

	/**
	 * Client name, sanitised and cut to 200 characters.
	 *
	 * @since 0.1.0
	 * @param mixed $value Raw value.
	 */
	public static function name( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$name = sanitize_text_field( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::NAME_MAX ) : substr( $name, 0, self::NAME_MAX );
	}

	/**
	 * An optional https URL (client_uri, logo_uri) of at most 255 characters, else ''.
	 *
	 * @since 0.1.0
	 * @param mixed $value Raw value.
	 */
	public static function https_url( $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 255 ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || 'https' !== strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) ) {
			return '';
		}
		return esc_url_raw( $value, array( 'https' ) );
	}

	/**
	 * Whether token_endpoint_auth_method is absent or none (public clients only).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $document Client metadata.
	 */
	public static function is_public( array $document ): bool {
		return ! array_key_exists( 'token_endpoint_auth_method', $document ) || 'none' === $document['token_endpoint_auth_method'];
	}

	/**
	 * Whether a client metadata document's client can work as a public client: it is public, or it
	 * prefers another method but lists none among its token_endpoint_auth_methods_supported.
	 *
	 * ChatGPT's document prefers private_key_jwt and lists none as well. This server advertises only
	 * none, so such a client uses none here, and PKCE and the exact redirect URI protect its code as
	 * for every public client. Registration (DCR) stays limited to is_public().
	 *
	 * @since NEXT
	 * @param array<string, mixed> $document Client metadata document.
	 */
	public static function can_be_public( array $document ): bool {
		if ( self::is_public( $document ) ) {
			return true;
		}
		$supported = $document['token_endpoint_auth_methods_supported'] ?? null;
		return is_array( $supported ) && in_array( 'none', $supported, true );
	}
}
