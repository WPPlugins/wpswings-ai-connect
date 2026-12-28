<?php
/**
 * Ability wps-ai/approval-status.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Site;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Safety\Approvals;

defined( 'ABSPATH' ) || exit;

/**
 * Outcome of a call that waited for an administrator's approval (docs/ARCHITECTURE.md, section 16).
 *
 * @since 0.1.0
 */
final class ApprovalStatus extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/approval-status';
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
		return __( 'Approval status', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Check a request that is waiting for a site administrator\'s approval, using the job_id a tool returned with status "pending". Returns pending, approved (with the tool\'s result), failed, denied or expired. Do not call it repeatedly in a loop: an administrator decides in wp-admin, which can take hours.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'job_id' => array(
					'type'        => 'string',
					'description' => __( 'The job_id from the pending result.', 'wpswings-ai-connect' ),
					'pattern'     => '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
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
		return array(
			'type'       => 'object',
			'properties' => array(
				'job_id'     => array( 'type' => 'string' ),
				'status'     => array(
					'type' => 'string',
					'enum' => Approvals::STATUSES,
				),
				'tool'       => array( 'type' => 'string' ),
				'request'    => array( 'type' => 'string' ),
				'created_at' => array( 'type' => 'string' ),
				'expires_at' => array( 'type' => 'string' ),
				'decided_at' => array( 'type' => array( 'string', 'null' ) ),
				'result'     => array( 'type' => array( 'object', 'null' ) ),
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
	 * {@inheritdoc}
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
		$row     = ( new Approvals() )->get( (string) $input['job_id'] );

		// Only the requesting user sees a job; anyone else cannot tell it exists (section 10.7).
		if ( null === $row || (int) $row['user_id'] !== $user_id ) {
			return new \WP_Error(
				'wps_ai_not_found',
				__( 'Not found: there is no request with this job_id for you.', 'wpswings-ai-connect' ),
				array(
					'status' => 404,
					'fix'    => __( 'use the job_id from the pending result, with the same user.', 'wpswings-ai-connect' ),
				)
			);
		}
		return Approvals::output( $row );
	}
}
