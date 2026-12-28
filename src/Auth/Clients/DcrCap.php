<?php
/**
 * Record of the pending-registration cap blocking Dynamic Client Registration (WAIC-83).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth\Clients;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers when DcrController::MAX_PENDING last refused a registration, so Health can tell the owner.
 *
 * @since 0.1.0
 */
final class DcrCap {

	/**
	 * Option: at (Unix time of the last record) and pending (unused registrations then).
	 *
	 * @since 0.1.0
	 */
	const OPTION = 'wps_ai_dcr_capped';

	/**
	 * How long a refusal stays on the Health screen: the cap counts registrations of the last day.
	 *
	 * @since 0.1.0
	 */
	const SHOW_FOR = DAY_IN_SECONDS;

	/**
	 * Note a refusal; writes at most once an hour, so a flood of requests costs no extra writes.
	 *
	 * @since 0.1.0
	 * @param int $pending Unused registrations counted for the refusal.
	 */
	public static function note( int $pending ): void {
		$last = self::last();
		if ( null !== $last && $last['at'] > time() - HOUR_IN_SECONDS ) {
			return;
		}
		update_option(
			self::OPTION,
			array(
				'at'      => time(),
				'pending' => max( 0, $pending ),
			),
			false
		);
	}

	/**
	 * The last record, or null.
	 *
	 * @since 0.1.0
	 * @return array{at: int, pending: int}|null
	 */
	public static function last(): ?array {
		$value = get_option( self::OPTION );
		if ( ! is_array( $value ) || ! isset( $value['at'], $value['pending'] ) ) {
			return null;
		}
		return array(
			'at'      => (int) $value['at'],
			'pending' => (int) $value['pending'],
		);
	}

	/**
	 * Whether a registration was refused within SHOW_FOR.
	 *
	 * @since 0.1.0
	 */
	public static function recent(): bool {
		$last = self::last();
		return null !== $last && $last['at'] > time() - self::SHOW_FOR;
	}

	/**
	 * Forget the record, after the owner removed unused registrations. Uninstall removes it with every wps_ai_ option.
	 *
	 * @since 0.1.0
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}
}
