<?php
/**
 * Ability wps-ai/terms-save.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Taxonomy;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Create a term, or edit one by id. There is no delete.
 *
 * @since 0.1.0
 */
final class SaveTerm extends AbstractAbility {

	/**
	 * Fields compared for the summary.
	 */
	const FIELDS = array( 'name', 'slug', 'parent', 'description' );

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/terms-save';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'taxonomy';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Save term', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Create a category, tag or other term, or rename and edit one by id; only the fields you give are changed. Check wps-ai/terms-list first: a duplicate name returns the existing term id instead of creating a copy. To put content in a term, use the terms field of wps-ai/content-save.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Term to edit. Leave out to create a new term.', 'wpswings-ai-connect' ),
				),
				'taxonomy'    => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy name, e.g. category or post_tag. Required when creating.', 'wpswings-ai-connect' ),
				),
				'name'        => array( 'type' => 'string' ),
				'slug'        => array( 'type' => 'string' ),
				'parent'      => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'Parent term id, for hierarchical taxonomies such as category; 0 for top level.', 'wpswings-ai-connect' ),
				),
				'description' => array( 'type' => 'string' ),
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
			'properties' => array_merge(
				TermItem::schema_properties(),
				array(
					'created' => array( 'type' => 'boolean' ),
					'changed' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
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
		return 'wps.write';
	}

	/**
	 * {@inheritdoc}
	 *
	 * The capability depends on the taxonomy; execute() checks its edit_terms cap.
	 */
	public function capability(): ?string {
		return null;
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
		$id   = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$term = null;
		if ( $id > 0 ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, TermItem::taxonomies(), true ) ) {
				return new \WP_Error(
					'wps_ai_not_found',
					/* translators: %d: term id. */
					sprintf( __( 'Not found: there is no term %d these tools handle.', 'wpswings-ai-connect' ), $id ),
					array(
						'status' => 404,
						'fix'    => __( 'check the id with wps-ai/terms-list.', 'wpswings-ai-connect' ),
					)
				);
			}
			if ( isset( $input['taxonomy'] ) && $input['taxonomy'] !== $term->taxonomy ) {
				return ContentItem::invalid(
					__( 'the taxonomy of an existing term cannot be changed.', 'wpswings-ai-connect' ),
					__( 'leave taxonomy out when editing.', 'wpswings-ai-connect' )
				);
			}
			$taxonomy = $term->taxonomy;
		} else {
			$taxonomy = isset( $input['taxonomy'] ) ? (string) $input['taxonomy'] : '';
			if ( '' === $taxonomy ) {
				return ContentItem::invalid(
					__( 'taxonomy is required when creating a term.', 'wpswings-ai-connect' ),
					__( 'give taxonomy, e.g. "category" or "post_tag", or give id to edit a term.', 'wpswings-ai-connect' )
				);
			}
		}

		$object = TermItem::taxonomy( $taxonomy );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		$cap = (string) $object->cap->edit_terms;
		if ( ! current_user_can( $cap ) ) {
			return self::forbidden(
				/* translators: 1: WordPress capability, 2: taxonomy name. */
				sprintf( __( 'Permission denied: your user does not have the %1$s capability needed to edit %2$s terms.', 'wpswings-ai-connect' ), $cap, $taxonomy ),
				__( 'ask an administrator, or connect as a user whose role has it.', 'wpswings-ai-connect' )
			);
		}

		$check = $this->check_fields( $input, $object, $term );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$args = array();
		foreach ( array( 'slug', 'description', 'parent' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$args[ $key ] = $input[ $key ];
			}
		}
		$before   = null === $term ? array() : self::snapshot( $term );
		$snapshot = null === $term ? null : Journal::capture( 'term', $term->term_id );
		if ( null === $term ) {
			// wp_insert_term() and wp_update_term() unslash their input.
			$result = wp_insert_term( wp_slash( (string) $input['name'] ), $taxonomy, wp_slash( $args ) );
		} else {
			if ( isset( $input['name'] ) ) {
				$args['name'] = (string) $input['name'];
			}
			$result = wp_update_term( $term->term_id, $taxonomy, wp_slash( $args ) );
		}
		if ( is_wp_error( $result ) ) {
			return $this->save_error( $result, $input, $taxonomy );
		}

		$saved = get_term( (int) $result['term_id'], $taxonomy );
		if ( ! $saved instanceof \WP_Term ) {
			return ContentItem::failed( new \WP_Error( 'term_missing', (string) $result['term_id'] ), $this->name() );
		}
		$changed = array();
		if ( null !== $term ) {
			foreach ( self::snapshot( $saved ) as $field => $value ) {
				if ( isset( $input[ $field ] ) && $before[ $field ] !== $value ) {
					$changed[] = $field;
				}
			}
		}

		$output            = TermItem::item( $saved );
		$output['created'] = null === $term;
		$output['changed'] = $changed;
		if ( null === $term ) {
			/* translators: 1: taxonomy name, 2: term id. */
			$output['summary'] = sprintf( __( 'Created %1$s term %2$d', 'wpswings-ai-connect' ), $taxonomy, $saved->term_id );
		} elseif ( empty( $changed ) ) {
			/* translators: 1: taxonomy name, 2: term id. */
			$output['summary'] = sprintf( __( 'No changes to %1$s term %2$d', 'wpswings-ai-connect' ), $taxonomy, $saved->term_id );
		} else {
			/* translators: 1: taxonomy name, 2: term id, 3: comma-separated field names. */
			$output['summary'] = sprintf( __( 'Updated %1$s term %2$d: %3$s', 'wpswings-ai-connect' ), $taxonomy, $saved->term_id, implode( ', ', $changed ) );
		}
		$undo = $this->journal( $output['summary'], array( Journal::change( 'term', $saved->term_id, $snapshot ) ) );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * Name and parent checks.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input  Input.
	 * @param \WP_Taxonomy         $tax   Taxonomy.
	 * @param \WP_Term|null        $term   The term when editing.
	 * @return true|\WP_Error
	 */
	private function check_fields( array $input, \WP_Taxonomy $tax, ?\WP_Term $term ) {
		$name = isset( $input['name'] ) ? trim( (string) $input['name'] ) : null;
		if ( ( null === $term && null === $name ) || '' === $name ) {
			return ContentItem::invalid(
				__( 'a term needs a name.', 'wpswings-ai-connect' ),
				__( 'give a non-empty name.', 'wpswings-ai-connect' )
			);
		}
		if ( ! isset( $input['parent'] ) ) {
			return true;
		}
		$parent = (int) $input['parent'];
		if ( ! $tax->hierarchical ) {
			return ContentItem::invalid(
				/* translators: %s: taxonomy name. */
				sprintf( __( '%s terms cannot have a parent.', 'wpswings-ai-connect' ), $tax->name ),
				__( 'leave parent out for this taxonomy.', 'wpswings-ai-connect' )
			);
		}
		if ( 0 === $parent ) {
			return true;
		}
		if ( null !== $term && ( $parent === $term->term_id || term_is_ancestor_of( $term->term_id, $parent, $tax->name ) ) ) {
			return ContentItem::invalid(
				__( 'a term cannot be its own parent or the child of its own child.', 'wpswings-ai-connect' ),
				__( 'choose another parent.', 'wpswings-ai-connect' )
			);
		}
		if ( ! get_term( $parent, $tax->name ) instanceof \WP_Term ) {
			return ContentItem::invalid(
				/* translators: 1: term id, 2: taxonomy name. */
				sprintf( __( 'there is no term %1$d in %2$s to use as parent.', 'wpswings-ai-connect' ), $parent, $tax->name ),
				__( 'check the parent id with wps-ai/terms-list.', 'wpswings-ai-connect' )
			);
		}
		return true;
	}

	/**
	 * A duplicate becomes wps_ai_conflict with the existing id; anything else is internal.
	 *
	 * @since 0.1.0
	 * @param \WP_Error            $error    What WordPress returned.
	 * @param array<string, mixed> $input    Input.
	 * @param string               $taxonomy Taxonomy name.
	 */
	private function save_error( \WP_Error $error, array $input, string $taxonomy ): \WP_Error {
		$code = (string) $error->get_error_code();
		if ( 'term_exists' === $code || 'duplicate_term_slug' === $code ) {
			$existing = (int) $error->get_error_data( $code );
			if ( 0 === $existing && isset( $input['slug'] ) ) {
				$found    = get_term_by( 'slug', sanitize_title( (string) $input['slug'] ), $taxonomy );
				$existing = $found instanceof \WP_Term ? (int) $found->term_id : 0;
			}
			return new \WP_Error(
				'wps_ai_conflict',
				$existing > 0
					/* translators: 1: taxonomy name, 2: term id. */
					? sprintf( __( 'Conflict: a %1$s term with this name or slug already exists: id %2$d.', 'wpswings-ai-connect' ), $taxonomy, $existing )
					/* translators: %s: taxonomy name. */
					: sprintf( __( 'Conflict: a %s term with this name or slug already exists.', 'wpswings-ai-connect' ), $taxonomy ),
				array(
					'status' => 409,
					'fix'    => __( 'use the existing term id, or choose another name or slug.', 'wpswings-ai-connect' ),
				)
			);
		}
		return ContentItem::failed( $error, $this->name() );
	}

	/**
	 * The fields the summary compares.
	 *
	 * @since 0.1.0
	 * @param \WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_Term $term ): array {
		return array(
			'name'        => $term->name,
			'slug'        => $term->slug,
			'parent'      => (int) $term->parent,
			'description' => $term->description,
		);
	}
}
