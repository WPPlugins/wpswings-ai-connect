<?php
/**
 * Ability wps-ai/media-import.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Media;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\ApprovalSummary;
use WPSwings\AIConnect\Safety\Html;
use WPSwings\AIConnect\Safety\Journal;
use WPSwings\AIConnect\Safety\RemoteFetch;

defined( 'ABSPATH' ) || exit;

/**
 * Download an image or PDF from a public URL into the media library.
 *
 * @since 0.1.0
 */
final class Import extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/media-import';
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
		return __( 'Import media', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Download a JPEG, PNG, GIF, WebP, AVIF or PDF file from a public http or https URL into the media library, optionally attached to a post and set as its featured image. Use only URLs the user gave or approved; private and local addresses are refused. Files are limited to 10 MB.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'url'          => array(
					'type'        => 'string',
					'pattern'     => '^[Hh][Tt][Tt][Pp][Ss]?://',
					'description' => __( 'Public http or https URL of the file.', 'wpswings-ai-connect' ),
				),
				'title'        => array( 'type' => 'string' ),
				'alt'          => array(
					'type'        => 'string',
					'description' => __( 'Alt text describing the image for people who cannot see it.', 'wpswings-ai-connect' ),
				),
				'caption'      => array( 'type' => 'string' ),
				'attach_to'    => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Post id to attach the file to.', 'wpswings-ai-connect' ),
				),
				'set_featured' => array(
					'type'        => 'boolean',
					'description' => __( 'Make the image the featured image of attach_to.', 'wpswings-ai-connect' ),
				),
			),
			'required'             => array( 'url' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => MediaItem::schema_properties(),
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
			'idempotent'  => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function open_world(): bool {
		return true;
	}

	/**
	 * Every call waits for an administrator's approval (section 16, WAIC-47): it brings a file from any public URL into the media library.
	 *
	 * @since 0.1.0
	 */
	public function requires_approval(): bool {
		return true;
	}

	/**
	 * Where the file comes from (without the query string) and where it goes (section 16).
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string {
		/* translators: %s: quoted URL without its query string. */
		$summary = sprintf( __( 'Import media from %s', 'wpswings-ai-connect' ), ApprovalSummary::url( isset( $input['url'] ) ? (string) $input['url'] : '' ) );
		$attach  = isset( $input['attach_to'] ) ? (int) $input['attach_to'] : 0;
		if ( $attach <= 0 ) {
			return $summary;
		}
		if ( ! empty( $input['set_featured'] ) ) {
			/* translators: 1: the summary above, 2: the content item. */
			return sprintf( __( '%1$s, as the featured image of %2$s', 'wpswings-ai-connect' ), $summary, ApprovalSummary::post( $attach ) );
		}
		/* translators: 1: the summary above, 2: the content item. */
		return sprintf( __( '%1$s, attached to %2$s', 'wpswings-ai-connect' ), $summary, ApprovalSummary::post( $attach ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public function execute( array $input ) {
		$url      = isset( $input['url'] ) ? (string) $input['url'] : '';
		$parent   = isset( $input['attach_to'] ) ? (int) $input['attach_to'] : 0;
		$featured = ! empty( $input['set_featured'] );

		// Everything that can be checked before the download is checked first.
		if ( $featured && 0 === $parent ) {
			return ContentItem::invalid(
				__( 'set_featured needs attach_to.', 'wpswings-ai-connect' ),
				__( 'give the id of the post the image is for in attach_to.', 'wpswings-ai-connect' )
			);
		}
		if ( $parent > 0 ) {
			$target = MediaItem::featured_target( $parent );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
		}

		/**
		 * Filters the largest file media-import downloads, in bytes.
		 *
		 * @since 0.1.0
		 * @param int $max_bytes Largest file in bytes. Default 10 MB.
		 */
		$max = (int) apply_filters( 'wps_ai_media_max_bytes', 10 * MB_IN_BYTES );

		$download = ( new RemoteFetch() )->download( $url, $max );
		if ( is_wp_error( $download ) ) {
			return $download;
		}
		$file = $download['file'];

		try {
			return $this->sideload( $file, $url, $input, $parent, $featured );
		} finally {
			// media_handle_sideload() moves the file on success; delete whatever is left.
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Check the real file type and add the file to the media library.
	 *
	 * @since 0.1.0
	 * @param string               $file     Downloaded file.
	 * @param string               $url      URL from the input.
	 * @param array<string, mixed> $input    Input.
	 * @param int                  $attach_to Post to attach to, or 0.
	 * @param bool                 $featured Whether to set it as the featured image.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sideload( string $file, string $url, array $input, int $attach_to, bool $featured ) {
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$name = self::file_name( $file, $url );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$is_image = 'pdf' !== pathinfo( $name, PATHINFO_EXTENSION );
		if ( $featured && ! $is_image ) {
			return ContentItem::invalid(
				__( 'only an image can be a featured image.', 'wpswings-ai-connect' ),
				__( 'leave set_featured out for PDF files.', 'wpswings-ai-connect' )
			);
		}

		// Title and caption are filtered for every user, as content-save does (section 10.5).
		$post_data = array();
		if ( isset( $input['title'] ) && '' !== $input['title'] ) {
			$post_data['post_title'] = Html::filter( (string) $input['title'] );
		}
		if ( isset( $input['caption'] ) ) {
			$post_data['post_excerpt'] = Html::filter( (string) $input['caption'] );
		}
		$parent_before = $featured ? Journal::capture( 'post', $attach_to ) : null;
		$id            = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $file,
			),
			$attach_to,
			null,
			wp_slash( $post_data )
		);
		if ( is_wp_error( $id ) ) {
			return ContentItem::failed( $id, $this->name() );
		}

		if ( isset( $input['alt'] ) ) {
			MediaItem::set_alt( (int) $id, (string) $input['alt'] );
		}
		if ( $featured ) {
			set_post_thumbnail( $attach_to, (int) $id );
		}

		$attachment = get_post( (int) $id );
		if ( ! $attachment instanceof \WP_Post ) {
			return ContentItem::failed( new \WP_Error( 'attachment_missing', (string) $id ), $this->name() );
		}
		$output            = MediaItem::output( $attachment );
		$host              = (string) wp_parse_url( $url, PHP_URL_HOST );
		$output['summary'] = $is_image
			/* translators: 1: attachment id, 2: host name. */
			? sprintf( __( 'Imported image %1$d from %2$s', 'wpswings-ai-connect' ), $attachment->ID, $host )
			/* translators: 1: attachment id, 2: host name. */
			: sprintf( __( 'Imported PDF %1$d from %2$s', 'wpswings-ai-connect' ), $attachment->ID, $host );

		$changes = array( Journal::change( 'post', $attachment->ID, null ) );
		if ( $featured ) {
			$changes[] = Journal::change( 'post', $attach_to, $parent_before );
		}
		$undo = $this->journal( $output['summary'], $changes );
		if ( '' !== $undo ) {
			$output['undo_id'] = $undo;
		}
		return $output;
	}

	/**
	 * File name from the URL path with the extension of the real type. Refuses types outside
	 * section 11 and URLs whose extension names another type than the content.
	 *
	 * @since 0.1.0
	 * @param string $file Downloaded file.
	 * @param string $url  URL.
	 * @return string|\WP_Error
	 */
	public static function file_name( string $file, string $url ) {
		$real = self::real_type( $file );
		if ( '' === $real ) {
			return self::refused( __( 'the file is not a JPEG, PNG, GIF, WebP, AVIF or PDF file.', 'wpswings-ai-connect' ) );
		}

		$base      = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$extension = strtolower( pathinfo( $base, PATHINFO_EXTENSION ) );
		$stem      = '' === $extension ? $base : substr( $base, 0, -1 - strlen( $extension ) );
		if ( '' !== $extension ) {
			$claimed = wp_check_filetype( 'x.' . $extension );
			if ( $claimed['type'] !== $real ) {
				return self::refused( __( 'the file extension in the URL does not match the file content.', 'wpswings-ai-connect' ) );
			}
		}
		$name = ( '' === $stem ? 'download' : $stem ) . '.' . MediaItem::TYPES[ $real ];

		// WordPress's own check, which also applies the site's allowed upload types.
		$checked = wp_check_filetype_and_ext( $file, $name );
		if ( $checked['type'] !== $real ) {
			return self::refused( __( 'this file type is not allowed on this site.', 'wpswings-ai-connect' ) );
		}
		return $name;
	}

	/**
	 * The real MIME type from the file's content, if it is one of section 11's types.
	 *
	 * @since 0.1.0
	 * @param string $file File.
	 */
	private static function real_type( string $file ): string {
		$image = wp_get_image_mime( $file );
		if ( is_string( $image ) && isset( MediaItem::TYPES[ $image ] ) ) {
			return $image;
		}
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads the first bytes of the temporary file.
		if ( false === $handle ) {
			return '';
		}
		$start = (string) fread( $handle, 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- see above.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		return '%PDF-' === $start ? 'application/pdf' : '';
	}

	/**
	 * A wps_ai_remote_failed error for a refused file.
	 *
	 * @since 0.1.0
	 * @param string $reason Why.
	 */
	private static function refused( string $reason ): \WP_Error {
		return new \WP_Error(
			'wps_ai_remote_failed',
			/* translators: %s: reason. */
			sprintf( __( 'Remote fetch refused or failed: %s', 'wpswings-ai-connect' ), $reason ),
			array(
				'status' => 400,
				'fix'    => __( 'use a URL of a JPEG, PNG, GIF, WebP, AVIF or PDF file.', 'wpswings-ai-connect' ),
			)
		);
	}
}
