<?php
/**
 * JSON-RPC 2.0 messages for the MCP endpoint.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Parses requests and builds results and errors (docs/ARCHITECTURE.md, section 5.4).
 *
 * @since 0.1.0
 */
final class JsonRpc {

	/**
	 * Invalid JSON.
	 *
	 * @since 0.1.0
	 */
	const PARSE_ERROR = -32700;

	/**
	 * Not a JSON-RPC 2.0 object, a batch, or a header/body mismatch.
	 *
	 * @since 0.1.0
	 */
	const INVALID_REQUEST = -32600;

	/**
	 * Unknown method or tool.
	 *
	 * @since 0.1.0
	 */
	const METHOD_NOT_FOUND = -32601;

	/**
	 * Invalid tools/call arguments.
	 *
	 * @since 0.1.0
	 */
	const INVALID_PARAMS = -32602;

	/**
	 * Unexpected exception.
	 *
	 * @since 0.1.0
	 */
	const INTERNAL_ERROR = -32603;

	/**
	 * Rate limited.
	 *
	 * @since 0.1.0
	 */
	const RATE_LIMITED = -32000;

	/**
	 * Header missing or not matching the body (2026-07-28 HeaderMismatch).
	 *
	 * @since 0.1.0
	 */
	const HEADER_MISMATCH = -32020;

	/**
	 * MCP-Protocol-Version not supported; data lists the supported versions.
	 *
	 * @since 0.1.0
	 */
	const UNSUPPORTED_VERSION = -32022;

	/**
	 * Largest accepted body, in bytes.
	 *
	 * @since 0.1.0
	 */
	const MAX_BYTES = 1048576;

	/**
	 * Decode one JSON-RPC message.
	 *
	 * A request or notification has a string "method" and, for requests, a string or integer "id".
	 * A client response has an "id" and a "result" or "error" but no "method".
	 *
	 * @since 0.1.0
	 * @param string $body Raw request body.
	 * @return array<string, mixed>|int The message, or PARSE_ERROR / INVALID_REQUEST.
	 */
	public static function parse( string $body ) {
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::PARSE_ERROR;
		}
		$decoded = json_decode( $body );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return self::PARSE_ERROR;
		}
		// Arrays (batches) and scalars are not a single JSON-RPC object.
		if ( ! $decoded instanceof \stdClass ) {
			return self::INVALID_REQUEST;
		}

		$message = json_decode( $body, true );
		if ( ! is_array( $message ) || ! isset( $message['jsonrpc'] ) || '2.0' !== $message['jsonrpc'] ) {
			return self::INVALID_REQUEST;
		}
		$has_id   = array_key_exists( 'id', $message );
		$valid_id = $has_id && ( is_string( $message['id'] ) || is_int( $message['id'] ) );

		if ( isset( $message['method'] ) ) {
			return is_string( $message['method'] ) && ( ! $has_id || $valid_id ) ? $message : self::INVALID_REQUEST;
		}
		// A client response: a result with a valid id, or an error whose id is valid or null
		// (JSON-RPC uses a null id when the client could not read the request id).
		$null_id     = $has_id && null === $message['id'];
		$is_response = ( $valid_id && array_key_exists( 'result', $message ) )
			|| ( ( $valid_id || $null_id ) && array_key_exists( 'error', $message ) );
		return $is_response ? $message : self::INVALID_REQUEST;
	}

	/**
	 * A result message.
	 *
	 * @since 0.1.0
	 * @param string|int $id     Request id.
	 * @param mixed      $result Result; use new \stdClass() for an empty JSON object.
	 * @return array<string, mixed>
	 */
	public static function result( $id, $result ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	/**
	 * An error message.
	 *
	 * @since 0.1.0
	 * @param string|int|null      $id      Request id, or null when it could not be read.
	 * @param int                  $code    Error code.
	 * @param string               $message Generic message; never a trace, path, SQL or option value.
	 * @param array<string, mixed> $data    Extra data, e.g. request_id.
	 * @return array<string, mixed>
	 */
	public static function error( $id, int $code, string $message, array $data = array() ): array {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( $data ) {
			$error['data'] = $data;
		}
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => $error,
		);
	}

	/**
	 * HTTP status for an error code (docs/ARCHITECTURE.md, section 5.4).
	 *
	 * @since 0.1.0
	 * @param int $code Error code.
	 */
	public static function http_status( int $code ): int {
		if ( in_array( $code, array( self::PARSE_ERROR, self::INVALID_REQUEST, self::HEADER_MISMATCH, self::UNSUPPORTED_VERSION ), true ) ) {
			return 400;
		}
		return self::RATE_LIMITED === $code ? 429 : 200;
	}
}
