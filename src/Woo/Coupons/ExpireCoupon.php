<?php
/**
 * Ability wps-ai/coupons-expire.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Coupons;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * End a coupon now (docs/ARCHITECTURE.md, section 26).
 *
 * @since 0.1.0
 */
final class ExpireCoupon extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/coupons-expire';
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
		return __( 'Expire a coupon', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Make a WooCommerce coupon expire now, so customers can no longer use it; a scheduled coupon goes back to draft. Undo with wps-ai/undo.', 'wpswings-ai-connect' );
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
		return array(
			'type'       => 'object',
			'properties' => array_merge(
				CouponItem::schema_properties(),
				array(
					'changed' => array( 'type' => 'boolean' ),
					'summary' => array( 'type' => 'string' ),
					'undo_id' => array( 'type' => 'string' ),
				)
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
		return 'edit_shop_coupons';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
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
		$coupon = CouponItem::find( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}
		$id      = (int) $coupon->get_id();
		$expires = $coupon->get_date_expires( 'edit' );
		if ( null !== $expires && time() > $expires->getTimestamp() && 'future' !== $coupon->get_status( 'edit' ) ) {
			return array_merge(
				CouponItem::compact( $coupon ),
				array(
					'changed' => false,
					/* translators: %d: coupon id. */
					'summary' => sprintf( __( 'Coupon %d had already expired', 'wpswings-ai-connect' ), $id ),
				)
			);
		}

		$before = Journal::capture( 'coupon', $id );
		try {
			$coupon->set_date_expires( time() - 1 );
			if ( 'future' === $coupon->get_status( 'edit' ) ) {
				$coupon->set_status( 'draft' );
			}
			$coupon->save();
		} catch ( \Exception $e ) {
			return ContentItem::failed( new \WP_Error( 'coupon_expire_failed', $e->getMessage() ), $this->name() );
		}

		/* translators: %d: coupon id. */
		$summary = sprintf( __( 'Expired coupon %d', 'wpswings-ai-connect' ), $id );
		$undo    = $this->journal( $summary, array( Journal::change( 'coupon', $id, $before ) ) );
		$output  = array_merge(
			CouponItem::compact( new \WC_Coupon( $id ) ),
			array(
				'changed' => true,
				'summary' => $summary,
			)
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}
}
