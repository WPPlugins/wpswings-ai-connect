<?php
/**
 * The outside check: a WPSwings service tries to reach the MCP URL from the internet.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

use WPSwings\AIConnect\Auth\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Self-tests run from inside the server, so they cannot see a firewall or CDN in front of it.
 *
 * Runs only when an administrator clicks the button on the Health screen. It sends only the MCP
 * URL and stores nothing; the result is shown once and is not cached.
 *
 * Service contract (the service lives in a private WPSwings repo):
 * - Request: POST, JSON body `{ "url": "<MCP URL>" }`.
 * - Response: HTTP 200, JSON `{ "reachable": bool, "status": int, "error": string, "blocked_by": string }`.
 *   status is the HTTP status the service got (0 when there was no response); error is one of
 *   dns, connect, timeout, tls or empty; blocked_by is cloudflare, waf or empty.
 * - Deadline: the service gives up on the site after 15 seconds and answers with error timeout,
 *   well inside TIMEOUT, so a slow site gets the timeout fix rather than "could not run".
 *
 * @since 0.1.0
 */
final class Probe {

	/**
	 * Address of the probe service. Empty until the service is live, which keeps the button off.
	 *
	 * @since 0.1.0
	 */
	const SERVICE_URL = '';

	/**
	 * Seconds to wait for the service, which waits at most 15 seconds for the site. Below the
	 * common 30-second max_execution_time, so the request itself is not cut off.
	 *
	 * @since 0.1.0
	 */
	const TIMEOUT = 25;

	/**
	 * The service address, or '' when there is none. Only https addresses are used.
	 *
	 * @since 0.1.0
	 */
	public static function service_url(): string {
		/**
		 * Filters the address of the outside-check service. Return '' to turn the check off.
		 *
		 * @since 0.1.0
		 *
		 * @param string $url Service address; only https addresses are used.
		 */
		$url = apply_filters( 'wps_ai_probe_service_url', self::SERVICE_URL );
		if ( ! is_string( $url ) || '' === $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return '';
		}
		return esc_url_raw( $url );
	}

	/**
	 * Whether the outside check can run.
	 *
	 * @since 0.1.0
	 */
	public static function available(): bool {
		return '' !== self::service_url();
	}

	/**
	 * Ask the service to reach the MCP URL and explain the answer.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> A result in the shape of Check::run(), plus run_at.
	 */
	public static function run(): array {
		$service = self::service_url();
		if ( '' === $service ) {
			return self::with_time( self::unavailable() );
		}

		$response = wp_safe_remote_post(
			$service,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				// A plain user agent: WordPress's default would send the WordPress version and the home URL.
				'user-agent'  => 'WPSwings-AI-Connect/' . WPS_AI_VERSION,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => (string) wp_json_encode( array( 'url' => Urls::resource() ) ),
			)
		);

		$answer = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response )
			? null
			: json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $answer ) || ! isset( $answer['reachable'] ) ) {
			return self::with_time( self::service_failed() );
		}

		return self::with_time(
			self::explain(
				(bool) $answer['reachable'],
				isset( $answer['status'] ) ? (int) $answer['status'] : 0,
				isset( $answer['error'] ) ? (string) $answer['error'] : '',
				isset( $answer['blocked_by'] ) ? (string) $answer['blocked_by'] : ''
			)
		);
	}

	/**
	 * Turn the service's answer into a result with a fix.
	 *
	 * @since 0.1.0
	 * @param bool   $reachable  The service got an answer from the MCP URL.
	 * @param int    $status     HTTP status it got, 0 for none.
	 * @param string $error      dns, connect, timeout, tls or ''.
	 * @param string $blocked_by cloudflare, waf or ''.
	 * @return array<string, mixed>
	 */
	public static function explain( bool $reachable, int $status, string $error, string $blocked_by ): array {
		if ( $reachable && 401 === $status && '' === $blocked_by ) {
			return array(
				'status'  => 'pass',
				'title'   => __( 'AI clients can reach your site from outside', 'wpswings-ai-connect' ),
				'message' => __( 'The checker reached the MCP endpoint from the internet and was asked to sign in, as expected.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}

		if ( 'dns' === $error ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'Your site’s address cannot be found from outside', 'wpswings-ai-connect' ),
				'message' => __( 'The checker could not look up your domain.', 'wpswings-ai-connect' ),
				'fix'     => __( 'AI clients need a public domain. If this site runs on your computer or a private network, use a public test site. Otherwise check the domain’s DNS records with your registrar or host.', 'wpswings-ai-connect' ),
			);
		}

		if ( 'tls' === $error ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'Your HTTPS certificate is not trusted from outside', 'wpswings-ai-connect' ),
				'message' => __( 'The checker reached your server, but the certificate was missing, expired or self-signed.', 'wpswings-ai-connect' ),
				'fix'     => __( 'Install a certificate from a public authority, such as the free Let’s Encrypt certificate most hosts offer, then run the check again.', 'wpswings-ai-connect' ),
			);
		}

		if ( 'connect' === $error || 'timeout' === $error ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'Your site does not answer requests from outside', 'wpswings-ai-connect' ),
				'message' => 'timeout' === $error
					? __( 'The checker waited for your site but got no answer.', 'wpswings-ai-connect' )
					: __( 'The checker could not open a connection to your site.', 'wpswings-ai-connect' ),
				'fix'     => sprintf(
					/* translators: %s: the plugin's REST path, such as /wp-json/wps-ai/. */
					__( 'A firewall may only let in visitors from some countries or networks, or the site may be private. Ask your host to allow HTTPS requests from anywhere to `%s` and `/.well-known/`.', 'wpswings-ai-connect' ),
					self::rest_path()
				),
			);
		}

		if ( 'cloudflare' === $blocked_by ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'Cloudflare blocks AI clients', 'wpswings-ai-connect' ),
				'message' => self::got_status( $status ),
				'fix'     => __( 'Cloudflare treats AI clients as bots. Add a rule that skips its bot and security checks for this plugin’s addresses, then run the check again.', 'wpswings-ai-connect' ),
				'details' => array(
					array(
						'title' => __( 'In Cloudflare: Security › WAF › Custom rules › Create rule', 'wpswings-ai-connect' ),
						'text'  => __( 'Use this expression, choose the action “Skip”, and tick every remaining custom rule, rate limiting rule, managed rule and Super Bot Fight Mode.', 'wpswings-ai-connect' ),
						'code'  => self::cloudflare_expression(),
					),
				),
			);
		}

		if ( 'waf' === $blocked_by || in_array( $status, array( 403, 406, 429, 503 ), true ) ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'A firewall in front of your site blocks AI clients', 'wpswings-ai-connect' ),
				'message' => self::got_status( $status ),
				'fix'     => sprintf(
					/* translators: %s: the plugin's REST path, such as /wp-json/wps-ai/. */
					__( 'A web application firewall (from your host, Sucuri, ModSecurity or similar) is refusing these requests. Ask your host or firewall provider to allow requests to `%s` and `/.well-known/`, including ones with an `Authorization` header.', 'wpswings-ai-connect' ),
					self::rest_path()
				),
			);
		}

		return array(
			'status'  => 'warn',
			'title'   => __( 'Your site answers from outside, but not as expected', 'wpswings-ai-connect' ),
			'message' => self::got_status( $status ),
			'fix'     => sprintf(
				/* translators: %s: the plugin's REST path, such as /wp-json/wps-ai/. */
				__( 'The MCP endpoint should ask for sign-in (HTTP 401). A cache, CDN or redirect may be changing the answer. Exclude `%s` from caching and redirects, then run the check again.', 'wpswings-ai-connect' ),
				self::rest_path()
			),
		);
	}

	/**
	 * The plugin's REST addresses as a firewall sees them: /wp-json/wps-ai/ (with the folder of a
	 * subdirectory install), or /index.php?rest_route=/wps-ai/ with plain permalinks.
	 *
	 * @since 0.1.0
	 */
	public static function rest_path(): string {
		$parts = wp_parse_url( rest_url( 'wps-ai/' ) );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		return isset( $parts['query'] ) ? $path . '?' . rawurldecode( $parts['query'] ) : $path;
	}

	/**
	 * Cloudflare rule expression for the plugin's REST and OAuth discovery addresses.
	 *
	 * @since 0.1.0
	 */
	public static function cloudflare_expression(): string {
		$rest = self::rest_path();
		$pos  = strpos( $rest, '?' );
		$test = false === $pos
			? sprintf( 'starts_with(http.request.uri.path, "%s")', $rest )
			: sprintf( 'url_decode(http.request.uri.query) contains "%s"', substr( $rest, $pos + 1 ) );
		return '(' . $test . ' or starts_with(http.request.uri.path, "/.well-known/oauth-"))';
	}

	/**
	 * "The checker got HTTP N."
	 *
	 * @since 0.1.0
	 * @param int $status HTTP status, 0 for none.
	 */
	private static function got_status( int $status ): string {
		if ( $status <= 0 ) {
			return __( 'The checker got no usable answer from your site.', 'wpswings-ai-connect' );
		}
		return sprintf(
			/* translators: %d: HTTP status code. */
			__( 'The checker got HTTP %d from the MCP endpoint instead of a request to sign in.', 'wpswings-ai-connect' ),
			$status
		);
	}

	/**
	 * Result when no service is set.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	private static function unavailable(): array {
		return array(
			'status'   => 'warn',
			'untested' => true,
			'title'    => __( 'The outside check is not available yet', 'wpswings-ai-connect' ),
			'message'  => __( 'No checker address is set.', 'wpswings-ai-connect' ),
			'fix'      => __( 'The outside check arrives in a later version. The other checks still cover most hosting problems.', 'wpswings-ai-connect' ),
		);
	}

	/**
	 * Result when the service could not be reached or answered with something else.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	private static function service_failed(): array {
		return array(
			'status'   => 'warn',
			'untested' => true,
			'title'    => __( 'Could not run the outside check', 'wpswings-ai-connect' ),
			'message'  => __( 'Your site could not reach the WPSwings checker, or it gave an answer we could not read.', 'wpswings-ai-connect' ),
			'fix'      => __( 'Try again in a few minutes. If it keeps failing, your server may block requests to other sites; the other checks still work.', 'wpswings-ai-connect' ),
		);
	}

	/**
	 * Add run_at and the fields the screen expects.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $result Result.
	 * @return array<string, mixed>
	 */
	private static function with_time( array $result ): array {
		$pass = 'pass' === $result['status'];
		return array(
			'id'       => 'outside',
			'title'    => (string) $result['title'],
			'status'   => (string) $result['status'],
			'untested' => ! empty( $result['untested'] ),
			'message'  => (string) $result['message'],
			'fix'      => $pass ? '' : (string) $result['fix'],
			'details'  => $pass || empty( $result['details'] ) ? array() : $result['details'],
			'run_at'   => gmdate( 'c' ),
		);
	}
}
