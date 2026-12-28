<?php
/**
 * Shared services, swappable through filters so each module plugs in its own
 * implementation without editing this file.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Core;

use WPSwings\AIConnect\Auth\Authenticator;
use WPSwings\AIConnect\Auth\FallbackAuthenticator;
use WPSwings\AIConnect\Safety\ActivityLog;
use WPSwings\AIConnect\Safety\SampleActivityLog;

defined( 'ABSPATH' ) || exit;

/**
 * Service locator: one instance of each service per request.
 */
final class Services {

	/**
	 * Resolved Authenticator.
	 *
	 * @var Authenticator|null
	 */
	private static $authenticator = null;

	/**
	 * Resolved activity log.
	 *
	 * @var ActivityLog|null
	 */
	private static $activity_log = null;

	/**
	 * The Authenticator for MCP requests (filter: wps_ai_authenticator).
	 */
	public static function authenticator(): Authenticator {
		if ( null === self::$authenticator ) {
			/**
			 * Filters the Authenticator used by the MCP route.
			 *
			 * @since 0.1.0
			 * @param Authenticator $authenticator Default: the fallback stub (cookies and Application Passwords).
			 */
			$service             = apply_filters( 'wps_ai_authenticator', new FallbackAuthenticator() );
			self::$authenticator = $service instanceof Authenticator ? $service : new FallbackAuthenticator();
		}
		return self::$authenticator;
	}

	/**
	 * The activity log (filter: wps_ai_activity_log).
	 */
	public static function activity_log(): ActivityLog {
		if ( null === self::$activity_log ) {
			/**
			 * Filters the activity log implementation.
			 *
			 * @since 0.1.0
			 * @param ActivityLog $activity_log Default: the sample stub.
			 */
			$service            = apply_filters( 'wps_ai_activity_log', new SampleActivityLog() );
			self::$activity_log = $service instanceof ActivityLog ? $service : new SampleActivityLog();
		}
		return self::$activity_log;
	}

	/**
	 * Forget resolved services. Tests only.
	 */
	public static function reset(): void {
		self::$authenticator = null;
		self::$activity_log  = null;
	}
}
