<?php
/**
 * Health check: WooCommerce is new enough for the WooCommerce tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;
use WPSwings\AIConnect\Woo\WooModule;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce tools stay off on a WooCommerce older than WooModule::MIN_WC (section 1, WAIC-74).
 * Runner adds this check only when that is the case, so a store on a supported version, or a site
 * without WooCommerce, sees no extra row.
 *
 * @since 0.1.0
 */
final class WooVersion implements Check {

	/**
	 * Installed WooCommerce version, or null to read WC_VERSION.
	 *
	 * @var string|null
	 */
	private $version;

	/**
	 * Oldest supported version, or null to read WooModule::MIN_WC.
	 *
	 * @var string|null
	 */
	private $minimum;

	/**
	 * Values can be passed for tests.
	 *
	 * @since 0.1.0
	 * @param string|null $version Installed WooCommerce version; null reads WC_VERSION ('' when WooCommerce is not active).
	 * @param string|null $minimum Oldest supported version; null reads WooModule::MIN_WC.
	 */
	public function __construct( ?string $version = null, ?string $minimum = null ) {
		$this->version = $version;
		$this->minimum = $minimum;
	}

	/**
	 * Whether WooCommerce is active and older than the supported minimum.
	 *
	 * @since 0.1.0
	 */
	public function applies(): bool {
		$version = $this->version();
		$minimum = $this->minimum();
		return '' !== $version && '' !== $minimum && version_compare( $version, $minimum, '<' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'woocommerce_version';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'WooCommerce version', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function run(): array {
		if ( ! $this->applies() ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'WooCommerce is new enough for the WooCommerce tools, or not installed.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}
		return array(
			'status'  => 'warn',
			'title'   => __( 'WooCommerce is too old for the WooCommerce tools', 'wpswings-ai-connect' ),
			'message' => sprintf(
				/* translators: 1: installed WooCommerce version, 2: oldest supported version. */
				__( 'This store runs WooCommerce %1$s. AI assistants can use the WooCommerce tools (products, orders, coupons and reports) only on WooCommerce %2$s or newer, so they are turned off.', 'wpswings-ai-connect' ),
				$this->version(),
				$this->minimum()
			),
			'fix'     => sprintf(
				/* translators: %s: oldest supported WooCommerce version. */
				__( 'Back up the site, then update WooCommerce to %s or newer in Dashboard › Updates. Run the checks again afterwards.', 'wpswings-ai-connect' ),
				$this->minimum()
			),
		);
	}

	/**
	 * Installed WooCommerce version, '' when WooCommerce is not active.
	 */
	private function version(): string {
		if ( null !== $this->version ) {
			return $this->version;
		}
		return class_exists( 'WooCommerce' ) && defined( 'WC_VERSION' ) ? (string) WC_VERSION : '';
	}

	/**
	 * Oldest supported WooCommerce version, '' when the WooCommerce module is not part of this build.
	 */
	private function minimum(): string {
		if ( null !== $this->minimum ) {
			return $this->minimum;
		}
		return class_exists( WooModule::class ) && defined( WooModule::class . '::MIN_WC' ) ? (string) constant( WooModule::class . '::MIN_WC' ) : '';
	}
}
