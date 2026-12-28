<?php
/**
 * MCP transport module.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

use WPSwings\AIConnect\Core\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the MCP endpoint (docs/ARCHITECTURE.md, section 5).
 *
 * @since 0.1.0
 */
final class McpModule implements Module {

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'mcp';
	}

	/**
	 * The transport always loads.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Hook the route and the REST server adjustments it needs.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( Controller::class, 'register_routes' ) );
		add_filter( 'rest_request_before_callbacks', array( Controller::class, 'allow_invalid_json' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( Controller::class, 'set_allow_header' ), 20, 3 );
		add_filter( 'rest_pre_serve_request', array( Controller::class, 'send_empty_accepted' ), 10, 3 );
		add_filter( 'rest_allowed_cors_headers', array( Controller::class, 'cors_allowed_headers' ), 10, 2 );
		add_filter( 'rest_exposed_cors_headers', array( Controller::class, 'cors_exposed_headers' ), 10, 2 );
	}
}
