<?php
/**
 * Storage for OAuth clients in wps_ai_oauth_clients.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth\Clients;

use WPSwings\AIConnect\Db\Tables\OAuthClients;

defined( 'ABSPATH' ) || exit;

/**
 * Finds, saves and cleans up clients.
 *
 * @since 0.1.0
 */
class ClientRepository {

	/**
	 * Pattern of a DCR client id.
	 *
	 * @since 0.1.0
	 */
	const DCR_ID_PATTERN = '/^wpsai_[0-9a-f]{32}$/';

	/**
	 * Resolver for metadata URL client ids. Built on first use.
	 *
	 * @var CimdResolver|null
	 */
	private $resolver;

	/**
	 * Build the repository.
	 *
	 * @since 0.1.0
	 * @param CimdResolver|null $resolver Resolver for metadata URLs; default one when null.
	 */
	public function __construct( ?CimdResolver $resolver = null ) {
		$this->resolver = $resolver;
	}

	/**
	 * Find a client: a metadata URL goes through the CIMD resolver, a wpsai_ id comes from the table.
	 *
	 * @since 0.1.0
	 * @param string $client_id Client id from the request.
	 */
	public function find( string $client_id ): ?Client {
		if ( 0 === strpos( $client_id, 'https://' ) ) {
			if ( null === $this->resolver ) {
				$this->resolver = new CimdResolver( $this );
			}
			return $this->resolver->resolve( $client_id );
		}
		if ( ! preg_match( self::DCR_ID_PATTERN, $client_id ) ) {
			return null;
		}
		$row = $this->row( $client_id );
		if ( null === $row || Client::SOURCE_DCR !== $row['source'] ) {
			return null;
		}
		return self::from_row( $row );
	}

	/**
	 * A client already stored (registered, or its metadata document fetched at authorization), without
	 * any network request. For endpoints anyone can call, such as the token endpoint.
	 *
	 * @since 0.1.0
	 * @param string $client_id Client id.
	 */
	public function find_known( string $client_id ): ?Client {
		$row = $this->row( $client_id );
		return null === $row ? null : self::from_row( $row );
	}

	/**
	 * Raw row for a client id, or null.
	 *
	 * @since 0.1.0
	 * @param string $client_id Client id.
	 * @return array<string, mixed>|null
	 */
	public function row( string $client_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', self::table(), $client_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, one indexed row.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert or update a client by client id.
	 *
	 * @since 0.1.0
	 * @param Client      $client     Client.
	 * @param string|null $metadata   Validated metadata document as JSON (CIMD), or null.
	 * @param string|null $expires_at Metadata cache expiry, UTC MySQL datetime (CIMD), or null.
	 */
	public function save( Client $client, ?string $metadata = null, ?string $expires_at = null ): bool {
		global $wpdb;
		$data = array(
			'client_id'           => $client->client_id(),
			'client_name'         => $client->name(),
			'client_uri'          => $client->client_uri(),
			'logo_uri'            => $client->logo_uri(),
			'redirect_uris'       => (string) wp_json_encode( $client->redirect_uris(), JSON_UNESCAPED_SLASHES ),
			'source'              => $client->source(),
			'metadata'            => $metadata,
			'metadata_expires_at' => $expires_at,
		);

		$existing = $this->row( $client->client_id() );
		if ( null !== $existing ) {
			$updated = $wpdb->update( self::table(), $data, array( 'id' => (int) $existing['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			return false !== $updated;
		}

		$data['created_at'] = gmdate( 'Y-m-d H:i:s' );
		return false !== $wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table.
	}

	/**
	 * Record use, at most once per minute.
	 *
	 * @since 0.1.0
	 * @param string $client_id Client id.
	 */
	public function touch_last_used( string $client_id ): void {
		global $wpdb;
		$now = time();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, conditional update.
			$wpdb->prepare(
				'UPDATE %i SET last_used_at = %s WHERE client_id = %s AND ( last_used_at IS NULL OR last_used_at < %s )',
				self::table(),
				gmdate( 'Y-m-d H:i:s', $now ),
				$client_id,
				gmdate( 'Y-m-d H:i:s', $now - MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Delete clients of one source older than the given days that never received a token.
	 *
	 * @since 0.1.0
	 * @param string $source Client::SOURCE_DCR or Client::SOURCE_CIMD.
	 * @param int    $days   Age in days.
	 * @return int Rows deleted.
	 */
	public function delete_unused( string $source, int $days ): int {
		return $this->delete_unused_older_than( $source, max( 1, $days ) * DAY_IN_SECONDS );
	}

	/**
	 * Delete clients of one source older than the given seconds that never received a token.
	 *
	 * @since 0.1.0
	 * @param string $source  Client::SOURCE_DCR or Client::SOURCE_CIMD.
	 * @param int    $seconds Age in seconds, at least one minute.
	 * @return int Rows deleted.
	 */
	public function delete_unused_older_than( string $source, int $seconds ): int {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( MINUTE_IN_SECONDS, $seconds ) );
		$tokens = $wpdb->prefix . 'wps_ai_tokens';

		// The tokens table arrives with the token endpoint; until then no client has a token.
		$has_tokens = $tokens === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tokens ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check, daily cron or an owner's clean-up only.

		if ( $has_tokens ) {
			$sql = $wpdb->prepare(
				'DELETE c FROM %i c WHERE c.source = %s AND c.created_at < %s AND NOT EXISTS ( SELECT 1 FROM %i t WHERE t.client_id = c.client_id )',
				self::table(),
				$source,
				$cutoff,
				$tokens
			);
		} else {
			$sql = $wpdb->prepare( 'DELETE FROM %i WHERE source = %s AND created_at < %s', self::table(), $source, $cutoff );
		}
		$deleted = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Count clients of one source created in the last given seconds that never received a token.
	 *
	 * @since 0.1.0
	 * @param string $source  Client::SOURCE_DCR or Client::SOURCE_CIMD.
	 * @param int    $seconds Window in seconds.
	 */
	public function count_unused( string $source, int $seconds ): int {
		global $wpdb;
		$since  = gmdate( 'Y-m-d H:i:s', time() - max( 1, $seconds ) );
		$tokens = $wpdb->prefix . 'wps_ai_tokens';

		// The tokens table arrives with the token endpoint; until then no client has a token.
		$has_tokens = $tokens === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tokens ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check before a registration.

		if ( $has_tokens ) {
			$sql = $wpdb->prepare(
				'SELECT COUNT(*) FROM %i c WHERE c.source = %s AND c.created_at >= %s AND NOT EXISTS ( SELECT 1 FROM %i t WHERE t.client_id = c.client_id )',
				self::table(),
				$source,
				$since,
				$tokens
			);
		} else {
			$sql = $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s AND created_at >= %s', self::table(), $source, $since );
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared just above; must be current.
	}

	/**
	 * Daily cleanup callback: DCR clients without a token after 30 days, and CIMD rows without a token
	 * after 1 day (a CIMD row is only a cache; it is fetched again when the client returns).
	 *
	 * @since 0.1.0
	 */
	public function daily_cleanup(): void {
		$this->delete_unused( Client::SOURCE_DCR, 30 );
		$this->delete_unused( Client::SOURCE_CIMD, 1 );
	}

	/**
	 * Build a client from a table row.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): Client {
		$uris = json_decode( (string) $row['redirect_uris'], true );
		return new Client(
			(string) $row['client_id'],
			(string) $row['client_name'],
			(string) $row['client_uri'],
			(string) $row['logo_uri'],
			is_array( $uris ) ? array_values( array_filter( $uris, 'is_string' ) ) : array(),
			(string) $row['source']
		);
	}

	/**
	 * Full table name.
	 *
	 * @since 0.1.0
	 */
	private static function table(): string {
		return ( new OAuthClients() )->table();
	}
}
