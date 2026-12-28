<?php
/**
 * Check: the Authorization header reaches PHP.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\AuthHeader as Probe;
use WPSwings\AIConnect\Health\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Some hosts strip the header AI clients sign in with; fixed automatically on Apache when possible.
 *
 * @since 0.1.0
 */
final class AuthHeader implements Check {

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'auth_header';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Authorization header reaches WordPress', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$result = Probe::check();
		switch ( $result['status'] ) {
			case 'pass':
				return array(
					'status'  => 'pass',
					'message' => __( 'AI clients can send their sign-in to WordPress.', 'wpswings-ai-connect' ),
					'fix'     => '',
				);
			case 'fixed':
				return array(
					'status'  => 'pass',
					'message' => __( 'Your host was removing it. A rule was added to .htaccess automatically and is removed if you deactivate the plugin.', 'wpswings-ai-connect' ),
					'fix'     => '',
				);
			case 'fail':
				if ( ! empty( $result['undone'] ) ) {
					return array(
						'status'  => 'fail',
						'title'   => __( 'The Authorization header is removed before WordPress', 'wpswings-ai-connect' ),
						'message' => __( 'Your host removes the header AI clients sign in with. The plugin tried adding a rule to .htaccess, the site stopped answering, so the file was put back as it was.', 'wpswings-ai-connect' ),
						'fix'     => __( 'Use one of the fixes below in the server configuration, not in .htaccess, or ask your host. Then run the checks again.', 'wpswings-ai-connect' ),
						'details' => $result['manual_fix'],
					);
				}
				return array(
					'status'  => 'fail',
					'title'   => __( 'The Authorization header is removed before WordPress', 'wpswings-ai-connect' ),
					'message' => __( 'Your host removes the header AI clients sign in with, and the fix could not be added automatically.', 'wpswings-ai-connect' ),
					'fix'     => __( 'Add the fix for your server below, then run the checks again.', 'wpswings-ai-connect' ),
					'details' => $result['manual_fix'],
				);
			default:
				return array(
					'status'   => 'warn',
					'untested' => true,
					'message'  => __( 'Could not test: the site could not reach its own test address.', 'wpswings-ai-connect' ),
					'fix'      => __( 'Your server blocks requests to its own address, so this check could not run. AI clients may still connect. Ask your host to allow loopback requests to get a full report.', 'wpswings-ai-connect' ),
				);
		}
	}
}
