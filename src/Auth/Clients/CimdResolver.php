<?php
/**
 * Resolves Client ID Metadata Documents (MCP 2025-11-25, draft-ietf-oauth-client-id-metadata-document).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth\Clients;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches, validates and caches the metadata document a URL client id points to.
 *
 * @since 0.1.0
 */
class CimdResolver {

	/**
	 * Shortest cache time.
	 *
	 * @since 0.1.0
	 */
	const MIN_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Longest cache time, and how long a stale row is used when a refetch fails.
	 *
	 * @since 0.1.0
	 */
	const MAX_TTL = DAY_IN_SECONDS;

	/**
	 * Largest document read.
	 *
	 * @since 0.1.0
	 */
	const MAX_BYTES = 10 * KB_IN_BYTES;

	/**
	 * How long a failed fetch is remembered for its URL.
	 *
	 * @since 0.1.0
	 */
	const FAIL_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Most fetches per caller address per hour (cache hits are not counted).
	 *
	 * @since 0.1.0
	 */
	const FETCH_LIMIT = 30;

	/**
	 * Transient prefix for failed URLs (`<prefix><md5 of URL>`).
	 *
	 * @since 0.1.0
	 */
	const FAIL_PREFIX = 'wps_ai_cimd_fail_';

	/**
	 * Transient prefix for fetch counts per address (`<prefix><md5 of IP>`).
	 *
	 * @since 0.1.0
	 */
	const RATE_PREFIX = 'wps_ai_cimd_';

	/**
	 * Client storage.
	 *
	 * @var ClientRepository
	 */
	private $repository;

	/**
	 * Build the resolver.
	 *
	 * @since 0.1.0
	 * @param ClientRepository $repository Client storage.
	 */
	public function __construct( ClientRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Client for a metadata URL: from the cache while fresh, else fetched; a stale row is used for up
	 * to a day after expiry when the refetch fails. A failed URL is not fetched again for 5 minutes, and
	 * each caller address may cause at most 30 fetches an hour, so the endpoint cannot be used to make
	 * the site send requests in a loop.
	 *
	 * @since 0.1.0
	 * @param string $url Client id.
	 */
	public function resolve( string $url ): ?Client {
		if ( ! self::is_valid_client_id( $url ) ) {
			return null;
		}

		$row     = $this->repository->row( $url );
		$now     = time();
		$expires = null;
		if ( null !== $row && Client::SOURCE_CIMD === $row['source'] && ! empty( $row['metadata_expires_at'] ) ) {
			$expires = strtotime( $row['metadata_expires_at'] . ' UTC' );
		}
		if ( null !== $row && is_int( $expires ) && $expires > $now ) {
			return ClientRepository::from_row( $row );
		}

		$fail_key = self::FAIL_PREFIX . md5( $url );
		$fetched  = null;
		if ( false === get_transient( $fail_key ) && self::take_fetch_slot() ) {
			$fetched = $this->fetch( $url );
			if ( null === $fetched ) {
				set_transient( $fail_key, 1, self::FAIL_TTL );
			}
		}
		if ( null !== $fetched ) {
			list( $client, $document, $ttl ) = $fetched;
			$this->repository->save( $client, (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES ), gmdate( 'Y-m-d H:i:s', $now + $ttl ) );
			return $client;
		}

		if ( null !== $row && is_int( $expires ) && $now < $expires + self::MAX_TTL ) {
			return ClientRepository::from_row( $row );
		}
		return null;
	}

	/**
	 * Count one fetch for the caller's address; false when the hourly limit is reached.
	 *
	 * @since 0.1.0
	 */
	private static function take_fetch_slot(): bool {
		$key   = self::RATE_PREFIX . md5( DcrController::rate_subject() );
		$state = get_transient( $key );
		$now   = time();
		if ( ! is_array( $state ) || ! isset( $state['count'], $state['start'] ) || (int) $state['start'] + HOUR_IN_SECONDS <= $now ) {
			$state = array(
				'count' => 0,
				'start' => $now,
			);
		}
		if ( (int) $state['count'] >= self::FETCH_LIMIT ) {
			return false;
		}
		++$state['count'];
		set_transient( $key, $state, max( 1, (int) $state['start'] + HOUR_IN_SECONDS - $now ) );
		return true;
	}

	/**
	 * A metadata URL is https, has a host and a path without dot segments, and no fragment or credentials.
	 *
	 * @since 0.1.0
	 * @param string $url Client id.
	 */
	public static function is_valid_client_id( string $url ): bool {
		if ( strlen( $url ) > 255 || preg_match( '/\s/', $url ) || false !== strpos( $url, '#' ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		if ( '' === $path || '/' === $path ) {
			return false;
		}
		return ! array_intersect( explode( '/', $path ), array( '.', '..' ) );
	}

	/**
	 * Fetch and validate the document.
	 *
	 * @since 0.1.0
	 * @param string $url Client id.
	 * @return array{0: Client, 1: array<string, mixed>, 2: int}|null Client, document and cache seconds, or null.
	 */
	private function fetch( string $url ): ?array {
		// Checked here as well as in wp_safe_remote_get(): core applies pre_http_request before its own check.
		if ( false === wp_http_validate_url( $url ) ) {
			return null;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BYTES ) {
			return null;
		}
		$document = json_decode( $body, true );
		if ( ! is_array( $document ) || array_values( $document ) === $document ) {
			return null;
		}

		if ( ! isset( $document['client_id'] ) || $url !== $document['client_id'] ) {
			return null;
		}
		$redirect_uris = isset( $document['redirect_uris'] ) ? ClientMetadata::redirect_uris( $document['redirect_uris'] ) : null;
		if ( null === $redirect_uris || ! ClientMetadata::can_be_public( $document ) ) {
			return null;
		}

		$client = new Client(
			$url,
			ClientMetadata::name( isset( $document['client_name'] ) ? $document['client_name'] : '' ),
			ClientMetadata::https_url( isset( $document['client_uri'] ) ? $document['client_uri'] : '' ),
			ClientMetadata::https_url( isset( $document['logo_uri'] ) ? $document['logo_uri'] : '' ),
			$redirect_uris,
			Client::SOURCE_CIMD
		);
		return array( $client, $document, self::ttl( wp_remote_retrieve_header( $response, 'cache-control' ) ) );
	}

	/**
	 * Cache seconds from Cache-Control max-age, clamped to 5 minutes to 24 hours.
	 *
	 * @since 0.1.0
	 * @param string|string[] $header Cache-Control header.
	 */
	private static function ttl( $header ): int {
		$header = is_array( $header ) ? implode( ',', $header ) : (string) $header;
		$max    = preg_match( '/(?:^|[,\s])max-age\s*=\s*"?(\d+)/i', $header, $match ) ? (int) $match[1] : 0;
		return max( self::MIN_TTL, min( self::MAX_TTL, $max ) );
	}
}
