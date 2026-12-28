<?php
/**
 * Ability wps-ai/orders-update-status.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Change an order's status, as in wp-admin (docs/ARCHITECTURE.md, section 24).
 *
 * @since 0.1.0
 */
final class UpdateOrderStatus extends AbstractAbility {

	/**
	 * Longest note sent with the change.
	 */
	const MAX_NOTE = 1000;

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/orders-update-status';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'woocommerce';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Change an order\'s status', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Change a WooCommerce order\'s status, e.g. to completed or cancelled, with an optional private note. WooCommerce then does what it does in wp-admin: emails the customer, reduces or restores stock. It cannot refund (no refunded status); confirm cancellations with the user first.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function category(): string {
		return 'wps-ai-woocommerce';
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'status' => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'The new status without the wc- prefix, e.g. completed.', 'wpswings-ai-connect' ),
				),
				'note'   => array(
					'type'        => 'string',
					'maxLength'   => self::MAX_NOTE,
					'description' => __( 'Private note added with the change (plain text).', 'wpswings-ai-connect' ),
				),
			),
			'required'             => array( 'id', 'status' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'              => array( 'type' => 'integer' ),
				'status'          => array( 'type' => 'string' ),
				'previous_status' => array( 'type' => 'string' ),
				'changed'         => array( 'type' => 'boolean' ),
				'summary'         => array( 'type' => 'string' ),
				'undo_id'         => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.write';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capability(): string {
		return 'edit_shop_orders';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => true,
			'idempotent'  => true,
		);
	}

	/**
	 * Every call waits for an administrator's approval (section 16, WAIC-47): a status change can email the customer and change stock.
	 *
	 * @since 0.1.0
	 */
	public function requires_approval(): bool {
		return true;
	}

	/**
	 * The order, its status now and the new one, and the note (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$order = wc_get_order( $id );
		$to    = wc_get_order_status_name( isset( $input['status'] ) ? (string) $input['status'] : '' );
		if ( $order instanceof \WC_Order ) {
			/* translators: 1: order id, 2: status now, 3: new status. */
			$summary = sprintf( __( 'Change order %1$d from %2$s to %3$s', 'wpswings-ai-connect' ), $id, wc_get_order_status_name( $order->get_status() ), $to );
		} else {
			/* translators: 1: order id, 2: new status. */
			$summary = sprintf( __( 'Change order %1$d to %2$s', 'wpswings-ai-connect' ), $id, $to );
		}
		if ( isset( $input['note'] ) && '' !== trim( (string) $input['note'] ) ) {
			/* translators: 1: the summary above, 2: quoted note. */
			$summary = sprintf( __( '%1$s, with the private note %2$s', 'wpswings-ai-connect' ), $summary, ApprovalSummary::quote( (string) $input['note'] ) );
		}
		return $summary;
	}

	/**
	 * The order as it was when the call was stored (section 16): a customer who pays while a
	 * cancellation waits makes the approved cancellation fail instead of cancelling a paid order.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_fingerprint( array $input ): string {
		return OrderItem::fingerprint( isset( $input['id'] ) ? (int) $input['id'] : 0 );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$order = OrderItem::find( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$id      = (int) $order->get_id();
		$current = (string) $order->get_status();
		$target  = (string) preg_replace( '/^wc-/', '', (string) ( $input['status'] ?? '' ) );

		$allowed = array_values( array_diff( OrderItem::statuses(), OrderItem::LOCKED ) );
		if ( ! in_array( $target, $allowed, true ) ) {
			return OrderItem::unknown_status( $target, $allowed );
		}
		if ( in_array( $current, OrderItem::LOCKED, true ) ) {
			return ContentItem::invalid(
				/* translators: 1: order id, 2: order status. */
				sprintf( __( 'order %1$d is %2$s, which this tool does not change.', 'wpswings-ai-connect' ), $id, $current ),
				__( 'change it in wp-admin under WooCommerce, Orders.', 'wpswings-ai-connect' )
			);
		}

		if ( $current === $target ) {
			return array(
				'id'              => $id,
				'status'          => $current,
				'previous_status' => $current,
				'changed'         => false,
				/* translators: 1: order id, 2: order status. */
				'summary'         => sprintf( __( 'Order %1$d was already %2$s', 'wpswings-ai-connect' ), $id, $current ),
			);
		}

		$before = Journal::capture( 'order', $id );
		$note   = isset( $input['note'] ) ? sanitize_textarea_field( (string) $input['note'] ) : '';
		$order->update_status( $target, $note, true );

		$fresh = wc_get_order( $id );
		if ( ! $fresh instanceof \WC_Order || $fresh->get_status() !== $target ) {
			return ContentItem::failed( new \WP_Error( 'order_status_failed', $id . ': ' . $current . ' -> ' . $target ), $this->name() );
		}

		/* translators: 1: order id, 2: old status, 3: new status. */
		$summary = sprintf( __( 'Changed order %1$d from %2$s to %3$s', 'wpswings-ai-connect' ), $id, $current, $target );
		$undo    = $this->journal( $summary, array( Journal::change( 'order', $id, $before ) ) );

		$output = array(
			'id'              => $id,
			'status'          => $target,
			'previous_status' => $current,
			'changed'         => true,
			'summary'         => $summary,
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}
}
