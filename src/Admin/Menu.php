<?php
/**
 * Top-level admin menu (docs/ARCHITECTURE.md, section 13).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin;

use WPSwings\AIConnect\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * The menu page that hosts the React app.
 *
 * @since 0.1.0
 */
final class Menu {

	/**
	 * Page slug.
	 *
	 * @since 0.1.0
	 */
	const SLUG = 'wpswings-ai-connect';

	/**
	 * Menu position.
	 *
	 * @since 0.1.0
	 */
	const POSITION = 58;

	/**
	 * Logo mark for the menu, one colour so WordPress repaints it for the admin colour scheme.
	 *
	 * @since 0.1.0
	 */
	const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M2.6 14.2C5.1 7.9 14.9 7.9 17.4 14.2l-2 .8C13.5 10.3 6.5 10.3 4.6 15z"/><circle fill="black" cx="15.2" cy="5.2" r="2.1"/></svg>';

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * Register the top-level page.
	 *
	 * @since 0.1.0
	 */
	public function add_menu(): void {
		add_menu_page(
			Brand::name(),
			Brand::name(),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			'data:image/svg+xml;base64,' . base64_encode( self::ICON_SVG ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icon data URI.
			self::POSITION
		);
	}

	/**
	 * The React app mounts here.
	 *
	 * @since 0.1.0
	 */
	public function render(): void {
		echo '<div id="wps-ai-admin" class="wps-ai-admin"></div>';
		if ( ! Assets::is_built() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The admin screens are not built. Run the build, then reload this page.', 'wpswings-ai-connect' ) . '</p></div>';
		}
	}

	/**
	 * URL of a tab.
	 *
	 * @since 0.1.0
	 * @param string $tab Tab id.
	 */
	public static function url( string $tab = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		return '' === $tab ? $url : add_query_arg( 'tab', $tab, $url );
	}
}
