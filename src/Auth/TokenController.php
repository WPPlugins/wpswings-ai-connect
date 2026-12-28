<?php
/**
 * POST wps-ai/v1/oauth/token (docs/ARCHITECTURE.md, section 9; OAuth 2.1 sections 4.1.3 and 4.3).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Auth\Clients\Client;
use WPSwings\AIConnect\Auth\Clients\ClientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The authorization_code and refresh_token grants, for public clients with PKCE.
 *
 * @since 0.1.0
 */
class TokenController {

	/**
	 * PKCE code verifier (RFC 7636, section 4.1).
	 *
	 * @since 0.1.0
	 */
	const VERIFIER_PATTERN = '/^[A-Za-z0-9._~-]{43,128}$/';

	/**
	 * Client lookup.
	 *
	 * @var ClientRepository
	 */
	private $clients;

	/**
	 * Code storage.
	 *
	 * @var AuthCodeRepository
	 */
	private $codes;

	/**
	 * Token storage.
	 *
	 * @var TokenService
	 */
	private $tokens;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param ClientRepository   $clients Client lookup.
	 * @param AuthCodeRepository $codes   Code storage.
	 * @param TokenService       $tokens  Token storage.
	 */
	public function __construct( ClientRepository $clients, AuthCodeRepository $codes, TokenService $tokens ) {
		$this->clients = $clients;
		$this->codes   = $codes;
		$this->tokens  = $tokens;
	}

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register the public route.
	 *
	 * @since 0.1.0
	 */
	public function register_route(): void {
		register_rest_route(
			Urls::REST_NAMESPACE,
			'/oauth/token',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle a token request.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$params     = $request->get_body_params();
		$grant_type = self::param( $params, 'grant_type' );
		if ( '' === $grant_type ) {
			return self::error( 'invalid_request', 'grant_type is required.' );
		}
		if ( 'authorization_code' !== $grant_type && 'refresh_token' !== $grant_type ) {
			return self::error( 'unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.' );
		}

		$client_id = self::param( $params, 'client_id' );
		if ( '' === $client_id ) {
			return self::error( 'invalid_request', 'client_id is required.' );
		}
		// Known clients only: a metadata document is fetched at authorization (after sign-in), never here.
		$client = $this->clients->find_known( $client_id );
		if ( null === $client ) {
			return self::error( 'invalid_client', 'Unknown client.', 401 );
		}

		$response = 'authorization_code' === $grant_type
			? $this->exchange_code( $client, $params )
			: $this->refresh( $client, $params );

		if ( 200 === $response->get_status() ) {
			$this->clients->touch_last_used( $client->client_id() );
		}
		return $response;
	}

	/**
	 * The authorization_code grant.
	 *
	 * @since 0.1.0
	 * @param Client               $client Client.
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function exchange_code( Client $client, array $params ): \WP_REST_Response {
		$code         = self::param( $params, 'code' );
		$redirect_uri = self::param( $params, 'redirect_uri' );
		$verifier     = self::param( $params, 'code_verifier' );
		if ( '' === $code || '' === $redirect_uri || '' === $verifier ) {
			return self::error( 'invalid_request', 'code, redirect_uri and code_verifier are required.' );
		}
		if ( 1 !== preg_match( self::VERIFIER_PATTERN, $verifier ) ) {
			return self::error( 'invalid_request', 'code_verifier must be 43 to 128 characters of [A-Za-z0-9-._~].' );
		}

		$row = $this->codes->find( $code );
		if ( null === $row ) {
			return self::error( 'invalid_grant', 'Unknown authorization code.' );
		}
		// Checked before expiry: a replayed code revokes what it issued even after the 60 seconds.
		if ( null !== $row['used_at'] ) {
			$this->tokens->revoke_family( (string) $row['family_id'] );
			return self::error( 'invalid_grant', 'The authorization code was already used.' );
		}
		if ( TokenService::is_expired( $row ) ) {
			return self::error( 'invalid_grant', 'The authorization code expired.' );
		}
		if ( $client->client_id() !== $row['client_id'] ) {
			return self::error( 'invalid_grant', 'The authorization code was issued to another client.' );
		}
		if ( $redirect_uri !== $row['redirect_uri'] ) {
			return self::error( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
		}
		if ( ! hash_equals( (string) $row['code_challenge'], self::challenge( $verifier ) ) ) {
			return self::error( 'invalid_grant', 'code_verifier does not match the code challenge.' );
		}
		$resource_url = self::param( $params, 'resource' );
		if ( '' !== $resource_url && $resource_url !== $row['resource'] ) {
			return self::error( 'invalid_target', 'resource does not match the authorization request.' );
		}

		$user_id = (int) $row['user_id'];
		$scopes  = Scopes::grantable( explode( ' ', (string) $row['scopes'] ), $user_id );
		if ( false === get_userdata( $user_id ) || ! $scopes ) {
			return self::error( 'invalid_grant', 'The user who approved this request can no longer grant it.' );
		}

		// The new pair is stored before the code is marked used. Marked first, a replay landing between the
		// two steps would revoke the family before the pair existed, and the pair would stay valid.
		$family_id = TokenService::new_family_id();
		$tokens    = $this->tokens->issue_pair( $client, $user_id, implode( ' ', $scopes ), (string) $row['resource'], $family_id );
		if ( null === $tokens ) {
			return self::tokens( null );
		}
		if ( ! $this->codes->mark_used( (int) $row['id'], $family_id ) ) {
			// Another request used the code first: treat it as a replay and revoke both families.
			$current = $this->codes->find( $code );
			$this->tokens->revoke_family( null === $current ? '' : (string) $current['family_id'] );
			$this->tokens->revoke_family( $family_id );
			return self::error( 'invalid_grant', 'The authorization code was already used.' );
		}

		return self::tokens( $tokens );
	}

	/**
	 * The refresh_token grant: single use, rotated within the same family.
	 *
	 * @since 0.1.0
	 * @param Client               $client Client.
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function refresh( Client $client, array $params ): \WP_REST_Response {
		$token = self::param( $params, 'refresh_token' );
		if ( '' === $token ) {
			return self::error( 'invalid_request', 'refresh_token is required.' );
		}

		$row = $this->tokens->find_refresh( $token );
		if ( null === $row || $client->client_id() !== $row['client_id'] ) {
			return self::error( 'invalid_grant', 'Unknown refresh token.' );
		}
		$family_id = (string) $row['family_id'];
		if ( null !== $row['revoked_at'] ) {
			// A rotated or revoked refresh token came back: assume it was stolen.
			$this->tokens->revoke_family( $family_id );
			return self::error( 'invalid_grant', 'The refresh token was already used or revoked.' );
		}
		if ( TokenService::is_expired( $row ) ) {
			return self::error( 'invalid_grant', 'The refresh token expired.' );
		}
		$resource_url = self::param( $params, 'resource' );
		if ( '' !== $resource_url && $resource_url !== $row['resource'] ) {
			return self::error( 'invalid_target', 'resource does not match the original grant.' );
		}

		$original = explode( ' ', (string) $row['scopes'] );
		$scope    = self::param( $params, 'scope' );
		$wanted   = '' === $scope ? $original : Scopes::parse( $scope );
		if ( null === $wanted || array_diff( $wanted, $original ) ) {
			return self::error( 'invalid_scope', 'scope must be a subset of the original grant.' );
		}

		$user_id = (int) $row['user_id'];
		if ( false === get_userdata( $user_id ) ) {
			$this->tokens->revoke_family( $family_id );
			return self::error( 'invalid_grant', 'The user of this grant no longer exists.' );
		}
		// Capabilities are read again, so a demoted user's next tokens narrow too.
		$scopes = Scopes::grantable( $wanted, $user_id );
		if ( ! $scopes ) {
			return self::error( 'invalid_scope', 'The user can no longer grant the requested scopes.' );
		}

		// Stored before the old token is consumed, so reuse detection or a revoke that lands in between
		// also revokes the new pair (consumed first, the pair would be inserted after the revoke).
		$tokens = $this->tokens->issue_pair( $client, $user_id, implode( ' ', $scopes ), (string) $row['resource'], $family_id );
		if ( null === $tokens ) {
			return self::tokens( null );
		}
		if ( ! $this->tokens->consume_refresh( (int) $row['id'] ) ) {
			$this->tokens->revoke_family( $family_id );
			return self::error( 'invalid_grant', 'The refresh token was already used or revoked.' );
		}

		return self::tokens( $tokens );
	}

	/**
	 * S256 code challenge of a verifier: base64url( sha256( verifier ) ) without padding.
	 *
	 * @since 0.1.0
	 * @param string $verifier Code verifier.
	 */
	public static function challenge( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE S256 (RFC 7636).
	}

	/**
	 * Success response.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed>|null $tokens Issued pair, or null when storing failed.
	 */
	private static function tokens( ?array $tokens ): \WP_REST_Response {
		if ( null === $tokens ) {
			return self::error( 'server_error', 'The tokens could not be stored.', 500 );
		}
		return self::no_store( new \WP_REST_Response( $tokens, 200 ) );
	}

	/**
	 * OAuth error response (RFC 6749, section 5.2).
	 *
	 * @since 0.1.0
	 * @param string $error       Error code.
	 * @param string $description Developer-facing description.
	 * @param int    $status      HTTP status.
	 */
	private static function error( string $error, string $description, int $status = 400 ): \WP_REST_Response {
		return self::no_store(
			new \WP_REST_Response(
				array(
					'error'             => $error,
					'error_description' => $description,
				),
				$status
			)
		);
	}

	/**
	 * Token responses must not be cached.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * A string body parameter, or ''.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $params Body parameters.
	 * @param string               $name   Name.
	 */
	private static function param( array $params, string $name ): string {
		return isset( $params[ $name ] ) && is_string( $params[ $name ] ) ? $params[ $name ] : '';
	}
}
