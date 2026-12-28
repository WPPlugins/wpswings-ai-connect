<?php
/**
 * Table wps_ai_oauth_clients (docs/ARCHITECTURE.md, section 7.2).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Db\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth clients: cached Client ID Metadata Documents and Dynamic Client Registrations.
 *
 * @since 0.1.0
 */
final class OAuthClients extends AbstractTable {

	/**
	 * Unprefixed name.
	 *
	 * @since 0.1.0
	 */
	public function name(): string {
		return 'wps_ai_oauth_clients';
	}

	/**
	 * Column and index lines for dbDelta.
	 *
	 * @since 0.1.0
	 */
	protected function columns(): string {
		return "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
			. "  client_id varchar(255) NOT NULL,\n"
			. "  client_name varchar(200) NOT NULL DEFAULT '',\n"
			. "  client_uri varchar(255) NOT NULL DEFAULT '',\n"
			. "  logo_uri varchar(255) NOT NULL DEFAULT '',\n"
			. "  redirect_uris longtext NOT NULL,\n"
			. "  source varchar(10) NOT NULL,\n"
			. "  metadata longtext NULL,\n"
			. "  metadata_expires_at datetime NULL,\n"
			. "  created_at datetime NOT NULL,\n"
			. "  last_used_at datetime NULL,\n"
			. "  PRIMARY KEY  (id),\n"
			. '  UNIQUE KEY client_id (client_id(191))';
	}
}
