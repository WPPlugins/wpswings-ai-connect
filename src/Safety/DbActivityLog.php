<?php
/**
 * Activity log stored in the wps_ai_activity table.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Db\Tables\Activity;

defined( 'ABSPATH' ) || exit;

/**
 * The real activity log (docs/ARCHITECTURE.md, section 6).
 *
 * @since 0.1.0
 */
final class DbActivityLog implements ActivityLog {

	/**
	 * Statuses an entry may have (section 6); anything else is stored as error.
	 */
	const STATUSES = array( 'ok', 'error', 'denied', 'rate_limited', 'pending', 'undone' );

	/**
	 * Default and largest page size.
	 */
	const PER_PAGE     = 20;
	const MAX_PER_PAGE = 100;

	/**
	 * Columns returned by query().
	 */
	const COLUMNS = 'id, created_at, user_id, client_id, auth_method, tool, summary, status, duration_ms, request_id';

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	public function record( array $entry ): int {
		global $wpdb;
		$status = isset( $entry['status'] ) && in_array( $entry['status'], self::STATUSES, true ) ? (string) $entry['status'] : 'error';
		$row    = array(
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'user_id'     => isset( $entry['user_id'] ) ? max( 0, (int) $entry['user_id'] ) : 0,
			'client_id'   => self::text( $entry, 'client_id', 255 ),
			'auth_method' => self::text( $entry, 'auth_method', 20 ),
			'tool'        => self::text( $entry, 'tool', 100 ),
			// Callers redact already; strip again so nothing secret is ever stored.
			'summary'     => Redactor::cut( Redactor::strip_secrets( isset( $entry['summary'] ) ? (string) $entry['summary'] : '' ) ),
			'status'      => $status,
			'duration_ms' => isset( $entry['duration_ms'] ) ? max( 0, (int) $entry['duration_ms'] ) : 0,
			'request_id'  => self::text( $entry, 'request_id', 36 ),
		);

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( self::table(), $row, array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ) );
		$wpdb->suppress_errors( $suppress );
		if ( false === $inserted ) {
			error_log( 'WPSwings AI Connect could not write the activity log: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array<int, array<string, mixed>>
	 */
	public function query( array $args = array() ): array {
		global $wpdb;
		$per_page               = isset( $args['per_page'] ) ? min( self::MAX_PER_PAGE, max( 1, (int) $args['per_page'] ) ) : self::PER_PAGE;
		$page                   = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		list( $where, $values ) = self::where( $args );

		$table = self::table();
		$sql   = 'SELECT ' . self::COLUMNS . " FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; every value is a placeholder; the log is not cached.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $values, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );

		$entries = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['id']          = (int) $row['id'];
			$row['user_id']     = (int) $row['user_id'];
			$row['duration_ms'] = (int) $row['duration_ms'];
			$entries[]          = $row;
		}
		return $entries;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $args Filters.
	 */
	public function count( array $args = array() ): int {
		global $wpdb;
		list( $where, $values ) = self::where( $args );
		$table                  = self::table();
		$sql                    = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; every value is a placeholder; the log is not cached.
		$count = empty( $values ) ? $wpdb->get_var( $sql ) : $wpdb->get_var( $wpdb->prepare( $sql, $values ) );
		// phpcs:enable
		return (int) $count;
	}

	/**
	 * Delete entries older than a number of days, in batches.
	 *
	 * @since 0.1.0
	 * @param int $days    Retention in days.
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
			$rows     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT %d", $cutoff, $batch ) );
			$deleted += $rows;
			if ( $rows < $batch ) {
				break;
			}
		}
		return $deleted;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 */
	public function erase_user( int $user_id ): int {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return 0;
		}
		$table   = self::table();
		$deleted = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
			$rows     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE user_id = %d LIMIT 5000", $user_id ) );
			$deleted += $rows;
		} while ( 5000 === $rows );
		return $deleted;
	}

	/**
	 * WHERE clause and its values for the filters of query() and count().
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $args Filters.
	 * @return array{0: string, 1: array<int, int|string>}
	 */
	private static function where( array $args ): array {
		global $wpdb;
		$clauses = array( '1=1' );
		$values  = array();
		if ( isset( $args['user_id'] ) ) {
			$clauses[] = 'user_id = %d';
			$values[]  = (int) $args['user_id'];
		}
		foreach ( array( 'client_id', 'tool', 'status' ) as $column ) {
			if ( isset( $args[ $column ] ) ) {
				$clauses[] = "{$column} = %s";
				$values[]  = (string) $args[ $column ];
			}
		}
		if ( ! empty( $args['since'] ) ) {
			$clauses[] = 'created_at >= %s';
			$values[]  = (string) $args['since'];
		}
		if ( ! empty( $args['until'] ) ) {
			$clauses[] = 'created_at <= %s';
			$values[]  = (string) $args['until'];
		}
		if ( isset( $args['search'] ) && '' !== $args['search'] ) {
			$like      = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = '(summary LIKE %s OR tool LIKE %s)';
			$values[]  = $like;
			$values[]  = $like;
		}
		return array( implode( ' AND ', $clauses ), $values );
	}

	/**
	 * A string field cut to its column length.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $entry Entry.
	 * @param string               $key   Field.
	 * @param int                  $max   Column length.
	 */
	private static function text( array $entry, string $key, int $max ): string {
		$value = isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) ? (string) $entry[ $key ] : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Full table name.
	 *
	 * @since 0.1.0
	 */
	private static function table(): string {
		return ( new Activity() )->table();
	}
}
