<?php
/**
 * Repository for the notifications table.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Data access for queued match emails.
 *
 * The table is a history: queuing adds rows and sending updates them, so the
 * latest row for a course or student is its current state. Every write here
 * names its row by id, and the send lock keeps two web nodes from sending at once.
 */
final class TAAS_Notification_Repository extends TAAS_Repository {

	/**
	 * Rows per multi-row INSERT, to keep each statement well under max_allowed_packet.
	 */
	private const INSERT_CHUNK = 500;

	/**
	 * Column format for dates.
	 */
	private const DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Bare table name.
	 *
	 * @return string
	 */
	protected function bare_table(): string {
		return 'notifications';
	}

	/**
	 * Primary key column.
	 *
	 * @return string
	 */
	protected function primary_key(): string {
		return 'notification_id';
	}

	/**
	 * Row class.
	 *
	 * @return class-string
	 */
	protected function row_class(): string {
		return TAAS_Notification::class;
	}

	/**
	 * Insert new queued rows, a chunk per statement.
	 *
	 * @param TAAS_Notification[] $notifications New rows, without ids.
	 * @return int Rows inserted.
	 * @throws RuntimeException If an insert fails.
	 */
	public function queue_many( array $notifications ): int {
		global $wpdb;

		$inserted = 0;

		foreach ( array_chunk( $notifications, self::INSERT_CHUNK ) as $chunk ) {
			$values = array();
			$args   = array( $this->table() );

			foreach ( $chunk as $notification ) {
				// prepare() has no NULL placeholder, so NULLs are written as literals.
				$values[] = '(%s, %d, %d, '
					. ( null === $notification->course_id ? 'NULL' : '%d' ) . ', '
					. ( null === $notification->student_ufid ? 'NULL' : '%s' ) . ', %s, 0, '
					. ( null === $notification->queued_by ? 'NULL' : '%d' ) . ', %s)';

				array_push( $args, $notification->kind->value, $notification->semester->value, $notification->year );

				if ( null !== $notification->course_id ) {
					$args[] = $notification->course_id;
				}

				if ( null !== $notification->student_ufid ) {
					$args[] = $notification->student_ufid;
				}

				$args[] = TAAS_Notification_Status::Queued->value;

				if ( null !== $notification->queued_by ) {
					$args[] = $notification->queued_by;
				}

				$args[] = $notification->queued_at->format( self::DATE_FORMAT );
			}

			$result = $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only fixed placeholder tuples and NULL literals are joined in; every value is bound.
				$wpdb->prepare( 'INSERT INTO %i (kind, semester, year, course_id, student_ufid, status, attempts, queued_by, queued_at) VALUES ' . implode( ', ', $values ), ...$args )
			);

			if ( false === $result ) {
				throw new RuntimeException( 'Insert into notifications failed: ' . esc_html( $wpdb->last_error ) );
			}

			$inserted += (int) $result;
		}

		return $inserted;
	}

	/**
	 * The latest row for each course and student in a term, keyed by TAAS_Notification::target_key().
	 *
	 * @param TAAS_Semester $semester Term's semester.
	 * @param int           $year     Term's year.
	 * @return array<string, TAAS_Notification>
	 * @throws RuntimeException If the query fails.
	 */
	public function latest_for_term( TAAS_Semester $semester, int $year ): array {
		global $wpdb;

		// A professor row has no student_ufid and a student row no course_id, so this groups by target.
		$rows = $this->select_rows(
			$wpdb->prepare(
				'SELECT n.* FROM %i n INNER JOIN ('
				. 'SELECT MAX(notification_id) AS notification_id FROM %i'
				. ' WHERE semester = %d AND year = %d GROUP BY course_id, student_ufid'
				. ') latest ON latest.notification_id = n.notification_id',
				$this->table(),
				$this->table(),
				$semester->value,
				$year
			)
		);

		$latest = array();

		foreach ( $rows as $row ) {
			$notification = TAAS_Notification::from_row( $row );

			$latest[ $notification->target_key() ] = $notification;
		}

		return $latest;
	}

	/**
	 * Queued rows in a term that are due now, oldest first.
	 *
	 * @param TAAS_Semester     $semester Term's semester.
	 * @param int               $year     Term's year.
	 * @param DateTimeImmutable $now      Current time, UTC.
	 * @param int               $limit    Most rows to return.
	 * @return TAAS_Notification[]
	 * @throws RuntimeException If the query fails.
	 */
	public function due( TAAS_Semester $semester, int $year, DateTimeImmutable $now, int $limit ): array {
		global $wpdb;

		$rows = $this->select_rows(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE semester = %d AND year = %d AND status = %s'
				. ' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)'
				. ' ORDER BY notification_id LIMIT %d',
				$this->table(),
				$semester->value,
				$year,
				TAAS_Notification_Status::Queued->value,
				$now->format( self::DATE_FORMAT ),
				max( 1, $limit )
			)
		);

		return array_map( array( TAAS_Notification::class, 'from_row' ), $rows );
	}

	/**
	 * How many rows in a term are still queued, due or not.
	 *
	 * @param TAAS_Semester $semester Term's semester.
	 * @param int           $year     Term's year.
	 * @return int
	 * @throws RuntimeException If the query fails.
	 */
	public function count_queued( TAAS_Semester $semester, int $year ): int {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE semester = %d AND year = %d AND status = %s',
				$this->table(),
				$semester->value,
				$year,
				TAAS_Notification_Status::Queued->value
			)
		);

		$this->check_error();

		return (int) $count;
	}

	/**
	 * How many send attempts have been made since a time, for the rate limit.
	 *
	 * @param DateTimeImmutable $since Start of the window, UTC.
	 * @return int
	 * @throws RuntimeException If the query fails.
	 */
	public function attempts_since( DateTimeImmutable $since ): int {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE last_attempt_at >= %s',
				$this->table(),
				$since->format( self::DATE_FORMAT )
			)
		);

		$this->check_error();

		return (int) $count;
	}

	/**
	 * Mark every row left in sending as failed.
	 *
	 * Only one run sends at a time, so a row still sending when a run starts
	 * belongs to a run that died. It may or may not have gone out, so it is not
	 * retried by itself: the admin decides whether to send it again.
	 *
	 * @param string $error Why, for last_error.
	 * @return int Rows marked.
	 * @throws RuntimeException If the update fails.
	 */
	public function fail_interrupted( string $error ): int {
		return $this->update_where(
			array(
				'status'     => TAAS_Notification_Status::Failed->value,
				'last_error' => $error,
			),
			array( 'status' => TAAS_Notification_Status::Sending->value )
		);
	}

	/**
	 * Cancel every queued row outside a term, or every queued row when no term is given.
	 *
	 * @param TAAS_Semester|null $semester Term to keep, or null to cancel all.
	 * @param int|null           $year     Term to keep, or null to cancel all.
	 * @param string             $reason   Why, for last_error.
	 * @return int Rows cancelled.
	 * @throws RuntimeException If the update fails.
	 */
	public function cancel_queued_outside( ?TAAS_Semester $semester, ?int $year, string $reason ): int {
		global $wpdb;

		$keep = null === $semester || null === $year
			? ''
			: $wpdb->prepare( ' AND NOT (semester = %d AND year = %d)', $semester->value, $year );

		$cancelled = $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $keep is prepared above.
			$wpdb->prepare( 'UPDATE %i SET status = %s, last_error = %s WHERE status = %s', $this->table(), TAAS_Notification_Status::Cancelled->value, $reason, TAAS_Notification_Status::Queued->value ) . $keep
		);

		if ( false === $cancelled ) {
			throw new RuntimeException( 'Update of notifications failed: ' . esc_html( $wpdb->last_error ) );
		}

		return (int) $cancelled;
	}

	/**
	 * Mark a row as being sent, so a run that dies leaves it for fail_interrupted().
	 *
	 * @param int               $notification_id Row id.
	 * @param int               $attempts        Attempts including this one.
	 * @param DateTimeImmutable $now             Current time, UTC.
	 * @return void
	 * @throws RuntimeException If the update fails.
	 */
	public function mark_sending( int $notification_id, int $attempts, DateTimeImmutable $now ): void {
		$this->update_where(
			array(
				'status'          => TAAS_Notification_Status::Sending->value,
				'attempts'        => $attempts,
				'last_attempt_at' => $now->format( self::DATE_FORMAT ),
			),
			array( 'notification_id' => $notification_id )
		);
	}

	/**
	 * Record how sending a row ended.
	 *
	 * @param int                      $notification_id Row id.
	 * @param TAAS_Notification_Kind   $kind            The email actually built, which can differ from the one queued.
	 * @param TAAS_Notification_Status $status          Sent, Redirected, Failed or Cancelled.
	 * @param string|null              $recipient_email Address it went to.
	 * @param string|null              $content_hash    Fingerprint of what it said.
	 * @param string|null              $error           Why it failed, or null.
	 * @param DateTimeImmutable        $now             Current time, UTC.
	 * @return void
	 * @throws RuntimeException If the update fails.
	 */
	public function mark_finished( int $notification_id, TAAS_Notification_Kind $kind, TAAS_Notification_Status $status, ?string $recipient_email, ?string $content_hash, ?string $error, DateTimeImmutable $now ): void {
		$delivered = TAAS_Notification_Status::Sent === $status || TAAS_Notification_Status::Redirected === $status;

		$this->update_where(
			array(
				'kind'            => $kind->value,
				'status'          => $status->value,
				'recipient_email' => $recipient_email,
				'content_hash'    => $content_hash,
				'last_error'      => null === $error ? null : mb_substr( $error, 0, 1000 ),
				'next_attempt_at' => null,
				'sent_at'         => $delivered ? $now->format( self::DATE_FORMAT ) : null,
			),
			array( 'notification_id' => $notification_id )
		);
	}

	/**
	 * Put a row back in the queue after the mail server failed, to try again later.
	 *
	 * @param int               $notification_id Row id.
	 * @param DateTimeImmutable $next_attempt_at When to try again, UTC.
	 * @param string            $error           Why the attempt failed.
	 * @return void
	 * @throws RuntimeException If the update fails.
	 */
	public function mark_retry( int $notification_id, DateTimeImmutable $next_attempt_at, string $error ): void {
		$this->update_where(
			array(
				'status'          => TAAS_Notification_Status::Queued->value,
				'last_error'      => mb_substr( $error, 0, 1000 ),
				'next_attempt_at' => $next_attempt_at->format( self::DATE_FORMAT ),
			),
			array( 'notification_id' => $notification_id )
		);
	}

	/**
	 * Take the send lock without waiting.
	 *
	 * A MySQL named lock, so it holds across every web node sharing the
	 * database, and MySQL frees it if the request dies. See TAAS_DB::acquire_install_lock().
	 *
	 * @return bool True if this request now holds the lock.
	 */
	public function acquire_send_lock(): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) );
	}

	/**
	 * Release the send lock.
	 *
	 * @return void
	 */
	public function release_send_lock(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * A lock name unique to this site on a shared MySQL server, within its 64 characters.
	 *
	 * @return string
	 */
	private static function lock_name(): string {
		global $wpdb;

		return 'taas_mail_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );
	}
}
