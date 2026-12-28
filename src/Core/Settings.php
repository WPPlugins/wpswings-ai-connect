<?php
/**
 * Plugin settings stored in the wps_ai_settings option (docs/ARCHITECTURE.md, section 8).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Core;

use WPSwings\AIConnect\Integrations\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Reads settings merged over defaults and writes them sanitized.
 *
 * @since 0.1.0
 */
final class Settings {

	/**
	 * Option name.
	 *
	 * @since 0.1.0
	 */
	const OPTION = 'wps_ai_settings';

	/**
	 * Tool group ids (docs/ARCHITECTURE.md, section 10.4).
	 *
	 * @since 0.1.0
	 */
	const TOOL_GROUPS = array( 'site', 'content', 'media', 'taxonomy', 'comments', 'users', 'extensions', 'settings', 'woocommerce' );

	/**
	 * A WPSwings plugin integration's group id: the integration id, or `<id>-<word>` (section 28).
	 *
	 * @since NEXT
	 */
	const INTEGRATION_GROUP_PATTERN = '/^[a-z][a-z0-9]{1,19}(?:-[a-z0-9]{1,20})?$/';

	/**
	 * Default values.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'delete_data'           => false,
			'rate_limit_per_minute' => 60,
			'retention_days'        => 90,
			'tool_groups'           => array_fill_keys( self::TOOL_GROUPS, true ),
			'telemetry'             => false,
			'approval_expiry_hours' => 48,
		);
	}

	/**
	 * One setting, from the stored option merged over the defaults.
	 *
	 * @since 0.1.0
	 * @param string $key Setting key.
	 * @return mixed The value, or null for an unknown key.
	 */
	public static function get( string $key ) {
		$settings = self::all();
		return array_key_exists( $key, $settings ) ? $settings[ $key ] : null;
	}

	/**
	 * Save settings. Unknown keys are ignored; every value is sanitized.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $values Settings to change.
	 */
	public static function update( array $values ): bool {
		$settings = self::all();
		foreach ( array( 'delete_data', 'rate_limit_per_minute', 'retention_days', 'telemetry', 'approval_expiry_hours' ) as $key ) {
			if ( array_key_exists( $key, $values ) ) {
				$settings[ $key ] = $values[ $key ];
			}
		}
		if ( isset( $values['tool_groups'] ) && is_array( $values['tool_groups'] ) ) {
			foreach ( $values['tool_groups'] as $group => $enabled ) {
				// A new switch is this plugin's group or one an active integration declares (section 28).
				if ( in_array( $group, self::TOOL_GROUPS, true ) || null !== Registry::group_owner( (string) $group ) ) {
					$settings['tool_groups'][ $group ] = $enabled;
				}
			}
		}
		return update_option( self::OPTION, self::sanitize( $settings ), true );
	}

	/**
	 * Every setting: the stored option over the defaults, sanitized, so values written
	 * outside update() (WP-CLI, migrations) are safe too.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	private static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Known keys only, each value validated; anything invalid falls back to its default.
	 *
	 * @since 0.1.0
	 * @param array<mixed> $raw Raw settings.
	 * @return array<string, mixed>
	 */
	private static function sanitize( array $raw ): array {
		$defaults = self::defaults();
		$settings = $defaults;

		foreach ( array( 'delete_data', 'telemetry' ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$settings[ $key ] = wp_validate_boolean( $raw[ $key ] );
			}
		}
		$settings['rate_limit_per_minute'] = self::clamp( $raw['rate_limit_per_minute'] ?? null, 1, 600, $defaults['rate_limit_per_minute'] );
		$settings['retention_days']        = self::clamp( $raw['retention_days'] ?? null, 1, 365, $defaults['retention_days'] );
		$settings['approval_expiry_hours'] = self::clamp( $raw['approval_expiry_hours'] ?? null, 1, 720, $defaults['approval_expiry_hours'] );

		if ( isset( $raw['tool_groups'] ) && is_array( $raw['tool_groups'] ) ) {
			foreach ( $raw['tool_groups'] as $group => $enabled ) {
				// An integration group's saved switch is kept while its plugin is inactive, so it applies
				// again when the plugin comes back (section 28).
				if ( in_array( $group, self::TOOL_GROUPS, true ) || ( is_string( $group ) && 1 === preg_match( self::INTEGRATION_GROUP_PATTERN, $group ) ) ) {
					$settings['tool_groups'][ $group ] = wp_validate_boolean( $enabled );
				}
			}
		}
		return $settings;
	}

	/**
	 * Integer clamped to a range; the default when the value is not numeric.
	 *
	 * @since 0.1.0
	 * @param mixed $value    Raw value.
	 * @param int   $min      Lowest allowed.
	 * @param int   $max      Highest allowed.
	 * @param int   $fallback Used when the value is not numeric.
	 */
	private static function clamp( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $value ) );
	}
}
