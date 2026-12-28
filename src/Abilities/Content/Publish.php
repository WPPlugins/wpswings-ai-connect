<?php
/**
 * Ability wps-ai/content-publish.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Content;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Fingerprint;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Publish a draft, pending or scheduled item; future-dated items are scheduled instead.
 *
 * @since 0.1.0
 */
final class Publish extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/content-publish';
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
		return __( 'Publish content', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Publish a post, page or other content item by id, which makes it live on the site; an item dated in the future is scheduled for that date instead. This changes the live site: confirm with the user before calling it. Use wps-ai/content-save to create or edit the item first.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id' => array(
					'type'    => 'integer',
					'minimum' => 1,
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
			'properties' => array(
				'id'                => array( 'type' => 'integer' ),
				'status'            => array( 'type' => 'string' ),
				'link'              => array( 'type' => 'string' ),
				'date'              => array( 'type' => 'string' ),
				'already_published' => array( 'type' => 'boolean' ),
				'summary'           => array( 'type' => 'string' ),
				'undo_id'           => array( 'type' => 'string' ),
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
		return 'publish_posts';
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
	 * Every call waits for an administrator's approval (section 16, WAIC-47): publishing makes content public.
	 *
	 * @since 0.1.0
	 */
	public function requires_approval(): bool {
		return true;
	}

	/**
	 * The item, and whether it goes live now or on its date (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		$id   = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && '0000-00-00 00:00:00' !== $post->post_date_gmt && strtotime( $post->post_date_gmt . ' UTC' ) > time() ) {
			/* translators: 1: the content item, 2: date and time in the site time zone. */
			return sprintf( __( 'Schedule %1$s to publish on %2$s', 'wpswings-ai-connect' ), ApprovalSummary::post( $id ), $post->post_date );
		}
		/* translators: %s: the content item. */
		return sprintf( __( 'Publish %s', 'wpswings-ai-connect' ), ApprovalSummary::post( $id ) );
	}

	/**
	 * The item as it was when the call was stored (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_fingerprint( array $input ): string {
		return Fingerprint::post( isset( $input['id'] ) ? (int) $input['id'] : 0 );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$post = ContentItem::find( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( 'publish_post', $post->ID ) ) {
			return self::forbidden(
				/* translators: 1: post type, 2: post id. */
				sprintf( __( 'Permission denied: you cannot publish %1$s %2$d.', 'wpswings-ai-connect' ), $post->post_type, $post->ID ),
				__( 'submit it for review with wps-ai/content-save and status pending, or connect as a user who can publish it.', 'wpswings-ai-connect' )
			);
		}
		if ( 'publish' === $post->post_status ) {
			/* translators: 1: post type, 2: post id. */
			return $this->output( $post, true, sprintf( __( '%1$s %2$d was already published', 'wpswings-ai-connect' ), ucfirst( $post->post_type ), $post->ID ) );
		}
		if ( 'private' === $post->post_status ) {
			return ContentItem::invalid(
				/* translators: %d: post id. */
				sprintf( __( 'content item %d is private; publishing would make it public.', 'wpswings-ai-connect' ), $post->ID ),
				__( 'change its visibility to Public in wp-admin if you really want everyone to see it.', 'wpswings-ai-connect' )
			);
		}
		if ( 'trash' === $post->post_status ) {
			return ContentItem::invalid(
				/* translators: %d: post id. */
				sprintf( __( 'content item %d is in the trash.', 'wpswings-ai-connect' ), $post->ID ),
				__( 'restore it in wp-admin first.', 'wpswings-ai-connect' )
			);
		}

		$snapshot = Journal::capture( 'post', $post->ID );
		// wp_update_post(), not wp_publish_post(): only the former gives an item created as a draft its
		// slug, and it turns publish into future (with the scheduled event) for a future date.
		$saved = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $saved ) ) {
			return ContentItem::failed( $saved, $this->name() );
		}

		$after = get_post( $post->ID );
		if ( ! $after instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'published_post_missing', (string) $post->ID ), $this->name() );
		}
		if ( 'publish' === $after->post_status ) {
			/* translators: 1: post type, 2: post id. */
			$summary = sprintf( __( 'Published %1$s %2$d', 'wpswings-ai-connect' ), $after->post_type, $after->ID );
		} elseif ( 'future' === $after->post_status ) {
			/* translators: 1: post type, 2: post id, 3: date. */
			$summary = sprintf( __( 'Scheduled %1$s %2$d for %3$s', 'wpswings-ai-connect' ), $after->post_type, $after->ID, ContentItem::date( $after ) );
		} else {
			/* translators: 1: post type, 2: post id, 3: post status. */
			$summary = sprintf( __( '%1$s %2$d is now %3$s', 'wpswings-ai-connect' ), ucfirst( $after->post_type ), $after->ID, $after->post_status );
		}
		$output = $this->output( $after, false, $summary );
		$undo   = $this->journal( $summary, array( Journal::change( 'post', (int) $after->ID, $snapshot ) ) );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * The result.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post    The item.
	 * @param bool     $already Whether it was published before the call.
	 * @param string   $summary Activity summary.
	 * @return array<string, mixed>
	 */
	private function output( \WP_Post $post, bool $already, string $summary ): array {
		return array(
			'id'                => (int) $post->ID,
			'status'            => $post->post_status,
			'link'              => (string) get_permalink( $post ),
			'date'              => ContentItem::date( $post ),
			'already_published' => $already,
			'summary'           => $summary,
		);
	}
}
