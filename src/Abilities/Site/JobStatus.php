<?php
/**
 * Ability wps-ai/job-status.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Site;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Jobs\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Progress of a bulk job for the user who started it (docs/ARCHITECTURE.md, section 18). When WP-Cron
 * is not running, it runs one short batch of the job before answering (only for the connection that started it), so the job still finishes.
 *
 * @since 0.1.0
 */
final class JobStatus extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/job-status';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'site';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Job status', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Check the progress of a bulk job, using the job_id a bulk tool returned. Returns queued, running, done or failed, with counts and up to 20 failed items; give page to list the processed items with their undo_id. Check again every 10 to 20 seconds until the status is done or failed.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'job_id'   => array(
					'type'        => 'string',
					'description' => __( 'The job_id the bulk tool returned.', 'wpswings-ai-connect' ),
					'pattern'     => '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
				),
				'page'     => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Give a page to also list processed items with their undo_id.', 'wpswings-ai-connect' ),
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
					'default' => 10,
				),
			),
			'required'             => array( 'job_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		$nullable_string = array( 'type' => array( 'string', 'null' ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'job_id'      => array( 'type' => 'string' ),
				'status'      => array(
					'type' => 'string',
					'enum' => Jobs::STATUSES,
				),
				'tool'        => array( 'type' => 'string' ),
				'request'     => array( 'type' => 'string' ),
				'total'       => array( 'type' => 'integer' ),
				'processed'   => array( 'type' => 'integer' ),
				'succeeded'   => array( 'type' => 'integer' ),
				'failed'      => array( 'type' => 'integer' ),
				'percent'     => array( 'type' => 'integer' ),
				'created_at'  => array( 'type' => 'string' ),
				'updated_at'  => array( 'type' => 'string' ),
				'finished_at' => $nullable_string,
				'errors'      => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'      => array( 'type' => 'integer' ),
							'message' => array( 'type' => 'string' ),
						),
					),
				),
				'error'       => array( 'type' => array( 'object', 'null' ) ),
				'items'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'      => array( 'type' => 'integer' ),
							'status'  => array(
								'type' => 'string',
								'enum' => array( 'ok', 'error' ),
							),
							'undo_id' => array( 'type' => 'string' ),
							'message' => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.read';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capability(): string {
		return 'read';
	}

	/**
	 * Read-only: a batch it may run is work the user already started through a write tool (section 18).
	 */
	public function annotations(): array {
		return array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function execute( array $input ) {
		$context = $this->context();
		$user_id = null !== $context ? $context->user_id() : get_current_user_id();
		$job_id  = (string) $input['job_id'];
		$row     = Jobs::get( $job_id );

		// Only the user who started a job sees it; anyone else cannot tell it exists (section 10.7).
		if ( null === $row || (int) $row['user_id'] !== $user_id ) {
			return new \WP_Error(
				'wps_ai_not_found',
				__( 'Not found: there is no job with this job_id for you.', 'wpswings-ai-connect' ),
				array(
					'status' => 404,
					'fix'    => __( 'use the job_id the bulk tool returned, with the same user.', 'wpswings-ai-connect' ),
				)
			);
		}

		// Only the connection that started the job moves it on: another connection of the same user,
		// perhaps with fewer scopes, must not drive writes under the job's stored scopes.
		$client_id = null !== $context ? $context->client_id() : '';
		if ( (string) $row['client_id'] === $client_id && Jobs::run_if_stalled( $row ) ) {
			$fresh = Jobs::get( $job_id );
			$row   = null !== $fresh ? $fresh : $row;
		}
		$page     = isset( $input['page'] ) ? (int) $input['page'] : 0;
		$per_page = isset( $input['per_page'] ) ? (int) $input['per_page'] : 10;
		return Jobs::output( $row, $page, $per_page );
	}
}
