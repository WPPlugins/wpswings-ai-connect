<?php
/**
 * Storage of authorization codes (docs/ARCHITECTURE.md, section 7.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Db\Tables\AuthCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Issues codes and stores only their SHA-256 hash.
 *
 * @since 0.1.0
 */
class AuthCodeRepository {

	/**
	 * Code lifetime in seconds.
	 *
	 * @since 0.1.0
	 */
	const TTL = 60;

	/**
	 * Issue a code for an approved request. Returns the plain code, or null when the row could not be stored.
	 *
	 * @since 0.1.0
	 * @param string   $client_id      Client id.
	 * @param int      $user_id        User who approved.
	 * @param string   $redirect_uri   Validated redirect URI.
	 * @param string[] $scopes         Granted scopes.
	 * @param string   $resource_url   Resource (MCP URL).
	 * @param string   $code_challenge PKCE S256 challenge.
	 */
	public function issue( string $client_id, int $user_id, string $redirect_uri, array $scopes, string $resource_url, string $code_challenge ): ?string {
		global $wpdb;
		$code     = bin2hex( random_bytes( 32 ) );
		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table.
			self::table(),
			array(
				'code_hash'      => self::hash( $code ),
				'client_id'      => $client_id,
				'user_id'        => $user_id,
				'redirect_uri'   => $redirect_uri,
				'scopes'         => implode( ' ', $scopes ),
				'resource'       => $resource_url,
				'code_challenge' => $code_challenge,
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() + self::TTL ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		return false === $inserted ? null : $code;
	}

	/**
	 * Row for a plain code, or null.
	 *
	 * @since 0.1.0
	 * @param string $code Plain code.
	 * @return array<string, mixed>|null
	 */
	public function find( string $code ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, single-use secrets must not be cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s', self::table(), self::hash( $code ) ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Mark a code used and record the token family issued from it. Atomic: false when the
	 * code was already used, so two concurrent exchanges cannot both succeed.
	 *
	 * @since 0.1.0
	 * @param int    $id        Code row id.
	 * @param string $family_id Family id of the tokens about to be issued.
	 */
	public function mark_used( int $id, string $family_id ): bool {
		global $wpdb;
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, atomic update.
			$wpdb->prepare(
				'UPDATE %i SET used_at = %s, family_id = %s WHERE id = %d AND used_at IS NULL',
				self::table(),
				gmdate( 'Y-m-d H:i:s' ),
				$family_id,
				$id
			)
		);
		return 1 === $updated;
	}

	/**
	 * Delete codes that expired more than a day ago. The day keeps used codes around for replay detection.
	 *
	 * @since 0.1.0
	 */
	public function daily_cleanup(): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) )
		);
	}

	/**
	 * Delete every authorization code of a user (privacy eraser).
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return int Codes deleted.
	 */
	public function delete_user( int $user_id ): int {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', self::table(), $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- privacy eraser.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * SHA-256 of a code.
	 *
	 * @since 0.1.0
	 * @param string $code Plain code.
	 */
	public static function hash( string $code ): string {
		return hash( 'sha256', $code );
	}

	/**
	 * Prefixed table name.
	 *
	 * @since 0.1.0
	 */
	private static function table(): string {
		return ( new AuthCodes() )->table();
	}
}
