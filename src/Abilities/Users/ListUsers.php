<?php
/**
 * Ability wps-ai/users-list.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Users;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * List users with their roles. Never logins, passwords, Application Passwords or meta.
 *
 * @since 0.1.0
 */
final class ListUsers extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/users-list';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'users';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'List users', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'List the site\'s users with their roles, registration date and number of posts, optionally filtered by role or a name search. Email addresses are included only for connections with the wps.admin scope. Read-only: this tool cannot create users or change roles.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'role'     => array(
					'type'        => 'string',
					'description' => __( 'Role slug, e.g. editor or author.', 'wpswings-ai-connect' ),
				),
				'search'   => array(
					'type'        => 'string',
					'description' => __( 'Part of a display name (and of an email with the wps.admin scope).', 'wpswings-ai-connect' ),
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
						'properties' => array(
							'id'           => array( 'type' => 'integer' ),
							'display_name' => array( 'type' => 'string' ),
							'roles'        => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'registered'   => array( 'type' => 'string' ),
							'posts_count'  => array( 'type' => 'integer' ),
							'email'        => array( 'type' => 'string' ),
						),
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
		return 'list_users';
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
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 50, max( 1, (int) $input['per_page'] ) ) : 10;
		$emails   = $this->caller_has_scope( 'wps.admin' );

		$args = array(
			'number'      => $per_page,
			'paged'       => $page,
			'orderby'     => 'display_name',
			'order'       => 'ASC',
			'count_total' => true,
			'fields'      => 'all',
		);
		if ( isset( $input['role'] ) && '' !== $input['role'] ) {
			$role  = (string) $input['role'];
			$roles = array_keys( wp_roles()->get_names() );
			if ( ! in_array( $role, $roles, true ) ) {
				return ContentItem::invalid(
					/* translators: %s: role slug. */
					sprintf( __( 'there is no role "%s".', 'wpswings-ai-connect' ), $role ),
					/* translators: %s: comma-separated role slugs. */
					sprintf( __( 'use one of: %s.', 'wpswings-ai-connect' ), implode( ', ', $roles ) )
				);
			}
			$args['role'] = $role;
		}
		if ( isset( $input['search'] ) && '' !== $input['search'] ) {
			$args['search'] = '*' . (string) $input['search'] . '*';
			// Searching emails would reveal them one guess at a time, so only with wps.admin.
			$args['search_columns'] = $emails ? array( 'display_name', 'user_email' ) : array( 'display_name' );
		}

		$query  = new \WP_User_Query( $args );
		$users  = array_filter( (array) $query->get_results(), static fn( $user ) => $user instanceof \WP_User );
		$ids    = array_map( static fn( \WP_User $user ) => (int) $user->ID, $users );
		$counts = empty( $ids ) ? array() : count_many_users_posts( $ids, ContentItem::types(), true );

		$items = array();
		foreach ( $users as $user ) {
			$item = array(
				'id'           => (int) $user->ID,
				'display_name' => Untrusted::wrap( $user->display_name, 'user:' . $user->ID . '/display_name' ),
				'roles'        => array_values( $user->roles ),
				'registered'   => ( new \DateTimeImmutable( $user->user_registered, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( DATE_ATOM ),
				'posts_count'  => isset( $counts[ $user->ID ] ) ? (int) $counts[ $user->ID ] : 0,
			);
			if ( $emails ) {
				$item['email'] = $user->user_email;
			}
			$items[] = $item;
		}

		$total = (int) $query->get_total();
		return array(
			'items'       => $items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			/* translators: %d: number of users. */
			'summary'     => sprintf( _n( '%d user', '%d users', $total, 'wpswings-ai-connect' ), $total ),
		);
	}
}
