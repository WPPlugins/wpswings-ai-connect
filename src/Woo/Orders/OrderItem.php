<?php
/**
 * Shared order helpers for the order tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Safety\Fingerprint;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Finds orders and turns them into tool output (docs/ARCHITECTURE.md, section 24). Everything goes
 * through WooCommerce's CRUD, so it works with order storage in custom tables (HPOS) and in posts.
 *
 * @since 0.1.0
 */
final class OrderItem {

	/**
	 * Statuses the tools never move an order to or from: refunds are WAIC-59, checkout drafts belong
	 * to the block checkout, and trashed orders are restored in wp-admin.
	 */
	const LOCKED = array( 'refunded', 'checkout-draft', 'trash' );

	/**
	 * Billing address fields (customer data: wps.customers only).
	 */
	const BILLING = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' );

	/**
	 * Shipping address fields (customer data: wps.customers only).
	 */
	const SHIPPING = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' );

	/**
	 * The store's registered order statuses, without the wc- prefix.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public static function statuses(): array {
		return array_map(
			static fn( $status ) => (string) preg_replace( '/^wc-/', '', (string) $status ),
			array_keys( wc_get_order_statuses() )
		);
	}

	/**
	 * An unknown status, with the store's statuses in the fix.
	 *
	 * @since 0.1.0
	 * @param string   $status  What the AI passed.
	 * @param string[] $allowed Statuses it may pass instead.
	 */
	public static function unknown_status( string $status, array $allowed ): \WP_Error {
		return new \WP_Error(
			'wps_ai_invalid_input',
			/* translators: %s: order status. */
			sprintf( __( 'Invalid input: "%s" is not an order status you can use here.', 'wpswings-ai-connect' ), $status ),
			array(
				'status' => 400,
				/* translators: %s: comma-separated order statuses. */
				'fix'    => sprintf( __( 'use one of: %s.', 'wpswings-ai-connect' ), implode( ', ', $allowed ) ),
			)
		);
	}

	/**
	 * An order the user can see: not a refund and not in the trash. Anything else is not found,
	 * so nothing is revealed (section 10.7).
	 *
	 * @since 0.1.0
	 * @param int $id Order id.
	 * @return \WC_Order|\WP_Error
	 */
	public static function find( int $id ) {
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof \WC_Order || 'trash' === $order->get_status() || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: order id. */
				sprintf( __( 'Not found: there is no order %d you can see.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'find orders with wps-ai/orders-search.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $order;
	}

	/**
	 * A fingerprint of an order for approvals (section 16): status, totals, payment and items. A
	 * payment or refund while a request waits changes it. "missing" when there is no such order.
	 *
	 * @since 0.1.0
	 * @param int $id Order id.
	 */
	public static function fingerprint( int $id ): string {
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return 'missing';
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[] = array( $item->get_id(), $item->get_product_id(), $item->get_variation_id(), $item->get_quantity(), $item->get_total() );
			}
		}
		$paid = $order->get_date_paid();
		return Fingerprint::hash(
			array(
				$order->get_status(),
				$order->get_total(),
				$order->get_currency(),
				$order->get_total_refunded(),
				null !== $paid ? $paid->getTimestamp() : 0,
				$order->get_transaction_id(),
				$order->get_payment_method(),
				$order->get_customer_id(),
				$items,
			)
		);
	}

	/**
	 * A WooCommerce date in ISO 8601 with the site's offset, or null.
	 *
	 * @since 0.1.0
	 * @param \WC_DateTime|null $date Date.
	 */
	public static function date( $date ): ?string {
		if ( ! $date instanceof \DateTimeInterface ) {
			return null;
		}
		return ( new \DateTimeImmutable( '@' . $date->getTimestamp() ) )->setTimezone( wp_timezone() )->format( DATE_ATOM );
	}

	/**
	 * Compact search item; the customer's name and email only with wps.customers.
	 *
	 * @since 0.1.0
	 * @param \WC_Order $order    Order.
	 * @param bool      $contacts Whether the caller has wps.customers.
	 * @return array<string, mixed>
	 */
	public static function compact( \WC_Order $order, bool $contacts ): array {
		$id   = (int) $order->get_id();
		$item = array(
			'id'                   => $id,
			'number'               => (string) $order->get_order_number(),
			'status'               => (string) $order->get_status(),
			'date_created'         => self::date( $order->get_date_created() ),
			'total'                => self::amount( $order->get_total() ),
			'currency'             => (string) $order->get_currency(),
			'items_count'          => (int) $order->get_item_count(),
			'payment_method_title' => (string) $order->get_payment_method_title(),
			'customer_id'          => (int) $order->get_customer_id(),
			'edit_link'            => (string) $order->get_edit_order_url(),
		);
		if ( $contacts ) {
			$item['customer'] = array(
				'name'  => Untrusted::wrap( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ), 'order:' . $id . '/billing_name' ),
				'email' => Untrusted::wrap( (string) $order->get_billing_email(), 'order:' . $id . '/billing_email' ),
			);
		}
		return $item;
	}

	/**
	 * One address of the order, every value wrapped (customer data: wps.customers only).
	 *
	 * @since 0.1.0
	 * @param \WC_Order $order Order.
	 * @param string    $type  billing or shipping.
	 * @return array<string, string>
	 */
	public static function address( \WC_Order $order, string $type ): array {
		$id      = (int) $order->get_id();
		$address = (array) $order->get_address( $type );
		$out     = array();
		foreach ( 'billing' === $type ? self::BILLING : self::SHIPPING as $field ) {
			$value         = isset( $address[ $field ] ) ? (string) $address[ $field ] : '';
			$out[ $field ] = Untrusted::wrap( $value, 'order:' . $id . '/' . $type . '_' . $field );
		}
		return $out;
	}

	/**
	 * Output schema of the compact item.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function schema_properties(): array {
		$nullable = array( 'type' => array( 'string', 'null' ) );
		return array(
			'id'                   => array( 'type' => 'integer' ),
			'number'               => array( 'type' => 'string' ),
			'status'               => array( 'type' => 'string' ),
			'date_created'         => $nullable,
			'total'                => array( 'type' => 'string' ),
			'currency'             => array( 'type' => 'string' ),
			'items_count'          => array( 'type' => 'integer' ),
			'payment_method_title' => array( 'type' => 'string' ),
			'customer_id'          => array( 'type' => 'integer' ),
			'edit_link'            => array( 'type' => 'string' ),
			'customer'             => array(
				'type'       => 'object',
				'properties' => array(
					'name'  => array( 'type' => 'string' ),
					'email' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * An amount as a string with the store's number of decimals, e.g. "5.00" (from WAIC-75).
	 *
	 * @since 0.1.0
	 * @param mixed $value Amount from WooCommerce (string or number).
	 */
	public static function amount( $value ): string {
		return wc_format_decimal( is_numeric( $value ) ? (string) $value : '0', wc_get_price_decimals() );
	}
}
