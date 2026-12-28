<?php
/**
 * Ability wps-ai/content-trash.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Content;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Safety\Fingerprint;
use WPSwings\AIConnect\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Move an item to the trash. There is no permanent delete (section 10.3).
 *
 * @since 0.1.0
 */
final class Trash extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/content-trash';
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
		return __( 'Trash content', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Move a post, page or other content item to the trash by id, which takes it off the live site; it can be restored from the trash in wp-admin. This changes the live site: confirm with the user before calling it. Nothing is ever deleted permanently.', 'wpswings-ai-connect' );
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
				'id'              => array( 'type' => 'integer' ),
				'status'          => array( 'type' => 'string' ),
				'already_trashed' => array( 'type' => 'boolean' ),
				'restore_hint'    => array( 'type' => 'string' ),
				'summary'         => array( 'type' => 'string' ),
				'undo_id'         => array( 'type' => 'string' ),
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
		return 'delete_posts';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => true,
			'idempotent'  => true,
		);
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
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			return self::forbidden(
				/* translators: 1: post type, 2: post id. */
				sprintf( __( 'Permission denied: you cannot trash %1$s %2$d.', 'wpswings-ai-connect' ), $post->post_type, $post->ID ),
				__( 'ask an administrator, or connect as a user who can delete it.', 'wpswings-ai-connect' )
			);
		}
		if ( 'trash' === $post->post_status ) {
			/* translators: 1: post type, 2: post id. */
			return $this->output( $post, true, sprintf( __( '%1$s %2$d was already in the trash', 'wpswings-ai-connect' ), ucfirst( $post->post_type ), $post->ID ) );
		}
		// With the trash turned off, wp_trash_post() deletes permanently. Never do that.
		if ( ! self::trash_enabled() ) {
			return ContentItem::invalid(
				/* translators: 1: post type, 2: post id. */
				sprintf( __( 'the trash is turned off on this site (EMPTY_TRASH_DAYS is 0), so trashing %1$s %2$d would delete it permanently.', 'wpswings-ai-connect' ), $post->post_type, $post->ID ),
				__( 'this tool never deletes permanently; delete it in wp-admin if the user is sure.', 'wpswings-ai-connect' )
			);
		}

		$snapshot = Journal::capture( 'post', $post->ID );
		$trashed  = wp_trash_post( $post->ID );
		if ( ! $trashed instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'trash_failed', 'wp_trash_post() did not trash post ' . $post->ID ), $this->name() );
		}
		$after = get_post( $post->ID );
		if ( ! $after instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'trashed_post_missing', (string) $post->ID ), $this->name() );
		}
		/* translators: 1: post type, 2: post id. */
		$summary = sprintf( __( 'Trashed %1$s %2$d', 'wpswings-ai-connect' ), $after->post_type, $after->ID );
		$output  = $this->output( $after, false, $summary );
		$undo    = $this->journal( $summary, array( Journal::change( 'post', (int) $after->ID, $snapshot ) ) );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * Whether WordPress keeps trashed items (EMPTY_TRASH_DAYS is not 0).
	 *
	 * @since 0.1.0
	 */
	public static function trash_enabled(): bool {
		return ! defined( 'EMPTY_TRASH_DAYS' ) || (bool) constant( 'EMPTY_TRASH_DAYS' );
	}

	/**
	 * The result.
	 *
	 * @since 0.1.0
	 * @param \WP_Post $post    The item.
	 * @param bool     $already Whether it was in the trash before the call.
	 * @param string   $summary Activity summary.
	 * @return array<string, mixed>
	 */
	private function output( \WP_Post $post, bool $already, string $summary ): array {
		$type   = get_post_type_object( $post->post_type );
		$plural = null !== $type ? (string) $type->labels->name : $post->post_type;
		return array(
			'id'              => (int) $post->ID,
			'status'          => $post->post_status,
			'already_trashed' => $already,
			/* translators: %s: post type plural label, e.g. Posts. */
			'restore_hint'    => sprintf( __( 'Restore from %s › Trash in wp-admin.', 'wpswings-ai-connect' ), $plural ),
			'summary'         => $summary,
		);
	}
}
