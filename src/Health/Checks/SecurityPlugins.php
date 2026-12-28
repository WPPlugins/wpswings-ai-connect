<?php
/**
 * Check: security plugins that can block AI requests.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Warns when a security plugin that often limits REST requests is active.
 *
 * @since 0.1.0
 */
final class SecurityPlugins implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'security_plugins';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Security plugins', 'wpswings-ai-connect' );
	}

	/**
	 * Known plugins: file => name and what to change.
	 *
	 * @since 0.1.0
	 * @return array<string, array{name: string, fix: string}>
	 */
	public static function known(): array {
		return array(
			'wordfence/wordfence.php'                   => array(
				'name' => 'Wordfence',
				'fix'  => __( 'In Wordfence › Firewall › Rate limiting, allow `/wp-json/wps-ai/` and `/.well-known/`.', 'wpswings-ai-connect' ),
			),
			'better-wp-security/better-wp-security.php' => array(
				'name' => 'Solid Security',
				'fix'  => __( 'In Solid Security › Settings › Advanced › WordPress Tweaks, keep REST API access at Default and allow `/wp-json/wps-ai/` and `/.well-known/`.', 'wpswings-ai-connect' ),
			),
			'sucuri-scanner/sucuri.php'                 => array(
				'name' => 'Sucuri',
				'fix'  => __( 'In the Sucuri firewall dashboard, add `/wp-json/wps-ai/` and `/.well-known/` to the allowed paths.', 'wpswings-ai-connect' ),
			),
			'all-in-one-wp-security-and-firewall/wp-security.php' => array(
				'name' => 'All-In-One Security',
				'fix'  => __( 'In WP Security › Firewall, allow `/wp-json/wps-ai/` and `/.well-known/`, and do not block REST requests from visitors who are not logged in.', 'wpswings-ai-connect' ),
			),
		);
	}

	/**
	 * Known security plugins that are active, by file.
	 *
	 * @since 0.1.0
	 * @return array<string, array{name: string, fix: string}>
	 */
	public static function active(): array {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return array_filter(
			self::known(),
			static function ( $file ) {
				return is_plugin_active( $file );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$active = self::active();
		if ( ! $active ) {
			return array(
				'status'  => 'pass',
				'title'   => __( 'No security plugin blocking AI requests', 'wpswings-ai-connect' ),
				'message' => __( 'None of the security plugins known to limit AI requests is active.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}
		$names = wp_list_pluck( $active, 'name' );
		$fixes = wp_list_pluck( $active, 'fix' );
		return array(
			'status'  => 'warn',
			'title'   => __( 'A security plugin may block AI requests', 'wpswings-ai-connect' ),
			'message' => sprintf(
				/* translators: %s: plugin names, such as "Wordfence". */
				_n(
					'%s is active and can refuse requests from AI clients, such as sign-in discovery from Claude.ai and ChatGPT.',
					'%s are active and can refuse requests from AI clients, such as sign-in discovery from Claude.ai and ChatGPT.',
					count( $names ),
					'wpswings-ai-connect'
				),
				wp_sprintf( '%l', array_values( $names ) )
			),
			'fix'     => implode( ' ', $fixes ) . ' ' . __( 'Then run the checks again.', 'wpswings-ai-connect' ),
		);
	}
}
