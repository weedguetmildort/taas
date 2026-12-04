<?php
/**
 * Row type for the notifications table.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Row from the notifications table: one email about a term's results.
 *
 * A professor_course email is about course_id and a student email is about
 * student_ufid; the other is null. Immutable. from_row() accepts a row from
 * $wpdb (object or ARRAY_A) and to_row() returns column => value. All dates are UTC.
 */
final class TAAS_Notification {

	/**
	 * Column format for dates.
	 */
	private const DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Create a notification row.
	 *
	 * @param int|null                 $notification_id Auto-increment id; null on a new, unsaved record.
	 * @param TAAS_Notification_Kind   $kind            Which email this is.
	 * @param TAAS_Semester            $semester        Term's semester.
	 * @param int                      $year            Term's year.
	 * @param int|null                 $course_id       Course a professor email is about.
	 * @param string|null              $student_ufid    Student a student email is about.
	 * @param TAAS_Notification_Status $status          Where the email is.
	 * @param DateTimeImmutable        $queued_at       When the admin queued it.
	 * @param int|null                 $queued_by       WordPress user id of the admin who queued it.
	 * @param string|null              $recipient_email Address it went to, once sent.
	 * @param string|null              $content_hash    Fingerprint of what it said, once sent.
	 * @param int                      $attempts        Send attempts so far.
	 * @param string|null              $last_error      Why the last attempt failed.
	 * @param DateTimeImmutable|null   $next_attempt_at When to try again; null for as soon as possible.
	 * @param DateTimeImmutable|null   $last_attempt_at When it was last tried.
	 * @param DateTimeImmutable|null   $sent_at         When the mail server accepted it.
	 * @throws InvalidArgumentException If the ids do not fit the kind, or the year is invalid.
	 */
	public function __construct(
		public readonly ?int $notification_id,
		public readonly TAAS_Notification_Kind $kind,
		public readonly TAAS_Semester $semester,
		public readonly int $year,
		public readonly ?int $course_id,
		public readonly ?string $student_ufid,
		public readonly TAAS_Notification_Status $status,
		public readonly DateTimeImmutable $queued_at,
		public readonly ?int $queued_by = null,
		public readonly ?string $recipient_email = null,
		public readonly ?string $content_hash = null,
		public readonly int $attempts = 0,
		public readonly ?string $last_error = null,
		public readonly ?DateTimeImmutable $next_attempt_at = null,
		public readonly ?DateTimeImmutable $last_attempt_at = null,
		public readonly ?DateTimeImmutable $sent_at = null,
	) {
		TAAS_Guard::year( 'year', $year );

		if ( $kind->is_for_students() ) {
			TAAS_Guard::ufid( 'student_ufid', (string) $student_ufid );

			if ( null !== $course_id ) {
				throw new InvalidArgumentException( 'A student notification has no course_id.' );
			}
		} else {
			if ( null === $course_id || null !== $student_ufid ) {
				throw new InvalidArgumentException( 'A professor notification is about one course and no student.' );
			}

			TAAS_Guard::course_id( 'course_id', $course_id );
		}
	}

	/**
	 * Build an instance from a database row.
	 *
	 * @param array|object $row Database row.
	 * @throws UnexpectedValueException If kind, status or semester is invalid.
	 */
	public static function from_row( array|object $row ): self {
		$r = TAAS_Cast::row( $row );

		$kind     = TAAS_Notification_Kind::tryFrom( (string) ( $r['kind'] ?? '' ) );
		$status   = TAAS_Notification_Status::tryFrom( (string) ( $r['status'] ?? '' ) );
		$semester = TAAS_Cast::enum_or_null( TAAS_Semester::class, $r['semester'] ?? null );

		if ( null === $kind || null === $status || null === $semester ) {
			throw new UnexpectedValueException( 'Invalid notifications row: bad kind, status or semester.' );
		}

		$queued_at = TAAS_Cast::utc_datetime_or_null( $r['queued_at'] ?? null );

		if ( null === $queued_at ) {
			throw new UnexpectedValueException( 'Invalid notifications row: bad queued_at.' );
		}

		return new self(
			TAAS_Cast::int_or_null( $r['notification_id'] ?? null ),
			$kind,
			$semester,
			TAAS_Cast::int( $r['year'] ?? 0 ),
			TAAS_Cast::int_or_null( $r['course_id'] ?? null ),
			TAAS_Cast::string_or_null( $r['student_ufid'] ?? null ),
			$status,
			$queued_at,
			TAAS_Cast::int_or_null( $r['queued_by'] ?? null ),
			TAAS_Cast::string_or_null( $r['recipient_email'] ?? null ),
			TAAS_Cast::string_or_null( $r['content_hash'] ?? null ),
			TAAS_Cast::int( $r['attempts'] ?? 0 ),
			TAAS_Cast::string_or_null( $r['last_error'] ?? null ),
			TAAS_Cast::utc_datetime_or_null( $r['next_attempt_at'] ?? null ),
			TAAS_Cast::utc_datetime_or_null( $r['last_attempt_at'] ?? null ),
			TAAS_Cast::utc_datetime_or_null( $r['sent_at'] ?? null ),
		);
	}

	/**
	 * Return the row as column => value, ready for $wpdb->insert().
	 *
	 * The id is left out when null so the database assigns one.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		$row = array(
			'kind'            => $this->kind->value,
			'semester'        => $this->semester->value,
			'year'            => $this->year,
			'course_id'       => $this->course_id,
			'student_ufid'    => $this->student_ufid,
			'status'          => $this->status->value,
			'recipient_email' => $this->recipient_email,
			'content_hash'    => $this->content_hash,
			'attempts'        => $this->attempts,
			'last_error'      => $this->last_error,
			'queued_by'       => $this->queued_by,
			'queued_at'       => $this->queued_at->format( self::DATE_FORMAT ),
			'next_attempt_at' => $this->next_attempt_at?->format( self::DATE_FORMAT ),
			'last_attempt_at' => $this->last_attempt_at?->format( self::DATE_FORMAT ),
			'sent_at'         => $this->sent_at?->format( self::DATE_FORMAT ),
		);

		if ( null !== $this->notification_id ) {
			$row = array( 'notification_id' => $this->notification_id ) + $row;
		}

		return $row;
	}

	/**
	 * The key of what this email is about: c<course_id> or s<student_ufid>.
	 *
	 * Prefixed so UFIDs stay strings when used as array keys.
	 *
	 * @return string
	 */
	public function target_key(): string {
		return $this->kind->is_for_students() ? self::student_key( (string) $this->student_ufid ) : self::course_key( (int) $this->course_id );
	}

	/**
	 * The target key of a course's professor email, see target_key().
	 *
	 * @param int $course_id Course id.
	 * @return string
	 */
	public static function course_key( int $course_id ): string {
		return 'c' . $course_id;
	}

	/**
	 * The target key of a student's email, see target_key().
	 *
	 * @param string $student_ufid Student's UFID.
	 * @return string
	 */
	public static function student_key( string $student_ufid ): string {
		return 's' . $student_ufid;
	}
}
