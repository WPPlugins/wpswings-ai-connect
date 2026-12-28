<?php
/**
 * Requests from the site to itself, for checks.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Loopback requests with the settings WordPress Site Health uses for its own.
 *
 * @since 0.1.0
 */
final class Loopback {

	/**
	 * Send a request to this site.
	 *
	 * @since 0.1.0
	 * @param string               $method GET or POST.
	 * @param string               $url    URL on this site.
	 * @param array<string, mixed> $args   wp_remote_request() arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function request( string $method, string $url, array $args = array() ) {
		$args = array_merge(
			array(
				'method'      => $method,
				'timeout'     => 10,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			),
			$args
		);
		return wp_remote_request( $url, $args );
	}

	/**
	 * "Could not test" result for a failed loopback.
	 *
	 * @since 0.1.0
	 * @param \WP_Error $error The request error.
	 * @return array<string, mixed>
	 */
	public static function untested( \WP_Error $error ): array {
		return array(
			'status'   => 'warn',
			'untested' => true,
			'message'  => sprintf(
				/* translators: %s: error message from the HTTP request. */
				__( 'Could not test: the site could not reach itself (%s).', 'wpswings-ai-connect' ),
				$error->get_error_message()
			),
			'fix'      => __( 'Your server blocks requests to its own address, so this check could not run. AI clients may still connect. Ask your host to allow loopback requests to get a full report.', 'wpswings-ai-connect' ),
		);
	}
}
