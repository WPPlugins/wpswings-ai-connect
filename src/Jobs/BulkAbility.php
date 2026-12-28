<?php
/**
 * Base class for bulk abilities.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Jobs;

use WPSwings\AIConnect\Abilities\AbstractAbility;

defined( 'ABSPATH' ) || exit;

/**
 * An ability whose call starts a bulk job instead of doing the work (docs/ARCHITECTURE.md, section 18).
 * execute() checks what does not depend on a single item and calls start(); the job runner calls
 * run_item() for each item, in batches, as the user who started the job.
 *
 * @since 0.1.0
 */
abstract class BulkAbility extends AbstractAbility {

	/**
	 * Registered bulk abilities by name, so the job runner finds the object for a job's tool.
	 *
	 * @var array<string, BulkAbility>
	 */
	private static $registered = array();

	/**
	 * Do the work for one item. Runs as the job's user, with the job's Context in CallScope.
	 *
	 * @since 0.1.0
	 * @param int                  $id    Item id.
	 * @param array<string, mixed> $input The job's input (without the item list).
	 * @return array<string, mixed>|\WP_Error The item's result; an undo_id in it is stored for the item.
	 */
	abstract public function run_item( int $id, array $input );

	/**
	 * For changes relative to an item's current value (a percent price change, stock added): the
	 * item's absolute new values, worked out before anything is written. The runner saves them
	 * first and passes them to run_item() as $input['target'], so an item that runs again after a
	 * crash or a lost claim gets the same values instead of the change twice (section 18).
	 *
	 * @since 0.1.0
	 * @param int                  $id    Item id.
	 * @param array<string, mixed> $input The job's input (without the item list).
	 * @return array<string, mixed>|\WP_Error|null Null (the default): the changes are absolute, so
	 *                                             running an item twice gives the same result.
	 */
	public function target( int $id, array $input ) {
		unset( $id, $input );
		return null;
	}

	/**
	 * Register with the Abilities API and remember the object for the job runner.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		self::$registered[ $this->name() ] = $this;
		parent::register();
	}

	/**
	 * The registered bulk ability with this name, or null.
	 *
	 * @since 0.1.0
	 * @param string $name Ability name.
	 */
	public static function find( string $name ): ?self {
		// Looking the ability up first fires wp_abilities_api_init on a request (cron) that has not yet.
		if ( ! function_exists( 'wp_get_ability' ) || null === wp_get_ability( $name ) ) {
			return null;
		}
		return isset( self::$registered[ $name ] ) ? self::$registered[ $name ] : null;
	}

	/**
	 * The result of starting a job, the same for every bulk ability.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'job_id'  => array( 'type' => 'string' ),
				'status'  => array( 'type' => 'string' ),
				'total'   => array( 'type' => 'integer' ),
				'summary' => array( 'type' => 'string' ),
				'message' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Store the job and schedule its first batch.
	 *
	 * @since 0.1.0
	 * @param int[]                $ids     Item ids, in order.
	 * @param array<string, mixed> $input   Input for run_item(), without the item list.
	 * @param string               $summary What the job does, e.g. "Update 500 content items: status".
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function start( array $ids, array $input, string $summary ) {
		$context = $this->context();
		if ( null === $context ) {
			return self::forbidden(
				__( 'Permission denied: the request is not signed in.', 'wpswings-ai-connect' ),
				__( 'connect with an Application Password or through OAuth.', 'wpswings-ai-connect' )
			);
		}
		return Jobs::create( $this, $ids, $input, $context, $summary );
	}
}
