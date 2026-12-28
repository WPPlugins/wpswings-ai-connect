<?php
/**
 * Outcome of one tools/call.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * The MCP tool result plus what the activity log needs: status, ability name and summary.
 *
 * @since 0.1.0
 */
final class ToolCall {

	/**
	 * Error codes recorded as status "denied".
	 */
	const DENIED_CODES = array( 'wps_ai_forbidden', 'wps_ai_tool_disabled' );

	/**
	 * Longest activity summary (docs/ARCHITECTURE.md, section 6).
	 */
	const SUMMARY_MAX = 255;

	/**
	 * Tool result (section 10.6); empty for invalid params.
	 *
	 * @var array<string, mixed>
	 */
	private $result;

	/**
	 * Activity status: ok, error, denied or pending.
	 *
	 * @var string
	 */
	private $status;

	/**
	 * Ability name.
	 *
	 * @var string
	 */
	private $ability;

	/**
	 * Activity summary.
	 *
	 * @var string
	 */
	private $summary;

	/**
	 * Validation message when the arguments fail the input schema, else ''.
	 *
	 * @var string
	 */
	private $invalid;

	/**
	 * Use the named constructors.
	 *
	 * @param array<string, mixed> $result  Tool result.
	 * @param string               $status  Activity status.
	 * @param string               $ability Ability name.
	 * @param string               $summary Activity summary.
	 * @param string               $invalid Validation message, or ''.
	 */
	private function __construct( array $result, string $status, string $ability, string $summary, string $invalid = '' ) {
		$this->result  = $result;
		$this->status  = $status;
		$this->ability = $ability;
		$this->summary = self::clean_summary( $summary );
		$this->invalid = $invalid;
	}

	/**
	 * A successful call.
	 *
	 * @since 0.1.0
	 * @param mixed  $output  Ability output.
	 * @param string $ability Ability name.
	 * @param string $label   Ability label, the summary when the output has none.
	 */
	public static function success( $output, string $ability, string $label ): self {
		$result = array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => (string) wp_json_encode( $output ),
				),
			),
		);
		if ( is_array( $output ) && ( array() === $output || ! wp_is_numeric_array( $output ) ) ) {
			$result['structuredContent'] = array() === $output ? new \stdClass() : $output;
		}
		$result['isError'] = false;

		$summary = is_array( $output ) && isset( $output['summary'] ) && is_string( $output['summary'] ) ? $output['summary'] : $label;
		return new self( $result, 'ok', $ability, $summary );
	}

	/**
	 * A failed call: any WP_Error from the permission check or the ability.
	 *
	 * @since 0.1.0
	 * @param \WP_Error $error   The error.
	 * @param string    $ability Ability name.
	 * @param string    $label   Ability label, the summary.
	 */
	public static function failure( \WP_Error $error, string $ability, string $label ): self {
		$error   = self::public_error( $error, $ability );
		$code    = (string) $error->get_error_code();
		$message = $error->get_error_message();
		$data    = $error->get_error_data();
		$fix     = is_array( $data ) && isset( $data['fix'] ) && is_string( $data['fix'] ) ? $data['fix'] : '';
		$text    = '' === $fix ? $message : $message . ' ' . __( 'Fix:', 'wpswings-ai-connect' ) . ' ' . $fix;

		$result = array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
			'structuredContent' => array(
				'error' => array(
					'code'    => $code,
					'message' => $message,
					'fix'     => $fix,
				),
			),
			'isError'           => true,
		);
		return new self( $result, in_array( $code, self::DENIED_CODES, true ) ? 'denied' : 'error', $ability, $label );
	}

	/**
	 * Only our own codes (section 10.7) reach the client. Core and other plugins' errors
	 * (ability_callback_exception carries the exception message) become wps_ai_forbidden or
	 * wps_ai_internal with a generic message; the original goes to the PHP error log.
	 *
	 * @since 0.1.0
	 * @param \WP_Error $error   The error.
	 * @param string    $ability Ability name.
	 */
	public static function public_error( \WP_Error $error, string $ability ): \WP_Error {
		$code = (string) $error->get_error_code();
		if ( 0 === strpos( $code, 'wps_ai_' ) ) {
			return $error;
		}
		error_log( sprintf( 'WPSwings AI Connect tool %s failed: %s: %s', $ability, $code, $error->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.

		if ( 'ability_invalid_permissions' === $code ) {
			return new \WP_Error(
				'wps_ai_forbidden',
				__( 'Permission denied: you cannot use this tool.', 'wpswings-ai-connect' ),
				array( 'fix' => __( 'ask an administrator, or connect as a user who can use it.', 'wpswings-ai-connect' ) )
			);
		}
		return new \WP_Error(
			'wps_ai_internal',
			__( 'The tool failed unexpectedly.', 'wpswings-ai-connect' ),
			array( 'fix' => __( 'try again; if it keeps failing, ask an administrator to check the PHP error log.', 'wpswings-ai-connect' ) )
		);
	}

	/**
	 * A call stored for an administrator's approval (section 16): a normal result carrying the
	 * job id and link, activity status pending.
	 *
	 * @since 0.1.0
	 * @param array<string, string> $pending Approvals::pending_output().
	 * @param string                $ability Ability name.
	 * @param string                $label   Ability label.
	 */
	public static function pending( array $pending, string $ability, string $label ): self {
		$result = array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => (string) wp_json_encode( $pending ),
				),
			),
			'structuredContent' => $pending,
			'isError'           => false,
		);
		/* translators: %s: tool label. */
		return new self( $result, 'pending', $ability, sprintf( __( 'Waiting for approval: %s', 'wpswings-ai-connect' ), $label ) );
	}

	/**
	 * Arguments that fail the input schema: a JSON-RPC -32602, not a tool result.
	 *
	 * @since 0.1.0
	 * @param string $message Validation message.
	 * @param string $ability Ability name.
	 * @param string $label   Ability label, the summary.
	 */
	public static function invalid_params( string $message, string $ability, string $label ): self {
		return new self( array(), 'error', $ability, $label, '' === $message ? __( 'Invalid params.', 'wpswings-ai-connect' ) : $message );
	}

	/**
	 * Whether the arguments failed the input schema.
	 *
	 * @since 0.1.0
	 */
	public function is_invalid_params(): bool {
		return '' !== $this->invalid;
	}

	/**
	 * Validation message for invalid params.
	 *
	 * @since 0.1.0
	 */
	public function invalid_message(): string {
		return $this->invalid;
	}

	/**
	 * Tool result (section 10.6).
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function result(): array {
		return $this->result;
	}

	/**
	 * Activity status: ok, error, denied or pending.
	 *
	 * @since 0.1.0
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Ability name, e.g. wps-ai/content-save.
	 *
	 * @since 0.1.0
	 */
	public function ability(): string {
		return $this->ability;
	}

	/**
	 * Activity summary, at most 255 characters of plain text.
	 *
	 * @since 0.1.0
	 */
	public function summary(): string {
		return $this->summary;
	}

	/**
	 * Plain text, at most SUMMARY_MAX characters.
	 *
	 * @param string $summary Raw summary.
	 */
	private static function clean_summary( string $summary ): string {
		return \WPSwings\AIConnect\Safety\Redactor::summary( $summary, null );
	}
}
