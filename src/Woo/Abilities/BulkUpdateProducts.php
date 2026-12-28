<?php
/**
 * Ability wps-ai/products-bulk-update.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo\Abilities;

use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Jobs\BulkAbility;
use WPSwings\AIConnect\Jobs\Jobs;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Journal;
use WPSwings\AIConnect\Woo\ProductItem;

defined( 'ABSPATH' ) || exit;

/**
 * Change prices or stock of up to 1,000 products or variations in a background job
 * (docs/ARCHITECTURE.md, sections 18 and 23).
 *
 * @since 0.1.0
 */
final class BulkUpdateProducts extends BulkAbility {

	/**
	 * Pairs that cannot be given together.
	 */
	const EXCLUSIVE = array(
		array( 'regular_price', 'regular_price_percent' ),
		array( 'sale_price', 'sale_percent_off' ),
		array( 'stock_quantity', 'stock_change' ),
	);

	/**
	 * The product field each relative change sets.
	 */
	const FIELD_OF = array(
		'regular_price_percent' => 'regular_price',
		'sale_percent_off'      => 'sale_price',
		'stock_change'          => 'stock_quantity',
	);

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/products-bulk-update';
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
		return __( 'Bulk update product prices and stock', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Change prices or stock of up to 1,000 products or variations at once in a background job: set or change regular prices by percent, set a sale price or a percent off, set or add to stock. Returns a job_id; check progress with wps-ai/job-status. Each changed item can be undone with wps-ai/undo.', 'wpswings-ai-connect' );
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
		$fields = ProductItem::field_schema();
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'ids'     => array(
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'minItems'    => 1,
					'maxItems'    => Jobs::MAX_ITEMS,
					'uniqueItems' => true,
				),
				'changes' => array(
					'type'                 => 'object',
					'properties'           => array(
						'regular_price'         => $fields['regular_price'],
						'regular_price_percent' => array(
							'type'    => 'number',
							'minimum' => -99,
							'maximum' => 1000,
						),
						'sale_price'            => $fields['sale_price'],
						'sale_percent_off'      => array(
							'type'    => 'number',
							'minimum' => 1,
							'maximum' => 99,
						),
						'stock_quantity'        => $fields['stock_quantity'],
						'stock_change'          => array(
							'type'    => 'integer',
							'minimum' => -1000000,
							'maximum' => 1000000,
						),
						'stock_status'          => $fields['stock_status'],
						'manage_stock'          => $fields['manage_stock'],
					),
					'minProperties'        => 1,
					'additionalProperties' => false,
				),
			),
			'required'             => array( 'ids', 'changes' ),
			'additionalProperties' => false,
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
	 * {@inheritdoc}
	 */
	public function approval_by_input(): bool {
		return true;
	}

	/**
	 * Price and sale changes wait for approval; stock-only changes do not (section 16, WAIC-47).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		return array() !== array_intersect( array_keys( $changes ), array( 'regular_price', 'regular_price_percent', 'sale_price', 'sale_percent_off' ) );
	}

	/**
	 * How many products, which ones and each change (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$ids      = isset( $input['ids'] ) && is_array( $input['ids'] ) ? $input['ids'] : array();
		$changes  = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		$currency = get_woocommerce_currency();
		$parts    = array();
		foreach ( $changes as $key => $value ) {
			if ( 'regular_price' === $key ) {
				/* translators: 1: price, 2: currency code. */
				$parts[] = sprintf( __( 'regular price %1$s %2$s', 'wpswings-ai-connect' ), (string) $value, $currency );
			} elseif ( 'regular_price_percent' === $key ) {
				/* translators: %s: signed percent, e.g. +10. */
				$parts[] = sprintf( __( 'regular price %s%%', 'wpswings-ai-connect' ), sprintf( '%+g', (float) $value ) );
			} elseif ( 'sale_price' === $key ) {
				/* translators: 1: price, 2: currency code. */
				$parts[] = '' === (string) $value ? __( 'sale price removed', 'wpswings-ai-connect' ) : sprintf( __( 'sale price %1$s %2$s', 'wpswings-ai-connect' ), (string) $value, $currency );
			} elseif ( 'sale_percent_off' === $key ) {
				/* translators: %s: percent. */
				$parts[] = sprintf( __( 'sale %s%% off', 'wpswings-ai-connect' ), sprintf( '%g', (float) $value ) );
			} elseif ( is_scalar( $value ) ) {
				$parts[] = $key . ' ' . ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value );
			}
		}
		$count = count( $ids );
		/* translators: 1: number of products, 2: their ids, 3: the changes. */
		return sprintf( _n( 'Change %1$d product (%2$s): %3$s', 'Change %1$d products (%2$s): %3$s', $count, 'wpswings-ai-connect' ), $count, ApprovalSummary::ids( $ids ), ApprovalSummary::join( $parts ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$ids     = array_values( array_unique( array_map( 'intval', isset( $input['ids'] ) ? (array) $input['ids'] : array() ) ) );
		$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		if ( empty( $changes ) ) {
			return ContentItem::invalid( __( 'changes has nothing to change.', 'wpswings-ai-connect' ), __( 'give at least one price or stock change.', 'wpswings-ai-connect' ) );
		}
		foreach ( self::EXCLUSIVE as $pair ) {
			if ( isset( $changes[ $pair[0] ], $changes[ $pair[1] ] ) ) {
				return ContentItem::invalid(
					/* translators: 1: field name, 2: field name. */
					sprintf( __( '%1$s and %2$s cannot be given together.', 'wpswings-ai-connect' ), $pair[0], $pair[1] ),
					__( 'keep one of them.', 'wpswings-ai-connect' )
				);
			}
		}

		$summary = sprintf(
			/* translators: 1: number of products, 2: comma-separated field names. */
			_n( 'Update %1$d product: %2$s', 'Update %1$d products: %2$s', count( $ids ), 'wpswings-ai-connect' ),
			count( $ids ),
			implode( ', ', array_keys( $changes ) )
		);
		return $this->start( $ids, array( 'changes' => $changes ), $summary );
	}

	/**
	 * Change one product or variation, checked and journaled like products-save.
	 *
	 * @param int                  $id    Product or variation id.
	 * @param array<string, mixed> $input The job's input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run_item( int $id, array $input ) {
		$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		$product = ProductItem::find( $id );
		if ( is_wp_error( $product ) ) {
			return $product;
		}

		// Values worked out and saved by the job runner before the first try (relative changes).
		$fields = isset( $input['target'] ) && is_array( $input['target'] ) ? $input['target'] : self::fields( $product, $changes );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$before  = Journal::capture( 'product', $id );
		$applied = ProductItem::apply( $product, $fields );
		if ( true !== $applied ) {
			return $applied;
		}
		try {
			$product->save();
		} catch ( \Exception $e ) {
			return ContentItem::failed( new \WP_Error( 'product_save_failed', $e->getMessage() ), $this->name() );
		}

		/* translators: 1: product id, 2: comma-separated field names. */
		$summary = sprintf( __( 'Updated product %1$d: %2$s', 'wpswings-ai-connect' ), $id, implode( ', ', array_keys( $fields ) ) );
		$undo    = $this->journal( $summary, array( Journal::change( 'product', $id, $before ) ) );
		$output  = array(
			'id'      => $id,
			'summary' => $summary,
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * A percent price change or added stock depends on the item's current values, so its new values
	 * are worked out before it is written and saved by the job runner (section 18): a second run after
	 * a crash sets the same values instead of applying the change again.
	 *
	 * @since 0.1.0
	 * @param int                  $id    Product or variation id.
	 * @param array<string, mixed> $input The job's input.
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function target( int $id, array $input ) {
		$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		if ( array() === array_intersect_key( $changes, array_flip( array( 'regular_price_percent', 'sale_percent_off', 'stock_change' ) ) ) ) {
			return null;
		}
		$product = ProductItem::find( $id );
		return is_wp_error( $product ) ? $product : self::fields( $product, $changes );
	}

	/**
	 * The item's fields: percent and relative changes worked out from its current values, after
	 * checking that its type takes them.
	 *
	 * @since 0.1.0
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $changes The job's changes.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function fields( \WC_Product $product, array $changes ) {
		$touched = array();
		foreach ( array_keys( $changes ) as $key ) {
			$touched[] = isset( self::FIELD_OF[ $key ] ) ? self::FIELD_OF[ $key ] : $key;
		}
		$type = ProductItem::check_type( $product, array_unique( $touched ) );
		if ( true !== $type ) {
			return $type;
		}

		$fields   = array_intersect_key( $changes, array_flip( array( 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'manage_stock' ) ) );
		$decimals = wc_get_price_decimals();
		$regular  = (string) $product->get_regular_price( 'edit' );

		if ( isset( $changes['regular_price_percent'] ) ) {
			if ( '' === $regular ) {
				return self::no_regular_price( $product );
			}
			$regular                 = self::price( (float) $regular * ( 1 + (float) $changes['regular_price_percent'] / 100 ), $decimals );
			$fields['regular_price'] = $regular;
		} elseif ( isset( $fields['regular_price'] ) ) {
			$regular = (string) $fields['regular_price'];
		}

		if ( isset( $changes['sale_percent_off'] ) ) {
			if ( '' === $regular ) {
				return self::no_regular_price( $product );
			}
			$fields['sale_price'] = self::price( (float) $regular * ( 1 - (float) $changes['sale_percent_off'] / 100 ), $decimals );
		}
		// A percent change never makes a product free: the item fails instead.
		foreach ( array( 'regular_price', 'sale_price' ) as $key ) {
			if ( ( 'regular_price' === $key ? isset( $changes['regular_price_percent'] ) : isset( $changes['sale_percent_off'] ) ) && (float) $fields[ $key ] <= 0 ) {
				return ContentItem::invalid(
					/* translators: 1: product id, 2: price field. */
					sprintf( __( 'the change would set the %2$s of product %1$d to 0 or less.', 'wpswings-ai-connect' ), (int) $product->get_id(), $key ),
					__( 'use a smaller percent, or set this product\'s price with wps-ai/products-save.', 'wpswings-ai-connect' )
				);
			}
		}

		if ( isset( $changes['stock_change'] ) ) {
			// Counting from 0 would quietly turn stock tracking on and could leave negative stock.
			if ( ! $product->get_manage_stock( 'edit' ) ) {
				return ContentItem::invalid(
					/* translators: %d: product id. */
					sprintf( __( 'stock is not managed for product %d, so stock_change has nothing to change.', 'wpswings-ai-connect' ), (int) $product->get_id() ),
					__( 'use stock_quantity (with manage_stock true) to start tracking its stock.', 'wpswings-ai-connect' )
				);
			}
			$fields['stock_quantity'] = (int) $product->get_stock_quantity( 'edit' ) + (int) $changes['stock_change'];
		}
		return $fields;
	}

	/**
	 * A price as WooCommerce stores it, rounded to the store's decimals.
	 *
	 * @since 0.1.0
	 * @param float $value    Price.
	 * @param int   $decimals Decimals.
	 */
	private static function price( float $value, int $decimals ): string {
		return (string) wc_format_decimal( max( 0, round( $value, $decimals ) ), $decimals, true );
	}

	/**
	 * Error for a percent change on an item without a regular price.
	 *
	 * @since 0.1.0
	 * @param \WC_Product $product Product.
	 */
	private static function no_regular_price( \WC_Product $product ): \WP_Error {
		return ContentItem::invalid(
			/* translators: %d: product id. */
			sprintf( __( 'product %d has no regular price to work from.', 'wpswings-ai-connect' ), (int) $product->get_id() ),
			__( 'set its regular price first.', 'wpswings-ai-connect' )
		);
	}
}
