<?php
/**
 * A Health check.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

defined( 'ABSPATH' ) || exit;

/**
 * One hosting problem that can stop an AI client from connecting, tested and explained.
 *
 * Add-ons add checks with the wps_ai_health_checks filter.
 *
 * @since 0.1.0
 */
interface Check {

	/**
	 * Stable id, such as https.
	 *
	 * @since 0.1.0
	 */
	public function id(): string;

	/**
	 * Short name of the check, such as "Public HTTPS".
	 *
	 * @since 0.1.0
	 */
	public function label(): string;

	/**
	 * Run the check.
	 *
	 * Plain language, translatable. Inline code in message and fix goes between backticks; the
	 * screen shows it as code and never renders HTML.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> status (pass, warn or fail), message, fix (empty on pass), and
	 *                              optionally title (a heading for this result), untested (true when
	 *                              the check could not run) and details (list of title, text, code).
	 */
	public function run(): array;
}
