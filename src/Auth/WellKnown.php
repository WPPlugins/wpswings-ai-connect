<?php
/**
 * Serves the discovery documents at /.well-known/ through rewrite rules.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrite rules, the template_redirect handler and the loopback check that the
 * well-known URLs reach WordPress on this host.
 *
 * @since 0.1.0
 */
class WellKnown {

	/**
	 * Query var set by the rewrite rules (docs/ARCHITECTURE.md, section 9).
	 *
	 * @since 0.1.0
	 */
	const QUERY_VAR = 'wps_ai_wellknown';

	/**
	 * Option holding the rules version last flushed (docs/ARCHITECTURE.md, section 8).
	 *
	 * @since 0.1.0
	 */
	const VERSION_OPTION = 'wps_ai_rewrite_version';

	/**
	 * Transient caching the loopback result, '1' or '0', for a day.
	 *
	 * @since 0.1.0
	 */
	const OK_TRANSIENT = 'wps_ai_wellknown_ok';

	/**
	 * Bump when the rewrite rules below change, so they are flushed once.
	 *
	 * @since 0.1.0
	 */
	const RULES_VERSION = '2';

	/**
	 * Add the hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_rules' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		add_action( 'update_option_permalink_structure', array( __CLASS__, 'forget' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		// Before redirect_canonical (priority 10), which could add a trailing slash.
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	/**
	 * Rewrite rules for both documents, with an optional path suffix (RFC 9728 section 3.1,
	 * RFC 8414 section 3 for subdirectory issuers).
	 *
	 * A site in a subdirectory never receives the root URLs RFC 8414 builds for its issuer, so it also
	 * serves `<site>/.well-known/openid-configuration`, the OpenID Connect Discovery location MCP clients
	 * try last. Root installs skip that rule: clients find the RFC 8414 URL first, and an OpenID Connect
	 * provider plugin on the site keeps its own discovery document.
	 *
	 * @since 0.1.0
	 */
	public function add_rules(): void {
		add_rewrite_rule( '^\.well-known/oauth-protected-resource(/.*)?$', 'index.php?' . self::QUERY_VAR . '=protected-resource', 'top' );
		add_rewrite_rule( '^\.well-known/oauth-authorization-server(/.*)?$', 'index.php?' . self::QUERY_VAR . '=authorization-server', 'top' );
		if ( '' !== self::issuer_path() ) {
			add_rewrite_rule( '^\.well-known/openid-configuration/?$', 'index.php?' . self::QUERY_VAR . '=openid-configuration', 'top' );
		}
	}

	/**
	 * Flush rewrite rules once when the rules version changed, or when our rules went missing
	 * (another flush while the plugin was inactive). Never on every request.
	 *
	 * @since 0.1.0
	 */
	public function maybe_flush(): void {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return; // Plain permalinks use no rewrite rules; the REST copies are used instead.
		}
		$rules   = get_option( 'rewrite_rules' );
		$missing = is_array( $rules ) && ! isset( $rules['^\.well-known/oauth-protected-resource(/.*)?$'] );
		if ( self::rules_version() === get_option( self::VERSION_OPTION ) && ! $missing ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( self::VERSION_OPTION, self::rules_version() );
		delete_transient( self::OK_TRANSIENT );
	}

	/**
	 * Register the query var.
	 *
	 * @since 0.1.0
	 * @param string[] $vars Public query vars.
	 * @return string[]
	 */
	public function add_query_var( $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Send the requested document and stop, when the query var is set.
	 *
	 * @since 0.1.0
	 */
	public function serve(): void {
		$type = get_query_var( self::QUERY_VAR );
		if ( ! is_string( $type ) || '' === $type ) {
			return;
		}
		$document = Metadata::for_type( $type );
		if ( null === $document ) {
			return;
		}
		if ( ! $this->suffix_matches( $type ) ) {
			// Another site's URL, e.g. the main site of a subdirectory network asked for `/blog`. A 404,
			// not the front page, so the client moves on to the URL that reaches the right site.
			status_header( 404 ); // Both helpers skip their header() call once output has started.
			nocache_headers();
			$this->halt();
			return;
		}
		if ( ! headers_sent() ) {
			status_header( 200 );
			foreach ( Metadata::headers() as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		echo wp_json_encode( $document, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document.
		$this->halt();
	}

	/**
	 * Whether the path after the well-known name belongs to this site: none, or the resource path for the
	 * protected resource document, or the issuer path for the authorization server document.
	 *
	 * @since 0.1.0
	 * @param string $type Document type from the query var.
	 */
	private function suffix_matches( string $type ): bool {
		$names   = array(
			'protected-resource'   => 'oauth-protected-resource',
			'authorization-server' => 'oauth-authorization-server',
			'openid-configuration' => 'openid-configuration',
		);
		$name    = '.well-known/' . ( $names[ $type ] ?? '' );
		$request = trim( $this->request_path(), '/' );
		if ( 0 !== strpos( $request, $name ) ) {
			return true; // Not a path we can read (e.g. a test or a custom rule): keep serving.
		}
		$suffix = untrailingslashit( substr( $request, strlen( $name ) ) );
		if ( '' === $suffix ) {
			return true;
		}
		$own = 'protected-resource' === $type ? (string) wp_parse_url( Urls::resource(), PHP_URL_PATH ) : self::issuer_path();
		return '' !== $own && untrailingslashit( $own ) === $suffix;
	}

	/**
	 * The path of the issuer, e.g. `/blog` for a site in a subdirectory, or '' at the domain root.
	 *
	 * @since 0.1.0
	 */
	private static function issuer_path(): string {
		return untrailingslashit( (string) wp_parse_url( Urls::issuer(), PHP_URL_PATH ) );
	}

	/**
	 * The stored rules version: the rules differ between root and subdirectory sites, so a site that moves
	 * between the two flushes again.
	 *
	 * @since 0.1.0
	 */
	private static function rules_version(): string {
		return self::RULES_VERSION . ( '' === self::issuer_path() ? '' : '-sub' );
	}

	/**
	 * The request path WordPress matched, relative to the home URL. Tests override this.
	 *
	 * @since 0.1.0
	 */
	protected function request_path(): string {
		global $wp;
		return isset( $wp->request ) && is_string( $wp->request ) ? $wp->request : '';
	}

	/**
	 * Whether the well-known URL reaches WordPress on this host, checked by a loopback request. A pass is
	 * cached for a day, a failure for an hour (a busy server or a slow first request recovers sooner).
	 *
	 * @since 0.1.0
	 */
	public static function works(): bool {
		$cached = get_transient( self::OK_TRANSIENT );
		if ( '1' === $cached || '0' === $cached ) {
			return '1' === $cached;
		}

		// Plain wp_remote_get(), not the safe variant: the URL is this site's own home URL, and local or
		// development hosts often resolve to private addresses that wp_safe_remote_get() refuses.
		$response = wp_remote_get(
			home_url( '/.well-known/oauth-protected-resource' ),
			array(
				'timeout'   => 5,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			)
		);
		$ok       = false;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$ok   = is_array( $body ) && isset( $body['resource'] ) && Urls::resource() === $body['resource'];
		}

		set_transient( self::OK_TRANSIENT, $ok ? '1' : '0', $ok ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $ok;
	}

	/**
	 * Forget the cached check, e.g. when the permalink structure changes (plain permalinks have no
	 * well-known rewrite rules, so a cached pass would advertise a URL that now returns 404).
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		delete_transient( self::OK_TRANSIENT );
	}

	/**
	 * End the request after the document is sent. Tests override this.
	 *
	 * @since 0.1.0
	 * @codeCoverageIgnore
	 */
	protected function halt(): void {
		exit;
	}
}
