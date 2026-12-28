<?php
/**
 * Ability wps-ai/orders-search.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;

defined( 'ABSPATH' ) || exit;

/**
 * Find orders by status, customer and date (docs/ARCHITECTURE.md, section 24).
 *
 * @since 0.1.0
 */
final class SearchOrders extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/orders-search';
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
		return __( 'Search orders', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Find WooCommerce orders by status, customer id or creation date, newest first, with their number, total and item count. Customer names and emails, and the text search, need the wps.customers scope. Read-only: use wps-ai/orders-get for one order\'s details.', 'wpswings-ai-connect' );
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
				'status'      => array(
					'type'        => 'string',
					'description' => __( 'An order status without the wc- prefix, e.g. processing; default any.', 'wpswings-ai-connect' ),
				),
				'customer_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'after'       => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Only orders created after this ISO 8601 date.', 'wpswings-ai-connect' ),
				),
				'before'      => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Only orders created before this ISO 8601 date.', 'wpswings-ai-connect' ),
				),
				'search'      => array(
					'type'        => 'string',
					'maxLength'   => 200,
					'description' => __( 'Customer name, email or address text. Needs the wps.customers scope.', 'wpswings-ai-connect' ),
				),
				'page'        => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page'    => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
					'default' => 10,
				),
			),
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
				'items'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => OrderItem::schema_properties(),
					),
				),
				'page'        => array( 'type' => 'integer' ),
				'per_page'    => array( 'type' => 'integer' ),
				'total'       => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'summary'     => array( 'type' => 'string' ),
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
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 50, max( 1, (int) $input['per_page'] ) ) : 10;
		$contacts = $this->caller_has_scope( 'wps.customers' );

		$listable = array_values( array_diff( OrderItem::statuses(), array( 'checkout-draft', 'trash' ) ) );
		$status   = isset( $input['status'] ) ? (string) $input['status'] : 'any';
		if ( 'any' !== $status && ! in_array( $status, $listable, true ) ) {
			return OrderItem::unknown_status( $status, array_merge( array( 'any' ), $listable ) );
		}

		$args = array(
			'type'     => 'shop_order',
			'status'   => 'any' === $status ? $listable : array( $status ),
			'limit'    => $per_page,
			'page'     => $page,
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( ! empty( $input['customer_id'] ) ) {
			$args['customer_id'] = (int) $input['customer_id'];
		}

		$range = array( '', '' );
		foreach ( array( 'after', 'before' ) as $index => $key ) {
			if ( empty( $input[ $key ] ) ) {
				continue;
			}
			try {
				$range[ $index ] = (string) ( new \DateTimeImmutable( (string) $input[ $key ] ) )->getTimestamp();
			} catch ( \Exception $e ) {
				return ContentItem::invalid(
					/* translators: %s: input field name. */
					sprintf( __( '%s is not a date.', 'wpswings-ai-connect' ), $key ),
					__( 'use ISO 8601 with an offset, e.g. 2026-12-20T09:00:00+05:30.', 'wpswings-ai-connect' )
				);
			}
		}
		if ( '' !== $range[0] && '' !== $range[1] ) {
			$args['date_created'] = $range[0] . '...' . $range[1];
		} elseif ( '' !== $range[0] ) {
			$args['date_created'] = '>=' . $range[0];
		} elseif ( '' !== $range[1] ) {
			$args['date_created'] = '<=' . $range[1];
		}

		if ( isset( $input['search'] ) && '' !== trim( (string) $input['search'] ) ) {
			// Order search matches names, emails and addresses, so it would reveal them one guess at a time.
			if ( ! $contacts ) {
				return self::forbidden(
					__( 'Permission denied: searching orders needs the wps.customers scope, because it matches customer names, emails and addresses.', 'wpswings-ai-connect' ),
					__( 'filter by status, customer_id or date instead, or reconnect with the wps.customers scope.', 'wpswings-ai-connect' )
				);
			}
			$term = trim( (string) $input['search'] );
			if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$args['s'] = $term;
			} else {
				// The posts data store ignores "s" in wc_get_orders(); WooCommerce's own order search returns the ids.
				$ids = array_map( 'intval', (array) wc_order_search( $term ) );
				if ( empty( $ids ) ) {
					return self::listing( array(), 0, $page, $per_page );
				}
				$args['post__in'] = $ids;
			}
		}

		$result = wc_get_orders( $args );
		$orders = is_object( $result ) && isset( $result->orders ) ? (array) $result->orders : array();
		$total  = is_object( $result ) && isset( $result->total ) ? (int) $result->total : count( $orders );

		$items = array();
		foreach ( $orders as $order ) {
			if ( $order instanceof \WC_Order ) {
				$items[] = OrderItem::compact( $order, $contacts );
			}
		}
		return self::listing( $items, $total, $page, $per_page );
	}

	/**
	 * The paged result.
	 *
	 * @param array<int, array<string, mixed>> $items    Items.
	 * @param int                              $total    Matches.
	 * @param int                              $page     Page.
	 * @param int                              $per_page Per page.
	 * @return array<string, mixed>
	 */
	private static function listing( array $items, int $total, int $page, int $per_page ): array {
		return array(
			'items'       => $items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			/* translators: 1: number of orders shown, 2: total. */
			'summary'     => sprintf( __( 'Found %1$d of %2$d orders', 'wpswings-ai-connect' ), count( $items ), $total ),
		);
	}
}
