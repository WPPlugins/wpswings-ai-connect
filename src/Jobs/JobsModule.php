<?php
/**
 * Jobs module.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Jobs;

use WPSwings\AIConnect\Core\Module;
use WPSwings\AIConnect\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the bulk job batch runner and its cleanup (docs/ARCHITECTURE.md, section 18).
 *
 * @since 0.1.0
 */
final class JobsModule implements Module {

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'jobs';
	}

	/**
	 * Bulk jobs always load.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Hook the batch action and the daily cleanup.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( Jobs::HOOK, array( Jobs::class, 'run_scheduled' ) );
		add_action( Jobs::SWEEP_HOOK, array( Jobs::class, 'run_sweep' ) );
		add_action( Plugin::CLEANUP_EVENT, array( Jobs::class, 'cleanup' ) );
		add_action( 'wps_ai_erase_user', array( self::class, 'erase_user' ) );
	}

	/**
	 * Privacy eraser hook (wps_ai_erase_user, section 14): delete the user's bulk jobs.
	 *
	 * @since 0.1.0
	 * @param mixed $user_id User id.
	 */
	public static function erase_user( $user_id ): void {
		Jobs::erase_user( (int) $user_id );
	}
}
