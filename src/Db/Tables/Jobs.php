<?php
/**
 * Table wps_ai_jobs.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Bulk jobs: one row per job, with its items and progress (docs/ARCHITECTURE.md, sections 7.2 and 18).
 *
 * @since 0.1.0
 */
final class Jobs extends AbstractTable {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps_ai_jobs';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function columns(): string {
		return 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
job_id char(36) NOT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
finished_at datetime NULL,
user_id bigint(20) unsigned NOT NULL,
client_id varchar(255) NOT NULL DEFAULT \'\',
auth_method varchar(20) NOT NULL,
credential varchar(36) NOT NULL DEFAULT \'\',
scopes varchar(100) NOT NULL DEFAULT \'\',
tool varchar(100) NOT NULL,
summary varchar(255) NOT NULL DEFAULT \'\',
input longtext NOT NULL,
items longtext NOT NULL,
total int(10) unsigned NOT NULL,
processed int(10) unsigned NOT NULL DEFAULT 0,
succeeded int(10) unsigned NOT NULL DEFAULT 0,
failed int(10) unsigned NOT NULL DEFAULT 0,
results longtext NULL,
target longtext NULL,
error longtext NULL,
status varchar(20) NOT NULL,
locked_until datetime NULL,
attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
request_id char(36) NOT NULL DEFAULT \'\',
needed_approval tinyint(1) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY job_id (job_id),
KEY updated_at (updated_at),
KEY user_id (user_id),
KEY status (status)';
	}
}
