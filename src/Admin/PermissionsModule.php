<?php
/**
 * Approval rules the owner chose on the Permissions screen (docs/ARCHITECTURE.md, sections 8 and 16).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin;

use WPSwings\AIConnect\Core\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Applies wps_ai_approval_tools through the wps_ai_requires_approval filter. Loads on every request,
 * because tools also run from cron (bulk jobs) where the admin module does not load.
 *
 * @since 0.1.0
 */
final class PermissionsModule implements Module {

	/**
	 * Option with the ability names the owner sends for approval.
	 *
	 * @since 0.1.0
	 */
	const OPTION = 'wps_ai_approval_tools';

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'permissions';
	}

	/**
	 * Always loads: the rule must hold wherever a tool runs.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Add hooks only.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_filter( 'wps_ai_requires_approval', array( __CLASS__, 'requires_approval' ), 10, 2 );
	}

	/**
	 * Filter callback: a chosen ability needs approval. Never removes approval another rule asked for.
	 *
	 * @since 0.1.0
	 * @param mixed $required Whether the call needs approval so far.
	 * @param mixed $ability  Ability name.
	 */
	public static function requires_approval( $required, $ability ): bool {
		if ( true === $required ) {
			return true;
		}
		return is_string( $ability ) && in_array( $ability, self::tools(), true );
	}

	/**
	 * Ability names the owner chose.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public static function tools(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values( array_filter( $stored, 'is_string' ) );
	}

	/**
	 * Save the chosen ability names (already validated by the caller).
	 *
	 * @since 0.1.0
	 * @param string[] $names Ability names.
	 */
	public static function save( array $names ): void {
		$names = array_values( array_unique( array_filter( $names, 'is_string' ) ) );
		sort( $names );
		update_option( self::OPTION, $names, false );
	}
}
