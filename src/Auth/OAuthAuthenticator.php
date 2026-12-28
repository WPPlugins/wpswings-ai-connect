<?php
/**
 * The Authenticator for MCP requests (docs/ARCHITECTURE.md, sections 3 and 4).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Bearer access tokens first; without one, the WordPress login or Application Password that
 * core has already validated.
 *
 * @since 0.1.0
 */
final class OAuthAuthenticator implements Authenticator {

	/**
	 * User meta listing the Application Passwords that have called the MCP route.
	 *
	 * @since 0.1.0
	 */
	const APP_PASSWORDS_META = 'wps_ai_app_passwords';

	/**
	 * Token storage.
	 *
	 * @var TokenService
	 */
	private $tokens;

	/**
	 * Client lookup, for last_used_at.
	 *
	 * @var ClientRepository
	 */
	private $clients;

	/**
	 * Cookie and Application Password handling.
	 *
	 * @var FallbackAuthenticator
	 */
	private $fallback;

	/**
	 * RFC 6750 error remembered for challenge().
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param TokenService|null     $tokens   Token storage.
	 * @param ClientRepository|null $clients  Client lookup.
	 */
	public function __construct( ?TokenService $tokens = null, ?ClientRepository $clients = null ) {
		$this->tokens   = $tokens ? $tokens : new TokenService();
		$this->clients  = $clients ? $clients : new ClientRepository();
		$this->fallback = new FallbackAuthenticator();
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param \WP_REST_Request $request The MCP request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function authenticate( \WP_REST_Request $request ): ?Context {
		$this->error = '';
		$token       = self::bearer_token( $request );

		if ( null === $token ) {
			$context = $this->fallback->authenticate( $request );
			if ( null !== $context && Context::METHOD_APP_PASSWORD === $context->auth_method() ) {
				self::remember_app_password( $context->user_id() );
			}
			return $context;
		}

		$row = $this->tokens->validate_access( $token );
		if ( null === $row || Urls::resource() !== $row['resource'] || false === get_userdata( (int) $row['user_id'] ) ) {
			// A presented token decides the request: no falling back to a cookie.
			$this->error = 'invalid_token';
			return null;
		}

		$context = new OAuthContext( $row );
		if ( ! $context->scopes() ) {
			// The user can no longer use this site (no role, or not a member): the token grants nothing.
			$this->error = 'invalid_token';
			return null;
		}
		wp_set_current_user( (int) $row['user_id'] );
		$this->tokens->touch_last_used( (int) $row['id'] );
		$this->clients->touch_last_used( (string) $row['client_id'] );
		return $context;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $error Optional RFC 6750 error code; defaults to the one from the last authenticate().
	 */
	public function challenge( string $error = '' ): string {
		$error     = '' !== $error ? $error : $this->error;
		$challenge = sprintf(
			'Bearer resource_metadata="%s", scope="%s"',
			Urls::protected_resource_metadata(),
			implode( ' ', Metadata::SCOPES )
		);
		if ( '' !== $error && 1 === preg_match( '/^[a-z_]+$/', $error ) ) {
			$challenge .= sprintf( ', error="%s"', $error );
		}
		return $challenge;
	}

	/**
	 * The bearer token of the request, or null when there is no Bearer Authorization header.
	 * Only the request's own header counts: WordPress already maps HTTP_AUTHORIZATION and
	 * REDIRECT_HTTP_AUTHORIZATION into it (WP_REST_Server::get_headers()), and reading $_SERVER here
	 * would let a token act on requests that are not the MCP route's (no rate limit, no activity log).
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public static function bearer_token( \WP_REST_Request $request ): ?string {
		$header = (string) $request->get_header( 'authorization' );
		if ( 1 !== preg_match( '/^Bearer\s+([A-Za-z0-9._~+\/-]+=*)\s*$/i', trim( $header ), $matches ) ) {
			return null;
		}
		return $matches[1];
	}

	/**
	 * Add the Application Password of this request to the user's list, once.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 */
	private static function remember_app_password( int $user_id ): void {
		$uuid = rest_get_authenticated_app_password();
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return;
		}
		$known = get_user_meta( $user_id, self::APP_PASSWORDS_META, true );
		$known = is_array( $known ) ? $known : array();
		if ( in_array( $uuid, $known, true ) ) {
			return;
		}
		$known[] = $uuid;
		update_user_meta( $user_id, self::APP_PASSWORDS_META, $known );
	}
}
