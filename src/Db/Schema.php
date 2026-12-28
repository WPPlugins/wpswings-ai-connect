<?php
/**
 * Table registry: finds every table class and keeps the database schema in step with it.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db;

use WPSwings\AIConnect\Db\Tables\AbstractTable;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades tables with dbDelta() whenever their definitions change.
 *
 * @since 0.1.0
 */
final class Schema {

	/**
	 * Option holding the hash of the installed schema.
	 *
	 * @since 0.1.0
	 */
	const VERSION_OPTION = 'wps_ai_db_version';

	/**
	 * Transient set while an upgrade runs, so two first requests don't both run it.
	 *
	 * @since 0.1.0
	 */
	const LOCK = 'wps_ai_db_upgrading';

	/**
	 * Every table: the concrete classes in src/Db/Tables/ plus any added by filter, sorted by name.
	 *
	 * @since 0.1.0
	 * @return AbstractTable[]
	 */
	public static function tables(): array {
		$tables = array();
		$files  = glob( __DIR__ . '/Tables/*.php' );
		foreach ( $files ? $files : array() as $file ) {
			if ( 'AbstractTable.php' === basename( $file ) ) {
				continue;
			}
			$class_name = __NAMESPACE__ . '\\Tables\\' . basename( $file, '.php' );
			if ( ! class_exists( $class_name ) || ! is_subclass_of( $class_name, AbstractTable::class ) ) {
				continue;
			}
			if ( ( new \ReflectionClass( $class_name ) )->isAbstract() ) {
				continue;
			}
			$tables[] = new $class_name();
		}

		/**
		 * Filters the plugin's tables. Tests and add-ons register extra table classes here.
		 *
		 * Add the filter when the add-on's main file loads, not in a plugins_loaded callback:
		 * the upgrade check runs at plugins_loaded priority 5.
		 *
		 * @since 0.1.0
		 * @param AbstractTable[] $tables Table instances.
		 */
		$filtered = apply_filters( 'wps_ai_db_tables', $tables );
		$tables   = array_values(
			array_filter(
				is_array( $filtered ) ? $filtered : array(),
				static function ( $table ) {
					return $table instanceof AbstractTable;
				}
			)
		);

		usort(
			$tables,
			static function ( AbstractTable $a, AbstractTable $b ) {
				return strcmp( $a->name(), $b->name() );
			}
		);
		return $tables;
	}

	/**
	 * Hash of every table definition.
	 *
	 * @since 0.1.0
	 */
	public static function hash(): string {
		$sql = array();
		foreach ( self::tables() as $table ) {
			$sql[] = $table->create_sql();
		}
		return md5( implode( "\n", $sql ) );
	}

	/**
	 * Install or upgrade the tables when their definitions changed since the last install.
	 *
	 * @since 0.1.0
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::VERSION_OPTION ) === self::hash() || get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );
		self::install();
		delete_transient( self::LOCK );
	}

	/**
	 * Create or upgrade every table. The schema hash is stored only when every table succeeded,
	 * so a failed upgrade is retried on the next request.
	 *
	 * @since 0.1.0
	 * @return bool Whether every table installed without a database error.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$ok = true;
		foreach ( self::tables() as $table ) {
			$wpdb->last_error = '';
			dbDelta( $table->create_sql() );
			if ( '' !== self::last_db_error() ) {
				$ok = false;
			}
		}
		if ( $ok ) {
			update_option( self::VERSION_OPTION, self::hash(), true );
		}
		return $ok;
	}

	/**
	 * The database error from the last query, or ''.
	 *
	 * @since 0.1.0
	 */
	private static function last_db_error(): string {
		global $wpdb;
		return (string) $wpdb->last_error;
	}
}
