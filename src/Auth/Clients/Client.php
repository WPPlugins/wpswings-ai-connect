<?php
/**
 * An OAuth client known to the site.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth\Clients;

defined( 'ABSPATH' ) || exit;

/**
 * Value object for a public OAuth client registered through CIMD or DCR.
 *
 * @since 0.1.0
 */
final class Client {

	const SOURCE_CIMD = 'cimd';
	const SOURCE_DCR  = 'dcr';

	/**
	 * Client id: the metadata URL (CIMD) or wpsai_ + 32 hex (DCR).
	 *
	 * @var string
	 */
	private $client_id;

	/**
	 * Display name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Home page of the client.
	 *
	 * @var string
	 */
	private $client_uri;

	/**
	 * Logo URL. Never loaded by the plugin (privacy); kept for reference.
	 *
	 * @var string
	 */
	private $logo_uri;

	/**
	 * Exact redirect URIs.
	 *
	 * @var string[]
	 */
	private $redirect_uris;

	/**
	 * Source: cimd or dcr.
	 *
	 * @var string
	 */
	private $source;

	/**
	 * Build a client.
	 *
	 * @since 0.1.0
	 * @param string   $client_id     Client id.
	 * @param string   $name          Display name.
	 * @param string   $client_uri    Home page.
	 * @param string   $logo_uri      Logo URL.
	 * @param string[] $redirect_uris Exact redirect URIs.
	 * @param string   $source        cimd or dcr.
	 */
	public function __construct( string $client_id, string $name, string $client_uri, string $logo_uri, array $redirect_uris, string $source ) {
		$this->client_id     = $client_id;
		$this->name          = $name;
		$this->client_uri    = $client_uri;
		$this->logo_uri      = $logo_uri;
		$this->redirect_uris = array_values( $redirect_uris );
		$this->source        = $source;
	}

	/**
	 * Client id.
	 *
	 * @since 0.1.0
	 */
	public function client_id(): string {
		return $this->client_id;
	}

	/**
	 * Display name.
	 *
	 * @since 0.1.0
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Home page.
	 *
	 * @since 0.1.0
	 */
	public function client_uri(): string {
		return $this->client_uri;
	}

	/**
	 * Logo URL.
	 *
	 * @since 0.1.0
	 */
	public function logo_uri(): string {
		return $this->logo_uri;
	}

	/**
	 * Exact redirect URIs.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public function redirect_uris(): array {
		return $this->redirect_uris;
	}

	/**
	 * Source: cimd or dcr.
	 *
	 * @since 0.1.0
	 */
	public function source(): string {
		return $this->source;
	}

	/**
	 * Whether the URI is one of the registered redirect URIs. Exact match, except that an http redirect
	 * to a loopback host may use any port (RFC 8252 section 7.3, OAuth 2.1 section 8.4.2): native apps
	 * such as Claude Code register `http://localhost/callback` and listen on whatever port is free.
	 *
	 * @since 0.1.0
	 * @param string $uri Redirect URI from the request.
	 */
	public function has_redirect_uri( string $uri ): bool {
		if ( in_array( $uri, $this->redirect_uris, true ) ) {
			return true;
		}
		$wanted = self::loopback_key( $uri );
		if ( null === $wanted ) {
			return false;
		}
		foreach ( $this->redirect_uris as $registered ) {
			if ( self::loopback_key( $registered ) === $wanted ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Scheme, host, path and query of an http loopback URI without its port, or null for any other URI.
	 *
	 * @since 0.1.0
	 * @param string $uri URI.
	 */
	private static function loopback_key( string $uri ): ?string {
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || 'http' !== strtolower( $parts['scheme'] ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		if ( ! in_array( $host, ClientMetadata::LOOPBACK_HOSTS, true ) ) {
			return null;
		}
		if ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) ) {
			return null;
		}
		return 'http://' . $host . ( $parts['path'] ?? '' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Host shown on the consent screen: the client URI, else the CIMD URL, else the first redirect URI.
	 *
	 * @since 0.1.0
	 */
	public function domain(): string {
		$candidates = array( $this->client_uri );
		if ( self::SOURCE_CIMD === $this->source ) {
			$candidates[] = $this->client_id;
		}
		if ( $this->redirect_uris ) {
			$candidates[] = $this->redirect_uris[0];
		}
		foreach ( $candidates as $url ) {
			$host = '' === $url ? '' : wp_parse_url( $url, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				return strtolower( $host );
			}
		}
		return '';
	}
}
