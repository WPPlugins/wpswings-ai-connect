<?php
/**
 * Ability wps-ai/orders-get.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * One order with its items, totals and latest notes (docs/ARCHITECTURE.md, section 24).
 *
 * @since 0.1.0
 */
final class GetOrder extends AbstractAbility {

	/**
	 * Line items returned at most.
	 */
	const MAX_ITEMS = 100;

	/**
	 * Notes returned at most (the latest).
	 */
	const MAX_NOTES = 20;

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/orders-get';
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
		return __( 'Get an order', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Get one WooCommerce order by id: status, dates, totals, line items, shipping, coupons and the latest order notes. Customer data (names, emails, phones, billing and shipping addresses, the customer\'s note and the text of order notes) needs the wps.customers scope. Read-only.', 'wpswings-ai-connect' );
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
				'id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		$string   = array( 'type' => 'string' );
		$nullable = array( 'type' => array( 'string', 'null' ) );
		$address  = array(
			'type'                 => 'object',
			'additionalProperties' => $string,
		);
		return array(
			'type'       => 'object',
			'properties' => array_merge(
				OrderItem::schema_properties(),
				array(
					'date_paid'        => $nullable,
					'date_completed'   => $nullable,
					'subtotal'         => $string,
					'discount_total'   => $string,
					'shipping_total'   => $string,
					'tax_total'        => $string,
					'total_refunded'   => $string,
					'line_items'       => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'           => array( 'type' => 'integer' ),
								'product_id'   => array( 'type' => 'integer' ),
								'variation_id' => array( 'type' => 'integer' ),
								'name'         => $string,
								'sku'          => $string,
								'quantity'     => array( 'type' => 'number' ),
								'total'        => $string,
							),
						),
					),
					'line_items_total' => array( 'type' => 'integer' ),
					'shipping_lines'   => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'method' => $string,
								'total'  => $string,
							),
						),
					),
					'coupons'          => array(
						'type'  => 'array',
						'items' => $string,
					),
					'customer_note'    => $string,
					'notes'            => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'            => array( 'type' => 'integer' ),
								'date'          => $nullable,
								'customer_note' => array( 'type' => 'boolean' ),
								'system'        => array( 'type' => 'boolean' ),
								'content'       => $string,
							),
						),
					),
					'billing'          => $address,
					'shipping'         => $address,
				)
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.read';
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
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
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
		$id       = (int) $order->get_id();
		$contacts = $this->caller_has_scope( 'wps.customers' );

		$items = array();
		$all   = $order->get_items( 'line_item' );
		foreach ( array_slice( $all, 0, self::MAX_ITEMS ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$sku     = $product instanceof \WC_Product ? (string) $product->get_sku() : '';
			$items[] = array(
				'id'           => (int) $item->get_id(),
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name'         => Untrusted::wrap( (string) $item->get_name(), 'order_item:' . $item->get_id() . '/name' ),
				'sku'          => Untrusted::wrap( $sku, 'order_item:' . $item->get_id() . '/sku' ),
				'quantity'     => $item->get_quantity(),
				'total'        => OrderItem::amount( $item->get_total() ),
			);
		}

		$shipping = array();
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			if ( $line instanceof \WC_Order_Item_Shipping ) {
				$shipping[] = array(
					'method' => (string) $line->get_method_title(),
					'total'  => OrderItem::amount( $line->get_total() ),
				);
			}
		}

		$output = array_merge(
			OrderItem::compact( $order, $contacts ),
			array(
				'date_paid'        => OrderItem::date( $order->get_date_paid() ),
				'date_completed'   => OrderItem::date( $order->get_date_completed() ),
				'subtotal'         => OrderItem::amount( $order->get_subtotal() ),
				'discount_total'   => OrderItem::amount( $order->get_discount_total() ),
				'shipping_total'   => OrderItem::amount( $order->get_shipping_total() ),
				'tax_total'        => OrderItem::amount( $order->get_total_tax() ),
				'total_refunded'   => OrderItem::amount( $order->get_total_refunded() ),
				'line_items'       => $items,
				'line_items_total' => count( $all ),
				'shipping_lines'   => $shipping,
				'coupons'          => array_map(
					static fn( $code ) => Untrusted::wrap( (string) $code, 'order:' . $id . '/coupon' ),
					array_values( $order->get_coupon_codes() )
				),
				'notes'            => self::notes( $id, $contacts ),
			)
		);
		if ( $contacts ) {
			$output['customer_note'] = Untrusted::wrap( (string) $order->get_customer_note(), 'order:' . $id . '/customer_note' );
			$output['billing']       = OrderItem::address( $order, 'billing' );
			$output['shipping']      = OrderItem::address( $order, 'shipping' );
		}
		return $output;
	}

	/**
	 * The latest notes, newest first; their text (wrapped) only with wps.customers.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $contents Whether the caller has wps.customers.
	 * @return array<int, array<string, mixed>>
	 */
	private static function notes( int $order_id, bool $contents ): array {
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order_id,
				'limit'    => self::MAX_NOTES,
				'orderby'  => 'date_created',
				'order'    => 'DESC',
			)
		);
		$out   = array();
		foreach ( (array) $notes as $note ) {
			if ( ! is_object( $note ) || ! isset( $note->id ) ) {
				continue;
			}
			$item = array(
				'id'            => (int) $note->id,
				'date'          => OrderItem::date( $note->date_created ?? null ),
				'customer_note' => ! empty( $note->customer_note ),
				'system'        => 'system' === ( $note->added_by ?? '' ),
			);
			if ( $contents ) {
				$item['content'] = Untrusted::wrap( wp_strip_all_tags( (string) ( $note->content ?? '' ) ), 'order_note:' . (int) $note->id . '/content' );
			}
			$out[] = $item;
		}
		return $out;
	}
}
