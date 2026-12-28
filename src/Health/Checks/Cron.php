<?php
/**
 * Check: scheduled tasks run.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Warns when WP-Cron does not run: the daily cleanup is overdue, or background tasks of the
 * wps-ai Action Scheduler group are waiting long past their time.
 *
 * @since 0.1.0
 */
final class Cron implements Check {

	/**
	 * How late a task may be before we warn, in seconds.
	 *
	 * @since 0.1.0
	 */
	const GRACE = HOUR_IN_SECONDS;

	/**
	 * Whether DISABLE_WP_CRON is on; null reads the constant.
	 *
	 * @var bool|null
	 */
	private $cron_disabled;

	/**
	 * Overdue background tasks; null asks Action Scheduler.
	 *
	 * @var int|null
	 */
	private $overdue;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param bool|null $cron_disabled Whether DISABLE_WP_CRON is on; null reads the constant.
	 * @param int|null  $overdue       Overdue background tasks; null asks Action Scheduler.
	 */
	public function __construct( ?bool $cron_disabled = null, ?int $overdue = null ) {
		$this->cron_disabled = $cron_disabled;
		$this->overdue       = $overdue;
	}

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'cron';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Scheduled tasks', 'wpswings-ai-connect' );
	}

	/**
	 * Whether DISABLE_WP_CRON is on.
	 *
	 * @since 0.1.0
	 */
	private function cron_disabled(): bool {
		if ( null !== $this->cron_disabled ) {
			return $this->cron_disabled;
		}
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	/**
	 * Background tasks of our Action Scheduler group still pending long after their time (at most 1,000 counted).
	 *
	 * @since 0.1.0
	 */
	public static function overdue_actions(): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$ids = as_get_scheduled_actions(
			array(
				'group'        => 'wps-ai',
				'status'       => 'pending',
				'date'         => gmdate( 'Y-m-d H:i:s', time() - self::GRACE ),
				'date_compare' => '<=',
				'per_page'     => 1000,
			),
			'ids'
		);
		return is_array( $ids ) ? count( $ids ) : 0;
	}

	/**
	 * Due time of the oldest scheduled event of any hook that should have run by now, or null.
	 * Like core's Site Health, so a stopped WP-Cron shows within the grace time.
	 *
	 * @since 0.1.0
	 */
	public static function oldest_due(): ?int {
		$ready = wp_get_ready_cron_jobs();
		if ( empty( $ready ) ) {
			return null;
		}
		return (int) min( array_keys( $ready ) );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$disabled = $this->cron_disabled();

		// Every site, main site or not, schedules a missing event on init (Plugin::ensure_cleanup_scheduled()),
		// so an event still missing here is being removed by something else.
		if ( false === wp_next_scheduled( 'wps_ai_daily_cleanup' ) ) {
			return array(
				'status'  => 'warn',
				'title'   => __( 'The daily cleanup is not scheduled', 'wpswings-ai-connect' ),
				'message' => __( 'The daily task that deletes old activity and expired requests is missing, so old entries are kept.', 'wpswings-ai-connect' ),
				'fix'     => __( 'The plugin adds this task again on every page load, so something is removing it. Check plugins that clean up or manage scheduled tasks, then run the checks again.', 'wpswings-ai-connect' ),
			);
		}

		$overdue = null !== $this->overdue ? $this->overdue : self::overdue_actions();
		$oldest  = self::oldest_due();
		$late    = null !== $oldest && $oldest < time() - self::GRACE;
		if ( ! $late && 0 === $overdue ) {
			return array(
				'status'  => 'pass',
				'message' => $disabled
					? __( 'WP-Cron is switched off in wp-config.php, but no scheduled task is late, so a server cron job seems to run them.', 'wpswings-ai-connect' )
					: __( 'No scheduled task is late.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}

		$message = $disabled
			? __( 'WP-Cron is switched off in wp-config.php (`DISABLE_WP_CRON`) and nothing else runs scheduled tasks.', 'wpswings-ai-connect' )
			: __( 'Scheduled tasks are not running. WP-Cron runs only when the site gets visits, and the site may not be able to reach itself to start it.', 'wpswings-ai-connect' );
		if ( $overdue > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of background tasks. */
				_n(
					'%d background task for AI requests is waiting. Bulk changes finish only while the AI keeps checking on them.',
					'%d background tasks for AI requests are waiting. Bulk changes finish only while the AI keeps checking on them.',
					$overdue,
					'wpswings-ai-connect'
				),
				$overdue
			);
		} else {
			$message .= ' ' . __( 'Old activity is not deleted, and bulk changes finish only while the AI keeps checking on them.', 'wpswings-ai-connect' );
		}

		$text = is_multisite()
			? __( 'A line for the server crontab. On a multisite network, each site\'s wp-cron.php needs loading.', 'wpswings-ai-connect' )
			: __( 'A line for the server crontab:', 'wpswings-ai-connect' );

		return array(
			'status'  => 'warn',
			'title'   => __( 'Scheduled tasks are not running', 'wpswings-ai-connect' ),
			'message' => $message,
			'fix'     => $disabled
				? __( 'Ask your host to add a server cron job that loads `wp-cron.php` every five minutes, or remove `DISABLE_WP_CRON` from wp-config.php. Then run the checks again.', 'wpswings-ai-connect' )
				: __( 'Ask your host to add a server cron job that loads `wp-cron.php` every five minutes, and to allow the site to make requests to itself. Then run the checks again.', 'wpswings-ai-connect' ),
			'details' => array(
				array(
					'title' => __( 'Server cron job', 'wpswings-ai-connect' ),
					'text'  => $text,
					'code'  => '*/5 * * * * curl -s --max-time 60 ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' > /dev/null',
				),
			),
		);
	}
}
