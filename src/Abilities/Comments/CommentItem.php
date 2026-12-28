<?php
/**
 * Helpers shared by the comment abilities.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Comments;

use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Finding a comment the user may see, and its status by the names comments-list uses.
 *
 * @since 0.1.0
 */
final class CommentItem {

	/**
	 * Characters of comment text returned by the write tools.
	 *
	 * @since 0.1.0
	 */
	const EXCERPT = 500;

	/**
	 * A comment of a listed type on content the user can read, or wps_ai_not_found. Comments without
	 * a moderation status (post-trashed: on a post in the trash) are not found either.
	 *
	 * @since 0.1.0
	 * @param int $id Comment id.
	 * @return \WP_Comment|\WP_Error
	 */
	public static function find( int $id ) {
		$comment = $id > 0 ? get_comment( $id ) : null;
		$post    = $comment instanceof \WP_Comment ? get_post( (int) $comment->comment_post_ID ) : null;
		$type    = $comment instanceof \WP_Comment && '' !== $comment->comment_type ? $comment->comment_type : 'comment';
		if ( ! $comment instanceof \WP_Comment || ! $post instanceof \WP_Post || ! in_array( $type, ListComments::TYPES, true )
			|| ! in_array( $post->post_type, ContentItem::types(), true ) || '' === self::status( $comment ) || ! self::readable( $comment ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: comment id. */
				sprintf( __( 'Not found: there is no comment %d you can see.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'check the id with wps-ai/comments-list.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $comment;
	}

	/**
	 * Whether the user may see the comment's post, including past a password.
	 *
	 * @since 0.1.0
	 * @param \WP_Comment $comment Comment.
	 */
	public static function readable( \WP_Comment $comment ): bool {
		$post = get_post( (int) $comment->comment_post_ID );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'read_post', $post->ID ) ) {
			return false;
		}
		return '' === $post->post_password || current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Status as comments-list names it: approved, hold, spam or trash.
	 *
	 * @since 0.1.0
	 * @param \WP_Comment|int $comment Comment or id.
	 */
	public static function status( $comment ): string {
		$status = (string) wp_get_comment_status( $comment );
		return 'unapproved' === $status ? 'hold' : $status;
	}

	/**
	 * Author name and an excerpt of the text, wrapped as untrusted (section 10.8).
	 *
	 * @since 0.1.0
	 * @param \WP_Comment $comment Comment.
	 * @return array{author_name: string, content: string}
	 */
	public static function excerpt( \WP_Comment $comment ): array {
		$id   = (int) $comment->comment_ID;
		$text = (string) $comment->comment_content;
		if ( mb_strlen( $text ) > self::EXCERPT ) {
			$text = mb_substr( $text, 0, self::EXCERPT ) . '…';
		}
		return array(
			'author_name' => Untrusted::wrap( (string) $comment->comment_author, 'comment:' . $id . '/author_name' ),
			'content'     => Untrusted::wrap( $text, 'comment:' . $id . '/content' ),
		);
	}
}
