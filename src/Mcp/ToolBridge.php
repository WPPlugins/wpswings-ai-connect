<?php
/**
 * Bridge between MCP tools and WordPress abilities.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Mcp;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\CallScope;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Integrations\Registry;
use WPSwings\AIConnect\Safety\Approvals;

defined( 'ABSPATH' ) || exit;

/**
 * Lists and calls tools for a caller (docs/ARCHITECTURE.md, section 10).
 *
 * @since 0.1.0
 */
class ToolBridge {

	/**
	 * Name prefix of this plugin's abilities.
	 */
	const PREFIX = 'wps-ai/';

	/**
	 * A WPSwings plugin integration's ability: wpswings-<integration id>/ (section 28).
	 */
	const INTEGRATION_PATTERN = '#^wpswings-([a-z][a-z0-9]{1,19})/#';

	/**
	 * Longest ability name of an integration (section 28).
	 */
	const INTEGRATION_NAME_MAX = 48;

	/**
	 * Scopes an integration's tool may need (section 28).
	 */
	const INTEGRATION_SCOPES = array( 'wps.read', 'wps.write', 'wps.customers' );

	/**
	 * Tool names that more than one ability maps to, from the last abilities() run.
	 *
	 * @var array<string, string[]>
	 */
	private $clashes = array();

	/**
	 * Integration abilities left out, with the reason, from the last abilities() run.
	 *
	 * @var array<string, string>
	 */
	private $left_out = array();

	/**
	 * Tools the caller may use (section 10.4): group on, scope granted, capability held.
	 *
	 * @since 0.1.0
	 * @param Context $context The caller.
	 * @return array<int, array<string, mixed>> MCP tool definitions.
	 */
	public function list_tools( Context $context ): array {
		$tools = array();
		foreach ( $this->abilities() as $tool => $ability ) {
			if ( true === $this->gate( $ability, $context ) ) {
				$definition = $this->definition( $tool, $ability );
				// The immediate result of a call that waits for approval is the pending object,
				// which the ability's output schema does not describe (section 16). When approval
				// depends on the input, any call may get it.
				$meta = $ability->get_meta();
				if ( Approvals::required( $ability, $context ) || ! empty( $meta[ AbstractAbility::META_APPROVAL_BY_INPUT ] ) ) {
					unset( $definition['outputSchema'] );
				}
				$tools[] = $definition;
			}
		}
		return $tools;
	}

	/**
	 * Call one tool.
	 *
	 * @since 0.1.0
	 * @param string       $name      MCP tool name.
	 * @param array<mixed> $arguments Tool arguments.
	 * @param Context      $context   The caller.
	 * @return ToolCall|null The outcome, or null for an unknown tool.
	 */
	public function call_tool( string $name, array $arguments, Context $context ): ?ToolCall {
		$abilities = $this->abilities();
		return isset( $abilities[ $name ] ) ? $this->run( $abilities[ $name ], $arguments, $context, false ) : null;
	}

	/**
	 * Run a call an administrator approved (section 16): every check runs again, with the
	 * user's capabilities now, but the call is not sent for approval a second time.
	 *
	 * @since 0.1.0
	 * @param string       $ability_name Ability name, e.g. wps-ai/content-publish.
	 * @param array<mixed> $arguments    Stored input.
	 * @param Context      $context      The requesting caller.
	 * @param string       $fingerprint  Fingerprint of the item when the call was stored; '' for none.
	 * @return ToolCall|null The outcome, or null when the ability is no longer exposed.
	 */
	public function run_approved( string $ability_name, array $arguments, Context $context, string $fingerprint = '' ): ?ToolCall {
		foreach ( $this->abilities() as $ability ) {
			if ( $ability->get_name() === $ability_name ) {
				return $this->run( $ability, $arguments, $context, true, $fingerprint );
			}
		}
		return null;
	}

	/**
	 * Validate, check and run one call.
	 *
	 * @since 0.1.0
	 * @param \WP_Ability  $ability   The ability.
	 * @param array<mixed> $arguments Tool arguments.
	 * @param Context      $context   The caller.
	 * @param bool         $approved    Whether an administrator already approved this call.
	 * @param string       $fingerprint For an approved call: the item's fingerprint when it was stored.
	 */
	private function run( \WP_Ability $ability, array $arguments, Context $context, bool $approved, string $fingerprint = '' ): ToolCall {
		$ability_name = $ability->get_name();
		$label        = $ability->get_label();

		$schema = $ability->get_input_schema();
		if ( empty( $schema ) ) {
			if ( ! empty( $arguments ) ) {
				return ToolCall::invalid_params( __( 'This tool takes no arguments.', 'wpswings-ai-connect' ), $ability_name, $label );
			}
			$input = null;
		} else {
			$valid = rest_validate_value_from_schema( $arguments, $schema, 'arguments' );
			if ( is_wp_error( $valid ) ) {
				return ToolCall::invalid_params( $valid->get_error_message(), $ability_name, $label );
			}
			// Core sanitizes input only from WordPress 7.2; the minimum is 7.0.
			$input = rest_sanitize_value_from_schema( $arguments, $schema, 'arguments' );
			if ( is_wp_error( $input ) ) {
				return ToolCall::invalid_params( $input->get_error_message(), $ability_name, $label );
			}
		}

		// Keep an outer call's Context (an ability calling a tool) and put it back afterwards.
		$outer          = CallScope::get();
		$outer_cleared  = CallScope::cleared();
		$outer_tool     = CallScope::tool();
		$outer_approved = CallScope::approved();
		CallScope::set( $context, $ability_name, $approved );
		try {
			// Core's execute() replaces a permission WP_Error with a generic one, so check first to keep our code and fix.
			$allowed = $this->gate( $ability, $context );
			if ( true === $allowed ) {
				$allowed = $ability->check_permissions( $input );
			}
			if ( true !== $allowed ) {
				// Our own codes pass through; any other permission refusal (another plugin's
				// callback, or false) is a generic wps_ai_forbidden, as core hides it too.
				$error = is_wp_error( $allowed ) && 0 === strpos( (string) $allowed->get_error_code(), 'wps_ai_' )
					? $allowed
					: new \WP_Error( 'ability_invalid_permissions', is_wp_error( $allowed ) ? $allowed->get_error_message() : 'false' );
				return ToolCall::failure( $error, $ability_name, $label );
			}
			$ours = AbstractAbility::instance( $ability_name );
			if ( ! $approved && Approvals::required( $ability, $context, is_array( $input ) ? $input : array() ) ) {
				$request = null === $ours ? '' : $ours->approval_summary( is_array( $input ) ? $input : array() );
				$print   = null !== $ours ? $ours->approval_fingerprint( is_array( $input ) ? $input : array() ) : '';
				$job     = ( new Approvals() )->request( $ability_name, is_array( $input ) ? $input : array(), '' !== $request ? $request : $label, $context, $print );
				return is_wp_error( $job )
					? ToolCall::failure( $job, $ability_name, $label )
					: ToolCall::pending( Approvals::pending_output( $job ), $ability_name, $label );
			}
			// The administrator approved the item as it was: refuse when it changed while the call waited.
			if ( $approved && '' !== $fingerprint && null !== $ours && $ours->approval_fingerprint( is_array( $input ) ? $input : array() ) !== $fingerprint ) {
				return ToolCall::failure( Approvals::changed(), $ability_name, $label );
			}
			// Approval is settled: AbstractAbility::run() refuses an approval tool that was not cleared here,
			// so core's own Abilities REST route cannot skip approval (section 16).
			CallScope::cleared_to_run( $ability_name );
			$output = $ability->execute( $input );
		} finally {
			if ( null !== $outer ) {
				CallScope::set( $outer, $outer_tool, $outer_approved );
				CallScope::cleared_to_run( $outer_cleared );
			} else {
				CallScope::clear();
			}
		}

		return is_wp_error( $output )
			? ToolCall::failure( $output, $ability_name, $label )
			: ToolCall::success( $output, $ability_name, $label );
	}

	/**
	 * Ability name of an exposed MCP tool, e.g. wps-ai/site-info for wps-ai-site-info.
	 *
	 * @since 0.1.0
	 * @param string $tool MCP tool name.
	 * @return string|null The ability name, or null for an unknown tool.
	 */
	public function ability_name( string $tool ): ?string {
		$abilities = $this->abilities();
		return isset( $abilities[ $tool ] ) ? $abilities[ $tool ]->get_name() : null;
	}

	/**
	 * Every exposed MCP tool with its ability name, worked out once, for screens and checks that look
	 * up many abilities (Health, Permissions). Left-out and clashing abilities are not in it.
	 *
	 * @since NEXT
	 * @return array<string, string> MCP tool name => ability name, e.g. wps-ai-site-info => wps-ai/site-info.
	 */
	public function exposed(): array {
		return array_map(
			static function ( \WP_Ability $ability ): string {
				return $ability->get_name();
			},
			$this->abilities()
		);
	}

	/**
	 * Exposed abilities by MCP tool name: every wps-ai/* ability, the valid abilities of the WPSwings
	 * plugin integrations that were kept (section 28), and the names from wps_ai_exposed_abilities.
	 *
	 * @since 0.1.0
	 * @return array<string, \WP_Ability>
	 */
	protected function abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}

		/**
		 * Filters the names of other plugins' abilities exposed as MCP tools.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $names Ability names, e.g. "my-plugin/do-thing". Default empty.
		 */
		$exposed = (array) apply_filters( 'wps_ai_exposed_abilities', array() );

		// Tool name => the abilities that map to it. Names such as "wpswings-a-b/c" and "wpswings-a/b-c" both
		// become "wpswings-a-b-c" once "/" is replaced.
		$claims         = array();
		$this->left_out = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 1 === preg_match( self::INTEGRATION_PATTERN, $name, $match ) ) {
				// An integration's tool is exposed only when its integration was kept and its meta is valid,
				// also when another plugin lists it in wps_ai_exposed_abilities.
				$problem = $this->integration_problem( $ability, $match[1] );
				if ( '' !== $problem ) {
					$this->left_out[ $name ] = $problem;
					continue;
				}
			} elseif ( 0 !== strpos( $name, self::PREFIX ) && ! in_array( $name, $exposed, true ) ) {
				continue;
			}
			// MCP tool input is always a JSON object.
			$schema = $ability->get_input_schema();
			if ( ! empty( $schema ) && ( ! isset( $schema['type'] ) || 'object' !== $schema['type'] ) ) {
				continue;
			}
			$claims[ str_replace( '/', '-', $name ) ][ $name ] = $ability;
		}

		$map           = array();
		$this->clashes = array();
		foreach ( $claims as $tool => $abilities ) {
			if ( 1 === count( $abilities ) ) {
				$map[ $tool ] = reset( $abilities );
				continue;
			}
			$this->clashes[ $tool ] = array_map( 'strval', array_keys( $abilities ) );

			// A name clash is never settled by load order: this plugin's own ability keeps the name, and
			// when none of the claimants is ours, none of them is exposed.
			$own = array_filter(
				array_keys( $abilities ),
				static function ( $name ) {
					return 0 === strpos( (string) $name, self::PREFIX );
				}
			);
			if ( 1 === count( $own ) ) {
				$map[ $tool ] = $abilities[ reset( $own ) ];
			}
		}
		return $map;
	}

	/**
	 * Abilities left out because their MCP tool names clash, for Health (section 28).
	 *
	 * @since 0.1.0
	 * @return array<string, string[]> Tool name => the ability names that map to it.
	 */
	public function clashes(): array {
		$this->abilities();
		return $this->clashes;
	}

	/**
	 * Integration abilities left out because their name, integration or meta is not valid, for Health
	 * (section 28).
	 *
	 * @since NEXT
	 * @return array<string, string> Ability name => why it was left out, for people.
	 */
	public function left_out(): array {
		$this->abilities();
		return $this->left_out;
	}

	/**
	 * Why an integration's ability cannot be exposed, or '' when it can (section 28).
	 *
	 * @since NEXT
	 * @param \WP_Ability $ability     The ability.
	 * @param string      $integration Integration id from its name.
	 */
	private function integration_problem( \WP_Ability $ability, string $integration ): string {
		$declared = Registry::get( $integration );
		if ( null === $declared ) {
			/* translators: %s: integration id, e.g. points. */
			return sprintf( __( 'no active integration has the id "%s".', 'wpswings-ai-connect' ), $integration );
		}
		$name = $ability->get_name();
		if ( strlen( $name ) > self::INTEGRATION_NAME_MAX || 1 !== preg_match( '#^wpswings-[a-z0-9]+/[a-z][a-z0-9]*(?:-[a-z0-9]+)+$#', $name ) ) {
			/* translators: %d: most characters in a name. */
			return sprintf( __( 'the name must be wpswings-<id>/<object>-<verb>, in lower-case letters and digits, at most %d characters.', 'wpswings-ai-connect' ), self::INTEGRATION_NAME_MAX );
		}

		$meta    = $ability->get_meta();
		$invalid = array();
		$hints   = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
		foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $hint ) {
			if ( ! isset( $hints[ $hint ] ) || ! is_bool( $hints[ $hint ] ) ) {
				$invalid[] = 'annotations.' . $hint;
			}
		}
		if ( false !== ( $meta['show_in_rest'] ?? null ) ) {
			$invalid[] = 'show_in_rest';
		}
		$group = $meta[ AbstractAbility::META_GROUP ] ?? null;
		if ( ! is_string( $group ) || ! isset( $declared['groups'][ $group ] ) ) {
			$invalid[] = AbstractAbility::META_GROUP;
		}
		if ( ! in_array( $meta[ AbstractAbility::META_SCOPE ] ?? null, self::INTEGRATION_SCOPES, true ) ) {
			$invalid[] = AbstractAbility::META_SCOPE;
		}
		$capability = $meta[ AbstractAbility::META_CAPABILITY ] ?? null;
		if ( ! is_string( $capability ) || '' === $capability ) {
			$invalid[] = AbstractAbility::META_CAPABILITY;
		}
		if ( ! is_bool( $meta[ AbstractAbility::META_OPEN_WORLD ] ?? null ) ) {
			$invalid[] = AbstractAbility::META_OPEN_WORLD;
		}
		if ( array_key_exists( AbstractAbility::META_REQUIRES_APPROVAL, $meta ) && ! is_bool( $meta[ AbstractAbility::META_REQUIRES_APPROVAL ] ) ) {
			$invalid[] = AbstractAbility::META_REQUIRES_APPROVAL;
		}
		if ( ! empty( $invalid ) ) {
			/* translators: %s: comma-separated meta keys. */
			return sprintf( __( 'missing or invalid meta: %s.', 'wpswings-ai-connect' ), implode( ', ', $invalid ) );
		}
		return '';
	}

	/**
	 * Group, scope and capability checks from the ability's meta.
	 *
	 * Other plugins' abilities have no group or capability meta: they need wps.read when
	 * annotated read-only, else wps.write, and their own permission callback runs at call time.
	 *
	 * @since 0.1.0
	 * @param \WP_Ability $ability The ability.
	 * @param Context     $context The caller.
	 * @return true|\WP_Error
	 */
	protected function gate( \WP_Ability $ability, Context $context ) {
		$meta       = $ability->get_meta();
		$group      = isset( $meta[ AbstractAbility::META_GROUP ] ) && is_string( $meta[ AbstractAbility::META_GROUP ] ) ? $meta[ AbstractAbility::META_GROUP ] : '';
		$capability = isset( $meta[ AbstractAbility::META_CAPABILITY ] ) && is_string( $meta[ AbstractAbility::META_CAPABILITY ] ) ? $meta[ AbstractAbility::META_CAPABILITY ] : null;
		if ( isset( $meta[ AbstractAbility::META_SCOPE ] ) && is_string( $meta[ AbstractAbility::META_SCOPE ] ) ) {
			$scope = $meta[ AbstractAbility::META_SCOPE ];
		} else {
			$scope = ! empty( $meta['annotations']['readonly'] ) ? 'wps.read' : 'wps.write';
		}
		return AbstractAbility::gate( $group, $scope, $capability, $context );
	}

	/**
	 * MCP tool definition.
	 *
	 * @since 0.1.0
	 * @param string      $tool    MCP tool name.
	 * @param \WP_Ability $ability The ability.
	 * @return array<string, mixed>
	 */
	protected function definition( string $tool, \WP_Ability $ability ): array {
		$input = $ability->get_input_schema();
		if ( empty( $input ) ) {
			$input = array(
				'type'       => 'object',
				'properties' => array(),
			);
		}

		$definition = array(
			'name'        => $tool,
			'title'       => $ability->get_label(),
			'description' => $ability->get_description(),
			'inputSchema' => self::schema( $input ),
		);

		$output = $ability->get_output_schema();
		if ( isset( $output['type'] ) && 'object' === $output['type'] ) {
			$definition['outputSchema'] = self::schema( $output );
		}

		$annotations = $this->annotations( $ability->get_meta() );
		if ( ! empty( $annotations ) ) {
			$definition['annotations'] = $annotations;
		}
		return $definition;
	}

	/**
	 * MCP annotations from meta.annotations and meta.wps_ai_open_world. Unset hints are left out.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $meta Ability meta.
	 * @return array<string, bool>
	 */
	protected function annotations( array $meta ): array {
		$source = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
		$map    = array(
			'readonly'    => 'readOnlyHint',
			'destructive' => 'destructiveHint',
			'idempotent'  => 'idempotentHint',
		);
		$hints  = array();
		foreach ( $map as $key => $hint ) {
			if ( isset( $source[ $key ] ) && is_bool( $source[ $key ] ) ) {
				$hints[ $hint ] = $source[ $key ];
			}
		}
		if ( isset( $meta[ AbstractAbility::META_OPEN_WORLD ] ) && is_bool( $meta[ AbstractAbility::META_OPEN_WORLD ] ) ) {
			$hints['openWorldHint'] = $meta[ AbstractAbility::META_OPEN_WORLD ];
		}
		return $hints;
	}

	/**
	 * A JSON Schema with empty "properties" encoded as {} instead of [].
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $schema JSON Schema.
	 * @return array<string, mixed>
	 */
	protected static function schema( array $schema ): array {
		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			if ( empty( $schema['properties'] ) ) {
				$schema['properties'] = new \stdClass();
			} else {
				foreach ( $schema['properties'] as $key => $property ) {
					if ( is_array( $property ) ) {
						$schema['properties'][ $key ] = self::schema( $property );
					}
				}
			}
		}
		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			$schema['items'] = self::schema( $schema['items'] );
		}
		return $schema;
	}
}
