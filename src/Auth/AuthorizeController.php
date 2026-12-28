<?php
/**
 * GET wps-ai/v1/oauth/authorize (docs/ARCHITECTURE.md, section 9; OAuth 2.1 section 4.1).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Sends signed-out visitors to the login screen, then validates an authorization request, stores it and
 * sends the browser to the consent screen.
 *
 * @since 0.1.0
 */
class AuthorizeController {

	/**
	 * Request parameters kept when the visitor is sent to the login screen.
	 *
	 * @since 0.1.0
	 */
	const OAUTH_PARAMS = array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'resource', 'scope', 'state' );

	/**
	 * PKCE code challenge: 43 to 128 unreserved characters (RFC 7636, section 4.2).
	 *
	 * @since 0.1.0
	 */
	const CHALLENGE_PATTERN = '/^[A-Za-z0-9._~-]{43,128}$/';

	/**
	 * Longest state value we carry.
	 *
	 * @since 0.1.0
	 */
	const STATE_MAX = 1024;

	/**
	 * Client lookup.
	 *
	 * @var ClientRepository
	 */
	private $clients;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param ClientRepository $clients Client lookup.
	 */
	public function __construct( ClientRepository $clients ) {
		$this->clients = $clients;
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
			'/oauth/authorize',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle the request. Never returns: shows an error page or redirects.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function handle( \WP_REST_Request $request ): void {
		// Signed-out visitors go to the login screen first, before the client is looked up (which may
		// fetch a metadata document) or anything is stored, so anonymous requests cost the site nothing.
		if ( 0 === self::signed_in_user() ) {
			add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_admin_host' ) );
			wp_safe_redirect( wp_login_url( self::self_url( $request ) ) );
			exit;
		}

		$client_id    = self::param( $request, 'client_id' );
		$redirect_uri = self::param( $request, 'redirect_uri' );
		$client       = '' === $client_id ? null : $this->clients->find( $client_id );

		if ( null === $client ) {
			self::error_page( __( 'This AI app is not known to this site, or its details could not be loaded. Start again from your AI app.', 'wpswings-ai-connect' ) );
		}
		if ( '' === $redirect_uri || ! $client->has_redirect_uri( $redirect_uri ) ) {
			self::error_page( __( 'The AI app sent a return address it has not registered, so this site will not send you back to it.', 'wpswings-ai-connect' ) );
		}

		$state = self::param( $request, 'state' );
		if ( strlen( $state ) > self::STATE_MAX ) {
			self::error_redirect( $redirect_uri, 'invalid_request', 'state is too long.', '' );
		}

		if ( 'code' !== self::param( $request, 'response_type' ) ) {
			self::error_redirect( $redirect_uri, 'unsupported_response_type', 'response_type must be code.', $state );
		}

		$challenge = self::param( $request, 'code_challenge' );
		if ( 1 !== preg_match( self::CHALLENGE_PATTERN, $challenge ) || 'S256' !== self::param( $request, 'code_challenge_method' ) ) {
			self::error_redirect( $redirect_uri, 'invalid_request', 'PKCE is required: send code_challenge with code_challenge_method S256.', $state );
		}

		if ( Urls::resource() !== self::param( $request, 'resource' ) ) {
			self::error_redirect( $redirect_uri, 'invalid_target', 'resource must be ' . Urls::resource() . '.', $state );
		}

		$scope  = self::param( $request, 'scope' );
		$scopes = Scopes::parse( '' === $scope ? Scopes::DEFAULT_REQUEST : $scope );
		if ( null === $scopes ) {
			self::error_redirect( $redirect_uri, 'invalid_scope', 'scope must be one or more of: ' . implode( ' ', Metadata::SCOPES ) . '.', $state );
		}

		$key = PendingRequest::create(
			array(
				'client_id'      => $client->client_id(),
				'redirect_uri'   => $redirect_uri,
				'state'          => $state,
				'scopes'         => $scopes,
				'resource'       => Urls::resource(),
				'code_challenge' => $challenge,
			),
			self::signed_in_user()
		);

		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_admin_host' ) );
		wp_safe_redirect( ConsentPage::url( $key ) );
		exit;
	}

	/**
	 * The signed-in user. REST requests without a nonce run as user 0 even with a login cookie, so the
	 * logged_in cookie is checked directly; it is only used to decide whether to show the login screen.
	 *
	 * @since 0.1.0
	 */
	private static function signed_in_user(): int {
		$user_id = get_current_user_id();
		if ( 0 === $user_id ) {
			$user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
		}
		return $user_id;
	}

	/**
	 * This endpoint's URL with the OAuth parameters of the request, to come back to after login.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private static function self_url( \WP_REST_Request $request ): string {
		$params = array();
		foreach ( self::OAUTH_PARAMS as $name ) {
			$value = self::param( $request, $name );
			if ( '' !== $value ) {
				$params[ $name ] = rawurlencode( $value );
			}
		}
		return add_query_arg( $params, rest_url( Urls::REST_NAMESPACE . '/oauth/authorize' ) );
	}

	/**
	 * Allow the admin host when it differs from the site host.
	 *
	 * @since 0.1.0
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_admin_host( $hosts ): array {
		$hosts = is_array( $hosts ) ? $hosts : array();
		$admin = wp_parse_url( admin_url(), PHP_URL_HOST );
		$home  = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( is_string( $admin ) && $admin !== $home && ! in_array( $admin, $hosts, true ) ) {
			$hosts[] = $admin;
		}
		return $hosts;
	}

	/**
	 * Redirect to the validated redirect URI with OAuth parameters (RFC 9207 adds iss). Exits.
	 *
	 * Only call with a redirect URI that matched the client's registration exactly.
	 *
	 * @since 0.1.0
	 * @param string                $redirect_uri Validated redirect URI.
	 * @param array<string, string> $params       Parameters to add.
	 * @param string                $state        State from the request; left out when empty.
	 * @return never
	 */
	public static function redirect_to_client( string $redirect_uri, array $params, string $state ) {
		if ( '' !== $state ) {
			$params['state'] = $state;
		}
		$params['iss'] = Urls::issuer();
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external host, validated against the client's registered redirect URIs.
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $params ), $redirect_uri ) );
		exit;
	}

	/**
	 * OAuth error redirect. Exits.
	 *
	 * @since 0.1.0
	 * @param string $redirect_uri Validated redirect URI.
	 * @param string $error        OAuth error code.
	 * @param string $description  Developer-facing description (not translated, per RFC 6749).
	 * @param string $state        State from the request.
	 * @return never
	 */
	private static function error_redirect( string $redirect_uri, string $error, string $description, string $state ) {
		self::redirect_to_client(
			$redirect_uri,
			array(
				'error'             => $error,
				'error_description' => $description,
			),
			$state
		);
	}

	/**
	 * Plain error page with status 400; used when there is no verified place to redirect to.
	 *
	 * @since 0.1.0
	 * @param string $message Message for the person.
	 * @return never
	 */
	private static function error_page( string $message ) {
		wp_die(
			esc_html( $message ),
			esc_html__( 'Cannot connect this AI app', 'wpswings-ai-connect' ),
			array( 'response' => 400 )
		);
	}

	/**
	 * A string query parameter, or ''.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @param string           $name    Parameter name.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private static function param( \WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * This endpoint's URL for a stored request, to start it again (e.g. as someone else after logging out).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $request Pending request.
	 */
	public static function url_for( array $request ): string {
		$params = array(
			'response_type'         => 'code',
			'client_id'             => (string) $request['client_id'],
			'redirect_uri'          => (string) $request['redirect_uri'],
			'code_challenge'        => (string) $request['code_challenge'],
			'code_challenge_method' => 'S256',
			'resource'              => (string) $request['resource'],
			'scope'                 => implode( ' ', array_map( 'strval', (array) $request['scopes'] ) ),
		);
		if ( '' !== (string) ( $request['state'] ?? '' ) ) {
			$params['state'] = (string) $request['state'];
		}
		return add_query_arg( array_map( 'rawurlencode', $params ), rest_url( Urls::REST_NAMESPACE . '/oauth/authorize' ) );
	}
}
