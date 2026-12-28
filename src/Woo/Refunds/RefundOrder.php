<?php
/**
 * Ability wps-ai/orders-refund.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Refunds;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Redactor;
use WPSwings\AIConnect\Safety\Untrusted;
use WPSwings\AIConnect\Woo\Orders\OrderItem;

defined( 'ABSPATH' ) || exit;

/**
 * Refund part or all of an order through WooCommerce, always after an administrator's approval
 * (docs/ARCHITECTURE.md, section 25).
 *
 * @since 0.1.0
 */
final class RefundOrder extends AbstractAbility {

	/**
	 * Longest reason.
	 */
	const MAX_REASON = 200;

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/orders-refund';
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
		return __( 'Refund an order', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Refund an amount of a paid WooCommerce order, with a reason the customer sees in WooCommerce\'s email. With refund_payment true the payment gateway sends the money back; otherwise the refund is only recorded and the money is returned outside the store. Every call waits until an administrator approves it, and a refund cannot be undone: confirm the order, amount and reason with the user first.', 'wpswings-ai-connect' );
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
				'id'             => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'amount'         => array(
					'type'        => 'string',
					'pattern'     => '^[0-9]+(\\.[0-9]+)?$',
					'maxLength'   => 20,
					'description' => __( 'Amount to refund in the order\'s currency, e.g. "12.50". At most what is left to refund.', 'wpswings-ai-connect' ),
				),
				'reason'         => array(
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => self::MAX_REASON,
					'description' => __( 'Why the order is refunded (plain text). The customer sees it.', 'wpswings-ai-connect' ),
				),
				'refund_payment' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'Send the money back through the order\'s payment gateway. False records the refund only.', 'wpswings-ai-connect' ),
				),
			),
			'required'             => array( 'id', 'amount', 'reason' ),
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
				'id'               => array( 'type' => 'integer' ),
				'refund_id'        => array( 'type' => 'integer' ),
				'amount'           => array( 'type' => 'string' ),
				'currency'         => array( 'type' => 'string' ),
				'reason'           => array( 'type' => 'string' ),
				'refunded_payment' => array( 'type' => 'boolean' ),
				'status'           => array( 'type' => 'string' ),
				'total_refunded'   => array( 'type' => 'string' ),
				'remaining'        => array( 'type' => 'string' ),
				'summary'          => array( 'type' => 'string' ),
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
			'idempotent'  => false,
		);
	}

	/**
	 * Refunds move money: every call waits for an administrator's approval (section 16, PRD section 9).
	 *
	 * @since 0.1.0
	 */
	public function requires_approval(): bool {
		return true;
	}

	/**
	 * The order, amount, currency, gateway and reason, so the administrator sees them before approving.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id     = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$order  = $id > 0 ? wc_get_order( $id ) : false;
		$amount = isset( $input['amount'] ) ? (string) $input['amount'] : '';
		// Summaries never hold email addresses or keys (section 16); the reason can quote a customer.
		$reason = isset( $input['reason'] ) ? Redactor::strip_secrets( sanitize_text_field( (string) $input['reason'] ) ) : '';
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}
		// The reason comes last: the summary is cut at 255 characters, and the cut must never
		// hide whether money is sent back.
		if ( empty( $input['refund_payment'] ) ) {
			/* translators: 1: amount, 2: currency code, 3: order id, 4: the refund reason. */
			return sprintf( __( 'Refund %1$s %2$s on order %3$d, recorded only (reason: %4$s)', 'wpswings-ai-connect' ), $amount, $order->get_currency(), $id, $reason );
		}
		$gateway = self::gateway( $order );
		/* translators: 1: amount, 2: currency code, 3: order id, 4: payment gateway title, 5: the refund reason. */
		return sprintf( __( 'Refund %1$s %2$s on order %3$d through %4$s (reason: %5$s)', 'wpswings-ai-connect' ), $amount, $order->get_currency(), $id, null === $gateway ? $order->get_payment_method_title() : $gateway->get_title(), $reason );
	}

	/**
	 * Refuse a request that could never succeed before it is stored for approval (section 16).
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
		$order = self::check( is_array( $input ) ? $input : array() );
		return is_wp_error( $order ) ? $order : true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		// Checked again: the order can change while the request waits for approval.
		$order = self::check( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$id       = (int) $order->get_id();
		$currency = (string) $order->get_currency();
		$amount   = self::amount( (string) $input['amount'] );
		$reason   = sanitize_text_field( (string) $input['reason'] );
		$payment  = ! empty( $input['refund_payment'] );

		$refund = wc_create_refund(
			array(
				'order_id'       => $id,
				'amount'         => $amount,
				'reason'         => $reason,
				'refund_payment' => $payment,
			)
		);
		if ( is_wp_error( $refund ) ) {
			if ( $payment ) {
				// The gateway may have paid before something after it failed (another plugin's hook):
				// WooCommerce then removes the refund record, so the store cannot tell. Never say the
				// money was not sent, or a retry could refund the customer twice.
				return new \WP_Error(
					'wps_ai_conflict',
					/* translators: %s: the error message. */
					sprintf( __( 'Conflict: no refund was recorded, but the payment gateway may already have sent the money back: %s', 'wpswings-ai-connect' ), Untrusted::wrap( $refund->get_error_message(), 'order:' . $id . '/gateway' ) ),
					array(
						'status' => 409,
						'fix'    => __( 'check the payment in the gateway\'s dashboard before anyone tries again. If the money was sent, record the refund with refund_payment false.', 'wpswings-ai-connect' ),
					)
				);
			}
			return ContentItem::failed( $refund, $this->name() );
		}
		if ( ! $refund instanceof \WC_Order_Refund ) {
			return ContentItem::failed( new \WP_Error( 'refund_failed', (string) $id ), $this->name() );
		}

		$fresh    = wc_get_order( $id );
		$fresh    = $fresh instanceof \WC_Order ? $fresh : $order;
		$decimals = wc_get_price_decimals();
		$summary  = $payment
			/* translators: 1: amount, 2: currency code, 3: order id. */
			? sprintf( __( 'Refunded %1$s %2$s on order %3$d through the payment gateway', 'wpswings-ai-connect' ), $amount, $currency, $id )
			/* translators: 1: amount, 2: currency code, 3: order id. */
			: sprintf( __( 'Recorded a refund of %1$s %2$s on order %3$d (money returned outside the store)', 'wpswings-ai-connect' ), $amount, $currency, $id );

		return array(
			'id'               => $id,
			'refund_id'        => (int) $refund->get_id(),
			'amount'           => $amount,
			'currency'         => $currency,
			'reason'           => (string) $refund->get_reason(),
			'refunded_payment' => (bool) $refund->get_refunded_payment(),
			'status'           => (string) $fresh->get_status(),
			'total_refunded'   => wc_format_decimal( $fresh->get_total_refunded(), $decimals ),
			'remaining'        => wc_format_decimal( $fresh->get_remaining_refund_amount(), $decimals ),
			'summary'          => $summary,
		);
	}

	/**
	 * Check the order, amount and gateway (section 25).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return \WC_Order|\WP_Error
	 */
	private static function check( array $input ) {
		$order = OrderItem::find( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$id = (int) $order->get_id();
		if ( ! $order->is_paid() && null === $order->get_date_paid() ) {
			return ContentItem::invalid(
				/* translators: 1: order id, 2: order status. */
				sprintf( __( 'order %1$d (%2$s) was never paid, so there is nothing to refund.', 'wpswings-ai-connect' ), $id, $order->get_status() ),
				__( 'to stop the order, cancel it with wps-ai/orders-update-status.', 'wpswings-ai-connect' )
			);
		}

		$decimals = wc_get_price_decimals();
		$raw      = isset( $input['amount'] ) ? (string) $input['amount'] : '';
		$dot      = strpos( $raw, '.' );
		if ( false !== $dot && strlen( $raw ) - $dot - 1 > $decimals ) {
			return ContentItem::invalid(
				/* translators: 1: amount, 2: number of decimals. */
				sprintf( __( 'amount %1$s has more than the store\'s %2$d decimals.', 'wpswings-ai-connect' ), $raw, $decimals ),
				__( 'round the amount to the store\'s decimals.', 'wpswings-ai-connect' )
			);
		}
		$remaining = (float) $order->get_remaining_refund_amount();
		if ( self::cents( $raw, $decimals ) <= 0 || self::cents( $raw, $decimals ) > self::cents( (string) $remaining, $decimals ) ) {
			return ContentItem::invalid(
				/* translators: 1: amount, 2: order id, 3: amount left to refund, 4: currency code. */
				sprintf( __( 'amount %1$s must be more than 0 and at most what is left to refund on order %2$d: %3$s %4$s.', 'wpswings-ai-connect' ), $raw, $id, wc_format_decimal( $remaining, $decimals ), $order->get_currency() ),
				__( 'refund at most the amount left; an order with nothing left cannot be refunded again.', 'wpswings-ai-connect' )
			);
		}

		if ( ! empty( $input['refund_payment'] ) ) {
			$gateway = self::gateway( $order );
			if ( null === $gateway || ! $gateway->can_refund_order( $order ) ) {
				$title = trim( $order->get_payment_method_title() );
				return ContentItem::invalid(
					'' === $title
						/* translators: %d: order id. */
						? sprintf( __( 'order %d has no payment method that can refund it automatically.', 'wpswings-ai-connect' ), $id )
						/* translators: 1: order id, 2: payment method title. */
						: sprintf( __( 'the payment method of order %1$d (%2$s) cannot refund it automatically.', 'wpswings-ai-connect' ), $id, $title ),
					__( 'refund with refund_payment false and return the money outside the store, or refund in wp-admin.', 'wpswings-ai-connect' )
				);
			}
		}
		return $order;
	}

	/**
	 * The order's payment gateway, when it is still installed.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function gateway( \WC_Order $order ): ?\WC_Payment_Gateway {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$method   = (string) $order->get_payment_method();
		return '' !== $method && isset( $gateways[ $method ] ) && $gateways[ $method ] instanceof \WC_Payment_Gateway ? $gateways[ $method ] : null;
	}

	/**
	 * An amount in the store's smallest unit, for exact comparison.
	 *
	 * @param string $amount   Amount.
	 * @param int    $decimals Store decimals.
	 */
	private static function cents( string $amount, int $decimals ): int {
		return (int) round( (float) $amount * pow( 10, $decimals ) );
	}

	/**
	 * The amount as WooCommerce stores it, with the store's decimals.
	 *
	 * @param string $amount Amount.
	 */
	private static function amount( string $amount ): string {
		return wc_format_decimal( $amount, wc_get_price_decimals() );
	}
}
