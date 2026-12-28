<?php
/**
 * Ability wps-ai/coupons-save.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Coupons;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Fingerprint;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Create a coupon or change one, including scheduling a promotion (docs/ARCHITECTURE.md, section 26).
 *
 * @since 0.1.0
 */
final class SaveCoupon extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/coupons-save';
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
		return __( 'Create or change a coupon', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Create a WooCommerce coupon (pass code; it starts as a draft) or change one (pass id). status future with starts_at schedules a promotion; date_expires ends it. Publishing or scheduling a coupon, or changing anything but the description of a live one, waits until an administrator approves it; to stop a live coupon without approval, use wps-ai/coupons-expire. Undo with wps-ai/undo.', 'wpswings-ai-connect' );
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
			'properties'           => array_merge(
				array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				CouponItem::field_schema()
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
			'properties' => array_merge(
				CouponItem::schema_properties(),
				array(
					'created' => array( 'type' => 'boolean' ),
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
			'idempotent'  => false,
		);
	}

	/**
	 * Some calls wait for approval, depending on the input (section 16).
	 *
	 * @since 0.1.0
	 */
	public function approval_by_input(): bool {
		return true;
	}

	/**
	 * Publishing or scheduling a coupon waits for approval, and so does any change to a live one
	 * except its description: clearing limits, unlimited uses, stacking, a later expiry or an
	 * easier code all let customers pay less (section 26, decided in WAIC-60).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		if ( isset( $input['status'] ) && in_array( $input['status'], CouponItem::LIVE, true ) ) {
			return true;
		}
		$id = isset( $input['id'] ) ? (int) $input['id'] : 0;
		if ( $id <= 0 || ! in_array( get_post_status( $id ), CouponItem::LIVE, true ) ) {
			return false;
		}
		$changed = array_keys( array_intersect_key( $input, array_flip( CouponItem::FIELDS ) ) );
		return array() !== array_diff( $changed, CouponItem::FREE_ON_LIVE );
	}

	/**
	 * The coupon and its status, discount and free shipping changes, old and new (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id     = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$coupon = $id > 0 ? CouponItem::find( $id ) : null;
		$coupon = $coupon instanceof \WC_Coupon ? $coupon : null;
		$types  = wc_get_coupon_types();
		$parts  = array();
		if ( isset( $input['status'] ) ) {
			/* translators: %s: the change, e.g. draft → publish. */
			$status = sprintf( __( 'status %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? (string) get_post_status( $id ) : '', (string) $input['status'] ) );
			if ( 'future' === $input['status'] && isset( $input['starts_at'] ) ) {
				/* translators: 1: the status change, 2: start date. */
				$status = sprintf( __( '%1$s, starting %2$s', 'wpswings-ai-connect' ), $status, self::site_time( (string) $input['starts_at'] ) );
			}
			$parts[] = $status;
			// Publishing an existing coupon: show what it gives, also when that is not changed.
			if ( null !== $coupon && in_array( $input['status'], CouponItem::LIVE, true ) ) {
				if ( ! isset( $input['amount'] ) && ! isset( $input['discount_type'] ) ) {
					$type = $coupon->get_discount_type();
					/* translators: 1: amount, 2: discount type, e.g. Percentage discount. */
					$parts[] = sprintf( __( 'discount %1$s (%2$s)', 'wpswings-ai-connect' ), (string) $coupon->get_amount(), $types[ $type ] ?? $type );
				}
				if ( ! isset( $input['free_shipping'] ) && $coupon->get_free_shipping() ) {
					$parts[] = __( 'free shipping', 'wpswings-ai-connect' );
				}
			}
		}
		if ( isset( $input['amount'] ) || isset( $input['discount_type'] ) ) {
			$old_type = null !== $coupon ? $coupon->get_discount_type() : '';
			$new_type = isset( $input['discount_type'] ) ? (string) $input['discount_type'] : $old_type;
			$old      = null !== $coupon ? $coupon->get_amount() . ' (' . ( $types[ $old_type ] ?? $old_type ) . ')' : '';
			$new      = ( isset( $input['amount'] ) ? (string) $input['amount'] : ( null !== $coupon ? (string) $coupon->get_amount() : '' ) ) . ' (' . ( $types[ $new_type ] ?? $new_type ) . ')';
			/* translators: %s: the change, e.g. 10 (Percentage discount) → 50 (Percentage discount). */
			$parts[] = sprintf( __( 'discount %s', 'wpswings-ai-connect' ), ApprovalSummary::change( $old, $new ) );
		}
		if ( isset( $input['free_shipping'] ) ) {
			$yes = __( 'yes', 'wpswings-ai-connect' );
			$no  = __( 'no', 'wpswings-ai-connect' );
			/* translators: %s: the change, e.g. no → yes. */
			$parts[] = sprintf( __( 'free shipping %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? ( $coupon->get_free_shipping() ? $yes : $no ) : '', $input['free_shipping'] ? $yes : $no ) );
		}
		$parts = array_merge( $parts, self::term_changes( $input, $coupon ) );
		$other = array_diff( array_keys( $input ), array( 'id', 'code', 'status', 'starts_at', 'amount', 'discount_type', 'free_shipping', 'date_expires', 'usage_limit', 'usage_limit_per_user', 'minimum_amount', 'maximum_amount', 'individual_use', 'exclude_sale_items' ) );
		if ( array() !== $other ) {
			$parts[] = array() === $parts
				/* translators: %s: field names. */
				? sprintf( __( 'changes %s', 'wpswings-ai-connect' ), implode( ', ', $other ) )
				/* translators: %s: field names. */
				: sprintf( __( 'also %s', 'wpswings-ai-connect' ), implode( ', ', $other ) );
		}
		$code = null !== $coupon ? $coupon->get_code() : ( isset( $input['code'] ) ? (string) $input['code'] : '' );
		if ( null === $coupon ) {
			/* translators: 1: quoted coupon code, 2: the changes. */
			return sprintf( __( 'Create the coupon %1$s: %2$s', 'wpswings-ai-connect' ), ApprovalSummary::quote( $code ), ApprovalSummary::join( $parts ) );
		}
		/* translators: 1: quoted coupon code, 2: coupon id, 3: the changes. */
		return sprintf( __( 'Change the coupon %1$s (%2$d): %3$s', 'wpswings-ai-connect' ), ApprovalSummary::quote( $code ), $id, ApprovalSummary::join( $parts ) );
	}

	/**
	 * The code, expiry, limits and minimum or maximum amount, old and new, because on a live
	 * coupon each of them can widen the discount (section 26).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input  The call's input.
	 * @param \WC_Coupon|null      $coupon The coupon being changed, or null for a create.
	 * @return array<int, string>
	 */
	private static function term_changes( array $input, ?\WC_Coupon $coupon ): array {
		$parts = array();
		$yes   = __( 'yes', 'wpswings-ai-connect' );
		$no    = __( 'no', 'wpswings-ai-connect' );
		if ( null !== $coupon && isset( $input['code'] ) ) {
			/* translators: %s: the change, e.g. "summer20" → "s1". */
			$parts[] = sprintf( __( 'code %s', 'wpswings-ai-connect' ), ApprovalSummary::change( ApprovalSummary::quote( $coupon->get_code() ), ApprovalSummary::quote( wc_format_coupon_code( (string) $input['code'] ) ) ) );
		}
		if ( array_key_exists( 'date_expires', $input ) ) {
			$expires = null !== $coupon ? $coupon->get_date_expires() : null;
			/* translators: %s: the change, e.g. 2027-01-31 00:00 → none. */
			$parts[] = sprintf( __( 'expires %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $expires ? (string) wp_date( 'Y-m-d H:i', $expires->getTimestamp() ) : '', null === $input['date_expires'] ? '' : self::site_time( (string) $input['date_expires'] ) ) );
		}
		if ( isset( $input['usage_limit'] ) ) {
			/* translators: %s: the change, e.g. 50 → unlimited. */
			$parts[] = sprintf( __( 'uses %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? self::limit( $coupon->get_usage_limit() ) : '', self::limit( (int) $input['usage_limit'] ) ) );
		}
		if ( isset( $input['usage_limit_per_user'] ) ) {
			/* translators: %s: the change, e.g. 1 → unlimited. */
			$parts[] = sprintf( __( 'uses per customer %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? self::limit( $coupon->get_usage_limit_per_user() ) : '', self::limit( (int) $input['usage_limit_per_user'] ) ) );
		}
		if ( isset( $input['minimum_amount'] ) ) {
			/* translators: %s: the change, e.g. 100.00 → none. */
			$parts[] = sprintf( __( 'minimum spend %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? (string) $coupon->get_minimum_amount() : '', sanitize_text_field( (string) $input['minimum_amount'] ) ) );
		}
		if ( isset( $input['maximum_amount'] ) ) {
			/* translators: %s: the change, e.g. 500.00 → none. */
			$parts[] = sprintf( __( 'maximum spend %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? (string) $coupon->get_maximum_amount() : '', sanitize_text_field( (string) $input['maximum_amount'] ) ) );
		}
		if ( isset( $input['individual_use'] ) ) {
			/* translators: %s: the change, e.g. yes → no. */
			$parts[] = sprintf( __( 'individual use only %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? ( $coupon->get_individual_use() ? $yes : $no ) : '', $input['individual_use'] ? $yes : $no ) );
		}
		if ( isset( $input['exclude_sale_items'] ) ) {
			/* translators: %s: the change, e.g. yes → no. */
			$parts[] = sprintf( __( 'excludes sale items %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $coupon ? ( $coupon->get_exclude_sale_items() ? $yes : $no ) : '', $input['exclude_sale_items'] ? $yes : $no ) );
		}
		return $parts;
	}

	/**
	 * A date from the input in site time, as the old value is shown, so both sides line up.
	 * Input that cannot be read (refused before approval anyway) is shown as given.
	 *
	 * @since 0.1.0
	 * @param string $date ISO 8601 date from the input.
	 */
	private static function site_time( string $date ): string {
		$timestamp = CouponItem::timestamp( $date );
		return null === $timestamp ? sanitize_text_field( $date ) : (string) wp_date( 'Y-m-d H:i', $timestamp );
	}

	/**
	 * A usage limit for the summary; 0 means no limit.
	 *
	 * @since 0.1.0
	 * @param int $limit Limit.
	 */
	private static function limit( int $limit ): string {
		return 0 === $limit ? __( 'unlimited', 'wpswings-ai-connect' ) : (string) $limit;
	}

	/**
	 * Refuse a call the user could never make before it is stored for approval (section 16).
	 *
	 * @since 0.1.0
	 * @param mixed $input Input.
	 * @return bool|\WP_Error
	 */
	public function permission( $input = null ) {
		$allowed = parent::permission( $input );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$check = self::check( is_array( $input ) ? $input : array() );
		return is_wp_error( $check ) ? $check : true;
	}

	/**
	 * A change to an existing coupon acts on it as it was when the call was stored (section 16): a
	 * draft raised from 10% to 100% after the request is not published.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_fingerprint( array $input ): string {
		$id = isset( $input['id'] ) ? (int) $input['id'] : 0;
		return $id > 0 ? Fingerprint::post( $id ) : '';
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$coupon = self::check( $input );
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}
		$fields = array_intersect_key( $input, array_flip( CouponItem::FIELDS ) );
		$id     = (int) $coupon->get_id();

		if ( $id ) {
			if ( empty( $fields ) ) {
				return ContentItem::invalid( __( 'nothing to change.', 'wpswings-ai-connect' ), __( 'pass at least one field, e.g. amount.', 'wpswings-ai-connect' ) );
			}
			$before = Journal::capture( 'coupon', $id );
		} else {
			if ( empty( $fields['code'] ) ) {
				return ContentItem::invalid( __( 'a new coupon needs a code.', 'wpswings-ai-connect' ), __( 'pass code, or id to change an existing coupon.', 'wpswings-ai-connect' ) );
			}
			$coupon->set_status( 'draft' );
			$before = null;
		}

		$applied = CouponItem::apply( $coupon, $fields );
		if ( true !== $applied ) {
			return $applied;
		}
		try {
			$saved = (int) $coupon->save();
		} catch ( \Exception $e ) {
			return ContentItem::failed( new \WP_Error( 'coupon_save_failed', $e->getMessage() ), $this->name() );
		}
		if ( $saved <= 0 ) {
			return ContentItem::failed( new \WP_Error( 'coupon_save_failed', 'save() returned 0' ), $this->name() );
		}

		$summary = $id
			/* translators: 1: coupon id, 2: comma-separated field names. */
			? sprintf( __( 'Updated coupon %1$d: %2$s', 'wpswings-ai-connect' ), $saved, implode( ', ', array_keys( $fields ) ) )
			/* translators: %d: coupon id. */
			: sprintf( __( 'Created coupon %d', 'wpswings-ai-connect' ), $saved );
		$undo = $this->journal( $summary, array( Journal::change( 'coupon', $saved, $before ) ) );

		$output = array_merge(
			CouponItem::compact( new \WC_Coupon( $saved ) ),
			array(
				'created' => ! $id,
				'summary' => $summary,
			)
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * The coupon to change (or a new one), when the user may make this call.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return \WC_Coupon|\WP_Error
	 */
	private static function check( array $input ) {
		$id     = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$coupon = $id ? CouponItem::find( $id ) : new \WC_Coupon();
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}
		$status = isset( $input['status'] ) ? (string) $input['status'] : '';
		if ( in_array( $status, CouponItem::LIVE, true ) && ! current_user_can( 'publish_shop_coupons' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'Forbidden: publishing or scheduling a coupon needs the publish_shop_coupons capability.', 'wpswings-ai-connect' ),
				array(
					'status' => 403,
					'fix'    => __( 'save it as a draft for someone who can publish coupons.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $coupon;
	}
}
