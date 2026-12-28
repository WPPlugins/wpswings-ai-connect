<?php
/**
 * Ability wps-ai/coupons-search.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Coupons;

use WPSwings\AIConnect\Abilities\AbstractAbility;

defined( 'ABSPATH' ) || exit;

/**
 * Find coupons by code and status (docs/ARCHITECTURE.md, section 26).
 *
 * @since 0.1.0
 */
final class SearchCoupons extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/coupons-search';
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
		return __( 'Search coupons', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Find WooCommerce coupons by part of the code and by status (publish, future for scheduled, draft, pending, private). Each item has the discount, dates, limits, usage and product rules.', 'wpswings-ai-connect' );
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
				'search'   => array(
					'type'      => 'string',
					'maxLength' => 100,
				),
				'status'   => array(
					'type'    => 'string',
					'enum'    => array_merge( CouponItem::STATUSES, array( 'any' ) ),
					'default' => 'any',
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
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
						'properties' => CouponItem::schema_properties(),
					),
				),
				'page'        => array( 'type' => 'integer' ),
				'per_page'    => array( 'type' => 'integer' ),
				'total'       => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'currency'    => array( 'type' => 'string' ),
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
		return 'edit_shop_coupons';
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
	 * @return array<string, mixed>
	 */
	public function execute( array $input ) {
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 50, max( 1, (int) $input['per_page'] ) ) : 10;
		$status   = isset( $input['status'] ) ? (string) $input['status'] : 'any';

		$args = array(
			'post_type'      => 'shop_coupon',
			'post_status'    => 'any' === $status ? CouponItem::STATUSES : array( $status ),
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
		);
		if ( ! empty( $input['search'] ) ) {
			// Codes are post titles; search_columns keeps the match to the code.
			$args['s']              = (string) $input['search'];
			$args['search_columns'] = array( 'post_title' );
		}
		$query = new \WP_Query( $args );
		$total = (int) $query->found_posts;

		$items = array();
		foreach ( (array) $query->posts as $id ) {
			$id = (int) ( $id instanceof \WP_Post ? $id->ID : $id );
			if ( current_user_can( 'edit_post', $id ) ) {
				$items[] = CouponItem::compact( new \WC_Coupon( $id ) );
			}
		}

		return array(
			'items'       => $items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'currency'    => get_woocommerce_currency(),
			/* translators: 1: number of coupons shown, 2: total. */
			'summary'     => sprintf( __( 'Found %1$d of %2$d coupons', 'wpswings-ai-connect' ), count( $items ), $total ),
		);
	}
}
