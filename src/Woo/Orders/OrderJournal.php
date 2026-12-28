<?php
/**
 * The order snapshot type of the undo journal.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Safety\JournalType;

defined( 'ABSPATH' ) || exit;

/**
 * Captures and reverts an order's status through WooCommerce's CRUD (docs/ARCHITECTURE.md,
 * section 24). The snapshot holds the status only: no customer data.
 *
 * @since 0.1.0
 */
final class OrderJournal implements JournalType {

	/**
	 * {@inheritdoc}
	 *
	 * @param int $id Order id.
	 */
	public function capture( int $id ): ?array {
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		return array( 'status' => (string) $order->get_status() );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $user_id User.
	 * @param int                  $id      Order id.
	 * @param bool                 $created Whether the change created it (never for orders).
	 * @param array<string, mixed> $before  Snapshot before.
	 */
	public function user_may( int $user_id, int $id, bool $created, array $before = array() ): bool {
		return user_can( $user_id, 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $id      Order id.
	 * @param array<string, mixed> $current Current snapshot.
	 * @return \WP_Error The order tools never create orders, so there is nothing to undo.
	 */
	public function check_created( int $id, array $current ) {
		return new \WP_Error( 'wps_ai_invalid_input', __( 'Invalid input: the order tools never create orders.', 'wpswings-ai-connect' ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                       $id     Order id.
	 * @param array<string, mixed>|null $before Snapshot before.
	 */
	public function revert( int $id, ?array $before ) {
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order || null === $before ) {
			return new \WP_Error( 'order_missing', (string) $id );
		}
		$status = (string) $before['status'];
		$order->update_status( $status, __( 'Undone through WPSwings AI Connect.', 'wpswings-ai-connect' ), true );
		$fresh = wc_get_order( $id );
		return $fresh instanceof \WC_Order && $fresh->get_status() === $status ? true : new \WP_Error( 'order_revert_failed', (string) $id );
	}
}
