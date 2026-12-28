<?php
/**
 * Shared pieces of the content tools.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Content;

use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * Post types the content tools handle, and the compact item they return.
 *
 * @since 0.1.0
 */
final class ContentItem {

	/**
	 * Statuses only editors of the post may see (draft, pending, scheduled).
	 */
	const PROTECTED_STATUSES = array( 'draft', 'pending', 'future' );

	/**
	 * Public post types shown in REST, except attachments (media tools handle those).
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public static function types(): array {
		$types = get_post_types(
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * A content item the current user can read, or wps_ai_not_found. Missing, another kind
	 * of object and not readable give the same answer, so nothing is revealed (section 10.7).
	 *
	 * @since 0.1.0
	 * @param int $id Post id.
	 * @return \WP_Post|\WP_Error
	 */
	public static function find( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::types(), true ) || ! current_user_can( 'read_post', $post->ID ) ) {
			return new \WP_Error(
				'wps_ai_not_found',
				/* translators: %d: post id. */
				sprintf( __( 'Not found: there is no content item %d you can read.', 'wpswings-ai-connect' ), $id ),
				array(
					'status' => 404,
					'fix'    => __( 'check the id with wps-ai/content-search.', 'wpswings-ai-connect' ),
				)
			);
		}
		return $post;
	}

	/**
	 * A wps_ai_invalid_input error (section 10.7).
	 *
	 * @since 0.1.0
	 * @param string $message What is wrong, after "Invalid input: ".
	 * @param string $fix     How to fix it.
	 */
	public static function invalid( string $message, string $fix ): \WP_Error {
		return new \WP_Error(
			'wps_ai_invalid_input',
			/* translators: %s: what is wrong with the input. */
			sprintf( __( 'Invalid input: %s', 'wpswings-ai-connect' ), $message ),
			array(
				'status' => 400,
				'fix'    => $fix,
			)
		);
	}

	/**
	 * A WordPress failure as wps_ai_internal; the details go to the PHP error log only.
	 *
	 * @since 0.1.0
	 * @param \WP_Error $error   What WordPress returned.
	 * @param string    $ability Ability name.
	 */
	public static function failed( \WP_Error $error, string $ability ): \WP_Error {
		error_log( sprintf( 'WPSwings AI Connect tool %s failed: %s: %s', $ability, (string) $error->get_error_code(), $error->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- details stay in the PHP error log.
		return new \WP_Error(
			'wps_ai_internal',
			__( 'The tool failed unexpectedly.', 'wpswings-ai-connect' ),
			array(
				'status' => 500,
				'fix'    => __( 'try again; if it keeps failing, ask an administrator to check the PHP error log.', 'wpswings-ai-connect' ),
			)
		);
	}

	/**
	 * Date in ISO 8601 with the site's offset (section 10.5).
	 *
	 * @since 0.1.0
	 * @param \WP_Post          $post  The post.
	 * @param 'date'|'modified' $field Which date.
	 */
	public static function date( \WP_Post $post, string $field = 'date' ): string {
		$date = get_post_datetime( $post, $field );
		return $date ? $date->format( DATE_ATOM ) : '';
	}

	/**
	 * Compact fields of one post (section 10.5): no content.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post The post.
	 * @return array<string, mixed>
	 */
	public static function compact( \WP_Post $post ): array {
		$author_id = (int) $post->post_author;
		$item      = array(
			'id'       => (int) $post->ID,
			'type'     => $post->post_type,
			'status'   => $post->post_status,
			'title'    => Untrusted::wrap( $post->post_title, 'post:' . $post->ID . '/title' ),
			'date'     => self::date( $post ),
			'modified' => self::date( $post, 'modified' ),
			'author'   => array(
				'id'   => $author_id,
				'name' => Untrusted::wrap( (string) get_the_author_meta( 'display_name', $author_id ), 'user:' . $author_id . '/display_name' ),
			),
			'link'     => (string) get_permalink( $post ),
		);
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			$item['edit_link'] = (string) get_edit_post_link( $post->ID, 'raw' );
		}
		return $item;
	}

	/**
	 * JSON Schema properties of a compact item.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public static function schema_properties(): array {
		return array(
			'id'        => array( 'type' => 'integer' ),
			'type'      => array( 'type' => 'string' ),
			'status'    => array( 'type' => 'string' ),
			'title'     => array( 'type' => 'string' ),
			'date'      => array( 'type' => 'string' ),
			'modified'  => array( 'type' => 'string' ),
			'author'    => array(
				'type'       => 'object',
				'properties' => array(
					'id'   => array( 'type' => 'integer' ),
					'name' => array( 'type' => 'string' ),
				),
			),
			'link'      => array( 'type' => 'string' ),
			'edit_link' => array( 'type' => 'string' ),
		);
	}
}
