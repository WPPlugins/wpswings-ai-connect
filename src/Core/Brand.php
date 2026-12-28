<?php
/**
 * The plugin's display name, read from config/name.json.
 *
 * Every user-facing name (menu label, screen titles, consent screen, MCP serverInfo
 * title) comes from here, so a rename is one config edit and a rebuild.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Display name lookup.
 */
final class Brand {

	/**
	 * Fallback when the config file is missing or invalid.
	 */
	const DEFAULT_NAME = 'WPSwings AI Connect';

	/**
	 * Cached name.
	 *
	 * @var string|null
	 */
	private static $name = null;

	/**
	 * Display name (filter: wps_ai_brand_name).
	 */
	public static function name(): string {
		if ( null === self::$name ) {
			$name = self::DEFAULT_NAME;
			$file = dirname( __DIR__, 2 ) . '/config/name.json';
			if ( is_readable( $file ) ) {
				$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
				if ( is_array( $data ) && isset( $data['name'] ) && is_string( $data['name'] ) && '' !== $data['name'] ) {
					$name = $data['name'];
				}
			}
			/**
			 * Filters the plugin's display name.
			 *
			 * @since 0.1.0
			 * @param string $name Name from config/name.json, or the default.
			 */
			self::$name = (string) apply_filters( 'wps_ai_brand_name', $name );
		}
		return self::$name;
	}
}
