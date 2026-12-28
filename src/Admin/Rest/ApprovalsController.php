<?php
/**
 * Approvals screen endpoints (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Jobs\Jobs;
use WPSwings\AIConnect\Safety\Approvals;
use WPSwings\AIConnect\Safety\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * GET wps-ai/v1/admin/approvals (list) and POST wps-ai/v1/admin/approvals/<job_id> (decide).
 *
 * @since 0.1.0
 */
final class ApprovalsController extends AbstractController {

	/**
	 * Longest text value of a request shown on the screen, in characters.
	 */
	const TEXT_MAX = 20000;

	/**
	 * Most items of one list of a request shown on the screen: the most a bulk call can have.
	 */
	const LIST_MAX = Jobs::MAX_ITEMS;

	/**
	 * Register the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'approvals',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'list_jobs' ),
				'args'     => array(
					'status'   => array(
						'type'    => 'string',
						'enum'    => array_merge( array( 'all' ), Approvals::STATUSES ),
						'default' => 'pending',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);
		$this->route(
			'approvals/(?P<job_id>[0-9a-f-]{36})',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'decide' ),
				'args'     => array(
					'decision' => array(
						'type'     => 'string',
						'enum'     => array( 'approve', 'deny' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Jobs, newest first, with display names.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_jobs( \WP_REST_Request $request ): \WP_REST_Response {
		$status    = (string) $request->get_param( 'status' );
		$approvals = new Approvals();
		$page      = $approvals->query(
			array(
				'status'   => 'all' === $status ? '' : $status,
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => (int) $request->get_param( 'per_page' ),
			)
		);
		$clients   = array();
		$items     = array();
		foreach ( $page['items'] as $job ) {
			$items[] = self::item( $job, $clients );
		}
		return $this->success(
			array(
				'items'   => $items,
				'total'   => (int) $page['total'],
				'pending' => $approvals->pending_count(),
			)
		);
	}

	/**
	 * Approve or deny one job as the current user.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function decide( \WP_REST_Request $request ) {
		$job_id    = (string) $request['job_id'];
		$approvals = new Approvals();
		$decided   = $approvals->decide( $job_id, 'approve' === $request->get_param( 'decision' ), get_current_user_id() );
		if ( is_wp_error( $decided ) ) {
			$data = $decided->get_error_data();
			return new \WP_Error(
				(string) $decided->get_error_code(),
				$decided->get_error_message(),
				array( 'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400 )
			);
		}
		$job     = $approvals->find( $job_id );
		$clients = array();
		return $this->success(
			array(
				'item'    => null === $job ? null : self::item( $job, $clients ),
				'pending' => $approvals->pending_count(),
			)
		);
	}

	/**
	 * A job with the names the screen shows, and the request as plain text (section 16: the approver
	 * sees the full request). The route needs manage_options, as only those users may decide.
	 *
	 * @since 0.1.0
	 * @since NEXT Adds `input`, the request as text.
	 * @param array<string, mixed>  $job     Job from Approvals::job().
	 * @param array<string, string> $clients Client names already looked up, by id.
	 * @return array<string, mixed>
	 */
	private static function item( array $job, array &$clients ): array {
		$user    = get_userdata( (int) $job['user_id'] );
		$decider = (int) $job['decided_by'] > 0 ? get_userdata( (int) $job['decided_by'] ) : false;
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( (string) $job['tool'] ) : null;
		$input   = self::request_text( $job['input'] ?? array() );
		unset( $job['input'], $job['credential'] );
		return array_merge(
			$job,
			array(
				'input'           => $input,
				'user'            => array(
					'id'           => (int) $job['user_id'],
					'display_name' => $user ? $user->display_name : __( 'Deleted user', 'wpswings-ai-connect' ),
				),
				'client'          => array(
					'id'   => (string) $job['client_id'],
					'name' => self::client_name( (string) $job['client_id'], (string) $job['auth_method'], $clients ),
				),
				'tool_label'      => $ability ? (string) $ability->get_label() : (string) $job['tool'],
				'decided_by_name' => $decider ? $decider->display_name : '',
			)
		);
	}

	/**
	 * The request as indented JSON, without credentials. Email addresses stay: the approver has to
	 * check them (section 16). Shown as text, never as HTML.
	 *
	 * @since NEXT
	 * @param mixed $input Decoded input.
	 */
	private static function request_text( $input ): string {
		if ( ! is_array( $input ) || array() === $input ) {
			return '';
		}
		$text = wp_json_encode( self::prepare( $input ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// Once more for credentials used as a key.
		return Redactor::strip_credentials( false === $text ? '' : $text );
	}

	/**
	 * The input with credentials removed and long values shortened one by one, at any depth, so every
	 * field of the request stays visible. The key is checked first, so a whole list under a secret key
	 * (`api_keys`, `auth`) is masked too.
	 *
	 * @param array<mixed> $input Input.
	 * @return array<mixed>
	 */
	private static function prepare( array $input ): array {
		$left = 0;
		// Only lists are shortened; an object keeps every key.
		if ( wp_is_numeric_array( $input ) && count( $input ) > self::LIST_MAX ) {
			$left  = count( $input ) - self::LIST_MAX;
			$input = array_slice( $input, 0, self::LIST_MAX );
		}
		foreach ( $input as $key => $value ) {
			if ( Redactor::MASK === Redactor::mask( (string) $key, '' ) ) {
				$input[ $key ] = Redactor::MASK;
			} elseif ( is_array( $value ) ) {
				$input[ $key ] = self::prepare( $value );
			} elseif ( is_string( $value ) ) {
				// Credentials first: a cut could leave half of one, which no longer looks like one.
				$input[ $key ] = self::shorten( Redactor::strip_credentials( $value ) );
			}
		}
		if ( $left > 0 ) {
			/* translators: %s: number of list items. */
			$input[] = sprintf( _n( '… (%s more item is not shown)', '… (%s more items are not shown)', $left, 'wpswings-ai-connect' ), number_format_i18n( $left ) );
		}
		return $input;
	}

	/**
	 * A text value cut to TEXT_MAX characters, saying how much is left out. Characters, not bytes, so a
	 * multi-byte character is never cut in half (as Redactor::cut()).
	 *
	 * @param string $text Text.
	 */
	private static function shorten( string $text ): string {
		$multibyte = function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' );
		$left      = ( $multibyte ? mb_strlen( $text ) : strlen( $text ) ) - self::TEXT_MAX;
		if ( $left <= 0 ) {
			return $text;
		}
		$start = $multibyte ? mb_substr( $text, 0, self::TEXT_MAX ) : substr( $text, 0, self::TEXT_MAX );
		/* translators: %s: number of characters. */
		return $start . sprintf( _n( '… (%s more character is not shown)', '… (%s more characters are not shown)', $left, 'wpswings-ai-connect' ), number_format_i18n( $left ) );
	}

	/**
	 * Display name of the connection that asked.
	 *
	 * @since 0.1.0
	 * @param string                $client_id   OAuth client id, or ''.
	 * @param string                $auth_method Auth method.
	 * @param array<string, string> $cache       Names already looked up.
	 */
	private static function client_name( string $client_id, string $auth_method, array &$cache ): string {
		if ( Context::METHOD_APP_PASSWORD === $auth_method ) {
			return __( 'Application Password', 'wpswings-ai-connect' );
		}
		if ( Context::METHOD_COOKIE === $auth_method || '' === $client_id ) {
			return __( 'Browser', 'wpswings-ai-connect' );
		}
		if ( ! isset( $cache[ $client_id ] ) ) {
			$row                 = ( new ClientRepository() )->row( $client_id );
			$cache[ $client_id ] = null === $row ? __( 'Removed AI app', 'wpswings-ai-connect' ) : ClientRepository::from_row( $row )->name();
		}
		return $cache[ $client_id ];
	}
}
