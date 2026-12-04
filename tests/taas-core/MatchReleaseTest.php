<?php
/**
 * Tests for releasing a term's matches to professors and results to students
 *
 * @package TAAS_Core
 */

// phpcs:disable Squiz.Commenting.FunctionComment, WordPress.Security.NonceVerification

use PHPUnit\Framework\TestCase;

if ( ! defined( 'TAAS_LOCAL_DEV' ) ) {
	define( 'TAAS_LOCAL_DEV', true );
}

require_once dirname( __DIR__ ) . '/support/class-wp-error.php';
require_once dirname( __DIR__ ) . '/support/class-wp-rest-controller.php';
require_once dirname( __DIR__ ) . '/support/class-wp-rest-request.php';
require_once dirname( __DIR__ ) . '/support/class-wp-rest-response.php';
require_once dirname( __DIR__ ) . '/support/class-taas-fake-wpdb.php';

/**
 * Check when matches may be released, to whom, and what students see before then
 */
class MatchReleaseTest extends TestCase {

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

		$this->original_wpdb          = $wpdb ?? null;
		$this->db                     = new TAAS_Fake_Wpdb();
		$wpdb                         = $this->db;
		$_GET['taas_role']            = 'admin';
		$GLOBALS['taas_test_options'] = array();
	}

	protected function tearDown(): void {
		global $wpdb;

		$wpdb = $this->original_wpdb;
		unset( $_GET['taas_role'] );
		$GLOBALS['taas_test_options'] = array();
	}

	/**
	 * A Spring 2027 cycle in admin_matching, plus the given columns
	 */
	private static function cycle_row( array $columns = array() ): array {
		return $columns + array(
			'cycle_id'                => '1',
			'cycle_semester'          => '2',
			'cycle_year'              => '2027',
			'admin_matching_start_at' => '2020-01-01 00:00:00',
		);
	}

	private static function cycle( array $columns = array() ): TAAS_Application_Cycle {
		return TAAS_Application_Cycle::from_row( self::cycle_row( $columns ) );
	}

	/**
	 * Make the fake database hold this cycle, with this many Pending applications
	 */
	private function given( array $cycle_columns = array(), int $pending = 0 ): void {
		$this->db->row  = self::cycle_row( $cycle_columns );
		$this->db->rows = array(
			array(
				'matches_made'         => '3',
				'applications_pending' => (string) $pending,
				'hours_assigned'       => '30',
			),
		);
	}

	private function release( array $params = array() ) {
		return ( new TAAS_REST_Matching_Controller() )->release( new WP_REST_Request( $params ) );
	}

	/**
	 * The cycle row the last release saved
	 */
	private function saved(): array {
		$saves = array_values( array_filter( $this->db->writes, static fn( array $write ) => str_ends_with( $write['table'], 'application_cycle' ) ) );

		return end( $saves )['data'];
	}

	public function test_the_mode_is_together_until_the_admin_changes_it(): void {
		$this->assertSame( 'together', TAAS_Match_Release::mode() );

		TAAS_Match_Release::set_mode( 'professors_first' );
		$this->assertSame( 'professors_first', TAAS_Match_Release::mode() );

		$GLOBALS['taas_test_options']['taas_release_mode'] = 'nonsense';
		$this->assertSame( 'together', TAAS_Match_Release::mode() );
	}

	public function test_an_unknown_mode_cannot_be_saved(): void {
		$this->expectException( InvalidArgumentException::class );

		TAAS_Match_Release::set_mode( 'students_first' );
	}

	public function test_release_waits_for_admin_matching_to_start(): void {
		$cycle = TAAS_Application_Cycle::from_row( array_diff_key( self::cycle_row(), array( 'admin_matching_start_at' => true ) ) );

		$this->assertSame( 'taas_matching_not_open', TAAS_Match_Release::release_error( $cycle, 'all', 'together', 0 )->get_error_code() );
	}

	public function test_release_is_allowed_after_admin_matching_ends(): void {
		$cycle = self::cycle( array( 'admin_matching_end_at' => '2020-02-01 00:00:00' ) );

		$this->assertNull( TAAS_Match_Release::release_error( $cycle, 'all', 'together', 0 ) );
	}

	public function test_release_waits_until_nothing_is_pending(): void {
		$error = TAAS_Match_Release::release_error( self::cycle(), 'all', 'together', 4 );

		$this->assertSame( 'taas_matches_not_final', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
	}

	public function test_together_mode_only_releases_everyone_at_once(): void {
		$this->assertSame( 'taas_release_mode', TAAS_Match_Release::release_error( self::cycle(), 'professors', 'together', 0 )->get_error_code() );
		$this->assertSame( 'taas_release_mode', TAAS_Match_Release::release_error( self::cycle(), 'students', 'together', 0 )->get_error_code() );
		$this->assertNull( TAAS_Match_Release::release_error( self::cycle(), 'all', 'together', 0 ) );
	}

	public function test_professors_first_mode_releases_students_only_after_professors(): void {
		$this->assertNull( TAAS_Match_Release::release_error( self::cycle(), 'professors', 'professors_first', 0 ) );
		$this->assertSame( 'taas_professors_not_released', TAAS_Match_Release::release_error( self::cycle(), 'students', 'professors_first', 0 )->get_error_code() );

		$released = self::cycle( array( 'professor_release_at' => '2020-06-01 00:00:00' ) );

		$this->assertNull( TAAS_Match_Release::release_error( $released, 'students', 'professors_first', 0 ) );
	}

	public function test_the_default_audience_follows_the_mode(): void {
		$this->assertSame( 'all', TAAS_Match_Release::default_audience( 'together', self::cycle() ) );
		$this->assertSame( 'professors', TAAS_Match_Release::default_audience( 'professors_first', self::cycle() ) );
		$this->assertSame( 'students', TAAS_Match_Release::default_audience( 'professors_first', self::cycle( array( 'professor_release_at' => '2020-06-01 00:00:00' ) ) ) );
	}

	public function test_students_see_decided_applications_as_pending_until_released(): void {
		$this->assertSame( 1, TAAS_Match_Release::student_visible_status( 2, true ) );
		$this->assertSame( 1, TAAS_Match_Release::student_visible_status( 3, true ) );
		$this->assertSame( 4, TAAS_Match_Release::student_visible_status( 4, true ), 'Withdrawn is the student\'s own choice' );
		$this->assertSame( 2, TAAS_Match_Release::student_visible_status( 2, false ) );
		$this->assertSame( 3, TAAS_Match_Release::student_visible_status( 3, false ) );
	}

	public function test_only_the_current_terms_results_are_hidden(): void {
		$cycle = self::cycle();

		$this->assertTrue( TAAS_Match_Release::hides_student_results( TAAS_Semester::Spring, 2027, $cycle ) );
		$this->assertFalse( TAAS_Match_Release::hides_student_results( TAAS_Semester::Fall, 2026, $cycle ) );
		$this->assertFalse( TAAS_Match_Release::hides_student_results( TAAS_Semester::Spring, 2027, null ) );
		$this->assertFalse( TAAS_Match_Release::hides_student_results( TAAS_Semester::Spring, 2027, self::cycle( array( 'student_release_at' => '2020-06-01 00:00:00' ) ) ) );
	}

	public function test_release_with_no_cycle_is_404(): void {
		$this->assertSame( 'taas_no_current_cycle', $this->release()->get_error_code() );
	}

	public function test_release_with_pending_applications_saves_nothing(): void {
		$this->given( array(), 2 );

		$result = $this->release();

		$this->assertSame( 'taas_matches_not_final', $result->get_error_code() );
		$this->assertSame( array(), $this->db->writes );
	}

	public function test_release_in_together_mode_releases_both_groups_in_one_transaction(): void {
		$this->given();

		$data = $this->release()->get_data();

		$this->assertNotNull( $this->saved()['professor_release_at'] );
		$this->assertNotNull( $this->saved()['student_release_at'] );
		$this->assertSame( 'START TRANSACTION', $this->db->queries[0] );
		$this->assertSame( 'COMMIT', end( $this->db->queries ) );
		$this->assertNull( $data['next_audience'] );
		$this->assertSame( 'off', $data['mail_mode'] );
		$this->assertNull( $data['notifications'], 'Mail is off in tests, so nothing is queued' );
	}

	public function test_release_in_professors_first_mode_releases_professors_first(): void {
		TAAS_Match_Release::set_mode( 'professors_first' );
		$this->given();

		$data = $this->release()->get_data();

		$this->assertNotNull( $this->saved()['professor_release_at'] );
		$this->assertNull( $this->saved()['student_release_at'] );
		$this->assertSame( 'students', $data['next_audience'] );
	}

	public function test_releasing_again_keeps_the_first_release_date(): void {
		$this->given(
			array(
				'professor_release_at' => '2026-12-10 15:00:00',
				'student_release_at'   => '2026-12-10 15:00:00',
			)
		);

		$this->release();

		$this->assertSame( '2026-12-10 15:00:00', $this->saved()['professor_release_at'] );
		$this->assertSame( '2026-12-10 15:00:00', $this->saved()['student_release_at'] );
	}

	public function test_an_unknown_audience_is_400(): void {
		$this->given();

		$this->assertSame( 'rest_invalid_param', $this->release( array( 'audience' => 'everyone' ) )->get_error_code() );
	}

	public function test_changing_the_mode_needs_a_known_mode(): void {
		$controller = new TAAS_REST_Matching_Controller();

		$this->assertSame( 'rest_invalid_param', $controller->update_release_mode( new WP_REST_Request( array( 'mode' => 'later' ) ) )->get_error_code() );

		$controller->update_release_mode( new WP_REST_Request( array( 'mode' => 'professors_first' ) ) );
		$this->assertSame( 'professors_first', TAAS_Match_Release::mode() );
	}

	public function test_a_released_application_cannot_go_back_to_pending(): void {
		$this->db->row = array(
			'application_id'    => '7',
			'student_ufid'      => '12345678',
			'applied_course_id' => '101',
			'has_taken_course'  => '1',
			'has_ta_for_course' => '0',
			'match_status'      => '2',
			'assigned_hours'    => '10',
		);
		$this->db->var = '1';

		$controller = new TAAS_REST_Application_Controller();
		$result     = $controller->update_item( new WP_REST_Request( array( 'match_status' => 'Pending' ), array( 'id' => '7' ) ) );

		$this->assertSame( 'taas_matches_released', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->db->queries );
		$this->assertStringContainsString( 'professor_release_at IS NOT NULL OR y.student_release_at IS NOT NULL', $this->db->var_queries[0] );

		// Matched and Rejected stay open, so the admin can still fix a match
		$controller->update_item( new WP_REST_Request( array( 'match_status' => 'Rejected' ), array( 'id' => '7' ) ) );
		$this->assertStringContainsString( 'SET match_status = 3', end( $this->db->queries ) );
	}

	public function test_an_unreleased_application_can_go_back_to_pending(): void {
		$this->db->row = array(
			'application_id'    => '7',
			'student_ufid'      => '12345678',
			'applied_course_id' => '101',
			'has_taken_course'  => '1',
			'has_ta_for_course' => '0',
			'match_status'      => '2',
			'assigned_hours'    => '10',
		);
		$this->db->var = '0';

		( new TAAS_REST_Application_Controller() )->update_item( new WP_REST_Request( array( 'match_status' => 'Pending' ), array( 'id' => '7' ) ) );

		$this->assertStringContainsString( 'SET match_status = 1', end( $this->db->queries ) );
	}
}
