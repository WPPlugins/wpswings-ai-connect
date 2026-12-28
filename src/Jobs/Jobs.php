<?php
/**
 * Bulk jobs: store and batch runner.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Jobs;

use WPSwings\AIConnect\Abilities\CallScope;
use WPSwings\AIConnect\Auth\Connections;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Core\Services;
use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Db\Tables\Jobs as JobsTable;
use WPSwings\AIConnect\Safety\ApprovalContext;
use WPSwings\AIConnect\Safety\Journal;
use WPSwings\AIConnect\Safety\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Stores bulk jobs and runs them in time-limited batches through Action Scheduler, or from
 * wps-ai/job-status when WP-Cron is not running (docs/ARCHITECTURE.md, section 18).
 *
 * @since 0.1.0
 */
final class Jobs {

	/**
	 * Action Scheduler hook that runs one batch; its only argument is the job id.
	 *
	 * @since 0.1.0
	 */
	const HOOK = 'wps_ai_job_batch';

	/**
	 * Action Scheduler group of every action the plugin schedules.
	 *
	 * @since 0.1.0
	 */
	const GROUP = 'wps-ai';

	/**
	 * Job statuses.
	 *
	 * @since 0.1.0
	 */
	const STATUSES = array( 'queued', 'running', 'done', 'failed' );

	/**
	 * Most items in one job.
	 *
	 * @since 0.1.0
	 */
	const MAX_ITEMS = 1000;

	/**
	 * Most items in one batch, whatever the time limit.
	 *
	 * @since 0.1.0
	 */
	const BATCH_ITEMS = 100;

	/**
	 * Progress is saved at least every this many items.
	 *
	 * @since 0.1.0
	 */
	const SAVE_EVERY = 10;

	/**
	 * Default seconds per batch (filter wps_ai_job_batch_seconds), below Action Scheduler's 30-second limit.
	 *
	 * @since 0.1.0
	 */
	const BATCH_SECONDS = 20;

	/**
	 * Most seconds for a batch run from job-status, inside an MCP request.
	 *
	 * @since 0.1.0
	 */
	const INLINE_SECONDS = 10;

	/**
	 * Default seconds without progress before job-status runs a batch itself (filter wps_ai_job_stale_seconds).
	 *
	 * @since 0.1.0
	 */
	const STALE_SECONDS = 60;

	/**
	 * Most seconds per batch, whatever the filter says: under Action Scheduler's 30-second queue limit.
	 *
	 * @since 0.1.0
	 */
	const MAX_BATCH_SECONDS = 25;

	/**
	 * Seconds a claim outlives its batch's time limit, for the item that is running at the limit.
	 *
	 * @since 0.1.0
	 */
	const CLAIM_GRACE = 30;

	/**
	 * Claims in a row without saved progress before the item at the job's position is skipped as failed.
	 * From the second one, progress is saved after every item, so the position is the item that crashed.
	 *
	 * @since 0.1.0
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Action Scheduler hook of the sweep that reschedules stalled jobs (hourly while jobs are unfinished).
	 *
	 * @since 0.1.0
	 */
	const SWEEP_HOOK = 'wps_ai_job_sweep';

	/**
	 * Most stalled jobs rescheduled by one sweep.
	 *
	 * @since 0.1.0
	 */
	const SWEEP_LIMIT = 100;

	/**
	 * Failed items shown in the status output.
	 *
	 * @since 0.1.0
	 */
	const ERRORS_SHOWN = 20;

	/**
	 * Store a job and schedule its first batch.
	 *
	 * @since 0.1.0
	 * @param BulkAbility          $ability The bulk ability.
	 * @param int[]                $items   Item ids, in order.
	 * @param array<string, mixed> $input   Input for run_item(), without the item list.
	 * @param Context              $context The caller.
	 * @param string               $summary What the job does.
	 * @return array<string, mixed>|\WP_Error The start result (section 18).
	 */
	public static function create( BulkAbility $ability, array $items, array $input, Context $context, string $summary ) {
		global $wpdb;
		$items = array_values( array_unique( array_map( 'intval', $items ) ) );
		if ( empty( $items ) || count( $items ) > self::MAX_ITEMS ) {
			return new \WP_Error(
				'wps_ai_invalid_input',
				/* translators: %d: most items in one job. */
				sprintf( __( 'Invalid input: a job needs 1 to %d items.', 'wpswings-ai-connect' ), self::MAX_ITEMS ),
				array(
					'status' => 400,
					/* translators: %d: most items in one job. */
					'fix'    => sprintf( __( 'split the work into jobs of at most %d items.', 'wpswings-ai-connect' ), self::MAX_ITEMS ),
				)
			);
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array(
			'job_id'          => wp_generate_uuid4(),
			'created_at'      => $now,
			'updated_at'      => $now,
			'user_id'         => $context->user_id(),
			'client_id'       => substr( $context->client_id(), 0, 255 ),
			'auth_method'     => substr( $context->auth_method(), 0, 20 ),
			'credential'      => substr( $context instanceof ApprovalContext ? $context->credential() : Connections::credential(), 0, 36 ),
			'scopes'          => substr( implode( ' ', $context->scopes() ), 0, 100 ),
			'tool'            => substr( $ability->name(), 0, 100 ),
			'summary'         => Redactor::summary( $summary, null ),
			'input'           => (string) wp_json_encode( $input ),
			'items'           => (string) wp_json_encode( $items ),
			'total'           => count( $items ),
			'results'         => '[]',
			'status'          => 'queued',
			'request_id'      => substr( Journal::request(), 0, 36 ),
			// An approved bulk job passes this on to its items' journal entries (section 18).
			'needed_approval' => CallScope::approved() ? 1 : 0,
		);

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( self::table(), $row, array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d' ) );
		$wpdb->suppress_errors( $suppress );
		if ( false === $inserted ) {
			error_log( 'WPSwings AI Connect jobs: could not store a job for ' . $ability->name() . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return new \WP_Error(
				'wps_ai_internal',
				__( 'The job could not be stored.', 'wpswings-ai-connect' ),
				array(
					'status' => 500,
					'fix'    => __( 'try again; if it keeps failing, ask an administrator to check the PHP error log.', 'wpswings-ai-connect' ),
				)
			);
		}

		self::schedule( $row['job_id'] );
		self::schedule_sweep();
		return array(
			'job_id'  => $row['job_id'],
			'status'  => 'queued',
			'total'   => $row['total'],
			'summary' => $row['summary'],
			'message' => __( 'The job runs in the background in small batches. Check its progress with wps-ai/job-status and this job_id every 10 to 20 seconds; each changed item can be undone on its own.', 'wpswings-ai-connect' ),
		);
	}

	/**
	 * One job row by job id, as stored.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $job_id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; progress must not be cached.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE job_id = %s", $job_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Action Scheduler callback for wps_ai_job_batch.
	 *
	 * @since 0.1.0
	 * @param mixed $job_id Job id.
	 */
	public static function run_scheduled( $job_id ): void {
		self::run_batch( is_string( $job_id ) ? $job_id : '', self::batch_seconds() );
	}

	/**
	 * Run one batch of a job, if no other runner has it and it is not finished.
	 *
	 * @since 0.1.0
	 * @param string $job_id  Job id.
	 * @param int    $seconds Time limit.
	 * @return bool Whether a batch ran.
	 */
	public static function run_batch( string $job_id, int $seconds ): bool {
		global $wpdb;
		$seconds = max( 1, $seconds );
		$table   = self::table();
		$now     = time();

		$claim = gmdate( 'Y-m-d H:i:s', $now + $seconds + self::CLAIM_GRACE );

		// One conditional UPDATE, so of two runners at the same moment only one gets the job. The claim
		// value identifies this runner: every later write checks it, and stops the batch if it changed.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; a claim must not be cached.
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET locked_until = %s, attempts = attempts + 1 WHERE job_id = %s AND status IN ('queued','running') AND (locked_until IS NULL OR locked_until < %s)", $claim, $job_id, gmdate( 'Y-m-d H:i:s', $now ) ) );
		if ( 1 !== (int) $claimed ) {
			return false;
		}
		$row = self::get( $job_id );
		if ( null === $row ) {
			return false;
		}

		$user_id = (int) $row['user_id'];
		$ability = BulkAbility::find( (string) $row['tool'] );
		if ( ! get_userdata( $user_id ) ) {
			self::stop( $row, new \WP_Error( 'wps_ai_not_found', __( 'Not found: the user who started the job no longer exists.', 'wpswings-ai-connect' ) ), $claim );
			return true;
		}
		// A revoked connection stops its jobs (the same check as approvals, section 4).
		if ( ! Connections::is_live( $user_id, (string) $row['auth_method'], (string) $row['client_id'], (string) $row['credential'] ) ) {
			self::stop(
				$row,
				new \WP_Error(
					'wps_ai_connection_revoked',
					__( 'Connection revoked: the connection that started the job was disconnected or its password deleted.', 'wpswings-ai-connect' ),
					array( 'fix' => __( 'reconnect and start the job again for the items that were not processed.', 'wpswings-ai-connect' ) )
				),
				$claim
			);
			return true;
		}
		if ( null === $ability ) {
			self::stop( $row, new \WP_Error( 'wps_ai_not_found', __( 'Not found: this tool is no longer available.', 'wpswings-ai-connect' ) ), $claim );
			return true;
		}

		$scopes  = array_values( array_filter( explode( ' ', (string) $row['scopes'] ) ) );
		$context = new ApprovalContext( $user_id, (string) $row['client_id'], (string) $row['auth_method'], $scopes, (string) $row['credential'] );

		// A batch can run inside another call (job-status), so everything set here is restored afterwards.
		$previous_user     = get_current_user_id();
		$previous_scope    = CallScope::get();
		$previous_tool     = CallScope::tool();
		$previous_cleared  = CallScope::cleared();
		$previous_approved = CallScope::approved();
		$previous_request  = Journal::request();
		wp_set_current_user( $user_id );
		CallScope::set( $context, (string) $row['tool'], ! empty( $row['needed_approval'] ) );
		Journal::set_request( (string) $row['request_id'] );
		try {
			$progress = self::process( $row, $ability, $seconds, $claim );
		} finally {
			Journal::set_request( $previous_request );
			if ( null !== $previous_scope ) {
				CallScope::set( $previous_scope, $previous_tool, $previous_approved );
				CallScope::cleared_to_run( $previous_cleared );
			} else {
				CallScope::clear();
			}
			wp_set_current_user( $previous_user );
		}

		if ( null === $progress ) {
			return true; // Another runner took the job over; it carries on from the last saved item.
		}
		if ( $progress instanceof \WP_Error ) {
			self::stop( $row, $progress, $claim );
			return true;
		}

		$done = $progress['processed'] >= (int) $row['total'];
		if ( ! self::save( $row, $progress, $done ? 'done' : 'running', true, $claim ) ) {
			return true;
		}
		if ( $done ) {
			$row = array_merge( $row, $progress );
			self::record( $row, 0 === $row['failed'] ? 'ok' : 'error', self::finished_summary( $row ) );
		} else {
			self::schedule( $job_id );
		}
		return true;
	}

	/**
	 * When the job has made no progress for a while and nobody is running it, run one short batch.
	 * For wps-ai/job-status: on a site where WP-Cron does not run, the AI's checks move the job on.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 * @return bool Whether a batch ran.
	 */
	public static function run_if_stalled( array $row ): bool {
		if ( ! in_array( $row['status'], array( 'queued', 'running' ), true ) ) {
			return false;
		}
		$now = time();
		if ( ! empty( $row['locked_until'] ) && self::timestamp( (string) $row['locked_until'] ) >= $now ) {
			return false;
		}
		if ( self::timestamp( (string) $row['updated_at'] ) > $now - self::stale_seconds() ) {
			return false;
		}
		return self::run_batch( (string) $row['job_id'], min( self::batch_seconds(), self::INLINE_SECONDS ) );
	}

	/**
	 * The status output (section 18).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row      Job row.
	 * @param int                  $page     Page of items, 0 for none.
	 * @param int                  $per_page Items per page.
	 * @return array<string, mixed>
	 */
	public static function output( array $row, int $page = 0, int $per_page = 10 ): array {
		$results = self::decode_list( (string) $row['results'] );
		$total   = (int) $row['total'];
		$errors  = array();
		foreach ( $results as $result ) {
			if ( isset( $result['error'] ) ) {
				$errors[] = array(
					'id'      => (int) $result['id'],
					'message' => (string) $result['error'],
				);
				if ( count( $errors ) >= self::ERRORS_SHOWN ) {
					break;
				}
			}
		}
		$error = null;
		if ( ! empty( $row['error'] ) ) {
			$decoded = json_decode( (string) $row['error'], true );
			$error   = is_array( $decoded ) ? $decoded : null;
		}

		$output = array(
			'job_id'      => (string) $row['job_id'],
			'status'      => (string) $row['status'],
			'tool'        => (string) $row['tool'],
			'request'     => (string) $row['summary'],
			'total'       => $total,
			'processed'   => (int) $row['processed'],
			'succeeded'   => (int) $row['succeeded'],
			'failed'      => (int) $row['failed'],
			'percent'     => $total > 0 ? (int) floor( 100 * (int) $row['processed'] / $total ) : 0,
			'created_at'  => self::iso( (string) $row['created_at'] ),
			'updated_at'  => self::iso( (string) $row['updated_at'] ),
			'finished_at' => empty( $row['finished_at'] ) ? null : self::iso( (string) $row['finished_at'] ),
			'errors'      => $errors,
			'error'       => $error,
		);
		if ( $page > 0 ) {
			$per_page        = max( 1, min( 50, $per_page ) );
			$output['items'] = array_map( array( self::class, 'item_output' ), array_slice( $results, ( $page - 1 ) * $per_page, $per_page ) );
		}
		return $output;
	}

	/**
	 * Schedule the next batch, unless one is already waiting. Action Scheduler's unique flag would
	 * also match the batch running now (same arguments), so pending actions are looked up instead.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 */
	public static function schedule( string $job_id ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return; // job-status runs the batches instead.
		}
		try {
			$waiting = as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK,
					'args'     => array( $job_id ),
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			);
			if ( empty( $waiting ) ) {
				as_enqueue_async_action( self::HOOK, array( $job_id ), self::GROUP );
			}
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'WPSwings AI Connect jobs: could not schedule job %s: %s', $job_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		}
	}

	/**
	 * Unschedule every Action Scheduler action of the plugin's group (deactivation and uninstall).
	 *
	 * @since 0.1.0
	 */
	public static function unschedule_all(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		try {
			as_unschedule_all_actions( '', array(), self::GROUP );
		} catch ( \Throwable $e ) {
			error_log( 'WPSwings AI Connect jobs: could not unschedule actions: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		}
	}

	/**
	 * Delete jobs without progress for more than $days days.
	 *
	 * @since 0.1.0
	 * @param int $days    Age in days.
	 * @param int $batch   Rows per DELETE.
	 * @param int $batches Most DELETEs per run.
	 * @return int Rows deleted.
	 */
	public static function delete_older_than( int $days, int $batch = 1000, int $batches = 10 ): int {
		global $wpdb;
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$table   = self::table();
		$deleted = 0;
		for ( $i = 0; $i < $batches; $i++ ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$rows     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE updated_at < %s LIMIT %d", $cutoff, $batch ) );
			$deleted += $rows;
			if ( $rows < $batch ) {
				break;
			}
		}
		return $deleted;
	}

	/**
	 * Daily cleanup: reschedule stalled jobs, then delete jobs older than retention_days.
	 *
	 * @since 0.1.0
	 */
	public static function cleanup(): void {
		self::sweep();
		self::delete_older_than( (int) Settings::get( 'retention_days' ) );
	}

	/**
	 * Action Scheduler callback for wps_ai_job_sweep.
	 *
	 * @since 0.1.0
	 */
	public static function run_sweep(): void {
		self::sweep();
	}

	/**
	 * Schedule a batch for every unfinished job that nobody is running and that made no progress
	 * for stale_seconds, e.g. after a fatal error, a time-out or reactivation. While unfinished jobs
	 * remain, the next sweep is scheduled an hour later.
	 *
	 * @since 0.1.0
	 * @return int Jobs rescheduled.
	 */
	public static function sweep(): int {
		global $wpdb;
		$table = self::table();
		$now   = time();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; progress must not be cached.
		$stalled = $wpdb->get_col( $wpdb->prepare( "SELECT job_id FROM {$table} WHERE status IN ('queued','running') AND (locked_until IS NULL OR locked_until < %s) AND updated_at < %s ORDER BY id LIMIT %d", gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now - self::stale_seconds() ), self::SWEEP_LIMIT ) );
		foreach ( $stalled as $job_id ) {
			self::schedule( (string) $job_id );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		if ( null !== $wpdb->get_var( "SELECT id FROM {$table} WHERE status IN ('queued','running') LIMIT 1" ) ) {
			self::schedule_sweep();
		}
		return count( $stalled );
	}

	/**
	 * Schedule the next sweep in an hour, unless one is already waiting.
	 *
	 * @since 0.1.0
	 */
	public static function schedule_sweep(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		try {
			$waiting = as_get_scheduled_actions(
				array(
					'hook'     => self::SWEEP_HOOK,
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			);
			if ( empty( $waiting ) ) {
				as_schedule_single_action( time() + HOUR_IN_SECONDS, self::SWEEP_HOOK, array(), self::GROUP );
			}
		} catch ( \Throwable $e ) {
			error_log( 'WPSwings AI Connect jobs: could not schedule the sweep: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		}
	}

	/**
	 * Delete every job of a user (privacy eraser, wps_ai_erase_user, section 14).
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return int Rows deleted.
	 */
	public static function erase_user( int $user_id ): int {
		global $wpdb;
		$table   = self::table();
		$deleted = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$rows     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE user_id = %d LIMIT 1000", $user_id ) );
			$deleted += $rows;
		} while ( 1000 === $rows );
		return $deleted;
	}

	/**
	 * Seconds per batch, from the wps_ai_job_batch_seconds filter (1 to 25).
	 *
	 * @since 0.1.0
	 */
	public static function batch_seconds(): int {
		/**
		 * Filters the time limit of one bulk job batch, in seconds (1 to 25, under Action Scheduler's 30-second limit).
		 *
		 * @since 0.1.0
		 * @param int $seconds Seconds; default 20.
		 */
		$seconds = (int) apply_filters( 'wps_ai_job_batch_seconds', self::BATCH_SECONDS );
		return max( 1, min( self::MAX_BATCH_SECONDS, $seconds ) );
	}

	/**
	 * Seconds without progress before job-status runs a batch, from the wps_ai_job_stale_seconds filter.
	 *
	 * @since 0.1.0
	 */
	public static function stale_seconds(): int {
		/**
		 * Filters how long a bulk job may go without progress before wps-ai/job-status runs a batch itself.
		 *
		 * @since 0.1.0
		 * @param int $seconds Seconds; default 60.
		 */
		return max( 0, (int) apply_filters( 'wps_ai_job_stale_seconds', self::STALE_SECONDS ) );
	}

	/**
	 * Full table name.
	 *
	 * @since 0.1.0
	 */
	public static function table(): string {
		return ( new JobsTable() )->table();
	}

	/**
	 * Run items from the job's position until the time or item limit. Runs as the job's user.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row     Job row.
	 * @param BulkAbility          $ability The job's ability.
	 * @param int                  $seconds Time limit.
	 * @param string               $claim   This runner's claim; updated when a save extends it.
	 * @return array{processed: int, succeeded: int, failed: int, results: array<int, array<string, mixed>>, target?: array{id: int, values: array<string, mixed>}}|\WP_Error|null Null when another runner took the job over.
	 */
	private static function process( array $row, BulkAbility $ability, int $seconds, string &$claim ) {
		// The user's capabilities, the tool group and the scopes are checked again, as for approvals.
		$permission = $ability->permission();
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$started = microtime( true );
		$items   = self::decode_list( (string) $row['items'] );
		$input   = json_decode( (string) $row['input'], true );
		$input   = is_array( $input ) ? $input : array();
		/**
		 * Progress so far; `target` is set while an item with saved values runs.
		 *
		 * @var array{processed: int, succeeded: int, failed: int, results: array<int, array<string, mixed>>, target?: array{id: int, values: array<string, mixed>}} $progress
		 */
		$progress = array(
			'processed' => (int) $row['processed'],
			'succeeded' => (int) $row['succeeded'],
			'failed'    => (int) $row['failed'],
			'results'   => self::decode_list( (string) $row['results'] ),
		);
		$total    = min( (int) $row['total'], count( $items ) );
		// Values saved for the item at the position before it was written (relative changes).
		$stored = json_decode( (string) ( $row['target'] ?? '' ), true );
		$stored = is_array( $stored ) && isset( $stored['id'], $stored['values'] ) && is_array( $stored['values'] ) ? $stored : null;

		// After a batch that ended without saving progress (a fatal error or time-out), save after every
		// item; when that also fails, the item at the position is the one that crashes: skip it.
		$attempts   = (int) $row['attempts'];
		$save_every = $attempts > 1 ? 1 : self::SAVE_EVERY;
		if ( $attempts >= self::MAX_ATTEMPTS && $progress['processed'] < $total ) {
			$id = (int) $items[ $progress['processed'] ];
			error_log( sprintf( 'WPSwings AI Connect job %s: item %d was skipped after %d batches in a row ended without progress.', (string) $row['job_id'], $id, $attempts - 1 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			$progress['results'][] = array(
				'id'    => $id,
				'error' => __( 'The item stopped the job with a fatal error or time-out several times and was skipped. Fix: ask an administrator to check the PHP error log for this item.', 'wpswings-ai-connect' ),
			);
			++$progress['failed'];
			++$progress['processed'];
			$stored = null;
			if ( ! self::save( $row, $progress, 'running', false, $claim ) ) {
				return null;
			}
		}

		for ( $count = 0; $progress['processed'] < $total && $count < self::BATCH_ITEMS; $count++ ) {
			if ( $count > 0 && microtime( true ) - $started >= $seconds ) {
				break;
			}
			$id = (int) $items[ $progress['processed'] ];
			try {
				$target = self::target( $ability, $id, $input, $stored );
				$reused = null !== $stored && (int) $stored['id'] === $id;
				$stored = null;
				if ( is_array( $target ) && ! isset( $progress['target'] ) ) {
					// Saved before the item is written, so a second run after a crash uses the same values.
					$progress['target'] = array(
						'id'     => $id,
						'values' => $target,
					);
					// Values that were saved by an earlier batch are already stored. A new save would change nothing, which reads as a lost claim.
					// Not progress: an item that crashes after this save must still count towards the skip.
					if ( ! $reused && ! self::save( $row, $progress, 'running', false, $claim, false ) ) {
						return null;
					}
				}
				if ( is_wp_error( $target ) ) {
					$result = $target;
				} else {
					$result = $ability->run_item( $id, is_array( $target ) ? array_merge( $input, array( 'target' => $target ) ) : $input );
				}
			} catch ( \Throwable $e ) {
				error_log( sprintf( 'WPSwings AI Connect job %s item %d failed: %s: %s in %s:%d', (string) $row['job_id'], $id, get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
				$result = new \WP_Error( 'wps_ai_internal', __( 'The tool failed unexpectedly.', 'wpswings-ai-connect' ) );
			}

			if ( is_wp_error( $result ) ) {
				$progress['results'][] = array(
					'id'    => $id,
					'error' => self::error_text( $result ),
				);
				++$progress['failed'];
			} else {
				$item = array( 'id' => $id );
				if ( ! empty( $result['undo_id'] ) ) {
					$item['undo_id'] = (string) $result['undo_id'];
				}
				$progress['results'][] = $item;
				++$progress['succeeded'];
			}
			++$progress['processed'];
			// An item with saved values is saved at once, so its values are never used for the next item.
			$targeted = isset( $progress['target'] );
			unset( $progress['target'] );

			if ( ( $targeted || 0 === $progress['processed'] % $save_every ) && ! self::save( $row, $progress, 'running', false, $claim ) ) {
				return null;
			}
		}
		return $progress;
	}

	/**
	 * The values for an item with relative changes: those saved before a crash when they are for this
	 * item, otherwise worked out now. Null for absolute changes.
	 *
	 * @since 0.1.0
	 * @param BulkAbility               $ability The job's ability.
	 * @param int                       $id      Item id.
	 * @param array<string, mixed>      $input   The job's input.
	 * @param array<string, mixed>|null $stored  Values saved for the item at the position, if any.
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private static function target( BulkAbility $ability, int $id, array $input, ?array $stored ) {
		if ( null !== $stored && (int) $stored['id'] === $id ) {
			return (array) $stored['values'];
		}
		return $ability->target( $id, $input );
	}

	/**
	 * Save progress, if this runner still holds the claim. Extends the claim, or with $release drops it.
	 * Saved progress resets the attempt counter; saving only the values about to be written does not.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed>                                                                                                                                 $row      Job row.
	 * @param array{processed: int, succeeded: int, failed: int, results: array<int, array<string, mixed>>, target?: array{id: int, values: array<string, mixed>}} $progress Progress.
	 * @param string                                                                                                                                               $status   Status to store.
	 * @param bool                                                                                                                                                 $release  Whether the batch is over.
	 * @param string                                                                                                                                               $claim    This runner's claim; set to the extended one.
	 * @param bool                                                                                                                                                 $progressed Whether progress was made, which resets the attempt counter.
	 * @return bool False when another runner took the job over: the batch must stop.
	 */
	private static function save( array $row, array $progress, string $status, bool $release, string &$claim, bool $progressed = true ): bool {
		global $wpdb;
		$now      = gmdate( 'Y-m-d H:i:s' );
		$extended = gmdate( 'Y-m-d H:i:s', time() + self::batch_seconds() + self::CLAIM_GRACE );
		$data     = array(
			'processed'    => $progress['processed'],
			'succeeded'    => $progress['succeeded'],
			'failed'       => $progress['failed'],
			'results'      => (string) wp_json_encode( $progress['results'] ),
			'target'       => isset( $progress['target'] ) ? (string) wp_json_encode( $progress['target'] ) : null,
			'status'       => $status,
			'updated_at'   => $now,
			'locked_until' => $release ? null : max( $claim, $extended ),
		);
		if ( $progressed ) {
			$data['attempts'] = 0;
		}
		if ( 'done' === $status ) {
			$data['finished_at'] = $now;
		}
		// Every save changes processed, status or the claim, so 0 rows means the claim is gone.
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- progress must not be cached.
			self::table(),
			$data,
			array(
				'id'           => (int) $row['id'],
				'locked_until' => $claim,
			)
		);
		if ( 1 !== $updated ) {
			error_log( sprintf( 'WPSwings AI Connect job %s: the batch lost its claim and stopped; another runner carries on.', (string) $row['job_id'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return false;
		}
		if ( ! $release ) {
			$claim = (string) $data['locked_until'];
		}
		return true;
	}

	/**
	 * Stop the whole job: status failed, the error stored, one activity entry.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row   Job row.
	 * @param \WP_Error            $error Why.
	 * @param string               $claim This runner's claim; nothing is written when it is gone.
	 */
	private static function stop( array $row, \WP_Error $error, string $claim ): void {
		global $wpdb;
		$now     = gmdate( 'Y-m-d H:i:s' );
		$data    = $error->get_error_data();
		$value   = array(
			'code'    => (string) $error->get_error_code(),
			'message' => $error->get_error_message(),
			'fix'     => is_array( $data ) && isset( $data['fix'] ) ? (string) $data['fix'] : '',
		);
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- progress must not be cached.
			self::table(),
			array(
				'status'       => 'failed',
				'error'        => (string) wp_json_encode( $value ),
				'updated_at'   => $now,
				'finished_at'  => $now,
				'locked_until' => null,
			),
			array(
				'id'           => (int) $row['id'],
				'locked_until' => $claim,
			)
		);
		if ( 1 !== $updated ) {
			return;
		}
		/* translators: 1: why the job stopped, 2: what the job does. */
		self::record( $row, 'error', sprintf( __( 'Job stopped: %1$s: %2$s', 'wpswings-ai-connect' ), $value['message'], (string) $row['summary'] ) );
	}

	/**
	 * Write the job's closing activity entry.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row     Job row.
	 * @param string               $status  Activity status.
	 * @param string               $summary Summary.
	 */
	private static function record( array $row, string $status, string $summary ): void {
		try {
			Services::activity_log()->record(
				array(
					'user_id'     => (int) $row['user_id'],
					'client_id'   => (string) $row['client_id'],
					'auth_method' => (string) $row['auth_method'],
					'tool'        => (string) $row['tool'],
					'summary'     => Redactor::summary( $summary, null ),
					'status'      => $status,
					'duration_ms' => 0,
					'request_id'  => '' !== (string) $row['request_id'] ? (string) $row['request_id'] : wp_generate_uuid4(),
				)
			);
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'WPSwings AI Connect activity log write failed for job %s: %s: %s', (string) $row['job_id'], get_class( $e ), $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		}
	}

	/**
	 * Summary of a finished job, e.g. "Job finished: 498 of 500 done, 2 failed: Update 500 content items: status".
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row with the final counts.
	 */
	private static function finished_summary( array $row ): string {
		/* translators: 1: items done, 2: items in the job, 3: items failed, 4: what the job does. */
		return sprintf( __( 'Job finished: %1$d of %2$d done, %3$d failed: %4$s', 'wpswings-ai-connect' ), (int) $row['succeeded'], (int) $row['total'], (int) $row['failed'], (string) $row['summary'] );
	}

	/**
	 * An item's error as one line: the message and the fix, as in a tool result's text (section 10.6).
	 *
	 * @since 0.1.0
	 * @param \WP_Error $error The error.
	 */
	private static function error_text( \WP_Error $error ): string {
		$data = $error->get_error_data();
		$fix  = is_array( $data ) && isset( $data['fix'] ) ? (string) $data['fix'] : '';
		return '' === $fix ? $error->get_error_message() : $error->get_error_message() . ' Fix: ' . $fix;
	}

	/**
	 * One stored item result as output.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $result Stored result.
	 * @return array<string, mixed>
	 */
	private static function item_output( array $result ): array {
		$failed = isset( $result['error'] );
		return array(
			'id'      => (int) $result['id'],
			'status'  => $failed ? 'error' : 'ok',
			'undo_id' => isset( $result['undo_id'] ) ? (string) $result['undo_id'] : '',
			'message' => $failed ? (string) $result['error'] : '',
		);
	}

	/**
	 * A JSON list from the table, or an empty list.
	 *
	 * @since 0.1.0
	 * @param string $json JSON.
	 * @return array<int, mixed>
	 */
	private static function decode_list( string $json ): array {
		$value = json_decode( $json, true );
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/**
	 * A UTC datetime from the table as a timestamp.
	 *
	 * @since 0.1.0
	 * @param string $utc UTC 'Y-m-d H:i:s'.
	 */
	private static function timestamp( string $utc ): int {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? 0 : $time;
	}

	/**
	 * A UTC datetime from the table in ISO 8601, in the site time zone.
	 *
	 * @since 0.1.0
	 * @param string $utc UTC 'Y-m-d H:i:s'.
	 */
	private static function iso( string $utc ): string {
		return ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( DATE_ATOM );
	}
}
