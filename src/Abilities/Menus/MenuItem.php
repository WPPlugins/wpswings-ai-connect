<?php
/**
 * Shared helpers of the menu tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Menus;

use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Finding menus and items, and their fields as the tools return them (docs/ARCHITECTURE.md, section 20).
 *
 * @since 0.1.0
 */
final class MenuItem {

	/**
	 * Tool type to core's menu item type.
	 */
	const TYPES = array(
		'post'   => 'post_type',
		'term'   => 'taxonomy',
		'custom' => 'custom',
	);

	/**
	 * A classic menu by id.
	 *
	 * @since 0.1.0
	 * @param int $id Menu (nav_menu term) id.
	 * @return \WP_Term|\WP_Error
	 */
	public static function menu( int $id ) {
		$menu = $id > 0 ? wp_get_nav_menu_object( $id ) : false;
		if ( ! $menu instanceof \WP_Term ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: menu id. */
				sprintf( __( 'Not found: there is no menu %d.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'list the menus with wps-ai/menus-list.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $menu;
	}

	/**
	 * One item of a menu.
	 *
	 * @since 0.1.0
	 * @param int $id      Item id.
	 * @param int $menu_id Menu id.
	 * @return \WP_Post|\WP_Error
	 */
	public static function item( int $id, int $menu_id ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'nav_menu_item' !== $post->post_type || ! has_term( $menu_id, 'nav_menu', $post ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: 1: item id, 2: menu id. */
				sprintf( __( 'Not found: menu %2$d has no item %1$d.', 'wpswings-ai-connect' ), $id, $menu_id ),
				array(
					'status' => 404,
					'fix'    => __( 'list the items with wps-ai/menus-list and menu_id.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $post;
	}

	/**
	 * The fields of one item; its title wrapped as untrusted (section 10.8).
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post Item post.
	 * @return array<string, mixed>
	 */
	public static function output( \WP_Post $post ): array {
		$item = (array) wp_setup_nav_menu_item( clone $post );
		$item = array_merge(
			array(
				'type'             => '',
				'title'            => '',
				'object'           => '',
				'object_id'        => 0,
				'url'              => '',
				'menu_item_parent' => 0,
			),
			$item
		);
		$type = array_search( (string) $item['type'], self::TYPES, true );
		return array(
			'id'        => (int) $post->ID,
			'title'     => Untrusted::wrap( wp_specialchars_decode( (string) $item['title'], ENT_QUOTES ), 'post:' . $post->ID . '/title' ),
			'type'      => false === $type ? (string) $item['type'] : (string) $type,
			'object'    => (string) $item['object'],
			'object_id' => (int) $item['object_id'],
			'url'       => (string) $item['url'],
			'parent'    => (int) $item['menu_item_parent'],
			'position'  => (int) $post->menu_order,
		);
	}

	/**
	 * JSON Schema properties of output().
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function schema_properties(): array {
		return array(
			'id'        => array( 'type' => 'integer' ),
			'title'     => array( 'type' => 'string' ),
			'type'      => array( 'type' => 'string' ),
			'object'    => array( 'type' => 'string' ),
			'object_id' => array( 'type' => 'integer' ),
			'url'       => array( 'type' => 'string' ),
			'parent'    => array( 'type' => 'integer' ),
			'position'  => array( 'type' => 'integer' ),
		);
	}

	/**
	 * Location slugs a menu is assigned to now.
	 *
	 * @since 0.1.0
	 * @param int $menu_id Menu id.
	 * @return string[]
	 */
	public static function locations_of( int $menu_id ): array {
		$registered = get_registered_nav_menus();
		$slugs      = array();
		foreach ( get_nav_menu_locations() as $location => $assigned ) {
			if ( (int) $assigned === $menu_id && isset( $registered[ $location ] ) ) {
				$slugs[] = (string) $location;
			}
		}
		sort( $slugs );
		return $slugs;
	}

	/**
	 * Error for a theme without classic menu locations (block themes).
	 *
	 * @since 0.1.0
	 */
	public static function no_locations(): \WP_Error {
		return ContentItem::invalid(
			__( 'the active theme has no classic menu locations. Block themes place menus with the Navigation block, which these tools do not edit.', 'wpswings-ai-connect' ),
			__( 'leave out locations, and add the menu in the Site Editor instead.', 'wpswings-ai-connect' )
		);
	}
}
