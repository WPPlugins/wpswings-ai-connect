<?php
/**
 * Ability wps-ai/orders-add-note.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Orders;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Add a private note, or a note for the customer, to an order (docs/ARCHITECTURE.md, section 24).
 *
 * @since 0.1.0
 */
final class AddOrderNote extends AbstractAbility {

	/**
	 * Longest note.
	 */
	const MAX_NOTE = 2000;

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/orders-add-note';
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
		return __( 'Add an order note', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Add a note to a WooCommerce order. Notes are private to the shop staff unless customer_note is true: then the customer sees it and WooCommerce emails it to them, so the call waits until an administrator approves it; confirm the text with the user first. The note can be removed with wps-ai/undo, but an email already sent cannot.', 'wpswings-ai-connect' );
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
				'id'            => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'note'          => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => self::MAX_NOTE,
				),
				'customer_note' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'True shows the note to the customer and emails it to them.', 'wpswings-ai-connect' ),
				),
			),
			'required'             => array( 'id', 'note' ),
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
				'id'            => array( 'type' => 'integer' ),
				'note_id'       => array( 'type' => 'integer' ),
				'customer_note' => array( 'type' => 'boolean' ),
				'summary'       => array( 'type' => 'string' ),
				'undo_id'       => array( 'type' => 'string' ),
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
			'destructive' => false,
			'idempotent'  => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function approval_by_input(): bool {
		return true;
	}

	/**
	 * A customer note is emailed to the customer and cannot be recalled, so it waits for approval (section 16, WAIC-47).
	 * Private notes do not.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		return ! empty( $input['customer_note'] );
	}

	/**
	 * The order and the start of the note (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id   = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$note = ApprovalSummary::quote( Html::without_raw_text( isset( $input['note'] ) ? (string) $input['note'] : '' ), 100 );
		if ( ! empty( $input['customer_note'] ) ) {
			/* translators: 1: order id, 2: quoted note. */
			return sprintf( __( 'Email the customer of order %1$d this note: %2$s', 'wpswings-ai-connect' ), $id, $note );
		}
		/* translators: 1: order id, 2: quoted note. */
		return sprintf( __( 'Add a private note to order %1$d: %2$s', 'wpswings-ai-connect' ), $id, $note );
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
		$customer = ! empty( $input['customer_note'] );

		// Filtered for every user: a note written by the AI never carries scripts (section 24).
		$note = trim( wp_kses_post( Html::without_raw_text( (string) ( $input['note'] ?? '' ) ) ) );
		if ( '' === $note ) {
			return ContentItem::invalid( __( 'the note is empty after removing unsafe markup.', 'wpswings-ai-connect' ), __( 'pass the note as plain text.', 'wpswings-ai-connect' ) );
		}

		$note_id = (int) $order->add_order_note( $note, $customer ? 1 : 0, true );
		if ( $note_id <= 0 ) {
			return ContentItem::failed( new \WP_Error( 'order_note_failed', (string) $id ), $this->name() );
		}

		$summary = $customer
			/* translators: 1: note id, 2: order id. */
			? sprintf( __( 'Added customer note %1$d to order %2$d', 'wpswings-ai-connect' ), $note_id, $id )
			/* translators: 1: note id, 2: order id. */
			: sprintf( __( 'Added private note %1$d to order %2$d', 'wpswings-ai-connect' ), $note_id, $id );
		$undo = $this->journal( $summary, array( Journal::change( 'order_note', $note_id, null ) ) );

		$output = array(
			'id'            => $id,
			'note_id'       => $note_id,
			'customer_note' => $customer,
			'summary'       => $summary,
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}
}
