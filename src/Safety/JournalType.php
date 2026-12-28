<?php
/**
 * Snapshot type added to the undo journal by a module.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * How the journal captures, checks and reverts one add-on object type (docs/ARCHITECTURE.md,
 * section 17). Register with Journal::register_type().
 *
 * @since 0.1.0
 */
interface JournalType {

	/**
	 * Snapshot of one object, or null when it does not exist.
	 *
	 * @since 0.1.0
	 * @param int $id Object id.
	 * @return array<string, mixed>|null
	 */
	public function capture( int $id ): ?array;

	/**
	 * Whether the user may revert the change to one object now, including putting back the
	 * fields of $before (e.g. a published status needs the right to publish).
	 *
	 * @since 0.1.0
	 * @param int                  $user_id User.
	 * @param int                  $id      Object id.
	 * @param bool                 $created Whether the change created the object.
	 * @param array<string, mixed> $before  Snapshot before; empty when the change created it.
	 */
	public function user_may( int $user_id, int $id, bool $created, array $before = array() ): bool;

	/**
	 * Extra rules for undoing a create.
	 *
	 * @since 0.1.0
	 * @param int                  $id      Object id.
	 * @param array<string, mixed> $current Current snapshot.
	 * @return true|\WP_Error
	 */
	public function check_created( int $id, array $current );

	/**
	 * Put the object back as it was; $before is null when the change created it.
	 *
	 * @since 0.1.0
	 * @param int                       $id     Object id.
	 * @param array<string, mixed>|null $before Snapshot before.
	 * @return true|\WP_Error
	 */
	public function revert( int $id, ?array $before );
}
