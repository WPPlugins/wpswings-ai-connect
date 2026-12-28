<?php
/**
 * The wp-admin chat endpoints (docs/ARCHITECTURE.md, sections 9 and 13.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Chat\Conversation;
use WPSwings\AIConnect\Chat\Model;
use WPSwings\AIConnect\Chat\WpAiModel;
use WPSwings\AIConnect\Core\Services;

defined( 'ABSPATH' ) || exit;

/**
 * GET wps-ai/v1/admin/chat (state) and POST wps-ai/v1/admin/chat (one turn).
 *
 * @since 0.1.0
 */
final class ChatController extends AbstractController {

	/**
	 * Longest message text.
	 *
	 * @since 0.1.0
	 */
	const MAX_TEXT = 4000;

	/**
	 * Longest assistant text accepted back from the browser; it is cut to MAX_TEXT before use.
	 *
	 * @since 0.1.0
	 */
	const MAX_ASSISTANT_TEXT = 100000;

	/**
	 * Most messages per turn.
	 *
	 * @since 0.1.0
	 */
	const MAX_MESSAGES = 40;

	/**
	 * The model.
	 *
	 * @var Model
	 */
	private $model;

	/**
	 * Build the controller.
	 *
	 * @since 0.1.0
	 * @param Model|null $model Model; WordPress's AI client by default.
	 */
	public function __construct( ?Model $model = null ) {
		$this->model = $model ? $model : new WpAiModel();
	}

	/**
	 * Register the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'chat',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'state' ),
			)
		);
		$this->route(
			'chat',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'turn' ),
				'args'     => array(
					'messages' => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::MAX_MESSAGES,
						'items'    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'role', 'text' ),
							'properties'           => array(
								'role' => array(
									'type' => 'string',
									'enum' => array( 'user', 'assistant' ),
								),
								'text' => array(
									'type'      => 'string',
									'minLength' => 1,
									'maxLength' => self::MAX_ASSISTANT_TEXT,
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Whether chat can be used, and where to set it up.
	 *
	 * @since 0.1.0
	 */
	public function state(): \WP_REST_Response {
		return $this->success(
			array(
				'available'      => $this->model->available(),
				'connectors_url' => admin_url( 'options-connectors.php' ),
				'connect_url'    => admin_url( 'admin.php?page=wpswings-ai-connect&tab=connect' ),
			)
		);
	}

	/**
	 * One turn.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function turn( \WP_REST_Request $request ) {
		$messages = (array) $request->get_param( 'messages' );
		if ( 'user' !== ( end( $messages )['role'] ?? '' ) ) {
			return $this->error( 'wps_ai_invalid_input', __( 'The last message must be from the user.', 'wpswings-ai-connect' ) );
		}
		if ( ! $this->model->available() ) {
			return $this->error( 'wps_ai_chat_unavailable', __( 'No AI provider is set up. Add one under Settings › Connectors.', 'wpswings-ai-connect' ), 409 );
		}
		$context = Services::authenticator()->authenticate( $request );
		if ( null === $context ) {
			return $this->error( 'wps_ai_forbidden', __( 'Sign in again to use the chat.', 'wpswings-ai-connect' ), 401 );
		}

		$history = array();
		foreach ( $messages as $message ) {
			$role = (string) $message['role'];
			$text = (string) $message['text'];
			if ( 'user' === $role && mb_strlen( $text ) > self::MAX_TEXT ) {
				/* translators: %d: most characters in one message. */
				return $this->error( 'wps_ai_invalid_input', sprintf( __( 'A message can be at most %d characters.', 'wpswings-ai-connect' ), self::MAX_TEXT ) );
			}
			// Earlier assistant replies may be long: keep their start, which is enough context.
			$history[] = array(
				'role' => $role,
				// Only invalid UTF-8 is removed: the text reaches the model exactly as typed (percent
				// codes in URLs, pasted HTML). The screen escapes it when shown.
				'text' => wp_check_invalid_utf8( mb_substr( $text, 0, self::MAX_TEXT ), true ),
			);
		}
		$result = ( new Conversation( $this->model ) )->turn( $history, $context );
		if ( is_wp_error( $result ) ) {
			return $this->error( (string) $result->get_error_code(), $result->get_error_message(), 502 );
		}
		return $this->success( $result );
	}
}
