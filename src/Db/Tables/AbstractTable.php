<?php
/**
 * Base class for every plugin table (docs/ARCHITECTURE.md, section 7.1).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * One subclass per table in src/Db/Tables/; Db\Schema finds it by file name.
 *
 * @since 0.1.0
 */
abstract class AbstractTable {

	/**
	 * Unprefixed name, e.g. 'wps_ai_tokens'.
	 *
	 * @since 0.1.0
	 */
	abstract public function name(): string;

	/**
	 * Column and index lines for dbDelta, without CREATE TABLE and charset.
	 *
	 * @since 0.1.0
	 */
	abstract protected function columns(): string;

	/**
	 * Full table name with $wpdb->prefix.
	 *
	 * @since 0.1.0
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . $this->name();
	}

	/**
	 * Complete CREATE TABLE statement for dbDelta().
	 *
	 * @since 0.1.0
	 */
	public function create_sql(): string {
		global $wpdb;
		return "CREATE TABLE {$this->table()} (\n{$this->columns()}\n) {$wpdb->get_charset_collate()};";
	}
}
