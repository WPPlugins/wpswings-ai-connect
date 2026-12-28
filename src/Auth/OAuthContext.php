<?php
/**
 * Context for a request made with an OAuth access token (docs/ARCHITECTURE.md, section 4).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Built from a validated token row. Scopes are recomputed from the user's capabilities on every
 * call, so a demoted user loses scopes at once.
 *
 * @since 0.1.0
 */
final class OAuthContext implements Context {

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
	 * Scopes stored on the token.
	 *
	 * @var string[]
	 */
	private $token_scopes;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $row Validated token row.
	 */
	public function __construct( array $row ) {
		$this->user_id      = (int) $row['user_id'];
		$this->client_id    = (string) $row['client_id'];
		$this->token_scopes = array_values( array_filter( explode( ' ', (string) $row['scopes'] ) ) );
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
		return Context::METHOD_OAUTH;
	}

	/**
	 * Token scopes the user's capabilities still allow.
	 *
	 * @return string[]
	 */
	public function scopes(): array {
		return Scopes::grantable( $this->token_scopes, $this->user_id );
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
