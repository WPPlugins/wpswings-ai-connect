<?php
/**
 * Activity screen endpoint (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Auth\OAuthAuthenticator;
use WPSwings\AIConnect\Core\Services;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * GET wps-ai/v1/admin/activity: the activity log with filters and paging, plus filter menu data.
 *
 * @since 0.1.0
 */
final class ActivityController extends AbstractController {

	/**
	 * Seconds one undo request may spend before it stops starting new entries, below PHP's
	 * usual 30-second limit (a bulk job can have 1,000 entries). Set lower only in tests.
	 *
	 * @since 0.1.0
	 * @internal
	 * @var float
	 */
	public static $undo_seconds = 20.0;

	/**
	 * Statuses an entry can have (section 6).
	 *
	 * @since 0.1.0
	 */
	const STATUSES = array( 'ok', 'error', 'denied', 'rate_limited', 'pending', 'undone' );

	/**
	 * Most AI apps in the filter menu, the most recently used ones.
	 *
	 * @since 0.1.0
	 */
	const MAX_APPS = 200;

	/**
	 * A day (YYYY-MM-DD, in the site's time zone) or an ISO 8601 date-time with an offset.
	 *
	 * @since 0.1.0
	 */
	const DATE_PATTERN = '^\\d{4}-\\d{2}-\\d{2}(T\\d{2}:\\d{2}(:\\d{2})?(Z|[+-]\\d{2}:\\d{2}))?$';

	/**
	 * Register GET admin/activity.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'activity',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'get' ),
				'args'     => array(
					'user_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'client_id' => array(
						'type'      => 'string',
						'maxLength' => 255,
					),
					'tool'      => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'status'    => array(
						'type' => 'string',
						'enum' => self::STATUSES,
					),
					'since'     => array(
						'type'    => 'string',
						'pattern' => self::DATE_PATTERN,
					),
					'until'     => array(
						'type'    => 'string',
						'pattern' => self::DATE_PATTERN,
					),
					'search'    => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);
		$this->route(
			'activity/(?P<request_id>[0-9a-f-]{36})/undo',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'undo' ),
			)
		);
	}

	/**
	 * One page of entries.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		$args = array();
		foreach ( array( 'user_id', 'client_id', 'tool', 'status', 'search' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value && '' !== $value ) {
				$args[ $key ] = 'user_id' === $key ? (int) $value : sanitize_text_field( (string) $value );
			}
		}
		foreach ( array( 'since', 'until' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$time = self::to_utc( $value, 'until' === $key );
				if ( null !== $time ) {
					$args[ $key ] = $time;
				}
			}
		}
		$page     = (int) $request->get_param( 'page' );
		$per_page = (int) $request->get_param( 'per_page' );

		$log   = Services::activity_log();
		$total = $log->count( $args );
		$rows  = $log->query(
			array_merge(
				$args,
				array(
					'page'     => $page,
					'per_page' => $per_page,
				)
			)
		);

		$labels  = self::tool_labels();
		$clients = array();
		$entries = self::journal_entries( array_column( $rows, 'request_id' ) );
		$items   = array();
		foreach ( $rows as $row ) {
			$item   = self::item( $row, $labels, $clients );
			$list   = $entries[ $item['request_id'] ] ?? array();
			$active = self::active_ids( $list );
			// A bulk job has one entry per item (section 17): undo_id is the newest, undo_count the active ones.
			$item['undo_id']    = $list ? $list[0]['entry_id'] : null;
			$item['undo_count'] = count( $active );
			$item['can_undo']   = $active && 'ok' === $item['status'];
			$items[]            = $item;
		}

		return $this->success(
			array(
				'items'       => $items,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => $total,
				'total_pages' => (int) ceil( $total / max( 1, $per_page ) ),
				'filters'     => self::filters( $labels, isset( $args['client_id'] ) ? (string) $args['client_id'] : '' ),
			)
		);
	}

	/**
	 * A filter date as UTC `Y-m-d H:i:s`. A plain day is the whole day in the site's time zone:
	 * its start for `since`, its end for `until`.
	 *
	 * @since 0.1.0
	 * @param string $value  Day or ISO 8601 date-time.
	 * @param bool   $is_end Whether this is the end of a range.
	 */
	private static function to_utc( string $value, bool $is_end ): ?string {
		try {
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				$date = new \DateTimeImmutable( $value . ( $is_end ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() );
			} else {
				$date = new \DateTimeImmutable( $value );
			}
		} catch ( \Exception $e ) {
			return null;
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Undo the change an activity row made (section 17): Journal::undo() as the current user for
	 * every active journal entry of its request, newest first (a bulk job has one per item), each
	 * recording an "undone" activity entry.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error `{ undone, failed, remaining }`: entry ids undone, `{ entry_id, code, message }` per entry refused, and how many active entries were left for the next request.
	 */
	public function undo( \WP_REST_Request $request ) {
		$request_id = (string) $request['request_id'];
		$list       = self::journal_entries( array( $request_id ) )[ $request_id ] ?? array();
		if ( ! $list || ! class_exists( Journal::class ) ) {
			return $this->error( 'wps_ai_not_found', __( 'There is no change to undo for this entry.', 'wpswings-ai-connect' ), 404 );
		}
		$active = self::active_ids( $list );
		if ( ! $active ) {
			return $this->error( 'wps_ai_not_found', __( 'There is no change left to undo for this entry.', 'wpswings-ai-connect' ), 404 );
		}

		$undone    = array();
		$failed    = array();
		$first     = null;
		$started   = microtime( true );
		$remaining = count( $active );
		foreach ( $active as $entry_id ) {
			// Always undo at least one entry; then stop before the time budget runs out.
			if ( $remaining < count( $active ) && microtime( true ) - $started >= self::$undo_seconds ) {
				break;
			}
			--$remaining;
			$result = Journal::undo( $entry_id, get_current_user_id(), false, true );
			if ( is_wp_error( $result ) ) {
				$first    = $first ?? $result;
				$failed[] = array(
					'entry_id' => $entry_id,
					'code'     => (string) $result->get_error_code(),
					'message'  => self::error_text( $result ),
				);
				continue;
			}
			$undone[] = $entry_id;
		}

		if ( ! $undone && null !== $first && 0 === $remaining ) {
			$code   = (string) $first->get_error_code();
			$status = array(
				'wps_ai_not_found' => 404,
				'wps_ai_conflict'  => 409,
				'wps_ai_forbidden' => 403,
			);
			return $this->error( $code, self::error_text( $first ), $status[ $code ] ?? 500 );
		}
		return $this->success(
			array(
				'undone'    => $undone,
				'failed'    => $failed,
				'remaining' => $remaining,
			)
		);
	}

	/**
	 * An undo error's message with its fix.
	 *
	 * @since 0.1.0
	 * @param \WP_Error $error Error from Journal::undo().
	 */
	private static function error_text( \WP_Error $error ): string {
		$data = $error->get_error_data();
		$fix  = is_array( $data ) && isset( $data['fix'] ) ? ' ' . ucfirst( (string) $data['fix'] ) : '';
		return $error->get_error_message() . $fix;
	}

	/**
	 * Ids of the active entries in a list, in its order.
	 *
	 * @since 0.1.0
	 * @param array<int, array{entry_id: string, status: string}> $entries Entries.
	 * @return string[]
	 */
	private static function active_ids( array $entries ): array {
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( 'active' === $entry['status'] ) {
				$ids[] = $entry['entry_id'];
			}
		}
		return $ids;
	}

	/**
	 * Journal entries by request id, newest first (section 17), or none without the journal.
	 *
	 * @since 0.1.0
	 * @param array<int, mixed> $request_ids Request ids.
	 * @return array<string, array<int, array{entry_id: string, status: string}>>
	 */
	private static function journal_entries( array $request_ids ): array {
		if ( ! class_exists( Journal::class ) ) {
			return array();
		}
		return Journal::entries_for_requests( array_map( 'strval', $request_ids ) );
	}

	/**
	 * Shape one stored entry for the screen.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed>  $row     Stored entry.
	 * @param array<string, string> $labels  Tool labels by ability name.
	 * @param array<string, string> $clients Client names already looked up, by id.
	 * @return array<string, mixed>
	 */
	private static function item( array $row, array $labels, array &$clients ): array {
		$user_id = (int) $row['user_id'];
		$user    = get_userdata( $user_id );
		$tool    = (string) $row['tool'];
		$created = strtotime( (string) $row['created_at'] . ' UTC' );
		return array(
			'id'          => (int) $row['id'],
			'created_at'  => false === $created ? '' : gmdate( 'c', $created ),
			'user'        => array(
				'id'           => $user_id,
				'display_name' => $user ? $user->display_name : __( 'Deleted user', 'wpswings-ai-connect' ),
			),
			'client'      => array(
				'id'   => (string) $row['client_id'],
				'name' => self::client_name( (string) $row['client_id'], (string) $row['auth_method'], $clients ),
			),
			'auth_method' => (string) $row['auth_method'],
			'tool'        => $tool,
			'tool_label'  => isset( $labels[ $tool ] ) ? $labels[ $tool ] : $tool,
			'summary'     => (string) $row['summary'],
			'status'      => (string) $row['status'],
			'duration_ms' => (int) $row['duration_ms'],
			'request_id'  => (string) $row['request_id'],
		);
	}

	/**
	 * Display name of the connection that made a call.
	 *
	 * @since 0.1.0
	 * @param string                $client_id   OAuth client id, or ''.
	 * @param string                $auth_method Auth method.
	 * @param array<string, string> $cache       Names already looked up.
	 */
	private static function client_name( string $client_id, string $auth_method, array &$cache ): string {
		if ( Context::METHOD_APP_PASSWORD === $auth_method ) {
			return __( 'Application Password', 'wpswings-ai-connect' );
		}
		if ( Context::METHOD_COOKIE === $auth_method || '' === $client_id ) {
			return __( 'Browser', 'wpswings-ai-connect' );
		}
		if ( ! isset( $cache[ $client_id ] ) ) {
			$row                 = ( new ClientRepository() )->row( $client_id );
			$cache[ $client_id ] = null === $row ? __( 'Removed AI app', 'wpswings-ai-connect' ) : ClientRepository::from_row( $row )->name();
		}
		return $cache[ $client_id ];
	}

	/**
	 * Labels of our abilities by name.
	 *
	 * @since 0.1.0
	 * @return array<string, string>
	 */
	private static function tool_labels(): array {
		$labels = array();
		if ( function_exists( 'wp_get_abilities' ) ) {
			foreach ( wp_get_abilities() as $ability ) {
				if ( 0 === strpos( $ability->get_name(), 'wps-ai/' ) ) {
					$labels[ $ability->get_name() ] = $ability->get_label();
				}
			}
		}
		asort( $labels );
		return $labels;
	}

	/**
	 * Filter menus: users who have connected, AI apps, tools and statuses.
	 *
	 * @since 0.1.0
	 * @param array<string, string> $labels   Tool labels by ability name.
	 * @param string                $selected The AI app filtered on, kept in the menu; '' for none.
	 * @return array<string, array<int, array<string, int|string>>>
	 */
	private static function filters( array $labels, string $selected = '' ): array {
		global $wpdb;
		$tokens  = $wpdb->prefix . 'wps_ai_tokens';
		$clients = $wpdb->prefix . 'wps_ai_oauth_clients';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin screen only.
		$user_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i', $tokens ) ) );
		$with_app = get_users(
			array(
				'meta_key' => OAuthAuthenticator::APP_PASSWORDS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin screen only, few users.
				'fields'   => 'ID',
			)
		);
		$user_ids = array_unique( array_merge( $user_ids, array_map( 'intval', $with_app ), array( get_current_user_id() ) ) );

		$users = array();
		foreach ( $user_ids as $id ) {
			$user = get_userdata( $id );
			if ( $user ) {
				$users[] = array(
					'id'   => $id,
					'name' => $user->display_name,
				);
			}
		}
		usort(
			$users,
			static function ( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		// AI apps that have made calls, most recently used first, so a new app is never cut off
		// by older ones (each Dynamic Client Registration adds a client). Shown by name.
		$apps = array();
		$seen = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin screen only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT client_id, client_name FROM %i WHERE last_used_at IS NOT NULL ORDER BY last_used_at DESC, id DESC LIMIT %d', $clients, self::MAX_APPS ), ARRAY_A );
		if ( '' !== $selected ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin screen only.
			$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( 'SELECT client_id, client_name FROM %i WHERE client_id = %s', $clients, $selected ), ARRAY_A ) );
		}
		foreach ( $rows as $row ) {
			$id = (string) $row['client_id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$apps[]      = array(
				'id'   => $id,
				'name' => (string) $row['client_name'],
			);
		}
		usort(
			$apps,
			static function ( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		$tools = array();
		foreach ( $labels as $name => $label ) {
			$tools[] = array(
				'id'   => $name,
				'name' => $label,
			);
		}

		return array(
			'users'    => $users,
			'clients'  => $apps,
			'tools'    => $tools,
			'statuses' => array_map(
				static function ( $status ) {
					return array( 'id' => $status );
				},
				self::STATUSES
			),
		);
	}
}
