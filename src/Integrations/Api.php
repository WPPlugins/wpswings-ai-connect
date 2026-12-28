<?php
/**
 * The public API for WPSwings plugin integrations.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Integrations;

use WPSwings\AIConnect\Abilities\CallScope;
use WPSwings\AIConnect\Safety\Journal;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * The only class of this plugin an integration may call (docs/ARCHITECTURE.md, section 28). Stable
 * within a major version of the Integration API.
 *
 * @since NEXT
 */
final class Api {

	/**
	 * The Integration API version, `<major>.<minor>`.
	 */
	const VERSION = '1.0';

	/**
	 * The object part of a journal type name `<integration id>.<object>`.
	 */
	const OBJECT_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

	/**
	 * Longest journal type name: the journal's object_type column is varchar(20) (section 17).
	 */
	const TYPE_MAX_LENGTH = 20;

	/**
	 * Built-in journal types an integration may capture and record: the ones Journal::capture() and
	 * Journal::change() handle. Settings have their own snapshot functions and stay out.
	 */
	const BUILT_IN_TYPES = array( 'post', 'term', 'comment' );

	/**
	 * An integration tool's name: wpswings-<integration id>/ (section 28).
	 */
	const TOOL_PATTERN = '#^wpswings-([a-z][a-z0-9]{1,19})/#';

	/**
	 * Journal types registered through this class.
	 *
	 * @var array<string, true>
	 */
	private static $journal_types = array();

	/**
	 * Wrap text a user, customer or third party wrote, so the AI reads it as data (section 10.8).
	 *
	 * @since NEXT
	 * @param string $text   The text.
	 * @param string $source Where it came from: `<id>.<object type>:<id>/<field>`, e.g. points.log:12/note.
	 * @return string The wrapped text; '' for empty text.
	 */
	public static function untrusted( string $text, string $source ): string {
		return Untrusted::wrap( $text, $source );
	}

	/**
	 * Whether the current tool call's connection has the scope, e.g. to leave customer fields out
	 * without `wps.customers`. An approved call that runs later answers for the original connection.
	 *
	 * @since NEXT
	 * @param string $scope Scope, e.g. wps.customers.
	 * @return bool False outside a tool call.
	 */
	public static function has_scope( string $scope ): bool {
		$context = CallScope::get();
		return null !== $context && $context->has_scope( $scope );
	}

	/**
	 * Snapshot of one object before the tool changes it, as Journal::capture() (section 17).
	 *
	 * @since NEXT
	 * @param string $type The integration's own journal type (`<id>.<object>`) or a built-in one
	 *                     (post, term, comment, user).
	 * @param int    $id   Object id.
	 * @return array<string, mixed>|null Null outside a tool call, for a type this tool may not use,
	 *                                   and when the object does not exist.
	 */
	public static function capture( string $type, int $id ): ?array {
		if ( null === CallScope::get() || ! self::may_use_type( $type ) ) {
			return null;
		}
		return Journal::capture( $type, $id );
	}

	/**
	 * Record the current tool call's changes so they can be undone (section 17). Call it after the
	 * write, with the snapshots taken by capture() before it.
	 *
	 * @since NEXT
	 * @param string                           $summary What the call did, in one line.
	 * @param array<int, array<string, mixed>> $changes Each `array( 'type' => string, 'id' => int,
	 *                                                  'before' => ?array )`; `before` is null when
	 *                                                  the call created the object. Entries that are
	 *                                                  malformed or of a type this tool may not use
	 *                                                  are dropped.
	 * @return string The undo_id the tool puts in its output; '' outside a tool call or when nothing
	 *                changed.
	 */
	public static function record( string $summary, array $changes ): string {
		$context = CallScope::get();
		if ( null === $context ) {
			return '';
		}
		$built = array();
		foreach ( $changes as $change ) {
			if ( ! is_array( $change ) || ! isset( $change['type'], $change['id'] ) || ! is_string( $change['type'] ) || ! is_int( $change['id'] ) ) {
				continue;
			}
			$before = array_key_exists( 'before', $change ) ? $change['before'] : null;
			if ( null !== $before && ! is_array( $before ) ) {
				continue;
			}
			if ( ! self::may_use_type( $change['type'] ) ) {
				continue;
			}
			$built[] = Journal::change( $change['type'], $change['id'], $before );
		}
		if ( array() === $built ) {
			return '';
		}
		return Journal::record( CallScope::tool(), $summary, $built, $context );
	}

	/**
	 * Add an undo snapshot type (section 17) named `<integration id>.<object>`, for example
	 * `points.balance`. The integration must have been kept by the Registry.
	 *
	 * @since NEXT
	 * @param string                  $type      Type name.
	 * @param array<string, callable> $callbacks `capture`, `user_may`, `check_created` and `revert`,
	 *                                           with the signatures of Safety\JournalType.
	 * @return bool False when the name is invalid, longer than 20 characters or taken, or a callable is missing.
	 */
	public static function register_journal_type( string $type, array $callbacks ): bool {
		if ( isset( self::$journal_types[ $type ] ) || ! self::valid_type( $type ) || ! JournalCallbacks::valid( $callbacks ) ) {
			return false;
		}
		Journal::register_type( $type, new JournalCallbacks( $callbacks ) );
		self::$journal_types[ $type ] = true;
		return true;
	}

	/**
	 * Forget the journal types registered here (tests only; the journal keeps its own list).
	 *
	 * @since NEXT
	 */
	public static function reset(): void {
		self::$journal_types = array();
	}

	/**
	 * Whether the tool in progress may capture and record a journal type: a built-in one, or one
	 * registered here for the integration the tool belongs to, so one integration never records
	 * changes under another's type.
	 *
	 * @param string $type Journal type.
	 */
	private static function may_use_type( string $type ): bool {
		if ( in_array( $type, self::BUILT_IN_TYPES, true ) ) {
			return true;
		}
		if ( ! isset( self::$journal_types[ $type ] ) || 1 !== preg_match( self::TOOL_PATTERN, CallScope::tool(), $match ) ) {
			return false;
		}
		return 0 === strpos( $type, $match[1] . '.' );
	}

	/**
	 * Whether a journal type name is `<kept integration id>.<object>`.
	 *
	 * @param string $type Type name.
	 */
	private static function valid_type( string $type ): bool {
		if ( strlen( $type ) > self::TYPE_MAX_LENGTH ) {
			return false;
		}
		$parts = explode( '.', $type );
		if ( 2 !== count( $parts ) || 1 !== preg_match( self::OBJECT_PATTERN, $parts[1] ) ) {
			return false;
		}
		return null !== Registry::get( $parts[0] );
	}
}
