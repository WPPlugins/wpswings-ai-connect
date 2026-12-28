<?php
/**
 * Ability wps-ai/media-update.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Media;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Edit a media item's title, alt text, caption or description, or make it a featured image.
 *
 * @since 0.1.0
 */
final class Update extends AbstractAbility {

	/**
	 * Input field to post field.
	 */
	const POST_FIELDS = array(
		'title'       => 'post_title',
		'caption'     => 'post_excerpt',
		'description' => 'post_content',
	);

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/media-update';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'media';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Update media', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Change the title, alt text, caption or description of a media item by id, or make an image the featured image of a post with set_featured_on. Only the fields you give are changed. Write alt text that describes the image for people who cannot see it.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'              => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'title'           => array( 'type' => 'string' ),
				'alt'             => array( 'type' => 'string' ),
				'caption'         => array( 'type' => 'string' ),
				'description'     => array( 'type' => 'string' ),
				'set_featured_on' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Post id to make this image the featured image of.', 'wpswings-ai-connect' ),
				),
			),
			'required'             => array( 'id' ),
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
				MediaItem::schema_properties(),
				array(
					'changed' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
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
	 */
	public function capability(): string {
		return 'upload_files';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => true,
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$attachment = MediaItem::find( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( is_wp_error( $attachment ) ) {
			return $attachment;
		}
		if ( ! current_user_can( 'edit_post', $attachment->ID ) ) {
			return self::forbidden(
				/* translators: %d: attachment id. */
				sprintf( __( 'Permission denied: you cannot edit media item %d.', 'wpswings-ai-connect' ), $attachment->ID ),
				__( 'ask an administrator, or connect as a user who can edit it.', 'wpswings-ai-connect' )
			);
		}

		$target = 0;
		if ( isset( $input['set_featured_on'] ) ) {
			$post = MediaItem::featured_target( (int) $input['set_featured_on'] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( ! MediaItem::is_image( $attachment ) ) {
				return ContentItem::invalid(
					__( 'only an image can be a featured image.', 'wpswings-ai-connect' ),
					__( 'choose an image attachment.', 'wpswings-ai-connect' )
				);
			}
			$target = $post->ID;
		}

		$before   = self::snapshot( $attachment, $target );
		$snapshot = Journal::capture( 'post', $attachment->ID );
		$featured = $target > 0 ? Journal::capture( 'post', $target ) : null;
		$postarr  = array();
		foreach ( self::POST_FIELDS as $key => $field ) {
			if ( isset( $input[ $key ] ) ) {
				$postarr[ $field ] = Html::filter( (string) $input[ $key ] );
			}
		}
		if ( ! empty( $postarr ) ) {
			$postarr['ID'] = $attachment->ID;
			$saved         = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $saved ) ) {
				return ContentItem::failed( $saved, $this->name() );
			}
		}
		if ( isset( $input['alt'] ) ) {
			MediaItem::set_alt( $attachment->ID, (string) $input['alt'] );
		}
		if ( $target > 0 ) {
			set_post_thumbnail( $target, $attachment->ID );
		}

		$after = get_post( $attachment->ID );
		if ( ! $after instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'attachment_missing', (string) $attachment->ID ), $this->name() );
		}
		$changed = array();
		foreach ( self::snapshot( $after, $target ) as $field => $value ) {
			if ( isset( $input[ $field ] ) && $before[ $field ] !== $value ) {
				$changed[] = $field;
			}
		}

		$output            = MediaItem::output( $after );
		$output['changed'] = $changed;
		$output['summary'] = empty( $changed )
			/* translators: %d: attachment id. */
			? sprintf( __( 'No changes to media item %d', 'wpswings-ai-connect' ), $after->ID )
			/* translators: 1: attachment id, 2: comma-separated field names. */
			: sprintf( __( 'Updated media item %1$d: %2$s', 'wpswings-ai-connect' ), $after->ID, implode( ', ', $changed ) );

		$changes = array( Journal::change( 'post', $after->ID, $snapshot ) );
		if ( $target > 0 ) {
			$changes[] = Journal::change( 'post', $target, $featured );
		}
		$undo = $this->journal( $output['summary'], $changes );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * The fields the summary compares, keyed by input field.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $attachment Attachment.
	 * @param int      $target     Post to feature it on, or 0.
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_Post $attachment, int $target ): array {
		return array(
			'title'           => $attachment->post_title,
			'caption'         => $attachment->post_excerpt,
			'description'     => $attachment->post_content,
			'alt'             => (string) get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true ),
			'set_featured_on' => $target > 0 ? (int) get_post_thumbnail_id( $target ) : 0,
		);
	}
}
