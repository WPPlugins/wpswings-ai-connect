<?php
/**
 * Ability wps-ai/content-save.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Content;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Fingerprint;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Create, edit or schedule a post, page or other public item. Never publishes.
 *
 * @since 0.1.0
 */
final class Save extends AbstractAbility {

	/**
	 * Statuses this tool sets (section 10.5). Publishing is content-publish's job.
	 */
	const STATUSES = array( 'draft', 'pending', 'future' );

	/**
	 * Fields compared for the summary; each is also the input key that sets it.
	 */
	const FIELDS = array( 'title', 'content', 'excerpt', 'status', 'date', 'slug', 'terms', 'featured_media' );

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/content-save';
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
		return __( 'Save content', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Create a post, page or other content item, or edit one by id; only the fields you give are changed. New items are drafts; schedule with status "future" and a date, and publish only with wps-ai/content-publish. Content can be block markup or plain text, where a blank line starts a new paragraph.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'             => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Item to edit. Leave out to create a new item.', 'wpswings-ai-connect' ),
				),
				'type'           => array(
					'type'        => 'string',
					'description' => __( 'Post type, e.g. post or page. Required when creating.', 'wpswings-ai-connect' ),
				),
				'title'          => array( 'type' => 'string' ),
				'content'        => array(
					'type'        => 'string',
					'description' => __( 'Block markup, or plain text where a blank line starts a new paragraph.', 'wpswings-ai-connect' ),
				),
				'excerpt'        => array( 'type' => 'string' ),
				'status'         => array(
					'type'        => 'string',
					'description' => __( 'draft (the default for new items), pending or future. To publish, use wps-ai/content-publish.', 'wpswings-ai-connect' ),
				),
				'date'           => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'ISO 8601 with offset, e.g. 2026-12-20T09:00:00+05:30; without an offset the site time zone is used. Required with status future.', 'wpswings-ai-connect' ),
				),
				'slug'           => array( 'type' => 'string' ),
				'terms'          => array(
					'type'                 => 'object',
					'description'          => __( 'Term ids per taxonomy, e.g. {"category": [3]}. Replaces the item\'s terms in each taxonomy given.', 'wpswings-ai-connect' ),
					'additionalProperties' => array(
						'type'  => 'array',
						'items' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
				'featured_media' => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'Image attachment id; 0 removes the featured image.', 'wpswings-ai-connect' ),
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
				'type'      => array( 'type' => 'string' ),
				'status'    => array( 'type' => 'string' ),
				'link'      => array( 'type' => 'string' ),
				'edit_link' => array( 'type' => 'string' ),
				'date'      => array( 'type' => 'string' ),
				'created'   => array( 'type' => 'boolean' ),
				'changed'   => array(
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
		return 'wps.write';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capability(): string {
		return 'edit_posts';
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
	 * An edit acts on the item as it was when the call was stored: the item's fingerprint
	 * (section 16). A new item has none.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_fingerprint( array $input ): string {
		$id = isset( $input['id'] ) ? (int) $input['id'] : 0;
		return $id > 0 ? Fingerprint::post( $id ) : '';
	}

	/**
	 * {@inheritdoc}
	 */
	public function approval_by_input(): bool {
		return true;
	}

	/**
	 * Scheduling (status future) publishes later, so it waits like content-publish (section 16, WAIC-47).
	 * So does a new date for an item that is already scheduled: a date two minutes away publishes it
	 * almost at once.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool {
		if ( isset( $input['status'] ) ) {
			return 'future' === $input['status'];
		}
		return isset( $input['date'], $input['id'] ) && 'future' === get_post_status( (int) $input['id'] );
	}

	/**
	 * The item and the date it is scheduled for, or what is saved (section 16). Calls that do not
	 * schedule are described too, because the site owner can require approval for every call of
	 * this tool.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id   = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $this->requires_approval_for( $input ) ) {
			return self::save_summary( $input, $id );
		}
		$date = isset( $input['date'] ) ? sanitize_text_field( (string) $input['date'] ) : '';
		if ( '' === $date && $post instanceof \WP_Post ) {
			$date = $post->post_date;
		}
		if ( $post instanceof \WP_Post ) {
			/* translators: 1: the content item, 2: date and time. */
			return sprintf( __( 'Schedule %1$s to publish on %2$s', 'wpswings-ai-connect' ), ApprovalSummary::post( $id ), $date );
		}
		$type  = get_post_type_object( isset( $input['type'] ) ? (string) $input['type'] : 'post' );
		$label = null !== $type ? (string) $type->labels->singular_name : __( 'item', 'wpswings-ai-connect' );
		/* translators: 1: content type, e.g. Post, 2: quoted title, 3: date and time. */
		return sprintf( __( 'Schedule a new %1$s %2$s to publish on %3$s', 'wpswings-ai-connect' ), $label, ApprovalSummary::quote( isset( $input['title'] ) ? (string) $input['title'] : '' ), $date );
	}

	/**
	 * A save that does not schedule: the item and the fields given, or the new item and its status.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 * @param int                  $id    Item id; 0 for a new item.
	 */
	private static function save_summary( array $input, int $id ): string {
		$status = isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : '';
		if ( $id > 0 ) {
			$fields = array();
			foreach ( self::FIELDS as $field ) {
				if ( isset( $input[ $field ] ) ) {
					/* translators: %s: status, e.g. pending. */
					$fields[] = 'status' === $field ? sprintf( __( 'status: %s', 'wpswings-ai-connect' ), $status ) : $field;
				}
			}
			if ( array() === $fields ) {
				/* translators: %s: the content item. */
				return sprintf( __( 'Save changes to %s', 'wpswings-ai-connect' ), ApprovalSummary::post( $id ) );
			}
			/* translators: 1: the content item, 2: the fields given, e.g. title, content. */
			return sprintf( __( 'Save changes to %1$s: %2$s', 'wpswings-ai-connect' ), ApprovalSummary::post( $id ), implode( ', ', $fields ) );
		}
		$type  = get_post_type_object( isset( $input['type'] ) ? (string) $input['type'] : 'post' );
		$label = null !== $type ? (string) $type->labels->singular_name : __( 'item', 'wpswings-ai-connect' );
		$title = isset( $input['title'] ) && '' !== trim( (string) $input['title'] ) ? ApprovalSummary::quote( (string) $input['title'] ) : __( '(no title)', 'wpswings-ai-connect' );
		if ( 'pending' === $status ) {
			/* translators: 1: content type, e.g. Post, 2: quoted title. */
			return sprintf( __( 'Save a new %1$s %2$s and submit it for review', 'wpswings-ai-connect' ), $label, $title );
		}
		/* translators: 1: content type, e.g. Post, 2: quoted title. */
		return sprintf( __( 'Save a new %1$s %2$s as a draft', 'wpswings-ai-connect' ), $label, $title );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$id   = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$post = null;

		if ( $id > 0 ) {
			$post = ContentItem::find( $id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$type  = $post->post_type;
			$check = $this->check_update( $post, $input );
		} else {
			$type  = isset( $input['type'] ) ? (string) $input['type'] : '';
			$check = $this->check_create( $type, $input );
		}
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$type_object = get_post_type_object( $type );
		if ( null === $type_object ) {
			return ContentItem::failed( new \WP_Error( 'unknown_post_type', $type ), $this->name() );
		}

		$status = isset( $input['status'] ) ? (string) $input['status'] : '';
		$date   = $this->check_status( $status, $input, $post, $type_object );
		if ( is_wp_error( $date ) ) {
			return $date;
		}
		$terms = $this->check_terms( $type, $input );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$media = $this->check_media( $input );
		if ( is_wp_error( $media ) ) {
			return $media;
		}

		// Everything is checked before anything is written, so a refused call changes nothing.
		$before   = null === $post ? array() : self::snapshot( $post );
		$snapshot = null === $post ? null : Journal::capture( 'post', $post->ID );
		$saved    = $this->write( $input, $post, $type, '' === $status && null === $post ? 'draft' : $status, $date );
		if ( is_wp_error( $saved ) ) {
			return ContentItem::failed( $saved, $this->name() );
		}
		foreach ( $terms as $taxonomy => $term_ids ) {
			$set = wp_set_object_terms( $saved, $term_ids, $taxonomy );
			if ( is_wp_error( $set ) ) {
				return ContentItem::failed( $set, $this->name() );
			}
		}
		if ( null !== $media ) {
			if ( $media > 0 ) {
				set_post_thumbnail( $saved, $media );
			} else {
				delete_post_thumbnail( $saved );
			}
		}

		$after = get_post( $saved );
		if ( ! $after instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'saved_post_missing', (string) $saved ), $this->name() );
		}
		$changed = null === $post ? array() : self::changed( $before, self::snapshot( $after ), $input );

		$output = array(
			'id'      => (int) $after->ID,
			'type'    => $after->post_type,
			'status'  => $after->post_status,
			'link'    => (string) get_permalink( $after ),
			'date'    => ContentItem::date( $after ),
			'created' => null === $post,
			'changed' => $changed,
			'summary' => null === $post ? self::created_summary( $after ) : self::updated_summary( $after, $changed ),
		);
		if ( current_user_can( 'edit_post', $after->ID ) ) {
			$output['edit_link'] = (string) get_edit_post_link( $after->ID, 'raw' );
		}
		$undo = $this->journal( $output['summary'], array( Journal::change( 'post', (int) $after->ID, $snapshot ) ) );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * Plain text to paragraph blocks. Block markup and HTML are returned as given; WordPress
	 * applies kses on save for users without unfiltered_html.
	 *
	 * @since 0.1.0
	 * @param string $content Content from the input.
	 */
	public static function to_blocks( string $content ): string {
		if ( false !== strpos( $content, '<!-- wp:' ) || 1 === preg_match( '~<(?:[a-z][a-z0-9-]*|/[a-z]|!--)~i', $content ) ) {
			return $content;
		}
		$text   = str_replace( array( "\r\n", "\r" ), "\n", $content );
		$blocks = array();
		foreach ( (array) preg_split( '~\n[ \t]*\n~', $text ) as $paragraph ) {
			$paragraph = trim( (string) $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}
			$blocks[] = "<!-- wp:paragraph -->\n<p>" . str_replace( "\n", '<br>', esc_html( $paragraph ) ) . "</p>\n<!-- /wp:paragraph -->";
		}
		return implode( "\n\n", $blocks );
	}

	/**
	 * Checks for creating: a known type the user may create, and something to save.
	 *
	 * @since 0.1.0
	 * @param string               $type  Post type from the input.
	 * @param array<string, mixed> $input Input.
	 * @return true|\WP_Error
	 */
	private function check_create( string $type, array $input ) {
		if ( '' === $type ) {
			return ContentItem::invalid(
				__( 'type is required when creating content.', 'wpswings-ai-connect' ),
				__( 'give type, e.g. "post" or "page", or give id to edit an existing item.', 'wpswings-ai-connect' )
			);
		}
		$types = ContentItem::types();
		if ( ! in_array( $type, $types, true ) ) {
			return ContentItem::invalid(
				/* translators: %s: post type. */
				sprintf( __( '"%s" is not a content type this tool can create.', 'wpswings-ai-connect' ), $type ),
				/* translators: %s: comma-separated post types. */
				sprintf( __( 'use one of: %s.', 'wpswings-ai-connect' ), implode( ', ', $types ) )
			);
		}
		$type_object = get_post_type_object( $type );
		if ( null === $type_object || ! current_user_can( (string) $type_object->cap->create_posts ) ) {
			return self::forbidden(
				/* translators: %s: post type. */
				sprintf( __( 'Permission denied: you cannot create %s items.', 'wpswings-ai-connect' ), $type ),
				__( 'ask an administrator, or connect as a user whose role can create them.', 'wpswings-ai-connect' )
			);
		}
		if ( empty( $input['title'] ) && empty( $input['content'] ) && empty( $input['excerpt'] ) ) {
			return ContentItem::invalid(
				__( 'a new item needs a title, content or excerpt.', 'wpswings-ai-connect' ),
				__( 'give at least a title.', 'wpswings-ai-connect' )
			);
		}
		return true;
	}

	/**
	 * Checks for editing: the user may edit the item, it is not in the trash, the type stays.
	 *
	 * @since 0.1.0
	 * @param \WP_Post             $post  The item.
	 * @param array<string, mixed> $input Input.
	 * @return true|\WP_Error
	 */
	private function check_update( \WP_Post $post, array $input ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden(
				/* translators: 1: post type, 2: post id. */
				sprintf( __( 'Permission denied: you cannot edit %1$s %2$d.', 'wpswings-ai-connect' ), $post->post_type, $post->ID ),
				__( 'ask an administrator, or connect as a user who can edit it.', 'wpswings-ai-connect' )
			);
		}
		if ( 'trash' === $post->post_status ) {
			return ContentItem::invalid(
				/* translators: %d: post id. */
				sprintf( __( 'content item %d is in the trash.', 'wpswings-ai-connect' ), $post->ID ),
				__( 'restore it in wp-admin first, or create a new item.', 'wpswings-ai-connect' )
			);
		}
		if ( isset( $input['type'] ) && $input['type'] !== $post->post_type ) {
			return ContentItem::invalid(
				__( 'the type of an existing item cannot be changed.', 'wpswings-ai-connect' ),
				__( 'leave type out when editing, or create a new item of the other type.', 'wpswings-ai-connect' )
			);
		}
		return true;
	}

	/**
	 * Status and date checks. Returns the timestamp of the given date, or null.
	 *
	 * @since 0.1.0
	 * @param string               $status      Status from the input, '' for none.
	 * @param array<string, mixed> $input       Input.
	 * @param \WP_Post|null        $post        The item when editing.
	 * @param \WP_Post_Type        $type_object Post type.
	 * @return int|null|\WP_Error
	 */
	private function check_status( string $status, array $input, ?\WP_Post $post, \WP_Post_Type $type_object ) {
		if ( 'publish' === $status ) {
			return ContentItem::invalid(
				__( 'this tool does not publish content.', 'wpswings-ai-connect' ),
				__( 'save the item as a draft, then publish it with wps-ai/content-publish after the user confirms.', 'wpswings-ai-connect' )
			);
		}
		if ( '' !== $status && ! in_array( $status, self::STATUSES, true ) ) {
			return ContentItem::invalid(
				/* translators: %s: status from the input. */
				sprintf( __( 'status "%s" is not allowed.', 'wpswings-ai-connect' ), $status ),
				__( 'use draft, pending or future.', 'wpswings-ai-connect' )
			);
		}

		// Scheduling a private item would make it public on that date: refused, as content-publish does.
		if ( 'future' === $status && null !== $post && 'private' === $post->post_status ) {
			return ContentItem::invalid(
				/* translators: %d: post id. */
				sprintf( __( 'content item %d is private; publishing would make it public.', 'wpswings-ai-connect' ), $post->ID ),
				__( 'change its visibility to Public in wp-admin if you really want everyone to see it.', 'wpswings-ai-connect' )
			);
		}

		$timestamp = null;
		if ( isset( $input['date'] ) ) {
			try {
				// Without an offset the date is in the site time zone (section 10.5).
				$timestamp = ( new \DateTimeImmutable( (string) $input['date'], wp_timezone() ) )->getTimestamp();
			} catch ( \Exception $e ) {
				return ContentItem::invalid(
					__( 'date is not a valid ISO 8601 date.', 'wpswings-ai-connect' ),
					__( 'use a date like 2026-12-20T09:00:00+05:30.', 'wpswings-ai-connect' )
				);
			}
		}

		if ( 'future' === $status && null === $timestamp ) {
			return ContentItem::invalid(
				__( 'date is required for scheduled content.', 'wpswings-ai-connect' ),
				__( 'give the publish date, e.g. 2026-12-20T09:00:00+05:30.', 'wpswings-ai-connect' )
			);
		}
		// A scheduled item moved to a past date would be published by WordPress: refuse that too.
		$scheduled = 'future' === $status || ( '' === $status && null !== $post && 'future' === $post->post_status );
		if ( $scheduled && null !== $timestamp && $timestamp <= time() ) {
			return ContentItem::invalid(
				__( 'date must be in the future for scheduled content.', 'wpswings-ai-connect' ),
				__( 'give a future date. To publish it now instead, save it with status draft and today\'s date (a draft keeps its date, and wps-ai/content-publish schedules any item dated in the future), then publish it with wps-ai/content-publish.', 'wpswings-ai-connect' )
			);
		}
		if ( 'future' === $status && ! current_user_can( (string) $type_object->cap->publish_posts ) ) {
			return self::forbidden(
				/* translators: %s: post type. */
				sprintf( __( 'Permission denied: you cannot schedule %s items.', 'wpswings-ai-connect' ), $type_object->name ),
				__( 'save as pending for review instead, or connect as a user who can publish.', 'wpswings-ai-connect' )
			);
		}
		return $timestamp;
	}

	/**
	 * Term checks: a public taxonomy of the type, the user may assign its terms, the ids exist.
	 *
	 * @since 0.1.0
	 * @param string               $type  Post type.
	 * @param array<string, mixed> $input Input.
	 * @return array<string, int[]>|\WP_Error Term ids per taxonomy.
	 */
	private function check_terms( string $type, array $input ) {
		$terms = array();
		if ( empty( $input['terms'] ) || ! is_array( $input['terms'] ) ) {
			return $terms;
		}
		foreach ( $input['terms'] as $taxonomy => $ids ) {
			$taxonomy = (string) $taxonomy;
			$object   = get_taxonomy( $taxonomy );
			if ( ! $object instanceof \WP_Taxonomy || ! $object->public || ! is_object_in_taxonomy( $type, $taxonomy ) ) {
				return ContentItem::invalid(
					/* translators: 1: taxonomy, 2: post type. */
					sprintf( __( '"%1$s" is not a taxonomy of %2$s items.', 'wpswings-ai-connect' ), $taxonomy, $type ),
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
			$terms[ $taxonomy ] = array();
			foreach ( (array) $ids as $term_id ) {
				$term = get_term( (int) $term_id, $taxonomy );
				if ( ! $term instanceof \WP_Term ) {
					return ContentItem::invalid(
						/* translators: 1: term id, 2: taxonomy. */
						sprintf( __( 'there is no term %1$d in %2$s.', 'wpswings-ai-connect' ), (int) $term_id, $taxonomy ),
						__( 'check the term ids with wps-ai/content-get on an item that has them.', 'wpswings-ai-connect' )
					);
				}
				$terms[ $taxonomy ][] = (int) $term->term_id;
			}
			$terms[ $taxonomy ] = array_values( array_unique( $terms[ $taxonomy ] ) );
		}
		return $terms;
	}

	/**
	 * Featured image check: an image attachment the user can read; 0 removes.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input Input.
	 * @return int|null|\WP_Error Attachment id, 0 to remove, null to leave as is.
	 */
	private function check_media( array $input ) {
		if ( ! isset( $input['featured_media'] ) ) {
			return null;
		}
		$media = (int) $input['featured_media'];
		if ( 0 === $media ) {
			return 0;
		}
		$attachment = get_post( $media );
		if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type || 0 !== strpos( $attachment->post_mime_type, 'image/' ) || ! current_user_can( 'read_post', $media ) ) {
			return ContentItem::invalid(
				/* translators: %d: attachment id. */
				sprintf( __( 'there is no image %d you can use.', 'wpswings-ai-connect' ), $media ),
				__( 'check the attachment id, or import the image first.', 'wpswings-ai-connect' )
			);
		}
		return $media;
	}

	/**
	 * Insert or update through WordPress as the current user.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input     Input.
	 * @param \WP_Post|null        $post      The item when editing.
	 * @param string               $type      Post type.
	 * @param string               $status    Status to set, '' to keep.
	 * @param int|null             $timestamp Date to set, or null to keep.
	 * @return int|\WP_Error Post id.
	 */
	private function write( array $input, ?\WP_Post $post, string $type, string $status, ?int $timestamp ) {
		$postarr = null === $post ? array( 'post_type' => $type ) : array( 'ID' => $post->ID );
		if ( '' !== $status ) {
			$postarr['post_status'] = $status;
		}
		$map = array(
			'title'   => 'post_title',
			'excerpt' => 'post_excerpt',
			'slug'    => 'post_name',
		);
		foreach ( $map as $key => $field ) {
			if ( isset( $input[ $key ] ) ) {
				// Title and excerpt can carry markup too; the slug is sanitised by core.
				$postarr[ $field ] = 'slug' === $key ? (string) $input[ $key ] : Html::filter( (string) $input[ $key ] );
			}
		}
		if ( isset( $input['content'] ) ) {
			$postarr['post_content'] = Html::filter( self::to_blocks( (string) $input['content'] ) );
		}
		if ( null !== $timestamp ) {
			$postarr['post_date']     = (string) wp_date( 'Y-m-d H:i:s', $timestamp );
			$postarr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $timestamp );
			$postarr['edit_date']     = true;
		}

		// wp_insert_post() unslashes its input, so slash it or backslashes in block attributes are lost.
		$saved = null === $post ? wp_insert_post( wp_slash( $postarr ), true ) : wp_update_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return 0 === (int) $saved ? new \WP_Error( 'save_failed', 'WordPress returned no post id.' ) : (int) $saved;
	}

	/**
	 * The fields the summary compares.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post The item.
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_Post $post ): array {
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $ids ) ) {
				$ids = array_map( 'intval', $ids );
				sort( $ids );
				$terms[ $taxonomy ] = $ids;
			}
		}
		return array(
			'title'          => $post->post_title,
			'content'        => $post->post_content,
			'excerpt'        => $post->post_excerpt,
			'status'         => $post->post_status,
			'date'           => $post->post_date,
			'slug'           => $post->post_name,
			'terms'          => $terms,
			'featured_media' => (int) get_post_thumbnail_id( $post ),
		);
	}

	/**
	 * Names of the fields that changed: only fields in the input, plus status when WordPress
	 * changed it (a published item given a future date becomes scheduled). Never values.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $before Snapshot before.
	 * @param array<string, mixed> $after  Snapshot after.
	 * @param array<string, mixed> $input  Input.
	 * @return string[]
	 */
	private static function changed( array $before, array $after, array $input ): array {
		$changed = array();
		foreach ( self::FIELDS as $field ) {
			if ( ( isset( $input[ $field ] ) || 'status' === $field ) && $before[ $field ] !== $after[ $field ] ) {
				$changed[] = $field;
			}
		}
		return $changed;
	}

	/**
	 * Summary for a new item, e.g. "Created draft post 45".
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post The new item.
	 */
	private static function created_summary( \WP_Post $post ): string {
		$templates = array(
			/* translators: 1: post type, 2: post id. */
			'draft'   => __( 'Created draft %1$s %2$d', 'wpswings-ai-connect' ),
			/* translators: 1: post type, 2: post id. */
			'pending' => __( 'Created pending %1$s %2$d', 'wpswings-ai-connect' ),
			/* translators: 1: post type, 2: post id. */
			'future'  => __( 'Created scheduled %1$s %2$d', 'wpswings-ai-connect' ),
		);
		if ( isset( $templates[ $post->post_status ] ) ) {
			return sprintf( $templates[ $post->post_status ], $post->post_type, $post->ID );
		}
		/* translators: 1: post status, 2: post type, 3: post id. */
		return sprintf( __( 'Created %1$s %2$s %3$d', 'wpswings-ai-connect' ), $post->post_status, $post->post_type, $post->ID );
	}

	/**
	 * Summary for an edit, e.g. "Updated page 12: title, content".
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post    The item.
	 * @param string[] $changed Changed field names.
	 */
	private static function updated_summary( \WP_Post $post, array $changed ): string {
		if ( empty( $changed ) ) {
			/* translators: 1: post type, 2: post id. */
			return sprintf( __( 'No changes to %1$s %2$d', 'wpswings-ai-connect' ), $post->post_type, $post->ID );
		}
		/* translators: 1: post type, 2: post id, 3: comma-separated field names. */
		return sprintf( __( 'Updated %1$s %2$d: %3$s', 'wpswings-ai-connect' ), $post->post_type, $post->ID, implode( ', ', $changed ) );
	}
}
