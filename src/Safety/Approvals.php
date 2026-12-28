<?php
/**
 * Approvals queue: risky tool calls wait for an administrator.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Auth\Connections;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Core\Services;
use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Db\Tables\Approvals as ApprovalsTable;
use WPSwings\AIConnect\Mcp\ToolBridge;
use WPSwings\AIConnect\Mcp\ToolCall;

defined( 'ABSPATH' ) || exit;

/**
 * Stores pending calls, applies the first decision, runs approved calls as the requesting user
 * and expires the rest (docs/ARCHITECTURE.md, section 16).
 *
 * @since 0.1.0
 */
final class Approvals {

	/**
	 * Job statuses.
	 *
	 * @since 0.1.0
	 */
	const STATUSES = array( 'pending', 'running', 'approved', 'failed', 'denied', 'expired' );

	/**
	 * Statuses of decided jobs, deleted after the retention period.
	 *
	 * @since 0.1.0
	 */
	const CLOSED = array( 'approved', 'failed', 'denied', 'expired' );

	/**
	 * Capability needed to approve or deny.
	 *
	 * @since 0.1.0
	 */
	const APPROVER_CAPABILITY = 'manage_options';

	/**
	 * Minutes after which a job still running (the PHP request died mid-run) is marked failed.
	 *
	 * @since 0.1.0
	 */
	const INTERRUPTED_MINUTES = 15;

	/**
	 * Jobs per page in query(): default and maximum.
	 *
	 * @since 0.1.0
	 */
	const PER_PAGE     = 20;
	const MAX_PER_PAGE = 100;

	/**
	 * Tool bridge that runs approved calls.
	 *
	 * @since 0.1.0
	 * @var ToolBridge|null
	 */
	private $bridge;

	/**
	 * Create the queue.
	 *
	 * @since 0.1.0
	 * @param ToolBridge|null $bridge Tool bridge for approved calls; the default one when null.
	 */
	public function __construct( ?ToolBridge $bridge = null ) {
		$this->bridge = $bridge;
	}

	/**
	 * Whether a call to the ability waits for approval: the ability's own flag, its input, or the
	 * filter. The filter can add approval; it cannot remove it from an ability that sets the flag.
	 *
	 * @since 0.1.0
	 * @param \WP_Ability          $ability The ability.
	 * @param Context              $context The caller.
	 * @param array<string, mixed> $input   The call's input; empty when there is no call yet (tools/list).
	 */
	public static function required( \WP_Ability $ability, Context $context, array $input = array() ): bool {
		$meta = $ability->get_meta();
		if ( isset( $meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) && true === $meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) {
			return true;
		}

		// A WPSwings plugin's tool that changes something waits for approval, unless its plugin says
		// "wps_ai_requires_approval => false" for that tool (section 28). Read-only tools never wait.
		if ( 0 === strpos( $ability->get_name(), 'wpswings-' ) && empty( $meta['annotations']['readonly'] ) && ! array_key_exists( AbstractAbility::META_REQUIRES_APPROVAL, $meta ) ) {
			return true;
		}

		// Some calls need approval because of their input, e.g. content-save scheduling a post.
		if ( isset( $meta[ AbstractAbility::META_APPROVAL_BY_INPUT ] ) && true === $meta[ AbstractAbility::META_APPROVAL_BY_INPUT ] ) {
			$own = AbstractAbility::instance( $ability->get_name() );
			if ( null !== $own && $own->requires_approval_for( $input ) ) {
				return true;
			}
		}

		// An ability that does what another one does (bulk-update saves content) also waits when the other one does.
		$names = array( $ability->get_name() );
		if ( isset( $meta[ AbstractAbility::META_APPROVAL_AS ] ) && is_array( $meta[ AbstractAbility::META_APPROVAL_AS ] ) ) {
			foreach ( $meta[ AbstractAbility::META_APPROVAL_AS ] as $name ) {
				$other = function_exists( 'wp_get_ability' ) ? wp_get_ability( (string) $name ) : null;
				if ( $other instanceof \WP_Ability ) {
					$other_meta = $other->get_meta();
					if ( isset( $other_meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) && true === $other_meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) {
						return true;
					}
				}
				$names[] = (string) $name;
			}
		}

		foreach ( $names as $name ) {
			/**
			 * Filters whether a call to an ability waits for an administrator's approval.
			 *
			 * Only adds approval: abilities that require it (role changes, plugin changes, refunds)
			 * always do, whatever this returns.
			 *
			 * @since 0.1.0
			 * @param bool    $required Whether the call needs approval. Default false.
			 * @param string  $ability  Ability name, e.g. wps-ai/content-publish.
			 * @param Context $context  The caller.
			 */
			if ( true === (bool) apply_filters( 'wps_ai_requires_approval', false, $name, $context ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Store a call for approval.
	 *
	 * @since 0.1.0
	 * @param string       $tool    Ability name.
	 * @param array<mixed> $input   Validated, sanitized input.
	 * @param string       $label   Ability label, shown to the administrator.
	 * @param Context      $context     The caller.
	 * @param string       $fingerprint What the call acts on, as it is now (AbstractAbility::approval_fingerprint()).
	 * @return array<string, mixed>|\WP_Error The stored job row.
	 */
	public function request( string $tool, array $input, string $label, Context $context, string $fingerprint = '' ) {
		global $wpdb;
		$json = wp_json_encode( $input );
		if ( false === $json ) {
			return self::internal( 'could not encode the input' );
		}

		$now = time();
		$row = array(
			'job_id'      => wp_generate_uuid4(),
			'created_at'  => gmdate( 'Y-m-d H:i:s', $now ),
			'expires_at'  => gmdate( 'Y-m-d H:i:s', $now + (int) Settings::get( 'approval_expiry_hours' ) * HOUR_IN_SECONDS ),
			'user_id'     => $context->user_id(),
			'client_id'   => substr( $context->client_id(), 0, 255 ),
			'auth_method' => substr( $context->auth_method(), 0, 20 ),
			'credential'  => substr( Connections::credential(), 0, 36 ),
			'scopes'      => substr( implode( ' ', $context->scopes() ), 0, 100 ),
			'tool'        => substr( $tool, 0, 100 ),
			'input'       => $json,
			'summary'     => Redactor::summary( $label, null ),
			'status'      => 'pending',
			'fingerprint' => substr( $fingerprint, 0, 64 ),
		);

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( self::table(), $row, array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) );
		$wpdb->suppress_errors( $suppress );
		if ( false === $inserted ) {
			return self::internal( 'could not store the request: ' . $wpdb->last_error );
		}

		$row['id']         = (int) $wpdb->insert_id;
		$row['decided_by'] = 0;
		$row['decided_at'] = null;
		$row['result']     = null;

		/**
		 * Fires after a call is stored for approval (the Approvals screen sends its notice).
		 *
		 * @since 0.1.0
		 * @param array<string, mixed> $job The job, as Approvals::job() returns it.
		 */
		do_action( 'wps_ai_approval_requested', self::job( $row ) );
		return $row;
	}

	/**
	 * The error for an approved call whose item changed while it waited (section 16).
	 *
	 * @since 0.1.0
	 */
	public static function changed(): \WP_Error {
		return new \WP_Error(
			'wps_ai_conflict',
			__( 'Conflict: the item changed after this request was made, so the approved request was not run.', 'wpswings-ai-connect' ),
			array(
				'status' => 409,
				'fix'    => __( 'check the item, then ask again so an administrator approves it as it is now.', 'wpswings-ai-connect' ),
			)
		);
	}

	/**
	 * One job by its job id. A pending job past its expiry is marked expired first.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null The job row, or null when there is none.
	 */
	public function get( string $job_id ): ?array {
		$row = $this->row( $job_id );
		if ( null !== $row && $this->overdue( $row ) && $this->expire( $row ) ) {
			$row = $this->row( $job_id );
		}
		return $row;
	}

	/**
	 * One job for the Approvals screen (section 16): the columns, with input and result decoded and
	 * dates in ISO 8601. No capability check; the caller checks manage_options.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null
	 */
	public function find( string $job_id ): ?array {
		$row = $this->get( $job_id );
		return null === $row ? null : self::job( $row );
	}

	/**
	 * Jobs for the Approvals screen, newest first. No capability check; the caller checks manage_options.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $args status (one of STATUSES), per_page (1-100, default 20), page (default 1).
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;
		$this->expire_overdue();
		$table    = self::table();
		$per_page = isset( $args['per_page'] ) ? min( self::MAX_PER_PAGE, max( 1, (int) $args['per_page'] ) ) : self::PER_PAGE;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$status   = isset( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ? (string) $args['status'] : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE ( %s = '' OR status = %s )", $status, $status ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ( %s = '' OR status = %s ) ORDER BY id DESC LIMIT %d OFFSET %d", $status, $status, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = self::job( $row );
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Number of jobs waiting for a decision (tab badge, admin bar).
	 *
	 * @since 0.1.0
	 */
	public function pending_count(): int {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; the count must be current.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND expires_at > %s", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Approve or deny a pending job. The first decision wins; an approved job runs straight
	 * away as the requesting user, with that user's capabilities now.
	 *
	 * The caller (the Approvals screen) checks the nonce; the capability is checked here too.
	 *
	 * @since 0.1.0
	 * @param string $job_id     Job id.
	 * @param bool   $approve    True to approve, false to deny.
	 * @param int    $decided_by User id of the administrator.
	 * @return array<string, mixed>|\WP_Error The job (see output()), or why it was not decided.
	 */
	public function decide( string $job_id, bool $approve, int $decided_by ) {
		global $wpdb;
		if ( ! user_can( $decided_by, self::APPROVER_CAPABILITY ) ) {
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'Permission denied: you cannot approve AI requests.', 'wpswings-ai-connect' ),
				array(
					'status' => 403,
					'fix'    => __( 'ask an administrator who can manage options.', 'wpswings-ai-connect' ),
				)
			);
		}

		$row = $this->get( $job_id );
		if ( null === $row ) {
			return new \WP_Error( 'wps_ai_not_found', __( 'Not found: there is no such request.', 'wpswings-ai-connect' ), array( 'status' => 404 ) );
		}
		if ( 'pending' !== $row['status'] ) {
			return self::closed( $row );
		}
		// Checked before the UPDATE, so the job stays pending for another administrator.
		if ( $approve && (int) $row['user_id'] === $decided_by && self::needs_other_approver( $row ) ) {
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'Permission denied: you asked for this change, and it involves an administrator-level role, so another administrator must approve it.', 'wpswings-ai-connect' ),
				array(
					'status' => 403,
					'fix'    => __( 'ask another administrator to approve it, or deny it.', 'wpswings-ai-connect' ),
				)
			);
		}

		$now   = gmdate( 'Y-m-d H:i:s' );
		$table = self::table();
		// One conditional UPDATE, so of two decisions at the same moment only one changes the row.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; a decision must not be cached.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, decided_by = %d, decided_at = %s WHERE id = %d AND status = 'pending' AND expires_at > %s", $approve ? 'running' : 'denied', $decided_by, $now, (int) $row['id'], $now ) );
		if ( 1 !== (int) $changed ) {
			$current = $this->get( $job_id );
			return self::closed( null !== $current ? $current : $row );
		}

		$decider = get_userdata( $decided_by );
		$name    = $decider ? $decider->display_name : '#' . $decided_by;

		if ( ! $approve ) {
			/* translators: 1: administrator's display name, 2: what was requested. */
			$this->record( $row, 'denied', sprintf( __( 'Denied by %1$s: %2$s', 'wpswings-ai-connect' ), $name, $row['summary'] ), 0 );
			$this->decided( $job_id );
			return $this->output_of( $job_id );
		}

		$started    = microtime( true );
		$request_id = wp_generate_uuid4();
		// The undo journal links what the approved call changes to this decision's activity entry.
		Journal::set_request( $request_id );
		try {
			list( $status, $result, $log ) = $this->run( $row );
		} finally {
			Journal::set_request( '' );
		}
		$json = null === $result ? '' : (string) wp_json_encode( $result );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, result = %s WHERE id = %d AND status = 'running'", $status, $json, (int) $row['id'] ) );

		/* translators: 1: administrator's display name, 2: what was requested. */
		$this->record( $row, $log, sprintf( __( 'Approved by %1$s: %2$s', 'wpswings-ai-connect' ), $name, $row['summary'] ), (int) round( ( microtime( true ) - $started ) * 1000 ), $request_id );
		$this->decided( $job_id );
		return $this->output_of( $job_id );
	}

	/**
	 * Whether a job must be approved by someone other than its requester (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $job Job row.
	 */
	public static function needs_other_approver( array $job ): bool {
		$ability = AbstractAbility::instance( (string) $job['tool'] );
		if ( null === $ability ) {
			return false;
		}
		$input = json_decode( (string) $job['input'], true );
		return $ability->needs_second_approver( is_array( $input ) ? $input : array() );
	}

	/**
	 * Mark pending jobs past their expiry as expired, recording each.
	 *
	 * @since 0.1.0
	 * @param int $limit   Jobs per batch.
	 * @param int $batches Most batches in one run.
	 * @return int Jobs expired.
	 */
	public function expire_overdue( int $limit = 500, int $batches = 10 ): int {
		global $wpdb;
		$table   = self::table();
		$expired = 0;
		for ( $i = 0; $i < $batches; $i++ ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND expires_at <= %s ORDER BY id ASC LIMIT %d", gmdate( 'Y-m-d H:i:s' ), max( 1, $limit ) ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();
			foreach ( $rows as $row ) {
				if ( $this->expire( $row ) ) {
					++$expired;
				}
			}
			if ( count( $rows ) < $limit ) {
				break;
			}
		}
		return $expired;
	}

	/**
	 * Mark jobs that have been running longer than INTERRUPTED_MINUTES as failed (wps_ai_interrupted):
	 * the request that ran them died (fatal error, time limit, lost connection), so nothing else will.
	 *
	 * @since 0.1.0
	 * @param int $minutes Age of the decision in minutes.
	 * @return int Jobs marked failed.
	 */
	public function fail_interrupted( int $minutes = self::INTERRUPTED_MINUTES ): int {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $minutes ) * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'running' AND decided_at IS NOT NULL AND decided_at < %s ORDER BY id ASC LIMIT 500", $cutoff ), ARRAY_A );
		$failed = 0;
		$result = (string) wp_json_encode( self::error_result( 'wps_ai_interrupted', __( 'The approved request stopped before it finished (the server ended the run). Check the site, then ask again if needed.', 'wpswings-ai-connect' ) ) );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', result = %s WHERE id = %d AND status = 'running'", $result, (int) $row['id'] ) );
			if ( 1 !== (int) $changed ) {
				continue;
			}
			/* translators: %s: what was requested. */
			$this->record( $row, 'error', sprintf( __( 'Interrupted while running: %s', 'wpswings-ai-connect' ), $row['summary'] ), 0 );
			$this->decided( (string) $row['job_id'] );
			++$failed;
		}
		return $failed;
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
		if ( $user_id <= 0 ) {
			return 0;
		}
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
	 * Delete every job whose input names an email address, also one that
	 * belongs to no account (privacy eraser: core's erasers work by email; section 14).
	 *
	 * @since 0.1.0
	 * @param string $email Email address.
	 * @return int Rows deleted.
	 */
	public static function erase_email( string $email ): int {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return 0;
		}
		$table   = self::table();
		$like    = '%' . $wpdb->esc_like( '"email":' . (string) wp_json_encode( $email ) ) . '%';
		$deleted = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$rows     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE input LIKE %s LIMIT 1000", $like ) );
			$deleted += $rows;
		} while ( 1000 === $rows );
		return $deleted;
	}

	/**
	 * Delete decided and expired jobs created more than $days days ago. Pending and running
	 * jobs are kept.
	 *
	 * @since 0.1.0
	 * @param int $days    Age in days.
	 * @param int $batch   Rows per DELETE.
	 * @param int $batches Most DELETEs per run.
	 * @return int Rows deleted.
	 */
	public function delete_older_than( int $days, int $batch = 5000, int $batches = 10 ): int {
		global $wpdb;
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$table   = self::table();
		$deleted = 0;
		for ( $i = 0; $i < $batches; $i++ ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$rows     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status IN ('approved', 'failed', 'denied', 'expired') AND created_at < %s LIMIT %d", $cutoff, $batch ) );
			$deleted += $rows;
			if ( $rows < $batch ) {
				break;
			}
		}
		return $deleted;
	}

	/**
	 * Daily cleanup: expire overdue jobs, then delete old closed ones (retention_days).
	 *
	 * @since 0.1.0
	 */
	public static function cleanup(): void {
		$approvals = new self();
		$approvals->fail_interrupted();
		$approvals->expire_overdue();
		$approvals->delete_older_than( (int) Settings::get( 'retention_days' ) );
	}

	/**
	 * The job as the approval-status tool returns it.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 * @return array<string, mixed>
	 */
	public static function output( array $row ): array {
		$result = null;
		if ( isset( $row['result'] ) && is_string( $row['result'] ) && '' !== $row['result'] ) {
			$decoded = json_decode( $row['result'], true );
			$result  = is_array( $decoded ) ? $decoded : null;
		}
		return array(
			'job_id'     => (string) $row['job_id'],
			'status'     => (string) $row['status'],
			'tool'       => (string) $row['tool'],
			'request'    => (string) $row['summary'],
			'created_at' => self::iso( (string) $row['created_at'] ),
			'expires_at' => self::iso( (string) $row['expires_at'] ),
			'decided_at' => empty( $row['decided_at'] ) ? null : self::iso( (string) $row['decided_at'] ),
			'result'     => $result,
		);
	}

	/**
	 * A job for the Approvals screen and the notice hooks: the columns, with input and result decoded
	 * and dates as ISO 8601 in the site time zone.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 * @return array<string, mixed>
	 */
	public static function job( array $row ): array {
		$input  = isset( $row['input'] ) ? json_decode( (string) $row['input'], true ) : null;
		$result = isset( $row['result'] ) && is_string( $row['result'] ) && '' !== $row['result'] ? json_decode( $row['result'], true ) : null;
		return array(
			'id'           => (int) ( $row['id'] ?? 0 ),
			'job_id'       => (string) $row['job_id'],
			'created_at'   => self::iso( (string) $row['created_at'] ),
			'expires_at'   => self::iso( (string) $row['expires_at'] ),
			'user_id'      => (int) $row['user_id'],
			'client_id'    => (string) $row['client_id'],
			'auth_method'  => (string) $row['auth_method'],
			'credential'   => (string) ( $row['credential'] ?? '' ),
			'scopes'       => (string) $row['scopes'],
			'tool'         => (string) $row['tool'],
			'input'        => is_array( $input ) ? $input : array(),
			'summary'      => (string) $row['summary'],
			'status'       => (string) $row['status'],
			'decided_by'   => (int) ( $row['decided_by'] ?? 0 ),
			'decided_at'   => empty( $row['decided_at'] ) ? null : self::iso( (string) $row['decided_at'] ),
			'result'       => is_array( $result ) ? $result : null,
			'approval_url' => self::approval_url( (string) $row['job_id'] ),
		);
	}

	/**
	 * The immediate result of a call that waits for approval.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 * @return array<string, string>
	 */
	public static function pending_output( array $row ): array {
		return array(
			'status'       => 'pending',
			'job_id'       => (string) $row['job_id'],
			'approval_url' => self::approval_url( (string) $row['job_id'] ),
			'expires_at'   => self::iso( (string) $row['expires_at'] ),
			'message'      => __( 'Waiting for a site administrator to approve this in wp-admin. Check the outcome with wps-ai/approval-status.', 'wpswings-ai-connect' ),
		);
	}

	/**
	 * Link to the job on the Approvals screen.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 */
	public static function approval_url( string $job_id ): string {
		return admin_url( 'admin.php?page=wpswings-ai-connect&tab=approvals&job=' . rawurlencode( $job_id ) );
	}

	/**
	 * Full table name.
	 *
	 * @since 0.1.0
	 */
	public static function table(): string {
		return ( new ApprovalsTable() )->table();
	}

	/**
	 * Run an approved job as the requesting user.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 * @return array{0: string, 1: array<mixed>|null, 2: string} Job status, result, activity status.
	 */
	private function run( array $row ): array {
		$user_id = (int) $row['user_id'];
		if ( ! get_userdata( $user_id ) ) {
			return array( 'failed', self::error_result( 'wps_ai_not_found', __( 'Not found: the user who asked no longer exists.', 'wpswings-ai-connect' ) ), 'error' );
		}

		if ( ! Connections::is_live( $user_id, (string) $row['auth_method'], (string) $row['client_id'], (string) ( $row['credential'] ?? '' ) ) ) {
			return array( 'failed', self::error_result( 'wps_ai_connection_revoked', __( 'Not run: the AI connection that asked for this was revoked or has expired.', 'wpswings-ai-connect' ) ), 'error' );
		}

		$input   = json_decode( (string) $row['input'], true );
		$scopes  = array_values( array_filter( explode( ' ', (string) $row['scopes'] ) ) );
		$context = new ApprovalContext( $user_id, (string) $row['client_id'], (string) $row['auth_method'], $scopes, (string) $row['credential'] );
		$bridge  = null !== $this->bridge ? $this->bridge : new ToolBridge();

		$previous = get_current_user_id();
		wp_set_current_user( $user_id );
		try {
			$call = $bridge->run_approved( (string) $row['tool'], is_array( $input ) ? $input : array(), $context, (string) ( $row['fingerprint'] ?? '' ) );
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'WPSwings AI Connect approved job %s failed: %s: %s in %s:%d', (string) $row['job_id'], get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			$error = ToolCall::public_error( new \WP_Error( 'exception', $e->getMessage() ), (string) $row['tool'] );
			return array( 'failed', self::error_result( (string) $error->get_error_code(), $error->get_error_message() ), 'error' );
		} finally {
			wp_set_current_user( $previous );
		}

		if ( null === $call ) {
			return array( 'failed', self::error_result( 'wps_ai_not_found', __( 'Not found: this tool is no longer available.', 'wpswings-ai-connect' ) ), 'error' );
		}
		if ( $call->is_invalid_params() ) {
			/* translators: %s: validation message. */
			return array( 'failed', self::error_result( 'wps_ai_invalid_input', sprintf( __( 'Invalid input: %s', 'wpswings-ai-connect' ), $call->invalid_message() ) ), 'error' );
		}

		$result     = $call->result();
		$structured = isset( $result['structuredContent'] ) ? $result['structuredContent'] : null;
		if ( $structured instanceof \stdClass ) {
			$structured = array();
		}
		return array( 'ok' === $call->status() ? 'approved' : 'failed', is_array( $structured ) ? $structured : null, $call->status() );
	}

	/**
	 * One job row by job id, as stored.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null
	 */
	private function row( string $job_id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; status changes must be seen at once.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE job_id = %s", $job_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The output of a job, read again after a change.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function output_of( string $job_id ) {
		$row = $this->row( $job_id );
		return null === $row ? self::internal( 'job disappeared after the decision' ) : self::output( $row );
	}

	/**
	 * Whether a pending job is past its expiry.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 */
	private function overdue( array $row ): bool {
		return 'pending' === $row['status'] && (string) $row['expires_at'] <= gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Mark one pending job expired and record it, unless it was decided meanwhile.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 * @return bool Whether this call expired it.
	 */
	private function expire( array $row ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired' WHERE id = %d AND status = 'pending'", (int) $row['id'] ) );
		if ( 1 !== (int) $changed ) {
			return false;
		}
		/* translators: %s: what was requested. */
		$this->record( $row, 'error', sprintf( __( 'Approval expired: %s', 'wpswings-ai-connect' ), $row['summary'] ), 0 );
		$this->decided( (string) $row['job_id'] );
		return true;
	}

	/**
	 * Fire wps_ai_approval_decided with the job in its final state.
	 *
	 * @since 0.1.0
	 * @param string $job_id Job id.
	 */
	private function decided( string $job_id ): void {
		$row = $this->row( $job_id );
		if ( null === $row ) {
			return;
		}
		/**
		 * Fires after a job is approved, denied, fails, expires or is interrupted, with its final status.
		 *
		 * @since 0.1.0
		 * @param array<string, mixed> $job The job, as Approvals::job() returns it.
		 */
		do_action( 'wps_ai_approval_decided', self::job( $row ) );
	}

	/**
	 * Record a decision or expiry in the activity log, as the requesting user and connection.
	 * A failed write is logged and never changes the outcome.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row         Job row.
	 * @param string               $status      Activity status.
	 * @param string               $summary     Summary.
	 * @param int                  $duration_ms Run time.
	 * @param string               $request_id  Request id; a new one when empty.
	 */
	private function record( array $row, string $status, string $summary, int $duration_ms, string $request_id = '' ): void {
		try {
			Services::activity_log()->record(
				array(
					'user_id'     => (int) $row['user_id'],
					'client_id'   => (string) $row['client_id'],
					'auth_method' => (string) $row['auth_method'],
					'tool'        => (string) $row['tool'],
					'summary'     => Redactor::summary( $summary, null ),
					'status'      => $status,
					'duration_ms' => $duration_ms,
					'request_id'  => '' !== $request_id ? $request_id : wp_generate_uuid4(),
				)
			);
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'WPSwings AI Connect activity log write failed for job %s: %s: %s', (string) $row['job_id'], get_class( $e ), $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		}
	}

	/**
	 * Why a job that is not pending cannot be decided.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Job row.
	 */
	private static function closed( array $row ): \WP_Error {
		$message = 'expired' === $row['status']
			? __( 'Conflict: this request expired before anyone decided.', 'wpswings-ai-connect' )
			: __( 'Conflict: this request was already decided.', 'wpswings-ai-connect' );
		return new \WP_Error(
			'wps_ai_conflict',
			$message,
			array(
				'status' => 409,
				'job'    => self::output( $row ),
			)
		);
	}

	/**
	 * A tool error result (section 10.6) for a job that could not run.
	 *
	 * @since 0.1.0
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return array<string, array<string, string>>
	 */
	private static function error_result( string $code, string $message ): array {
		return array(
			'error' => array(
				'code'    => $code,
				'message' => $message,
				'fix'     => '',
			),
		);
	}

	/**
	 * A wps_ai_internal error; the detail goes to the PHP error log.
	 *
	 * @since 0.1.0
	 * @param string $detail What failed.
	 */
	private static function internal( string $detail ): \WP_Error {
		error_log( 'WPSwings AI Connect approvals: ' . $detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		return new \WP_Error(
			'wps_ai_internal',
			__( 'The request could not be stored for approval.', 'wpswings-ai-connect' ),
			array( 'fix' => __( 'try again; if it keeps failing, ask an administrator to check the PHP error log.', 'wpswings-ai-connect' ) )
		);
	}

	/**
	 * A UTC datetime as ISO 8601 in the site time zone.
	 *
	 * @since 0.1.0
	 * @param string $utc UTC datetime (Y-m-d H:i:s).
	 */
	private static function iso( string $utc ): string {
		return ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( DATE_ATOM );
	}
}
