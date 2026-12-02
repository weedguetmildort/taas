<?php
/**
 * Send queued match emails in small, rate-limited batches.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Works through the notifications queue for the current cycle's term.
 *
 * The process() method sends one batch and is safe to call from anywhere at any time:
 *
 *   - A MySQL named lock lets only one request send at a time across every web node.
 *   - At most TAAS_MAIL_RATE_PER_MINUTE attempts are made in any minute.
 *   - Nothing is sent while mail is off, while any application in the term is
 *     still Pending, or to a group that has not been released.
 *   - Each email is built from the current matches when it is sent.
 *
 * It runs from WP-Cron, which reschedules itself every minute while emails are
 * waiting, and from POST /notifications/process, which the admin page calls
 * while it is open, so sending never depends on WP-Cron alone.
 *
 * A failure is either the recipient's (a bad or rejected address: failed at
 * once, never retried) or the mail server's (anything else: retried later with
 * growing delays, and the batch stops so a server that is down is not hammered).
 * Telling them apart matters: a mail server outage must not mark everyone failed.
 */
final class TAAS_Notification_Sender {

	/**
	 * WP-Cron hook that sends the next batch.
	 */
	public const CRON_HOOK = 'taas_send_notifications';

	/**
	 * Most emails one batch tries.
	 */
	private const BATCH_MAX = 50;

	/**
	 * Attempts before a mail server failure becomes a failed email.
	 */
	private const MAX_ATTEMPTS = 5;

	/**
	 * Minutes to wait before each retry, by attempts so far. The last applies to every later attempt.
	 */
	private const BACKOFF_MINUTES = array( 1, 5, 15, 60 );

	/**
	 * Seconds one batch may spend sending, so a request stays well inside PHP's time limit.
	 */
	public const DEFAULT_TIME_BUDGET = 20;

	/**
	 * Notifications table.
	 *
	 * @var TAAS_Notification_Repository
	 */
	private TAAS_Notification_Repository $notifications;

	/**
	 * Applications table.
	 *
	 * @var TAAS_Application_Repository
	 */
	private TAAS_Application_Repository $applications;

	/**
	 * Create the sender.
	 */
	public function __construct() {
		$this->notifications = new TAAS_Notification_Repository();
		$this->applications  = new TAAS_Application_Repository();
	}

	/**
	 * Hook the WP-Cron job and the SMTP settings in.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run_scheduled' ) );
		add_action( 'phpmailer_init', array( TAAS_Mail_Config::class, 'configure_phpmailer' ) );
	}

	/**
	 * Schedule a batch through WP-Cron, unless one is already scheduled.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	public static function schedule( int $delay = 0 ): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
		}
	}

	/**
	 * WP-Cron callback: send a batch, and come back in a minute while emails are waiting.
	 *
	 * @return void
	 */
	public static function run_scheduled(): void {
		try {
			$result = ( new self() )->process();
		} catch ( RuntimeException | InvalidArgumentException $e ) {
			TAAS_Logger::error( $e->getMessage(), array( 'job' => self::CRON_HOOK ) );
			self::schedule( MINUTE_IN_SECONDS );
			return;
		}

		// Blocked and off need the admin to act first; their next send or page visit starts it again.
		if ( $result['remaining'] > 0 && in_array( $result['state'], array( 'sent', 'throttled', 'busy', 'waiting' ), true ) ) {
			self::schedule( MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Send one batch.
	 *
	 * The state is one of:
	 *   off        Mail is off (TAAS_MAIL_MODE), so nothing was sent.
	 *   busy       Another request is sending right now.
	 *   no_cycle   No application cycle is set; anything queued was cancelled.
	 *   blocked    Applications in the term are still Pending, so nothing was sent.
	 *   throttled  The rate limit for this minute is used up.
	 *   waiting    Emails are queued, but none is due yet (they are waiting to retry).
	 *   sent       A batch was attempted; see the counts.
	 *   idle       Nothing is queued.
	 *
	 * @param int $time_budget Seconds to spend sending, at most.
	 * @return array{state: string, sent: int, failed: int, retrying: int, cancelled: int, remaining: int}
	 * @throws RuntimeException If a query fails.
	 */
	public function process( int $time_budget = self::DEFAULT_TIME_BUDGET ): array {
		$result = array(
			'state'     => 'idle',
			'sent'      => 0,
			'failed'    => 0,
			'retrying'  => 0,
			'cancelled' => 0,
			'remaining' => 0,
		);

		$cycle = ( new TAAS_Application_Cycle_Repository() )->current();

		if ( ! TAAS_Mail_Config::enabled() ) {
			$result['remaining'] = null === $cycle ? 0 : $this->notifications->count_queued( $cycle->cycle_semester, $cycle->cycle_year );

			return array( 'state' => 'off' ) + $result;
		}

		if ( ! $this->notifications->acquire_send_lock() ) {
			return array( 'state' => 'busy' ) + $result;
		}

		try {
			$this->notifications->fail_interrupted( __( 'Sending was interrupted, so this email may or may not have gone out. Check before sending it again.', 'taas-core' ) );

			if ( null === $cycle ) {
				$result['cancelled'] = $this->notifications->cancel_queued_outside( null, null, __( 'No application cycle is set.', 'taas-core' ) );

				return array( 'state' => 'no_cycle' ) + $result;
			}

			$semester = $cycle->cycle_semester;
			$year     = $cycle->cycle_year;

			$result['cancelled'] = $this->notifications->cancel_queued_outside( $semester, $year, __( 'The term is no longer the current application cycle.', 'taas-core' ) );
			$result['state']     = $this->send_batch( $cycle, $time_budget, $result );
			$result['remaining'] = $this->notifications->count_queued( $semester, $year );

			return $result;
		} finally {
			$this->notifications->release_send_lock();
		}
	}

	/**
	 * Send what is due now, within the rate limit and time budget, counting outcomes into $result.
	 *
	 * @param TAAS_Application_Cycle $cycle       Current cycle.
	 * @param int                    $time_budget Seconds to spend sending, at most.
	 * @param array                  $result      Counts, updated in place.
	 * @return string The state, see process().
	 * @throws RuntimeException If a query fails.
	 */
	private function send_batch( TAAS_Application_Cycle $cycle, int $time_budget, array &$result ): string {
		$semester = $cycle->cycle_semester;
		$year     = $cycle->cycle_year;

		if ( 0 === $this->notifications->count_queued( $semester, $year ) ) {
			return 'idle';
		}

		if ( $this->applications->progress_for_term( $semester, $year )['applications_pending'] > 0 ) {
			return 'blocked';
		}

		$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$budget = TAAS_Mail_Config::rate_per_minute() - $this->notifications->attempts_since( $now->modify( '-60 seconds' ) );

		if ( $budget <= 0 ) {
			return 'throttled';
		}

		$due = $this->notifications->due( $semester, $year, $now, min( $budget, self::BATCH_MAX ) );

		if ( empty( $due ) ) {
			return 'waiting';
		}

		$targets = TAAS_Notification_Messages::targets( $this->applications->notification_rows( $semester, $year ) );
		$context = self::context( $cycle );
		$started = microtime( true );

		foreach ( $due as $notification ) {
			if ( microtime( true ) - $started > $time_budget ) {
				break;
			}

			$outcome = $this->send_one( $notification, $targets, $cycle, $context );
			++$result[ $outcome ];

			// The mail server failed: stop, and let the retry delay pass before trying anyone else.
			if ( 'retrying' === $outcome ) {
				break;
			}
		}

		return 'sent';
	}

	/**
	 * Build and send one queued email, and record how it went.
	 *
	 * @param TAAS_Notification      $notification Queued row.
	 * @param array                  $targets      TAAS_Notification_Messages::targets() for the term.
	 * @param TAAS_Application_Cycle $cycle        Current cycle.
	 * @param array                  $context      See TAAS_Notification_Messages::message().
	 * @return string sent, failed, retrying or cancelled.
	 * @throws RuntimeException If a query fails.
	 */
	private function send_one( TAAS_Notification $notification, array $targets, TAAS_Application_Cycle $cycle, array $context ): string {
		$id         = (int) $notification->notification_id;
		$now        = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$to_student = $notification->kind->is_for_students();
		$target     = $targets[ $to_student ? 'students' : 'professors' ][ $notification->target_key() ] ?? null;

		if ( ! ( $to_student ? $cycle->students_released( $now ) : $cycle->professors_released( $now ) ) ) {
			$this->notifications->mark_finished( $id, $notification->kind, TAAS_Notification_Status::Cancelled, null, null, __( 'This group has not been released.', 'taas-core' ), $now );

			return 'cancelled';
		}

		if ( null === $target ) {
			$this->notifications->mark_finished( $id, $notification->kind, TAAS_Notification_Status::Cancelled, null, null, __( 'No email applies any more: the course has no matches, or the student has no decided application.', 'taas-core' ), $now );

			return 'cancelled';
		}

		$recipient = TAAS_Notification_Messages::recipient( $target );
		$hash      = TAAS_Notification_Messages::hash( $target );

		if ( ! TAAS_Mail_Config::is_valid_email( $recipient ) ) {
			$this->notifications->mark_finished( $id, $target['kind'], TAAS_Notification_Status::Failed, $recipient, $hash, __( 'The recipient\'s address is not a valid email address.', 'taas-core' ), $now );

			return 'failed';
		}

		$attempts = $notification->attempts + 1;
		$this->notifications->mark_sending( $id, $attempts, $now );

		$error = $this->deliver( $recipient, TAAS_Notification_Messages::message( $target, $context ), $id );

		if ( null === $error ) {
			$status = null === TAAS_Mail_Config::redirect_to() ? TAAS_Notification_Status::Sent : TAAS_Notification_Status::Redirected;
			$this->notifications->mark_finished( $id, $target['kind'], $status, $recipient, $hash, null, $now );

			return 'sent';
		}

		if ( self::is_recipient_error( $error ) || $attempts >= self::MAX_ATTEMPTS ) {
			$this->notifications->mark_finished( $id, $target['kind'], TAAS_Notification_Status::Failed, $recipient, $hash, $error, $now );

			return 'failed';
		}

		$this->notifications->mark_retry( $id, $now->modify( '+' . self::backoff_minutes( $attempts ) . ' minutes' ), $error );

		return 'retrying';
	}

	/**
	 * Hand one email to wp_mail(), with a plain-text part.
	 *
	 * @param string $recipient       Recipient's address.
	 * @param array  $message         subject, text, html from TAAS_Notification_Messages::message().
	 * @param int    $notification_id Row id, sent as a header so a bounce can be traced back.
	 * @return string|null Why it failed, or null if the mail server accepted it.
	 */
	private function deliver( string $recipient, array $message, int $notification_id ): ?string {
		$to       = $recipient;
		$subject  = $message['subject'];
		$redirect = TAAS_Mail_Config::redirect_to();

		if ( null !== $redirect ) {
			$to      = $redirect;
			$subject = '[TAAS test for ' . $recipient . '] ' . $subject;
		}

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'X-TAAS-Notification-Id: ' . $notification_id,
		);

		$from = TAAS_Mail_Config::from_email();

		if ( null !== $from ) {
			$headers[] = sprintf( 'From: %s <%s>', TAAS_Mail_Config::from_name(), $from );
		}

		$reply_to = TAAS_Mail_Config::reply_to();

		if ( null !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		$error      = null;
		$on_failure = static function ( WP_Error $failure ) use ( &$error ): void {
			$error = $failure->get_error_message();
		};
		$plain_text = static function ( $phpmailer ) use ( $message ): void {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own property name.
			$phpmailer->AltBody = $message['text'];
		};

		add_action( 'wp_mail_failed', $on_failure );
		add_action( 'phpmailer_init', $plain_text );

		try {
			$sent = wp_mail( $to, $subject, $message['html'], $headers );
		} finally {
			remove_action( 'wp_mail_failed', $on_failure );
			remove_action( 'phpmailer_init', $plain_text );
		}

		if ( $sent ) {
			return null;
		}

		return null === $error || '' === $error ? 'wp_mail() could not send the email.' : $error;
	}

	/**
	 * What the emails need besides their target.
	 *
	 * @param TAAS_Application_Cycle $cycle Current cycle.
	 * @return array See TAAS_Notification_Messages::message().
	 */
	private static function context( TAAS_Application_Cycle $cycle ): array {
		return array(
			'term'           => $cycle->cycle_semester->label() . ' ' . $cycle->cycle_year,
			'signature'      => TAAS_Mail_Config::from_name(),
			'invite_replies' => null !== TAAS_Mail_Config::reply_to(),
			'professor_url'  => TAAS_Pages::url( 'professor-homepage' ),
			'student_url'    => TAAS_Pages::url( 'check-application-status' ),
		);
	}

	/**
	 * Whether a send error is about the recipient rather than the mail server.
	 *
	 * PHPMailer and SMTP servers word these differently, so this matches the
	 * usual phrases and permanent 5.1.x recipient codes. Anything else counts as
	 * a mail server problem and is retried. A policy refusal (5.7.x, such as
	 * "relaying denied") names the recipient too, but it is the server refusing
	 * us, so it would refuse everyone: it is a mail server problem.
	 *
	 * @param string $error Error from wp_mail_failed.
	 * @return bool
	 */
	public static function is_recipient_error( string $error ): bool {
		if ( 1 === preg_match( '/\b5\.7\.[0-9]+\b|relay/i', $error ) ) {
			return false;
		}

		return 1 === preg_match(
			'/invalid address|recipients? failed|at least one recipient|recipient address rejected|user unknown|no such user|mailbox (unavailable|not found)|\b5\.1\.[0-9]+\b/i',
			$error
		);
	}

	/**
	 * Minutes to wait before the next attempt.
	 *
	 * @param int $attempts Attempts made so far, 1 or more.
	 * @return int
	 */
	public static function backoff_minutes( int $attempts ): int {
		$steps = self::BACKOFF_MINUTES;

		return $steps[ min( max( $attempts, 1 ), count( $steps ) ) - 1 ];
	}
}
