<?php
/**
 * Dynamic Client Registration endpoint (RFC 7591), public clients only.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth\Clients;

use WPSwings\AIConnect\Auth\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * POST wps-ai/v1/oauth/register.
 *
 * @since 0.1.0
 */
final class DcrController {

	/**
	 * Registrations allowed per IP per hour.
	 *
	 * @since 0.1.0
	 */
	const LIMIT = 20;

	/**
	 * Largest registration request body, in bytes: ten redirect URIs of 2,000 characters fit.
	 *
	 * @since 0.1.0
	 */
	const MAX_BODY = 32 * KB_IN_BYTES;

	/**
	 * Most DCR clients created in the last day that have not received a token. Past it, registration
	 * waits, so anonymous requests from many addresses cannot fill the clients table. Clients that use
	 * a metadata document (CIMD) are not affected.
	 *
	 * @since 0.1.0
	 */
	const MAX_PENDING = 500;

	/**
	 * Transient name prefix for the per-IP counter.
	 *
	 * @since 0.1.0
	 */
	const RATE_PREFIX = 'wps_ai_dcr_';

	/**
	 * Grant types a client may register.
	 *
	 * @since 0.1.0
	 */
	const GRANT_TYPES = array( 'authorization_code', 'refresh_token' );

	/**
	 * Client storage.
	 *
	 * @var ClientRepository
	 */
	private $repository;

	/**
	 * Build the controller.
	 *
	 * @since 0.1.0
	 * @param ClientRepository $repository Client storage.
	 */
	public function __construct( ClientRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Hook the route.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the route.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			Urls::REST_NAMESPACE,
			'/oauth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Validate the metadata and register a public client.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$key   = self::RATE_PREFIX . md5( self::rate_subject() );
		$state = get_transient( $key );
		$state = is_array( $state ) && isset( $state['count'], $state['start'] ) ? $state : array(
			'count' => 0,
			'start' => time(),
		);
		if ( (int) $state['count'] >= self::LIMIT ) {
			$retry = max( 1, (int) $state['start'] + HOUR_IN_SECONDS - time() );
			return self::error( 429, 'too_many_requests', __( 'Too many registrations from this address. Try again later.', 'wpswings-ai-connect' ), array( 'Retry-After' => (string) $retry ) );
		}

		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return self::error( 400, 'invalid_client_metadata', __( 'The registration request is too large.', 'wpswings-ai-connect' ) );
		}
		$pending = $this->repository->count_unused( Client::SOURCE_DCR, DAY_IN_SECONDS );
		if ( $pending >= self::MAX_PENDING ) {
			DcrCap::note( $pending ); // Health tells the owner (WAIC-83).
			return self::error( 429, 'too_many_requests', __( 'Too many new registrations on this site. Try again later.', 'wpswings-ai-connect' ), array( 'Retry-After' => (string) HOUR_IN_SECONDS ) );
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return self::error( 400, 'invalid_client_metadata', __( 'The request body must be a JSON object.', 'wpswings-ai-connect' ) );
		}

		$redirect_uris = isset( $body['redirect_uris'] ) ? ClientMetadata::redirect_uris( $body['redirect_uris'] ) : null;
		if ( null === $redirect_uris ) {
			return self::error( 400, 'invalid_redirect_uri', __( 'redirect_uris must be a list of 1 to 10 https URIs, http URIs on localhost, 127.0.0.1 or [::1], or private-use app URIs (such as com.example.app:/callback), without fragments.', 'wpswings-ai-connect' ) );
		}
		if ( ! ClientMetadata::is_public( $body ) ) {
			return self::error( 400, 'invalid_client_metadata', __( 'Only public clients are supported: token_endpoint_auth_method must be "none".', 'wpswings-ai-connect' ) );
		}

		$grant_types = self::GRANT_TYPES;
		if ( array_key_exists( 'grant_types', $body ) ) {
			if ( ! is_array( $body['grant_types'] ) || array() === $body['grant_types'] || array_diff( $body['grant_types'], self::GRANT_TYPES ) ) {
				return self::error( 400, 'invalid_client_metadata', __( 'grant_types may contain only authorization_code and refresh_token.', 'wpswings-ai-connect' ) );
			}
			$grant_types = array_values( array_unique( $body['grant_types'] ) );
		}
		if ( array_key_exists( 'response_types', $body ) && ( ! is_array( $body['response_types'] ) || array( 'code' ) !== array_values( array_unique( $body['response_types'] ) ) ) ) {
			return self::error( 400, 'invalid_client_metadata', __( 'response_types may contain only code.', 'wpswings-ai-connect' ) );
		}

		$client = new Client(
			'wpsai_' . bin2hex( random_bytes( 16 ) ),
			ClientMetadata::name( isset( $body['client_name'] ) ? $body['client_name'] : '' ),
			ClientMetadata::https_url( isset( $body['client_uri'] ) ? $body['client_uri'] : '' ),
			ClientMetadata::https_url( isset( $body['logo_uri'] ) ? $body['logo_uri'] : '' ),
			$redirect_uris,
			Client::SOURCE_DCR
		);
		if ( ! $this->repository->save( $client ) ) {
			return self::error( 500, 'server_error', __( 'The client could not be saved.', 'wpswings-ai-connect' ) );
		}

		++$state['count'];
		set_transient( $key, $state, max( 1, (int) $state['start'] + HOUR_IN_SECONDS - time() ) );

		$data = array(
			'client_id'                  => $client->client_id(),
			'client_id_issued_at'        => time(),
			'client_name'                => $client->name(),
			'redirect_uris'              => $client->redirect_uris(),
			'grant_types'                => $grant_types,
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
		);
		if ( '' !== $client->client_uri() ) {
			$data['client_uri'] = $client->client_uri();
		}
		return new \WP_REST_Response( $data, 201, self::no_store() );
	}

	/**
	 * RFC 7591 error response.
	 *
	 * @since 0.1.0
	 * @param int                   $status      HTTP status.
	 * @param string                $code        Error code.
	 * @param string                $description Human-readable description.
	 * @param array<string, string> $headers     Extra headers.
	 */
	private static function error( int $status, string $code, string $description, array $headers = array() ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'error'             => $code,
				'error_description' => $description,
			),
			$status,
			array_merge( self::no_store(), $headers )
		);
	}

	/**
	 * Headers that stop caching of registration responses.
	 *
	 * @since 0.1.0
	 * @return array<string, string>
	 */
	private static function no_store(): array {
		return array(
			'Cache-Control' => 'no-store',
			'Pragma'        => 'no-cache',
		);
	}

	/**
	 * What the rate limits count: the caller's IPv4 address, or the /64 network of an IPv6 address, since
	 * one IPv6 host usually controls a whole /64 and could rotate through it.
	 *
	 * @since 0.1.0
	 */
	public static function rate_subject(): string {
		$ip     = self::client_ip();
		$packed = false !== strpos( $ip, ':' ) ? inet_pton( $ip ) : false;
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}
		if ( 0 === strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) ); // IPv4-mapped: count the IPv4 address.
		}
		return inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Address of the caller as seen by PHP. Proxy headers are not trusted: anyone can set them.
	 *
	 * @since 0.1.0
	 */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return '' === $ip ? 'unknown' : $ip;
	}
}
