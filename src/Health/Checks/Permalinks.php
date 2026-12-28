<?php
/**
 * Check: pretty permalinks are on.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Plain permalinks stop /.well-known/ and /wp-json/ addresses from reaching WordPress.
 *
 * @since 0.1.0
 */
final class Permalinks implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'permalinks';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Pretty permalinks', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		if ( '' !== (string) get_option( 'permalink_structure' ) ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'Pretty permalinks are on, so WordPress routes /.well-known/ requests.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}
		return array(
			'status'  => 'warn',
			'title'   => __( 'Permalinks are set to Plain', 'wpswings-ai-connect' ),
			'message' => __( 'With Plain permalinks, /.well-known/ addresses do not reach WordPress and some AI clients cannot find how to sign in.', 'wpswings-ai-connect' ),
			'fix'     => __( 'In Settings › Permalinks, choose any structure except Plain and save, then run the checks again.', 'wpswings-ai-connect' ),
		);
	}
}
