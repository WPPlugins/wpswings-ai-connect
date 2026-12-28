<?php
/**
 * Shared pieces of the taxonomy tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Taxonomy;

use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Taxonomies the tools handle, and the term fields they return.
 *
 * @since 0.1.0
 */
final class TermItem {

	/**
	 * Public taxonomies shown in REST.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public static function taxonomies(): array {
		return array_values(
			get_taxonomies(
				array(
					'public'       => true,
					'show_in_rest' => true,
				)
			)
		);
	}

	/**
	 * The taxonomy object if the tools handle it, else wps_ai_invalid_input listing the allowed ones.
	 *
	 * @since 0.1.0
	 * @param string $taxonomy Taxonomy name.
	 * @return \WP_Taxonomy|\WP_Error
	 */
	public static function taxonomy( string $taxonomy ) {
		$allowed = self::taxonomies();
		$object  = get_taxonomy( $taxonomy );
		if ( ! in_array( $taxonomy, $allowed, true ) || ! $object instanceof \WP_Taxonomy ) {
			return ContentItem::invalid(
				/* translators: %s: taxonomy name. */
				sprintf( __( '"%s" is not a taxonomy these tools handle.', 'wpswings-ai-connect' ), $taxonomy ),
				/* translators: %s: comma-separated taxonomy names. */
				sprintf( __( 'use one of: %s.', 'wpswings-ai-connect' ), implode( ', ', $allowed ) )
			);
		}
		return $object;
	}

	/**
	 * The fields of one term; user-written text wrapped (section 10.8).
	 *
	 * @since 0.1.0
	 * @param \WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	public static function item( \WP_Term $term ): array {
		return array(
			'id'          => (int) $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => Untrusted::wrap( $term->name, 'term:' . $term->term_id . '/name' ),
			'slug'        => $term->slug,
			'parent'      => (int) $term->parent,
			'count'       => (int) $term->count,
			'description' => Untrusted::wrap( $term->description, 'term:' . $term->term_id . '/description' ),
		);
	}

	/**
	 * JSON Schema properties of item().
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function schema_properties(): array {
		return array(
			'id'          => array( 'type' => 'integer' ),
			'taxonomy'    => array( 'type' => 'string' ),
			'name'        => array( 'type' => 'string' ),
			'slug'        => array( 'type' => 'string' ),
			'parent'      => array( 'type' => 'integer' ),
			'count'       => array( 'type' => 'integer' ),
			'description' => array( 'type' => 'string' ),
		);
	}
}
