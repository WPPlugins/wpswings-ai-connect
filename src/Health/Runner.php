<?php
/**
 * Runs the Health checks and caches the results.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Results live in the wps_ai_health transient for ten minutes (docs/ARCHITECTURE.md, section 8).
 *
 * @since 0.1.0
 */
final class Runner {

	/**
	 * Transient holding the last results.
	 *
	 * @since 0.1.0
	 */
	const TRANSIENT = 'wps_ai_health';

	/**
	 * How long results are kept.
	 *
	 * @since 0.1.0
	 */
	const TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Statuses a check can return.
	 *
	 * @since 0.1.0
	 */
	const STATUSES = array( 'pass', 'warn', 'fail' );

	/**
	 * The checks, in the order they run.
	 *
	 * @since 0.1.0
	 * @return Check[]
	 */
	public static function checks(): array {
		$checks = array(
			new Checks\Https(),
			new Checks\Permalinks(),
			new Checks\RestApi(),
			new Checks\AuthHeader(),
			new Checks\WellKnown(),
			new Checks\McpSelfTest(),
			new Checks\SecurityPlugins(),
			new Checks\Cron(),
			new Checks\Maintenance(),
		);
		// Listed only after new AI apps were refused (WAIC-83).
		if ( Checks\DcrCapacity::applies() ) {
			$checks[] = new Checks\DcrCapacity();
		}
		// Only when WooCommerce is active and too old for the WooCommerce tools (WAIC-78).
		$woo = new Checks\WooVersion();
		if ( $woo->applies() ) {
			$checks[] = $woo;
		}
		// Only when a WPSwings plugin declared an integration (section 28, WAIC-93).
		if ( Checks\Integrations::applies() ) {
			$checks[] = new Checks\Integrations();
		}

		/**
		 * Filters the Health checks. Add-ons append objects implementing
		 * WPSwings\AIConnect\Health\Check; anything else is ignored.
		 *
		 * @since 0.1.0
		 *
		 * @param Check[] $checks Checks in the order they run.
		 */
		$filtered = apply_filters( 'wps_ai_health_checks', $checks );

		return array_values(
			array_filter(
				is_array( $filtered ) ? $filtered : $checks,
				static function ( $check ) {
					return $check instanceof Check;
				}
			)
		);
	}

	/**
	 * Cached results, or a fresh run when there are none or $refresh is true.
	 *
	 * @since 0.1.0
	 * @param bool $refresh Ignore the cache.
	 * @return array<string, mixed> run_at, passed, total and checks.
	 */
	public static function get( bool $refresh = false ): array {
		$cached = $refresh ? null : self::cached();
		return null === $cached ? self::run() : $cached;
	}

	/**
	 * The cached results, or null.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>|null run_at, passed, total and checks.
	 */
	public static function cached(): ?array {
		$cached = get_transient( self::TRANSIENT );
		if ( ! is_array( $cached ) || ! isset( $cached['run_at'], $cached['checks'] ) || ! is_array( $cached['checks'] ) ) {
			return null;
		}
		return $cached;
	}

	/**
	 * Run every check, cache and return the results.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> run_at, passed, total and checks.
	 */
	public static function run(): array {
		$results = array();
		foreach ( self::checks() as $check ) {
			$results[] = self::run_one( $check );
		}

		$passed = count(
			array_filter(
				$results,
				static function ( $result ) {
					return 'pass' === $result['status'];
				}
			)
		);

		$health = array(
			'run_at' => time(),
			'passed' => $passed,
			'total'  => count( $results ),
			'checks' => $results,
		);
		set_transient( self::TRANSIENT, $health, self::TTL );
		return $health;
	}

	/**
	 * Run one check and normalise its result; an exception becomes "could not test".
	 *
	 * @since 0.1.0
	 * @param Check $check Check.
	 * @return array<string, mixed>
	 */
	private static function run_one( Check $check ): array {
		try {
			$result = $check->run();
		} catch ( \Throwable $e ) {
			$result = array(
				'status'   => 'warn',
				'untested' => true,
				'message'  => __( 'Could not test: the check stopped with an error.', 'wpswings-ai-connect' ),
				'fix'      => __( 'Run the checks again. If this stays, another plugin may be interfering with the test.', 'wpswings-ai-connect' ),
			);
		}

		$status  = isset( $result['status'] ) && in_array( $result['status'], self::STATUSES, true ) ? $result['status'] : 'warn';
		$details = array();
		if ( isset( $result['details'] ) && is_array( $result['details'] ) ) {
			foreach ( $result['details'] as $detail ) {
				if ( is_array( $detail ) ) {
					$details[] = array(
						'title' => isset( $detail['title'] ) ? (string) $detail['title'] : '',
						'text'  => isset( $detail['text'] ) ? (string) $detail['text'] : '',
						'code'  => isset( $detail['code'] ) ? (string) $detail['code'] : '',
					);
				}
			}
		}

		return array(
			'id'       => $check->id(),
			'label'    => $check->label(),
			'title'    => isset( $result['title'] ) && '' !== $result['title'] ? (string) $result['title'] : $check->label(),
			'status'   => $status,
			'untested' => ! empty( $result['untested'] ),
			'message'  => isset( $result['message'] ) ? (string) $result['message'] : '',
			'fix'      => 'pass' === $status || ! isset( $result['fix'] ) ? '' : (string) $result['fix'],
			'details'  => 'pass' === $status ? array() : $details,
			'action'   => 'pass' !== $status && $check instanceof Fixable ? $check->action_label() : '',
		);
	}

	/**
	 * Run the fix action of one check, then run every check again.
	 *
	 * @since 0.1.0
	 * @param string $id Check id.
	 * @return array<string, mixed>|\WP_Error message (what changed) and health (fresh results), or
	 *                                        wps_ai_not_found when no listed check with that id has an action.
	 */
	public static function fix( string $id ) {
		foreach ( self::checks() as $check ) {
			if ( $check->id() === $id && $check instanceof Fixable ) {
				$message = $check->apply();
				if ( is_wp_error( $message ) ) {
					return $message;
				}
				return array(
					'message' => (string) $message,
					'health'  => self::run(),
				);
			}
		}
		return new \WP_Error( 'wps_ai_not_found', __( 'This check has no fix to run.', 'wpswings-ai-connect' ), array( 'status' => 404 ) );
	}
}
