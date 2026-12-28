<?php
/**
 * Ability wps-ai/menus-save.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Menus;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Journal;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Create or rename a classic menu, and assign it to theme locations (docs/ARCHITECTURE.md, section 20).
 *
 * @since 0.1.0
 */
final class SaveMenu extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/menus-save';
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
		return __( 'Save a menu', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Create a classic menu (name, no id), rename one (id and name), and/or assign it to theme locations from wps-ai/menus-list. Add items with wps-ai/menu-items-save. The change can be undone with wps-ai/undo.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'name'      => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 200,
				),
				'locations' => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'minItems'    => 1,
					'maxItems'    => 50,
					'uniqueItems' => true,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'        => array( 'type' => 'integer' ),
				'name'      => array( 'type' => 'string' ),
				'created'   => array( 'type' => 'boolean' ),
				'locations' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'summary'   => array( 'type' => 'string' ),
				'undo_id'   => array( 'type' => 'string' ),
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
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$id        = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$name      = isset( $input['name'] ) ? trim( (string) $input['name'] ) : '';
		$locations = isset( $input['locations'] ) ? array_values( array_map( 'strval', (array) $input['locations'] ) ) : array();

		$menu = null;
		if ( $id ) {
			$menu = MenuItem::menu( $id );
			if ( is_wp_error( $menu ) ) {
				return $menu;
			}
			if ( '' === $name && empty( $locations ) ) {
				return ContentItem::invalid( __( 'nothing to change.', 'wpswings-ai-connect' ), __( 'pass name to rename the menu, or locations to assign it.', 'wpswings-ai-connect' ) );
			}
		} elseif ( '' === $name ) {
			return ContentItem::invalid( __( 'a new menu needs a name.', 'wpswings-ai-connect' ), __( 'pass name, or id to change an existing menu.', 'wpswings-ai-connect' ) );
		}

		if ( '' !== $name ) {
			$same = get_term_by( 'name', $name, 'nav_menu' );
			if ( $same instanceof \WP_Term && (int) $same->term_id !== $id ) {
				return ContentItem::invalid(
					/* translators: %d: menu id. */
					sprintf( __( 'menu %d already has this name.', 'wpswings-ai-connect' ), (int) $same->term_id ),
					__( 'choose another name, or change that menu with its id.', 'wpswings-ai-connect' )
				);
			}
		}

		if ( ! empty( $locations ) ) {
			$registered = get_registered_nav_menus();
			if ( empty( $registered ) ) {
				return MenuItem::no_locations();
			}
			$unknown = array_diff( $locations, array_map( 'strval', array_keys( $registered ) ) );
			if ( ! empty( $unknown ) ) {
				return ContentItem::invalid(
					/* translators: 1: unknown location slugs, 2: valid location slugs. */
					sprintf( __( 'the theme has no menu location %1$s. Its locations are: %2$s.', 'wpswings-ai-connect' ), implode( ', ', $unknown ), implode( ', ', array_keys( $registered ) ) ),
					__( 'use slugs from the locations of wps-ai/menus-list.', 'wpswings-ai-connect' )
				);
			}
		}

		$before_term      = $menu instanceof \WP_Term ? Journal::capture( 'term', $id ) : null;
		$before_locations = Journal::capture_option( 'nav_menu_locations' );
		$created          = ! $menu instanceof \WP_Term;

		if ( '' !== $name && ( $created || $name !== $menu->name ) ) {
			$saved = wp_update_nav_menu_object(
				$id,
				array(
					'menu-name'   => $name,
					'description' => $menu instanceof \WP_Term ? $menu->description : '',
					'parent'      => $menu instanceof \WP_Term ? (int) $menu->parent : 0,
				)
			);
			if ( is_wp_error( $saved ) ) {
				return ContentItem::failed( $saved, $this->name() );
			}
			$id = (int) $saved;
		}

		$changes = array( Journal::change( 'term', $id, $before_term ) );
		if ( ! empty( $locations ) ) {
			$assigned = get_nav_menu_locations();
			foreach ( $locations as $location ) {
				$assigned[ $location ] = $id;
			}
			set_theme_mod( 'nav_menu_locations', $assigned );
			$changes[] = Journal::option_change( 'nav_menu_locations', $before_locations );
		}

		$summary = self::summary( $id, $created, '' !== $name && ! $created && null !== $before_term && $before_term['name'] !== $name, $locations );
		$undo    = $this->journal( $summary, $changes );
		$after   = wp_get_nav_menu_object( $id );
		$output  = array(
			'id'        => $id,
			'name'      => $after instanceof \WP_Term ? Untrusted::wrap( $after->name, 'term:' . $id . '/name' ) : '',
			'created'   => $created,
			'locations' => MenuItem::locations_of( $id ),
			'summary'   => '' === $undo && ! $created ? __( 'The menu already had this name and these locations', 'wpswings-ai-connect' ) : $summary,
		);
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * Summary, e.g. "Created menu 12 and assigned it to primary".
	 *
	 * @since 0.1.0
	 * @param int      $id        Menu id.
	 * @param bool     $created   Whether the menu was created.
	 * @param bool     $renamed   Whether it was renamed.
	 * @param string[] $locations Locations assigned.
	 */
	private static function summary( int $id, bool $created, bool $renamed, array $locations ): string {
		if ( $created ) {
			/* translators: %d: menu id. */
			$summary = sprintf( __( 'Created menu %d', 'wpswings-ai-connect' ), $id );
		} elseif ( $renamed ) {
			/* translators: %d: menu id. */
			$summary = sprintf( __( 'Renamed menu %d', 'wpswings-ai-connect' ), $id );
		} else {
			/* translators: %d: menu id. */
			$summary = sprintf( __( 'Updated menu %d', 'wpswings-ai-connect' ), $id );
		}
		if ( ! empty( $locations ) ) {
			/* translators: 1: what happened to the menu, 2: comma-separated location slugs. */
			$summary = sprintf( __( '%1$s and assigned it to %2$s', 'wpswings-ai-connect' ), $summary, implode( ', ', $locations ) );
		}
		return $summary;
	}
}
