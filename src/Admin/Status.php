<?php
/**
 * The header status line: server readiness and connected AI clients.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads cached data only: never runs checks on page load.
 *
 * @since 0.1.0
 */
final class Status {

	/**
	 * Status for window.wpsAiAdmin.
	 *
	 * @since 0.1.0
	 * @return array{ready: bool|null, clients_connected: int}
	 */
	public static function get(): array {
		return array(
			'ready'             => self::ready(),
			'clients_connected' => self::clients_connected(),
		);
	}

	/**
	 * True when the cached health results have no failure, false when one fails, null before a check ran.
	 *
	 * @since 0.1.0
	 */
	public static function ready(): ?bool {
		$health = \WPSwings\AIConnect\Health\Runner::cached();
		if ( null === $health ) {
			return null;
		}
		foreach ( $health['checks'] as $check ) {
			if ( is_array( $check ) && isset( $check['status'] ) && 'fail' === $check['status'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * OAuth clients with a live grant: a refresh token that is neither revoked nor expired.
	 *
	 * @since 0.1.0
	 */
	public static function clients_connected(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'wps_ai_tokens';
		// The tokens table arrives with the OAuth token endpoint; without it nobody is connected.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check on our admin page only.
			return 0;
		}
		$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, our admin page only.
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT client_id ) FROM %i WHERE type = 'refresh' AND revoked_at IS NULL AND expires_at > %s",
				$table,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return (int) $count;
	}
}
