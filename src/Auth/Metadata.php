<?php
/**
 * OAuth discovery documents: RFC 9728 and RFC 8414.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the two metadata documents served at /.well-known and as REST copies.
 *
 * @since 0.1.0
 */
final class Metadata {

	/**
	 * Every scope the plugin knows (docs/ARCHITECTURE.md, section 4).
	 *
	 * @since 0.1.0
	 */
	const SCOPES = array( 'wps.read', 'wps.write', 'wps.admin', 'wps.customers' );

	/**
	 * Headers sent with both documents, wherever they are served.
	 *
	 * @since 0.1.0
	 * @return array<string, string>
	 */
	public static function headers(): array {
		return array(
			'Content-Type'                => 'application/json; charset=utf-8',
			'Access-Control-Allow-Origin' => '*',
			'Cache-Control'               => 'public, max-age=3600',
		);
	}

	/**
	 * Protected Resource Metadata (RFC 9728).
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function protected_resource(): array {
		return array(
			'resource'                 => Urls::resource(),
			'authorization_servers'    => array( Urls::issuer() ),
			'scopes_supported'         => self::SCOPES,
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => self::resource_name(),
		);
	}

	/**
	 * Longest site name kept in the resource name, in characters.
	 *
	 * @since 0.1.0
	 */
	const SITE_NAME_MAX = 60;

	/**
	 * The name AI apps show for this site's connection: "<site name> – <plugin name>".
	 *
	 * Agencies connect many client sites, so each connection names its site. The site name
	 * is cleaned to one line and shortened to SITE_NAME_MAX characters; with no site name it
	 * falls back to the host, then to the plugin name alone. Also used for the MCP
	 * serverInfo title (section 3) and suggested on the Connect screen.
	 *
	 * @since 0.1.0
	 */
	public static function resource_name(): string {
		$site = wp_check_invalid_utf8( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) );
		$site = trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', wp_strip_all_tags( $site ) ) );
		if ( '' === $site ) {
			$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		if ( '' === $site ) {
			return Brand::name();
		}
		if ( mb_strlen( $site ) > self::SITE_NAME_MAX ) {
			$site = rtrim( mb_substr( $site, 0, self::SITE_NAME_MAX - 1 ) ) . '…';
		}
		return $site . ' – ' . Brand::name();
	}

	/**
	 * Authorization Server Metadata (RFC 8414).
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function authorization_server(): array {
		return array(
			'issuer'                                     => Urls::issuer(),
			'authorization_endpoint'                     => Urls::authorize(),
			'token_endpoint'                             => Urls::token(),
			'registration_endpoint'                      => Urls::register(),
			'revocation_endpoint'                        => Urls::revoke(),
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                           => self::SCOPES,
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}

	/**
	 * The authorization server metadata as an OpenID Connect Discovery document, served only where
	 * the RFC 8414 URL cannot reach a site in a subdirectory.
	 *
	 * OpenID Connect Discovery requires `jwks_uri`, `subject_types_supported` and
	 * `id_token_signing_alg_values_supported`, and MCP clients refuse the document without them. The
	 * plugin issues no ID tokens: the `openid` scope is not offered, and the key set is empty.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function openid_configuration(): array {
		return array_merge(
			self::authorization_server(),
			array(
				'jwks_uri'                              => Urls::jwks(),
				'subject_types_supported'               => array( 'public' ),
				'id_token_signing_alg_values_supported' => array( 'RS256' ),
			)
		);
	}

	/**
	 * The JSON Web Key Set: empty, because the plugin signs nothing that clients verify.
	 *
	 * @since 0.1.0
	 * @return array<string, array<int, mixed>>
	 */
	public static function jwks(): array {
		return array( 'keys' => array() );
	}

	/**
	 * The document for a well-known type, or null for an unknown type.
	 *
	 * @since 0.1.0
	 * @param string $type 'protected-resource', 'authorization-server' or 'openid-configuration'.
	 * @return array<string, mixed>|null
	 */
	public static function for_type( string $type ): ?array {
		if ( 'protected-resource' === $type ) {
			return self::protected_resource();
		}
		if ( 'authorization-server' === $type ) {
			return self::authorization_server();
		}
		if ( 'openid-configuration' === $type ) {
			return self::openid_configuration();
		}
		return null;
	}
}
