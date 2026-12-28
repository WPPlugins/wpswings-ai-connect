<?php
/**
 * Scope rules (docs/ARCHITECTURE.md, section 4).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Parsing and narrowing of OAuth scopes.
 *
 * @since 0.1.0
 */
final class Scopes {

	/**
	 * Scope used when a request names none.
	 *
	 * @since 0.1.0
	 */
	const DEFAULT_REQUEST = 'wps.read wps.write';

	/**
	 * Scopes from a space-separated string, in the order of Metadata::SCOPES; null when one is unknown.
	 *
	 * @since 0.1.0
	 * @param string $scope Space-separated scope string from the request.
	 * @return string[]|null
	 */
	public static function parse( string $scope ): ?array {
		$requested = preg_split( '/ +/', trim( $scope ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $requested ) {
			return null;
		}
		foreach ( $requested as $name ) {
			if ( ! in_array( $name, Metadata::SCOPES, true ) ) {
				return null;
			}
		}
		return array_values( array_intersect( Metadata::SCOPES, $requested ) );
	}

	/**
	 * Scopes the user's capabilities allow: read gives wps.read, edit_posts adds wps.write,
	 * manage_options adds wps.admin, and edit_shop_orders (WooCommerce's shop managers and
	 * administrators) adds wps.customers, the customer-data scope. A user without read (no role on
	 * this site), or on multisite not a member of this site, gets none.
	 *
	 * @since 0.1.0
	 * @param int $user_id User id.
	 * @return string[]
	 */
	public static function for_user( int $user_id ): array {
		if ( ! user_can( $user_id, 'read' ) || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) ) {
			return array();
		}
		$scopes = array( 'wps.read' );
		if ( user_can( $user_id, 'edit_posts' ) ) {
			$scopes[] = 'wps.write';
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			$scopes[] = 'wps.admin';
		}
		if ( user_can( $user_id, 'edit_shop_orders' ) ) {
			$scopes[] = 'wps.customers';
		}
		return $scopes;
	}

	/**
	 * Requested scopes the user can really grant.
	 *
	 * @since 0.1.0
	 * @param string[] $requested Requested scopes.
	 * @param int      $user_id   User id.
	 * @return string[]
	 */
	public static function grantable( array $requested, int $user_id ): array {
		return array_values( array_intersect( $requested, self::for_user( $user_id ) ) );
	}
}
