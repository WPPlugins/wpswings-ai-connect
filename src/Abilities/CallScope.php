<?php
/**
 * The caller of the tool call in progress.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities;

use WPSwings\AIConnect\Auth\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the Context the tool bridge set for the ability call in progress. Cleared after each call.
 *
 * @since 0.1.0
 */
final class CallScope {

	/**
	 * Context of the call in progress.
	 *
	 * @var Context|null
	 */
	private static $context = null;

	/**
	 * Ability the tool bridge cleared to run: approval was not needed, or an administrator gave it.
	 *
	 * @var string
	 */
	private static $cleared = '';

	/**
	 * Ability name of the call in progress.
	 *
	 * @var string
	 */
	private static $tool = '';

	/**
	 * Whether the call in progress waited for approval and runs because an administrator approved it.
	 *
	 * @var bool
	 */
	private static $approved = false;

	/**
	 * Set the Context for the call about to run. The call is not cleared to run until cleared_to_run().
	 *
	 * @since 0.1.0
	 * @since NEXT Takes the ability name of the call, and whether it runs because it was approved.
	 * @param Context $context  The caller.
	 * @param string  $tool     Ability name of the call, '' when unknown.
	 * @param bool    $approved The call waited for approval and an administrator approved it.
	 */
	public static function set( Context $context, string $tool = '', bool $approved = false ): void {
		self::$context  = $context;
		self::$cleared  = '';
		self::$tool     = $tool;
		self::$approved = $approved;
	}

	/**
	 * Mark the ability as cleared to run: the approval decision was made (section 16).
	 *
	 * @since 0.1.0
	 * @param string $ability Ability name.
	 */
	public static function cleared_to_run( string $ability ): void {
		self::$cleared = $ability;
	}

	/**
	 * Whether the tool bridge cleared this ability to run in the call in progress.
	 *
	 * @since 0.1.0
	 * @param string $ability Ability name.
	 */
	public static function is_cleared( string $ability ): bool {
		return null !== self::$context && '' !== $ability && self::$cleared === $ability;
	}

	/**
	 * The ability cleared to run, '' for none. Used to restore an outer call.
	 *
	 * @since 0.1.0
	 */
	public static function cleared(): string {
		return self::$cleared;
	}

	/**
	 * Context of the call in progress, or null outside a tool call.
	 *
	 * @since 0.1.0
	 */
	public static function get(): ?Context {
		return self::$context;
	}

	/**
	 * Ability name of the call in progress, '' outside a tool call.
	 *
	 * @since NEXT
	 */
	public static function tool(): string {
		return self::$tool;
	}

	/**
	 * Whether the call in progress waited for approval and runs because an administrator approved it.
	 * Journal entries record it, so the AI cannot undo the change (section 16).
	 *
	 * @since NEXT
	 */
	public static function approved(): bool {
		return null !== self::$context && self::$approved;
	}

	/**
	 * Clear the Context after the call.
	 *
	 * @since 0.1.0
	 */
	public static function clear(): void {
		self::$context  = null;
		self::$cleared  = '';
		self::$tool     = '';
		self::$approved = false;
	}
}
