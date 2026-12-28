<?php
/**
 * Ability wps-ai/sales-report.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Reports;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Sales, orders, refunds and top products for a period, from WooCommerce Analytics
 * (docs/ARCHITECTURE.md, section 27).
 *
 * @since 0.1.0
 */
final class SalesReport extends AbstractAbility {

	/**
	 * Named periods.
	 */
	const PERIODS = array( 'today', 'yesterday', 'last_7_days', 'last_30_days', 'month_to_date', 'last_month', 'year_to_date', 'last_year' );

	/**
	 * Intervals Analytics groups by.
	 */
	const INTERVALS = array( 'day', 'week', 'month', 'quarter', 'year' );

	/**
	 * Most intervals in one report.
	 */
	const MAX_INTERVALS = 100;

	/**
	 * Longest custom period, in days.
	 */
	const MAX_DAYS = 1096;

	/**
	 * Amount fields of the totals.
	 */
	const AMOUNTS = array( 'gross_sales', 'total_sales', 'net_revenue', 'refunds', 'coupons', 'shipping', 'taxes' );

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/sales-report';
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
		return __( 'Sales report', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Sales, orders, items sold, refunds, coupons, shipping and taxes for a period, optionally by day, week or month, with the best-selling products. Numbers come from WooCommerce Analytics with the store\'s Analytics settings; orders from the last few minutes may not be counted yet. When totals and top_products count orders by different dates, note says so.', 'wpswings-ai-connect' );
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
		$date = array(
			'type'        => 'string',
			'pattern'     => '^\\d{4}-\\d{2}-\\d{2}$',
			'description' => __( 'A date in the site time zone, e.g. 2026-12-01 (inclusive).', 'wpswings-ai-connect' ),
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'period'       => array(
					'type' => 'string',
					'enum' => self::PERIODS,
				),
				'after'        => $date,
				'before'       => $date,
				'interval'     => array(
					'type' => 'string',
					'enum' => self::INTERVALS,
				),
				'top_products' => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 20,
					'default' => 5,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		$number = array( 'type' => array( 'string', 'integer' ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'after'        => array( 'type' => 'string' ),
				'before'       => array( 'type' => 'string' ),
				'currency'     => array( 'type' => 'string' ),
				'totals'       => array(
					'type'                 => 'object',
					'additionalProperties' => $number,
				),
				'intervals'    => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => $number,
					),
				),
				'top_products' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'product_id'   => array( 'type' => 'integer' ),
							'name'         => array( 'type' => 'string' ),
							'items_sold'   => array( 'type' => 'integer' ),
							'net_revenue'  => array( 'type' => 'string' ),
							'orders_count' => array( 'type' => 'integer' ),
						),
					),
				),
				'note'         => array( 'type' => 'string' ),
				'summary'      => array( 'type' => 'string' ),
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
		return 'view_woocommerce_reports';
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
		$range = self::range( $input );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		list( $after, $before ) = $range;
		$interval               = isset( $input['interval'] ) ? (string) $input['interval'] : '';
		$top                    = isset( $input['top_products'] ) ? (int) $input['top_products'] : 5;
		$decimals               = wc_get_price_decimals();
		$query                  = array(
			'after'    => $after->format( 'Y-m-d\TH:i:s' ),
			'before'   => $before->format( 'Y-m-d\TH:i:s' ),
			'interval' => '' === $interval ? 'year' : $interval,
			'per_page' => self::MAX_INTERVALS,
			'order'    => 'asc',
		);

		$revenue = self::fetch( '/wc-analytics/reports/revenue/stats', $query );
		if ( is_wp_error( $revenue ) ) {
			return $revenue;
		}
		$data = (array) $revenue->get_data();
		if ( '' !== $interval && self::total( $revenue ) > self::MAX_INTERVALS ) {
			return ContentItem::invalid(
				/* translators: 1: number of intervals, 2: the limit. */
				sprintf( __( 'this period has %1$d intervals; at most %2$d fit in one report.', 'wpswings-ai-connect' ), self::total( $revenue ), self::MAX_INTERVALS ),
				__( 'use a longer interval, e.g. week or month, or a shorter period.', 'wpswings-ai-connect' )
			);
		}

		$raw    = isset( $data['totals'] ) ? (array) $data['totals'] : array();
		$totals = self::amounts( $raw, $decimals );
		$orders = (int) $totals['orders_count'];

		$totals['avg_order_value'] = wc_format_decimal( $orders > 0 ? (float) ( $raw['net_revenue'] ?? 0 ) / $orders : 0, $decimals );

		$output = array(
			'after'    => $after->format( DATE_ATOM ),
			'before'   => $before->format( DATE_ATOM ),
			'currency' => get_woocommerce_currency(),
			'totals'   => $totals,
		);

		if ( '' !== $interval ) {
			$output['intervals'] = array();
			foreach ( isset( $data['intervals'] ) ? (array) $data['intervals'] : array() as $row ) {
				$row  = (array) $row;
				$sub  = self::amounts( isset( $row['subtotals'] ) ? (array) $row['subtotals'] : array(), $decimals );
				$item = array(
					'start' => self::local( (string) ( $row['date_start'] ?? '' ) ),
					'end'   => self::local( (string) ( $row['date_end'] ?? '' ) ),
				);
				foreach ( array( 'orders_count', 'num_items_sold', 'total_sales', 'net_revenue', 'refunds' ) as $key ) {
					$item[ $key ] = $sub[ $key ];
				}
				$output['intervals'][] = $item;
			}
		}

		$output['top_products'] = array();
		if ( $top > 0 ) {
			$products = self::fetch(
				'/wc-analytics/reports/products',
				array(
					'after'         => $query['after'],
					'before'        => $query['before'],
					'orderby'       => 'items_sold',
					'order'         => 'desc',
					'per_page'      => $top,
					'extended_info' => true,
				)
			);
			if ( is_wp_error( $products ) ) {
				return $products;
			}
			foreach ( (array) $products->get_data() as $row ) {
				$row  = (array) $row;
				$id   = (int) ( $row['product_id'] ?? 0 );
				$info = isset( $row['extended_info'] ) ? (array) $row['extended_info'] : array();
				$name = isset( $info['name'] ) ? (string) $info['name'] : '';

				$output['top_products'][] = array(
					'product_id'   => $id,
					'name'         => '' === $name ? '' : Untrusted::wrap( $name, 'product:' . $id . '/name' ),
					'items_sold'   => (int) ( $row['items_sold'] ?? 0 ),
					'net_revenue'  => wc_format_decimal( (float) ( $row['net_revenue'] ?? 0 ), $decimals ),
					'orders_count' => (int) ( $row['orders_count'] ?? 0 ),
				);
			}
		}

		$note = self::note( $output['top_products'] );
		if ( '' !== $note ) {
			$output['note'] = $note;
		}

		$output['summary'] = sprintf(
			/* translators: 1: number of orders, 2: net revenue, 3: currency code, 4: start date, 5: end date. */
			__( '%1$d orders, %2$s %3$s net revenue from %4$s to %5$s', 'wpswings-ai-connect' ),
			$orders,
			$totals['net_revenue'],
			$output['currency'],
			$after->format( 'Y-m-d' ),
			$before->format( 'Y-m-d' )
		);
		return $output;
	}

	/**
	 * Why totals and top_products can count different orders, or '' when they count the same ones.
	 *
	 * WooCommerce Analytics counts revenue by the store's date type (Analytics settings; paid date by
	 * default), so orders without that date are not in the totals, while its products report counts
	 * orders by the date they were placed (WAIC-75).
	 *
	 * @param array<int, mixed> $top_products Top products in the output.
	 */
	private static function note( array $top_products ): string {
		$type = (string) get_option( 'woocommerce_date_type', 'date_paid' );
		if ( array() === $top_products || 'date_created' === $type ) {
			return '';
		}
		$basis = 'date_completed' === $type ? __( 'completed date', 'wpswings-ai-connect' ) : __( 'paid date', 'wpswings-ai-connect' );
		/* translators: %s: the date WooCommerce Analytics counts revenue by, e.g. paid date. */
		return sprintf( __( 'totals count orders by their %s (the store\'s Analytics setting), so orders without one, e.g. unpaid on-hold orders, are not in them; top_products counts orders by the date they were placed. The two can differ.', 'wpswings-ai-connect' ), $basis );
	}

	/**
	 * Start and end of the period, in the site time zone.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|\WP_Error
	 */
	private static function range( array $input ) {
		$zone   = wp_timezone();
		$custom = isset( $input['after'] ) || isset( $input['before'] );
		if ( $custom && isset( $input['period'] ) ) {
			return ContentItem::invalid( __( 'period cannot be combined with after and before.', 'wpswings-ai-connect' ), __( 'pass either period, or after and before.', 'wpswings-ai-connect' ) );
		}
		if ( $custom ) {
			if ( ! isset( $input['after'], $input['before'] ) ) {
				return ContentItem::invalid( __( 'a custom period needs both after and before.', 'wpswings-ai-connect' ), __( 'pass both dates, e.g. after 2026-12-01 and before 2026-12-31.', 'wpswings-ai-connect' ) );
			}
			$after  = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $input['after'], $zone );
			$before = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $input['before'], $zone );
			if ( false === $after || false === $before || $after->format( 'Y-m-d' ) !== $input['after'] || $before->format( 'Y-m-d' ) !== $input['before'] ) {
				return ContentItem::invalid( __( 'after and before must be real dates.', 'wpswings-ai-connect' ), __( 'use dates like 2026-12-01.', 'wpswings-ai-connect' ) );
			}
			if ( $before < $after ) {
				return ContentItem::invalid( __( 'before is earlier than after.', 'wpswings-ai-connect' ), __( 'swap the two dates.', 'wpswings-ai-connect' ) );
			}
			if ( (int) $after->diff( $before )->days >= self::MAX_DAYS ) {
				return ContentItem::invalid( __( 'the period can be at most 3 years.', 'wpswings-ai-connect' ), __( 'choose a shorter period.', 'wpswings-ai-connect' ) );
			}
			return array( $after, $before->setTime( 23, 59, 59 ) );
		}

		$today = new \DateTimeImmutable( 'today', $zone );
		$end   = $today->setTime( 23, 59, 59 );
		switch ( isset( $input['period'] ) ? (string) $input['period'] : 'last_30_days' ) {
			case 'today':
				return array( $today, $end );
			case 'yesterday':
				$day = $today->modify( '-1 day' );
				return array( $day, $day->setTime( 23, 59, 59 ) );
			case 'last_7_days':
				return array( $today->modify( '-6 days' ), $end );
			case 'month_to_date':
				return array( $today->modify( 'first day of this month' ), $end );
			case 'last_month':
				$first = $today->modify( 'first day of last month' );
				return array( $first, $first->modify( 'last day of this month' )->setTime( 23, 59, 59 ) );
			case 'year_to_date':
				return array( $today->setDate( (int) $today->format( 'Y' ), 1, 1 ), $end );
			case 'last_year':
				$year = (int) $today->format( 'Y' ) - 1;
				return array( $today->setDate( $year, 1, 1 ), $today->setDate( $year, 12, 31 )->setTime( 23, 59, 59 ) );
			default:
				return array( $today->modify( '-29 days' ), $end );
		}
	}

	/**
	 * Call an Analytics REST route inside this request.
	 *
	 * @param string               $route Route.
	 * @param array<string, mixed> $query Query parameters.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function fetch( string $route, array $query ) {
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( $query );
		$response = rest_do_request( $request );
		if ( ! $response->is_error() ) {
			return $response;
		}
		$error = $response->as_error();
		if ( ! $error instanceof \WP_Error ) {
			$error = new \WP_Error( 'analytics_failed', $route );
		}
		if ( 'rest_no_route' === $error->get_error_code() ) {
			return ContentItem::invalid(
				__( 'WooCommerce Analytics is turned off on this store, so there is no report data.', 'wpswings-ai-connect' ),
				__( 'turn on WooCommerce Analytics under WooCommerce, Settings, Advanced, Features.', 'wpswings-ai-connect' )
			);
		}
		return ContentItem::failed( $error, 'wps-ai/sales-report' );
	}

	/**
	 * Total rows of a paged Analytics response.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function total( \WP_REST_Response $response ): int {
		$headers = $response->get_headers();
		return isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : 0;
	}

	/**
	 * Counts as integers and amounts as strings with the store's decimals.
	 *
	 * @param array<string, mixed> $row      Analytics totals.
	 * @param int                  $decimals Store decimals.
	 * @return array<string, int|string>
	 */
	private static function amounts( array $row, int $decimals ): array {
		$out = array(
			'orders_count'   => (int) ( $row['orders_count'] ?? 0 ),
			'num_items_sold' => (int) ( $row['num_items_sold'] ?? 0 ),
		);
		foreach ( self::AMOUNTS as $key ) {
			$out[ $key ] = wc_format_decimal( (float) ( $row[ $key ] ?? 0 ), $decimals );
		}
		return $out;
	}

	/**
	 * An Analytics local date (site time zone, no offset) as ISO 8601 with the offset.
	 *
	 * @param string $date Date, e.g. 2026-12-01 00:00:00.
	 */
	private static function local( string $date ): string {
		try {
			return ( new \DateTimeImmutable( $date, wp_timezone() ) )->format( DATE_ATOM );
		} catch ( \Exception $e ) {
			return $date;
		}
	}
}
