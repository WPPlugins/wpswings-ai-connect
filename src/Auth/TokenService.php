<?php
/**
 * Access and refresh tokens (docs/ARCHITECTURE.md, section 7.2). The only class that writes wps_ai_tokens.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Auth\Clients\Client;
use WPSwings\AIConnect\Db\Tables\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Issues, validates, rotates and revokes tokens. Only SHA-256 hashes are stored.
 *
 * @since 0.1.0
 */
class TokenService {

	/**
	 * Access token prefix.
	 *
	 * @since 0.1.0
	 */
	const ACCESS_PREFIX = 'wpsai_at_';

	/**
	 * Refresh token prefix.
	 *
	 * @since 0.1.0
	 */
	const REFRESH_PREFIX = 'wpsai_rt_';

	/**
	 * Access token lifetime in seconds.
	 *
	 * @since 0.1.0
	 */
	const ACCESS_TTL = HOUR_IN_SECONDS;

	/**
	 * Refresh token lifetime in seconds.
	 *
	 * @since 0.1.0
	 */
	const REFRESH_TTL = 30 * DAY_IN_SECONDS;

	/**
	 * Days an expired token row is kept before cleanup.
	 *
	 * @since 0.1.0
	 */
	const KEEP_EXPIRED_DAYS = 7;

	/**
	 * Issue an access and refresh token pair in a family.
	 *
	 * @since 0.1.0
	 * @param Client $client       Client.
	 * @param int    $user_id      User.
	 * @param string $scopes       Space-separated granted scopes.
	 * @param string $resource_url Resource (MCP URL).
	 * @param string $family_id    Family id (32 hex).
	 * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}|null Null when a row could not be stored.
	 */
	public function issue_pair( Client $client, int $user_id, string $scopes, string $resource_url, string $family_id ): ?array {
		$access  = self::ACCESS_PREFIX . bin2hex( random_bytes( 32 ) );
		$refresh = self::REFRESH_PREFIX . bin2hex( random_bytes( 32 ) );
		$now     = time();

		$base = array(
			'client_id'  => $client->client_id(),
			'user_id'    => $user_id,
			'scopes'     => $scopes,
			'resource'   => $resource_url,
			'family_id'  => $family_id,
			'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
		);
		if ( ! $this->insert( $access, 'access', $now + self::ACCESS_TTL, $base ) || ! $this->insert( $refresh, 'refresh', $now + self::REFRESH_TTL, $base ) ) {
			$this->revoke_family( $family_id );
			return null;
		}

		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => $scopes,
		);
	}

	/**
	 * The row of a usable access token: type access, not revoked, not expired.
	 *
	 * @since 0.1.0
	 * @param string $token Access token.
	 * @return array<string, mixed>|null
	 */
	public function validate_access( string $token ): ?array {
		if ( 0 !== strpos( $token, self::ACCESS_PREFIX ) ) {
			return null;
		}
		$row = $this->find( $token );
		if ( null === $row || 'access' !== $row['type'] || null !== $row['revoked_at'] || self::is_expired( $row ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * The row of a refresh token in any state, or null.
	 *
	 * @since 0.1.0
	 * @param string $token Refresh token.
	 * @return array<string, mixed>|null
	 */
	public function find_refresh( string $token ): ?array {
		if ( 0 !== strpos( $token, self::REFRESH_PREFIX ) ) {
			return null;
		}
		$row = $this->find( $token );
		return null !== $row && 'refresh' === $row['type'] ? $row : null;
	}

	/**
	 * Delete every token of a user (privacy eraser). Deleting also ends every grant at once.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return int Tokens deleted.
	 */
	public function delete_user( int $user_id ): int {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', self::table(), $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- privacy eraser.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * The user's grants, one row per client: client id, scopes, first created and last used
	 * (privacy exporter). Never token values or hashes.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return array<int, array<string, string>>
	 */
	public function grants_of( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- privacy exporter.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT client_id, MAX(scopes) AS scopes, MIN(created_at) AS created_at, MAX(last_used_at) AS last_used_at FROM %i WHERE user_id = %d GROUP BY client_id ORDER BY created_at ASC',
				self::table(),
				$user_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether the user still has a live grant for the client: a refresh token that is neither revoked
	 * nor expired. Revoking the client (Connections screen) or the family ends the grant.
	 *
	 * @since 0.1.0
	 * @param int    $user_id   User id.
	 * @param string $client_id Client id.
	 */
	public function has_live_grant( int $user_id, string $client_id ): bool {
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must reflect a revoke at once.
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE user_id = %d AND client_id = %s AND type = 'refresh' AND revoked_at IS NULL AND expires_at > %s LIMIT 1",
				self::table(),
				$user_id,
				$client_id,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return null !== $found;
	}

	/**
	 * Revoke every token of a user, ending all their AI app connections at once (password reset or
	 * change, removal from the site, deleted user).
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return int Tokens revoked.
	 */
	public function revoke_user( int $user_id ): int {
		global $wpdb;
		$revoked = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must take effect at once.
			$wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL', self::table(), gmdate( 'Y-m-d H:i:s' ), $user_id )
		);
		return is_int( $revoked ) ? $revoked : 0;
	}

	/**
	 * Revoke a refresh token for rotation. Atomic: false when it was already revoked,
	 * so two concurrent refreshes cannot both succeed.
	 *
	 * @since 0.1.0
	 * @param int $id Token row id.
	 */
	public function consume_refresh( int $id ): bool {
		global $wpdb;
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, atomic update.
			$wpdb->prepare(
				"UPDATE %i SET revoked_at = %s WHERE id = %d AND type = 'refresh' AND revoked_at IS NULL",
				self::table(),
				gmdate( 'Y-m-d H:i:s' ),
				$id
			)
		);
		return 1 === $updated;
	}

	/**
	 * Revoke every token of a family.
	 *
	 * @since 0.1.0
	 * @param string $family_id Family id.
	 * @return int Tokens revoked.
	 */
	public function revoke_family( string $family_id ): int {
		global $wpdb;
		if ( '' === $family_id ) {
			return 0;
		}
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE family_id = %s AND revoked_at IS NULL', self::table(), gmdate( 'Y-m-d H:i:s' ), $family_id )
		);
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Revoke every token a user granted to a client (Connections screen).
	 *
	 * @since 0.1.0
	 * @param int    $user_id   User.
	 * @param string $client_id Client id.
	 * @return int Tokens revoked.
	 */
	public function revoke_client( int $user_id, string $client_id ): int {
		global $wpdb;
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND client_id = %s AND revoked_at IS NULL',
				self::table(),
				gmdate( 'Y-m-d H:i:s' ),
				$user_id,
				$client_id
			)
		);
		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Revoke one token. A refresh token takes its whole family with it (RFC 7009, section 2.1).
	 *
	 * @since 0.1.0
	 * @param string $token     Access or refresh token.
	 * @param string $client_id When not empty, only a token issued to this client is revoked.
	 * @return bool Whether a token was found and revoked.
	 */
	public function revoke_token( string $token, string $client_id = '' ): bool {
		global $wpdb;
		if ( 0 !== strpos( $token, self::ACCESS_PREFIX ) && 0 !== strpos( $token, self::REFRESH_PREFIX ) ) {
			return false;
		}
		$row = $this->find( $token );
		if ( null === $row || ( '' !== $client_id && $client_id !== $row['client_id'] ) ) {
			return false;
		}
		if ( 'refresh' === $row['type'] ) {
			return $this->revoke_family( (string) $row['family_id'] ) > 0;
		}
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE id = %d AND revoked_at IS NULL', self::table(), gmdate( 'Y-m-d H:i:s' ), (int) $row['id'] )
		);
		return 1 === $updated;
	}

	/**
	 * Record use of a token, at most once per minute.
	 *
	 * @since 0.1.0
	 * @param int $id Token row id.
	 */
	public function touch_last_used( int $id ): void {
		global $wpdb;
		$now = time();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, conditional update.
			$wpdb->prepare(
				'UPDATE %i SET last_used_at = %s WHERE id = %d AND ( last_used_at IS NULL OR last_used_at < %s )',
				self::table(),
				gmdate( 'Y-m-d H:i:s', $now ),
				$id,
				gmdate( 'Y-m-d H:i:s', $now - MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Daily cleanup: delete tokens that expired more than seven days ago.
	 *
	 * @since 0.1.0
	 */
	public function daily_cleanup(): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - self::KEEP_EXPIRED_DAYS * DAY_IN_SECONDS ) )
		);
	}

	/**
	 * Whether a row's expires_at (UTC) has passed.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Token or code row.
	 */
	public static function is_expired( array $row ): bool {
		$expires = strtotime( (string) $row['expires_at'] . ' UTC' );
		return false === $expires || $expires <= time();
	}

	/**
	 * New family id.
	 *
	 * @since 0.1.0
	 */
	public static function new_family_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Row for a token, by hash.
	 *
	 * @since 0.1.0
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	private function find( string $token ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; token state must never be cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s', self::table(), hash( 'sha256', $token ) ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert one token row.
	 *
	 * @since 0.1.0
	 * @param string               $token      Plain token.
	 * @param string               $type       access or refresh.
	 * @param int                  $expires_at Unix time.
	 * @param array<string, mixed> $base       Shared columns.
	 */
	private function insert( string $token, string $type, int $expires_at, array $base ): bool {
		global $wpdb;
		$data = array_merge(
			array(
				'token_hash' => hash( 'sha256', $token ),
				'type'       => $type,
				'expires_at' => gmdate( 'Y-m-d H:i:s', $expires_at ),
			),
			$base
		);
		return false !== $wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table.
	}

	/**
	 * Prefixed table name.
	 *
	 * @since 0.1.0
	 */
	private static function table(): string {
		return ( new Tokens() )->table();
	}
}
