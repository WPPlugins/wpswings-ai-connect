<?php
/**
 * Undo journal: before and after snapshots of every write.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\CallScope;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Core\Services;
use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Db\Tables\Journal as JournalTable;

defined( 'ABSPATH' ) || exit;

/**
 * Records what write tools change and reverts an entry when nothing changed since
 * (docs/ARCHITECTURE.md, section 17).
 *
 * @since 0.1.0
 */
final class Journal {

	/**
	 * Post meta keys kept in a post snapshot.
	 *
	 * @since 0.1.0
	 */
	const POST_META = array( '_thumbnail_id', '_wp_attachment_image_alt' );

	/**
	 * Post fields kept in a post snapshot, all restored by undo.
	 *
	 * @since 0.1.0
	 */
	const POST_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent', 'post_date', 'post_date_gmt' );

	/**
	 * Extra post meta keys kept in a menu item (nav_menu_item) snapshot.
	 *
	 * @since 0.1.0
	 */
	const MENU_ITEM_META = array( '_menu_item_type', '_menu_item_object', '_menu_item_object_id', '_menu_item_url', '_menu_item_menu_item_parent', '_menu_item_target' );

	/**
	 * Settings that can be captured and restored, with the capability needed to undo them.
	 * nav_menu_locations is the active theme's theme mod.
	 *
	 * @since 0.1.0
	 */
	const OPTIONS = array(
		'nav_menu_locations' => 'edit_theme_options',
	);

	/**
	 * Request id of the tools/call running now, stored with its entry.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	private static $request_id = '';

	/**
	 * Built-in snapshot types, which modules cannot take.
	 */
	const BUILT_IN_TYPES = array( 'post', 'term', 'comment', 'option' );

	/**
	 * Types only entries of removed tools have (user, plugin, theme and settings management). They are
	 * never reverted, and modules cannot take them, so an old entry is never read as something else.
	 *
	 * @since NEXT
	 */
	const RETIRED_TYPES = array( 'user', 'plugin' );

	/**
	 * Snapshot types added by modules.
	 *
	 * @var array<string, JournalType>
	 */
	private static $types = array();

	/**
	 * Add a snapshot type (the WooCommerce module adds product).
	 *
	 * @since 0.1.0
	 * @param string      $type    Type name.
	 * @param JournalType $handler How to capture, check and revert it.
	 */
	public static function register_type( string $type, JournalType $handler ): void {
		if ( '' === $type || in_array( $type, self::BUILT_IN_TYPES, true ) || in_array( $type, self::RETIRED_TYPES, true ) ) {
			_doing_it_wrong( __METHOD__, esc_html( 'The journal type "' . $type . '" is built in.' ), '0.1.0' );
			return;
		}
		self::$types[ $type ] = $handler;
	}

	/**
	 * Set (or clear with '') the request id of the call that is about to run.
	 *
	 * @since 0.1.0
	 * @param string $request_id Request id.
	 */
	public static function set_request( string $request_id ): void {
		self::$request_id = $request_id;
	}

	/**
	 * The request id set now, '' for none. Bulk jobs keep it to restore it after a batch.
	 *
	 * @since 0.1.0
	 */
	public static function request(): string {
		return self::$request_id;
	}

	/**
	 * Snapshot of one object as section 17 defines it.
	 *
	 * @since 0.1.0
	 * @param string $type Object type: post, term or comment (settings use capture_option()).
	 * @param int    $id   Object id.
	 * @return array<string, mixed>|null The snapshot, or null when the object does not exist.
	 */
	public static function capture( string $type, int $id ): ?array {
		if ( isset( self::$types[ $type ] ) ) {
			return self::$types[ $type ]->capture( $id );
		}
		if ( 'post' === $type ) {
			return self::capture_post( $id );
		}
		if ( 'term' === $type ) {
			return self::capture_term( $id );
		}
		if ( 'comment' === $type ) {
			return self::capture_comment( $id );
		}
		return null;
	}

	/**
	 * One change for record().
	 *
	 * @since 0.1.0
	 * @param string                    $type   Object type.
	 * @param int                       $id     Object id.
	 * @param array<string, mixed>|null $before Snapshot before; null when the call created it.
	 * @return array<string, mixed>
	 */
	public static function change( string $type, int $id, ?array $before ): array {
		return array(
			'type'   => $type,
			'id'     => $id,
			'before' => $before,
			'after'  => self::capture( $type, $id ),
		);
	}

	/**
	 * Snapshot of one allow-listed setting: `{ value }`.
	 *
	 * @since 0.1.0
	 * @param string $name Option name from OPTIONS.
	 * @return array<string, mixed>|null The snapshot, or null for a setting that is not allow-listed.
	 */
	public static function capture_option( string $name ): ?array {
		if ( ! isset( self::OPTIONS[ $name ] ) ) {
			return null;
		}
		$locations = array();
		foreach ( (array) get_theme_mod( 'nav_menu_locations', array() ) as $location => $menu_id ) {
			$locations[ (string) $location ] = (int) $menu_id;
		}
		ksort( $locations );
		return array( 'value' => $locations );
	}

	/**
	 * One setting change for record().
	 *
	 * @since 0.1.0
	 * @param string                    $name   Option name from OPTIONS.
	 * @param array<string, mixed>|null $before Snapshot before, from capture_option().
	 * @return array<string, mixed>
	 */
	public static function option_change( string $name, ?array $before ): array {
		return array(
			'type'   => 'option',
			'id'     => 0,
			'name'   => $name,
			'before' => $before,
			'after'  => self::capture_option( $name ),
		);
	}

	/**
	 * Store one entry for a tool call. Changes whose snapshot did not change are left out;
	 * when nothing changed, nothing is stored.
	 *
	 * @since 0.1.0
	 * @param string                           $tool    Ability name.
	 * @param string                           $summary The tool's summary.
	 * @param array<int, array<string, mixed>> $changes From change().
	 * @param Context|null                     $context The caller; the current user when null.
	 * @return string The entry id (the undo_id), or '' when nothing was stored.
	 */
	public static function record( string $tool, string $summary, array $changes, ?Context $context ): string {
		global $wpdb;
		$changes = array_values(
			array_filter(
				$changes,
				static function ( $change ) {
					return null !== $change['after'] && self::encode( $change['before'] ) !== self::encode( $change['after'] );
				}
			)
		);
		if ( empty( $changes ) ) {
			return '';
		}
		$json = wp_json_encode( $changes );
		if ( false === $json ) {
			error_log( 'WPSwings AI Connect journal: could not encode the changes of ' . $tool ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return '';
		}

		/**
		 * Filters the largest journal entry stored, in bytes of JSON. A larger change is not
		 * recorded, so the tool returns no undo_id.
		 *
		 * @since 0.1.0
		 * @param int    $max_bytes Default 1 MB.
		 * @param string $tool      Ability name.
		 */
		$max_bytes = (int) apply_filters( 'wps_ai_journal_max_bytes', MB_IN_BYTES, $tool );
		if ( strlen( $json ) > $max_bytes ) {
			error_log( sprintf( 'WPSwings AI Connect journal: the change of %s is %d bytes, over the %d byte limit; it cannot be undone.', $tool, strlen( $json ), $max_bytes ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return '';
		}

		$row = array(
			'entry_id'        => wp_generate_uuid4(),
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			'user_id'         => null !== $context ? $context->user_id() : get_current_user_id(),
			'client_id'       => null !== $context ? substr( $context->client_id(), 0, 255 ) : '',
			'auth_method'     => null !== $context ? substr( $context->auth_method(), 0, 20 ) : '',
			'tool'            => substr( $tool, 0, 100 ),
			'summary'         => Redactor::summary( $summary, null ),
			'object_type'     => (string) $changes[0]['type'],
			'object_id'       => (int) $changes[0]['id'],
			'changes'         => $json,
			'status'          => 'active',
			'request_id'      => substr( self::$request_id, 0, 36 ),
			// The AI never undoes a change that needed approval (section 16).
			'needed_approval' => CallScope::approved() ? 1 : 0,
		);

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( self::table(), $row, array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d' ) );
		$wpdb->suppress_errors( $suppress );
		if ( false === $inserted ) {
			// The write already happened; failing the call now would make the AI retry it.
			error_log( 'WPSwings AI Connect journal: could not store an entry for ' . $tool . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return '';
		}
		return $row['entry_id'];
	}

	/**
	 * One entry by entry id, as stored.
	 *
	 * @since 0.1.0
	 * @param string $entry_id Entry id.
	 * @return array<string, mixed>|null
	 */
	public static function find( string $entry_id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours; the status must be current.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE entry_id = %s", $entry_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Entries by the request id of their tool call, for the Activity screen (section 17). One request
	 * can have several entries (a bulk job writes one per item), so each request id maps to a list,
	 * newest first. Request ids with no entry are left out.
	 *
	 * @since 0.1.0
	 * @param string[] $request_ids Request ids, e.g. the activity rows on screen.
	 * @return array<string, array<int, array{entry_id: string, status: string}>>
	 */
	public static function entries_for_requests( array $request_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $request_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$table = self::table();
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours, one %s per id built just above; statuses must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, request_id, status FROM {$table} WHERE request_id IN ( {$marks} ) ORDER BY id DESC", $ids ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['request_id'] ][] = array(
				'entry_id' => (string) $row['entry_id'],
				'status'   => (string) $row['status'],
			);
		}
		return $out;
	}

	/**
	 * Revert one entry (section 17). Nothing is reverted unless every object still matches
	 * its after snapshot.
	 *
	 * @since 0.1.0
	 * @param string $entry_id Entry id.
	 * @param int    $user_id  User asking for the undo.
	 * @param bool   $own_only Only the user's own entries (the undo tool); else also manage_options (the Activity screen).
	 * @param bool   $record   Write an "undone" activity entry (the Activity screen; the undo tool's call is recorded already).
	 * @return array<string, mixed>|\WP_Error The undo result, or why nothing was reverted.
	 */
	public static function undo( string $entry_id, int $user_id, bool $own_only, bool $record ) {
		global $wpdb;
		$row = self::find( $entry_id );
		if ( null === $row || ( $own_only && (int) $row['user_id'] !== $user_id ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				__( 'Not found: there is no change with this undo_id for you.', 'wpswings-ai-connect' ),
				array(
					'status' => 404,
					'fix'    => __( 'use the undo_id a write tool returned, with the same user.', 'wpswings-ai-connect' ),
				)
			);
		}
		if ( ! $own_only && (int) $row['user_id'] !== $user_id && ! user_can( $user_id, 'manage_options' ) ) {
			return self::forbidden( __( 'Permission denied: you can undo only your own changes.', 'wpswings-ai-connect' ) );
		}
		if ( 'failed' === $row['status'] ) {
			return self::conflict( __( 'Conflict: an earlier undo of this change failed part-way and could not be put back.', 'wpswings-ai-connect' ), __( 'check the items in wp-admin and fix them there.', 'wpswings-ai-connect' ) );
		}
		if ( 'active' !== $row['status'] ) {
			return self::conflict( __( 'Conflict: this change was already undone.', 'wpswings-ai-connect' ), __( 'nothing to do.', 'wpswings-ai-connect' ) );
		}

		$changes = json_decode( (string) $row['changes'], true );
		$changes = is_array( $changes ) ? $changes : array();
		// The call needed an administrator's approval, or the same change would now, so the AI cannot undo it alone.
		if ( $own_only && ( ! empty( $row['needed_approval'] ) || self::needs_approval( (string) $row['tool'] ) ) ) {
			return self::forbidden( __( 'Permission denied: this change needed an administrator\'s approval, so it can be undone only from the Activity screen.', 'wpswings-ai-connect' ) );
		}

		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// One conditional UPDATE claims the entry, so two undos at once revert it only once. The checks run
		// after the claim, so an edit made while they run cannot be overwritten by an earlier check.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'undone', undone_by = %d, undone_at = %s WHERE id = %d AND status = 'active'", $user_id, $now, (int) $row['id'] ) );
		if ( 1 !== (int) $claimed ) {
			return self::conflict( __( 'Conflict: this change was already undone.', 'wpswings-ai-connect' ), __( 'nothing to do.', 'wpswings-ai-connect' ) );
		}

		$check = self::check( $changes, $user_id );
		if ( is_wp_error( $check ) ) {
			self::set_status( (int) $row['id'], 'active' );
			return $check;
		}

		$reverted = array();
		$done     = array();
		foreach ( array_reverse( $changes ) as $change ) {
			$result = self::revert_safely( $change );
			if ( is_wp_error( $result ) ) {
				error_log( sprintf( 'WPSwings AI Connect journal: undo of %s failed at %s: %s: %s', $entry_id, self::label( $change ), $result->get_error_code(), $result->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
				return self::roll_forward( $row, $done );
			}
			$done[]     = $change;
			$reverted[] = self::label( $change );
		}

		if ( $record ) {
			$user = get_userdata( $user_id );
			self::record_activity(
				$row,
				/* translators: 1: user display name, 2: what the change was. */
				sprintf( __( 'Undone by %1$s: %2$s', 'wpswings-ai-connect' ), $user ? $user->display_name : '#' . $user_id, $row['summary'] )
			);
		}

		return array(
			'undo_id'  => (string) $row['entry_id'],
			'tool'     => (string) $row['tool'],
			'reverted' => array_reverse( $reverted ),
			/* translators: %s: what the change was. */
			'summary'  => sprintf( __( 'Undid: %s', 'wpswings-ai-connect' ), $row['summary'] ),
		);
	}

	/**
	 * After a revert failed part-way, put the after snapshot back on the objects already reverted, so the
	 * entry matches the site again and can be retried. When that also fails, the entry is marked failed.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed>             $row  Entry row.
	 * @param array<int, array<string, mixed>> $done Changes already reverted, in the order they were.
	 */
	private static function roll_forward( array $row, array $done ): \WP_Error {
		$restored = true;
		foreach ( array_reverse( $done ) as $change ) {
			$again = self::revert_safely(
				array_merge(
					$change,
					array(
						'before' => $change['after'],
						'after'  => null === $change['before'] ? $change['after'] : $change['before'],
					)
				)
			);
			if ( is_wp_error( $again ) ) {
				$restored = false;
				error_log( sprintf( 'WPSwings AI Connect journal: could not put back %s after a failed undo of %s: %s: %s', self::label( $change ), (string) $row['entry_id'], $again->get_error_code(), $again->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			}
		}
		self::set_status( (int) $row['id'], $restored ? 'active' : 'failed' );
		return new \WP_Error(
			'wps_ai_internal',
			$restored
				? __( 'The undo failed part-way; the items already reverted were put back, so nothing changed.', 'wpswings-ai-connect' )
				: __( 'The undo failed part-way, and some items could not be put back.', 'wpswings-ai-connect' ),
			array( 'fix' => $restored ? __( 'try again; if it keeps failing, an administrator can see the details in the PHP error log.', 'wpswings-ai-connect' ) : __( 'check the items in wp-admin; an administrator can see the details in the PHP error log.', 'wpswings-ai-connect' ) )
		);
	}

	/**
	 * Revert one change, with a throw (a plugin's journal type, section 28) turned into an error, so
	 * the objects already reverted are put back as for any failed revert.
	 *
	 * @since NEXT
	 * @param array<string, mixed> $change Change.
	 * @return true|\WP_Error
	 */
	private static function revert_safely( array $change ) {
		try {
			return self::revert( $change );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'revert_threw', get_class( $e ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Set an entry's status: active (releases a claim), or failed.
	 *
	 * @since 0.1.0
	 * @param int    $id     Row id.
	 * @param string $status New status.
	 */
	private static function set_status( int $id, string $status ): void {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is ours.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, undone_by = 0, undone_at = NULL WHERE id = %d", $status, $id ) );
	}

	/**
	 * Delete every entry of a user (privacy eraser, wps_ai_erase_user, section 14).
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
	 * Delete entries created more than $days days ago.
	 *
	 * @since 0.1.0
	 * @param int $days    Age in days.
	 * @param int $batch   Rows per DELETE.
	 * @param int $batches Most DELETEs per run.
	 * @return int Rows deleted.
	 */
	public static function delete_older_than( int $days, int $batch = 5000, int $batches = 10 ): int {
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
	 * Daily cleanup: delete entries older than retention_days.
	 *
	 * @since 0.1.0
	 */
	public static function cleanup(): void {
		self::delete_older_than( (int) Settings::get( 'retention_days' ) );
	}

	/**
	 * Full table name.
	 *
	 * @since 0.1.0
	 */
	public static function table(): string {
		return ( new JournalTable() )->table();
	}

	/**
	 * Permission and changed-since checks for every change, before anything is reverted.
	 *
	 * @since 0.1.0
	 * @param array<int, array<string, mixed>> $changes Changes.
	 * @param int                              $user_id User asking.
	 * @return true|\WP_Error
	 */
	private static function check( array $changes, int $user_id ) {
		$in_entry = array();
		foreach ( $changes as $change ) {
			if ( 'post' === $change['type'] ) {
				$in_entry[] = (int) $change['id'];
			}
		}

		foreach ( $changes as $change ) {
			$label = self::label( $change );
			// A plugin's journal type (section 28) runs its own code here; a throw refuses the undo instead
			// of ending the request with an error. Nothing has been reverted yet.
			try {
				$refused = self::check_one( $change, $user_id, $in_entry, $label );
			} catch ( \Throwable $e ) {
				error_log( sprintf( 'WPSwings AI Connect journal: checking %s for undo threw %s: %s', $label, get_class( $e ), $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
				return self::conflict(
					/* translators: %s: object, e.g. "points.log 12". */
					sprintf( __( 'Conflict: %s could not be checked, so the change cannot be undone.', 'wpswings-ai-connect' ), $label ),
					__( 'try again; if it keeps failing, an administrator can see the details in the PHP error log.', 'wpswings-ai-connect' )
				);
			}
			if ( true !== $refused ) {
				return $refused;
			}
		}
		return true;
	}

	/**
	 * The checks of check() for one change.
	 *
	 * @since NEXT
	 * @param array<string, mixed> $change   Change.
	 * @param int                  $user_id  User asking.
	 * @param int[]                $in_entry Post ids this entry also reverts.
	 * @param string               $label    The change's object, for messages.
	 * @return true|\WP_Error
	 */
	private static function check_one( array $change, int $user_id, array $in_entry, string $label ) {
		$type    = (string) $change['type'];
		$id      = (int) $change['id'];
		$created = null === $change['before'];

		// Entries of tools this plugin no longer has: users, plugins, themes and site settings.
		if ( in_array( $type, self::RETIRED_TYPES, true ) || ( 'option' === $type && ! isset( self::OPTIONS[ self::name_of( $change ) ] ) ) ) {
			return self::conflict(
				/* translators: 1: object, e.g. "user 12", 2: plugin name. */
				sprintf( __( 'Conflict: %1$s cannot be undone here, because %2$s no longer manages users, plugins, themes or site settings.', 'wpswings-ai-connect' ), $label, 'WPSwings AI Connect' ),
				__( 'change it in wp-admin instead.', 'wpswings-ai-connect' )
			);
		}

		// A type that nothing handles belongs to a plugin that is not active (section 28). Its object id
		// must never be read as a post id.
		if ( ! in_array( $type, self::BUILT_IN_TYPES, true ) && ! isset( self::$types[ $type ] ) ) {
			return self::conflict(
				/* translators: %s: object, e.g. "points.log 12". */
				sprintf( __( 'Conflict: %s was changed by a plugin that is not active, so the change cannot be undone.', 'wpswings-ai-connect' ), $label ),
				__( 'activate that plugin again, then undo the change.', 'wpswings-ai-connect' )
			);
		}

		$current = self::current( $change );
		if ( null === $current ) {
			return self::conflict(
				/* translators: %s: object, e.g. "post 12". */
				sprintf( __( 'Conflict: %s no longer exists.', 'wpswings-ai-connect' ), $label ),
				__( 'nothing can be undone for it.', 'wpswings-ai-connect' )
			);
		}

		if ( ! self::user_may_change( $user_id, $change ) ) {
			/* translators: %s: object, e.g. "post 12". */
			return self::forbidden( sprintf( __( 'Permission denied: you cannot undo the change to %s.', 'wpswings-ai-connect' ), $label ) );
		}
		// Restoring a post from the trash needs delete_post, as in wp-admin.
		if ( 'post' === $type && ! $created && 'trash' === ( $current['post_status'] ?? '' ) && 'trash' !== ( $change['before']['post_status'] ?? '' ) && ! user_can( $user_id, 'delete_post', $id ) ) {
			/* translators: %s: object, e.g. "post 12". */
			return self::forbidden( sprintf( __( 'Permission denied: you cannot restore %s from the trash.', 'wpswings-ai-connect' ), $label ) );
		}
		// Putting an item back to published, scheduled or private needs the type's publish capability, as in wp-admin.
		if ( 'post' === $type && ! $created && ! self::may_publish_again( $user_id, (array) $change['before'], $current ) ) {
			/* translators: %s: object, e.g. "post 12". */
			return self::forbidden( sprintf( __( 'Permission denied: undoing would publish %s again, and you cannot publish it.', 'wpswings-ai-connect' ), $label ) );
		}

		$differs = self::differences( (array) $change['after'], $current );
		if ( ! empty( $differs ) ) {
			return self::conflict(
				/* translators: 1: object, e.g. "post 12", 2: comma-separated field names. */
				sprintf( __( 'Conflict: %1$s changed since (%2$s), so the change cannot be undone safely.', 'wpswings-ai-connect' ), $label, implode( ', ', $differs ) ),
				__( 'edit it directly, or undo the later change first.', 'wpswings-ai-connect' )
			);
		}

		if ( $created ) {
			$refused = self::check_created( $type, $id, $current, $in_entry );
			if ( is_wp_error( $refused ) ) {
				return $refused;
			}
		}
		return true;
	}

	/**
	 * Extra rules for undoing a create: posts go to the trash (which must be on); terms and
	 * attachments are deleted only when nothing uses them.
	 *
	 * @since 0.1.0
	 * @param string               $type     Object type.
	 * @param int                  $id       Object id.
	 * @param array<string, mixed> $current  Current snapshot.
	 * @param int[]                $in_entry Post ids this entry also reverts.
	 * @return true|\WP_Error
	 */
	private static function check_created( string $type, int $id, array $current, array $in_entry ) {
		if ( isset( self::$types[ $type ] ) ) {
			return self::$types[ $type ]->check_created( $id, $current );
		}
		if ( 'comment' === $type ) {
			if ( ! self::trash_enabled() ) {
				return self::conflict(
					/* translators: %d: comment id. */
					sprintf( __( 'Conflict: the trash is turned off on this site, so undoing comment %d would delete it permanently.', 'wpswings-ai-connect' ), $id ),
					__( 'delete it in wp-admin if the user is sure.', 'wpswings-ai-connect' )
				);
			}
			return true;
		}
		if ( 'term' === $type ) {
			$objects = get_objects_in_term( $id, (string) $current['taxonomy'] );
			if ( ! is_array( $objects ) || ! empty( $objects ) ) {
				return self::conflict(
					/* translators: %d: term id. */
					sprintf( __( 'Conflict: term %d is in use now, so it cannot be removed.', 'wpswings-ai-connect' ), $id ),
					__( 'remove it from its posts first, or delete it in wp-admin.', 'wpswings-ai-connect' )
				);
			}
			return true;
		}

		if ( 'nav_menu_item' === $current['post_type'] ) {
			// Deleting an item that has child items (other than ones this entry also removes) would orphan them.
			$children = get_posts(
				array(
					'post_type'      => 'nav_menu_item',
					'post_status'    => 'any',
					'meta_key'       => '_menu_item_menu_item_parent', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup at undo time.
					'meta_value'     => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup at undo time.
					'fields'         => 'ids',
					'posts_per_page' => 10,
					'post__not_in'   => $in_entry,
				)
			);
			if ( ! empty( $children ) ) {
				return self::conflict(
					/* translators: 1: menu item id, 2: comma-separated item ids. */
					sprintf( __( 'Conflict: menu item %1$d now has child items (%2$s), so removing it would leave them without a parent.', 'wpswings-ai-connect' ), $id, implode( ', ', array_map( 'intval', $children ) ) ),
					__( 'move or remove the child items first, or edit the menu in wp-admin.', 'wpswings-ai-connect' )
				);
			}
			return true;
		}
		if ( 'attachment' === $current['post_type'] ) {
			$users = get_posts(
				array(
					'post_type'      => 'any',
					'post_status'    => 'any',
					'meta_key'       => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup at undo time.
					'meta_value'     => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one indexed lookup at undo time.
					'fields'         => 'ids',
					'posts_per_page' => 10,
					'post__not_in'   => $in_entry,
				)
			);
			if ( ! empty( $users ) ) {
				return self::conflict(
					/* translators: 1: attachment id, 2: comma-separated post ids. */
					sprintf( __( 'Conflict: media item %1$d is now the featured image of %2$s, so it cannot be removed.', 'wpswings-ai-connect' ), $id, implode( ', ', array_map( 'intval', $users ) ) ),
					__( 'choose another featured image there first, or delete it in wp-admin.', 'wpswings-ai-connect' )
				);
			}
			return true;
		}

		if ( ! self::trash_enabled() ) {
			return self::conflict(
				/* translators: %d: post id. */
				sprintf( __( 'Conflict: the trash is turned off on this site, so undoing the creation of post %d would delete it permanently.', 'wpswings-ai-connect' ), $id ),
				__( 'delete it in wp-admin if the user is sure.', 'wpswings-ai-connect' )
			);
		}
		return true;
	}

	/**
	 * Whether the user may revert the change to one object now.
	 *
	 * @since 0.1.0
	 * @param int                  $user_id User.
	 * @param string               $type    Object type.
	 * @param int                  $id      Object id.
	 * @param bool                 $created Whether the change created the object.
	 * @param array<string, mixed> $before Snapshot before, for types that check what is put back.
	 */
	private static function user_may( int $user_id, string $type, int $id, bool $created, array $before = array() ): bool {
		if ( isset( self::$types[ $type ] ) ) {
			return self::$types[ $type ]->user_may( $user_id, $id, $created, $before );
		}
		if ( 'term' === $type ) {
			return user_can( $user_id, $created ? 'delete_term' : 'edit_term', $id );
		}
		if ( 'comment' === $type ) {
			return user_can( $user_id, 'edit_comment', $id );
		}
		// Only posts are left; an unknown type is never read as a post id.
		return 'post' === $type && user_can( $user_id, $created ? 'delete_post' : 'edit_post', $id );
	}

	/**
	 * Whether the user may revert one change now.
	 *
	 * @since 0.1.0
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $change  Change.
	 */
	private static function user_may_change( int $user_id, array $change ): bool {
		if ( 'option' === $change['type'] ) {
			return self::user_may_option( $user_id, self::name_of( $change ) );
		}
		return self::user_may( $user_id, (string) $change['type'], (int) $change['id'], null === $change['before'], is_array( $change['before'] ) ? $change['before'] : array() );
	}

	/**
	 * The object's snapshot now.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $change Change.
	 * @return array<string, mixed>|null
	 */
	private static function current( array $change ): ?array {
		if ( 'option' === $change['type'] ) {
			return self::capture_option( self::name_of( $change ) );
		}
		return self::capture( (string) $change['type'], (int) $change['id'] );
	}

	/**
	 * Whether the user may revert a setting now.
	 *
	 * @since 0.1.0
	 * @param int    $user_id User.
	 * @param string $name    Option name.
	 */
	private static function user_may_option( int $user_id, string $name ): bool {
		return isset( self::OPTIONS[ $name ] ) && user_can( $user_id, self::OPTIONS[ $name ] );
	}

	/**
	 * Whether the user may put a post back to the published, scheduled or private state it had.
	 * True when undo leaves the visibility as it is now.
	 *
	 * @since 0.1.0
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $before  The post as it was before the change.
	 * @param array<string, mixed> $current The post now.
	 */
	private static function may_publish_again( int $user_id, array $before, array $current ): bool {
		$status = (string) ( $before['post_status'] ?? '' );
		if ( ! in_array( $status, array( 'publish', 'future', 'private' ), true ) || ( $current['post_status'] ?? '' ) === $status ) {
			return true;
		}
		$type = get_post_type_object( (string) ( $current['post_type'] ?? '' ) );
		return null !== $type && user_can( $user_id, $type->cap->publish_posts );
	}

	/**
	 * Revert one change.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $change Change.
	 * @return true|\WP_Error
	 */
	private static function revert( array $change ) {
		$id     = (int) $change['id'];
		$before = $change['before'];

		if ( isset( self::$types[ $change['type'] ] ) ) {
			return self::$types[ $change['type'] ]->revert( $id, $before );
		}
		if ( 'comment' === $change['type'] ) {
			return self::revert_comment( $id, $before );
		}
		if ( 'option' === $change['type'] ) {
			return self::revert_option( self::name_of( $change ), $before );
		}
		if ( 'term' === $change['type'] ) {
			$taxonomy = (string) $change['after']['taxonomy'];
			if ( '' === $taxonomy ) {
				return new \WP_Error( 'term_without_taxonomy', (string) $id );
			}
			if ( null === $before ) {
				$deleted = wp_delete_term( $id, $taxonomy );
				return true === $deleted ? true : new \WP_Error( 'term_delete_failed', is_wp_error( $deleted ) ? $deleted->get_error_message() : 'wp_delete_term() returned ' . wp_json_encode( $deleted ) );
			}
			$updated = wp_update_term(
				$id,
				$taxonomy,
				wp_slash(
					array(
						'name'        => (string) $before['name'],
						'slug'        => (string) $before['slug'],
						'description' => (string) $before['description'],
						'parent'      => max( 0, (int) $before['parent'] ),
					)
				)
			);
			return is_wp_error( $updated ) ? $updated : true;
		}
		if ( 'post' !== $change['type'] ) {
			return self::conflict(
				/* translators: %s: object type. */
				sprintf( __( 'Conflict: nothing handles changes of type %s, so it cannot be undone.', 'wpswings-ai-connect' ), (string) $change['type'] ),
				__( 'activate the plugin that made the change, then undo it.', 'wpswings-ai-connect' )
			);
		}

		if ( null === $before ) {
			if ( 'attachment' === $change['after']['post_type'] ) {
				return wp_delete_attachment( $id, true ) ? true : new \WP_Error( 'attachment_delete_failed', (string) $id );
			}
			// Menu items have no trash screen.
			if ( 'nav_menu_item' === $change['after']['post_type'] ) {
				return wp_delete_post( $id, true ) ? true : new \WP_Error( 'menu_item_delete_failed', (string) $id );
			}
			return wp_trash_post( $id ) ? true : new \WP_Error( 'trash_failed', (string) $id );
		}

		$current = get_post( $id );
		if ( $current instanceof \WP_Post && 'trash' === $current->post_status && 'trash' !== $before['post_status'] ) {
			wp_untrash_post( $id );
		}

		$postarr = array(
			'ID'        => $id,
			'edit_date' => true,
		);
		foreach ( self::POST_FIELDS as $field ) {
			$postarr[ $field ] = $before[ $field ];
		}
		if ( isset( $before['menu_order'] ) ) {
			$postarr['menu_order'] = (int) $before['menu_order'];
		}
		$updated = wp_update_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		foreach ( (array) $before['terms'] as $taxonomy => $term_ids ) {
			$set = wp_set_object_terms( $id, array_map( 'intval', (array) $term_ids ), (string) $taxonomy );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}
		foreach ( (array) $before['meta'] as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $id, (string) $key );
			} else {
				update_post_meta( $id, (string) $key, wp_slash( (string) $value ) );
			}
		}
		return true;
	}

	/**
	 * Snapshot of a post (any type, attachments included).
	 *
	 * @since 0.1.0
	 * @param int $id Post id.
	 * @return array<string, mixed>|null
	 */
	private static function capture_post( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$snapshot = array( 'post_type' => $post->post_type );
		foreach ( self::POST_FIELDS as $field ) {
			$snapshot[ $field ] = 'post_parent' === $field ? (int) $post->post_parent : (string) $post->$field;
		}

		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $ids ) ) {
				continue;
			}
			$ids = array_map( 'intval', $ids );
			sort( $ids );
			$terms[ $taxonomy ] = $ids;
		}
		ksort( $terms );
		$snapshot['terms'] = $terms;

		$meta_keys = self::POST_META;
		if ( 'nav_menu_item' === $post->post_type ) {
			$snapshot['menu_order'] = (int) $post->menu_order;
			$meta_keys              = array_merge( $meta_keys, self::MENU_ITEM_META );
		}
		$meta = array();
		foreach ( $meta_keys as $key ) {
			$meta[ $key ] = (string) get_post_meta( $id, $key, true );
		}
		$snapshot['meta'] = $meta;
		return $snapshot;
	}

	/**
	 * Snapshot of a term.
	 *
	 * @since 0.1.0
	 * @param int $id Term id.
	 * @return array<string, mixed>|null
	 */
	private static function capture_term( int $id ): ?array {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		return array(
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => (int) $term->parent,
		);
	}

	/**
	 * Snapshot of a comment: place and status only. The author and text are personal data that the
	 * comment tools never change, so they are not kept.
	 *
	 * @since 0.1.0
	 * @param int $id Comment id.
	 * @return array<string, mixed>|null
	 */
	private static function capture_comment( int $id ): ?array {
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}
		return array(
			'comment_post_ID'  => (int) $comment->comment_post_ID,
			'comment_parent'   => (int) $comment->comment_parent,
			'comment_approved' => (string) $comment->comment_approved,
			'user_id'          => (int) $comment->user_id,
		);
	}

	/**
	 * Revert a comment: a created one (a reply) goes to the trash; otherwise its status comes back
	 * through core's functions, which keep the trash and spam bookkeeping right.
	 *
	 * @since 0.1.0
	 * @param int                       $id     Comment id.
	 * @param array<string, mixed>|null $before Snapshot before; null when the call created it.
	 * @return true|\WP_Error
	 */
	private static function revert_comment( int $id, ?array $before ) {
		if ( null === $before ) {
			return wp_trash_comment( $id ) ? true : new \WP_Error( 'comment_trash_failed', (string) $id );
		}
		$target  = (string) $before['comment_approved'];
		$current = (string) wp_get_comment_status( $id );
		if ( 'trash' === $current && 'trash' !== $target ) {
			wp_untrash_comment( $id );
		} elseif ( 'spam' === $current && 'spam' !== $target ) {
			wp_unspam_comment( $id );
		}

		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return new \WP_Error( 'comment_missing', (string) $id );
		}
		if ( (string) $comment->comment_approved === $target ) {
			return true;
		}
		if ( 'trash' === $target ) {
			$done = wp_trash_comment( $id );
		} elseif ( 'spam' === $target ) {
			$done = wp_spam_comment( $id );
		} else {
			$done = wp_set_comment_status( $id, '1' === $target ? 'approve' : 'hold', true );
		}
		return true === $done ? true : new \WP_Error( 'comment_status_failed', is_wp_error( $done ) ? $done->get_error_message() : (string) $id );
	}

	/**
	 * Whether an entry's change would need an administrator's approval again, because its tool
	 * always needs approval.
	 *
	 * @since 0.1.0
	 * @param string $tool Ability name.
	 */
	private static function needs_approval( string $tool ): bool {
		// Built from the module's list, so lazy registration cannot hide it; an unknown tool is refused.
		$ability = AbstractAbility::instance( $tool );
		if ( null === $ability ) {
			return self::integration_needs_approval( $tool );
		}
		return $ability->requires_approval();
	}

	/**
	 * Whether a WPSwings plugin integration's tool needs approval, from its meta (section 28): yes when
	 * wps_ai_requires_approval is true, or absent for a tool that changes something; no when it is false.
	 * Any other tool, and one that is not registered now, counts as needing approval.
	 *
	 * @since NEXT
	 * @param string $tool Ability name.
	 */
	private static function integration_needs_approval( string $tool ): bool {
		$ability = 0 === strpos( $tool, 'wpswings-' ) && function_exists( 'wp_has_ability' ) && wp_has_ability( $tool ) ? wp_get_ability( $tool ) : null;
		if ( ! $ability instanceof \WP_Ability ) {
			return true;
		}
		$meta = $ability->get_meta();
		if ( array_key_exists( AbstractAbility::META_REQUIRES_APPROVAL, $meta ) ) {
			return false !== $meta[ AbstractAbility::META_REQUIRES_APPROVAL ];
		}
		return empty( $meta['annotations']['readonly'] );
	}

	/**
	 * Put a setting back: the active theme's menu locations.
	 *
	 * @since 0.1.0
	 * @param string                    $name   Option name.
	 * @param array<string, mixed>|null $before Snapshot before.
	 * @return true|\WP_Error
	 */
	private static function revert_option( string $name, ?array $before ) {
		if ( ! isset( self::OPTIONS[ $name ] ) || null === $before || ! array_key_exists( 'value', $before ) ) {
			return new \WP_Error( 'option_not_restorable', $name );
		}
		set_theme_mod( 'nav_menu_locations', array_map( 'intval', (array) $before['value'] ) );
		return true;
	}

	/**
	 * Option name of a setting change.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $change Change.
	 */
	private static function name_of( array $change ): string {
		return isset( $change['name'] ) ? (string) $change['name'] : '';
	}

	/**
	 * How a change names its object: "post 12", "option nav_menu_locations".
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $change Change.
	 */
	private static function label( array $change ): string {
		if ( 'option' === $change['type'] || 'plugin' === $change['type'] ) {
			return (string) $change['type'] . ' ' . self::name_of( $change );
		}
		return (string) $change['type'] . ' ' . (int) $change['id'];
	}

	/**
	 * Names of the fields that differ between two snapshots ("terms.category", "meta._thumbnail_id").
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $expected Snapshot expected.
	 * @param array<string, mixed> $actual   Snapshot found.
	 * @return string[]
	 */
	private static function differences( array $expected, array $actual ): array {
		$fields = array();
		foreach ( array_unique( array_merge( array_keys( $expected ), array_keys( $actual ) ) ) as $key ) {
			$a = isset( $expected[ $key ] ) ? $expected[ $key ] : null;
			$b = isset( $actual[ $key ] ) ? $actual[ $key ] : null;
			if ( is_array( $a ) && is_array( $b ) && in_array( $key, array( 'terms', 'meta' ), true ) ) {
				foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $sub ) {
					if ( self::encode( isset( $a[ $sub ] ) ? $a[ $sub ] : null ) !== self::encode( isset( $b[ $sub ] ) ? $b[ $sub ] : null ) ) {
						$fields[] = $key . '.' . $sub;
					}
				}
			} elseif ( self::encode( $a ) !== self::encode( $b ) ) {
				$fields[] = (string) $key;
			}
		}
		return $fields;
	}

	/**
	 * JSON form of a value, for comparing snapshots.
	 *
	 * @since 0.1.0
	 * @param mixed $value Value.
	 */
	private static function encode( $value ): string {
		return (string) wp_json_encode( $value );
	}

	/**
	 * Record an undo from the Activity screen.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row     Entry row.
	 * @param string               $summary Summary.
	 */
	private static function record_activity( array $row, string $summary ): void {
		try {
			Services::activity_log()->record(
				array(
					'user_id'     => (int) $row['user_id'],
					'client_id'   => (string) $row['client_id'],
					'auth_method' => (string) $row['auth_method'],
					'tool'        => (string) $row['tool'],
					'summary'     => Redactor::summary( $summary, null ),
					'status'      => 'undone',
					'duration_ms' => 0,
					// Linked to the change it undoes, so the Activity screen can show them together.
					'request_id'  => '' !== (string) $row['request_id'] ? (string) $row['request_id'] : wp_generate_uuid4(),
				)
			);
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'WPSwings AI Connect activity log write failed for undo of %s: %s: %s', (string) $row['entry_id'], get_class( $e ), $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		}
	}

	/**
	 * Whether WordPress keeps trashed posts (EMPTY_TRASH_DAYS is not 0).
	 *
	 * @since 0.1.0
	 */
	private static function trash_enabled(): bool {
		return ! defined( 'EMPTY_TRASH_DAYS' ) || 0 !== (int) EMPTY_TRASH_DAYS;
	}

	/**
	 * A wps_ai_conflict error.
	 *
	 * @since 0.1.0
	 * @param string $message What is wrong.
	 * @param string $fix     How to fix it.
	 */
	private static function conflict( string $message, string $fix ): \WP_Error {
		return new \WP_Error(
			'wps_ai_conflict',
			$message,
			array(
				'status' => 409,
				'fix'    => $fix,
			)
		);
	}

	/**
	 * A wps_ai_forbidden error.
	 *
	 * @since 0.1.0
	 * @param string $message What is wrong.
	 */
	private static function forbidden( string $message ): \WP_Error {
		return new \WP_Error(
			'wps_ai_forbidden',
			$message,
			array(
				'status' => 403,
				'fix'    => __( 'ask an administrator to undo it from the Activity screen.', 'wpswings-ai-connect' ),
			)
		);
	}
}
