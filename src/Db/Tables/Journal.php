<?php
/**
 * Table wps_ai_journal.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * One row per write tool call that changed something, with before and after snapshots
 * (docs/ARCHITECTURE.md, sections 7.2 and 17).
 *
 * @since 0.1.0
 */
final class Journal extends AbstractTable {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps_ai_journal';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function columns(): string {
		return 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
entry_id char(36) NOT NULL,
created_at datetime NOT NULL,
user_id bigint(20) unsigned NOT NULL,
client_id varchar(255) NOT NULL DEFAULT \'\',
auth_method varchar(20) NOT NULL,
tool varchar(100) NOT NULL,
summary varchar(255) NOT NULL DEFAULT \'\',
object_type varchar(20) NOT NULL,
object_id bigint(20) unsigned NOT NULL,
changes longtext NOT NULL,
status varchar(20) NOT NULL,
undone_by bigint(20) unsigned NOT NULL DEFAULT 0,
undone_at datetime NULL,
request_id char(36) NOT NULL DEFAULT \'\',
needed_approval tinyint(1) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY entry_id (entry_id),
KEY created_at (created_at),
KEY user_id (user_id),
KEY object (object_type,object_id),
KEY status (status),
KEY request_id (request_id)';
	}
}
