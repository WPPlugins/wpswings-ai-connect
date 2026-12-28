<?php
/**
 * Ability wps-ai/undo.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Site;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Safety\Approvals;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Revert one change a write tool made, when nothing changed since (docs/ARCHITECTURE.md, section 17).
 *
 * @since 0.1.0
 */
final class Undo extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/undo';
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
		return __( 'Undo a change', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Revert one change made by a write tool, using the undo_id it returned: edits get their previous values back, and created posts go to the trash. It refuses when the item changed since, and says what changed. Only undo when the user asks for it.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'undo_id' => array(
					'type'        => 'string',
					'description' => __( 'The undo_id from the write tool result.', 'wpswings-ai-connect' ),
					'pattern'     => '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
				),
			),
			'required'             => array( 'undo_id' ),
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
				'undo_id'  => array( 'type' => 'string' ),
				'tool'     => array( 'type' => 'string' ),
				'reverted' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'summary'  => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.write';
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
			'readonly'    => false,
			'destructive' => true,
			'idempotent'  => false,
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
		$entry   = Journal::find( (string) $input['undo_id'] );
		if ( null !== $entry && null !== $context && (int) $entry['user_id'] === $user_id ) {
			$refused = self::refusal( (string) $entry['tool'], $context );
			if ( null !== $refused ) {
				return $refused;
			}
		}
		return Journal::undo( (string) $input['undo_id'], $user_id, true, false );
	}

	/**
	 * Why the AI may not undo a change made by this tool: undoing needs the same scope the tool needed
	 * (wps.admin for menus), and a change whose tool needs approval is undone only from the Activity
	 * screen, since the revert is the same risky change (section 17).
	 *
	 * @since 0.1.0
	 * @param string  $tool    Ability name of the original change.
	 * @param Context $context The caller.
	 */
	private static function refusal( string $tool, Context $context ): ?\WP_Error {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $tool ) : null;
		if ( ! $ability instanceof \WP_Ability ) {
			return self::refused(
				__( 'Permission denied: the tool that made this change is not available, so it cannot be undone here.', 'wpswings-ai-connect' ),
				__( 'ask an administrator to undo it from the Activity screen.', 'wpswings-ai-connect' )
			);
		}
		$meta  = $ability->get_meta();
		$scope = isset( $meta[ AbstractAbility::META_SCOPE ] ) ? (string) $meta[ AbstractAbility::META_SCOPE ] : '';
		if ( '' !== $scope && ! $context->has_scope( $scope ) ) {
			return self::refused(
				/* translators: %s: scope, e.g. wps.admin. */
				sprintf( __( 'Permission denied: undoing this change needs the %s scope, like the change itself.', 'wpswings-ai-connect' ), $scope ),
				/* translators: %s: scope, e.g. wps.admin. */
				sprintf( __( 'reconnect and grant the %s scope, or undo it from the Activity screen.', 'wpswings-ai-connect' ), $scope )
			);
		}
		if ( Approvals::required( $ability, $context ) ) {
			return self::refused(
				__( 'Permission denied: this change needed an administrator\'s approval, so it can only be undone from the Activity screen in wp-admin.', 'wpswings-ai-connect' ),
				__( 'ask an administrator to undo it from the Activity screen.', 'wpswings-ai-connect' )
			);
		}
		return null;
	}

	/**
	 * A wps_ai_forbidden error with a fix.
	 *
	 * @since 0.1.0
	 * @param string $message What is wrong.
	 * @param string $fix     How to fix it.
	 */
	private static function refused( string $message, string $fix ): \WP_Error {
		return new \WP_Error(
			'wps_ai_forbidden',
			$message,
			array(
				'status' => 403,
				'fix'    => $fix,
			)
		);
	}
}
