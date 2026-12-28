<?php
/**
 * Check: the MCP endpoint answers and points AI clients to sign-in.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Auth\Urls;
use WPSwings\AIConnect\Health\Check;
use WPSwings\AIConnect\Health\Loopback;

defined( 'ABSPATH' ) || exit;

/**
 * An MCP ping without credentials must get 401 with resource_metadata in WWW-Authenticate.
 *
 * @since 0.1.0
 */
final class McpSelfTest implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'mcp_self_test';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'MCP self-test', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$response = Loopback::request(
			'POST',
			Urls::resource(),
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json, text/event-stream',
				),
				'body'    => (string) wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'ping',
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return Loopback::untested( $response );
		}

		$status    = (int) wp_remote_retrieve_response_code( $response );
		$challenge = wp_remote_retrieve_header( $response, 'www-authenticate' );
		$challenge = is_array( $challenge ) ? implode( ', ', $challenge ) : (string) $challenge;
		if ( 401 === $status && false !== stripos( $challenge, 'resource_metadata=' ) ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'The MCP endpoint answers and points AI clients to sign-in.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}

		if ( 401 === $status ) {
			return array(
				'status'  => 'fail',
				'title'   => __( 'The MCP endpoint does not point AI clients to sign-in', 'wpswings-ai-connect' ),
				'message' => __( 'It asks for sign-in but without the address where AI clients start it.', 'wpswings-ai-connect' ),
				'fix'     => __( 'Another plugin or a server rule may be replacing the `WWW-Authenticate` header. Turn off other authentication plugins one by one and run the checks again.', 'wpswings-ai-connect' ),
			);
		}

		return array(
			'status'  => 'fail',
			'title'   => __( 'The MCP endpoint does not answer as expected', 'wpswings-ai-connect' ),
			'message' => sprintf(
				/* translators: %d: HTTP status code. */
				__( 'A test request without sign-in got HTTP %d instead of 401.', 'wpswings-ai-connect' ),
				$status
			),
			'fix'     => 404 === $status
				? __( 'The MCP route was not found. Check that the plugin is active, then re-save Settings › Permalinks.', 'wpswings-ai-connect' )
				: __( 'A security plugin, cache or server rule may be changing requests to `/wp-json/wps-ai/v1/mcp`. Exclude it from caching and firewall rules, then run the checks again.', 'wpswings-ai-connect' ),
		);
	}
}
