<?php
/**
 * Check: the /.well-known/ sign-in documents reach WordPress.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Auth\Urls;
use WPSwings\AIConnect\Auth\WellKnown as Discovery;
use WPSwings\AIConnect\Health\Check;
use WPSwings\AIConnect\Health\Loopback;

defined( 'ABSPATH' ) || exit;

/**
 * Two parts. The authorization server metadata must be found where MCP clients look for it, in the
 * order they try (the MCP TypeScript SDK's discovery): without it nobody can sign in, so this fails.
 * The protected resource document is only a warning: clients fall back to its REST copy.
 *
 * @since 0.1.0
 */
final class WellKnown implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'well_known';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Sign-in discovery', 'wpswings-ai-connect' );
	}

	/**
	 * Run. Tests again each time: the day-long cache of WellKnown::works() is refreshed here.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$server = self::find_authorization_server();
		if ( $server instanceof \WP_Error ) {
			return Loopback::untested( $server );
		}
		if ( 'ok' !== $server['result'] ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'AI apps cannot find the sign-in server', 'wpswings-ai-connect' ),
				'message' => self::problem( $server ),
				'fix'     => '' === self::issuer_path()
					? __( 'Make your server pass `/.well-known/oauth-authorization-server` to WordPress. Turn on pretty permalinks in Settings › Permalinks. On Nginx, remove any rule that answers `/.well-known/` itself; on Apache, check that no rule above `# BEGIN WordPress` stops these paths.', 'wpswings-ai-connect' )
					: __( 'Your site is in a subfolder, so AI apps look for `.well-known/openid-configuration` inside it. Make your server pass that address to WordPress and turn on pretty permalinks in Settings › Permalinks. If another site at your domain root answers these addresses, it must return 404 for them.', 'wpswings-ai-connect' ),
			);
		}

		delete_transient( Discovery::OK_TRANSIENT );
		if ( Discovery::works() ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'AI apps can find the sign-in server, and the /.well-known sign-in documents are served.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}
		return array(
			'status'  => 'warn',
			'title'   => __( '/.well-known addresses do not reach WordPress', 'wpswings-ai-connect' ),
			'message' => __( 'Most AI clients fall back to the copies in the REST API, but some look only at /.well-known/.', 'wpswings-ai-connect' ),
			'fix'     => __( 'Make your server pass `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server` to WordPress. On Nginx, remove any rule that answers `/.well-known/` itself; on Apache, check that no rule above `# BEGIN WordPress` stops these paths.', 'wpswings-ai-connect' ),
		);
	}

	/**
	 * The URLs MCP clients try for the authorization server metadata of an issuer, in their order
	 * (RFC 8414 section 3, then OpenID Connect Discovery), each with the document type expected there.
	 *
	 * @since 0.1.0
	 * @param string $issuer Issuer URL, no trailing slash.
	 * @return array<int, array{url: string, type: string}>
	 */
	public static function discovery_urls( string $issuer ): array {
		$parts  = wp_parse_url( $issuer );
		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path   = untrailingslashit( (string) ( $parts['path'] ?? '' ) );
		if ( '' === $path ) {
			return array(
				array(
					'url'  => $origin . '/.well-known/oauth-authorization-server',
					'type' => 'oauth',
				),
				array(
					'url'  => $origin . '/.well-known/openid-configuration',
					'type' => 'openid',
				),
			);
		}
		return array(
			array(
				'url'  => $origin . '/.well-known/oauth-authorization-server' . $path,
				'type' => 'oauth',
			),
			array(
				'url'  => $origin . '/.well-known/openid-configuration' . $path,
				'type' => 'openid',
			),
			array(
				'url'  => $origin . $path . '/.well-known/openid-configuration',
				'type' => 'openid',
			),
		);
	}

	/**
	 * Look for the metadata as a client does: a 3xx or 4xx answer moves on to the next URL; the first
	 * 200 must be our document; a 5xx stops the search, as it stops the client.
	 *
	 * @since 0.1.0
	 * @return array{result: string, url: string, code: int}|\WP_Error result is ok, none, server_error,
	 *         not_metadata or other_issuer; WP_Error when the site could not reach itself.
	 */
	private static function find_authorization_server() {
		$issuer = Urls::issuer();
		$url    = '';
		foreach ( self::discovery_urls( $issuer ) as $candidate ) {
			$url      = $candidate['url'];
			$response = Loopback::request( 'GET', $url, array( 'timeout' => 4 ) );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 500 ) {
				return array(
					'result' => 'server_error',
					'url'    => $url,
					'code'   => $code,
				);
			}
			if ( 200 !== $code ) {
				continue;
			}
			$document = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$required = array( 'issuer', 'authorization_endpoint', 'token_endpoint', 'response_types_supported' );
			if ( 'openid' === $candidate['type'] ) {
				$required = array_merge( $required, array( 'jwks_uri', 'subject_types_supported', 'id_token_signing_alg_values_supported' ) );
			}
			if ( ! is_array( $document ) || array_diff( $required, array_keys( $document ) ) ) {
				return array(
					'result' => 'not_metadata',
					'url'    => $url,
					'code'   => $code,
				);
			}
			return array(
				'result' => untrailingslashit( (string) $document['issuer'] ) === $issuer ? 'ok' : 'other_issuer',
				'url'    => $url,
				'code'   => $code,
			);
		}
		return array(
			'result' => 'none',
			'url'    => $url,
			'code'   => 0,
		);
	}

	/**
	 * What went wrong, in plain words.
	 *
	 * @since 0.1.0
	 * @param array{result: string, url: string, code: int} $server Search result.
	 */
	private static function problem( array $server ): string {
		switch ( $server['result'] ) {
			case 'server_error':
				/* translators: 1: URL, 2: HTTP status code. */
				return sprintf( __( '%1$s returned a server error (HTTP %2$d), so AI apps stop looking there.', 'wpswings-ai-connect' ), $server['url'], $server['code'] );
			case 'not_metadata':
				/* translators: %s: URL. */
				return sprintf( __( '%s answered with a page that is not the sign-in document, so AI apps cannot read it.', 'wpswings-ai-connect' ), $server['url'] );
			case 'other_issuer':
				/* translators: %s: URL. */
				return sprintf( __( '%s answered with the sign-in document of another site, so AI apps would sign in there.', 'wpswings-ai-connect' ), $server['url'] );
			default:
				/* translators: %s: the last URL checked. */
				return sprintf( __( 'None of the addresses AI apps check for the sign-in server reached it (the last one tried was %s).', 'wpswings-ai-connect' ), $server['url'] );
		}
	}

	/**
	 * Path of the issuer, '' at the domain root.
	 *
	 * @since 0.1.0
	 */
	private static function issuer_path(): string {
		return untrailingslashit( (string) wp_parse_url( Urls::issuer(), PHP_URL_PATH ) );
	}
}
