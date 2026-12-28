<?php
/**
 * The consent screen and its approve/deny handler (docs/ARCHITECTURE.md, section 9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Auth\Clients\Client;
use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Hidden admin page wps-ai-authorize, rendered standalone, and admin-post action wps_ai_authorize.
 *
 * @since 0.1.0
 */
class ConsentPage {

	/**
	 * Admin page slug.
	 *
	 * @since 0.1.0
	 */
	const SLUG = 'wps-ai-authorize';

	/**
	 * Action name for admin-post.php.
	 *
	 * @since 0.1.0
	 */
	const ACTION = 'wps_ai_authorize';

	/**
	 * Client lookup.
	 *
	 * @var ClientRepository
	 */
	private $clients;

	/**
	 * Code storage.
	 *
	 * @var AuthCodeRepository
	 */
	private $codes;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param ClientRepository   $clients Client lookup.
	 * @param AuthCodeRepository $codes   Code storage.
	 */
	public function __construct( ClientRepository $clients, AuthCodeRepository $codes ) {
		$this->clients = $clients;
		$this->codes   = $codes;
	}

	/**
	 * Add hooks.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		// Early, so the screen renders before other admin_init work (WooCommerce sends customers away from wp-admin there).
		add_action( 'admin_init', array( $this, 'maybe_render' ), 1 );
		add_filter( 'woocommerce_prevent_admin_access', array( $this, 'allow_customers' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_decision' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'refuse_signed_out' ) );
	}

	/**
	 * Consent screen URL for a pending request.
	 *
	 * @since 0.1.0
	 * @param string $key Request key.
	 */
	public static function url( string $key ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . '&request=' . $key );
	}

	/**
	 * Register the hidden page so WordPress accepts the URL; the screen itself renders on admin_init.
	 *
	 * @since 0.1.0
	 */
	public function add_page(): void {
		add_submenu_page( '', Brand::name(), Brand::name(), 'read', self::SLUG, '__return_null' );
	}

	/**
	 * Let WooCommerce customers reach the consent screen.
	 *
	 * @since 0.1.0
	 * @param bool $prevent Whether WooCommerce blocks wp-admin for this user.
	 */
	public function allow_customers( $prevent ): bool {
		return self::is_consent_screen() ? false : (bool) $prevent;
	}

	/**
	 * Render the screen and stop, when this request is for it.
	 *
	 * @since 0.1.0
	 */
	public function maybe_render(): void {
		if ( ! self::is_consent_screen() ) {
			return;
		}
		self::send_frame_headers();
		if ( ! current_user_can( 'read' ) ) {
			self::fail( __( 'Your account cannot use this site\'s dashboard, so it cannot connect AI apps.', 'wpswings-ai-connect' ), 403 );
		}
		$this->render( self::request_key( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen; the key is checked against a transient.
		exit;
	}

	/**
	 * Print the full page for a request key.
	 *
	 * @since 0.1.0
	 * @param string $key Request key.
	 */
	public function render( string $key ): void {
		$view = $this->view( $key );
		wp_register_style( 'wps-ai-consent', plugins_url( 'templates/consent/consent.css', WPS_AI_FILE ), array(), WPS_AI_VERSION );
		include plugin_dir_path( WPS_AI_FILE ) . 'templates/consent/consent.php';
	}

	/**
	 * Data for the template.
	 *
	 * @since 0.1.0
	 * @param string $key Request key.
	 * @return array<string, mixed>
	 */
	public function view( string $key ): array {
		$user    = wp_get_current_user();
		$request = PendingRequest::get( $key );
		$client  = null === $request ? null : $this->clients->find( (string) $request['client_id'] );
		$view    = array(
			'brand'        => Brand::name(),
			'site_name'    => get_bloginfo( 'name' ),
			'site_host'    => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'expired'      => true,
			'display_name' => $user->display_name,
			'logout_url'   => wp_logout_url( self::url( $key ) ),
		);
		if ( null === $request || null === $client || ! $user->exists() ) {
			return $view;
		}
		// "Not you? Log out" starts the request again, so signing in as someone else gets a fresh one.
		$view['logout_url'] = wp_logout_url( AuthorizeController::url_for( $request ) );

		// Only the user who started the request may see and decide it.
		if ( ! PendingRequest::bind_user( $key, $user->ID ) ) {
			return $view;
		}
		$requested = array_map( 'strval', (array) $request['scopes'] );
		$granted   = Scopes::grantable( $requested, $user->ID );
		$verified  = self::is_verified( $client, (string) $request['redirect_uri'] );
		// Unverified: show where the code really goes (the redirect URI), not the client's own claim.
		$domain = $verified ? (string) wp_parse_url( $client->client_id(), PHP_URL_HOST ) : self::redirect_label( (string) $request['redirect_uri'] );

		return array_merge(
			$view,
			array(
				'expired'     => false,
				'key'         => $key,
				'client_name' => '' !== $client->name() ? $client->name() : $domain,
				'domain'      => $domain,
				'admin_does'  => self::admin_changes(),
				'reads'       => self::reads( $user->ID ),
				'verified'    => $verified,
				'scopes'      => $granted,
				'narrowed'    => count( $granted ) < count( $requested ),
				'can_revoke'  => user_can( $user, 'manage_options' ),
				'action'      => admin_url( 'admin-post.php' ),
			)
		);
	}

	/**
	 * Approve or deny. Never returns.
	 *
	 * @since 0.1.0
	 */
	public function handle_decision(): void {
		$key = self::request_key( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked next, with the key in its action.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION . '_' . $key ) ) {
			self::fail( __( 'This approval link is no longer valid. Start again from your AI app.', 'wpswings-ai-connect' ), 403 );
		}

		if ( ! current_user_can( 'read' ) ) {
			self::fail( __( 'Your account cannot use this site\'s dashboard, so it cannot connect AI apps.', 'wpswings-ai-connect' ), 403 );
		}

		$request = PendingRequest::get( $key );
		if ( null === $request || get_current_user_id() !== (int) $request['user_id'] || empty( $request['viewed'] ) ) {
			self::fail( __( 'This request expired. Start again from your AI app.', 'wpswings-ai-connect' ), 400 );
		}
		// Single use: the request is gone before anything is issued, so a replayed POST fails above.
		if ( ! PendingRequest::delete( $key ) ) {
			self::fail( __( 'This request expired. Start again from your AI app.', 'wpswings-ai-connect' ), 400 );
		}

		$redirect_uri = (string) $request['redirect_uri'];
		$state        = (string) $request['state'];
		$decision     = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$granted      = Scopes::grantable( array_map( 'strval', (array) $request['scopes'] ), get_current_user_id() );

		if ( 'approve' !== $decision || ! $granted ) {
			AuthorizeController::redirect_to_client(
				$redirect_uri,
				array(
					'error'             => 'access_denied',
					'error_description' => 'approve' === $decision ? 'The user cannot grant any of the requested scopes.' : 'The user denied access.',
				),
				$state
			);
		}

		$code = $this->codes->issue(
			(string) $request['client_id'],
			get_current_user_id(),
			$redirect_uri,
			$granted,
			(string) $request['resource'],
			(string) $request['code_challenge']
		);
		if ( null === $code ) {
			AuthorizeController::redirect_to_client(
				$redirect_uri,
				array(
					'error'             => 'server_error',
					'error_description' => 'The authorization code could not be stored.',
				),
				$state
			);
		}

		AuthorizeController::redirect_to_client( $redirect_uri, array( 'code' => $code ), $state );
	}

	/**
	 * Signed-out users posting to admin-post.php.
	 *
	 * @since 0.1.0
	 */
	public function refuse_signed_out(): void {
		self::fail( __( 'Sign in, then start again from your AI app.', 'wpswings-ai-connect' ), 401 );
	}

	/**
	 * What the user's connection could read, for the "Read your site" line: one phrase per read-only
	 * tool the user has the capability for, so an editor is not told about users, plugins or settings
	 * (WAIC-105).
	 *
	 * @since NEXT
	 * @param int $user_id User who grants access.
	 * @return string[]
	 */
	public static function reads( int $user_id ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		// In the order shown; each phrase appears once the user can use one of its read-only tools.
		$phrases = array(
			'wps-ai/content-search'  => __( 'posts and pages', 'wpswings-ai-connect' ),
			'wps-ai/comments-list'   => __( 'comments', 'wpswings-ai-connect' ),
			'wps-ai/terms-list'      => __( 'categories and tags', 'wpswings-ai-connect' ),
			'wps-ai/users-list'      => __( 'users', 'wpswings-ai-connect' ),
			'wps-ai/extensions-list' => __( 'plugins and themes', 'wpswings-ai-connect' ),
			'wps-ai/menus-list'      => __( 'menus', 'wpswings-ai-connect' ),
			'wps-ai/products-search' => __( 'products', 'wpswings-ai-connect' ),
			'wps-ai/orders-search'   => __( 'orders', 'wpswings-ai-connect' ),
			'wps-ai/coupons-search'  => __( 'coupons', 'wpswings-ai-connect' ),
			'wps-ai/sales-report'    => __( 'sales reports', 'wpswings-ai-connect' ),
		);
		$found   = array();
		foreach ( $phrases as $name => $phrase ) {
			$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
			if ( ! $ability instanceof \WP_Ability ) {
				continue;
			}
			$meta       = $ability->get_meta();
			$capability = isset( $meta['wps_ai_capability'] ) && is_string( $meta['wps_ai_capability'] ) ? $meta['wps_ai_capability'] : 'read';
			if ( user_can( $user_id, $capability ) ) {
				$found[] = $phrase;
			}
		}
		return $found;
	}

	/**
	 * What wps.admin lets an AI app change on this site, from the tools that are installed: one phrase
	 * per tool group that has a wps.admin tool which is not read-only. Empty when it only reads.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public static function admin_changes(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$phrases = array(
			'settings' => __( 'create and change navigation menus', 'wpswings-ai-connect' ),
		);
		$found   = array();
		foreach ( wp_get_abilities() as $ability ) {
			$meta  = $ability->get_meta();
			$notes = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
			if ( 0 !== strpos( $ability->get_name(), 'wps-ai/' ) || 'wps.admin' !== ( $meta['wps_ai_scope'] ?? '' ) || ! empty( $notes['readonly'] ) ) {
				continue;
			}
			$group           = (string) ( $meta['wps_ai_group'] ?? '' );
			$found[ $group ] = isset( $phrases[ $group ] ) ? $phrases[ $group ] : __( 'change site settings', 'wpswings-ai-connect' );
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * What to show for a redirect URI: its host, or for a native app's private-use URI
	 * (cursor://…, com.example.app:/…) the scheme, as "cursor app".
	 *
	 * @since 0.1.0
	 * @param string $redirect_uri Redirect URI.
	 */
	public static function redirect_label( string $redirect_uri ): string {
		$host   = wp_parse_url( $redirect_uri, PHP_URL_HOST );
		$scheme = (string) wp_parse_url( $redirect_uri, PHP_URL_SCHEME );
		if ( is_string( $host ) && '' !== $host && in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return strtolower( $host );
		}
		/* translators: %s: URI scheme of a desktop app, e.g. cursor. */
		return sprintf( __( '%s app', 'wpswings-ai-connect' ), strtolower( $scheme ) );
	}

	/**
	 * A CIMD client whose redirect URI is on the same host as its metadata URL.
	 *
	 * @since 0.1.0
	 * @param Client $client       Client.
	 * @param string $redirect_uri Validated redirect URI.
	 */
	public static function is_verified( Client $client, string $redirect_uri ): bool {
		if ( Client::SOURCE_CIMD !== $client->source() ) {
			return false;
		}
		$cimd_host     = wp_parse_url( $client->client_id(), PHP_URL_HOST );
		$redirect_host = wp_parse_url( $redirect_uri, PHP_URL_HOST );
		return is_string( $cimd_host ) && is_string( $redirect_host ) && strtolower( $cimd_host ) === strtolower( $redirect_host );
	}

	/**
	 * Whether the current admin request is for the consent screen.
	 *
	 * @since 0.1.0
	 */
	private static function is_consent_screen(): bool {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only.
		return is_admin() && 'admin.php' === $pagenow && isset( $_GET['page'] ) && self::SLUG === $_GET['page'];
	}

	/**
	 * Clickjacking protection.
	 *
	 * @since 0.1.0
	 */
	private static function send_frame_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		nocache_headers();
	}

	/**
	 * The request key from GET or POST data, or ''.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $data Superglobal.
	 */
	private static function request_key( array $data ): string {
		$key = isset( $data['request'] ) && is_string( $data['request'] ) ? sanitize_key( wp_unslash( $data['request'] ) ) : '';
		return PendingRequest::is_valid_key( $key ) ? $key : '';
	}

	/**
	 * Plain error page.
	 *
	 * @since 0.1.0
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return never
	 */
	private static function fail( string $message, int $status ) {
		wp_die(
			esc_html( $message ),
			esc_html__( 'Cannot connect this AI app', 'wpswings-ai-connect' ),
			array(
				'response'  => (int) $status,
				'link_url'  => '',
				'back_link' => false,
			)
		);
	}
}
