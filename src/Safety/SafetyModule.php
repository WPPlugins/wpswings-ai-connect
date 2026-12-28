<?php
/**
 * Safety module: the activity log, approvals, the undo journal and their retention.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Core\Module;
use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Provides the database activity log and deletes old entries daily.
 *
 * @since 0.1.0
 */
final class SafetyModule implements Module {

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'safety';
	}

	/**
	 * The activity log always loads.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Provide the log (early, so add-ons and tests can still replace it) and hook the cleanup.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_filter( 'wps_ai_activity_log', array( self::class, 'activity_log' ), 5 );
		add_action( Plugin::CLEANUP_EVENT, array( self::class, 'cleanup' ) );
		add_action( Plugin::CLEANUP_EVENT, array( Approvals::class, 'cleanup' ) );
		add_action( Plugin::CLEANUP_EVENT, array( Journal::class, 'cleanup' ) );
		add_action( 'wps_ai_erase_user', array( self::class, 'erase_user' ) );
		add_action( 'wps_ai_erase_email', array( self::class, 'erase_email' ) );
	}

	/**
	 * The database activity log.
	 *
	 * @since 0.1.0
	 */
	public static function activity_log(): ActivityLog {
		return new DbActivityLog();
	}

	/**
	 * Delete activity entries older than the retention_days setting (section 8).
	 *
	 * @since 0.1.0
	 */
	public static function cleanup(): void {
		( new DbActivityLog() )->delete_older_than( (int) Settings::get( 'retention_days' ) );
	}

	/**
	 * Privacy eraser hook (wps_ai_erase_user, section 14): delete the user's approval jobs and journal entries.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 */
	public static function erase_user( $user_id ): void {
		Approvals::erase_user( (int) $user_id );
		Journal::erase_user( (int) $user_id );
	}

	/**
	 * Privacy eraser hook (wps_ai_erase_email, section 14): delete approval requests that name the
	 * email address, also one that belongs to no account.
	 *
	 * @since 0.1.0
	 * @param string $email Email address.
	 */
	public static function erase_email( $email ): void {
		Approvals::erase_email( (string) $email );
	}
}
