<?php
/**
 * Ability wps-ai/content-search.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Content;

use WPSwings\AIConnect\Abilities\AbstractAbility;

defined( 'ABSPATH' ) || exit;

/**
 * Find posts, pages and other public content; compact results only.
 *
 * @since 0.1.0
 */
final class Search extends AbstractAbility {

	/**
	 * Query var that marks our query for the status filter.
	 */
	const QUERY_FLAG = 'wps_ai_content_search';

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/content-search';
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
		return __( 'Search content', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Find posts, pages and other content by keyword, type, status, author or date. Returns compact results; use wps-ai/content-get for the full text. Drafts and private items appear only when the signed-in user may read them.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'query'    => array(
					'type'        => 'string',
					'description' => __( 'Keywords to search titles, content and excerpts.', 'wpswings-ai-connect' ),
					'maxLength'   => 200,
				),
				'type'     => array(
					'type'        => 'array',
					'description' => __( 'Post types. Default: post and page.', 'wpswings-ai-connect' ),
					'items'       => array(
						'type' => 'string',
						'enum' => ContentItem::types(),
					),
					'minItems'    => 1,
					'uniqueItems' => true,
					'default'     => array( 'post', 'page' ),
				),
				'status'   => array(
					'type'    => 'string',
					'enum'    => array( 'publish', 'draft', 'pending', 'future', 'private', 'any' ),
					'default' => 'publish',
				),
				'author'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'after'    => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Only items published after this ISO 8601 date.', 'wpswings-ai-connect' ),
				),
				'before'   => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Only items published before this ISO 8601 date.', 'wpswings-ai-connect' ),
				),
				'orderby'  => array(
					'type'        => 'string',
					'enum'        => array( 'date', 'modified', 'title', 'relevance' ),
					'description' => __( 'relevance needs query.', 'wpswings-ai-connect' ),
					'default'     => 'date',
				),
				'order'    => array(
					'type'    => 'string',
					'enum'    => array( 'asc', 'desc' ),
					'default' => 'desc',
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
					'default' => 10,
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
				'items'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => ContentItem::schema_properties(),
					),
				),
				'page'        => array( 'type' => 'integer' ),
				'per_page'    => array( 'type' => 'integer' ),
				'total'       => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'summary'     => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.read';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capability(): string {
		return 'read';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => true,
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
		$query    = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
		$types    = ! empty( $input['type'] ) ? array_values( array_intersect( (array) $input['type'], ContentItem::types() ) ) : array( 'post', 'page' );
		$status   = isset( $input['status'] ) ? (string) $input['status'] : 'publish';
		$orderby  = isset( $input['orderby'] ) ? (string) $input['orderby'] : 'date';
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 50, max( 1, (int) $input['per_page'] ) ) : 10;

		if ( 'relevance' === $orderby && '' === $query ) {
			return new \WP_Error(
				'wps_ai_invalid_input',
				__( 'Invalid input: orderby "relevance" needs a query.', 'wpswings-ai-connect' ),
				array(
					'status' => 400,
					'fix'    => __( 'add a query, or order by date, modified or title.', 'wpswings-ai-connect' ),
				)
			);
		}
		$types = empty( $types ) ? array( 'post', 'page' ) : $types;

		$args = array(
			'post_type'           => $types,
			'post_status'         => 'any' === $status ? array( 'publish', 'future', 'draft', 'pending', 'private' ) : array( $status ),
			// Who may see private, draft, pending and scheduled items is decided per post type in
			// limit_protected_statuses(). Core's perm=readable cannot do that for several types
			// at once: it checks a capability no role has, so admins lost others' private items.
			'orderby'             => $orderby,
			'order'               => isset( $input['order'] ) && 'asc' === $input['order'] ? 'ASC' : 'DESC',
			'paged'               => $page,
			'posts_per_page'      => $per_page,
			'ignore_sticky_posts' => true,
			self::QUERY_FLAG      => true,
		);
		if ( '' !== $query ) {
			$args['s'] = $query;
		}
		if ( ! empty( $input['author'] ) ) {
			$args['author'] = (int) $input['author'];
		}
		$date_query = array();
		foreach ( array( 'after', 'before' ) as $key ) {
			if ( ! empty( $input[ $key ] ) ) {
				$local = self::local_date( (string) $input[ $key ] );
				if ( null === $local ) {
					return new \WP_Error(
						'wps_ai_invalid_input',
						/* translators: %s: input field name. */
						sprintf( __( 'Invalid input: %s is not a date.', 'wpswings-ai-connect' ), $key ),
						array(
							'status' => 400,
							'fix'    => __( 'use ISO 8601 with an offset, e.g. 2026-12-20T09:00:00+05:30.', 'wpswings-ai-connect' ),
						)
					);
				}
				$date_query[ $key ] = $local;
			}
		}
		if ( ! empty( $date_query ) ) {
			$date_query['inclusive'] = true;
			$args['date_query']      = array( $date_query );
		}

		add_filter( 'posts_where', array( self::class, 'limit_protected_statuses' ), 10, 2 );
		try {
			$wp_query = new \WP_Query( $args );
		} finally {
			remove_filter( 'posts_where', array( self::class, 'limit_protected_statuses' ), 10 );
		}

		$items = array();
		foreach ( (array) $wp_query->posts as $post ) {
			// Safety net: never return an item the user cannot read.
			if ( $post instanceof \WP_Post && current_user_can( 'read_post', $post->ID ) ) {
				$items[] = ContentItem::compact( $post );
			}
		}

		$total = (int) $wp_query->found_posts;
		if ( '' === $query ) {
			/* translators: %d: number of results. */
			$summary = sprintf( _n( '%d result', '%d results', $total, 'wpswings-ai-connect' ), $total );
		} else {
			// The whole query (at most 200 characters): the activity log redacts emails first and
			// then cuts, so cutting here could leave part of an address it no longer recognises.
			/* translators: 1: number of results, 2: search query. */
			$summary = sprintf( _n( "%1\$d result for '%2\$s'", "%1\$d results for '%2\$s'", $total, 'wpswings-ai-connect' ), $total, $query );
		}

		return array(
			'items'       => $items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'summary'     => $summary,
		);
	}

	/**
	 * Per post type: draft, pending and scheduled items only for users who may edit them
	 * (everything with edit_others_posts, else only their own), and private items only for users
	 * who may read them (everything with read_private_posts, else only their own).
	 *
	 * @since 0.1.0
	 * @param string    $where    WHERE clause.
	 * @param \WP_Query $wp_query The query.
	 */
	public static function limit_protected_statuses( $where, $wp_query ): string {
		global $wpdb;
		$where = (string) $where;
		if ( ! $wp_query instanceof \WP_Query || ! $wp_query->get( self::QUERY_FLAG ) ) {
			return $where;
		}
		$unedited = array();
		$unread   = array();
		foreach ( (array) $wp_query->get( 'post_type' ) as $type ) {
			$object = get_post_type_object( (string) $type );
			if ( null === $object || ! current_user_can( $object->cap->edit_others_posts ) ) {
				$unedited[] = (string) $type;
			}
			if ( null === $object || ! current_user_can( $object->cap->read_private_posts ) ) {
				$unread[] = (string) $type;
			}
		}
		$where .= self::only_own( $unedited, ContentItem::PROTECTED_STATUSES );
		$where .= self::only_own( $unread, array( 'private' ) );
		return $where;
	}

	/**
	 * A WHERE part that leaves out other users' items of these types in these statuses.
	 *
	 * @param string[] $types    Post types; none gives ''.
	 * @param string[] $statuses Post statuses.
	 */
	private static function only_own( array $types, array $statuses ): string {
		global $wpdb;
		if ( empty( $types ) ) {
			return '';
		}
		$type_list   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$status_list = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		return (string) $wpdb->prepare( " AND NOT ( {$wpdb->posts}.post_type IN ( $type_list ) AND {$wpdb->posts}.post_status IN ( $status_list ) AND {$wpdb->posts}.post_author <> %d )", array_merge( $types, $statuses, array( get_current_user_id() ) ) );
	}

	/**
	 * An ISO 8601 date as a MySQL datetime in the site's time zone, or null.
	 *
	 * @since 0.1.0
	 * @param string $iso ISO 8601 date.
	 */
	private static function local_date( string $iso ): ?string {
		try {
			return ( new \DateTimeImmutable( $iso ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
