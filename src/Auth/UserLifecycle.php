<?php
/**
 * Ends a user's AI app connections when their account changes (docs/ARCHITECTURE.md, section 4).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Revokes every token of a user when their password is reset or changed, they are removed from the
 * site, or they are deleted. Refreshing cannot keep a connection alive after any of these; the AI app
 * has to be approved again. A role change needs no revoke: scopes are recomputed from capabilities
 * on every request and every refresh, and a user without read gets none.
 *
 * @since 0.1.0
 */
final class UserLifecycle {

	/**
	 * Token storage.
	 *
	 * @var TokenService
	 */
	private $tokens;

	/**
	 * Build the listener.
	 *
	 * @since 0.1.0
	 * @param TokenService $tokens Token storage.
	 */
	public function __construct( TokenService $tokens ) {
		$this->tokens = $tokens;
	}

	/**
	 * Add hooks only.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'after_password_reset', array( $this, 'password_reset' ) );
		add_action( 'profile_update', array( $this, 'profile_update' ), 10, 2 );
		add_action( 'remove_user_from_blog', array( $this, 'revoke' ) );
		add_action( 'deleted_user', array( $this, 'revoke' ) );
	}

	/**
	 * Password reset through the lost-password flow.
	 *
	 * @since 0.1.0
	 * @param mixed $user The user.
	 */
	public function password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			$this->revoke( $user->ID );
		}
	}

	/**
	 * Profile saved: revoke only when the password changed.
	 *
	 * @since 0.1.0
	 * @param mixed $user_id  User id.
	 * @param mixed $old_user The user before the update.
	 */
	public function profile_update( $user_id, $old_user ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && $old_user instanceof \WP_User && ! hash_equals( (string) $old_user->user_pass, (string) $user->user_pass ) ) {
			$this->revoke( $user->ID );
		}
	}

	/**
	 * Revoke every token of the user.
	 *
	 * @since 0.1.0
	 * @param mixed $user_id User id.
	 */
	public function revoke( $user_id ): void {
		$id = (int) $user_id;
		if ( $id > 0 ) {
			$this->tokens->revoke_user( $id );
		}
	}
}
