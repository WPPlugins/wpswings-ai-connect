<?php
/**
 * A Health check that can fix its own problem from a button (WAIC-83).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for checks: one action the owner can start from the Health screen when the check does
 * not pass. POST wps-ai/v1/admin/health/fix runs it through Runner::fix().
 *
 * @since 0.1.0
 */
interface Fixable {

	/**
	 * Button text, such as "Remove unused registrations".
	 *
	 * @since 0.1.0
	 */
	public function action_label(): string;

	/**
	 * Do the fix. Never sends a request off the site.
	 *
	 * @since 0.1.0
	 * @return string|\WP_Error A plain-language sentence saying what changed, or the error.
	 */
	public function apply();
}
