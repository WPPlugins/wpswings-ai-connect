<?php
/**
 * The Connections screen: list and revoke OAuth clients and Application Passwords.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\OAuthAuthenticator;
use WPSwings\AIConnect\Auth\TokenService;
use WPSwings\AIConnect\Db\Tables\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * GET wps-ai/v1/admin/connections, DELETE …/connections/client and DELETE …/connections/app-password.
 *
 * @since 0.1.0
 */
final class ConnectionsController extends AbstractController {

	/**
	 * Token storage.
	 *
	 * @var TokenService
	 */
	private $tokens;

	/**
	 * Client storage.
	 *
	 * @var ClientRepository
	 */
	private $clients;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param TokenService|null     $tokens  Token storage.
	 * @param ClientRepository|null $clients Client storage.
	 */
	public function __construct( ?TokenService $tokens = null, ?ClientRepository $clients = null ) {
		$this->tokens  = $tokens ? $tokens : new TokenService();
		$this->clients = $clients ? $clients : new ClientRepository();
	}

	/**
	 * Register the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'connections',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'list' ),
			)
		);
		$this->route(
			'connections/client',
			array(
				'methods'  => \WP_REST_Server::DELETABLE,
				'callback' => array( $this, 'revoke_client' ),
				'args'     => array(
					'user_id'   => self::user_id_arg(),
					'client_id' => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 1,
						'maxLength' => 255,
					),
				),
			)
		);
		$this->route(
			'connections/app-password',
			array(
				'methods'  => \WP_REST_Server::DELETABLE,
				'callback' => array( $this, 'revoke_app_password' ),
				'args'     => array(
					'user_id' => self::user_id_arg(),
					'uuid'    => array(
						'type'     => 'string',
						'required' => true,
						'format'   => 'uuid',
					),
				),
			)
		);
	}

	/**
	 * Both lists.
	 *
	 * @since 0.1.0
	 */
	public function list(): \WP_REST_Response {
		return $this->success( $this->lists() );
	}

	/**
	 * Revoke every token a user granted to a client, then return both lists.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_client( \WP_REST_Request $request ) {
		$revoked = $this->tokens->revoke_client( (int) $request['user_id'], (string) $request['client_id'] );
		if ( 0 === $revoked ) {
			return $this->error( 'wps_ai_not_found', __( 'That connection no longer exists.', 'wpswings-ai-connect' ), 404 );
		}
		return $this->success( $this->lists() );
	}

	/**
	 * Delete an Application Password that has used WPSwings AI Connect, then return both lists.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_app_password( \WP_REST_Request $request ) {
		$user_id = (int) $request['user_id'];
		$uuid    = (string) $request['uuid'];
		if ( ! in_array( $uuid, self::known_uuids( $user_id ), true ) ) {
			return $this->error( 'wps_ai_not_found', __( 'That Application Password is not used with WPSwings AI Connect.', 'wpswings-ai-connect' ), 404 );
		}
		// The same check as wp-admin's Application Passwords screen (e.g. on multisite, or with a plugin that limits it).
		if ( ! current_user_can( 'delete_app_password', $user_id, $uuid ) ) {
			return $this->error( 'wps_ai_forbidden', __( 'You cannot delete this user\'s Application Password.', 'wpswings-ai-connect' ), 403 );
		}

		$deleted = \WP_Application_Passwords::delete_application_password( $user_id, $uuid );
		if ( is_wp_error( $deleted ) && 'application_password_not_found' !== $deleted->get_error_code() ) {
			return $this->error( 'wps_ai_revoke_failed', __( 'The Application Password could not be deleted.', 'wpswings-ai-connect' ), 500 );
		}
		self::forget_uuids( $user_id, array( $uuid ) );
		return $this->success( $this->lists() );
	}

	/**
	 * Both lists for the screen.
	 *
	 * @since 0.1.0
	 * @return array{clients: list<array<string, mixed>>, app_passwords: list<array<string, mixed>>}
	 */
	public function lists(): array {
		return array(
			'clients'       => $this->client_rows(),
			'app_passwords' => self::app_password_rows(),
		);
	}

	/**
	 * One row per (user, client) with a refresh token that is neither revoked nor expired.
	 *
	 * @since 0.1.0
	 * @return list<array<string, mixed>>
	 */
	private function client_rows(): array {
		global $wpdb;
		$table = ( new Tokens() )->table();

		// Live grants, newest first: the first row of a (user, client) pair carries its current scopes.
		$live = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; grants must be current.
			$wpdb->prepare(
				"SELECT user_id, client_id, family_id, scopes FROM %i WHERE type = 'refresh' AND revoked_at IS NULL AND expires_at > %s ORDER BY created_at DESC, id DESC",
				$table,
				gmdate( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);
		if ( ! $live ) {
			return array();
		}

		$pairs    = array();
		$families = array();
		foreach ( $live as $row ) {
			$key = $row['user_id'] . '|' . $row['client_id'];
			if ( ! isset( $pairs[ $key ] ) ) {
				$pairs[ $key ] = array(
					'user_id'   => (int) $row['user_id'],
					'client_id' => (string) $row['client_id'],
					'scopes'    => array_values( array_filter( explode( ' ', (string) $row['scopes'] ) ) ),
				);
			}
			$families[ (string) $row['family_id'] ] = true;
		}

		// When each pair was connected (oldest token of its live grants) and last used (any of its tokens).
		$family_ids   = array_keys( $families );
		$placeholders = implode( ', ', array_fill( 0, count( $family_ids ), '%s' ) );
		$connected    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare(
				"SELECT user_id, client_id, MIN( created_at ) AS connected_at FROM %i WHERE family_id IN ( {$placeholders} ) GROUP BY user_id, client_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
				array_merge( array( $table ), $family_ids )
			),
			ARRAY_A
		);
		$used         = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->prepare( 'SELECT user_id, client_id, MAX( last_used_at ) AS last_used_at FROM %i GROUP BY user_id, client_id', $table ),
			ARRAY_A
		);
		$times        = array();
		foreach ( (array) $connected as $row ) {
			$times[ $row['user_id'] . '|' . $row['client_id'] ]['connected_at'] = $row['connected_at'];
		}
		foreach ( (array) $used as $row ) {
			$times[ $row['user_id'] . '|' . $row['client_id'] ]['last_used_at'] = $row['last_used_at'];
		}

		$rows = array();
		foreach ( $pairs as $key => $pair ) {
			$client_row = $this->clients->row( $pair['client_id'] );
			$client     = $client_row ? ClientRepository::from_row( $client_row ) : null;
			$name       = $client && '' !== $client->name() ? $client->name() : '';
			$domain     = $client ? $client->domain() : '';
			if ( '' === $domain ) {
				$host   = wp_parse_url( $pair['client_id'], PHP_URL_HOST );
				$domain = is_string( $host ) ? strtolower( $host ) : '';
			}
			$rows[] = array(
				'client_id'    => $pair['client_id'],
				'name'         => '' !== $name ? $name : ( '' !== $domain ? $domain : $pair['client_id'] ),
				'domain'       => $domain,
				'source'       => $client ? $client->source() : '',
				'user'         => self::user_summary( $pair['user_id'] ),
				'scopes'       => $pair['scopes'],
				'connected_at' => self::iso( isset( $times[ $key ]['connected_at'] ) ? $times[ $key ]['connected_at'] : null ),
				'last_used_at' => self::iso( isset( $times[ $key ]['last_used_at'] ) ? $times[ $key ]['last_used_at'] : null ),
			);
		}
		return $rows;
	}

	/**
	 * Application Passwords that have called the MCP route, per user. UUIDs whose password is gone are pruned.
	 *
	 * @since 0.1.0
	 * @return list<array<string, mixed>>
	 */
	private static function app_password_rows(): array {
		$user_ids = get_users(
			array(
				'meta_key' => OAuthAuthenticator::APP_PASSWORDS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few users have it; admin screen only.
				'fields'   => 'ID',
				'orderby'  => 'ID',
			)
		);

		$rows = array();
		foreach ( $user_ids as $user_id ) {
			$user_id = (int) $user_id;
			$known   = self::known_uuids( $user_id );
			$found   = array();
			foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
				if ( ! in_array( $item['uuid'], $known, true ) ) {
					continue;
				}
				$found[] = $item['uuid'];
				// Never the password hash, the app id or the last IP.
				$rows[] = array(
					'uuid'      => (string) $item['uuid'],
					'name'      => (string) $item['name'],
					'created'   => self::iso_timestamp( $item['created'] ),
					'last_used' => self::iso_timestamp( $item['last_used'] ),
					'user'      => self::user_summary( $user_id ),
				);
			}
			$gone = array_diff( $known, $found );
			if ( $gone ) {
				self::forget_uuids( $user_id, $gone );
			}
		}
		return $rows;
	}

	/**
	 * UUIDs recorded in a user's meta.
	 *
	 * @since 0.1.0
	 * @param int $user_id User.
	 * @return string[]
	 */
	private static function known_uuids( int $user_id ): array {
		$known = get_user_meta( $user_id, OAuthAuthenticator::APP_PASSWORDS_META, true );
		return is_array( $known ) ? array_values( array_filter( $known, 'is_string' ) ) : array();
	}

	/**
	 * Remove UUIDs from a user's meta; delete the meta when none is left.
	 *
	 * @since 0.1.0
	 * @param int      $user_id User.
	 * @param string[] $uuids   UUIDs to remove.
	 */
	private static function forget_uuids( int $user_id, array $uuids ): void {
		$left = array_values( array_diff( self::known_uuids( $user_id ), $uuids ) );
		if ( $left ) {
			update_user_meta( $user_id, OAuthAuthenticator::APP_PASSWORDS_META, $left );
		} else {
			delete_user_meta( $user_id, OAuthAuthenticator::APP_PASSWORDS_META );
		}
	}

	/**
	 * User id, display name and role name for a row. Administrators get no role name: "admin", not "admin (Administrator)".
	 *
	 * @since 0.1.0
	 * @param int $user_id User.
	 * @return array{id: int, display_name: string, role: string}
	 */
	private static function user_summary( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return array(
				'id'           => $user_id,
				/* translators: %d: user id. */
				'display_name' => sprintf( __( 'Deleted user #%d', 'wpswings-ai-connect' ), $user_id ),
				'role'         => '',
			);
		}
		$role  = '';
		$roles = wp_roles();
		if ( $user->roles ) {
			$slug = (string) reset( $user->roles );
			if ( 'administrator' !== $slug && isset( $roles->role_names[ $slug ] ) ) {
				$role = translate_user_role( $roles->role_names[ $slug ] );
			}
		}
		return array(
			'id'           => $user_id,
			'display_name' => $user->display_name,
			'role'         => $role,
		);
	}

	/**
	 * A UTC MySQL datetime as ISO 8601, or null.
	 *
	 * @since 0.1.0
	 * @param mixed $datetime Datetime or null.
	 */
	private static function iso( $datetime ): ?string {
		if ( ! is_string( $datetime ) || '' === $datetime ) {
			return null;
		}
		$time = strtotime( $datetime . ' UTC' );
		return false === $time ? null : gmdate( 'c', $time );
	}

	/**
	 * A Unix timestamp as ISO 8601, or null.
	 *
	 * @since 0.1.0
	 * @param mixed $timestamp Timestamp or null.
	 */
	private static function iso_timestamp( $timestamp ): ?string {
		return is_numeric( $timestamp ) && (int) $timestamp > 0 ? gmdate( 'c', (int) $timestamp ) : null;
	}

	/**
	 * Schema of a user_id argument.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	private static function user_id_arg(): array {
		return array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);
	}
}
