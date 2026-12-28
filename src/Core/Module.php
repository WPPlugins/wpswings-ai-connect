<?php
/**
 * Contract for a plugin module (MCP transport, OAuth, admin screens, WooCommerce, add-ons).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A module is loaded by ModuleRegistry: should_load() first, then register().
 *
 * @since 0.1.0
 */
interface Module {

	/**
	 * Stable id, e.g. 'mcp', 'auth', 'admin', 'health', 'woo'.
	 *
	 * @since 0.1.0
	 */
	public function id(): string;

	/**
	 * False to skip loading (e.g. WooCommerce not active). Called before register().
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool;

	/**
	 * Add hooks only. No database writes, no remote calls, no output.
	 *
	 * @since 0.1.0
	 */
	public function register(): void;
}
