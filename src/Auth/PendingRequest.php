<?php
/**
 * Validated authorization requests waiting for consent: transient wps_ai_authz_<key> (docs/ARCHITECTURE.md, section 8).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Static store for pending requests. The key is 32 hex characters.
 *
 * @since 0.1.0
 */
final class PendingRequest {

	/**
	 * Transient prefix.
	 *
	 * @since 0.1.0
	 */
	const PREFIX = 'wps_ai_authz_';

	/**
	 * Lifetime in seconds.
	 *
	 * @since 0.1.0
	 */
	const TTL = 600;

	/**
	 * Store a validated request for the signed-in user who made it; returns its key.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $request client_id, redirect_uri, state, scopes, resource, code_challenge.
	 * @param int                  $user_id The user who started the request; only they can view and decide it.
	 */
	public static function create( array $request, int $user_id = 0 ): string {
		$key                   = bin2hex( random_bytes( 16 ) );
		$request['user_id']    = $user_id;
		$request['viewed']     = false;
		$request['expires_at'] = time() + self::TTL;
		set_transient( self::PREFIX . $key, $request, self::TTL );
		return $key;
	}

	/**
	 * A pending request, or null when the key is malformed, unknown or expired.
	 *
	 * @since 0.1.0
	 * @param string $key Request key.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $key ): ?array {
		if ( ! self::is_valid_key( $key ) ) {
			return null;
		}
		$request = get_transient( self::PREFIX . $key );
		if ( ! is_array( $request ) || ! isset( $request['expires_at'] ) || (int) $request['expires_at'] <= time() ) {
			return null;
		}
		return $request;
	}

	/**
	 * Record that the request's user is looking at the consent screen; only that user can then
	 * approve or deny. A request made by another user is refused (false). The original expiry is kept.
	 *
	 * @since 0.1.0
	 * @param string $key     Request key.
	 * @param int    $user_id User id.
	 */
	public static function bind_user( string $key, int $user_id ): bool {
		$request = self::get( $key );
		if ( null === $request ) {
			return false;
		}
		$owner = (int) $request['user_id'];
		if ( 0 !== $owner && $owner !== $user_id ) {
			return false;
		}
		if ( $owner === $user_id && ! empty( $request['viewed'] ) ) {
			return true;
		}
		$request['user_id'] = $user_id;
		$request['viewed']  = true;
		return set_transient( self::PREFIX . $key, $request, max( 1, (int) $request['expires_at'] - time() ) );
	}

	/**
	 * Remove a request. Returns false when it was already gone.
	 *
	 * @since 0.1.0
	 * @param string $key Request key.
	 */
	public static function delete( string $key ): bool {
		return self::is_valid_key( $key ) && delete_transient( self::PREFIX . $key );
	}

	/**
	 * Whether the key has the expected form.
	 *
	 * @since 0.1.0
	 * @param string $key Request key.
	 */
	public static function is_valid_key( string $key ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $key );
	}
}
