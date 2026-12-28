<?php
/**
 * Check: the site address uses HTTPS.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Claude.ai and ChatGPT connect only to HTTPS sites.
 *
 * @since 0.1.0
 */
final class Https implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'https';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Public HTTPS', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		if ( wp_is_using_https() && 0 === strpos( home_url(), 'https://' ) ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'Your site address uses HTTPS.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}
		return array(
			'status'  => 'fail',
			'title'   => __( 'The site is not on HTTPS', 'wpswings-ai-connect' ),
			'message' => __( 'Your site address starts with http://. Developer tools still work on this site.', 'wpswings-ai-connect' ),
			'fix'     => __( 'Claude.ai and ChatGPT need HTTPS. Ask your host for a free certificate (Let\'s Encrypt) and update the site address in Settings › General.', 'wpswings-ai-connect' ),
		);
	}
}
