<?php
/**
 * Check: no maintenance file left behind.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Health\Checks;

use WPSwings\AIConnect\Health\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Reports a .maintenance file that an interrupted update left behind (docs/ARCHITECTURE.md,
 * section 22). The file is only looked at, never loaded.
 *
 * @since 0.1.0
 */
final class Maintenance implements Check {

	/**
	 * How long WordPress shows the maintenance message, in seconds (as wp_is_maintenance_mode()).
	 *
	 * @since 0.1.0
	 */
	const WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Path of the maintenance file; null means ABSPATH . '.maintenance'.
	 *
	 * @var string|null
	 */
	private $path;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param string|null $path Path of the maintenance file; null means ABSPATH . '.maintenance'.
	 */
	public function __construct( ?string $path = null ) {
		$this->path = $path;
	}

	/**
	 * Id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'maintenance';
	}

	/**
	 * Label.
	 *
	 * @since 0.1.0
	 */
	public function label(): string {
		return __( 'Maintenance mode', 'wpswings-ai-connect' );
	}

	/**
	 * Run.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$path = null !== $this->path ? $this->path : ABSPATH . '.maintenance';
		if ( ! file_exists( $path ) ) {
			return array(
				'status'  => 'pass',
				'message' => __( 'No update is in progress and no maintenance file is left behind.', 'wpswings-ai-connect' ),
				'fix'     => '',
			);
		}

		$age = time() - (int) filemtime( $path );
		if ( $age < self::WINDOW ) {
			return array(
				'status'  => 'warn',
				'title'   => __( 'An update is running', 'wpswings-ai-connect' ),
				'message' => __( 'WordPress is updating and visitors see the maintenance message until it ends.', 'wpswings-ai-connect' ),
				'fix'     => __( 'Wait a few minutes, then run the checks again.', 'wpswings-ai-connect' ),
			);
		}

		return array(
			'status'  => 'warn',
			'title'   => __( 'An update did not finish', 'wpswings-ai-connect' ),
			'message' => __( 'A `.maintenance` file is left from an update that stopped. Visitors no longer see the maintenance message, but the update may be incomplete.', 'wpswings-ai-connect' ),
			'fix'     => __( 'In Dashboard › Updates, run any update still offered. Then ask your host to delete the `.maintenance` file in the WordPress folder, and run the checks again.', 'wpswings-ai-connect' ),
		);
	}
}
