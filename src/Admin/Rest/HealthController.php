<?php
/**
 * The Health screen's data: GET wps-ai/v1/admin/health.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Health\Probe;
use WPSwings\AIConnect\Health\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Cached Health results; ?refresh=1 runs the checks again. POST health/probe runs the outside check.
 *
 * @since 0.1.0
 */
final class HealthController extends AbstractController {

	/**
	 * Register GET admin/health and POST admin/health/fix.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'health',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'get' ),
				'args'     => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		$this->route(
			'health/fix',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'fix' ),
				'args'     => array(
					'check' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		$this->route(
			'health/probe',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'probe' ),
			)
		);
	}

	/**
	 * Run a check's fix action (Health\Fixable), then every check again.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function fix( \WP_REST_Request $request ) {
		$result = Runner::fix( (string) $request['check'] );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			return $this->error( (string) $result->get_error_code(), $result->get_error_message(), is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500 );
		}
		return $this->success( array( 'message' => $result['message'] ) + self::shape( $result['health'] ) );
	}

	/**
	 * Run the outside check. Only on request: it sends the MCP URL to the WPSwings checker.
	 *
	 * @since 0.1.0
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function probe() {
		if ( ! Probe::available() ) {
			return $this->error( 'wps_ai_probe_unavailable', __( 'The outside check is not available yet.', 'wpswings-ai-connect' ), 404 );
		}
		return $this->success( Probe::run() );
	}

	/**
	 * The results.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->success( self::shape( Runner::get( (bool) $request['refresh'] ) ) );
	}

	/**
	 * Results as the screen reads them.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $health Runner results.
	 * @return array<string, mixed>
	 */
	private static function shape( array $health ): array {
		return array(
			'run_at' => gmdate( 'c', (int) $health['run_at'] ),
			'passed' => (int) $health['passed'],
			'total'  => (int) $health['total'],
			'checks' => $health['checks'],
		);
	}
}
