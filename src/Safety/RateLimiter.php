<?php
/**
 * Per-minute rate limit on tools/call.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Counts tools/call per user per connection per UTC minute (docs/ARCHITECTURE.md, section 12).
 *
 * @since 0.1.0
 */
final class RateLimiter {

	/**
	 * Object cache group.
	 *
	 * @since 0.1.0
	 */
	const GROUP = 'wps_ai';

	/**
	 * Counter lifetime in seconds: the minute it counts plus one, so a slow clock never reads
	 * an expired counter for the current minute.
	 *
	 * @since 0.1.0
	 */
	const TTL = 120;

	/**
	 * Returns the current Unix time.
	 *
	 * @since 0.1.0
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Create the limiter.
	 *
	 * @since 0.1.0
	 * @param (callable(): int)|null $clock Current Unix time; time() when null. Tests pass their own.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ? $clock : 'time';
	}

	/**
	 * Count one tools/call for the caller and say whether it may run.
	 *
	 * A refused call is not counted, so the bucket stays at the limit until the minute ends.
	 * retry_after is the seconds to the next UTC minute (1 to 60), whether or not the call is allowed.
	 *
	 * @since 0.1.0
	 * @param Context $context The caller.
	 * @return array{allowed: bool, retry_after: int, limit: int, remaining: int}
	 */
	public function hit( Context $context ): array {
		$now   = $this->now();
		$limit = $this->limit( $context );
		$key   = $this->key( 'wps_ai_rl_', $context, $now );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, self::TTL );
			$count = wp_cache_incr( $key, 1, self::GROUP );
			if ( false === $count ) {
				// Evicted between add and incr: start the minute again.
				wp_cache_set( $key, 1, self::GROUP, self::TTL );
				$count = 1;
			}
			$allowed = $count <= $limit;
		} else {
			// Read, then write: two requests in the same instant can both pass at the edge of the
			// limit. Accepted: without a persistent object cache there is no atomic increment,
			// and one extra call in a minute is harmless for a loop guard.
			$count   = (int) get_transient( $key );
			$allowed = $count < $limit;
			if ( $allowed ) {
				++$count;
				set_transient( $key, $count, self::TTL );
			}
		}

		return array(
			'allowed'     => $allowed,
			'retry_after' => 60 - ( $now % 60 ),
			'limit'       => $limit,
			'remaining'   => max( 0, $limit - (int) $count ),
		);
	}

	/**
	 * Whether a refusal for the caller should be written to the activity log: true once per
	 * caller per minute, so a flood of refused calls writes one entry.
	 *
	 * @since 0.1.0
	 * @param Context $context The caller.
	 */
	public function first_refusal( Context $context ): bool {
		$key = $this->key( 'wps_ai_rl_logged_', $context, $this->now() );
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, 1, self::GROUP, self::TTL );
		}
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, self::TTL );
		return true;
	}

	/**
	 * Calls allowed per minute for the caller (section 12), at least 1.
	 *
	 * @since 0.1.0
	 * @param Context $context The caller.
	 */
	public function limit( Context $context ): int {
		/**
		 * Filters how many tools/call a caller may make per minute.
		 *
		 * @since 0.1.0
		 * @param int     $limit   Calls per minute. Default: the rate_limit_per_minute setting (60).
		 * @param Context $context The caller: user, connection and auth method.
		 */
		$limit = (int) apply_filters( 'wps_ai_rate_limit', (int) Settings::get( 'rate_limit_per_minute' ), $context );
		return max( 1, $limit );
	}

	/**
	 * Storage key for the caller's bucket in the minute of $now (UTC).
	 *
	 * @since 0.1.0
	 * @param string  $prefix  Key prefix.
	 * @param Context $context The caller.
	 * @param int     $now     Unix time.
	 */
	private function key( string $prefix, Context $context, int $now ): string {
		$bucket = $context->auth_method() . ':' . $context->user_id() . ':' . $context->client_id();
		return $prefix . md5( $bucket ) . '_' . gmdate( 'YmdHi', $now );
	}

	/**
	 * Current Unix time.
	 *
	 * @since 0.1.0
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}
}
