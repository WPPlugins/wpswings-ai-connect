<?php
/**
 * Scripts and styles of the admin app.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin;

use WPSwings\AIConnect\Core\Brand;
use WPSwings\AIConnect\Health\Probe;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues build/admin.js and its CSS on our page only, with the boot data.
 *
 * @since 0.1.0
 */
final class Assets {

	/**
	 * Script and style handle.
	 *
	 * @since 0.1.0
	 */
	const HANDLE = 'wps-ai-admin';

	/**
	 * Hook suffix of the top-level page.
	 *
	 * @since 0.1.0
	 */
	const HOOK_SUFFIX = 'toplevel_page_' . Menu::SLUG;

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Whether the built script exists.
	 *
	 * @since 0.1.0
	 */
	public static function is_built(): bool {
		return is_readable( self::dir() . 'build/admin.asset.php' );
	}

	/**
	 * Enqueue on our page only.
	 *
	 * @since 0.1.0
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( self::HOOK_SUFFIX !== $hook_suffix || ! self::is_built() ) {
			return;
		}

		$asset = include self::dir() . 'build/admin.asset.php';
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : WPS_AI_VERSION;

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/admin.js', WPS_AI_FILE ), $deps, $ver, true );
		wp_set_script_translations( self::HANDLE, 'wpswings-ai-connect', self::dir() . 'languages' );
		wp_add_inline_script( self::HANDLE, 'window.wpsAiAdmin = ' . wp_json_encode( self::data() ) . ';', 'before' );

		if ( is_readable( self::dir() . 'build/admin.css' ) ) {
			wp_enqueue_style( self::HANDLE, plugins_url( 'build/admin.css', WPS_AI_FILE ), array( 'wp-components' ), $ver );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}

	/**
	 * Plugin directory with a trailing slash.
	 *
	 * @since 0.1.0
	 */
	private static function dir(): string {
		return plugin_dir_path( WPS_AI_FILE );
	}

	/**
	 * Boot data for the app.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		return array(
			'restBase'    => 'wps-ai/v1/admin',
			'mcpUrl'      => untrailingslashit( rest_url( 'wps-ai/v1/mcp' ) ),
			'brandName'   => Brand::name(),
			'version'     => WPS_AI_VERSION,
			'pageUrl'     => Menu::url(),
			'tabs'        => self::tabs(),
			'status'      => Status::get(),
			'probe'       => Probe::available(),
			// The Permissions screen explains the customer-data scope only where it means something.
			'woocommerce' => class_exists( 'WooCommerce' ),
		);
	}

	/**
	 * Tabs in display order. stage: next (coming in this release) or later (coming in 1.0).
	 *
	 * @since 0.1.0
	 * @return array<int, array{id: string, label: string, stage: string}>
	 */
	public static function tabs(): array {
		return array(
			array(
				'id'    => 'connect',
				'label' => __( 'Connect', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
			array(
				'id'    => 'connections',
				'label' => __( 'Connections', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
			array(
				'id'    => 'permissions',
				'label' => __( 'Permissions', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
			array(
				'id'    => 'activity',
				'label' => __( 'Activity', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
			array(
				'id'    => 'health',
				'label' => __( 'Health', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
			array(
				'id'    => 'chat',
				'label' => __( 'Chat', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
			array(
				'id'    => 'approvals',
				'label' => __( 'Approvals', 'wpswings-ai-connect' ),
				'stage' => 'next',
			),
		);
	}
}
