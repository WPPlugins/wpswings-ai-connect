<?php
/**
 * Ability wps-ai/content-bulk-update.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Content;

use WPSwings\AIConnect\Abilities\CallScope;
use WPSwings\AIConnect\Jobs\BulkAbility;
use WPSwings\AIConnect\Jobs\Jobs;
use WPSwings\AIConnect\Safety\ApprovalSummary;

defined( 'ABSPATH' ) || exit;

/**
 * Apply the same changes to many content items as a background job (docs/ARCHITECTURE.md, section 18).
 * Each item runs through content-save, so its checks, summary and undo entry are those of a single save.
 *
 * @since 0.1.0
 */
final class BulkUpdate extends BulkAbility {

	/**
	 * Statuses this tool sets; publishing stays with content-publish.
	 */
	const STATUSES = array( 'draft', 'pending', 'future' );

	/**
	 * How given terms combine with an item's terms.
	 */
	const TERMS_MODES = array( 'add', 'remove', 'replace' );

	/**
	 * Change keys passed to content-save as they are.
	 */
	const SAVE_KEYS = array( 'status', 'date', 'excerpt', 'featured_media' );

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/content-bulk-update';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'content';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Bulk update content', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Apply the same changes (status, date, excerpt, terms, featured image) to up to 1,000 posts, pages or other content items. The work runs in the background and the call returns a job_id at once: follow it with wps-ai/job-status. Never publishes; each changed item gets its own undo entry.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'ids'     => array(
					'type'        => 'array',
					'minItems'    => 1,
					'maxItems'    => Jobs::MAX_ITEMS,
					'uniqueItems' => true,
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'description' => __( 'Content item ids, e.g. from wps-ai/content-search.', 'wpswings-ai-connect' ),
				),
				'changes' => array(
					'type'                 => 'object',
					'minProperties'        => 1,
					'description'          => __( 'The changes for every item; only the fields given are changed.', 'wpswings-ai-connect' ),
					'properties'           => array(
						'status'         => array(
							'type'        => 'string',
							'enum'        => self::STATUSES,
							'description' => __( 'draft, pending or future (needs date). To publish, use wps-ai/content-publish.', 'wpswings-ai-connect' ),
						),
						'date'           => array(
							'type'        => 'string',
							'format'      => 'date-time',
							'description' => __( 'ISO 8601 with offset, e.g. 2026-12-20T09:00:00+05:30. Required with status future.', 'wpswings-ai-connect' ),
						),
						'excerpt'        => array( 'type' => 'string' ),
						'terms'          => array(
							'type'                 => 'object',
							'description'          => __( 'Term ids per taxonomy, e.g. {"category": [3]}.', 'wpswings-ai-connect' ),
							'additionalProperties' => array(
								'type'  => 'array',
								'items' => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							),
						),
						'terms_mode'     => array(
							'type'        => 'string',
							'enum'        => self::TERMS_MODES,
							'description' => __( 'add (the default) keeps each item\'s other terms, remove takes the given terms off, replace sets exactly the given terms in each taxonomy given.', 'wpswings-ai-connect' ),
						),
						'featured_media' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Image attachment id; 0 removes the featured image.', 'wpswings-ai-connect' ),
						),
					),
					'additionalProperties' => false,
				),
			),
			'required'             => array( 'ids', 'changes' ),
			'additionalProperties' => false,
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
	 */
	public function capability(): string {
		return 'edit_posts';
	}

	/**
	 * Every item is a content-save, so a site that makes content-save wait for approval gates this too.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public function approval_as(): array {
		return array( 'wps-ai/content-save' );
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
	 * Scheduling items (status future) publishes them later, so it waits like content-publish (section 16, WAIC-47).
	 * So does a new date when any of the items is already scheduled.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		if ( isset( $input['changes']['status'] ) ) {
			return 'future' === $input['changes']['status'];
		}
		if ( ! isset( $input['changes']['date'] ) || ! isset( $input['ids'] ) || ! is_array( $input['ids'] ) ) {
			return false;
		}
		foreach ( $input['ids'] as $id ) {
			if ( 'future' === get_post_status( (int) $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How many items, which ones, and the date they are scheduled for or the changes (section 16).
	 * Calls that do not schedule are described too, because the site owner can require approval
	 * for every call of this tool.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$ids   = isset( $input['ids'] ) && is_array( $input['ids'] ) ? $input['ids'] : array();
		$count = count( $ids );
		if ( ! $this->requires_approval_for( $input ) ) {
			$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
			/* translators: 1: number of items, 2: their ids, 3: the changes, e.g. status: draft. */
			return sprintf( _n( 'Change %1$d item (%2$s): %3$s', 'Change %1$d items (%2$s): %3$s', $count, 'wpswings-ai-connect' ), $count, ApprovalSummary::ids( $ids ), self::describe( $changes ) );
		}
		$date = isset( $input['changes']['date'] ) ? sanitize_text_field( (string) $input['changes']['date'] ) : '';
		if ( '' === $date ) {
			/* translators: 1: number of items, 2: their ids. */
			return sprintf( _n( 'Schedule %1$d item (%2$s) to publish on its own date', 'Schedule %1$d items (%2$s) to publish on their own dates', $count, 'wpswings-ai-connect' ), $count, ApprovalSummary::ids( $ids ) );
		}
		/* translators: 1: number of items, 2: their ids, 3: date and time. */
		return sprintf( _n( 'Schedule %1$d item (%2$s) to publish on %3$s', 'Schedule %1$d items (%2$s) to publish on %3$s', $count, 'wpswings-ai-connect' ), $count, ApprovalSummary::ids( $ids ), $date );
	}

	/**
	 * The changes in words, e.g. "status: draft; add category terms 3, 4".
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $changes The call's changes.
	 */
	private static function describe( array $changes ): string {
		$parts = array();
		if ( isset( $changes['status'] ) ) {
			/* translators: %s: status, e.g. draft. */
			$parts[] = sprintf( __( 'status: %s', 'wpswings-ai-connect' ), sanitize_key( (string) $changes['status'] ) );
		}
		if ( isset( $changes['date'] ) ) {
			/* translators: %s: date and time. */
			$parts[] = sprintf( __( 'date: %s', 'wpswings-ai-connect' ), sanitize_text_field( (string) $changes['date'] ) );
		}
		if ( isset( $changes['excerpt'] ) ) {
			/* translators: %s: quoted excerpt. */
			$parts[] = sprintf( __( 'excerpt: %s', 'wpswings-ai-connect' ), ApprovalSummary::quote( (string) $changes['excerpt'] ) );
		}
		if ( isset( $changes['terms'] ) && is_array( $changes['terms'] ) ) {
			$mode = isset( $changes['terms_mode'] ) ? (string) $changes['terms_mode'] : 'add';
			foreach ( $changes['terms'] as $taxonomy => $term_ids ) {
				$taxonomy = sanitize_key( (string) $taxonomy );
				$list     = ApprovalSummary::ids( (array) $term_ids );
				$list     = '' === $list ? __( 'none', 'wpswings-ai-connect' ) : $list;
				if ( 'remove' === $mode ) {
					/* translators: 1: taxonomy, e.g. category, 2: term ids. */
					$parts[] = sprintf( __( 'remove %1$s terms %2$s', 'wpswings-ai-connect' ), $taxonomy, $list );
				} elseif ( 'replace' === $mode ) {
					/* translators: 1: taxonomy, e.g. category, 2: term ids. */
					$parts[] = sprintf( __( 'set %1$s terms to %2$s', 'wpswings-ai-connect' ), $taxonomy, $list );
				} else {
					/* translators: 1: taxonomy, e.g. category, 2: term ids. */
					$parts[] = sprintf( __( 'add %1$s terms %2$s', 'wpswings-ai-connect' ), $taxonomy, $list );
				}
			}
		}
		if ( isset( $changes['featured_media'] ) ) {
			$media = (int) $changes['featured_media'];
			/* translators: %d: image attachment id. */
			$parts[] = 0 === $media ? __( 'remove the featured image', 'wpswings-ai-connect' ) : sprintf( __( 'featured image: %d', 'wpswings-ai-connect' ), $media );
		}
		return ApprovalSummary::join( $parts );
	}

	/**
	 * Check the changes, then start the job.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function execute( array $input ) {
		$ids     = array_values( array_unique( array_map( 'intval', isset( $input['ids'] ) ? (array) $input['ids'] : array() ) ) );
		$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();

		$check = $this->check_changes( $changes );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$fields  = array_keys( array_diff_key( $changes, array( 'terms_mode' => true ) ) );
		$summary = sprintf(
			/* translators: 1: number of items, 2: comma-separated field names. */
			_n( 'Update %1$d content item: %2$s', 'Update %1$d content items: %2$s', count( $ids ), 'wpswings-ai-connect' ),
			count( $ids ),
			implode( ', ', $fields )
		);
		return $this->start( $ids, array( 'changes' => $changes ), $summary );
	}

	/**
	 * Save one item through content-save, with the item's resulting terms for add and remove.
	 *
	 * @param int                  $id    Post id.
	 * @param array<string, mixed> $input The job's input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run_item( int $id, array $input ) {
		$changes = isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		$save    = array( 'id' => $id );
		foreach ( self::SAVE_KEYS as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$save[ $key ] = $changes[ $key ];
			}
		}
		if ( ! empty( $changes['terms'] ) && is_array( $changes['terms'] ) ) {
			$mode          = isset( $changes['terms_mode'] ) ? (string) $changes['terms_mode'] : 'add';
			$save['terms'] = self::item_terms( $id, $changes['terms'], $mode );
		}
		// The job has already passed content-save's approval: this tool waits whenever content-save
		// does (approval_as, section 16), and its job starts only after that. Asking again would refuse
		// every item. content-save's own checks still run for each item (section 18).
		$outer = CallScope::cleared();
		CallScope::cleared_to_run( 'wps-ai/content-save' );
		try {
			return ( new Save() )->run( $save );
		} finally {
			CallScope::cleared_to_run( $outer );
		}
	}

	/**
	 * Checks that do not depend on an item: something to change, a date with future, known terms the
	 * user may assign, and a usable image. content-save checks each item again.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $changes Changes.
	 * @return true|\WP_Error
	 */
	private function check_changes( array $changes ) {
		if ( empty( array_diff_key( $changes, array( 'terms_mode' => true ) ) ) ) {
			return ContentItem::invalid(
				__( 'changes has nothing to change.', 'wpswings-ai-connect' ),
				__( 'give at least one of status, date, excerpt, terms or featured_media.', 'wpswings-ai-connect' )
			);
		}
		if ( isset( $changes['status'] ) && 'future' === $changes['status'] && empty( $changes['date'] ) ) {
			return ContentItem::invalid(
				__( 'date is required for scheduled content.', 'wpswings-ai-connect' ),
				__( 'give the publish date, e.g. 2026-12-20T09:00:00+05:30.', 'wpswings-ai-connect' )
			);
		}
		if ( isset( $changes['date'] ) ) {
			try {
				new \DateTimeImmutable( (string) $changes['date'], wp_timezone() );
			} catch ( \Exception $e ) {
				return ContentItem::invalid(
					__( 'date is not a valid ISO 8601 date.', 'wpswings-ai-connect' ),
					__( 'use a date like 2026-12-20T09:00:00+05:30.', 'wpswings-ai-connect' )
				);
			}
		}

		$terms = isset( $changes['terms'] ) && is_array( $changes['terms'] ) ? $changes['terms'] : array();
		foreach ( $terms as $taxonomy => $term_ids ) {
			$taxonomy = (string) $taxonomy;
			$object   = get_taxonomy( $taxonomy );
			if ( ! $object instanceof \WP_Taxonomy || ! $object->public ) {
				return ContentItem::invalid(
					/* translators: %s: taxonomy. */
					sprintf( __( '"%s" is not a public taxonomy.', 'wpswings-ai-connect' ), $taxonomy ),
					__( 'use a taxonomy shown in the item\'s terms by wps-ai/content-get.', 'wpswings-ai-connect' )
				);
			}
			if ( ! current_user_can( (string) $object->cap->assign_terms ) ) {
				return self::forbidden(
					/* translators: %s: taxonomy. */
					sprintf( __( 'Permission denied: you cannot assign %s terms.', 'wpswings-ai-connect' ), $taxonomy ),
					__( 'leave terms out, or connect as a user whose role can assign them.', 'wpswings-ai-connect' )
				);
			}
			foreach ( (array) $term_ids as $term_id ) {
				if ( ! get_term( (int) $term_id, $taxonomy ) instanceof \WP_Term ) {
					return ContentItem::invalid(
						/* translators: 1: term id, 2: taxonomy. */
						sprintf( __( 'there is no term %1$d in %2$s.', 'wpswings-ai-connect' ), (int) $term_id, $taxonomy ),
						__( 'check the term ids with wps-ai/terms-list.', 'wpswings-ai-connect' )
					);
				}
			}
		}

		if ( ! empty( $changes['featured_media'] ) ) {
			$media      = (int) $changes['featured_media'];
			$attachment = get_post( $media );
			if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type || 0 !== strpos( $attachment->post_mime_type, 'image/' ) || ! current_user_can( 'read_post', $media ) ) {
				return ContentItem::invalid(
					/* translators: %d: attachment id. */
					sprintf( __( 'there is no image %d you can use.', 'wpswings-ai-connect' ), $media ),
					__( 'check the attachment id, or import the image first.', 'wpswings-ai-connect' )
				);
			}
		}
		return true;
	}

	/**
	 * The term ids content-save should set for one item: given terms added to or removed from the
	 * item's current terms, or the given terms as they are for replace.
	 *
	 * @since 0.1.0
	 * @param int                 $id    Post id.
	 * @param array<mixed, mixed> $terms Term ids per taxonomy from the changes.
	 * @param string              $mode  add, remove or replace.
	 * @return array<string, int[]>
	 */
	private static function item_terms( int $id, array $terms, string $mode ): array {
		$result = array();
		foreach ( $terms as $taxonomy => $term_ids ) {
			$taxonomy = (string) $taxonomy;
			$given    = array_map( 'intval', (array) $term_ids );
			if ( 'replace' === $mode ) {
				$result[ $taxonomy ] = $given;
				continue;
			}
			$current = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
			$current = is_array( $current ) ? array_map( 'intval', $current ) : array();
			$ids     = 'remove' === $mode ? array_diff( $current, $given ) : array_merge( $current, $given );

			$result[ $taxonomy ] = array_values( array_unique( $ids ) );
		}
		return $result;
	}
}
