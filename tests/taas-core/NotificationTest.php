<?php
/**
 * Tests for the match emails: who gets which, what they say, and when they are queued
 *
 * @package TAAS_Core
 */

// phpcs:disable Squiz.Commenting.FunctionComment, WordPress.Security.NonceVerification

use PHPUnit\Framework\TestCase;

if ( ! defined( 'TAAS_LOCAL_DEV' ) ) {
	define( 'TAAS_LOCAL_DEV', true );
}

require_once dirname( __DIR__ ) . '/support/class-wp-error.php';
require_once dirname( __DIR__ ) . '/support/class-taas-fake-wpdb.php';

/**
 * Check targets, messages, queue decisions and send error handling
 */
class NotificationTest extends TestCase {

	/**
	 * Original global, restored after each test
	 *
	 * @var mixed
	 */
	private $original_wpdb;

	/**
	 * Fake database for the test
	 *
	 * @var TAAS_Fake_Wpdb
	 */
	private TAAS_Fake_Wpdb $db;

	protected function setUp(): void {
		global $wpdb;

		$this->original_wpdb = $wpdb ?? null;
		$this->db            = new TAAS_Fake_Wpdb();
		$wpdb                = $this->db;
	}

	protected function tearDown(): void {
		global $wpdb;

		$wpdb = $this->original_wpdb;
	}

	/**
	 * One row as TAAS_Application_Repository::notification_rows() returns it
	 */
	private static function row( string $ufid, int $course_id, int $status, int $hours = 0, array $overrides = array() ): array {
		return $overrides + array(
			'student_ufid'    => $ufid,
			'student_name'    => 'Student ' . $ufid,
			'student_email'   => 's' . $ufid . '@ufl.edu',
			'match_status'    => $status,
			'assigned_hours'  => $hours,
			'course_id'       => $course_id,
			'course_code'     => 'COP' . $course_id,
			'course_name'     => 'Course ' . $course_id,
			'weekly_hours'    => 40,
			'professor_name'  => 'Dr. Prof ' . $course_id,
			'professor_email' => 'prof' . $course_id . '@ufl.edu',
		);
	}

	/**
	 * One course as TAAS_Course_Repository::notification_courses() returns it, matching row()'s course fields
	 */
	private static function course( int $course_id ): array {
		return array(
			'course_id'       => $course_id,
			'course_code'     => 'COP' . $course_id,
			'course_name'     => 'Course ' . $course_id,
			'weekly_hours'    => 40,
			'professor_name'  => 'Dr. Prof ' . $course_id,
			'professor_email' => 'prof' . $course_id . '@ufl.edu',
		);
	}

	/**
	 * The targets for these rows, in a term holding the given courses, or only the rows' courses
	 */
	private static function targets( array $rows, ?array $course_ids = null ): array {
		$course_ids ??= array_values( array_unique( array_column( $rows, 'course_id' ) ) );

		return TAAS_Notification_Messages::targets( $rows, array_map( array( self::class, 'course' ), $course_ids ) );
	}

	/**
	 * A term where student 1 is matched to two courses, 2 to one, 3 to none and 4 is undecided
	 */
	private static function term_rows(): array {
		return array(
			self::row( '00000001', 10, 2, 10 ),
			self::row( '00000002', 10, 2, 20 ),
			self::row( '00000003', 10, 3 ),
			self::row( '00000001', 20, 2, 5 ),
			self::row( '00000003', 20, 3 ),
			self::row( '00000004', 20, 1 ),
			self::row( '00000005', 30, 3 ),
		);
	}

	private static function context( bool $invite_replies = false ): array {
		return array(
			'term'           => 'Spring 2027',
			'signature'      => 'CISE TA Assignments',
			'invite_replies' => $invite_replies,
			'professor_url'  => 'https://taas.example/professor-homepage/',
			'student_url'    => 'https://taas.example/check-application-status/',
		);
	}

	private static function notification( TAAS_Notification_Status $status, ?string $hash = null ): TAAS_Notification {
		return new TAAS_Notification(
			5,
			TAAS_Notification_Kind::Student_Matched,
			TAAS_Semester::Spring,
			2027,
			null,
			'00000001',
			$status,
			new DateTimeImmutable( '2026-12-10 15:00:00', new DateTimeZone( 'UTC' ) ),
			null,
			null,
			$hash
		);
	}

	public function test_every_course_in_the_term_gets_one_professor_email(): void {
		$professors = self::targets( self::term_rows(), array( 10, 20, 30, 40 ) )['professors'];

		$this->assertSame( array( 'c10', 'c20', 'c30', 'c40' ), array_keys( $professors ) );
		$this->assertSame( array( 'Student 00000001', 'Student 00000002' ), array_column( $professors['c10']['tas'], 'student_name' ) );
		$this->assertSame( array( 'Student 00000001' ), array_column( $professors['c20']['tas'], 'student_name' ) );
		$this->assertSame( array(), $professors['c30']['tas'], 'Course 30 only has a rejected applicant' );
		$this->assertSame( array(), $professors['c40']['tas'], 'Course 40 has no applicants at all' );
		$this->assertSame( TAAS_Notification_Kind::Professor_Course, $professors['c40']['kind'] );
		$this->assertSame( 'prof40@ufl.edu', TAAS_Notification_Messages::recipient( $professors['c40'] ) );
	}

	public function test_a_course_with_no_ta_tells_its_professor(): void {
		$target  = self::targets( self::term_rows(), array( 10, 20, 30 ) )['professors']['c30'];
		$message = TAAS_Notification_Messages::message( $target, self::context() );

		$this->assertSame( 'TA assignments for COP30, Spring 2027', $message['subject'] );
		$this->assertStringContainsString( 'Hello Dr. Prof 30,', $message['text'] );
		$this->assertStringContainsString( 'No teaching assistants have been assigned to COP30 Course 30 for Spring 2027.', $message['text'] );
		$this->assertStringContainsString( 'https://taas.example/professor-homepage/', $message['text'] );
		$this->assertStringNotContainsString( 'In total', $message['text'] );
		$this->assertStringNotContainsString( '<ul>', $message['html'] );
	}

	public function test_a_first_ta_after_a_no_ta_email_makes_it_out_of_date(): void {
		$before = self::targets( array( self::row( '00000001', 10, 3 ) ) )['professors']['c10'];
		$after  = self::targets( array( self::row( '00000001', 10, 2, 10 ) ) )['professors']['c10'];

		$this->assertNotSame( TAAS_Notification_Messages::hash( $before ), TAAS_Notification_Messages::hash( $after ) );
	}

	public function test_each_decided_student_gets_one_email_listing_every_match(): void {
		$students = self::targets( self::term_rows() )['students'];

		$this->assertSame( TAAS_Notification_Kind::Student_Matched, $students['s00000001']['kind'] );
		$this->assertSame( array( 'COP10', 'COP20' ), array_column( $students['s00000001']['courses'], 'course_code' ) );
		$this->assertSame( TAAS_Notification_Kind::Student_Matched, $students['s00000002']['kind'] );
		$this->assertSame( TAAS_Notification_Kind::Student_Not_Selected, $students['s00000003']['kind'] );
		$this->assertSame( array(), $students['s00000003']['courses'] );
		$this->assertSame( TAAS_Notification_Kind::Student_Not_Selected, $students['s00000005']['kind'] );
		$this->assertArrayNotHasKey( 's00000004', $students, 'A Pending application with no match is not decided yet' );
	}

	public function test_a_student_matched_elsewhere_is_matched_even_with_a_pending_application(): void {
		$students = self::targets(
			array(
				self::row( '00000001', 10, 1 ),
				self::row( '00000001', 20, 2, 10 ),
			)
		)['students'];

		$this->assertSame( TAAS_Notification_Kind::Student_Matched, $students['s00000001']['kind'] );
		$this->assertCount( 1, $students['s00000001']['courses'] );
	}

	public function test_a_leading_zero_ufid_stays_a_string(): void {
		$students = self::targets( array( self::row( '01234567', 10, 3 ) ) )['students'];

		$this->assertSame( '01234567', $students['s01234567']['student_ufid'] );
	}

	public function test_the_hash_changes_when_what_the_email_says_changes(): void {
		$before = self::targets( self::term_rows() );
		$after  = self::targets( array_replace( self::term_rows(), array( 1 => self::row( '00000002', 10, 2, 15 ) ) ) );

		$this->assertSame( TAAS_Notification_Messages::hash( $before['students']['s00000001'] ), TAAS_Notification_Messages::hash( $after['students']['s00000001'] ) );
		$this->assertNotSame( TAAS_Notification_Messages::hash( $before['students']['s00000002'] ), TAAS_Notification_Messages::hash( $after['students']['s00000002'] ) );
		$this->assertNotSame( TAAS_Notification_Messages::hash( $before['professors']['c10'] ), TAAS_Notification_Messages::hash( $after['professors']['c10'] ) );
		$this->assertSame( 64, strlen( TAAS_Notification_Messages::hash( $before['professors']['c10'] ) ) );
	}

	public function test_a_new_address_alone_does_not_make_an_email_out_of_date(): void {
		$before = self::targets( array( self::row( '00000001', 10, 2, 10 ) ) )['students']['s00000001'];
		$after  = self::targets( array( self::row( '00000001', 10, 2, 10, array( 'student_email' => 'new@ufl.edu' ) ) ) )['students']['s00000001'];

		$this->assertSame( TAAS_Notification_Messages::hash( $before ), TAAS_Notification_Messages::hash( $after ) );
		$this->assertSame( 'new@ufl.edu', TAAS_Notification_Messages::recipient( $after ) );
	}

	public function test_the_professor_email_lists_each_ta_and_the_hours(): void {
		$target  = self::targets( self::term_rows() )['professors']['c10'];
		$message = TAAS_Notification_Messages::message( $target, self::context() );

		$this->assertSame( 'prof10@ufl.edu', TAAS_Notification_Messages::recipient( $target ) );
		$this->assertSame( 'TA assignments for COP10, Spring 2027', $message['subject'] );
		$this->assertStringContainsString( 'Hello Dr. Prof 10,', $message['text'] );
		$this->assertStringContainsString( '- Student 00000001 (s00000001@ufl.edu): 10 hours per week', $message['text'] );
		$this->assertStringContainsString( '- Student 00000002 (s00000002@ufl.edu): 20 hours per week', $message['text'] );
		$this->assertStringContainsString( 'In total, 30 of the course\'s 40 weekly TA hours are assigned.', $message['text'] );
		$this->assertStringContainsString( 'https://taas.example/professor-homepage/', $message['text'] );
		$this->assertStringContainsString( "Thank you,\nCISE TA Assignments", $message['text'] );
	}

	public function test_the_matched_student_email_lists_each_course_and_instructor(): void {
		$target  = self::targets( self::term_rows() )['students']['s00000001'];
		$message = TAAS_Notification_Messages::message( $target, self::context() );

		$this->assertSame( 'Your TA assignment for Spring 2027', $message['subject'] );
		$this->assertStringContainsString( '- COP10 Course 10: 10 hours per week. Instructor: Dr. Prof 10 (prof10@ufl.edu)', $message['text'] );
		$this->assertStringContainsString( '- COP20 Course 20: 5 hours per week. Instructor: Dr. Prof 20 (prof20@ufl.edu)', $message['text'] );
		$this->assertStringContainsString( 'https://taas.example/check-application-status/', $message['text'] );
	}

	public function test_the_not_selected_email_is_generic_and_kind(): void {
		$target  = self::targets( self::term_rows() )['students']['s00000003'];
		$message = TAAS_Notification_Messages::message( $target, self::context() );

		$this->assertSame( 'Your TA application for Spring 2027', $message['subject'] );
		$this->assertStringContainsString( 'Thank you for applying to be a teaching assistant for Spring 2027.', $message['text'] );
		$this->assertStringContainsString( 'encourage you to apply again', $message['text'] );

		foreach ( array( 'reject', 'denied', 'decline', 'unfortunately', 'not selected', 'COP10' ) as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( $word, $message['subject'] . $message['text'] . $message['html'] );
		}
	}

	public function test_replies_are_invited_only_when_a_reply_to_address_is_set(): void {
		$target = self::targets( self::term_rows() )['students']['s00000003'];

		$this->assertStringNotContainsString( 'reply to this email', TAAS_Notification_Messages::message( $target, self::context() )['text'] );
		$this->assertStringContainsString( 'reply to this email', TAAS_Notification_Messages::message( $target, self::context( true ) )['text'] );
	}

	public function test_the_reply_invitation_comes_after_the_link(): void {
		$target = self::targets( self::term_rows() )['professors']['c10'];
		$text   = TAAS_Notification_Messages::message( $target, self::context( true ) )['text'];

		$this->assertLessThan( strpos( $text, 'reply to this email' ), strpos( $text, 'https://taas.example/professor-homepage/' ) );
		$this->assertLessThan( strpos( $text, 'Thank you,' ), strpos( $text, 'reply to this email' ) );
	}

	public function test_the_html_escapes_every_value(): void {
		$target  = self::targets( array( self::row( '00000001', 10, 2, 10, array( 'student_name' => '<script>x</script>' ) ) ) )['students']['s00000001'];
		$message = TAAS_Notification_Messages::message( $target, self::context() );

		$this->assertStringNotContainsString( '<script>', $message['html'] );
		$this->assertStringContainsString( '&lt;script&gt;', $message['html'] );
		$this->assertStringContainsString( '<a href="https://taas.example/check-application-status/">', $message['html'] );
	}

	public function test_one_hour_is_singular(): void {
		$target = self::targets( array( self::row( '00000001', 10, 2, 1 ) ) )['students']['s00000001'];

		$this->assertStringContainsString( ': 1 hour per week.', TAAS_Notification_Messages::message( $target, self::context() )['text'] );
	}

	public function test_an_unknown_page_url_leaves_the_link_out(): void {
		$target  = self::targets( self::term_rows() )['students']['s00000001'];
		$message = TAAS_Notification_Messages::message( $target, array( 'student_url' => '' ) + self::context() );

		$this->assertStringNotContainsString( 'status page', $message['text'] );
		$this->assertStringNotContainsString( '<a ', $message['html'] );
	}

	public function test_a_target_is_queued_unless_on_its_way_or_already_sent_unchanged(): void {
		$hash = str_repeat( 'a', 64 );

		$this->assertSame( 'queue', TAAS_Notification_Queue::decide( $hash, null, false ) );
		$this->assertSame( 'in_progress', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Queued ), true ) );
		$this->assertSame( 'in_progress', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Sending ), false ) );
		$this->assertSame( 'unchanged', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Sent, $hash ), false ) );
		$this->assertSame( 'queue', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Sent, $hash ), true ), 'resend' );
		$this->assertSame( 'queue', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Sent, str_repeat( 'b', 64 ) ), false ), 'changed since sent' );
		$this->assertSame( 'queue', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Failed, $hash ), false ) );
		$this->assertSame( 'queue', TAAS_Notification_Queue::decide( $hash, self::notification( TAAS_Notification_Status::Redirected, $hash ), false ), 'a test send is not a real one' );
	}

	public function test_target_status_reports_changes_since_sending(): void {
		$hash = str_repeat( 'a', 64 );

		$this->assertSame( 'not_sent', TAAS_Notification_Queue::target_status( $hash, null ) );
		$this->assertSame( 'not_sent', TAAS_Notification_Queue::target_status( $hash, self::notification( TAAS_Notification_Status::Cancelled ) ) );
		$this->assertSame( 'not_sent', TAAS_Notification_Queue::target_status( $hash, self::notification( TAAS_Notification_Status::Redirected, $hash ) ) );
		$this->assertSame( 'queued', TAAS_Notification_Queue::target_status( $hash, self::notification( TAAS_Notification_Status::Queued ) ) );
		$this->assertSame( 'sent', TAAS_Notification_Queue::target_status( $hash, self::notification( TAAS_Notification_Status::Sent, $hash ) ) );
		$this->assertSame( 'changed', TAAS_Notification_Queue::target_status( $hash, self::notification( TAAS_Notification_Status::Sent, str_repeat( 'b', 64 ) ) ) );
		$this->assertSame( 'failed', TAAS_Notification_Queue::target_status( $hash, self::notification( TAAS_Notification_Status::Failed ) ) );
	}

	public function test_recipient_errors_are_told_apart_from_mail_server_errors(): void {
		foreach ( array(
			'Invalid address:  (to): not-an-email',
			'SMTP Error: The following recipients failed: x@ufl.edu: 550 5.1.1 User unknown',
			'You must provide at least one recipient email address.',
			'550 5.1.10 RESOLVER.ADR.RecipientNotFound',
		) as $error ) {
			$this->assertTrue( TAAS_Notification_Sender::is_recipient_error( $error ), $error );
		}

		foreach ( array(
			'SMTP Error: Could not connect to SMTP host.',
			'Could not instantiate mail function.',
			'SMTP Error: Could not authenticate.',
			'SMTP Error: The following recipients failed: x@ufl.edu: 550 5.7.1 Relaying denied',
			'wp_mail() could not send the email.',
		) as $error ) {
			$this->assertFalse( TAAS_Notification_Sender::is_recipient_error( $error ), $error );
		}
	}

	public function test_retries_wait_longer_each_time(): void {
		$this->assertSame( 1, TAAS_Notification_Sender::backoff_minutes( 1 ) );
		$this->assertSame( 5, TAAS_Notification_Sender::backoff_minutes( 2 ) );
		$this->assertSame( 15, TAAS_Notification_Sender::backoff_minutes( 3 ) );
		$this->assertSame( 60, TAAS_Notification_Sender::backoff_minutes( 4 ) );
		$this->assertSame( 60, TAAS_Notification_Sender::backoff_minutes( 9 ) );
	}

	public function test_mail_is_off_unless_turned_on_properly(): void {
		$this->assertSame( 'off', TAAS_Mail_Config::parse_mode( null, null ) );
		$this->assertSame( 'off', TAAS_Mail_Config::parse_mode( 'on', null ) );
		$this->assertSame( 'live', TAAS_Mail_Config::parse_mode( ' LIVE ', null ) );
		$this->assertSame( 'off', TAAS_Mail_Config::parse_mode( 'redirect', null ), 'redirect needs an address' );
		$this->assertSame( 'off', TAAS_Mail_Config::parse_mode( 'redirect', 'not-an-email' ) );
		$this->assertSame( 'redirect', TAAS_Mail_Config::parse_mode( 'redirect', 'tester@ufl.edu' ) );
		$this->assertSame( 'off', TAAS_Mail_Config::mode(), 'Tests never define TAAS_MAIL_MODE' );
	}

	public function test_a_notification_row_round_trips(): void {
		$row = array(
			'notification_id' => '9',
			'kind'            => 'professor_course',
			'semester'        => '2',
			'year'            => '2027',
			'course_id'       => '10',
			'student_ufid'    => null,
			'status'          => 'sent',
			'recipient_email' => 'prof10@ufl.edu',
			'content_hash'    => str_repeat( 'a', 64 ),
			'attempts'        => '1',
			'last_error'      => null,
			'queued_by'       => '3',
			'queued_at'       => '2026-12-10 15:00:00',
			'next_attempt_at' => null,
			'last_attempt_at' => '2026-12-10 15:00:05',
			'sent_at'         => '2026-12-10 15:00:05',
		);

		$notification = TAAS_Notification::from_row( $row );

		$this->assertSame( 'c10', $notification->target_key() );
		$this->assertSame( TAAS_Notification_Status::Sent, $notification->status );
		$this->assertSame( 9, $notification->to_row()['notification_id'] );
		$this->assertSame( '2026-12-10 15:00:05', $notification->to_row()['sent_at'] );
		$this->assertSame( 2, $notification->to_row()['semester'] );
	}

	public function test_a_notification_is_about_a_course_or_a_student_never_both(): void {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		foreach ( array(
			array( TAAS_Notification_Kind::Professor_Course, null, null ),
			array( TAAS_Notification_Kind::Professor_Course, 10, '00000001' ),
			array( TAAS_Notification_Kind::Student_Matched, 10, '00000001' ),
			array( TAAS_Notification_Kind::Student_Not_Selected, null, null ),
		) as $case ) {
			try {
				new TAAS_Notification( null, $case[0], TAAS_Semester::Spring, 2027, $case[1], $case[2], TAAS_Notification_Status::Queued, $now );
				$this->fail( 'Accepted ' . $case[0]->value . ' with the wrong ids' );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_an_unknown_kind_in_the_table_is_refused(): void {
		$this->expectException( UnexpectedValueException::class );

		TAAS_Notification::from_row(
			array(
				'kind'      => 'professor_digest',
				'semester'  => '2',
				'year'      => '2027',
				'status'    => 'queued',
				'queued_at' => '2026-12-10 15:00:00',
			)
		);
	}

	public function test_queuing_writes_null_ids_as_sql_null(): void {
		$now = new DateTimeImmutable( '2026-12-10 15:00:00', new DateTimeZone( 'UTC' ) );

		$this->db->query_result = 2;

		$inserted = ( new TAAS_Notification_Repository() )->queue_many(
			array(
				new TAAS_Notification( null, TAAS_Notification_Kind::Professor_Course, TAAS_Semester::Spring, 2027, 10, null, TAAS_Notification_Status::Queued, $now, 3 ),
				new TAAS_Notification( null, TAAS_Notification_Kind::Student_Not_Selected, TAAS_Semester::Spring, 2027, null, '00000003', TAAS_Notification_Status::Queued, $now ),
			)
		);

		$this->assertSame( 2, $inserted );
		$this->assertCount( 1, $this->db->queries );
		$this->assertStringContainsString(
			"('professor_course', 2, 2027, 10, NULL, 'queued', 0, 3, '2026-12-10 15:00:00'), ('student_not_selected', 2, 2027, NULL, '00000003', 'queued', 0, NULL, '2026-12-10 15:00:00')",
			$this->db->queries[0]
		);
	}

	public function test_queuing_nothing_writes_nothing(): void {
		$this->assertSame( 0, ( new TAAS_Notification_Repository() )->queue_many( array() ) );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_latest_for_term_keys_rows_by_target(): void {
		$this->db->rows = array(
			array(
				'notification_id' => '4',
				'kind'            => 'student_matched',
				'semester'        => '2',
				'year'            => '2027',
				'course_id'       => null,
				'student_ufid'    => '00000001',
				'status'          => 'sent',
				'queued_at'       => '2026-12-10 15:00:00',
			),
		);

		$latest = ( new TAAS_Notification_Repository() )->latest_for_term( TAAS_Semester::Spring, 2027 );

		$this->assertSame( array( 's00000001' ), array_keys( $latest ) );
		$this->assertStringContainsString( 'GROUP BY course_id, student_ufid', $this->db->sql );
		$this->assertStringContainsString( 'WHERE semester = 2 AND year = 2027', $this->db->sql );
	}
}
