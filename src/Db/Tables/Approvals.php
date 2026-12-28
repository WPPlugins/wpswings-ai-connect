<?php
/**
 * Table wps_ai_approvals.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Tool calls waiting for, or decided by, an administrator (docs/ARCHITECTURE.md, sections 7.2 and 16).
 *
 * @since 0.1.0
 */
final class Approvals extends AbstractTable {

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps_ai_approvals';
	}

	/**
	 * {@inheritdoc}
	 */
	protected function columns(): string {
		return 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
job_id char(36) NOT NULL,
created_at datetime NOT NULL,
expires_at datetime NOT NULL,
user_id bigint(20) unsigned NOT NULL,
client_id varchar(255) NOT NULL DEFAULT \'\',
auth_method varchar(20) NOT NULL,
credential varchar(36) NOT NULL DEFAULT \'\',
scopes varchar(100) NOT NULL DEFAULT \'\',
tool varchar(100) NOT NULL,
input longtext NOT NULL,
summary varchar(255) NOT NULL DEFAULT \'\',
status varchar(20) NOT NULL,
fingerprint varchar(64) NOT NULL DEFAULT \'\',
decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
decided_at datetime NULL,
result longtext NULL,
PRIMARY KEY  (id),
UNIQUE KEY job_id (job_id),
KEY created_at (created_at),
KEY expires_at (expires_at),
KEY user_id (user_id),
KEY status (status)';
	}
}
