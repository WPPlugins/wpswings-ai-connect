<?php
/**
 * Stub Context used until the OAuth module lands.
 *
 * Acts as the logged-in user (cookie or Application Password) and grants scopes
 * from that user's capabilities. It never grants more than the user has.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Context for the logged-in user, with scopes from that user's capabilities.
 *
 * @since 0.1.0
 */
final class FallbackContext implements Context {

	/**
	 * WordPress user id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * One of Context::METHOD_*.
	 *
	 * @var string
	 */
	private $method;

	/**
	 * Create the context.
	 *
	 * @param int    $user_id WordPress user id (greater than 0).
	 * @param string $method  One of Context::METHOD_*.
	 */
	public function __construct( int $user_id, string $method ) {
		$this->user_id = $user_id;
		$this->method  = $method;
	}

	/**
	 * {@inheritdoc}
	 */
	public function user_id(): int {
		return $this->user_id;
	}

	/**
	 * {@inheritdoc}
	 */
	public function client_id(): string {
		return '';
	}

	/**
	 * {@inheritdoc}
	 */
	public function auth_method(): string {
		return $this->method;
	}

	/**
	 * {@inheritdoc}
	 */
	public function scopes(): array {
		// The same rule as tokens (section 4): no read on this site, no scopes.
		return Scopes::for_user( $this->user_id );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $scope Scope name.
	 */
	public function has_scope( string $scope ): bool {
		return in_array( $scope, $this->scopes(), true );
	}
}
