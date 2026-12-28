<?php
/**
 * Check: new AI apps refused because too many registrations were never used (WAIC-83).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Auth\Clients\Client;
use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\Clients\DcrCap;
use WPSwings\AIConnect\Auth\Clients\DcrController;
use WPSwings\AIConnect\Health\Check;
use WPSwings\AIConnect\Health\Fixable;

defined( 'ABSPATH' ) || exit;

/**
 * Listed only while it has something to say: a registration was refused in the last day, or the
 * cap is full now. Apps that register by themselves (such as ChatGPT connectors) are the ones
 * refused; apps with a client metadata document (such as Claude) are not affected.
 *
 * @since 0.1.0
 */
final class DcrCapacity implements Check, Fixable {

	/**
	 * Registrations younger than this are kept by the clean-up: someone may be signing in with them.
	 *
	 * @since 0.1.0
	 */
	const KEEP_YOUNGER_THAN = HOUR_IN_SECONDS;

	/**
	 * Client storage.
	 *
	 * @var ClientRepository
	 */
	private $repository;

	/**
	 * Build the check.
	 *
	 * @since 0.1.0
	 * @param ClientRepository|null $repository Client storage.
	 */
	public function __construct( ?ClientRepository $repository = null ) {
		$this->repository = $repository ? $repository : new ClientRepository();
	}

	/**
	 * Whether the check belongs on the Health screen now.
	 *
	 * @since 0.1.0
	 */
	public static function applies(): bool {
		return DcrCap::recent() || ( new ClientRepository() )->count_unused( Client::SOURCE_DCR, DAY_IN_SECONDS ) >= DcrController::MAX_PENDING;
	}

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'dcr_capacity';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'New AI app sign-ups', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$pending = $this->repository->count_unused( Client::SOURCE_DCR, DAY_IN_SECONDS );
		$last    = DcrCap::last();
		$recent  = DcrCap::recent();
		if ( $pending < DcrController::MAX_PENDING && ! $recent ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'New AI apps can register.', 'wpswings-ai-connect' ),
			);
		}

		$when = null !== $last && $recent
			/* translators: %s: time since, such as "2 hours". */
			? sprintf( __( 'The last one was refused %s ago.', 'wpswings-ai-connect' ), human_time_diff( $last['at'] ) )
			: __( 'New registrations are being refused now.', 'wpswings-ai-connect' );

		return array(
			'status'  => 'warn',
			'title'   => __( 'New AI apps could not register because of too many unused registrations', 'wpswings-ai-connect' ),
			'message' => sprintf(
				/* translators: 1: number of registrations, 2: the limit, 3: sentence saying when the last refusal was. */
				__( '%1$d registrations from the last day were never used, and the limit is %2$d, so apps that register by themselves, such as ChatGPT connectors, were turned away. Apps that sign in with a client metadata document, such as Claude, still work. %3$s', 'wpswings-ai-connect' ),
				$pending,
				DcrController::MAX_PENDING,
				$when
			),
			'fix'     => __( 'Remove the unused registrations, then connect the app again. Registrations that were used, and those from the last hour, are kept. If this comes back often, someone may be filling the list on purpose: ask your host to rate-limit requests to `/wp-json/wps-ai/v1/oauth/register`.', 'wpswings-ai-connect' ),
		);
	}

	/**
	 * Button text.
	 *
	 * @since 0.1.0
	 */
	public function action_label(): string {
		return __( 'Remove unused registrations', 'wpswings-ai-connect' );
	}

	/**
	 * Delete registrations that never received a token and are older than an hour, and forget the refusal.
	 *
	 * @since 0.1.0
	 * @return string
	 */
	public function apply() {
		$deleted = $this->repository->delete_unused_older_than( Client::SOURCE_DCR, self::KEEP_YOUNGER_THAN );
		DcrCap::clear();
		return sprintf(
			/* translators: %d: number of registrations removed. */
			_n( 'Removed %d unused registration.', 'Removed %d unused registrations.', $deleted, 'wpswings-ai-connect' ),
			$deleted
		);
	}
}
