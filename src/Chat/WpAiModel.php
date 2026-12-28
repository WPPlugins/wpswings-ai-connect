<?php
/**
 * Chat model through WordPress's AI client and the Connectors provider.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Chat;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

defined( 'ABSPATH' ) || exit;

/**
 * Uses wp_ai_client_prompt() with the provider the owner configured under Settings › Connectors.
 * Provider keys are handled by WordPress; this class never reads them.
 *
 * @since 0.1.0
 */
final class WpAiModel implements Model {

	/**
	 * Whether the AI client is present and a provider can generate text.
	 *
	 * @since 0.1.0
	 */
	public function available(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) ) {
			return false;
		}
		try {
			return (bool) wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string                           $system   System instruction.
	 * @param array<int, array<string, mixed>> $messages Conversation so far.
	 * @param array<int, array<string, mixed>> $tools    Tool definitions.
	 */
	public function respond( string $system, array $messages, array $tools ) {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error( 'wps_ai_chat_unavailable', __( 'This WordPress version has no AI client.', 'wpswings-ai-connect' ) );
		}
		try {
			$builder      = wp_ai_client_prompt( self::sdk_messages( $messages ) )->using_system_instruction( $system );
			$declarations = array();
			foreach ( $tools as $tool ) {
				$schema         = isset( $tool['inputSchema'] ) && is_array( $tool['inputSchema'] ) ? $tool['inputSchema'] : array();
				$declarations[] = new FunctionDeclaration( (string) $tool['name'], (string) ( $tool['description'] ?? '' ), $schema ? $schema : null );
			}
			if ( $declarations ) {
				$builder = $builder->using_function_declarations( ...$declarations );
			}
			$result = $builder->generate_text_result();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return self::parse( $result->toMessage()->getParts() );
		} catch ( \Throwable $e ) {
			error_log( 'WPSwings AI Connect chat model failed: ' . get_class( $e ) . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
			return new \WP_Error( 'wps_ai_chat_failed', __( 'The AI provider could not answer. Try again, or check Settings › Connectors.', 'wpswings-ai-connect' ) );
		}
	}

	/**
	 * Our neutral messages as AI client messages.
	 *
	 * @since 0.1.0
	 * @param array<int, array<string, mixed>> $messages Messages.
	 * @return array<int, \WordPress\AiClient\Messages\DTO\Message>
	 */
	private static function sdk_messages( array $messages ): array {
		$out = array();
		foreach ( $messages as $message ) {
			$role = (string) $message['role'];
			if ( 'user' === $role ) {
				$out[] = new UserMessage( array( new MessagePart( (string) $message['text'] ) ) );
			} elseif ( 'assistant' === $role ) {
				$parts = array();
				if ( '' !== (string) ( $message['text'] ?? '' ) ) {
					$parts[] = new MessagePart( (string) $message['text'] );
				}
				foreach ( (array) ( $message['calls'] ?? array() ) as $call ) {
					$parts[] = new MessagePart( new FunctionCall( (string) $call['id'], (string) $call['name'], (array) $call['args'] ) );
				}
				if ( $parts ) {
					$out[] = new ModelMessage( $parts );
				}
			} elseif ( 'tool' === $role ) {
				$parts = array();
				foreach ( (array) $message['results'] as $result ) {
					$parts[] = new MessagePart( new FunctionResponse( (string) $result['id'], (string) $result['name'], $result['result'] ) );
				}
				$out[] = new UserMessage( $parts );
			}
		}
		return $out;
	}

	/**
	 * Text and function calls from the model's message parts.
	 *
	 * @since 0.1.0
	 * @param array<int, MessagePart> $parts Parts.
	 * @return array{text: string, calls: array<int, array{id: string, name: string, args: array<string, mixed>}>}
	 */
	private static function parse( array $parts ): array {
		$text  = '';
		$calls = array();
		foreach ( $parts as $i => $part ) {
			$call = $part->getFunctionCall();
			if ( $call instanceof FunctionCall ) {
				$args    = $call->getArgs();
				$calls[] = array(
					'id'   => (string) ( $call->getId() ?? 'call_' . $i ),
					'name' => (string) $call->getName(),
					'args' => is_array( $args ) ? $args : array(),
				);
			} elseif ( null !== $part->getText() ) {
				$text .= (string) $part->getText();
			}
		}
		return array(
			'text'  => trim( $text ),
			'calls' => $calls,
		);
	}
}
