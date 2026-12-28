<?php
/**
 * Opt-in anonymous weekly stats (docs/ARCHITECTURE.md, section 14).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Privacy;

use WPSwings\AIConnect\Core\Services;
use WPSwings\AIConnect\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. While the telemetry setting is on, a weekly event sends activity counts per
 * result, the ids of failing Health checks and versions. Never the site URL, an install id, or
 * user, client, tool or content data.
 *
 * @since 0.1.0
 */
final class Telemetry {

	/**
	 * Address of the WPSwings stats service. Empty until the service is live, which keeps the
	 * setting hidden and nothing scheduled.
	 *
	 * @since 0.1.0
	 */
	const ENDPOINT = '';

	/**
	 * Weekly cron event (section 8).
	 *
	 * @since 0.1.0
	 */
	const HOOK = 'wps_ai_telemetry_weekly';

	/**
	 * Version of the payload.
	 *
	 * @since 0.1.0
	 */
	const SCHEMA = 1;

	/**
	 * Activity statuses counted (section 6).
	 *
	 * @since 0.1.0
	 */
	const STATUSES = array( 'ok', 'error', 'denied', 'rate_limited', 'pending', 'undone' );

	/**
	 * The plugin's own Health check ids, the only ones sent. Checks added by other plugins are
	 * left out, since their ids can name those plugins.
	 *
	 * @since 0.1.0
	 */
	const HEALTH_CHECKS = array( 'https', 'permalinks', 'rest_api', 'auth_header', 'well_known', 'mcp_self_test', 'security_plugins', 'cron', 'maintenance', 'woocommerce_version' );

	/**
	 * The stats address, or '' when there is none. Only https addresses are used.
	 *
	 * @since 0.1.0
	 */
	public static function endpoint(): string {
		/**
		 * Filters the address the anonymous weekly stats go to. Return '' to turn them off.
		 *
		 * @since 0.1.0
		 *
		 * @param string $url Stats address; only https addresses are used.
		 */
		$url = apply_filters( 'wps_ai_telemetry_endpoint', self::ENDPOINT );
		if ( ! is_string( $url ) || '' === $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return '';
		}
		return esc_url_raw( $url );
	}

	/**
	 * Whether the setting can be offered: a stats address is set.
	 *
	 * @since 0.1.0
	 */
	public static function available(): bool {
		return '' !== self::endpoint();
	}

	/**
	 * Whether stats are sent: an administrator turned them on and an address is set.
	 *
	 * @since 0.1.0
	 */
	public static function enabled(): bool {
		return self::available() && (bool) Settings::get( 'telemetry' );
	}

	/**
	 * Schedule the weekly event while enabled, remove it otherwise.
	 *
	 * @since 0.1.0
	 */
	public static function sync(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::enabled() ) {
			if ( false === $next ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::HOOK );
			}
			return;
		}
		if ( false !== $next ) {
			wp_clear_scheduled_hook( self::HOOK );
			delete_option( self::HEALTH_OPTION ); // Stats turned off: forget the remembered Health result.
		}
	}

	/**
	 * Remove the weekly event (deactivation).
	 *
	 * @since 0.1.0
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Everything that is sent, and nothing else.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function payload(): array {
		$since = gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS );
		$log   = Services::activity_log();
		$calls = array();
		foreach ( self::STATUSES as $status ) {
			$calls[ $status ] = $log->count(
				array(
					'status' => $status,
					'since'  => $since,
				)
			);
		}

		return array(
			'schema'         => self::SCHEMA,
			'plugin_version' => WPS_AI_VERSION,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'calls'          => $calls,
			'health'         => self::failing_checks(),
		);
	}

	/**
	 * The weekly cron callback.
	 *
	 * @since 0.1.0
	 */
	public static function cron(): void {
		self::send();
	}

	/**
	 * Send the stats. Reads the setting again, so turning it off stops the
	 * next send even when the event is still queued.
	 *
	 * @since 0.1.0
	 * @return bool Whether the service accepted them.
	 */
	public static function send(): bool {
		if ( ! self::enabled() ) {
			self::unschedule();
			return false;
		}

		$response = wp_safe_remote_post(
			self::endpoint(),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				// WordPress's default User-Agent carries the site URL; the stats are anonymous.
				'user-agent'  => 'WPSwings-AI-Connect/' . WPS_AI_VERSION,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => (string) wp_json_encode( self::payload() ),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 300;
	}

	/**
	 * Option holding the last Health result for the weekly stats: `{ at, failing }`.
	 *
	 * @since 0.1.0
	 */
	const HEALTH_OPTION = 'wps_ai_telemetry_health';

	/**
	 * How old the remembered Health result may be and still count, in seconds (a week and a day).
	 *
	 * @since 0.1.0
	 */
	const HEALTH_MAX_AGE = 8 * DAY_IN_SECONDS;

	/**
	 * Remember which of the plugin's own checks failed, whenever the Health results are cached.
	 *
	 * The `wps_ai_health` transient lives for 10 minutes, so the weekly job would nearly always
	 * find it empty. Hooked to `set_transient_wps_ai_health`; only while stats are on.
	 *
	 * @since 0.1.0
	 * @param mixed $health The results being cached.
	 */
	public static function remember_health( $health ): void {
		if ( ! self::enabled() || ! is_array( $health ) || ! isset( $health['checks'] ) || ! is_array( $health['checks'] ) ) {
			return;
		}
		$ids = array();
		foreach ( $health['checks'] as $check ) {
			if ( is_array( $check ) && isset( $check['id'], $check['status'] ) && 'pass' !== $check['status'] && in_array( $check['id'], self::HEALTH_CHECKS, true ) ) {
				$ids[] = (string) $check['id'];
			}
		}
		update_option(
			self::HEALTH_OPTION,
			array(
				'at'      => time(),
				'failing' => $ids,
			),
			false
		);
	}

	/**
	 * Ids of the plugin's own Health checks that did not pass in the last run, or null when the
	 * state is unknown (no run remembered, or the last one is more than HEALTH_MAX_AGE old).
	 *
	 * @since 0.1.0
	 * @return string[]|null
	 */
	private static function failing_checks(): ?array {
		$last = get_option( self::HEALTH_OPTION );
		if ( ! is_array( $last ) || ! isset( $last['at'], $last['failing'] ) || ! is_array( $last['failing'] ) ) {
			return null;
		}
		if ( time() - (int) $last['at'] > self::HEALTH_MAX_AGE ) {
			return null;
		}
		return array_values( array_intersect( array_map( 'strval', $last['failing'] ), self::HEALTH_CHECKS ) );
	}
}
