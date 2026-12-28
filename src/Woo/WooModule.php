<?php
/**
 * WooCommerce module.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Woo;

use WPSwings\AIConnect\Core\Module;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the WooCommerce tools only when WooCommerce 11.1 or newer is active (docs/ARCHITECTURE.md,
 * sections 1, 23 and 24).
 *
 * @since 0.1.0
 */
final class WooModule implements Module {

	/**
	 * Category of the WooCommerce tools.
	 */
	const CATEGORY = 'wps-ai-woocommerce';

	/**
	 * Oldest supported WooCommerce: the latest minus two (keep in step with the plugin header).
	 */
	const MIN_WC = '11.1';

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'woocommerce';
	}

	/**
	 * {@inheritdoc}
	 */
	public function should_load(): bool {
		return class_exists( 'WooCommerce' ) && defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, self::MIN_WC, '>=' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function register(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );
		Journal::register_type( 'product', new ProductJournal() );
		Journal::register_type( 'order', new Orders\OrderJournal() );
		Journal::register_type( 'order_note', new Orders\OrderNoteJournal() );
		Journal::register_type( 'coupon', new Coupons\CouponJournal() );
		if ( function_exists( 'wp_register_ability' ) ) {
			add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
			add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
		}
	}

	/**
	 * The WooCommerce ability classes.
	 *
	 * @since 0.1.0
	 * @return array<int, class-string<\WPSwings\AIConnect\Abilities\AbstractAbility>>
	 */
	public static function abilities(): array {
		return array(
			Abilities\SearchProducts::class,
			Abilities\GetProduct::class,
			Abilities\SaveProduct::class,
			Abilities\BulkUpdateProducts::class,
			Orders\SearchOrders::class,
			Orders\GetOrder::class,
			Orders\UpdateOrderStatus::class,
			Orders\AddOrderNote::class,
			Refunds\RefundOrder::class,
			Coupons\SearchCoupons::class,
			Coupons\SaveCoupon::class,
			Coupons\ExpireCoupon::class,
			Reports\SalesReport::class,
		);
	}

	/**
	 * Tell WooCommerce the plugin works with order storage in custom tables (HPOS).
	 *
	 * @since 0.1.0
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WPS_AI_FILE, true );
		}
	}

	/**
	 * Register the category. Runs on wp_abilities_api_categories_init.
	 *
	 * @since 0.1.0
	 */
	public static function register_category(): void {
		if ( ! wp_has_ability_category( self::CATEGORY ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'WooCommerce', 'wpswings-ai-connect' ),
					'description' => __( 'Products, stock, prices and orders in the WooCommerce store.', 'wpswings-ai-connect' ),
				)
			);
		}
	}

	/**
	 * Register the abilities. Runs on wp_abilities_api_init.
	 *
	 * @since 0.1.0
	 */
	public static function register_abilities(): void {
		foreach ( self::abilities() as $class ) {
			( new $class() )->register();
		}
	}
}
