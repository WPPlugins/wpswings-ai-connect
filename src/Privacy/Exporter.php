<?php
/**
 * Personal data exporter.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Privacy;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Auth\OAuthAuthenticator;
use WPSwings\AIConnect\Auth\TokenService;
use WPSwings\AIConnect\Core\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a user's AI activity, AI connections and the Application Passwords they used with AI apps.
 * Never tokens, hashes or request ids.
 *
 * @since 0.1.0
 */
final class Exporter {

	/**
	 * Activity entries per page.
	 *
	 * @since 0.1.0
	 */
	const PER_PAGE = 100;

	/**
	 * Exporter callback.
	 *
	 * @since 0.1.0
	 * @param string $email Email of the request.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page = max( 1, (int) $page );
		$data = array();
		if ( 1 === $page ) {
			$data = array_merge( self::connections( $user->ID ), self::app_passwords( $user->ID ) );
		}

		$rows = Services::activity_log()->query(
			array(
				'user_id'  => $user->ID,
				'page'     => $page,
				'per_page' => self::PER_PAGE,
			)
		);
		$apps = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'wps-ai-activity',
				'group_label' => __( 'AI assistant activity', 'wpswings-ai-connect' ),
				'item_id'     => 'wps-ai-activity-' . (int) $row['id'],
				'data'        => array(
					self::pair( __( 'Time (UTC)', 'wpswings-ai-connect' ), (string) $row['created_at'] ),
					self::pair( __( 'Action', 'wpswings-ai-connect' ), (string) $row['tool'] ),
					self::pair( __( 'What happened', 'wpswings-ai-connect' ), (string) $row['summary'] ),
					self::pair( __( 'Result', 'wpswings-ai-connect' ), (string) $row['status'] ),
					self::pair( __( 'AI app', 'wpswings-ai-connect' ), self::app( (string) $row['client_id'], (string) $row['auth_method'], $apps ) ),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Exporter callback for the undo history: the user's journal entries (section 17), when the
	 * journal is installed. Time, action, summary, the changed item and whether it was undone;
	 * never the stored before and after copies or request ids.
	 *
	 * @since 0.1.0
	 * @param string $email Email of the request.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export_journal( $email, $page = 1 ): array {
		global $wpdb;
		$journal = '\\WPSwings\\AIConnect\\Safety\\Journal';
		$user    = get_user_by( 'email', (string) $email );
		if ( ! $user || ! class_exists( $journal ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page  = max( 1, (int) $page );
		$table = $journal::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only, table name from the journal.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, client_id, auth_method, tool, summary, object_type, object_id, status FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $user->ID, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		$apps = array();
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'wps-ai-journal',
				'group_label' => __( 'Changes AI assistants made (undo history)', 'wpswings-ai-connect' ),
				'item_id'     => 'wps-ai-journal-' . (int) $row['id'],
				'data'        => array(
					self::pair( __( 'Time (UTC)', 'wpswings-ai-connect' ), (string) $row['created_at'] ),
					self::pair( __( 'AI app', 'wpswings-ai-connect' ), self::app( (string) $row['client_id'], (string) $row['auth_method'], $apps ) ),
					self::pair( __( 'Action', 'wpswings-ai-connect' ), (string) $row['tool'] ),
					self::pair( __( 'What changed', 'wpswings-ai-connect' ), (string) $row['summary'] ),
					self::pair( __( 'Item', 'wpswings-ai-connect' ), $row['object_type'] . ' #' . (int) $row['object_id'] ),
					self::pair( __( 'Undo status', 'wpswings-ai-connect' ), (string) $row['status'] ),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * The AI app's name for an entry: the client's name, or how it connected when there is no client.
	 *
	 * @since 0.1.0
	 * @param string                $client_id   Client id ('' for Application Passwords and the browser).
	 * @param string                $auth_method How it connected.
	 * @param array<string, string> $cache       Names already looked up, by client id.
	 */
	private static function app( string $client_id, string $auth_method, array &$cache ): string {
		if ( '' === $client_id ) {
			return Context::METHOD_APP_PASSWORD === $auth_method ? __( 'Application Password', 'wpswings-ai-connect' ) : __( 'Browser', 'wpswings-ai-connect' );
		}
		if ( ! isset( $cache[ $client_id ] ) ) {
			$row                 = ( new ClientRepository() )->row( $client_id );
			$cache[ $client_id ] = null === $row ? $client_id : ClientRepository::from_row( $row )->name();
		}
		return $cache[ $client_id ];
	}

	/**
	 * The user's AI app connections.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return array<int, array<string, mixed>>
	 */
	private static function connections( int $user_id ): array {
		$clients = new ClientRepository();
		$out     = array();
		foreach ( ( new TokenService() )->grants_of( $user_id ) as $grant ) {
			$row   = $clients->row( (string) $grant['client_id'] );
			$name  = null === $row ? (string) $grant['client_id'] : ClientRepository::from_row( $row )->name();
			$out[] = array(
				'group_id'    => 'wps-ai-connections',
				'group_label' => __( 'AI app connections', 'wpswings-ai-connect' ),
				'item_id'     => 'wps-ai-connection-' . md5( (string) $grant['client_id'] ),
				'data'        => array(
					self::pair( __( 'AI app', 'wpswings-ai-connect' ), $name ),
					self::pair( __( 'Access', 'wpswings-ai-connect' ), (string) $grant['scopes'] ),
					self::pair( __( 'Connected (UTC)', 'wpswings-ai-connect' ), (string) $grant['created_at'] ),
					self::pair( __( 'Last used (UTC)', 'wpswings-ai-connect' ), (string) $grant['last_used_at'] ),
				),
			);
		}
		return $out;
	}

	/**
	 * Application Passwords the user used with AI apps.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return array<int, array<string, mixed>>
	 */
	private static function app_passwords( int $user_id ): array {
		$uuids = get_user_meta( $user_id, OAuthAuthenticator::APP_PASSWORDS_META, true );
		if ( ! is_array( $uuids ) || ! class_exists( '\WP_Application_Passwords' ) ) {
			return array();
		}
		$out = array();
		foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			if ( ! in_array( $item['uuid'], $uuids, true ) ) {
				continue;
			}
			$out[] = array(
				'group_id'    => 'wps-ai-app-passwords',
				'group_label' => __( 'Application Passwords used by AI apps', 'wpswings-ai-connect' ),
				'item_id'     => 'wps-ai-app-password-' . $item['uuid'],
				'data'        => array(
					self::pair( __( 'Name', 'wpswings-ai-connect' ), (string) $item['name'] ),
					self::pair( __( 'Created', 'wpswings-ai-connect' ), $item['created'] ? gmdate( 'Y-m-d H:i:s', (int) $item['created'] ) : '' ),
					self::pair( __( 'Last used', 'wpswings-ai-connect' ), $item['last_used'] ? gmdate( 'Y-m-d H:i:s', (int) $item['last_used'] ) : '' ),
				),
			);
		}
		return $out;
	}

	/**
	 * One name and value.
	 *
	 * @since 0.1.0
	 * @param string $name  Label.
	 * @param string $value Value.
	 * @return array{name: string, value: string}
	 */
	private static function pair( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
