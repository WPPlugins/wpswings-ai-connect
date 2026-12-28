<?php
/**
 * MCP protocol versions (docs/ARCHITECTURE.md, section 5.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts or rejects the MCP-Protocol-Version header and negotiates initialize.
 *
 * @since 0.1.0
 */
final class Version {

	/**
	 * Versions accepted in the MCP-Protocol-Version header.
	 *
	 * @since 0.1.0
	 */
	const SUPPORTED = array( '2025-11-25', '2026-07-28' );


	/**
	 * The version that uses initialize; also assumed when no header is sent.
	 *
	 * @since 0.1.0
	 */
	const LIFECYCLE = '2025-11-25';

	/**
	 * The stateless revision: no initialize, per-request _meta and Mcp-Method / Mcp-Name headers.
	 *
	 * @since 0.1.0
	 */
	const STATELESS = '2026-07-28';

	/**
	 * Version to answer an initialize request with.
	 *
	 * Only 2025-11-25 has an initialize step, so every proposal, legacy or unknown, gets it;
	 * the client decides whether to continue.
	 *
	 * @since 0.1.0
	 * @param string $proposed The client's protocolVersion.
	 */
	public static function negotiate( string $proposed ): string {
		return self::LIFECYCLE === $proposed ? $proposed : self::LIFECYCLE;
	}

	/**
	 * Whether an MCP-Protocol-Version header value is accepted. A missing header is accepted.
	 *
	 * @since 0.1.0
	 * @param string|null $header Header value, or null when absent.
	 */
	public static function accepts( ?string $header ): bool {
		return null === $header || in_array( $header, self::SUPPORTED, true );
	}

	/**
	 * Whether a version is the stateless revision.
	 *
	 * @since 0.1.0
	 * @param string|null $version Header value or the request's version.
	 */
	public static function is_stateless( ?string $version ): bool {
		return self::STATELESS === $version;
	}
}
