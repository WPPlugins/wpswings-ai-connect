<?php
/**
 * Check: the REST API answers.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;
use WPSwings\AIConnect\Health\Loopback;

defined( 'ABSPATH' ) || exit;

/**
 * The MCP endpoint and the OAuth endpoints live in the REST API.
 *
 * @since 0.1.0
 */
final class RestApi implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'rest_api';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'REST API reachable', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$response = Loopback::request( 'GET', rest_url() );
		if ( is_wp_error( $response ) ) {
			return Loopback::untested( $response );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 === $status && is_array( $body ) && isset( $body['namespaces'] ) ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'The REST API answers.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}

		if ( 401 === $status || 403 === $status ) {
			$plugins = wp_list_pluck( SecurityPlugins::active(), 'name' );
			$fix     = $plugins
				? sprintf(
					/* translators: %s: plugin names, such as "Wordfence". */
					__( '%s may be blocking the REST API. In its settings, allow REST API access for visitors who are not logged in, at least for `/wp-json/wps-ai/`.', 'wpswings-ai-connect' ),
					wp_sprintf( '%l', array_values( $plugins ) )
				)
				: __( 'A security plugin or server rule is blocking the REST API. Allow REST API access for visitors who are not logged in, at least for `/wp-json/wps-ai/`, or ask your host.', 'wpswings-ai-connect' );
			return array(
				'status'  => 'fail',
				'title'   => __( 'The REST API is blocked', 'wpswings-ai-connect' ),
				'message' => sprintf(
					/* translators: %d: HTTP status code. */
					__( 'The REST API refused a request from a visitor who is not logged in (HTTP %d). AI clients cannot connect.', 'wpswings-ai-connect' ),
					$status
				),
				'fix'     => $fix,
			);
		}

		return array(
			'status'  => 'fail',
			'title'   => __( 'The REST API does not answer', 'wpswings-ai-connect' ),
			'message' => sprintf(
				/* translators: %d: HTTP status code. */
				__( 'The REST API answered with HTTP %d instead of its index.', 'wpswings-ai-connect' ),
				$status
			),
			'fix'     => __( 'Check that no plugin turns the REST API off and that a cache or firewall does not change requests to `/wp-json/`. Re-saving Settings › Permalinks can also help.', 'wpswings-ai-connect' ),
		);
	}
}
