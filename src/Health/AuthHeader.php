<?php
/**
 * Detects hosts that strip the Authorization header and adds the .htaccess fix (docs/ARCHITECTURE.md, section 8).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Authorization header check and the .htaccess block between our markers.
 *
 * Static, because the uninstaller calls remove_rule() without booting any module.
 *
 * @since 0.1.0
 */
final class AuthHeader {

	/**
	 * Option set to 1 when we added the block.
	 *
	 * @since 0.1.0
	 */
	const OPTION = 'wps_ai_htaccess_rule';

	/**
	 * Option set to 1 once the check after our activation reached a result. Cleared with the block on
	 * deactivation, so the next activation checks again and other plugins' activations do not.
	 *
	 * @since 0.1.0
	 */
	const CHECKED_OPTION = 'wps_ai_htaccess_checked';

	/**
	 * Option holding the time and the file's fingerprint when our block was written and taken out
	 * again because the site stopped answering. check() does not write again for RETRY_AFTER, and
	 * after that only once the file has changed: every attempt would break the site for a moment.
	 *
	 * @since 0.1.0
	 */
	const FAILED_OPTION = 'wps_ai_htaccess_failed';

	/**
	 * After an undone attempt, the check does not write again for this long, even if the file
	 * changed: core rewrites its own block on every permalink save (section 8, WAIC-87).
	 *
	 * @since NEXT
	 */
	const RETRY_AFTER = 7 * DAY_IN_SECONDS;

	/**
	 * Header value the loopback probe sends. The echo route treats only this value as received.
	 *
	 * @since 0.1.0
	 */
	const PROBE = 'Bearer wps-ai-probe';

	/**
	 * First line of our block.
	 *
	 * @since 0.1.0
	 */
	const BEGIN = '# BEGIN WPSwings AI Connect';

	/**
	 * Last line of our block.
	 *
	 * @since 0.1.0
	 */
	const END = '# END WPSwings AI Connect';

	/**
	 * Option holding the original file while our block may be in it. In the database, not next to
	 * .htaccess: a copy in the site root could be downloaded and show the server's configuration.
	 *
	 * @since NEXT
	 */
	const BACKUP_OPTION = 'wps_ai_htaccess_backup';

	/**
	 * Suffix of the copy version 0.1.0 left in the site root. Only read to move it into BACKUP_OPTION.
	 *
	 * @since 0.1.0
	 */
	const LEGACY_BACKUP_SUFFIX = '.wps-ai-backup';

	/**
	 * Ask our own echo route whether an Authorization header reaches PHP.
	 *
	 * @since 0.1.0
	 * @return bool|null True when stripped, false when it arrives, null when the loopback failed.
	 */
	public static function is_stripped(): ?bool {
		$response = wp_remote_post(
			rest_url( 'wps-ai/v1/health/auth-echo' ),
			array(
				'headers'   => array( 'Authorization' => self::PROBE ),
				'timeout'   => 5,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! array_key_exists( 'received', $body ) ) {
			return null;
		}
		return true !== $body['received'];
	}

	/**
	 * Run the check and add the block when the header is stripped and the file can be written.
	 *
	 * Called after activation and by the Health screen, never on every request. When an earlier write
	 * had to be undone, the file is left alone for RETRY_AFTER, and after that until it changes,
	 * unless $retry is true.
	 *
	 * @since 0.1.0
	 * @param bool $retry True when the administrator asked to try adding the block again.
	 * @return array{status: string, rule_added: bool, undone: bool, manual_fix: array<int, array<string, string>>}
	 *         status is pass, fixed, fail or unknown; undone is true when the block broke the site, now or
	 *         in an earlier attempt that is still being waited out; manual_fix is set only for fail.
	 */
	public static function check( bool $retry = false ): array {
		if ( $retry ) {
			delete_option( self::FAILED_OPTION );
		}
		self::move_legacy_backup();
		$stripped   = self::is_stripped();
		$rule_added = false;
		$undone     = false;

		if ( true === $stripped && self::failed_before() ) {
			$undone = true;
		} elseif ( true === $stripped ) {
			$change = self::apply_rule();
			if ( null !== $change ) {
				$rule_added = true;
				$stripped   = self::is_stripped();
				if ( null === $stripped && $change['changed'] ) {
					// The loopback worked before the write and fails after it: the server may reject our
					// directives with a 500 on every request, wp-admin included. Put the file back, and
					// report what the first request showed: the header is stripped.
					self::undo( $change );
					$rule_added = false;
					$undone     = true;
					$stripped   = true;
				}
			}
		}

		if ( null === $stripped ) {
			$status = 'unknown';
		} elseif ( $stripped ) {
			$status = 'fail';
		} else {
			$status = $rule_added ? 'fixed' : 'pass';
		}

		return array(
			'status'     => $status,
			'rule_added' => $rule_added,
			'undone'     => $undone,
			'manual_fix' => 'fail' === $status ? self::manual_fix( $undone ) : array(),
		);
	}

	/**
	 * Whether an automatic attempt must wait: our block was undone less than RETRY_AFTER ago, or
	 * it was undone on this file and the file has not changed since.
	 *
	 * @since 0.1.0
	 */
	private static function failed_before(): bool {
		$failed = get_option( self::FAILED_OPTION );
		if ( ! is_array( $failed ) || ! isset( $failed['hash'] ) ) {
			return false;
		}
		if ( isset( $failed['time'] ) && is_numeric( $failed['time'] ) ) {
			// A time ahead of the clock (the clock was set back) waits at most RETRY_AFTER too.
			$age = time() - (int) $failed['time'];
			if ( $age < self::RETRY_AFTER && $age > -self::RETRY_AFTER ) {
				return true;
			}
		}
		$hash = self::fingerprint();
		return null !== $hash && hash_equals( (string) $failed['hash'], $hash );
	}

	/**
	 * Fingerprint of the file as it is now: a hash of its content, or 'none' when it does not exist.
	 *
	 * @since 0.1.0
	 * @return string|null Null when the file exists but could not be read.
	 */
	private static function fingerprint(): ?string {
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			return 'none';
		}
		$content = self::read( $path );
		return null === $content ? null : hash( 'sha256', $content );
	}

	/**
	 * Path of the .htaccess file we manage.
	 *
	 * @since 0.1.0
	 */
	public static function path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		/**
		 * Filters the .htaccess path the Authorization fix writes to.
		 *
		 * @since 0.1.0
		 * @param string $path Absolute path, by default the site root .htaccess.
		 */
		return (string) apply_filters( 'wps_ai_htaccess_path', get_home_path() . '.htaccess' );
	}

	/**
	 * Whether the server reads .htaccess files (Apache or LiteSpeed).
	 *
	 * @since 0.1.0
	 */
	public static function server_supported(): bool {
		global $is_apache;
		if ( ! function_exists( 'got_mod_rewrite' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return ! empty( $is_apache ) || got_mod_rewrite();
	}

	/**
	 * Write our block above the WordPress block, replacing an earlier copy of ours.
	 *
	 * @since 0.1.0
	 * @return bool True when the block is in the file after this call.
	 */
	public static function add_rule(): bool {
		return null !== self::apply_rule();
	}

	/**
	 * Write our block and say what changed, so check() can undo it.
	 *
	 * @since 0.1.0
	 * @return array{changed: bool, created: bool, original: string, backup_created: bool}|null Null when
	 *         the block is not in the file: server not supported, file not writable, or a failed read.
	 */
	private static function apply_rule(): ?array {
		if ( ! self::server_supported() ) {
			return null;
		}

		$path   = self::path();
		$exists = file_exists( $path );
		if ( $exists ? ! wp_is_writable( $path ) : ! wp_is_writable( dirname( $path ) ) ) {
			return null;
		}

		$original = $exists ? self::read( $path ) : '';
		$stripped = null === $original ? null : self::strip_block( $original );
		if ( null === $original || null === $stripped ) {
			return null; // Never write a file we could not read in full: it would lose the site's rules.
		}
		$content = self::insert_block( $stripped );
		if ( $content === $original ) {
			update_option( self::OPTION, 1, false );
			return array(
				'changed'        => false,
				'created'        => false,
				'original'       => $original,
				'backup_created' => false,
			);
		}

		// add_option() keeps an earlier backup: that one is the file from before our first write.
		$backup_created = $exists && add_option( self::BACKUP_OPTION, $original, '', false );

		if ( ! self::write( $path, $content ) ) {
			if ( $backup_created ) {
				delete_option( self::BACKUP_OPTION );
			}
			return null;
		}
		update_option( self::OPTION, 1, false );
		return array(
			'changed'        => true,
			'created'        => ! $exists,
			'original'       => $original,
			'backup_created' => $backup_created,
		);
	}

	/**
	 * Put the file back as apply_rule() found it.
	 *
	 * @since 0.1.0
	 * @param array{changed: bool, created: bool, original: string, backup_created: bool} $change What apply_rule() did.
	 */
	private static function undo( array $change ): void {
		$path = self::path();
		if ( $change['created'] ) {
			wp_delete_file( $path );
		} elseif ( ! self::write( $path, $change['original'] ) ) {
			return; // Keep the backup: it is the copy of the original file the owner can restore.
		}
		if ( $change['backup_created'] ) {
			delete_option( self::BACKUP_OPTION );
		}
		delete_option( self::OPTION );
		update_option(
			self::FAILED_OPTION,
			array(
				'time' => time(),
				'hash' => (string) self::fingerprint(),
			),
			false
		);
	}

	/**
	 * Remove our block, leaving the rest of the file byte for byte, and delete the option.
	 *
	 * Runs on deactivation and uninstall.
	 *
	 * @since 0.1.0
	 */
	public static function remove_rule(): void {
		$path    = self::path();
		$removed = ! file_exists( $path );
		if ( ! $removed && wp_is_writable( $path ) ) {
			$original = self::read( $path );
			$content  = null === $original ? null : self::strip_block( $original );
			if ( null !== $original && null !== $content ) {
				if ( $content === $original ) {
					$removed = true;
				} elseif ( '' === $content ) {
					wp_delete_file( $path );
					$removed = true;
				} else {
					$removed = self::write( $path, $content );
				}
			}
		}
		// The backup is only needed while our block may be in the file.
		if ( $removed ) {
			delete_option( self::BACKUP_OPTION );
			$legacy = $path . self::LEGACY_BACKUP_SUFFIX;
			if ( file_exists( $legacy ) ) {
				wp_delete_file( $legacy );
			}
		}
		delete_option( self::OPTION );
		delete_option( self::CHECKED_OPTION );
		delete_option( self::FAILED_OPTION );
	}

	/**
	 * Move the copy version 0.1.0 left in the site root into the database. The file is deleted only
	 * once a backup is stored, so the site owner never loses the only copy.
	 *
	 * @since NEXT
	 */
	private static function move_legacy_backup(): void {
		$legacy = self::path() . self::LEGACY_BACKUP_SUFFIX;
		if ( ! file_exists( $legacy ) ) {
			return;
		}
		$content = self::read( $legacy );
		if ( null !== $content ) {
			add_option( self::BACKUP_OPTION, $content, '', false );
		}
		if ( false !== get_option( self::BACKUP_OPTION ) ) {
			wp_delete_file( $legacy );
		}
	}

	/**
	 * Plain-language fixes for the Health screen when we cannot write the file.
	 *
	 * After an undo the server has just answered our block with an error, so the .htaccess options are
	 * left out: pasted in by hand, nothing would put the file back.
	 *
	 * @since 0.1.0
	 * @param bool $undone True when our block was written and taken out again because the site broke.
	 * @return array<int, array<string, string>> Each item has id, title, text and code (may be empty).
	 */
	public static function manual_fix( bool $undone = false ): array {
		$fixes = array();
		if ( ! $undone ) {
			$fixes[] = array(
				'id'    => 'htaccess',
				'title' => __( 'Apache or LiteSpeed', 'wpswings-ai-connect' ),
				'text'  => __( 'Add these lines to the .htaccess file in your site root, above the line # BEGIN WordPress.', 'wpswings-ai-connect' ),
				'code'  => self::block(),
			);
		}
		$fixes[] = array(
			'id'    => 'cgipassauth',
			'title' => __( 'Apache 2.4.13 or later', 'wpswings-ai-connect' ),
			'text'  => $undone
				? __( 'Add this line to the virtual host configuration, not to .htaccess.', 'wpswings-ai-connect' )
				: __( 'Alternatively, add this line to .htaccess or to the virtual host.', 'wpswings-ai-connect' ),
			'code'  => 'CGIPassAuth On',
		);
		$fixes[] = array(
			'id'    => 'nginx',
			'title' => __( 'Nginx with PHP-FPM', 'wpswings-ai-connect' ),
			'text'  => __( 'Add this line to the location block that passes PHP requests to PHP-FPM, then reload Nginx.', 'wpswings-ai-connect' ),
			'code'  => 'fastcgi_param HTTP_AUTHORIZATION $http_authorization;',
		);
		$fixes[] = array(
			'id'    => 'host',
			'title' => __( 'Managed hosting', 'wpswings-ai-connect' ),
			'text'  => __( 'Ask your host to pass the Authorization header to PHP.', 'wpswings-ai-connect' ),
			'code'  => '',
		);
		return $fixes;
	}

	/**
	 * Our block with its markers, each line ending in a newline.
	 *
	 * @since 0.1.0
	 */
	public static function block(): string {
		$lines = array(
			self::BEGIN,
			'<IfModule mod_setenvif.c>',
			'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1',
			'</IfModule>',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
			'</IfModule>',
			self::END,
		);
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Insert the block before # BEGIN WordPress, or at the top when that marker is missing.
	 *
	 * @since 0.1.0
	 * @param string $content File content without our block.
	 */
	private static function insert_block( string $content ): string {
		$offset = 0;
		if ( preg_match( '/^# BEGIN WordPress\b/m', $content, $match, PREG_OFFSET_CAPTURE ) ) {
			$offset = (int) $match[0][1];
		}
		return substr( $content, 0, $offset ) . self::block() . substr( $content, $offset );
	}

	/**
	 * Remove every copy of our block, including its line endings.
	 *
	 * @since 0.1.0
	 * @param string $content File content.
	 * @return string|null Null when the pattern failed (e.g. the backtrack limit on a huge file).
	 */
	private static function strip_block( string $content ): ?string {
		$pattern = '/^' . preg_quote( self::BEGIN, '/' ) . '\r?\n.*?^' . preg_quote( self::END, '/' ) . '(?:\r?\n|\z)/ms';
		$result  = preg_replace( $pattern, '', $content );
		return is_string( $result ) ? $result : null;
	}

	/**
	 * Read the file, or null when the read failed.
	 *
	 * @since 0.1.0
	 * @param string $path File path.
	 */
	private static function read( string $path ): ?string {
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		return is_string( $content ) ? $content : null;
	}

	/**
	 * Write the file with an exclusive lock.
	 *
	 * @since 0.1.0
	 * @param string $path    File path.
	 * @param string $content New content.
	 */
	private static function write( string $path, string $content ): bool {
		return false !== file_put_contents( $path, $content, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem may need credentials; core writes .htaccess the same way.
	}
}
