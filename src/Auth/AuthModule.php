<?php
/**
 * The OAuth module: discovery, client registration, authorization, consent, tokens and revocation.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Auth;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\Clients\DcrController;
use WPSwings\AIConnect\Core\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Registers everything in src/Auth/.
 *
 * @since 0.1.0
 */
final class AuthModule implements Module {

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'auth';
	}

	/**
	 * Always loads: AI clients reach the discovery documents on the front end and over REST.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Add hooks only.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		( new WellKnown() )->register();
		( new MetadataController() )->register();

		$clients = new ClientRepository();
		( new DcrController( $clients ) )->register();
		add_action( 'wps_ai_daily_cleanup', array( $clients, 'daily_cleanup' ) );

		$codes  = new AuthCodeRepository();
		$tokens = new TokenService();
		( new AuthorizeController( $clients ) )->register();
		( new ConsentPage( $clients, $codes ) )->register();
		( new TokenController( $clients, $codes, $tokens ) )->register();
		( new RevokeController( $tokens ) )->register();
		( new UserLifecycle( $tokens ) )->register();
		add_action( 'wps_ai_daily_cleanup', array( $codes, 'daily_cleanup' ) );
		add_action( 'wps_ai_daily_cleanup', array( $tokens, 'daily_cleanup' ) );

		add_filter(
			'wps_ai_authenticator',
			static function () use ( $tokens, $clients ) {
				return new OAuthAuthenticator( $tokens, $clients );
			}
		);
	}
}
