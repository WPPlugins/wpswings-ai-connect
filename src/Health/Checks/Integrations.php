<?php
/**
 * Health check: WPSwings plugin integrations.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;
use WPSwings\AIConnect\Integrations\Registry;
use WPSwings\AIConnect\Mcp\ToolBridge;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the WPSwings plugins that add tools, and warns about integrations that were skipped, tools
 * the tool bridge left out and tool names that clash (docs/ARCHITECTURE.md, section 28). Runner lists it only when at least one
 * integration was declared.
 *
 * @since NEXT
 */
final class Integrations implements Check {

	/**
	 * Clashing tool names => ability names, or null to ask the tool bridge.
	 *
	 * @var array<string, string[]>|null
	 */
	private $clashes;

	/**
	 * Left-out ability names => why, or null to ask the tool bridge.
	 *
	 * @var array<string, string>|null
	 */
	private $left_out;

	/**
	 * The tool bridge, created on first use.
	 *
	 * @var ToolBridge|null
	 */
	private $bridge;

	/**
	 * Values can be passed for tests.
	 *
	 * @since NEXT
	 * @param array<string, string[]>|null $clashes  Tool name => ability names; null reads ToolBridge::clashes().
	 * @param array<string, string>|null   $left_out Ability name => reason; null reads ToolBridge::left_out().
	 */
	public function __construct( ?array $clashes = null, ?array $left_out = null ) {
		$this->clashes  = $clashes;
		$this->left_out = $left_out;
	}

	/**
	 * Whether any integration was declared, kept or skipped.
	 *
	 * @since NEXT
	 */
	public static function applies(): bool {
		return array() !== Registry::all() || array() !== Registry::skipped();
	}

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'integrations';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'WPSwings plugin integrations', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function run(): array {
		$kept     = Registry::all();
		$skipped  = Registry::skipped();
		$clashes  = null === $this->clashes ? $this->bridge()->clashes() : $this->clashes;
		$left_out = null === $this->left_out ? $this->bridge()->left_out() : $this->left_out;

		$lines = array();
		foreach ( $kept as $id => $integration ) {
			$tools   = $this->tool_count( $id );
			$lines[] = sprintf(
				/* translators: 1: plugin name, 2: plugin version, 3: sentence with the number of tools. */
				__( '%1$s %2$s (%3$s)', 'wpswings-ai-connect' ),
				$integration['name'],
				$integration['version'],
				/* translators: %d: number of tools. */
				sprintf( _n( '%d tool', '%d tools', $tools, 'wpswings-ai-connect' ), $tools )
			);
		}
		$listed = array() === $lines ? '' : sprintf(
			/* translators: %s: list of plugins with their versions and number of tools. */
			__( 'WPSwings plugins that add tools: %s.', 'wpswings-ai-connect' ),
			implode( '; ', $lines )
		);

		if ( array() === $skipped && array() === $left_out && array() === $clashes ) {
			return array(
				'status'  => 'pass',
				'message' => $listed,
				'fix'     => '',
			);
		}

		$details = array();
		foreach ( $skipped as $id => $reason ) {
			$details[] = array(
				/* translators: %s: the integration id the plugin declared. */
				'title' => sprintf( __( 'Integration "%s" was skipped', 'wpswings-ai-connect' ), $id ),
				'text'  => self::reason( $reason ),
			);
		}
		foreach ( $left_out as $ability => $why ) {
			$details[] = array(
				/* translators: %s: ability name, e.g. wpswings-points/balance-get. */
				'title' => sprintf( __( 'Tool "%s" was left out', 'wpswings-ai-connect' ), $ability ),
				/* translators: %s: why the tool was left out, e.g. "missing or invalid meta: wps_ai_scope." */
				'text'  => sprintf( __( 'Left out: %s', 'wpswings-ai-connect' ), $why ),
			);
		}
		foreach ( $clashes as $tool => $abilities ) {
			$details[] = array(
				/* translators: %s: MCP tool name. */
				'title' => sprintf( __( 'Tool name "%s" is used twice', 'wpswings-ai-connect' ), $tool ),
				'text'  => sprintf(
					/* translators: %s: comma-separated ability names. */
					__( 'These abilities map to the same tool name: %s. AI assistants get this plugin\'s own tool if one of them is, and otherwise none of them.', 'wpswings-ai-connect' ),
					implode( ', ', $abilities )
				),
			);
		}

		$problems = count( $details );
		return array(
			'status'  => 'warn',
			'title'   => __( 'Some WPSwings plugin tools are not available', 'wpswings-ai-connect' ),
			'message' => trim(
				$listed . ' ' . sprintf(
					/* translators: %d: number of problems. */
					_n( '%d problem keeps tools away from AI assistants; see below.', '%d problems keep tools away from AI assistants; see below.', $problems, 'wpswings-ai-connect' ),
					$problems
				)
			),
			'fix'     => __( 'Update the plugins named below to their latest versions. If the problem stays, send this Health result to the plugin\'s developer.', 'wpswings-ai-connect' ),
			'details' => $details,
		);
	}

	/**
	 * Names of the abilities the tool bridge exposes, as keys, worked out once per check.
	 *
	 * @var array<string, true>|null
	 */
	private $exposed;

	/**
	 * The tool bridge, created once per check.
	 */
	private function bridge(): ToolBridge {
		if ( null === $this->bridge ) {
			$this->bridge = new ToolBridge();
		}
		return $this->bridge;
	}

	/**
	 * Abilities in the integration's namespace, `wpswings-<id>/`, that the tool bridge exposes as MCP
	 * tools: left-out and clashing ones are not counted.
	 *
	 * @param string $id Integration id.
	 */
	private function tool_count( string $id ): int {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return 0;
		}
		if ( null === $this->exposed ) {
			$this->exposed = array_fill_keys( array_values( $this->bridge()->exposed() ), true );
		}
		$prefix = 'wpswings-' . $id . '/';
		$count  = 0;
		foreach ( array_keys( $this->exposed ) as $name ) {
			if ( 0 === strpos( (string) $name, $prefix ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * A skip reason in plain words.
	 *
	 * @param string $reason Registry reason code.
	 */
	private static function reason( string $reason ): string {
		switch ( $reason ) {
			case Registry::INVALID_ID:
				return __( 'Its integration id must be 2 to 20 lower-case letters and digits, starting with a letter.', 'wpswings-ai-connect' );
			case Registry::RESERVED_ID:
				return __( 'Its integration id is the name of one of this plugin\'s own tool groups.', 'wpswings-ai-connect' );
			case Registry::INVALID_NAME:
				return __( 'Its declaration has no plugin name.', 'wpswings-ai-connect' );
			case Registry::INVALID_VERSION:
				return __( 'Its declaration has no plugin version.', 'wpswings-ai-connect' );
			case Registry::UNSUPPORTED_API:
				return sprintf(
					/* translators: %s: integration API version, e.g. 1.0. */
					__( 'It was written for a different version of the integration API than this plugin supports (%s).', 'wpswings-ai-connect' ),
					Registry::api_version()
				);
			case Registry::INVALID_GROUPS:
				return __( 'Its tool groups are invalid: it needs 1 to 3, each named after its integration id and each with a label.', 'wpswings-ai-connect' );
			default:
				return __( 'Its declaration is not in the expected format.', 'wpswings-ai-connect' );
		}
	}
}
