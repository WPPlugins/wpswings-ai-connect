<?php
/**
 * The product snapshot type of the undo journal.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo;

use WPSwings\AIConnect\Abilities\Content\Trash;
use WPSwings\AIConnect\Safety\JournalType;

defined( 'ABSPATH' ) || exit;

/**
 * Captures and reverts products and variations through WooCommerce's CRUD
 * (docs/ARCHITECTURE.md, section 23).
 *
 * @since 0.1.0
 */
final class ProductJournal implements JournalType {

	/**
	 * {@inheritdoc}
	 *
	 * @param int $id Product or variation id.
	 */
	public function capture( int $id ): ?array {
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$categories = array_map( 'intval', $product->get_category_ids( 'edit' ) );
		sort( $categories );
		return array(
			'type'              => $product->get_type(),
			'parent_id'         => (int) $product->get_parent_id( 'edit' ),
			'name'              => (string) $product->get_name( 'edit' ),
			'status'            => (string) $product->get_status( 'edit' ),
			'description'       => (string) $product->get_description( 'edit' ),
			'short_description' => (string) $product->get_short_description( 'edit' ),
			'sku'               => (string) $product->get_sku( 'edit' ),
			'regular_price'     => (string) $product->get_regular_price( 'edit' ),
			'sale_price'        => (string) $product->get_sale_price( 'edit' ),
			'manage_stock'      => (bool) $product->get_manage_stock( 'edit' ),
			'stock_quantity'    => $product->get_manage_stock( 'edit' ) ? (int) $product->get_stock_quantity( 'edit' ) : null,
			'stock_status'      => (string) $product->get_stock_status( 'edit' ),
			'category_ids'      => $categories,
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $user_id User.
	 * @param int                  $id      Product or variation id.
	 * @param bool                 $created Whether the change created it.
	 * @param array<string, mixed> $before  Snapshot before.
	 */
	public function user_may( int $user_id, int $id, bool $created, array $before = array() ): bool {
		$product = wc_get_product( $id );
		$owner   = $product instanceof \WC_Product ? ProductItem::owner_id( $product ) : $id;
		if ( ! user_can( $user_id, $created ? 'delete_post' : 'edit_post', $owner ) ) {
			return false;
		}
		// Putting a product back to published or private needs publish_products, as setting it does.
		$status = isset( $before['status'] ) ? (string) $before['status'] : '';
		$public = in_array( $status, array( 'publish', 'private' ), true ) && 'variation' !== ( $before['type'] ?? '' );
		$moved  = $product instanceof \WC_Product && $product->get_status( 'edit' ) !== $status;
		return ! ( $public && $moved && ! user_can( $user_id, 'publish_products' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                  $id      Product id.
	 * @param array<string, mixed> $current Current snapshot.
	 */
	public function check_created( int $id, array $current ) {
		if ( ! Trash::trash_enabled() ) {
			return new \WP_Error(
				'wps_ai_invalid_input',
				/* translators: %d: product id. */
				sprintf( __( 'Invalid input: the trash is turned off on this site, so undoing the creation of product %d would delete it permanently.', 'wpswings-ai-connect' ), $id ),
				array( 'fix' => __( 'delete it in wp-admin if the user is sure.', 'wpswings-ai-connect' ) )
			);
		}
		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param int                       $id     Product or variation id.
	 * @param array<string, mixed>|null $before Snapshot before.
	 */
	public function revert( int $id, ?array $before ) {
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return new \WP_Error( 'product_missing', (string) $id );
		}
		if ( null === $before ) {
			return $product->delete( false ) ? true : new \WP_Error( 'product_trash_failed', (string) $id );
		}
		try {
			if ( ! $product->is_type( 'variation' ) ) {
				$product->set_name( (string) $before['name'] );
				$product->set_short_description( (string) $before['short_description'] );
				$product->set_category_ids( array_map( 'intval', (array) $before['category_ids'] ) );
			}
			$product->set_status( (string) $before['status'] );
			$product->set_description( (string) $before['description'] );
			$product->set_sku( (string) $before['sku'] );
			$product->set_regular_price( (string) $before['regular_price'] );
			$product->set_sale_price( (string) $before['sale_price'] );
			$product->set_manage_stock( (bool) $before['manage_stock'] );
			if ( $before['manage_stock'] ) {
				$product->set_stock_quantity( (int) $before['stock_quantity'] );
			}
			$product->set_stock_status( (string) $before['stock_status'] );
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( 'product_revert_failed', $e->getMessage() );
		}
		return true;
	}
}
