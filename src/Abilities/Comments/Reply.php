<?php
/**
 * Ability wps-ai/comments-reply.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Comments;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Reply to an approved comment as the connected user (docs/ARCHITECTURE.md, section 19).
 *
 * @since 0.1.0
 */
final class Reply extends AbstractAbility {

	/**
	 * Longest reply, in characters.
	 *
	 * @since 0.1.0
	 */
	const MAX_LENGTH = 10000;

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/comments-reply';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'comments';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Reply to a comment', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Post a reply to an approved comment, as the connected user. Show the user the reply and get their confirmation first; it is public at once. The reply can be undone (moved to the trash) with wps-ai/undo.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'      => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'The comment to reply to.', 'wpswings-ai-connect' ),
				),
				'content' => array(
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => self::MAX_LENGTH,
					'description' => __( 'The reply text.', 'wpswings-ai-connect' ),
				),
			),
			'required'             => array( 'id', 'content' ),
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
				'id'      => array( 'type' => 'integer' ),
				'parent'  => array( 'type' => 'integer' ),
				'post_id' => array( 'type' => 'integer' ),
				'status'  => array( 'type' => 'string' ),
				'link'    => array( 'type' => 'string' ),
				'summary' => array( 'type' => 'string' ),
				'undo_id' => array( 'type' => 'string' ),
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
		return 'moderate_comments';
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
		$parent = CommentItem::find( (int) $input['id'] );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$parent_id = (int) $parent->comment_ID;
		if ( ! current_user_can( 'edit_comment', $parent_id ) ) {
			return self::forbidden(
				/* translators: %d: comment id. */
				sprintf( __( 'Permission denied: you cannot reply to comment %d.', 'wpswings-ai-connect' ), $parent_id ),
				__( 'ask an administrator, or connect as a user who can edit the post it belongs to.', 'wpswings-ai-connect' )
			);
		}
		if ( 'approved' !== CommentItem::status( $parent ) ) {
			return ContentItem::invalid(
				/* translators: %d: comment id. */
				sprintf( __( 'comment %d is not approved, so it cannot be replied to.', 'wpswings-ai-connect' ), $parent_id ),
				__( 'approve it first with wps-ai/comments-moderate, after the user confirms.', 'wpswings-ai-connect' )
			);
		}
		// As core's admin reply: no replies on content that is not public yet or is in the trash.
		$post_status = (string) get_post_status( (int) $parent->comment_post_ID );
		if ( in_array( $post_status, array( 'draft', 'pending', 'auto-draft', 'trash' ), true ) ) {
			return ContentItem::invalid(
				/* translators: 1: comment id, 2: post status. */
				sprintf( __( 'comment %1$d is on content with status %2$s, which cannot be replied to.', 'wpswings-ai-connect' ), $parent_id, $post_status ),
				__( 'publish the content first, or reply in wp-admin.', 'wpswings-ai-connect' )
			);
		}
		// Always filtered, whatever the user's capabilities: core keeps unfiltered HTML only for its own
		// admin form (with a nonce), and the AI writes replies while reading visitor-written comments.
		$content = trim( wp_kses( Html::without_raw_text( (string) $input['content'] ), 'pre_comment_content' ) );
		if ( '' === $content ) {
			return ContentItem::invalid( __( 'content is empty.', 'wpswings-ai-connect' ), __( 'give the reply text.', 'wpswings-ai-connect' ) );
		}

		$user = wp_get_current_user();
		// wp_new_comment() runs core's other filters and decides approval.
		$saved = wp_new_comment(
			wp_slash(
				array(
					'comment_post_ID'      => (int) $parent->comment_post_ID,
					'comment_parent'       => $parent_id,
					'comment_content'      => $content,
					'comment_type'         => 'comment',
					'user_id'              => (int) $user->ID,
					'comment_author'       => (string) $user->display_name,
					'comment_author_email' => (string) $user->user_email,
					'comment_author_url'   => (string) $user->user_url,
				)
			),
			true
		);
		if ( is_wp_error( $saved ) ) {
			// Core's own refusals (duplicate, flood) explain themselves; anything else is unexpected.
			if ( in_array( $saved->get_error_code(), array( 'comment_duplicate', 'comment_flood' ), true ) ) {
				return ContentItem::invalid( wp_strip_all_tags( $saved->get_error_message() ), __( 'check whether the reply was already posted with wps-ai/comments-list.', 'wpswings-ai-connect' ) );
			}
			return ContentItem::failed( $saved, $this->name() );
		}
		$reply = get_comment( (int) $saved );
		if ( ! $reply instanceof \WP_Comment ) {
			return ContentItem::failed( new \WP_Error( 'reply_missing', (string) $saved ), $this->name() );
		}

		$id      = (int) $reply->comment_ID;
		$post_id = (int) $reply->comment_post_ID;
		/* translators: 1: new comment id, 2: parent comment id, 3: post id. */
		$summary = sprintf( __( 'Replied with comment %1$d to comment %2$d on post %3$d', 'wpswings-ai-connect' ), $id, $parent_id, $post_id );
		$output  = array(
			'id'      => $id,
			'parent'  => $parent_id,
			'post_id' => $post_id,
			'status'  => CommentItem::status( $reply ),
			'link'    => (string) get_comment_link( $reply ),
			'summary' => $summary,
		);
		$undo    = $this->journal( $summary, array( Journal::change( 'comment', $id, null ) ) );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}
}
