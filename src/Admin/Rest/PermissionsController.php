<?php
/**
 * Permissions screen endpoints (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin\Rest;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Admin\PermissionsModule;
use WPSwings\AIConnect\Core\Settings;
use WPSwings\AIConnect\Integrations\Registry;
use WPSwings\AIConnect\Mcp\ToolBridge;

defined( 'ABSPATH' ) || exit;

/**
 * GET and POST wps-ai/v1/admin/permissions: tool groups on or off, and extra approval rules.
 *
 * @since 0.1.0
 */
final class PermissionsController extends AbstractController {

	/**
	 * The group that is always on.
	 *
	 * @since 0.1.0
	 */
	const LOCKED_GROUP = 'site';

	/**
	 * Register the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		$this->route(
			'permissions',
			array(
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => array( $this, 'get' ),
			)
		);
		$this->route(
			'permissions',
			array(
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'update' ),
				'args'     => array(
					'tool_groups'    => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'boolean' ),
					),
					'approval_tools' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * Current groups, tools and approval states.
	 *
	 * @since 0.1.0
	 */
	public function get(): \WP_REST_Response {
		return $this->success( array( 'groups' => self::groups() ) );
	}

	/**
	 * Save group switches and approval choices; the site group and always-approval tools are locked.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		$groups = $request->get_param( 'tool_groups' );
		if ( is_array( $groups ) ) {
			$changes = array();
			foreach ( $groups as $id => $enabled ) {
				// This plugin's groups and the groups an active integration declares (section 28).
				if ( self::LOCKED_GROUP !== $id && ( in_array( $id, Settings::TOOL_GROUPS, true ) || null !== Registry::group_owner( (string) $id ) ) ) {
					$changes[ $id ] = (bool) $enabled;
				}
			}
			if ( $changes ) {
				Settings::update( array( 'tool_groups' => $changes ) );
			}
		}

		$names = $request->get_param( 'approval_tools' );
		if ( is_array( $names ) ) {
			$allowed    = array();
			$registered = array();
			foreach ( self::abilities() as $ability ) {
				$registered[] = $ability->get_name();
				if ( ! self::always( $ability ) ) {
					$allowed[] = $ability->get_name();
				}
			}
			// A tool that is not registered right now (its plugin is off) keeps its stored
			// "Ask me first" choice, so it still asks once the plugin is back.
			$kept = array_diff( PermissionsModule::tools(), $registered );
			PermissionsModule::save( array_values( array_merge( array_intersect( array_map( 'strval', $names ), $allowed ), $kept ) ) );
		}

		return $this->get();
	}

	/**
	 * Groups that have at least one tool, each with its tools: this plugin's groups in the order of
	 * section 10.4, then each active integration's declared groups (section 28). `integration` is the
	 * integration's name, or '' for this plugin's groups.
	 *
	 * @since 0.1.0
	 * @return array<int, array<string, mixed>>
	 */
	private static function groups(): array {
		$enabled = Settings::get( 'tool_groups' );
		$enabled = is_array( $enabled ) ? $enabled : array();
		$chosen  = PermissionsModule::tools();
		$by      = array();
		foreach ( self::abilities() as $ability ) {
			$meta  = $ability->get_meta();
			$group = (string) $meta[ AbstractAbility::META_GROUP ];
			$notes = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
			if ( self::always( $ability ) ) {
				$approval = 'always';
			} else {
				$approval = in_array( $ability->get_name(), $chosen, true ) ? 'on' : 'off';
			}
			$by[ $group ][] = array(
				'name'        => $ability->get_name(),
				'label'       => $ability->get_label(),
				'destructive' => ! empty( $notes['destructive'] ),
				'readonly'    => ! empty( $notes['readonly'] ),
				'approval'    => $approval,
				'by_input'    => 'always' !== $approval && self::by_input( $ability ),
			);
		}

		$labels = self::labels();
		$out    = array();
		foreach ( Settings::TOOL_GROUPS as $id ) {
			if ( empty( $by[ $id ] ) ) {
				continue;
			}
			$out[] = array(
				'id'          => $id,
				'label'       => isset( $labels[ $id ] ) ? $labels[ $id ] : $id,
				'enabled'     => self::LOCKED_GROUP === $id || ! isset( $enabled[ $id ] ) || true === $enabled[ $id ],
				'locked'      => self::LOCKED_GROUP === $id,
				'integration' => '',
				'tools'       => $by[ $id ],
			);
		}
		foreach ( Registry::all() as $integration ) {
			foreach ( $integration['groups'] as $id => $label ) {
				if ( empty( $by[ $id ] ) ) {
					continue;
				}
				// A group with no saved switch is on (AbstractAbility::group_enabled()).
				$out[] = array(
					'id'          => $id,
					'label'       => $label,
					'enabled'     => ! isset( $enabled[ $id ] ) || true === $enabled[ $id ],
					'locked'      => false,
					'integration' => $integration['name'],
					'tools'       => $by[ $id ],
				);
			}
		}
		return $out;
	}

	/**
	 * Our abilities that belong to a tool group, and the integration abilities the tool bridge exposes
	 * (their meta was checked there, group included; section 28).
	 *
	 * @since 0.1.0
	 * @return \WP_Ability[]
	 */
	private static function abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$list    = array();
		$exposed = null;
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			$meta = $ability->get_meta();
			if ( 0 === strpos( $name, 'wps-ai/' ) && ! empty( $meta[ AbstractAbility::META_GROUP ] ) ) {
				$list[] = $ability;
			} elseif ( 1 === preg_match( ToolBridge::INTEGRATION_PATTERN, $name ) ) {
				// Worked out once: each ToolBridge lookup rebuilds the whole tool map.
				$exposed = $exposed ?? array_fill_keys( array_values( ( new ToolBridge() )->exposed() ), true );
				if ( isset( $exposed[ $name ] ) ) {
					$list[] = $ability;
				}
			}
		}
		return $list;
	}

	/**
	 * Whether the ability always needs approval (its own meta), whatever the owner chooses. An
	 * integration's tool that changes something and does not say `wps_ai_requires_approval` waits too,
	 * as in Approvals::required() (section 28).
	 *
	 * @since 0.1.0
	 * @param \WP_Ability $ability Ability.
	 */
	private static function always( \WP_Ability $ability ): bool {
		$meta = $ability->get_meta();
		if ( isset( $meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) && true === $meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) {
			return true;
		}
		return 0 === strpos( $ability->get_name(), 'wpswings-' ) && empty( $meta['annotations']['readonly'] ) && ! array_key_exists( AbstractAbility::META_REQUIRES_APPROVAL, $meta );
	}

	/**
	 * Whether some calls of the ability wait for approval whatever the owner chooses (section 16).
	 *
	 * @since 0.1.0
	 * @param \WP_Ability $ability Ability.
	 */
	private static function by_input( \WP_Ability $ability ): bool {
		$meta = $ability->get_meta();
		return isset( $meta[ AbstractAbility::META_APPROVAL_BY_INPUT ] ) && true === $meta[ AbstractAbility::META_APPROVAL_BY_INPUT ];
	}

	/**
	 * Group names for the screen.
	 *
	 * @since 0.1.0
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'site'        => __( 'Site basics', 'wpswings-ai-connect' ),
			'content'     => __( 'Posts and pages', 'wpswings-ai-connect' ),
			'media'       => __( 'Media', 'wpswings-ai-connect' ),
			'taxonomy'    => __( 'Categories and tags', 'wpswings-ai-connect' ),
			'comments'    => __( 'Comments', 'wpswings-ai-connect' ),
			'users'       => __( 'Users', 'wpswings-ai-connect' ),
			'extensions'  => __( 'Plugins and themes', 'wpswings-ai-connect' ),
			'settings'    => __( 'Menus', 'wpswings-ai-connect' ),
			'woocommerce' => __( 'WooCommerce', 'wpswings-ai-connect' ),
		);
	}
}
