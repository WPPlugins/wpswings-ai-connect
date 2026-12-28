<?php
/**
 * The order note snapshot type of the undo journal.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Safety\JournalType;

defined( 'ABSPATH' ) || exit;

/**
 * Captures order notes added by orders-add-note and deletes them on undo (docs/ARCHITECTURE.md,
 * section 24). The snapshot holds the order id and whether the customer sees the note: no text.
 *
 * @since 0.1.0
 */
final class OrderNoteJournal implements JournalType {

	/**
	 * {@inheritdoc}
	 *
	 * @param int $id Note id.
	 */
	public function capture( int $id ): ?array {
		$comment = $id > 0 ? get_comment( $id ) : null;
		if ( ! $comment instanceof \WP_Comment || 'order_note' !== $comment->comment_type ) {
			return null;
		}
		return array(
			'order_id'      => (int) $comment->comment_post_ID,
			'customer_note' => (bool) get_comment_meta( $id, 'is_customer_note', true ),
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $user_id User.
	 * @param int                  $id      Note id.
	 * @param bool                 $created Whether the change created it.
	 * @param array<string, mixed> $before  Snapshot before.
	 */
	public function user_may( int $user_id, int $id, bool $created, array $before = array() ): bool {
		return user_can( $user_id, 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $id      Note id.
	 * @param array<string, mixed> $current Current snapshot.
	 */
	public function check_created( int $id, array $current ) {
		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                       $id     Note id.
	 * @param array<string, mixed>|null $before Snapshot before; null for a note the call added.
	 */
	public function revert( int $id, ?array $before ) {
		if ( null !== $before ) {
			return new \WP_Error( 'order_note_not_created', (string) $id );
		}
		return wc_delete_order_note( $id ) ? true : new \WP_Error( 'order_note_delete_failed', (string) $id );
	}
}
