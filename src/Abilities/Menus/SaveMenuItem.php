<?php
/**
 * Ability wps-ai/menu-items-save.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Menus;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Create or edit one item of a classic menu (docs/ARCHITECTURE.md, section 20).
 *
 * @since 0.1.0
 */
final class SaveMenuItem extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/menu-items-save';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'settings';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Save a menu item', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Add an item to a classic menu, or edit one (pass id). An item links to published content (type post, object_id), a term (type term, object_id) or a URL (type custom, url and title). The change can be undone with wps-ai/undo.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'menu_id'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'id'        => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'type'      => array(
					'type' => 'string',
					'enum' => array_keys( MenuItem::TYPES ),
				),
				'object_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'url'       => array(
					'type'      => 'string',
					'maxLength' => 2000,
				),
				'title'     => array(
					'type'      => 'string',
					'maxLength' => 200,
				),
				'parent'    => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'Item of the same menu to nest under; 0 for the top level.', 'wpswings-ai-connect' ),
				),
				'position'  => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'required'             => array( 'menu_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		$properties = MenuItem::schema_properties();
		unset( $properties['object'] );
		return array(
			'type'       => 'object',
			'properties' => array_merge(
				$properties,
				array(
					'menu_id' => array( 'type' => 'integer' ),
					'created' => array( 'type' => 'boolean' ),
					'summary' => array( 'type' => 'string' ),
					'undo_id' => array( 'type' => 'string' ),
				)
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.admin';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capability(): string {
		return 'edit_theme_options';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function approval_by_input(): bool {
		return true;
	}

	/**
	 * A custom link (type custom or a url) could add any address to a menu, so it waits for approval (section 16, WAIC-47).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		return isset( $input['url'] ) || ( isset( $input['type'] ) && 'custom' === $input['type'] );
	}

	/**
	 * The menu, the item and where the link goes (section 16). The URL is named only when one is
	 * given: the site owner can require approval for every call of this tool, also for items that
	 * link to a content item or a term.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$menu_id = isset( $input['menu_id'] ) ? (int) $input['menu_id'] : 0;
		$menu    = wp_get_nav_menu_object( $menu_id );
		$name    = $menu instanceof \WP_Term ? ApprovalSummary::quote( $menu->name ) : (string) $menu_id;
		$id      = isset( $input['id'] ) ? (int) $input['id'] : 0;
		if ( isset( $input['url'] ) ) {
			$url = ApprovalSummary::url( (string) $input['url'] );
			if ( $id > 0 ) {
				/* translators: 1: menu item id, 2: quoted menu name, 3: quoted URL. */
				$summary = sprintf( __( 'Change menu item %1$d in the menu %2$s to link to %3$s', 'wpswings-ai-connect' ), $id, $name, $url );
			} else {
				/* translators: 1: quoted URL, 2: quoted menu name. */
				$summary = sprintf( __( 'Add a custom link to %1$s in the menu %2$s', 'wpswings-ai-connect' ), $url, $name );
			}
		} elseif ( $id > 0 && isset( $input['object_id'] ) ) {
			/* translators: 1: menu item id, 2: quoted menu name, 3: the content item or term it links to. */
			$summary = sprintf( __( 'Change menu item %1$d in the menu %2$s to link to %3$s', 'wpswings-ai-connect' ), $id, $name, self::linked( $input, $id ) );
		} elseif ( $id > 0 ) {
			/* translators: 1: menu item id, 2: quoted menu name. */
			$summary = sprintf( __( 'Change menu item %1$d in the menu %2$s', 'wpswings-ai-connect' ), $id, $name );
		} elseif ( isset( $input['type'] ) && 'custom' === $input['type'] ) {
			/* translators: %s: quoted menu name. */
			$summary = sprintf( __( 'Add a custom link in the menu %s', 'wpswings-ai-connect' ), $name );
		} else {
			/* translators: 1: the content item or term it links to, 2: quoted menu name. */
			$summary = sprintf( __( 'Add a link to %1$s in the menu %2$s', 'wpswings-ai-connect' ), self::linked( $input, 0 ), $name );
		}
		if ( isset( $input['title'] ) ) {
			/* translators: 1: the summary above, 2: quoted link text. */
			$summary = sprintf( __( '%1$s, titled %2$s', 'wpswings-ai-connect' ), $summary, ApprovalSummary::quote( (string) $input['title'] ) );
		}
		return $summary;
	}

	/**
	 * The content item or term a call links an item to, for its approval summary.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 * @param int                  $id    Existing menu item id; 0 for a new item.
	 */
	private static function linked( array $input, int $id ): string {
		$object_id = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;
		$kind      = isset( $input['type'] ) ? (string) $input['type'] : '';
		if ( '' === $kind && $id > 0 ) {
			$kind = 'taxonomy' === get_post_meta( $id, '_menu_item_type', true ) ? 'term' : 'post';
		}
		if ( 'term' !== $kind ) {
			return ApprovalSummary::post( $object_id );
		}
		$term = get_term( $object_id );
		if ( $term instanceof \WP_Term ) {
			/* translators: 1: quoted term name, 2: term id. */
			return sprintf( __( 'the term %1$s (%2$d)', 'wpswings-ai-connect' ), ApprovalSummary::quote( $term->name ), $object_id );
		}
		/* translators: %d: term id. */
		return sprintf( __( 'term %d', 'wpswings-ai-connect' ), $object_id );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$menu = MenuItem::menu( (int) $input['menu_id'] );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$menu_id = (int) $menu->term_id;

		$id   = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$args = array();
		if ( $id ) {
			$post = MenuItem::item( $id, $menu_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$args = self::current_args( $post );
			$type = (string) array_search( $args['menu-item-type'], MenuItem::TYPES, true );
			if ( isset( $input['type'] ) && $input['type'] !== $type ) {
				return ContentItem::invalid( __( 'the type of an item cannot be changed.', 'wpswings-ai-connect' ), __( 'add a new item with the other type instead.', 'wpswings-ai-connect' ) );
			}
		} else {
			if ( ! isset( $input['type'] ) ) {
				return ContentItem::invalid( __( 'a new item needs a type.', 'wpswings-ai-connect' ), __( 'pass type post or term with object_id, or custom with url and title.', 'wpswings-ai-connect' ) );
			}
			$type = (string) $input['type'];
			$args = array(
				'menu-item-type'   => MenuItem::TYPES[ $type ],
				'menu-item-status' => 'publish',
			);
		}

		$target = self::target( $type, $input, $id );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$args = array_merge( $args, $target );

		if ( isset( $input['title'] ) ) {
			// Filtered for every user: the menu prints the title on every page (section 10.5).
			$args['menu-item-title'] = Html::filter( (string) $input['title'] );
		}
		if ( isset( $input['parent'] ) ) {
			$parent = (int) $input['parent'];
			if ( $parent ) {
				if ( $parent === $id ) {
					return ContentItem::invalid( __( 'an item cannot be its own parent.', 'wpswings-ai-connect' ), __( 'pass another item of the menu, or 0.', 'wpswings-ai-connect' ) );
				}
				$found = MenuItem::item( $parent, $menu_id );
				if ( is_wp_error( $found ) ) {
					return ContentItem::invalid(
						/* translators: 1: item id, 2: menu id. */
						sprintf( __( 'parent %1$d is not an item of menu %2$d.', 'wpswings-ai-connect' ), $parent, $menu_id ),
						__( 'list the items with wps-ai/menus-list and menu_id.', 'wpswings-ai-connect' )
					);
				}
				// The new parent must not be one of the item's own descendants (A under B under A).
				if ( $id && self::is_descendant( $parent, $id ) ) {
					return ContentItem::invalid(
						/* translators: 1: parent item id, 2: item id. */
						sprintf( __( 'item %1$d is under item %2$d, so it cannot become its parent.', 'wpswings-ai-connect' ), $parent, $id ),
						__( 'move that item elsewhere first, or pass another parent.', 'wpswings-ai-connect' )
					);
				}
			}
			$args['menu-item-parent-id'] = $parent;
		}
		if ( isset( $input['position'] ) ) {
			$args['menu-item-position'] = (int) $input['position'];
		} elseif ( ! $id ) {
			$args['menu-item-position'] = self::next_position( $menu_id );
		}

		$before = $id ? Journal::capture( 'post', $id ) : null;
		$saved  = wp_update_nav_menu_item( $menu_id, $id, wp_slash( $args ) );
		if ( is_wp_error( $saved ) ) {
			return ContentItem::failed( $saved, $this->name() );
		}
		$saved = (int) $saved;
		$post  = get_post( $saved );
		if ( ! $post instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'menu_item_missing', (string) $saved ), $this->name() );
		}

		$summary = $id
			/* translators: 1: item id, 2: menu id. */
			? sprintf( __( 'Updated item %1$d of menu %2$d', 'wpswings-ai-connect' ), $saved, $menu_id )
			/* translators: 1: item id, 2: menu id. */
			: sprintf( __( 'Added item %1$d to menu %2$d', 'wpswings-ai-connect' ), $saved, $menu_id );
		$undo = $this->journal( $summary, array( Journal::change( 'post', $saved, $before ) ) );

		$output = MenuItem::output( $post );
		unset( $output['object'] );
		$output = array_merge(
			$output,
			array(
				'menu_id' => $menu_id,
				'created' => ! $id,
				'summary' => '' === $undo && $id ? __( 'The item already had these values', 'wpswings-ai-connect' ) : $summary,
			)
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * What the item links to: object and object id, or URL. Required when creating; when editing,
	 * only what is given changes.
	 *
	 * @since 0.1.0
	 * @param string               $type  Tool type.
	 * @param array<string, mixed> $input Input.
	 * @param int                  $id    Item id; 0 when creating.
	 * @return array<string, mixed>|\WP_Error Arguments for wp_update_nav_menu_item().
	 */
	private static function target( string $type, array $input, int $id ) {
		if ( 'custom' === $type ) {
			if ( isset( $input['object_id'] ) ) {
				return ContentItem::invalid( __( 'a custom item has a url, not an object_id.', 'wpswings-ai-connect' ), __( 'pass url instead.', 'wpswings-ai-connect' ) );
			}
			if ( ! $id && ( ! isset( $input['url'] ) || ! isset( $input['title'] ) || '' === trim( (string) $input['title'] ) ) ) {
				return ContentItem::invalid( __( 'a custom item needs a url and a title.', 'wpswings-ai-connect' ), __( 'pass both.', 'wpswings-ai-connect' ) );
			}
			if ( ! isset( $input['url'] ) ) {
				return array();
			}
			$url    = trim( (string) $input['url'] );
			$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			$clean  = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $clean ) {
				return ContentItem::invalid( __( 'the url must be an http or https address.', 'wpswings-ai-connect' ), __( 'pass a full address, e.g. https://example.com/about.', 'wpswings-ai-connect' ) );
			}
			return array(
				'menu-item-url'    => $clean,
				'menu-item-object' => 'custom',
			);
		}

		if ( isset( $input['url'] ) ) {
			return ContentItem::invalid( __( 'only custom items take a url; this item links to its object.', 'wpswings-ai-connect' ), __( 'pass object_id instead, or add a custom item.', 'wpswings-ai-connect' ) );
		}
		if ( ! isset( $input['object_id'] ) ) {
			return $id ? array() : ContentItem::invalid(
				/* translators: %s: item type. */
				sprintf( __( 'a %s item needs an object_id.', 'wpswings-ai-connect' ), $type ),
				__( 'pass the id of the content or term to link to.', 'wpswings-ai-connect' )
			);
		}
		$object_id = (int) $input['object_id'];

		if ( 'post' === $type ) {
			$post = get_post( $object_id );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, ContentItem::types(), true ) || 'publish' !== $post->post_status || ! current_user_can( 'read_post', $object_id ) ) {
				return ContentItem::invalid(
					/* translators: %d: post id. */
					sprintf( __( 'object_id %d is not published content you can read.', 'wpswings-ai-connect' ), $object_id ),
					__( 'find published content with wps-ai/content-search.', 'wpswings-ai-connect' )
				);
			}
			return array(
				'menu-item-object'    => $post->post_type,
				'menu-item-object-id' => $object_id,
				'menu-item-url'       => '',
			);
		}

		$term = get_term( $object_id );
		if ( ! $term instanceof \WP_Term || ! is_taxonomy_viewable( $term->taxonomy ) || 'nav_menu' === $term->taxonomy ) {
			return ContentItem::invalid(
				/* translators: %d: term id. */
				sprintf( __( 'object_id %d is not a term of a public taxonomy.', 'wpswings-ai-connect' ), $object_id ),
				__( 'find terms with wps-ai/terms-list.', 'wpswings-ai-connect' )
			);
		}
		return array(
			'menu-item-object'    => $term->taxonomy,
			'menu-item-object-id' => $object_id,
			'menu-item-url'       => '',
		);
	}

	/**
	 * Whether an item is the given ancestor or below it, walking up the parents.
	 *
	 * @since 0.1.0
	 * @param int $item     Item to start from.
	 * @param int $ancestor Item to look for.
	 */
	private static function is_descendant( int $item, int $ancestor ): bool {
		$seen = array();
		while ( $item > 0 && ! isset( $seen[ $item ] ) ) {
			if ( $item === $ancestor ) {
				return true;
			}
			$seen[ $item ] = true;
			$item          = (int) get_post_meta( $item, '_menu_item_menu_item_parent', true );
		}
		return false;
	}

	/**
	 * Position after the last item; 1 for an empty menu (core would start at 0).
	 *
	 * @since 0.1.0
	 * @param int $menu_id Menu id.
	 */
	private static function next_position( int $menu_id ): int {
		$last  = 0;
		$items = wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'publish,draft' ) );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$last = max( $last, (int) $item->menu_order );
		}
		return $last + 1;
	}

	/**
	 * The item's stored values as wp_update_nav_menu_item() arguments, since that function resets
	 * every argument it is not given.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post Item post.
	 * @return array<string, mixed>
	 */
	private static function current_args( \WP_Post $post ): array {
		$id      = (int) $post->ID;
		$classes = get_post_meta( $id, '_menu_item_classes', true );
		return array(
			'menu-item-object-id'   => (int) get_post_meta( $id, '_menu_item_object_id', true ),
			'menu-item-object'      => (string) get_post_meta( $id, '_menu_item_object', true ),
			'menu-item-parent-id'   => (int) get_post_meta( $id, '_menu_item_menu_item_parent', true ),
			'menu-item-position'    => (int) $post->menu_order,
			'menu-item-type'        => (string) get_post_meta( $id, '_menu_item_type', true ),
			'menu-item-title'       => $post->post_title,
			'menu-item-url'         => (string) get_post_meta( $id, '_menu_item_url', true ),
			'menu-item-description' => $post->post_content,
			'menu-item-attr-title'  => $post->post_excerpt,
			'menu-item-target'      => (string) get_post_meta( $id, '_menu_item_target', true ),
			'menu-item-classes'     => is_array( $classes ) ? implode( ' ', $classes ) : '',
			'menu-item-xfn'         => (string) get_post_meta( $id, '_menu_item_xfn', true ),
			'menu-item-status'      => $post->post_status,
		);
	}
}
