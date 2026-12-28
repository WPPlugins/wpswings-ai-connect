<?php
/**
 * Shared pieces of the media tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Media;

use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * The attachment fields the media tools return, and the edits they share.
 *
 * @since 0.1.0
 */
final class MediaItem {

	/**
	 * File types the media tools accept (section 11): MIME type to extension.
	 */
	const TYPES = array(
		'image/jpeg'      => 'jpg',
		'image/png'       => 'png',
		'image/gif'       => 'gif',
		'image/webp'      => 'webp',
		'image/avif'      => 'avif',
		'application/pdf' => 'pdf',
	);

	/**
	 * An attachment the current user can read, or wps_ai_not_found.
	 *
	 * @since 0.1.0
	 * @param int $id Attachment id.
	 * @return \WP_Post|\WP_Error
	 */
	public static function find( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! current_user_can( 'read_post', $post->ID ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: attachment id. */
				sprintf( __( 'Not found: there is no media item %d you can read.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'check the attachment id.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $post;
	}

	/**
	 * Whether the attachment is an image.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $attachment Attachment.
	 */
	public static function is_image( \WP_Post $attachment ): bool {
		return 0 === strpos( $attachment->post_mime_type, 'image/' );
	}

	/**
	 * The fields both tools return; user-written text wrapped (section 10.8).
	 *
	 * @since 0.1.0
	 * @param \WP_Post $attachment Attachment.
	 * @return array<string, mixed>
	 */
	public static function output( \WP_Post $attachment ): array {
		$output = array(
			'id'        => (int) $attachment->ID,
			'url'       => (string) wp_get_attachment_url( $attachment->ID ),
			'mime_type' => $attachment->post_mime_type,
			'title'     => Untrusted::wrap( $attachment->post_title, 'attachment:' . $attachment->ID . '/title' ),
			'alt'       => Untrusted::wrap( (string) get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true ), 'attachment:' . $attachment->ID . '/alt' ),
		);
		$meta   = wp_get_attachment_metadata( $attachment->ID );
		if ( self::is_image( $attachment ) && is_array( $meta ) && isset( $meta['width'], $meta['height'] ) ) {
			$output['width']  = (int) $meta['width'];
			$output['height'] = (int) $meta['height'];
		}
		return $output;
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
			'url'       => array( 'type' => 'string' ),
			'mime_type' => array( 'type' => 'string' ),
			'width'     => array( 'type' => 'integer' ),
			'height'    => array( 'type' => 'integer' ),
			'title'     => array( 'type' => 'string' ),
			'alt'       => array( 'type' => 'string' ),
			'summary'   => array( 'type' => 'string' ),
			'undo_id'   => array( 'type' => 'string' ),
		);
	}

	/**
	 * Store alt text as plain text, as WordPress's own REST API does.
	 *
	 * @since 0.1.0
	 * @param int    $id  Attachment id.
	 * @param string $alt Alt text.
	 */
	public static function set_alt( int $id, string $alt ): void {
		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $alt ) ) );
	}

	/**
	 * Check that the user can set a featured image on a content item.
	 *
	 * @since 0.1.0
	 * @param int $post_id Content item id.
	 * @return \WP_Post|\WP_Error
	 */
	public static function featured_target( int $post_id ) {
		$post = \WPSwings\AIConnect\Abilities\Content\ContentItem::find( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error(
				'wps_ai_forbidden',
				/* translators: 1: post type, 2: post id. */
				sprintf( __( 'Permission denied: you cannot edit %1$s %2$d.', 'wpswings-ai-connect' ), $post->post_type, $post->ID ),
				array(
					'status' => 403,
					'fix'    => __( 'ask an administrator, or connect as a user who can edit it.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $post;
	}
}
