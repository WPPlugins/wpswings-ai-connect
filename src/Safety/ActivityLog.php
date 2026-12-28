<?php
/**
 * Contract: record and read what assistants did on the site.
 *
 * The MCP transport records one entry per tools/call. Admin screens and undo read
 * the log only through this interface. Field rules: docs/ARCHITECTURE.md, section 6.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

interface ActivityLog {

	/**
	 * Record one tool call. Implementations must never store secrets, tokens or passwords.
	 *
	 * @param array<string, mixed> $entry Keys: user_id (int), client_id (string), auth_method (string), tool (string),
	 *                                    summary (string, at most 255 characters, already redacted), status (string),
	 *                                    duration_ms (int), request_id (string).
	 * @return int Entry id (0 when not stored).
	 */
	public function record( array $entry ): int;

	/**
	 * Read entries, newest first.
	 *
	 * @param array<string, mixed> $args Filters: user_id, client_id, tool, status, since, until (UTC 'Y-m-d H:i:s'),
	 *                                   search, per_page (default 20, max 100), page (default 1).
	 * @return array<int, array<string, mixed>> Entries with the keys of record() plus id (int) and created_at (UTC 'Y-m-d H:i:s').
	 */
	public function query( array $args = array() ): array;

	/**
	 * Number of entries matching the same filters as query(), ignoring per_page and page.
	 *
	 * @param array<string, mixed> $args Filters as for query().
	 */
	public function count( array $args = array() ): int;

	/**
	 * Delete every entry of a user (privacy eraser, section 14).
	 *
	 * @param int $user_id User id.
	 * @return int Entries deleted.
	 */
	public function erase_user( int $user_id ): int;
}
