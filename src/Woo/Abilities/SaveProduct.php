<?php
/**
 * Ability wps-ai/products-save.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Abilities;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Fingerprint;
use WPSwings\AIConnect\Safety\Journal;
use WPSwings\AIConnect\Woo\ProductItem;

defined( 'ABSPATH' ) || exit;

/**
 * Create a simple product, or change a product or variation (docs/ARCHITECTURE.md, section 23).
 *
 * @since 0.1.0
 */
final class SaveProduct extends AbstractAbility {

	/**
	 * Statuses in which shoppers can see a product: saving one, or changing its price, waits for approval.
	 */
	const LIVE = array( 'publish', 'private' );

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/products-save';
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
		return __( 'Save a product', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Create a simple WooCommerce product (no id; name required, saved as draft unless status is given), or change a product or variation by id: name, status, descriptions, SKU, prices, stock and categories. Prices are strings in the store currency. Publishing a product, or changing the price of one shoppers can see, waits until an administrator approves it. The change can be undone with wps-ai/undo.', 'wpswings-ai-connect' );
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
				ProductItem::field_schema()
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
				ProductItem::schema_properties(),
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
		return 'edit_products';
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
	 * A change to an existing product or variation acts on it as it was when the call was stored
	 * (section 16): a draft edited to a lower price after the request is not published.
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
	 */
	public function approval_by_input(): bool {
		return true;
	}

	/**
	 * Publishing a product (status publish or private) waits for approval (section 16, WAIC-47), and so
	 * does a price change on a product or variation that is published or private (WAIC-75).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		if ( isset( $input['status'] ) && in_array( $input['status'], self::LIVE, true ) ) {
			return true;
		}
		if ( ! array_key_exists( 'regular_price', $input ) && ! array_key_exists( 'sale_price', $input ) ) {
			return false;
		}
		// A price change on a product shoppers can see goes live at once (from WAIC-75).
		$product = isset( $input['id'] ) ? wc_get_product( (int) $input['id'] ) : false;
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		$status = $product->is_type( 'variation' ) ? get_post_status( $product->get_parent_id() ) : $product->get_status();
		return in_array( $status, self::LIVE, true );
	}

	/**
	 * The product and its status and price changes, old and new (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id       = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$product  = $id > 0 ? wc_get_product( $id ) : false;
		$product  = $product instanceof \WC_Product ? $product : null;
		$currency = get_woocommerce_currency();
		$parts    = array();
		if ( isset( $input['status'] ) ) {
			/* translators: %s: the change, e.g. draft → publish. */
			$parts[] = sprintf( __( 'status %s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $product ? $product->get_status() : '', (string) $input['status'] ) );
			// Publishing an existing product: show the price shoppers will pay, also when it is not changed.
			if ( null !== $product && ! array_key_exists( 'regular_price', $input ) && ! array_key_exists( 'sale_price', $input ) && in_array( $input['status'], self::LIVE, true ) ) {
				$price = (string) $product->get_price( 'edit' );
				/* translators: 1: price, 2: currency code. */
				$parts[] = sprintf( __( 'price %1$s %2$s', 'wpswings-ai-connect' ), '' === $price ? __( 'none', 'wpswings-ai-connect' ) : $price, $currency );
			}
		}
		if ( array_key_exists( 'regular_price', $input ) ) {
			/* translators: 1: the change, e.g. 44.99 → 46.99, 2: currency code. */
			$parts[] = sprintf( __( 'regular price %1$s %2$s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $product ? (string) $product->get_regular_price() : '', (string) $input['regular_price'] ), $currency );
		}
		if ( array_key_exists( 'sale_price', $input ) ) {
			/* translators: 1: the change, e.g. none → 39.99, 2: currency code. */
			$parts[] = sprintf( __( 'sale price %1$s %2$s', 'wpswings-ai-connect' ), ApprovalSummary::change( null !== $product ? (string) $product->get_sale_price() : '', (string) $input['sale_price'] ), $currency );
		}
		// A new product's name is in the summary already.
		$other = array_diff( array_keys( $input ), null === $product ? array( 'id', 'name', 'status', 'regular_price', 'sale_price' ) : array( 'id', 'status', 'regular_price', 'sale_price' ) );
		if ( array() !== $other ) {
			/* translators: %s: field names. */
			$parts[] = sprintf( __( 'also %s', 'wpswings-ai-connect' ), implode( ', ', $other ) );
		}
		if ( null === $product ) {
			/* translators: 1: quoted product name, 2: the changes. */
			return sprintf( __( 'Create the product %1$s: %2$s', 'wpswings-ai-connect' ), ApprovalSummary::quote( isset( $input['name'] ) ? (string) $input['name'] : '' ), ApprovalSummary::join( $parts ) );
		}
		/* translators: 1: quoted product name, 2: product id, 3: the changes. */
		return sprintf( __( 'Change the product %1$s (%2$d): %3$s', 'wpswings-ai-connect' ), ApprovalSummary::quote( $product->get_name() ), $id, ApprovalSummary::join( $parts ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$fields = array_intersect_key( $input, array_flip( ProductItem::FIELDS ) );
		$id     = isset( $input['id'] ) ? (int) $input['id'] : 0;

		if ( $id ) {
			$product = ProductItem::find( $id );
			if ( is_wp_error( $product ) ) {
				return $product;
			}
			if ( empty( $fields ) ) {
				return ContentItem::invalid( __( 'nothing to change.', 'wpswings-ai-connect' ), __( 'pass at least one field, e.g. regular_price.', 'wpswings-ai-connect' ) );
			}
			$before = Journal::capture( 'product', $id );
		} else {
			if ( empty( $fields['name'] ) ) {
				return ContentItem::invalid( __( 'a new product needs a name.', 'wpswings-ai-connect' ), __( 'pass name, or id to change an existing product.', 'wpswings-ai-connect' ) );
			}
			$product = new \WC_Product_Simple();
			$product->set_status( 'draft' );
			$before = null;
		}

		$applied = ProductItem::apply( $product, $fields );
		if ( true !== $applied ) {
			return $applied;
		}
		try {
			$saved = (int) $product->save();
		} catch ( \Exception $e ) {
			return ContentItem::failed( new \WP_Error( 'product_save_failed', $e->getMessage() ), $this->name() );
		}
		if ( $saved <= 0 ) {
			return ContentItem::failed( new \WP_Error( 'product_save_failed', 'save() returned 0' ), $this->name() );
		}

		$summary = $id
			/* translators: 1: product id, 2: comma-separated field names. */
			? sprintf( __( 'Updated product %1$d: %2$s', 'wpswings-ai-connect' ), $saved, implode( ', ', array_keys( $fields ) ) )
			/* translators: %d: product id. */
			: sprintf( __( 'Created product %d', 'wpswings-ai-connect' ), $saved );
		$undo = $this->journal( $summary, array( Journal::change( 'product', $saved, $before ) ) );

		$fresh  = wc_get_product( $saved );
		$output = array_merge(
			ProductItem::compact( $fresh instanceof \WC_Product ? $fresh : $product ),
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
}
