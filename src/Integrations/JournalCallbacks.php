<?php
/**
 * An integration's undo snapshot type, built from its callables.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Integrations;

use WPSwings\AIConnect\Safety\JournalType;

defined( 'ABSPATH' ) || exit;

/**
 * Adapts the callables an integration passes to Api::register_journal_type() to
 * Safety\JournalType (docs/ARCHITECTURE.md, sections 17 and 28). A permission check that throws or
 * does not return true means "no"; a check or revert that throws or returns anything but true or a
 * WP_Error is an error, never a success. A capture that throws is passed on: reading it as "the
 * object does not exist" would record a wrong change.
 *
 * @since NEXT
 */
final class JournalCallbacks implements JournalType {

	/**
	 * The callables an integration must pass.
	 */
	const KEYS = array( 'capture', 'user_may', 'check_created', 'revert' );

	/**
	 * The callables by key.
	 *
	 * @var array<string, callable>
	 */
	private $callbacks;

	/**
	 * Keep the callables.
	 *
	 * @since NEXT
	 * @param array<string, callable> $callbacks One callable for each of KEYS.
	 */
	public function __construct( array $callbacks ) {
		$this->callbacks = $callbacks;
	}

	/**
	 * Whether every key is a callable.
	 *
	 * @since NEXT
	 * @param array<mixed> $callbacks Candidate callables.
	 */
	public static function valid( array $callbacks ): bool {
		foreach ( self::KEYS as $key ) {
			if ( ! isset( $callbacks[ $key ] ) || ! is_callable( $callbacks[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Snapshot of one object, or null when it does not exist.
	 *
	 * @since NEXT
	 * @param int $id Object id.
	 * @return array<string, mixed>|null
	 */
	public function capture( int $id ): ?array {
		$snapshot = call_user_func( $this->callbacks['capture'], $id );
		return is_array( $snapshot ) ? $snapshot : null;
	}

	/**
	 * Whether the user may revert the change to one object now.
	 *
	 * @since NEXT
	 * @param int                  $user_id User.
	 * @param int                  $id      Object id.
	 * @param bool                 $created Whether the change created the object.
	 * @param array<string, mixed> $before  Snapshot before; empty when the change created it.
	 */
	public function user_may( int $user_id, int $id, bool $created, array $before = array() ): bool {
		try {
			return true === call_user_func( $this->callbacks['user_may'], $user_id, $id, $created, $before );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Extra rules for undoing a create.
	 *
	 * @since NEXT
	 * @param int                  $id      Object id.
	 * @param array<string, mixed> $current Current snapshot.
	 * @return true|\WP_Error
	 */
	public function check_created( int $id, array $current ) {
		return $this->run( 'check_created', array( $id, $current ) );
	}

	/**
	 * Put the object back as it was; $before is null when the change created it.
	 *
	 * @since NEXT
	 * @param int                       $id     Object id.
	 * @param array<string, mixed>|null $before Snapshot before.
	 * @return true|\WP_Error
	 */
	public function revert( int $id, ?array $before ) {
		return $this->run( 'revert', array( $id, $before ) );
	}

	/**
	 * Call check_created or revert: true, its WP_Error, or a WP_Error for anything else. The journal
	 * keeps these details in the PHP error log and shows the user its own message (section 17).
	 *
	 * @param string       $key  Callable key.
	 * @param array<mixed> $args Arguments.
	 * @return true|\WP_Error
	 */
	private function run( string $key, array $args ) {
		try {
			$result = call_user_func_array( $this->callbacks[ $key ], $args );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'integration_threw', $key . ': ' . get_class( $e ) . ': ' . $e->getMessage() );
		}
		if ( true === $result || $result instanceof \WP_Error ) {
			return $result;
		}
		return new \WP_Error( 'integration_bad_result', $key . ' returned ' . gettype( $result ) . ', not true or a WP_Error' );
	}
}
