<?php
/**
 * Stub ActivityLog that stores nothing and returns sample rows.
 *
 * Lets the admin screens be built before the real log table exists.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Sample activity log used until the real one lands.
 */
final class SampleActivityLog implements ActivityLog {

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $entry Entry to record (ignored by the stub).
	 */
	public function record( array $entry ): int {
		return 0;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $args Filters (ignored by the stub).
	 * @return array<int, array<string, mixed>>
	 */
	public function query( array $args = array() ): array {
		return array(
			array(
				'id'          => 2,
				'user_id'     => 1,
				'client_id'   => 'https://claude.ai/oauth/mcp-oauth-client-metadata',
				'auth_method' => 'oauth',
				'tool'        => 'wps-ai/content-save',
				'summary'     => 'Updated post 12: title',
				'status'      => 'ok',
				'duration_ms' => 87,
				'request_id'  => 'sample-2',
				'created_at'  => '2026-01-01 00:01:00',
			),
			array(
				'id'          => 1,
				'user_id'     => 1,
				'client_id'   => '',
				'auth_method' => 'app_password',
				'tool'        => 'wps-ai/content-search',
				'summary'     => 'Searched posts: 10 results',
				'status'      => 'ok',
				'duration_ms' => 42,
				'request_id'  => 'sample-1',
				'created_at'  => '2026-01-01 00:00:00',
			),
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $args Filters (ignored by the stub).
	 */
	public function count( array $args = array() ): int {
		return 2;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int $user_id User id (ignored by the stub).
	 */
	public function erase_user( int $user_id ): int {
		return 0;
	}
}
