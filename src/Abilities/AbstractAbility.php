<?php
/**
 * Base class for every wps-ai/* ability.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities;

use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Safety\Approvals;
use WPSwings\AIConnect\Core\Services;
use WPSwings\AIConnect\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One WordPress ability exposed as an MCP tool (docs/ARCHITECTURE.md, section 10).
 *
 * @since 0.1.0
 */
abstract class AbstractAbility {

	/**
	 * Ability meta key: tool group.
	 */
	const META_GROUP = 'wps_ai_group';

	/**
	 * Ability meta key: required scope.
	 */
	const META_SCOPE = 'wps_ai_scope';

	/**
	 * Ability meta key: general capability, or null.
	 */
	const META_CAPABILITY = 'wps_ai_capability';

	/**
	 * Ability meta key: whether the ability fetches remote URLs.
	 */
	const META_OPEN_WORLD = 'wps_ai_open_world';

	/**
	 * Meta key: true when every call waits for an administrator's approval (section 16).
	 *
	 * @since 0.1.0
	 */
	const META_REQUIRES_APPROVAL = 'wps_ai_requires_approval';

	/**
	 * Meta key: names of abilities whose approval rule also applies to this one (section 16).
	 *
	 * @since 0.1.0
	 */
	const META_APPROVAL_AS = 'wps_ai_approval_as';

	/**
	 * Meta key: true when some calls wait for approval depending on their input (section 16).
	 *
	 * @since 0.1.0
	 */
	const META_APPROVAL_BY_INPUT = 'wps_ai_approval_by_input';

	/**
	 * Group that cannot be switched off.
	 */
	const ALWAYS_ON_GROUP = 'site';

	/**
	 * Registered abilities by name.
	 *
	 * @var array<string, AbstractAbility>
	 */
	private static $instances = array();

	/**
	 * Ability name, `wps-ai/<group>-<verb>`.
	 *
	 * @since 0.1.0
	 * @return lowercase-string&non-falsy-string
	 */
	abstract public function name(): string;

	/**
	 * Tool group id (section 10.4).
	 *
	 * @since 0.1.0
	 */
	abstract public function group(): string;

	/**
	 * Translated label.
	 *
	 * @since 0.1.0
	 */
	abstract public function label(): string;

	/**
	 * Translated description written for the AI, at most 3 sentences.
	 *
	 * @since 0.1.0
	 */
	abstract public function description(): string;

	/**
	 * JSON Schema of the input.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	abstract public function input_schema(): array;

	/**
	 * JSON Schema of the output.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	abstract public function output_schema(): array;

	/**
	 * Required scope: wps.read, wps.write or wps.admin.
	 *
	 * @since 0.1.0
	 */
	abstract public function scope(): string;

	/**
	 * General capability, or null. Per-object checks happen in execute().
	 *
	 * @since 0.1.0
	 */
	abstract public function capability(): ?string;

	/**
	 * Behaviour hints: readonly, destructive, idempotent.
	 *
	 * @since 0.1.0
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	abstract public function annotations(): array;

	/**
	 * Run the ability as the current user.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input Input matching input_schema().
	 * @return array<string, mixed>|\WP_Error Output matching output_schema().
	 */
	abstract public function execute( array $input );

	/**
	 * Whether every call waits for an administrator's approval in wp-admin (section 16).
	 * Abilities for role changes, user creation, plugin and theme changes, permalink changes
	 * and refunds return true.
	 *
	 * @since 0.1.0
	 */
	public function requires_approval(): bool {
		return false;
	}

	/**
	 * Whether some calls wait for approval depending on their input (section 16). Abilities that
	 * return true decide per call in requires_approval_for().
	 *
	 * @since 0.1.0
	 */
	public function approval_by_input(): bool {
		return false;
	}

	/**
	 * Whether this call waits for approval because of its input (section 16), e.g. content-save
	 * scheduling a post. Only asked when approval_by_input() is true.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function requires_approval_for( array $input ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- abilities that override it use the input.
		return false;
	}

	/**
	 * What the administrator is asked to approve for this call (section 16), e.g. a refund's amount
	 * and reason. '' (the default) stores the ability's label. Only asked for calls that need approval.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_summary( array $input ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- abilities that override it use the input.
		return '';
	}

	/**
	 * Whether approving this call needs someone other than the requester (section 16), e.g. when
	 * it grants an administrator-level role. Only asked for calls that need approval.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input.
	 */
	public function needs_second_approver( array $input ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- abilities that override it use the input.
		return false;
	}

	/**
	 * A registered wps-ai ability by name, for checks the Abilities API cannot express.
	 *
	 * @since 0.1.0
	 * @param string $name Ability name.
	 */
	public static function instance( string $name ): ?self {
		if ( isset( self::$instances[ $name ] ) ) {
			return self::$instances[ $name ];
		}
		// Core registers abilities lazily, so an early caller (an approval decision) finds none
		// registered yet. Build ours from the modules' lists instead of trusting that order.
		$classes = AbilitiesModule::abilities();
		if ( ( new \WPSwings\AIConnect\Woo\WooModule() )->should_load() ) {
			$classes = array_merge( $classes, \WPSwings\AIConnect\Woo\WooModule::abilities() );
		}
		foreach ( $classes as $class ) {
			$ability = new $class();
			if ( $ability->name() === $name ) {
				self::$instances[ $name ] = $ability;
				return $ability;
			}
		}
		return null;
	}

	/**
	 * Abilities whose approval rule also applies to this one, e.g. bulk-update to content-save: when a
	 * site makes content-save wait for approval, bulk-update waits too.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public function approval_as(): array {
		return array();
	}

	/**
	 * Whether the ability fetches remote URLs.
	 *
	 * @since 0.1.0
	 */
	public function open_world(): bool {
		return false;
	}

	/**
	 * Ability category slug.
	 *
	 * @since 0.1.0
	 */
	public function category(): string {
		return 'wps-ai-' . $this->group();
	}

	/**
	 * A fingerprint of what the call acts on, as it is now (section 16): stored with an approval
	 * request and compared when the request is approved, so a call whose item changed while it waited
	 * is refused instead of acting on something the administrator never saw. '' (the default): the
	 * call does not act on an existing item.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's validated input.
	 */
	public function approval_fingerprint( array $input ): string {
		unset( $input );
		return '';
	}

	/**
	 * Register with the Abilities API. Call on wp_abilities_api_init.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		self::$instances[ $this->name() ] = $this;
		wp_register_ability(
			$this->name(),
			array(
				'label'               => $this->label(),
				'description'         => $this->description(),
				'category'            => $this->category(),
				'input_schema'        => $this->input_schema(),
				'output_schema'       => $this->output_schema(),
				'execute_callback'    => array( $this, 'run' ),
				'permission_callback' => array( $this, 'permission' ),
				'meta'                => array(
					'annotations'                => $this->annotations(),
					// Tools run only through our MCP endpoint, where the rate limit, the activity log
					// and the Origin check apply, not through core's abilities REST routes (section 10.2).
					'show_in_rest'               => false,
					self::META_GROUP             => $this->group(),
					self::META_SCOPE             => $this->scope(),
					self::META_CAPABILITY        => $this->capability(),
					self::META_OPEN_WORLD        => $this->open_world(),
					self::META_REQUIRES_APPROVAL => $this->requires_approval(),
					self::META_APPROVAL_AS       => $this->approval_as(),
					self::META_APPROVAL_BY_INPUT => $this->approval_by_input(),
				),
			)
		);
	}

	/**
	 * Execute callback: core passes null when there is no input.
	 *
	 * @since 0.1.0
	 * @param mixed $input Input from core.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run( $input = null ) {
		$input   = is_array( $input ) ? $input : array();
		$refused = $this->approval_refusal( $input );
		if ( null !== $refused ) {
			return $refused;
		}
		$schema = $this->input_schema();
		if ( ! empty( $schema ) ) {
			// Core sanitizes input only from WordPress 7.2; the minimum is 7.0. Idempotent when core already did.
			$input = rest_sanitize_value_from_schema( $input, $schema, 'input' );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
		}
		return $this->execute( is_array( $input ) ? $input : array() );
	}

	/**
	 * Why a call must not run here: a tool that needs approval (its own flag or wps_ai_requires_approval)
	 * runs only when the tool bridge cleared it, i.e. through the MCP endpoint or an approved job. A call
	 * through core's Abilities REST route (wp-abilities/v1/.../run) would otherwise skip the approval.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $input The call's input (some calls need approval because of it).
	 */
	private function approval_refusal( array $input ): ?\WP_Error {
		if ( CallScope::is_cleared( $this->name() ) ) {
			return null;
		}
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $this->name() ) : null;
		$context = $this->context();
		if ( ! $ability instanceof \WP_Ability || null === $context || ! Approvals::required( $ability, $context, $input ) ) {
			return null;
		}
		return new \WP_Error(
			'wps_ai_forbidden',
			__( 'Permission denied: this tool needs an administrator\'s approval and can only be called through the WPSwings AI Connect MCP endpoint.', 'wpswings-ai-connect' ),
			array(
				'status' => 403,
				'fix'    => __( 'call it from your AI assistant through the MCP endpoint; it then waits for approval in wp-admin.', 'wpswings-ai-connect' ),
			)
		);
	}

	/**
	 * Permission callback: Context, tool group, scope, then capability.
	 *
	 * @since 0.1.0
	 * @param mixed $input Input from core (unused; per-object checks happen in execute()).
	 * @return true|\WP_Error
	 */
	public function permission( $input = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- core passes the input.
		return self::gate( $this->group(), $this->scope(), $this->capability(), $this->context() );
	}

	/**
	 * The checks shared by permission() and the tool bridge's list.
	 *
	 * @since 0.1.0
	 * @param string       $group      Tool group id; '' for none.
	 * @param string       $scope      Required scope.
	 * @param string|null  $capability General capability, or null.
	 * @param Context|null $context    The caller.
	 * @return true|\WP_Error
	 */
	public static function gate( string $group, string $scope, ?string $capability, ?Context $context ) {
		if ( null === $context ) {
			return self::forbidden(
				__( 'Permission denied: the request is not signed in.', 'wpswings-ai-connect' ),
				__( 'connect with an Application Password or through OAuth.', 'wpswings-ai-connect' )
			);
		}
		if ( ! self::group_enabled( $group ) ) {
			return new \WP_Error(
				'wps_ai_tool_disabled',
				/* translators: %s: tool group id. */
				sprintf( __( 'This tool is switched off: the "%s" tool group is disabled on this site.', 'wpswings-ai-connect' ), $group ),
				array(
					'status' => 403,
					'fix'    => __( 'ask an administrator to switch the group on under WPSwings AI Connect, Permissions.', 'wpswings-ai-connect' ),
				)
			);
		}
		if ( ! $context->has_scope( $scope ) ) {
			return self::forbidden(
				/* translators: %s: scope, e.g. wps.write. */
				sprintf( __( 'Permission denied: this connection does not have the %s scope.', 'wpswings-ai-connect' ), $scope ),
				/* translators: %s: scope, e.g. wps.write. */
				sprintf( __( 'reconnect and grant the %s scope, or connect as a user whose role allows it.', 'wpswings-ai-connect' ), $scope )
			);
		}
		if ( null !== $capability && ! user_can( $context->user_id(), $capability ) ) {
			return self::forbidden(
				/* translators: %s: WordPress capability, e.g. edit_posts. */
				sprintf( __( 'Permission denied: your user does not have the %s capability.', 'wpswings-ai-connect' ), $capability ),
				__( 'ask an administrator, or connect as a user whose role has it.', 'wpswings-ai-connect' )
			);
		}
		return true;
	}

	/**
	 * Whether a tool group is switched on in the tool_groups setting.
	 *
	 * @since 0.1.0
	 * @param string $group Tool group id.
	 */
	public static function group_enabled( string $group ): bool {
		// Abilities from other plugins (wps_ai_exposed_abilities) have no group.
		if ( '' === $group || self::ALWAYS_ON_GROUP === $group ) {
			return true;
		}
		$groups = Settings::get( 'tool_groups' );
		// A group nobody has switched yet is on (section 10.4): an integration's group has no saved switch
		// until the site owner uses Permissions.
		if ( ! is_array( $groups ) || ! array_key_exists( $group, $groups ) ) {
			return true;
		}
		return ! empty( $groups[ $group ] );
	}

	/**
	 * The caller: the Context the tool bridge set, else the request's own authentication (REST, Adapter, chat).
	 *
	 * @since 0.1.0
	 */
	protected function context(): ?Context {
		$context = CallScope::get();
		if ( null !== $context ) {
			return $context;
		}
		return Services::authenticator()->authenticate( new \WP_REST_Request() );
	}

	/**
	 * Whether the caller's connection has a scope, e.g. wps.admin for emails.
	 *
	 * @since 0.1.0
	 * @param string $scope Scope.
	 */
	protected function caller_has_scope( string $scope ): bool {
		$context = $this->context();
		return null !== $context && $context->has_scope( $scope );
	}

	/**
	 * Store what this call changed in the undo journal (section 17).
	 *
	 * @since 0.1.0
	 * @param string                           $summary The call's summary.
	 * @param array<int, array<string, mixed>> $changes From Journal::change().
	 * @return string The undo_id, or '' when nothing changed.
	 */
	protected function journal( string $summary, array $changes ): string {
		return \WPSwings\AIConnect\Safety\Journal::record( $this->name(), $summary, $changes, $this->context() );
	}

	/**
	 * A wps_ai_forbidden error (section 10.7).
	 *
	 * @since 0.1.0
	 * @param string $message What is wrong.
	 * @param string $fix     How to fix it.
	 */
	protected static function forbidden( string $message, string $fix ): \WP_Error {
		return new \WP_Error(
			'wps_ai_forbidden',
			$message,
			array(
				'status' => 403,
				'fix'    => $fix,
			)
		);
	}
}
