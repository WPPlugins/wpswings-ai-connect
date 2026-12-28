<?php
/**
 * Plugin settings shown on the admin screens (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Privacy\Telemetry;

defined( 'ABSPATH' ) || exit;

/**
 * GET and POST wps-ai/v1/admin/settings: retention_days, delete_data and telemetry, through Core\Settings.
 * GET also says whether telemetry can be offered (telemetry_available).
 *
 * @since 0.1.0
 */
final class SettingsController extends AbstractController {

	/**
	 * Register the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'settings',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'get' ),
			)
		);
		$this->route(
			'settings',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'update' ),
				'args'     => array(
					'retention_days' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 365,
					),
					'delete_data'    => array( 'type' => 'boolean' ),
					'telemetry'      => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	/**
	 * Current values.
	 *
	 * @since 0.1.0
	 */
	public function get(): \WP_REST_Response {
		return $this->success(
			array(
				'retention_days'      => (int) Settings::get( 'retention_days' ),
				'delete_data'         => (bool) Settings::get( 'delete_data' ),
				'telemetry'           => (bool) Settings::get( 'telemetry' ),
				'telemetry_available' => Telemetry::available(),
			)
		);
	}

	/**
	 * Save the given values; the rest stay as they are. Telemetry can only be turned on once a
	 * stats address is set; turning it off always works.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		if ( true === $request->get_param( 'telemetry' ) && ! Telemetry::available() ) {
			return $this->error( 'wps_ai_telemetry_unavailable', __( 'Anonymous stats are not available yet.', 'wpswings-ai-connect' ) );
		}
		$values = array();
		foreach ( array( 'retention_days', 'delete_data', 'telemetry' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		if ( $values ) {
			Settings::update( $values );
		}
		return $this->get();
	}
}
