<?php
/**
 * Personal data eraser.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Privacy;

use WPSwings\AIConnect\Auth\AuthCodeRepository;
use WPSwings\AIConnect\Auth\OAuthAuthenticator;
use WPSwings\AIConnect\Auth\TokenService;
use WPSwings\AIConnect\Core\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Erases a user's AI activity, tokens, authorization codes and the list of Application Passwords
 * they used with AI apps, then lets other modules erase their own rows (wps_ai_erase_user).
 *
 * @since 0.1.0
 */
final class Eraser {

	/**
	 * Eraser callback. Runs in one page.
	 *
	 * @since 0.1.0
	 * @param string $email Email of the request.
	 * @param int    $page  Page (unused: one pass).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- core passes the page.
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		/**
		 * Fires when personal data for an email address is erased, before the user lookup: pending
		 * requests can hold an email that no user has yet. Each module erases its
		 * own rows (approvals: Approvals::erase_email()).
		 *
		 * @since 0.1.0
		 * @param string $email Email address of the request.
		 */
		do_action( 'wps_ai_erase_email', (string) $email );

		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return $result;
		}
		$user_id = (int) $user->ID;

		if ( Services::activity_log()->erase_user( $user_id ) > 0 ) {
			$result['items_removed'] = true;
		}

		if ( ( new TokenService() )->delete_user( $user_id ) > 0 ) {
			$result['items_removed'] = true;
			$result['messages'][]    = __( 'AI app connections were removed. Those apps must be approved again to reconnect.', 'wpswings-ai-connect' );
		}
		if ( ( new AuthCodeRepository() )->delete_user( $user_id ) > 0 ) {
			$result['items_removed'] = true;
		}
		if ( delete_user_meta( $user_id, OAuthAuthenticator::APP_PASSWORDS_META ) ) {
			$result['items_removed'] = true;
		}

		/**
		 * Fires when a user's personal data is erased, so each module erases its own rows
		 * (journal, approvals, jobs).
		 *
		 * @since 0.1.0
		 * @param int $user_id User id.
		 */
		do_action( 'wps_ai_erase_user', $user_id );

		return $result;
	}
}
