<?php
/**
 * Table wps_ai_activity.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * One row per tool call (docs/ARCHITECTURE.md, sections 6 and 7.2).
 *
 * @since 0.1.0
 */
final class Activity extends AbstractTable {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps_ai_activity';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function columns(): string {
		return 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
created_at datetime NOT NULL,
user_id bigint(20) unsigned NOT NULL,
client_id varchar(255) NOT NULL DEFAULT \'\',
auth_method varchar(20) NOT NULL,
tool varchar(100) NOT NULL,
summary varchar(255) NOT NULL DEFAULT \'\',
status varchar(20) NOT NULL,
duration_ms int(10) unsigned NOT NULL DEFAULT 0,
request_id char(36) NOT NULL,
PRIMARY KEY  (id),
KEY created_at (created_at),
KEY user_id (user_id),
KEY tool (tool),
KEY status (status)';
	}
}
