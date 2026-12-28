<?php
/**
 * Table wps_ai_auth_codes (docs/ARCHITECTURE.md, section 7.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Authorization codes: hashed, single-use, 60 seconds.
 *
 * @since 0.1.0
 */
final class AuthCodes extends AbstractTable {

	/**
	 * Unprefixed name.
	 *
	 * @since 0.1.0
	 */
	public function name(): string {
		return 'wps_ai_auth_codes';
	}

	/**
	 * Column and index lines for dbDelta.
	 *
	 * @since 0.1.0
	 */
	protected function columns(): string {
		return "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
			. "  code_hash char(64) NOT NULL,\n"
			. "  client_id varchar(255) NOT NULL,\n"
			. "  user_id bigint(20) unsigned NOT NULL,\n"
			. "  redirect_uri text NOT NULL,\n"
			. "  scopes varchar(100) NOT NULL,\n"
			. "  resource varchar(255) NOT NULL,\n"
			. "  code_challenge varchar(128) NOT NULL,\n"
			. "  expires_at datetime NOT NULL,\n"
			. "  used_at datetime NULL,\n"
			. "  family_id char(32) NULL,\n"
			. "  PRIMARY KEY  (id),\n"
			. "  UNIQUE KEY code_hash (code_hash),\n"
			. '  KEY expires_at (expires_at)';
	}
}
