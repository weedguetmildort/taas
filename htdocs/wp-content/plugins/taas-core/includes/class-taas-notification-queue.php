<?php
/**
 * Queue match emails and report where each one is.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Decides which emails to queue, and each course's and student's email status.
 *
 * Queuing only adds rows; TAAS_Notification_Sender sends them. A target is
 * queued unless an email for it is already on its way, or (without resend) the
 * last email sent says exactly what it would say now.
 *
 * Status of a target, from its latest row:
 *
 *   not_sent    No email yet, or the last one was cancelled or only redirected to the test address.
 *   queued      Waiting to be sent.
 *   sending     Being sent right now.
 *   sent        Sent, and its matches have not changed since.
 *   changed     Sent, but its matches have changed since, so it is out of date.
 *   failed      The last attempt failed; last_error says why.
 */
final class TAAS_Notification_Queue {

	/**
	 * API timestamp format.
	 */
	private const API_DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

	/**
	 * Applications table, for the term's matches.
	 *
	 * @var TAAS_Application_Repository
	 */
	private TAAS_Application_Repository $applications;

	/**
	 * Notifications table.
	 *
	 * @var TAAS_Notification_Repository
	 */
	private TAAS_Notification_Repository $notifications;

	/**
	 * Courses table, for every course in the term.
	 *
	 * @var TAAS_Course_Repository
	 */
	private TAAS_Course_Repository $courses;

	/**
	 * Create the service.
	 */
	public function __construct() {
		$this->applications  = new TAAS_Application_Repository();
		$this->notifications = new TAAS_Notification_Repository();
		$this->courses       = new TAAS_Course_Repository();
	}

	/**
	 * Every email a term has, built from its current courses and applications.
	 *
	 * @param TAAS_Semester $semester Term's semester.
	 * @param int           $year     Term's year.
	 * @return array{professors: array<string, array>, students: array<string, array>} See TAAS_Notification_Messages::targets().
	 * @throws RuntimeException If a query fails.
	 */
	public function targets( TAAS_Semester $semester, int $year ): array {
		return TAAS_Notification_Messages::targets(
			$this->applications->notification_rows( $semester, $year ),
			$this->courses->notification_courses( $semester, $year )
		);
	}

	/**
	 * Queue emails for a term.
	 *
	 * With no ids, every target in the groups asked for. With ids, only those
	 * courses' professor emails and those students' emails, in the groups asked for.
	 *
	 * @param TAAS_Semester $semester      Term's semester.
	 * @param int           $year          Term's year.
	 * @param bool          $professors    Include professor emails.
	 * @param bool          $students      Include student emails.
	 * @param int[]|null    $course_ids    Only these courses, or null.
	 * @param string[]|null $student_ufids Only these students, or null.
	 * @param bool          $resend        Queue even when the last email sent says the same.
	 * @param int|null      $user_id       WordPress user id of the admin queuing them.
	 * @return array{queued: int, unchanged: int, in_progress: int, not_found: array{course_ids: int[], student_ufids: string[]}}
	 * @throws RuntimeException If a query fails.
	 */
	public function queue( TAAS_Semester $semester, int $year, bool $professors, bool $students, ?array $course_ids = null, ?array $student_ufids = null, bool $resend = false, ?int $user_id = null ): array {
		$targets = $this->targets( $semester, $year );
		$latest  = $this->notifications->latest_for_term( $semester, $year );
		$all     = null === $course_ids && null === $student_ufids;

		$wanted    = array();
		$not_found = array(
			'course_ids'    => array(),
			'student_ufids' => array(),
		);

		if ( $professors && ( $all || null !== $course_ids ) ) {
			foreach ( $all ? array_keys( $targets['professors'] ) : array_map( array( TAAS_Notification::class, 'course_key' ), $course_ids ) as $key ) {
				if ( isset( $targets['professors'][ $key ] ) ) {
					$wanted[ $key ] = $targets['professors'][ $key ];
				} else {
					$not_found['course_ids'][] = (int) substr( $key, 1 );
				}
			}
		}

		if ( $students && ( $all || null !== $student_ufids ) ) {
			foreach ( $all ? array_keys( $targets['students'] ) : array_map( array( TAAS_Notification::class, 'student_key' ), $student_ufids ) as $key ) {
				if ( isset( $targets['students'][ $key ] ) ) {
					$wanted[ $key ] = $targets['students'][ $key ];
				} else {
					$not_found['student_ufids'][] = substr( $key, 1 );
				}
			}
		}

		$counts = array(
			'queued'      => 0,
			'unchanged'   => 0,
			'in_progress' => 0,
		);
		$rows   = array();
		$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		foreach ( $wanted as $key => $target ) {
			$decision = self::decide( TAAS_Notification_Messages::hash( $target ), $latest[ $key ] ?? null, $resend );

			if ( 'queue' !== $decision ) {
				++$counts[ $decision ];
				continue;
			}

			$is_course = TAAS_Notification_Kind::Professor_Course === $target['kind'];
			$rows[]    = new TAAS_Notification(
				null,
				$target['kind'],
				$semester,
				$year,
				$is_course ? $target['course_id'] : null,
				$is_course ? null : $target['student_ufid'],
				TAAS_Notification_Status::Queued,
				$now,
				$user_id
			);
		}

		$counts['queued'] = $this->notifications->queue_many( $rows );

		return $counts + array( 'not_found' => $not_found );
	}

	/**
	 * Whether to queue a target now.
	 *
	 * @param string                 $current_hash Hash of what the email would say now.
	 * @param TAAS_Notification|null $latest       The target's latest row, or null.
	 * @param bool                   $resend       Queue even when the last email sent says the same.
	 * @return string queue, in_progress (already queued or sending) or unchanged (sent and the same).
	 */
	public static function decide( string $current_hash, ?TAAS_Notification $latest, bool $resend ): string {
		if ( null !== $latest && $latest->status->is_active() ) {
			return 'in_progress';
		}

		if ( ! $resend && 'sent' === self::target_status( $current_hash, $latest ) ) {
			return 'unchanged';
		}

		return 'queue';
	}

	/**
	 * A target's status, see the class docblock.
	 *
	 * @param string                 $current_hash Hash of what the email would say now.
	 * @param TAAS_Notification|null $latest       The target's latest row, or null.
	 * @return string
	 */
	public static function target_status( string $current_hash, ?TAAS_Notification $latest ): string {
		return match ( $latest?->status ) {
			null, TAAS_Notification_Status::Cancelled, TAAS_Notification_Status::Redirected => 'not_sent',
			TAAS_Notification_Status::Queued  => 'queued',
			TAAS_Notification_Status::Sending => 'sending',
			TAAS_Notification_Status::Failed  => 'failed',
			TAAS_Notification_Status::Sent    => hash_equals( (string) $latest->content_hash, $current_hash ) ? 'sent' : 'changed',
		};
	}

	/**
	 * Every course and student with an email in a term, with its status.
	 *
	 * @param TAAS_Semester $semester Term's semester.
	 * @param int           $year     Term's year.
	 * @return array{professors: list<array>, students: list<array>}
	 * @throws RuntimeException If a query fails.
	 */
	public function overview( TAAS_Semester $semester, int $year ): array {
		$targets = $this->targets( $semester, $year );
		$latest  = $this->notifications->latest_for_term( $semester, $year );

		$professors = array();

		foreach ( $targets['professors'] as $key => $target ) {
			$professors[] = array(
				'course_id'       => $target['course_id'],
				'course_code'     => $target['course_code'],
				'course_name'     => $target['course_name'],
				'professor_name'  => $target['professor_name'],
				'professor_email' => $target['professor_email'],
				'tas'             => count( $target['tas'] ),
				'status'          => self::target_status( TAAS_Notification_Messages::hash( $target ), $latest[ $key ] ?? null ),
				'last'            => self::describe( $latest[ $key ] ?? null ),
			);
		}

		$students = array();

		foreach ( $targets['students'] as $key => $target ) {
			$students[] = array(
				'student_ufid'  => $target['student_ufid'],
				'student_name'  => $target['student_name'],
				'student_email' => $target['student_email'],
				'kind'          => $target['kind']->value,
				'courses'       => count( $target['courses'] ),
				'status'        => self::target_status( TAAS_Notification_Messages::hash( $target ), $latest[ $key ] ?? null ),
				'last'          => self::describe( $latest[ $key ] ?? null ),
			);
		}

		usort( $students, static fn( array $a, array $b ) => array( $a['student_name'], $a['student_ufid'] ) <=> array( $b['student_name'], $b['student_ufid'] ) );

		return array(
			'professors' => $professors,
			'students'   => $students,
		);
	}

	/**
	 * A target's latest row in the shape the API sends, or null.
	 *
	 * @param TAAS_Notification|null $notification Latest row.
	 * @return array|null
	 */
	private static function describe( ?TAAS_Notification $notification ): ?array {
		if ( null === $notification ) {
			return null;
		}

		return array(
			'notification_id' => $notification->notification_id,
			'kind'            => $notification->kind->value,
			'status'          => $notification->status->value,
			'recipient_email' => $notification->recipient_email,
			'attempts'        => $notification->attempts,
			'last_error'      => $notification->last_error,
			'queued_at'       => $notification->queued_at->format( self::API_DATE_FORMAT ),
			'sent_at'         => $notification->sent_at?->format( self::API_DATE_FORMAT ),
		);
	}
}
