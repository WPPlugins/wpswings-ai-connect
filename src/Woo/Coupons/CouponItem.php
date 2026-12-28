<?php
/**
 * Shared coupon helpers for the coupon tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Coupons;

use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;
use WPSwings\AIConnect\Woo\Orders\OrderItem;

defined( 'ABSPATH' ) || exit;

/**
 * Finding, describing and changing coupons through WC_Coupon (docs/ARCHITECTURE.md, section 26).
 *
 * @since 0.1.0
 */
final class CouponItem {

	/**
	 * Fields coupons-save takes, besides id.
	 */
	const FIELDS = array( 'code', 'discount_type', 'amount', 'description', 'status', 'starts_at', 'date_expires', 'usage_limit', 'usage_limit_per_user', 'individual_use', 'free_shipping', 'exclude_sale_items', 'minimum_amount', 'maximum_amount', 'product_ids', 'excluded_product_ids', 'product_category_ids', 'excluded_product_category_ids' );

	/**
	 * Statuses a coupon can have here.
	 */
	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Statuses in which customers can use a coupon now or later.
	 */
	const LIVE = array( 'publish', 'future' );

	/**
	 * The only field a live coupon can change without approval; almost every other field can
	 * widen the discount (section 26).
	 */
	const FREE_ON_LIVE = array( 'description' );

	/**
	 * Id list fields: [ field => 'product' | 'category' ].
	 */
	const ID_LISTS = array(
		'product_ids'                   => 'product',
		'excluded_product_ids'          => 'product',
		'product_category_ids'          => 'category',
		'excluded_product_category_ids' => 'category',
	);

	/**
	 * Longest description.
	 */
	const MAX_DESCRIPTION = 500;

	/**
	 * A coupon the current user can edit, not in the trash.
	 *
	 * @since 0.1.0
	 * @param int $id Coupon id.
	 * @return \WC_Coupon|\WP_Error
	 */
	public static function find( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || 'shop_coupon' !== $post->post_type || 'trash' === $post->post_status || ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: coupon id. */
				sprintf( __( 'Not found: there is no coupon %d you can edit.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'find coupons with wps-ai/coupons-search.', 'wpswings-ai-connect' ),
				)
			);
		}
		return new \WC_Coupon( $id );
	}

	/**
	 * The coupon item (section 26).
	 *
	 * @since 0.1.0
	 * @param \WC_Coupon $coupon Coupon.
	 * @return array<string, mixed>
	 */
	public static function compact( \WC_Coupon $coupon ): array {
		$id      = (int) $coupon->get_id();
		$status  = (string) $coupon->get_status( 'edit' );
		$expires = $coupon->get_date_expires( 'edit' );
		$code    = (string) $coupon->get_code( 'edit' );
		$text    = (string) $coupon->get_description( 'edit' );
		return array(
			'id'                            => $id,
			'code'                          => Untrusted::wrap( $code, 'coupon:' . $id . '/code' ),
			'status'                        => $status,
			'discount_type'                 => (string) $coupon->get_discount_type( 'edit' ),
			'amount'                        => (string) $coupon->get_amount( 'edit' ),
			'description'                   => Untrusted::wrap( $text, 'coupon:' . $id . '/description' ),
			'starts_at'                     => 'future' === $status ? OrderItem::date( $coupon->get_date_created( 'edit' ) ) : null,
			'date_expires'                  => OrderItem::date( $expires ),
			'expired'                       => null !== $expires && time() > $expires->getTimestamp(),
			'usage_count'                   => (int) $coupon->get_usage_count( 'edit' ),
			'usage_limit'                   => (int) $coupon->get_usage_limit( 'edit' ),
			'usage_limit_per_user'          => (int) $coupon->get_usage_limit_per_user( 'edit' ),
			'individual_use'                => (bool) $coupon->get_individual_use( 'edit' ),
			'free_shipping'                 => (bool) $coupon->get_free_shipping( 'edit' ),
			'exclude_sale_items'            => (bool) $coupon->get_exclude_sale_items( 'edit' ),
			'minimum_amount'                => (string) $coupon->get_minimum_amount( 'edit' ),
			'maximum_amount'                => (string) $coupon->get_maximum_amount( 'edit' ),
			'product_ids'                   => self::ids( $coupon->get_product_ids( 'edit' ) ),
			'excluded_product_ids'          => self::ids( $coupon->get_excluded_product_ids( 'edit' ) ),
			'product_category_ids'          => self::ids( $coupon->get_product_categories( 'edit' ) ),
			'excluded_product_category_ids' => self::ids( $coupon->get_excluded_product_categories( 'edit' ) ),
			'has_email_restrictions'        => array() !== (array) $coupon->get_email_restrictions( 'edit' ),
			'edit_link'                     => (string) get_edit_post_link( $id, 'raw' ),
		);
	}

	/**
	 * JSON Schema properties of compact().
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function schema_properties(): array {
		$ids      = array(
			'type'  => 'array',
			'items' => array( 'type' => 'integer' ),
		);
		$nullable = array( 'type' => array( 'string', 'null' ) );
		return array(
			'id'                            => array( 'type' => 'integer' ),
			'code'                          => array( 'type' => 'string' ),
			'status'                        => array( 'type' => 'string' ),
			'discount_type'                 => array( 'type' => 'string' ),
			'amount'                        => array( 'type' => 'string' ),
			'description'                   => array( 'type' => 'string' ),
			'starts_at'                     => $nullable,
			'date_expires'                  => $nullable,
			'expired'                       => array( 'type' => 'boolean' ),
			'usage_count'                   => array( 'type' => 'integer' ),
			'usage_limit'                   => array( 'type' => 'integer' ),
			'usage_limit_per_user'          => array( 'type' => 'integer' ),
			'individual_use'                => array( 'type' => 'boolean' ),
			'free_shipping'                 => array( 'type' => 'boolean' ),
			'exclude_sale_items'            => array( 'type' => 'boolean' ),
			'minimum_amount'                => array( 'type' => 'string' ),
			'maximum_amount'                => array( 'type' => 'string' ),
			'product_ids'                   => $ids,
			'excluded_product_ids'          => $ids,
			'product_category_ids'          => $ids,
			'excluded_product_category_ids' => $ids,
			'has_email_restrictions'        => array( 'type' => 'boolean' ),
			'edit_link'                     => array( 'type' => 'string' ),
		);
	}

	/**
	 * JSON Schema of the coupons-save fields.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function field_schema(): array {
		$money = array(
			'type'      => 'string',
			'pattern'   => '^([0-9]+(\\.[0-9]+)?)?$',
			'maxLength' => 20,
		);
		$limit = array(
			'type'    => 'integer',
			'minimum' => 0,
			'maximum' => 1000000,
		);
		$ids   = array(
			'type'     => 'array',
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems' => 100,
		);
		return array(
			'code'                          => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 100,
			),
			'discount_type'                 => array(
				'type' => 'string',
				'enum' => array( 'percent', 'fixed_cart', 'fixed_product' ),
			),
			'amount'                        => array_merge( $money, array( 'pattern' => '^[0-9]+(\\.[0-9]+)?$' ) ),
			'description'                   => array(
				'type'      => 'string',
				'maxLength' => self::MAX_DESCRIPTION,
			),
			'status'                        => array(
				'type' => 'string',
				'enum' => array( 'draft', 'pending', 'publish', 'future' ),
			),
			'starts_at'                     => array(
				'type'        => 'string',
				'format'      => 'date-time',
				'description' => __( 'When a scheduled (future) coupon is published, ISO 8601; without an offset the site time zone is used.', 'wpswings-ai-connect' ),
			),
			'date_expires'                  => array(
				'type'        => array( 'string', 'null' ),
				'description' => __( 'When WooCommerce stops accepting the coupon, ISO 8601 (a date alone means 00:00 in the site time zone); null removes it.', 'wpswings-ai-connect' ),
			),
			'usage_limit'                   => $limit,
			'usage_limit_per_user'          => $limit,
			'individual_use'                => array( 'type' => 'boolean' ),
			'free_shipping'                 => array( 'type' => 'boolean' ),
			'exclude_sale_items'            => array( 'type' => 'boolean' ),
			'minimum_amount'                => $money,
			'maximum_amount'                => $money,
			'product_ids'                   => $ids,
			'excluded_product_ids'          => $ids,
			'product_category_ids'          => $ids,
			'excluded_product_category_ids' => $ids,
		);
	}

	/**
	 * Check the fields and set them on the coupon (not saved).
	 *
	 * @since 0.1.0
	 * @param \WC_Coupon           $coupon Coupon.
	 * @param array<string, mixed> $fields Fields from the input.
	 * @return true|\WP_Error
	 */
	public static function apply( \WC_Coupon $coupon, array $fields ) {
		$id = (int) $coupon->get_id();

		if ( isset( $fields['code'] ) ) {
			$code = (string) wc_format_coupon_code( (string) $fields['code'] );
			if ( '' === $code ) {
				return ContentItem::invalid( __( 'the code is empty once formatted.', 'wpswings-ai-connect' ), __( 'use letters, digits and dashes.', 'wpswings-ai-connect' ) );
			}
			$taken = self::code_taken( $code, $id );
			if ( $taken > 0 ) {
				return ContentItem::invalid(
					/* translators: 1: coupon code, 2: coupon id. */
					sprintf( __( 'coupon %2$d already has the code %1$s.', 'wpswings-ai-connect' ), $code, $taken ),
					__( 'choose another code, or change that coupon instead.', 'wpswings-ai-connect' )
				);
			}
			$fields['code'] = $code;
		}

		$status = isset( $fields['status'] ) ? (string) $fields['status'] : null;
		$start  = null;
		if ( isset( $fields['starts_at'] ) ) {
			if ( 'future' !== $status ) {
				return ContentItem::invalid( __( 'starts_at is only for scheduled coupons.', 'wpswings-ai-connect' ), __( 'pass status future with starts_at.', 'wpswings-ai-connect' ) );
			}
			$start = self::timestamp( (string) $fields['starts_at'] );
			if ( null === $start ) {
				return self::bad_date( 'starts_at' );
			}
		}
		if ( 'future' === $status && ( null === $start || $start <= time() ) ) {
			return ContentItem::invalid(
				__( 'a scheduled coupon needs starts_at in the future.', 'wpswings-ai-connect' ),
				__( 'give the start time, e.g. 2026-12-24T00:00:00+05:30, or use status publish.', 'wpswings-ai-connect' )
			);
		}

		$expires = false;
		if ( array_key_exists( 'date_expires', $fields ) ) {
			$expires = null;
			if ( null !== $fields['date_expires'] && '' !== $fields['date_expires'] ) {
				$expires = self::timestamp( (string) $fields['date_expires'] );
				if ( null === $expires ) {
					return self::bad_date( 'date_expires' );
				}
			}
		}

		$type = isset( $fields['discount_type'] ) ? (string) $fields['discount_type'] : (string) $coupon->get_discount_type( 'edit' );
		if ( 'percent' === $type ) {
			$amount = isset( $fields['amount'] ) ? (float) $fields['amount'] : (float) $coupon->get_amount( 'edit' );
			if ( $amount > 100 ) {
				return ContentItem::invalid( __( 'a percent discount cannot be more than 100.', 'wpswings-ai-connect' ), __( 'give amount from 0 to 100, or use fixed_cart.', 'wpswings-ai-connect' ) );
			}
		}

		foreach ( self::ID_LISTS as $field => $kind ) {
			if ( ! isset( $fields[ $field ] ) ) {
				continue;
			}
			$fields[ $field ] = self::ids( (array) $fields[ $field ] );
			foreach ( $fields[ $field ] as $item ) {
				$known = 'product' === $kind ? wc_get_product( $item ) instanceof \WC_Product : term_exists( $item, 'product_cat' );
				if ( ! $known ) {
					return ContentItem::invalid(
						/* translators: 1: field name, 2: id. */
						sprintf( __( '%1$s has %2$d, which is not a product or product category of this store.', 'wpswings-ai-connect' ), $field, $item ),
						__( 'find products with wps-ai/products-search.', 'wpswings-ai-connect' )
					);
				}
			}
		}

		try {
			if ( isset( $fields['code'] ) ) {
				$coupon->set_code( (string) $fields['code'] );
			}
			if ( isset( $fields['discount_type'] ) ) {
				$coupon->set_discount_type( (string) $fields['discount_type'] );
			}
			if ( isset( $fields['amount'] ) ) {
				$coupon->set_amount( (string) $fields['amount'] );
			}
			if ( isset( $fields['description'] ) ) {
				$coupon->set_description( sanitize_textarea_field( (string) $fields['description'] ) );
			}
			if ( null !== $status ) {
				$coupon->set_status( $status );
			}
			if ( null !== $start ) {
				$coupon->set_date_created( $start );
			}
			// Publishing a scheduled coupon now: WordPress would keep a future date scheduled.
			$created = $coupon->get_date_created( 'edit' );
			if ( 'publish' === $status && null !== $created && $created->getTimestamp() > time() ) {
				$coupon->set_date_created( time() );
			}
			if ( false !== $expires ) {
				$coupon->set_date_expires( $expires );
			}
			foreach ( array( 'usage_limit', 'usage_limit_per_user' ) as $field ) {
				if ( isset( $fields[ $field ] ) ) {
					$coupon->{'set_' . $field}( (int) $fields[ $field ] );
				}
			}
			foreach ( array( 'individual_use', 'free_shipping', 'exclude_sale_items' ) as $field ) {
				if ( isset( $fields[ $field ] ) ) {
					$coupon->{'set_' . $field}( (bool) $fields[ $field ] );
				}
			}
			foreach ( array( 'minimum_amount', 'maximum_amount' ) as $field ) {
				if ( isset( $fields[ $field ] ) ) {
					$coupon->{'set_' . $field}( (string) $fields[ $field ] );
				}
			}
			if ( isset( $fields['product_ids'] ) ) {
				$coupon->set_product_ids( $fields['product_ids'] );
			}
			if ( isset( $fields['excluded_product_ids'] ) ) {
				$coupon->set_excluded_product_ids( $fields['excluded_product_ids'] );
			}
			if ( isset( $fields['product_category_ids'] ) ) {
				$coupon->set_product_categories( $fields['product_category_ids'] );
			}
			if ( isset( $fields['excluded_product_category_ids'] ) ) {
				$coupon->set_excluded_product_categories( $fields['excluded_product_category_ids'] );
			}
		} catch ( \WC_Data_Exception $e ) {
			return ContentItem::invalid( $e->getMessage(), __( 'check the coupon fields.', 'wpswings-ai-connect' ) );
		}
		return true;
	}

	/**
	 * Id of another coupon, not in the trash, that has the code; 0 when none.
	 *
	 * @since 0.1.0
	 * @param string $code    Formatted code.
	 * @param int    $exclude Coupon to leave out.
	 */
	public static function code_taken( string $code, int $exclude ): int {
		// get_posts() runs without query filters, so no plugin can hide a coupon that has the code.
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => self::STATUSES,
				'title'          => $code,
				'post__not_in'   => $exclude > 0 ? array( $exclude ) : array(),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		return empty( $ids ) ? 0 : (int) $ids[0];
	}

	/**
	 * Sorted, unique, positive ids.
	 *
	 * @param array<mixed> $ids Ids.
	 * @return array<int, int>
	 */
	public static function ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * A timestamp from ISO 8601 input; without an offset the site time zone is used.
	 *
	 * @since 0.1.0
	 * @param string $date Date.
	 */
	public static function timestamp( string $date ): ?int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', $date ) ) {
			return null;
		}
		try {
			return ( new \DateTimeImmutable( $date, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * The error for a date that cannot be read.
	 *
	 * @param string $field Field name.
	 */
	private static function bad_date( string $field ): \WP_Error {
		return ContentItem::invalid(
			/* translators: %s: field name. */
			sprintf( __( '%s is not a valid ISO 8601 date.', 'wpswings-ai-connect' ), $field ),
			__( 'use a date like 2026-12-31 or 2026-12-31T23:59:59+05:30.', 'wpswings-ai-connect' )
		);
	}
}
