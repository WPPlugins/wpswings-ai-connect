<?php
/**
 * Approval notices: admin-bar count and email (docs/ARCHITECTURE.md, section 13.3).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Admin;

use WPSwings\AIConnect\Auth\Clients\ClientRepository;
use WPSwings\AIConnect\Auth\Context;
use WPSwings\AIConnect\Core\Module;
use WPSwings\AIConnect\Safety\Approvals;

defined( 'ABSPATH' ) || exit;

/**
 * Tells administrators that an AI app is waiting: a count in the admin bar and an email. The first
 * request is emailed at once; requests in the next WINDOW seconds are sent as one email when it ends
 * (section 13.3, from WAIC-77). Loads on every request: requests arrive over MCP, and the admin bar
 * also shows on the front end.
 *
 * @since 0.1.0
 */
final class ApprovalNotices implements Module {

	/**
	 * Admin-bar node id.
	 *
	 * @since 0.1.0
	 */
	const NODE = 'wps-ai-approvals';

	/**
	 * Seconds after an emailed request during which further requests are grouped into one email.
	 *
	 * @since 0.1.0
	 */
	const WINDOW = 300;

	/**
	 * Option holding the open window: { until, after } (its end, and the id of the job emailed at once).
	 *
	 * @since 0.1.0
	 */
	const WINDOW_OPTION = 'wps_ai_approval_email_window';

	/**
	 * Single cron event that sends the grouped email when the window ends.
	 *
	 * @since 0.1.0
	 */
	const DIGEST_EVENT = 'wps_ai_approval_email_digest';

	/**
	 * Most requests listed one by one in a grouped email.
	 *
	 * @since 0.1.0
	 */
	const DIGEST_MAX = 20;

	/**
	 * Pages of 100 pending requests read for one digest, newest first, until the window's start.
	 * A ceiling for runaway windows; past it the email says "at least".
	 *
	 * @since 0.1.0
	 */
	const DIGEST_PAGES = 50;

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'approval_notices';
	}

	/**
	 * Always loads, and only when the approvals queue exists.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return class_exists( Approvals::class );
	}

	/**
	 * Add hooks only.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 80 );
		add_action( 'wps_ai_approval_requested', array( $this, 'email' ) );
		add_action( self::DIGEST_EVENT, array( $this, 'send_digest' ) );
	}

	/**
	 * The pending count in the admin bar, for users who can approve, when something is waiting.
	 *
	 * @since 0.1.0
	 * @param mixed $bar The admin bar.
	 */
	public function admin_bar( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! current_user_can( Approvals::APPROVER_CAPABILITY ) ) {
			return;
		}
		$count = ( new Approvals() )->pending_count();
		if ( $count < 1 ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => sprintf(
					/* translators: %s: number of AI requests waiting for approval. */
					esc_html__( 'AI approvals %s', 'wpswings-ai-connect' ),
					'<span class="count">' . esc_html( number_format_i18n( $count ) ) . '</span>'
				),
				'href'  => admin_url( 'admin.php?page=wpswings-ai-connect&tab=approvals' ),
				'meta'  => array(
					'title' => sprintf(
						/* translators: %d: number of AI requests waiting for approval. */
						_n( '%d AI request is waiting for your approval', '%d AI requests are waiting for your approval', $count, 'wpswings-ai-connect' ),
						$count
					),
				),
			)
		);
	}

	/**
	 * A new request: emailed at once when no window is open (and a window opens), otherwise left for
	 * the grouped email at the end of the window. Never includes the request's input.
	 *
	 * @since 0.1.0
	 * @param mixed $job The job (Approvals::job()).
	 */
	public function email( $job ): void {
		if ( ! is_array( $job ) || empty( $job['job_id'] ) ) {
			return;
		}
		$window = self::window();
		if ( $window <= 0 ) {
			$this->send_one( $job );
			return;
		}
		$now  = time();
		$open = get_option( self::WINDOW_OPTION );
		if ( is_array( $open ) && (int) ( $open['until'] ?? 0 ) > $now ) {
			self::schedule( (int) $open['until'] );
			$this->join( $job, $open );
			return;
		}
		if ( is_array( $open ) ) {
			// The window ended but cron has not sent its email yet: send it first, without this job.
			$this->send_digest( (int) ( $job['id'] ?? 0 ) );
		}
		$opened = add_option(
			self::WINDOW_OPTION,
			array(
				'until' => $now + $window,
				'after' => (int) ( $job['id'] ?? 0 ),
			),
			'',
			false
		);
		if ( ! $opened ) {
			// Another request opened the window a moment ago; this one joins it.
			$open = get_option( self::WINDOW_OPTION );
			self::schedule( is_array( $open ) ? (int) ( $open['until'] ?? 0 ) : $now + $window );
			$this->join( $job, is_array( $open ) ? $open : array() );
			return;
		}
		$this->send_one( $job );
	}

	/**
	 * A request joins an open window. The grouped email lists only requests newer than the one that
	 * opened the window, so an older request that arrives a moment later (two requests at once, the
	 * newer one first) is emailed at once instead of being left out of every email.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $job  The job.
	 * @param array<string, mixed> $open The open window.
	 */
	private function join( array $job, array $open ): void {
		if ( (int) ( $job['id'] ?? 0 ) < (int) ( $open['after'] ?? 0 ) ) {
			$this->send_one( $job );
		}
	}

	/**
	 * The grouped email for a window that has ended: every request made during it that is still
	 * pending. One request gets the single email. Runs from cron, or from the next request.
	 *
	 * @since 0.1.0
	 * @param int $before Only jobs with a lower id (the request that found the window ended); 0 for all.
	 */
	public function send_digest( $before = 0 ): void {
		$open = get_option( self::WINDOW_OPTION );
		// Deleting claims the window, so cron and a request cannot both send it.
		if ( ! is_array( $open ) || ! delete_option( self::WINDOW_OPTION ) ) {
			return;
		}
		wp_clear_scheduled_hook( self::DIGEST_EVENT );
		$after  = (int) ( $open['after'] ?? 0 );
		$before = (int) $before;

		// Pages come newest first, so the window's oldest requests are on the last pages. Count
		// every request in the window, keep the newest (for the recipients) and the oldest
		// DIGEST_MAX (to list). Ids seen once are skipped, in case new requests shift the pages.
		$approvals = new Approvals();
		$count     = 0;
		$newest    = null;
		$oldest    = array();
		$seen      = array();
		$at_least  = false;
		for ( $page = 1; $page <= self::DIGEST_PAGES; $page++ ) {
			$result = $approvals->query(
				array(
					'status'   => 'pending',
					'per_page' => 100,
					'page'     => $page,
				)
			);
			$done   = count( $result['items'] ) < 100;
			foreach ( $result['items'] as $item ) {
				$id = (int) ( $item['id'] ?? 0 );
				if ( $id <= $after ) {
					$done = true;
					break;
				}
				if ( isset( $seen[ $id ] ) || ( $before > 0 && $id >= $before ) ) {
					continue;
				}
				$seen[ $id ] = true;
				++$count;
				if ( null === $newest ) {
					$newest = $item;
				}
				$oldest[] = $item;
				if ( count( $oldest ) > self::DIGEST_MAX ) {
					array_shift( $oldest );
				}
			}
			if ( $done ) {
				break;
			}
			$at_least = self::DIGEST_PAGES === $page;
		}

		if ( null === $newest ) {
			return;
		}
		if ( 1 === $count ) {
			$this->send_one( $newest );
			return;
		}
		$this->send_group( array_reverse( $oldest ), $count, $newest, $at_least );
	}

	/**
	 * One email about one request.
	 *
	 * @param array<string, mixed> $job The job.
	 */
	private function send_one( array $job ): void {
		$emails = self::recipients( $job );
		if ( ! $emails ) {
			return;
		}
		$subject = sprintf(
			/* translators: %s: site name. */
			__( '[%s] An AI app is waiting for your approval', 'wpswings-ai-connect' ),
			self::site()
		);
		$lines = array_merge(
			array(
				__( 'An AI app asked to do something that needs an administrator\'s approval.', 'wpswings-ai-connect' ),
				'',
			),
			self::describe( $job ),
			array(
				'',
				__( 'Approve or deny it here:', 'wpswings-ai-connect' ),
				(string) ( $job['approval_url'] ?? Menu::url( 'approvals' ) ),
			)
		);
		self::send( $emails, $subject, implode( "\n", $lines ) );
	}

	/**
	 * One email listing several requests, oldest first.
	 *
	 * @param array<int, array<string, mixed>> $listed   The oldest jobs, at most DIGEST_MAX, oldest first.
	 * @param int                              $count    Every job in the window.
	 * @param array<string, mixed>             $newest   The newest job, for the recipients.
	 * @param bool                             $at_least True when the window was too large to count to its start.
	 */
	private function send_group( array $listed, int $count, array $newest, bool $at_least ): void {
		$emails = self::recipients( $newest );
		if ( ! $emails ) {
			return;
		}
		$subject = sprintf(
			/* translators: 1: site name, 2: number of requests. */
			_n( '[%1$s] %2$d AI request is waiting for your approval', '[%1$s] %2$d AI requests are waiting for your approval', $count, 'wpswings-ai-connect' ),
			self::site(),
			$count
		);
		$lines = array(
			__( 'AI apps asked to do things that need an administrator\'s approval.', 'wpswings-ai-connect' ),
		);
		foreach ( $listed as $job ) {
			$lines[] = '';
			$lines   = array_merge( $lines, self::describe( $job ) );
		}
		$more = $count - count( $listed );
		if ( $more > 0 ) {
			$lines[] = '';
			$lines[] = $at_least
				? sprintf(
					/* translators: %d: number of requests not listed. */
					_n( 'And at least %d more request.', 'And at least %d more requests.', $more, 'wpswings-ai-connect' ),
					$more
				)
				: sprintf(
					/* translators: %d: number of requests not listed. */
					_n( 'And %d more request.', 'And %d more requests.', $more, 'wpswings-ai-connect' ),
					$more
				);
		}
		$lines[] = '';
		$lines[] = __( 'Approve or deny them here:', 'wpswings-ai-connect' );
		$lines[] = Menu::url( 'approvals' );
		self::send( $emails, $subject, implode( "\n", $lines ) );
	}

	/**
	 * The lines that describe one request: what, who, which app, when it expires.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return string[]
	 */
	private static function describe( array $job ): array {
		$requester = get_userdata( (int) ( $job['user_id'] ?? 0 ) );
		return array(
			/* translators: %s: what the AI app asked to do. */
			sprintf( __( 'Request: %s', 'wpswings-ai-connect' ), (string) ( $job['summary'] ?? '' ) ),
			/* translators: %s: user display name. */
			sprintf( __( 'Asked by: %s', 'wpswings-ai-connect' ), $requester ? $requester->display_name : __( 'Deleted user', 'wpswings-ai-connect' ) ),
			/* translators: %s: AI app name. */
			sprintf( __( 'AI app: %s', 'wpswings-ai-connect' ), self::app_name( $job ) ),
			/* translators: %s: date and time the request expires. */
			sprintf( __( 'Expires: %s', 'wpswings-ai-connect' ), self::when( (string) ( $job['expires_at'] ?? '' ) ) ),
		);
	}

	/**
	 * Who gets the email: every approver, through the recipients filter.
	 *
	 * @param array<string, mixed> $job The job (for a group, the newest).
	 * @return string[]
	 */
	private static function recipients( array $job ): array {
		$emails = array();
		foreach ( get_users(
			array(
				'capability' => Approvals::APPROVER_CAPABILITY,
				'fields'     => array( 'user_email' ),
			)
		) as $user ) {
			if ( is_email( $user->user_email ) ) {
				$emails[] = $user->user_email;
			}
		}
		/**
		 * Filters who gets the email about a new AI request waiting for approval.
		 *
		 * @since 0.1.0
		 * @param string[]             $emails Addresses. Default every administrator's. Empty sends nothing.
		 * @param array<string, mixed> $job    The job, as Approvals::job() returns it; for a grouped email, the newest.
		 */
		$filtered = (array) apply_filters( 'wps_ai_approval_email_recipients', array_unique( $emails ), $job );
		$out      = array();
		foreach ( $filtered as $email ) {
			if ( is_string( $email ) && is_email( $email ) ) {
				$out[] = $email;
			}
		}
		return $out;
	}

	/**
	 * The grouping window in seconds; 0 emails every request at once.
	 */
	private static function window(): int {
		/**
		 * Filters how long, after an emailed request, further requests are grouped into one email.
		 *
		 * @since 0.1.0
		 * @param int $seconds Seconds. Default 300. 0 sends one email per request.
		 */
		return max( 0, (int) apply_filters( 'wps_ai_approval_email_window', self::WINDOW ) );
	}

	/**
	 * Schedule the grouped email for the end of the window, once.
	 *
	 * @param int $until Window end (Unix time).
	 */
	private static function schedule( int $until ): void {
		if ( ! wp_next_scheduled( self::DIGEST_EVENT ) ) {
			wp_schedule_single_event( max( time() + 1, $until ), self::DIGEST_EVENT );
		}
	}

	/**
	 * The site name for subjects.
	 */
	private static function site(): string {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * The app name for the email.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $job Job.
	 */
	private static function app_name( array $job ): string {
		$client_id = (string) ( $job['client_id'] ?? '' );
		if ( '' === $client_id ) {
			return Context::METHOD_APP_PASSWORD === ( $job['auth_method'] ?? '' ) ? __( 'Application Password', 'wpswings-ai-connect' ) : __( 'Browser', 'wpswings-ai-connect' );
		}
		$row = ( new ClientRepository() )->row( $client_id );
		return null === $row ? $client_id : ClientRepository::from_row( $row )->name();
	}

	/**
	 * An ISO time in the site's date and time format.
	 *
	 * @since 0.1.0
	 * @param string $iso ISO 8601 time.
	 */
	private static function when( string $iso ): string {
		$time = strtotime( $iso );
		$text = false === $time ? false : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
		return false === $text ? $iso : $text;
	}

	/**
	 * One wp_mail() to each administrator, so no one sees the others' addresses.
	 *
	 * @since 0.1.0
	 * @param string[] $emails  Recipients.
	 * @param string   $subject Subject.
	 * @param string   $body    Plain-text body.
	 */
	private static function send( array $emails, string $subject, string $body ): void {
		foreach ( array_unique( $emails ) as $email ) {
			wp_mail( $email, $subject, $body );
		}
	}
}
