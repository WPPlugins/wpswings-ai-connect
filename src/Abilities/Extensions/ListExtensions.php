<?php
/**
 * Ability wps-ai/extensions-list.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Extensions;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * List installed plugins and themes with their versions and available updates. Read-only.
 *
 * @since 0.1.0
 */
final class ListExtensions extends AbstractAbility {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/extensions-list';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'extensions';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'List plugins and themes', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'List installed plugins and themes with version, whether each is active and whether an update is available. Plugins need the activate_plugins capability and themes switch_themes; only the kinds the user may see are returned. Read-only: this tool cannot activate, deactivate or update anything.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'kind' => array(
					'type'    => 'string',
					'enum'    => array( 'plugins', 'themes', 'all' ),
					'default' => 'all',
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
				'plugins' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'file'             => array( 'type' => 'string' ),
							'name'             => array( 'type' => 'string' ),
							'version'          => array( 'type' => 'string' ),
							'active'           => array( 'type' => 'boolean' ),
							'update_available' => array( 'type' => 'boolean' ),
							'new_version'      => array( 'type' => 'string' ),
							'author'           => array( 'type' => 'string' ),
						),
					),
				),
				'themes'  => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'stylesheet'       => array( 'type' => 'string' ),
							'name'             => array( 'type' => 'string' ),
							'version'          => array( 'type' => 'string' ),
							'active'           => array( 'type' => 'boolean' ),
							'parent'           => array( 'type' => 'string' ),
							'update_available' => array( 'type' => 'boolean' ),
							'new_version'      => array( 'type' => 'string' ),
						),
					),
				),
				'summary' => array( 'type' => 'string' ),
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
	 *
	 * The tool list needs one capability: switch_themes, which every role that may see
	 * plugins also has in core. Plugins additionally need activate_plugins, checked in execute().
	 */
	public function capability(): string {
		return 'switch_themes';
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
		$kind    = isset( $input['kind'] ) ? (string) $input['kind'] : 'all';
		$plugins = in_array( $kind, array( 'plugins', 'all' ), true ) && current_user_can( 'activate_plugins' );
		$themes  = in_array( $kind, array( 'themes', 'all' ), true ) && current_user_can( 'switch_themes' );

		if ( ! $plugins && ! $themes ) {
			$cap = 'themes' === $kind ? 'switch_themes' : 'activate_plugins';
			return self::forbidden(
				/* translators: %s: WordPress capability. */
				sprintf( __( 'Permission denied: your user does not have the %s capability.', 'wpswings-ai-connect' ), $cap ),
				__( 'ask an administrator, or connect as a user whose role has it.', 'wpswings-ai-connect' )
			);
		}

		$output = array();
		$parts  = array();
		if ( $plugins ) {
			$output['plugins'] = self::plugins();
			/* translators: %d: number of plugins. */
			$parts[] = sprintf( _n( '%d plugin', '%d plugins', count( $output['plugins'] ), 'wpswings-ai-connect' ), count( $output['plugins'] ) );
		}
		if ( $themes ) {
			$output['themes'] = self::themes();
			/* translators: %d: number of themes. */
			$parts[] = sprintf( _n( '%d theme', '%d themes', count( $output['themes'] ), 'wpswings-ai-connect' ), count( $output['themes'] ) );
		}
		$output['summary'] = implode( ', ', $parts );
		return $output;
	}

	/**
	 * Installed plugins.
	 *
	 * @since 0.1.0
	 * @return array<int, array<string, mixed>>
	 */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$updates = get_site_transient( 'update_plugins' );
		$updates = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();

		$items = array();
		foreach ( get_plugins() as $file => $data ) {
			$update = isset( $updates[ $file ] ) && is_object( $updates[ $file ] ) ? $updates[ $file ] : null;
			$item   = array(
				'file'             => (string) $file,
				'name'             => Untrusted::wrap( wp_strip_all_tags( (string) $data['Name'] ), 'plugin:' . $file . '/name' ),
				'version'          => (string) $data['Version'],
				'active'           => is_plugin_active( $file ),
				'update_available' => null !== $update,
				'author'           => Untrusted::wrap( wp_strip_all_tags( (string) $data['Author'] ), 'plugin:' . $file . '/author' ),
			);
			if ( null !== $update && isset( $update->new_version ) ) {
				$item['new_version'] = (string) $update->new_version;
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Installed themes.
	 *
	 * @since 0.1.0
	 * @return array<int, array<string, mixed>>
	 */
	private static function themes(): array {
		$updates = get_site_transient( 'update_themes' );
		$updates = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();
		$active  = get_stylesheet();

		$items = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$update = isset( $updates[ $stylesheet ] ) && is_array( $updates[ $stylesheet ] ) ? $updates[ $stylesheet ] : null;
			$item   = array(
				'stylesheet'       => (string) $stylesheet,
				'name'             => Untrusted::wrap( wp_strip_all_tags( (string) $theme->get( 'Name' ) ), 'theme:' . $stylesheet . '/name' ),
				'version'          => (string) $theme->get( 'Version' ),
				'active'           => $active === $stylesheet,
				'parent'           => $theme->get_template() !== $stylesheet ? $theme->get_template() : '',
				'update_available' => null !== $update,
			);
			if ( null !== $update && isset( $update['new_version'] ) ) {
				$item['new_version'] = (string) $update['new_version'];
			}
			$items[] = $item;
		}
		return $items;
	}
}
