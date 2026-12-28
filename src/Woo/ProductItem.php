<?php
/**
 * Finding, showing and changing products.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo;

use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Shared product helpers of the WooCommerce tools, through WooCommerce's CRUD only
 * (docs/ARCHITECTURE.md, section 23).
 *
 * @since 0.1.0
 */
final class ProductItem {

	/**
	 * Fields products-save and the bulk job can change.
	 */
	const FIELDS = array( 'name', 'status', 'description', 'short_description', 'sku', 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'stock_status', 'category_ids' );

	/**
	 * Fields a variation takes.
	 */
	const VARIATION_FIELDS = array( 'sku', 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'stock_status', 'description', 'status' );

	/**
	 * Price fields.
	 */
	const PRICE_FIELDS = array( 'regular_price', 'sale_price' );

	/**
	 * Stock fields.
	 */
	const STOCK_FIELDS = array( 'manage_stock', 'stock_quantity', 'stock_status' );

	/**
	 * Stock statuses.
	 */
	const STOCK_STATUSES = array( 'instock', 'outofstock', 'onbackorder' );

	/**
	 * A product or variation the current user can edit.
	 *
	 * @since 0.1.0
	 * @param int $id Product or variation id.
	 * @return \WC_Product|\WP_Error
	 */
	public static function find( int $id ) {
		$product = $id > 0 ? wc_get_product( $id ) : false;
		if ( ! $product instanceof \WC_Product || ! current_user_can( 'edit_post', self::owner_id( $product ) ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: product id. */
				sprintf( __( 'Not found: there is no product %d you can edit.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'find products with wps-ai/products-search.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $product;
	}

	/**
	 * The post whose permissions apply: the parent product for a variation.
	 *
	 * @since 0.1.0
	 * @param \WC_Product $product Product.
	 */
	public static function owner_id( \WC_Product $product ): int {
		return $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
	}

	/**
	 * The search fields of a product.
	 *
	 * @since 0.1.0
	 * @param \WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	public static function compact( \WC_Product $product ): array {
		$id     = (int) $product->get_id();
		$manage = (bool) $product->get_manage_stock();
		return array(
			'id'             => $id,
			'name'           => Untrusted::wrap( (string) $product->get_name(), 'product:' . $id . '/name' ),
			'type'           => $product->get_type(),
			'status'         => (string) $product->get_status(),
			'sku'            => '' === (string) $product->get_sku() ? '' : Untrusted::wrap( (string) $product->get_sku(), 'product:' . $id . '/sku' ),
			'price'          => (string) $product->get_price(),
			'regular_price'  => (string) $product->get_regular_price(),
			'sale_price'     => (string) $product->get_sale_price(),
			'manage_stock'   => $manage,
			'stock_quantity' => $manage ? (int) $product->get_stock_quantity() : null,
			'stock_status'   => (string) $product->get_stock_status(),
			'variations'     => $product->is_type( 'variable' ) ? count( $product->get_children() ) : 0,
			'link'           => (string) $product->get_permalink(),
		);
	}

	/**
	 * JSON Schema properties of compact().
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function schema_properties(): array {
		return array(
			'id'             => array( 'type' => 'integer' ),
			'name'           => array( 'type' => 'string' ),
			'type'           => array( 'type' => 'string' ),
			'status'         => array( 'type' => 'string' ),
			'sku'            => array( 'type' => 'string' ),
			'price'          => array( 'type' => 'string' ),
			'regular_price'  => array( 'type' => 'string' ),
			'sale_price'     => array( 'type' => 'string' ),
			'manage_stock'   => array( 'type' => 'boolean' ),
			'stock_quantity' => array( 'type' => array( 'integer', 'null' ) ),
			'stock_status'   => array( 'type' => 'string' ),
			'variations'     => array( 'type' => 'integer' ),
			'link'           => array( 'type' => 'string' ),
		);
	}

	/**
	 * JSON Schema properties of the writable fields, shared by products-save and the bulk job.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function field_schema(): array {
		$price = array(
			'type'        => 'string',
			'pattern'     => '^([0-9]+(\.[0-9]+)?)?$',
			'maxLength'   => 20,
			'description' => __( 'Decimal number as a string, e.g. "19.99"; "" removes it.', 'wpswings-ai-connect' ),
		);
		return array(
			'name'              => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'status'            => array(
				'type' => 'string',
				'enum' => array( 'draft', 'pending', 'publish', 'private' ),
			),
			'description'       => array(
				'type'      => 'string',
				'maxLength' => 50000,
			),
			'short_description' => array(
				'type'      => 'string',
				'maxLength' => 5000,
			),
			'sku'               => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'regular_price'     => $price,
			'sale_price'        => $price,
			'manage_stock'      => array( 'type' => 'boolean' ),
			'stock_quantity'    => array(
				'type'    => 'integer',
				'minimum' => -1000000,
				'maximum' => 1000000,
			),
			'stock_status'      => array(
				'type' => 'string',
				'enum' => self::STOCK_STATUSES,
			),
			'category_ids'      => array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems'    => 50,
				'uniqueItems' => true,
			),
		);
	}

	/**
	 * Check and set fields on a product, without saving. The caller saves and journals.
	 *
	 * @since 0.1.0
	 * @param \WC_Product          $product Product or variation.
	 * @param array<string, mixed> $fields  Fields from FIELDS.
	 * @return true|\WP_Error
	 */
	public static function apply( \WC_Product $product, array $fields ) {
		$fields = array_intersect_key( $fields, array_flip( self::FIELDS ) );
		// Filtered for every user: WooCommerce prints the SKU on the product page without escaping,
		// and the name in many places (section 10.5).
		if ( isset( $fields['name'] ) ) {
			$fields['name'] = Html::filter( (string) $fields['name'] );
		}
		if ( isset( $fields['sku'] ) ) {
			$fields['sku'] = wc_clean( (string) $fields['sku'] );
		}
		$check = self::check( $product, $fields );
		if ( true !== $check ) {
			return $check;
		}

		try {
			if ( isset( $fields['name'] ) ) {
				$product->set_name( (string) $fields['name'] );
			}
			if ( isset( $fields['status'] ) ) {
				$product->set_status( (string) $fields['status'] );
			}
			if ( isset( $fields['description'] ) ) {
				$product->set_description( Html::filter( (string) $fields['description'] ) );
			}
			if ( isset( $fields['short_description'] ) ) {
				$product->set_short_description( Html::filter( (string) $fields['short_description'] ) );
			}
			if ( isset( $fields['sku'] ) ) {
				$product->set_sku( (string) $fields['sku'] );
			}
			if ( isset( $fields['regular_price'] ) ) {
				$product->set_regular_price( wc_format_decimal( (string) $fields['regular_price'] ) );
			}
			if ( isset( $fields['sale_price'] ) ) {
				$product->set_sale_price( wc_format_decimal( (string) $fields['sale_price'] ) );
			}
			if ( isset( $fields['manage_stock'] ) ) {
				$product->set_manage_stock( (bool) $fields['manage_stock'] );
			}
			if ( isset( $fields['stock_quantity'] ) ) {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( (int) $fields['stock_quantity'] );
			}
			if ( isset( $fields['stock_status'] ) ) {
				$product->set_stock_status( (string) $fields['stock_status'] );
			}
			if ( isset( $fields['category_ids'] ) ) {
				$product->set_category_ids( array_map( 'intval', (array) $fields['category_ids'] ) );
			}
		} catch ( \WC_Data_Exception $e ) {
			return ContentItem::invalid( wp_strip_all_tags( $e->getMessage() ), __( 'check the value and try again.', 'wpswings-ai-connect' ) );
		}
		return true;
	}

	/**
	 * Fields the product type takes: variations take fewer, variable and grouped products have no
	 * own prices or stock, external products have no stock.
	 *
	 * @since 0.1.0
	 * @param \WC_Product $product Product.
	 * @param string[]    $keys    Field names.
	 * @return true|\WP_Error
	 */
	public static function check_type( \WC_Product $product, array $keys ) {
		if ( $product->is_type( 'variation' ) ) {
			$extra = array_diff( $keys, self::VARIATION_FIELDS );
			if ( ! empty( $extra ) ) {
				return ContentItem::invalid(
					/* translators: %s: comma-separated field names. */
					sprintf( __( 'a variation does not take %s.', 'wpswings-ai-connect' ), implode( ', ', $extra ) ),
					__( 'change those on the parent product.', 'wpswings-ai-connect' )
				);
			}
		} elseif ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			$blocked = array_intersect( $keys, array_merge( self::PRICE_FIELDS, self::STOCK_FIELDS ) );
			if ( ! empty( $blocked ) ) {
				return ContentItem::invalid(
					/* translators: 1: product type, 2: comma-separated field names. */
					sprintf( __( 'a %1$s product does not take %2$s.', 'wpswings-ai-connect' ), $product->get_type(), implode( ', ', $blocked ) ),
					__( 'set prices and stock on its variations or child products.', 'wpswings-ai-connect' )
				);
			}
		} elseif ( $product->is_type( 'external' ) && array_intersect( $keys, self::STOCK_FIELDS ) ) {
			return ContentItem::invalid( __( 'an external product has no stock.', 'wpswings-ai-connect' ), __( 'leave out the stock fields.', 'wpswings-ai-connect' ) );
		}
		return true;
	}

	/**
	 * The rules of apply(): fields the product type takes, prices, stock, SKU, categories and publishing.
	 *
	 * @since 0.1.0
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $fields  Fields.
	 * @return true|\WP_Error
	 */
	private static function check( \WC_Product $product, array $fields ) {
		$id   = (int) $product->get_id();
		$type = self::check_type( $product, array_keys( $fields ) );
		if ( true !== $type ) {
			return $type;
		}
		if ( $product->is_type( 'variation' ) && isset( $fields['status'] ) && ! in_array( $fields['status'], array( 'publish', 'private' ), true ) ) {
			return ContentItem::invalid( __( 'a variation\'s status is publish (enabled) or private (disabled).', 'wpswings-ai-connect' ), __( 'use publish or private.', 'wpswings-ai-connect' ) );
		}

		$regular = isset( $fields['regular_price'] ) ? (string) $fields['regular_price'] : (string) $product->get_regular_price( 'edit' );
		$sale    = isset( $fields['sale_price'] ) ? (string) $fields['sale_price'] : (string) $product->get_sale_price( 'edit' );
		if ( '' !== $sale && ( '' === $regular || (float) $sale >= (float) $regular ) ) {
			return ContentItem::invalid(
				/* translators: 1: sale price, 2: regular price. */
				sprintf( __( 'the sale price (%1$s) must be below the regular price (%2$s).', 'wpswings-ai-connect' ), $sale, '' === $regular ? '-' : $regular ),
				__( 'lower the sale price, raise the regular price, or pass sale_price "" to end the sale.', 'wpswings-ai-connect' )
			);
		}

		$stock_given = isset( $fields['stock_quantity'] ) || ! empty( $fields['manage_stock'] );
		if ( $stock_given && 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
			return ContentItem::invalid( __( 'stock management is turned off for this store.', 'wpswings-ai-connect' ), __( 'turn it on under WooCommerce, Settings, Products, Inventory, or use stock_status.', 'wpswings-ai-connect' ) );
		}
		$managed = isset( $fields['stock_quantity'] ) || ( isset( $fields['manage_stock'] ) ? (bool) $fields['manage_stock'] : (bool) $product->get_manage_stock( 'edit' ) );
		if ( isset( $fields['stock_status'] ) && $managed ) {
			return ContentItem::invalid( __( 'the stock status follows the quantity while stock is managed.', 'wpswings-ai-connect' ), __( 'set stock_quantity instead, or pass manage_stock false with the status.', 'wpswings-ai-connect' ) );
		}

		if ( isset( $fields['sku'] ) && '' !== $fields['sku'] ) {
			$owner = (int) wc_get_product_id_by_sku( (string) $fields['sku'] );
			if ( 0 !== $owner && $owner !== $id ) {
				return ContentItem::invalid(
					/* translators: %d: product id. */
					sprintf( __( 'product %d already has this SKU.', 'wpswings-ai-connect' ), $owner ),
					__( 'use another SKU.', 'wpswings-ai-connect' )
				);
			}
		}

		if ( isset( $fields['category_ids'] ) ) {
			if ( ! current_user_can( 'assign_product_terms' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
				return ContentItem::invalid( __( 'you cannot assign product categories.', 'wpswings-ai-connect' ), __( 'leave out category_ids.', 'wpswings-ai-connect' ) );
			}
			foreach ( (array) $fields['category_ids'] as $term_id ) {
				if ( ! get_term( (int) $term_id, 'product_cat' ) instanceof \WP_Term ) {
					return ContentItem::invalid(
						/* translators: %d: term id. */
						sprintf( __( 'there is no product category %d.', 'wpswings-ai-connect' ), (int) $term_id ),
						__( 'list product categories with wps-ai/terms-list (taxonomy product_cat).', 'wpswings-ai-connect' )
					);
				}
			}
		}

		// Published and private both need publish_products, as core's post screen does.
		$publishing = isset( $fields['status'] ) && in_array( $fields['status'], array( 'publish', 'private' ), true ) && ! $product->is_type( 'variation' ) && $fields['status'] !== $product->get_status( 'edit' );
		if ( $publishing && ! current_user_can( 'publish_products' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'Permission denied: you cannot publish products.', 'wpswings-ai-connect' ),
				array(
					'status' => 403,
					'fix'    => __( 'save it as pending for review instead.', 'wpswings-ai-connect' ),
				)
			);
		}
		return true;
	}
}
