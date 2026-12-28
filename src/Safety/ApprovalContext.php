<?php
/**
 * Caller of an approved job, rebuilt from the stored request.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Auth\Context;

defined( 'ABSPATH' ) || exit;

/**
 * The requesting user, connection, auth method and scopes as they were when the AI asked
 * (docs/ARCHITECTURE.md, section 16). Capabilities are the user's own at run time.
 *
 * @since 0.1.0
 */
final class ApprovalContext implements Context {

	/**
	 * User id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Client id.
	 *
	 * @var string
	 */
	private $client_id;

	/**
	 * Auth method.
	 *
	 * @var string
	 */
	private $auth_method;

	/**
	 * Granted scopes.
	 *
	 * @var string[]
	 */
	private $scopes;

	/**
	 * Application password UUID of the connection, or ''.
	 *
	 * @var string
	 */
	private $credential;

	/**
	 * Build the Context.
	 *
	 * @since 0.1.0
	 * @param int      $user_id     User id.
	 * @param string   $client_id   Client id.
	 * @param string   $auth_method Auth method.
	 * @param string[] $scopes      Granted scopes.
	 * @param string   $credential  Application password UUID of the connection, or ''.
	 */
	public function __construct( int $user_id, string $client_id, string $auth_method, array $scopes, string $credential = '' ) {
		$this->user_id     = $user_id;
		$this->client_id   = $client_id;
		$this->auth_method = $auth_method;
		$this->scopes      = array_values( $scopes );
		$this->credential  = $credential;
	}

	/**
	 * Application password UUID of the connection that made the call, or '' (for Connections::is_live()).
	 *
	 * @since 0.1.0
	 */
	public function credential(): string {
		return $this->credential;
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
		return $this->client_id;
	}

	/**
	 * {@inheritdoc}
	 */
	public function auth_method(): string {
		return $this->auth_method;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @return string[]
	 */
	public function scopes(): array {
		return $this->scopes;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $scope Scope.
	 */
	public function has_scope( string $scope ): bool {
		return in_array( $scope, $this->scopes, true );
	}
}
