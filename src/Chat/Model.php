<?php
/**
 * A chat model (docs/ARCHITECTURE.md, section 13.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * One step of a conversation with a language model, in a provider-neutral shape.
 *
 * Messages are arrays:
 * - `array( 'role' => 'user', 'text' => string )`
 * - `array( 'role' => 'assistant', 'text' => string, 'calls' => list<array{id: string, name: string, args: array}> )`
 * - `array( 'role' => 'tool', 'results' => list<array{id: string, name: string, result: array}> )`
 *
 * @since 0.1.0
 */
interface Model {

	/**
	 * Whether a model is configured that can generate text.
	 *
	 * @since 0.1.0
	 */
	public function available(): bool;

	/**
	 * Ask the model for its next step.
	 *
	 * @since 0.1.0
	 * @param string                           $system   System instruction.
	 * @param array<int, array<string, mixed>> $messages Conversation so far.
	 * @param array<int, array<string, mixed>> $tools    MCP tool definitions the model may call (name, description, inputSchema).
	 * @return array{text: string, calls: array<int, array{id: string, name: string, args: array<string, mixed>}>}|\WP_Error
	 */
	public function respond( string $system, array $messages, array $tools );
}
