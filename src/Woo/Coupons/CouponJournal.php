<?php
/**
 * The coupon snapshot type of the undo journal.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Coupons;

use WPSwings\AIConnect\Abilities\Content\Trash;
use WPSwings\AIConnect\Safety\JournalType;

defined( 'ABSPATH' ) || exit;

/**
 * Captures and reverts coupons through WC_Coupon (docs/ARCHITECTURE.md, section 26). The snapshot
 * leaves out usage counts, who used the coupon and email restrictions.
 *
 * @since 0.1.0
 */
final class CouponJournal implements JournalType {

	/**
	 * {@inheritdoc}
	 *
	 * @param int $id Coupon id.
	 */
	public function capture( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'shop_coupon' !== $post->post_type ) {
			return null;
		}
		$coupon  = new \WC_Coupon( $id );
		$created = $coupon->get_date_created( 'edit' );
		$expires = $coupon->get_date_expires( 'edit' );
		return array(
			'code'                          => (string) $coupon->get_code( 'edit' ),
			'status'                        => (string) $coupon->get_status( 'edit' ),
			'date_created'                  => null === $created ? null : gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ),
			'discount_type'                 => (string) $coupon->get_discount_type( 'edit' ),
			'amount'                        => (string) $coupon->get_amount( 'edit' ),
			'description'                   => (string) $coupon->get_description( 'edit' ),
			'date_expires'                  => null === $expires ? null : gmdate( 'Y-m-d H:i:s', $expires->getTimestamp() ),
			'usage_limit'                   => (int) $coupon->get_usage_limit( 'edit' ),
			'usage_limit_per_user'          => (int) $coupon->get_usage_limit_per_user( 'edit' ),
			'individual_use'                => (bool) $coupon->get_individual_use( 'edit' ),
			'free_shipping'                 => (bool) $coupon->get_free_shipping( 'edit' ),
			'exclude_sale_items'            => (bool) $coupon->get_exclude_sale_items( 'edit' ),
			'minimum_amount'                => (string) $coupon->get_minimum_amount( 'edit' ),
			'maximum_amount'                => (string) $coupon->get_maximum_amount( 'edit' ),
			'product_ids'                   => CouponItem::ids( $coupon->get_product_ids( 'edit' ) ),
			'excluded_product_ids'          => CouponItem::ids( $coupon->get_excluded_product_ids( 'edit' ) ),
			'product_category_ids'          => CouponItem::ids( $coupon->get_product_categories( 'edit' ) ),
			'excluded_product_category_ids' => CouponItem::ids( $coupon->get_excluded_product_categories( 'edit' ) ),
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $user_id User.
	 * @param int                  $id      Coupon id.
	 * @param bool                 $created Whether the change created it.
	 * @param array<string, mixed> $before  Snapshot before.
	 */
	public function user_may( int $user_id, int $id, bool $created, array $before = array() ): bool {
		if ( ! user_can( $user_id, $created ? 'delete_post' : 'edit_post', $id ) ) {
			return false;
		}
		// Putting a coupon back to published or scheduled needs publish_shop_coupons, as setting it does.
		$status = isset( $before['status'] ) ? (string) $before['status'] : '';
		$moved  = get_post_status( $id ) !== $status;
		return ! ( in_array( $status, CouponItem::LIVE, true ) && $moved && ! user_can( $user_id, 'publish_shop_coupons' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $id      Coupon id.
	 * @param array<string, mixed> $current Current snapshot.
	 */
	public function check_created( int $id, array $current ) {
		if ( ! Trash::trash_enabled() ) {
			return new \WP_Error(
				'wps_ai_invalid_input',
				/* translators: %d: coupon id. */
				sprintf( __( 'Invalid input: the trash is turned off on this site, so undoing the creation of coupon %d would delete it permanently.', 'wpswings-ai-connect' ), $id ),
				array( 'fix' => __( 'delete it in wp-admin if the user is sure.', 'wpswings-ai-connect' ) )
			);
		}
		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                       $id     Coupon id.
	 * @param array<string, mixed>|null $before Snapshot before.
	 */
	public function revert( int $id, ?array $before ) {
		$coupon = new \WC_Coupon( $id );
		if ( $coupon->get_id() !== $id ) {
			return new \WP_Error( 'coupon_missing', (string) $id );
		}
		if ( null === $before ) {
			return $coupon->delete( false ) ? true : new \WP_Error( 'coupon_trash_failed', (string) $id );
		}
		try {
			$coupon->set_code( (string) $before['code'] );
			$coupon->set_status( (string) $before['status'] );
			if ( null !== $before['date_created'] ) {
				$coupon->set_date_created( (int) strtotime( $before['date_created'] . ' UTC' ) );
			}
			$coupon->set_discount_type( (string) $before['discount_type'] );
			$coupon->set_amount( (string) $before['amount'] );
			$coupon->set_description( (string) $before['description'] );
			$coupon->set_date_expires( null === $before['date_expires'] ? null : (int) strtotime( $before['date_expires'] . ' UTC' ) );
			$coupon->set_usage_limit( (int) $before['usage_limit'] );
			$coupon->set_usage_limit_per_user( (int) $before['usage_limit_per_user'] );
			$coupon->set_individual_use( (bool) $before['individual_use'] );
			$coupon->set_free_shipping( (bool) $before['free_shipping'] );
			$coupon->set_exclude_sale_items( (bool) $before['exclude_sale_items'] );
			$coupon->set_minimum_amount( (string) $before['minimum_amount'] );
			$coupon->set_maximum_amount( (string) $before['maximum_amount'] );
			$coupon->set_product_ids( (array) $before['product_ids'] );
			$coupon->set_excluded_product_ids( (array) $before['excluded_product_ids'] );
			$coupon->set_product_categories( (array) $before['product_category_ids'] );
			$coupon->set_excluded_product_categories( (array) $before['excluded_product_category_ids'] );
			$coupon->save();
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( 'coupon_revert_failed', $e->getMessage() );
		}
		return true;
	}
}
