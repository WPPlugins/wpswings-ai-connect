<?php
/**
 * Table wps_ai_tokens (docs/ARCHITECTURE.md, section 7.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth access and refresh tokens, stored as SHA-256 hashes.
 *
 * @since 0.1.0
 */
final class Tokens extends AbstractTable {

	/**
	 * Unprefixed name.
	 *
	 * @since 0.1.0
	 */
	public function name(): string {
		return 'wps_ai_tokens';
	}

	/**
	 * Column and index lines for dbDelta.
	 *
	 * @since 0.1.0
	 */
	protected function columns(): string {
		return "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
			. "  token_hash char(64) NOT NULL,\n"
			. "  type varchar(10) NOT NULL,\n"
			. "  client_id varchar(255) NOT NULL,\n"
			. "  user_id bigint(20) unsigned NOT NULL,\n"
			. "  scopes varchar(100) NOT NULL,\n"
			. "  resource varchar(255) NOT NULL,\n"
			. "  family_id char(32) NOT NULL,\n"
			. "  expires_at datetime NOT NULL,\n"
			. "  revoked_at datetime NULL,\n"
			. "  created_at datetime NOT NULL,\n"
			. "  last_used_at datetime NULL,\n"
			. "  PRIMARY KEY  (id),\n"
			. "  UNIQUE KEY token_hash (token_hash),\n"
			. "  KEY user_client (user_id,client_id(191)),\n"
			. "  KEY family_id (family_id),\n"
			. '  KEY expires_at (expires_at)';
	}
}
