<?php
/**
 * State of one MCP HTTP request.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Created by Server for each request and passed down; nothing is kept between requests.
 *
 * @since 0.1.0
 */
final class RequestState {

	/**
	 * Unique id of this HTTP request (activity log and error data).
	 *
	 * @since 0.1.0
	 * @var string
	 */
	private $request_id;

	/**
	 * Protocol version the request is served with.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	private $version;

	/**
	 * Client capabilities: from params._meta (2026-07-28) or from initialize (2025-11-25).
	 *
	 * @since 0.1.0
	 * @var array<mixed>
	 */
	private $client_capabilities = array();

	/**
	 * Client name and version, when the client sent them.
	 *
	 * @since 0.1.0
	 * @var array<mixed>
	 */
	private $client_info = array();

	/**
	 * Create the state.
	 *
	 * @since 0.1.0
	 * @param string $request_id Request id.
	 * @param string $version    Protocol version.
	 */
	public function __construct( string $request_id, string $version ) {
		$this->request_id = $request_id;
		$this->version    = $version;
	}

	/**
	 * Request id.
	 *
	 * @since 0.1.0
	 */
	public function request_id(): string {
		return $this->request_id;
	}

	/**
	 * Protocol version.
	 *
	 * @since 0.1.0
	 */
	public function version(): string {
		return $this->version;
	}

	/**
	 * Whether the request uses the stateless revision (2026-07-28).
	 *
	 * @since 0.1.0
	 */
	public function is_stateless(): bool {
		return Version::is_stateless( $this->version );
	}

	/**
	 * Record what the client declared about itself.
	 *
	 * @since 0.1.0
	 * @param array<mixed> $capabilities Client capabilities.
	 * @param array<mixed> $info         Client info (name, version).
	 */
	public function set_client( array $capabilities, array $info ): void {
		$this->client_capabilities = $capabilities;
		$this->client_info         = $info;
	}

	/**
	 * Client capabilities.
	 *
	 * @since 0.1.0
	 * @return array<mixed>
	 */
	public function client_capabilities(): array {
		return $this->client_capabilities;
	}

	/**
	 * Client info.
	 *
	 * @since 0.1.0
	 * @return array<mixed>
	 */
	public function client_info(): array {
		return $this->client_info;
	}
}
