<?php
/**
 * The WPSwings plugins that declared an integration.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Integrations;

use WPSwings\AIConnect\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the `wps_ai_integrations` declarations and keeps the valid ones (docs/ARCHITECTURE.md,
 * section 28). An invalid declaration skips the whole integration; the reason is kept for the
 * Health check.
 *
 * @since NEXT
 */
final class Registry {

	/**
	 * An integration id: lower-case letters and digits, no hyphen, 2 to 20 characters.
	 */
	const ID_PATTERN = '/^[a-z][a-z0-9]{1,19}$/';

	/**
	 * The word after `<id>-` in a group id.
	 */
	const GROUP_WORD_PATTERN = '/^[a-z0-9]{1,20}$/';

	/**
	 * At most this many tool groups per integration.
	 */
	const MAX_GROUPS = 3;

	/**
	 * Why an integration was skipped.
	 */
	const INVALID_ID      = 'invalid_id';
	const RESERVED_ID     = 'reserved_id';
	const INVALID_ENTRY   = 'invalid_entry';
	const INVALID_NAME    = 'invalid_name';
	const INVALID_VERSION = 'invalid_version';
	const UNSUPPORTED_API = 'unsupported_api';
	const INVALID_GROUPS  = 'invalid_groups';

	/**
	 * Kept integrations by id, once collected.
	 *
	 * @var array<string, array{name: string, version: string, requires: string, groups: array<string, string>}>|null
	 */
	private static $kept = null;

	/**
	 * Whether the list was collected after every wps_ai_loaded callback had finished, so it is complete.
	 *
	 * @var bool
	 */
	private static $complete = false;

	/**
	 * Skipped integrations by id (or the raw key as text), with the reason code.
	 *
	 * @var array<string, string>
	 */
	private static $skipped = array();

	/**
	 * The integrations that were kept, by id.
	 *
	 * @since NEXT
	 * @return array<string, array{name: string, version: string, requires: string, groups: array<string, string>}>
	 */
	public static function all(): array {
		// A wps_ai_integrations callback that asks for the list gets what is there, not an endless loop.
		if ( self::$complete || doing_filter( 'wps_ai_integrations' ) ) {
			return (array) self::$kept;
		}
		// Until every wps_ai_loaded callback has finished, an integration may still add its filter: collect again next time.
		self::collect();
		self::$complete = did_action( 'wps_ai_loaded' ) && ! doing_action( 'wps_ai_loaded' );
		return (array) self::$kept;
	}

	/**
	 * One kept integration, or null.
	 *
	 * @since NEXT
	 * @param string $id Integration id.
	 * @return array{name: string, version: string, requires: string, groups: array<string, string>}|null
	 */
	public static function get( string $id ): ?array {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	/**
	 * The skipped integrations: id (or the declared key) => reason code (the class constants).
	 *
	 * @since NEXT
	 * @return array<string, string>
	 */
	public static function skipped(): array {
		self::all();
		return self::$skipped;
	}

	/**
	 * The integration that declared a tool group, or null for groups of this plugin and unknown ones.
	 *
	 * @since NEXT
	 * @param string $group Group id.
	 */
	public static function group_owner( string $group ): ?string {
		foreach ( self::all() as $id => $integration ) {
			if ( isset( $integration['groups'][ $group ] ) ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Forget the collected list, so the next call collects again (tests, and a late declaration).
	 *
	 * @since NEXT
	 */
	public static function reset(): void {
		self::$kept     = null;
		self::$complete = false;
		self::$skipped  = array();
	}

	/**
	 * The Integration API version this plugin speaks, `<major>.<minor>`.
	 *
	 * @since NEXT
	 */
	public static function api_version(): string {
		return defined( 'WPS_AI_INTEGRATION_API' ) ? (string) constant( 'WPS_AI_INTEGRATION_API' ) : Api::VERSION;
	}

	/**
	 * Run the filter and check every entry.
	 */
	private static function collect(): void {
		self::$kept    = array();
		self::$skipped = array();

		/**
		 * The integrations of WPSwings plugins (section 28), keyed by integration id.
		 *
		 * @since NEXT
		 * @param array<string, array<string, mixed>> $integrations Declarations.
		 */
		$declared = apply_filters( 'wps_ai_integrations', array() ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceVersionComment -- NEXT becomes the version at release, as for all new code.
		if ( ! is_array( $declared ) ) {
			return;
		}
		foreach ( $declared as $id => $entry ) {
			$reason = self::problem( $id, $entry );
			if ( null !== $reason ) {
				self::$skipped[ (string) $id ] = $reason;
				continue;
			}
			self::$kept[ (string) $id ] = array(
				'name'     => sanitize_text_field( $entry['name'] ),
				'version'  => sanitize_text_field( $entry['version'] ),
				'requires' => $entry['requires'],
				'groups'   => array_map( 'sanitize_text_field', $entry['groups'] ),
			);
		}
	}

	/**
	 * Why one declaration cannot be kept, or null when it can.
	 *
	 * @param int|string $id    Array key.
	 * @param mixed      $entry Declaration.
	 * @return string|null Reason code.
	 */
	private static function problem( $id, $entry ): ?string {
		if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			return self::INVALID_ID;
		}
		// This plugin's own group ids cannot be taken: the integration id is also a group id.
		if ( in_array( $id, Settings::TOOL_GROUPS, true ) ) {
			return self::RESERVED_ID;
		}
		if ( ! is_array( $entry ) ) {
			return self::INVALID_ENTRY;
		}
		if ( ! self::filled( $entry['name'] ?? null ) ) {
			return self::INVALID_NAME;
		}
		if ( ! self::filled( $entry['version'] ?? null ) ) {
			return self::INVALID_VERSION;
		}
		if ( ! self::supported( $entry['requires'] ?? null ) ) {
			return self::UNSUPPORTED_API;
		}
		if ( ! self::valid_groups( $id, $entry['groups'] ?? null ) ) {
			return self::INVALID_GROUPS;
		}
		return null;
	}

	/**
	 * Whether a value is a string with visible text.
	 *
	 * @param mixed $value Value.
	 */
	private static function filled( $value ): bool {
		return is_string( $value ) && '' !== trim( sanitize_text_field( $value ) );
	}

	/**
	 * Whether an integration written for API `requires` works with ours: same major version, and a
	 * minor version not higher than ours.
	 *
	 * @param mixed $requires Declared version.
	 */
	private static function supported( $requires ): bool {
		if ( ! is_string( $requires ) || 1 !== preg_match( '/^(\d+)\.(\d+)$/', $requires, $theirs ) ) {
			return false;
		}
		preg_match( '/^(\d+)\.(\d+)/', self::api_version(), $ours );
		if ( count( $ours ) < 3 ) {
			return false;
		}
		return (int) $theirs[1] === (int) $ours[1] && (int) $theirs[2] <= (int) $ours[2];
	}

	/**
	 * Whether the groups are 1 to 3 ids of the form `<id>` or `<id>-<word>`, each with a label.
	 *
	 * @param string $id     Integration id.
	 * @param mixed  $groups Declared groups.
	 */
	private static function valid_groups( string $id, $groups ): bool {
		if ( ! is_array( $groups ) || array() === $groups || count( $groups ) > self::MAX_GROUPS ) {
			return false;
		}
		foreach ( $groups as $group => $label ) {
			if ( ! is_string( $group ) || ! self::filled( $label ) ) {
				return false;
			}
			if ( $group === $id ) {
				continue;
			}
			$prefix = $id . '-';
			if ( 0 !== strpos( $group, $prefix ) || 1 !== preg_match( self::GROUP_WORD_PATTERN, substr( $group, strlen( $prefix ) ) ) ) {
				return false;
			}
		}
		return true;
	}
}
