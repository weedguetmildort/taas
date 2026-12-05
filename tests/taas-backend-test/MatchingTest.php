<?php
/**
 * Tests for the TA matching functions in func-matching.php
 *
 * @package TAAS_Core
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/htdocs/wp-content/plugins/taas-core/includes/func-matching.php';
require_once dirname( __DIR__ ) . '/support/class-taas-fake-wpdb.php';

/**
 * Check TA hour calculation and student/course matching
 */
class MatchingTest extends TestCase {

	/**
	 * Professor UFID used on every test course
	 */
	private const PROFESSOR = 1;

	/**
	 * Original global, restored after each test
	 *
	 * @var mixed
	 */
	private $original_wpdb;

	/**
	 * Fake database taas_run_matching() saves its recommendations to
	 *
	 * @var TAAS_Fake_Wpdb
	 */
	private TAAS_Fake_Wpdb $db;

	/**
	 * Swap in the fake $wpdb
	 */
	protected function setUp(): void {
		global $wpdb;

		$this->original_wpdb = $wpdb ?? null;
		$this->db            = new TAAS_Fake_Wpdb();
		$this->db->insert_id = 1; // recommendation_id is auto-increment
		$wpdb                = $this->db;
	}

	/**
	 * Put the real global back
	 */
	protected function tearDown(): void {
		global $wpdb;

		$wpdb = $this->original_wpdb;
	}

	/**
	 * Build a course that needs the given number of TA hours
	 *
	 * A 2-hour lab gives 10 TA hours per 25 students, so 2.5 students per hour.
	 *
	 * @param int $course_id    Course ID
	 * @param int $hours_needed TA hours the course needs, a multiple of 5
	 */
	private function course( int $course_id, int $hours_needed ): TAAS_Course {
		return $this->course_with( $course_id, (int) ( $hours_needed * 2.5 ), 2 );
	}

	/**
	 * Build a course with an explicit enrollment and lab length
	 *
	 * @param int $course_id  Course ID
	 * @param int $enrollment Enrolled students
	 * @param int $lab_hours  Lab hours per week
	 */
	private function course_with( int $course_id, int $enrollment, int $lab_hours ): TAAS_Course {
		return new TAAS_Course(
			course_id: $course_id,
			course_code: 'COP1234',
			course_name: 'TestCourse',
			professor_id: self::PROFESSOR,
			course_semester: TAAS_Semester::Fall,
			course_year: 2026,
			lab_hours: $lab_hours,
			enrollment: $enrollment,
		);
	}

	/**
	 * Build a student profile
	 *
	 * @param string                      $ufid          Student UFID
	 * @param int|null                    $hours         Weekly hours available
	 * @param TAAS_Enrollment_Status|null $status        Program the student is in, e.g. Masters or PhD
	 * @param bool                        $ta_experience Whether the student has been a TA before
	 */
	private function profile( string $ufid, ?int $hours = 20, ?TAAS_Enrollment_Status $status = TAAS_Enrollment_Status::Phd, bool $ta_experience = false ): TAAS_Student_Profile {
		return new TAAS_Student_Profile(
			student_ufid: $ufid,
			available_hours: $hours,
			enrollment_status: $status,
			has_ta_experience: $ta_experience,
		);
	}

	/**
	 * Build an application
	 *
	 * @param string   $ufid         Student UFID
	 * @param int      $course_id    Course applied for
	 * @param int|null $student_rank Student's rank of the course, null if the student did not rank it
	 * @param int|null $prof_rank    Professor's rank of the student, null if the professor did not rank them
	 * @param bool     $taken        Whether the student has taken the course
	 * @param bool     $ta_for       Whether the student has previously TA'd the course
	 */
	private function app( string $ufid, int $course_id, ?int $student_rank = null, ?int $prof_rank = null, bool $taken = false, bool $ta_for = false ): TAAS_Application {
		return new TAAS_Application(
			application_id: null,
			student_ufid: $ufid,
			applied_course_id: $course_id,
			has_taken_course: $taken,
			has_ta_for_course: $ta_for,
			student_preference_rank: $student_rank,
			professor_preference_rank: $prof_rank,
		);
	}

	/**
	 * Key profiles by UFID, the shape the functions expect
	 *
	 * @param TAAS_Student_Profile ...$profiles Profiles
	 * @return array<string, TAAS_Student_Profile>
	 */
	private function by_ufid( TAAS_Student_Profile ...$profiles ): array {
		$keyed = array();

		foreach ( $profiles as $profile ) {
			$keyed[ $profile->student_ufid ] = $profile;
		}

		return $keyed;
	}

	/**
	 * Return the matched UFIDs as strings, in match order
	 *
	 * Matches are keyed by UFID, but PHP turns all-digit keys into ints,
	 * so read the UFID from each match instead.
	 *
	 * @param array $matches Matches from a matching function
	 * @return string[]
	 */
	private function ufids( array $matches ): array {
		return array_values( array_map( 'strval', array_column( $matches, 'student_ufid' ) ) );
	}

	/**
	 * Run taas_match_course() and return the matches
	 *
	 * @param TAAS_Course            $course   Course to staff
	 * @param TAAS_Application[]     $apps     Applications for the course
	 * @param TAAS_Student_Profile[] $profiles   Applicant profiles
	 * @param int                    $cth        Hours to fill
	 * @param array<string, int>     $hours_left Hours each student has left after earlier courses
	 * @return array Matches keyed by UFID
	 */
	private function match_course( TAAS_Course $course, array $apps, array $profiles, int $cth, array $hours_left = array() ): array {
		return taas_match_course( $course, $apps, $this->by_ufid( ...$profiles ), $hours_left, $cth );
	}

	// ---------------------------------------------------------------------
	// taas_calc_weekly_hours()
	// ---------------------------------------------------------------------

	/**
	 * Test course calculations
	 */
	public function test_hours_formula_and_rounding(): void {
		$this->assertSame( 20, taas_calc_weekly_hours( 70, 0 ) );
		$this->assertSame( 20, taas_calc_weekly_hours( 60, 1 ) );
		$this->assertSame( 20, taas_calc_weekly_hours( 50, 2 ) );
		$this->assertSame( 30, taas_calc_weekly_hours( 100, 0 ) ); // 28.57 -> 30
		$this->assertSame( 10, taas_calc_weekly_hours( 31, 2 ) );  // 12.4  -> 10
		$this->assertSame( 5, taas_calc_weekly_hours( 10, 0 ) );   // 2.86  -> 5
	}

	/**
	 * Enrollment under 10 and lab lengths other than 0, 1, or 2 give no hours
	 */
	public function test_hours_null_for_invalid_course(): void {
		foreach ( array( array( 9, 0 ), array( -10, 0 ), array( 50, 3 ) ) as [ $enrollment, $lab_hours ] ) {
			$this->assertNull(
				taas_calc_weekly_hours( $enrollment, $lab_hours ),
				"Hours for enrollment $enrollment, lab $lab_hours"
			);
		}
	}

	// ---------------------------------------------------------------------
	// taas_match_candidate()
	// ---------------------------------------------------------------------

	/**
	 * Test matching a sequence of candidates of a mix of assigned status/various hours, including edge cases
	 */
	public function test_candidates_skip_unavailable_and_update_state(): void {
		$hours_left = array(
			'USEDUP' => 0,  // Gave all their hours to an earlier course
			'SPLIT'  => 10, // Gave 10 of their 20 hours to an earlier course
		);
		$cth        = 50;
		$profiles   = $this->by_ufid(
			$this->profile( 'USEDUP' ),
			$this->profile( 'NOHOURS', hours: null ),
			$this->profile( 'ZERO', hours: 0 ),
			$this->profile( 'FIT20', hours: 20 ),
			$this->profile( 'SPLIT', hours: 20 ),   // Only their 10 leftover hours count
			$this->profile( 'PARTIAL', hours: 20 ), // Only 20 course hours are left, so all 20 are used
			$this->profile( 'AFTER', hours: 10 ),   // Course is full by now
		);

		$matches = array();
		foreach ( array( 'USEDUP', 'NOHOURS', 'ZERO', 'FIT20', 'SPLIT', 'PARTIAL', 'AFTER' ) as $ufid ) {
			$match = taas_match_candidate( $ufid, 'test_reason', $profiles, $hours_left, $cth );
			if ( null !== $match ) {
				$matches[ $ufid ] = $match;
			}
		}

		$this->assertSame( array( 'FIT20', 'SPLIT', 'PARTIAL' ), $this->ufids( $matches ) );
		$this->assertSame( array( 20, 10, 20 ), array_column( $matches, 'hours' ) );
		$this->assertSame(
			array(
				'student_ufid' => 'FIT20',
				'hours'        => 20,
				'reason'       => 'test_reason',
			),
			$matches['FIT20']
		);
		$this->assertSame(
			array(
				'USEDUP'  => 0,
				'SPLIT'   => 0,
				'FIT20'   => 0,
				'PARTIAL' => 0,
			),
			$hours_left
		);
		$this->assertSame( 0, $cth );
	}

	/**
	 * Course needs 10, student has 20: the student gives 10 and keeps 10 for another course
	 */
	public function test_candidates_student_partially_used(): void {
		$hours_left = array();
		$cth        = 10;
		$profiles   = $this->by_ufid( $this->profile( 'BIG', hours: 20 ), $this->profile( 'NEXT', hours: 10 ) );

		$match = taas_match_candidate( 'BIG', 'test_reason', $profiles, $hours_left, $cth );
		$this->assertSame( 10, $match['hours'] );

		// Course is full, so the next student is not matched
		$this->assertNull( taas_match_candidate( 'NEXT', 'test_reason', $profiles, $hours_left, $cth ) );

		$this->assertSame( array( 'BIG' => 10 ), $hours_left );
		$this->assertSame( 0, $cth );
	}

	/**
	 * Course needs 20, student has 10: the student gives all 10 and the course still needs 10
	 */
	public function test_candidates_course_partially_filled(): void {
		$hours_left = array();
		$cth        = 20;

		$match = taas_match_candidate(
			'SMALL',
			'test_reason',
			$this->by_ufid( $this->profile( 'SMALL', hours: 10 ) ),
			$hours_left,
			$cth
		);

		$this->assertSame( 10, $match['hours'] );
		$this->assertSame( array( 'SMALL' => 0 ), $hours_left );
		$this->assertSame( 10, $cth );
	}

	/**
	 * A student whose hours exactly match the hours left is matched, filling the course
	 */
	public function test_candidates_exact_fit_matched(): void {
		$assigned = array();
		$cth      = 20;

		$match = taas_match_candidate(
			'EXACT',
			'test_reason',
			$this->by_ufid( $this->profile( 'EXACT', hours: 20 ) ),
			$assigned,
			$cth
		);

		$this->assertSame( 20, $match['hours'] );
		$this->assertSame( 0, $cth );
	}

	// ---------------------------------------------------------------------
	// taas_match_course()
	// ---------------------------------------------------------------------

	/**
	 * Test the priorities of all tiers
	 */
	public function test_full_priority_order(): void {
		$assigned = array();
		$cth      = 70;

		$matches = taas_match_course(
			$this->course( 1, 70 ),
			array(
				$this->app( 'APPLIED', 1 ),
				$this->app( 'TA', 1 ),
				$this->app( 'TAKEN', 1, taken: true ),
				$this->app( 'TAFOR', 1, ta_for: true ),
				$this->app( 'STUDENT', 1, student_rank: 1 ),
				$this->app( 'MUTUAL', 1, student_rank: 5, prof_rank: 1 ),
			),
			$this->by_ufid(
				$this->profile( 'APPLIED', hours: 10 ),
				$this->profile( 'TA', hours: 10, ta_experience: true ),
				$this->profile( 'TAKEN', hours: 10 ),
				$this->profile( 'TAFOR', hours: 10 ),
				$this->profile( 'STUDENT', hours: 10 ),
				$this->profile( 'MUTUAL', hours: 10 ),
			),
			$assigned,
			$cth
		);

		$this->assertSame( array( 'MUTUAL', 'STUDENT', 'TAFOR', 'TAKEN', 'TA', 'APPLIED' ), $this->ufids( $matches ) );
		$this->assertSame(
			array( 'professor_preference_1', 'student_preference_1', 'ta_for_course', 'taken_course', 'ta_experience', 'applied' ),
			array_column( $matches, 'reason' )
		);
		$this->assertSame( 10, $cth );
	}

	/**
	 * Test when an instructor's pick is unavaliable
	 */
	public function test_instructor_pick_skipped_when_unavailable_or_one_sided(): void {
		$matches = $this->match_course(
			$this->course( 1, 50 ),
			array(
				$this->app( 'UNAVAIL', 1, student_rank: 1, prof_rank: 1 ),
				$this->app( 'ONESIDED', 1, prof_rank: 2 ),
				$this->app( 'MUTUAL', 1, student_rank: 2, prof_rank: 3 ),
			),
			array(
				$this->profile( 'UNAVAIL', hours: 10 ),
				$this->profile( 'ONESIDED', hours: 10 ),
				$this->profile( 'MUTUAL', hours: 10 ),
			),
			50,
			array( 'UNAVAIL' => 0 ) // Used all their hours on an earlier course
		);

		$this->assertSame( array( 'MUTUAL', 'ONESIDED' ), $this->ufids( $matches ) );
		$this->assertSame( array( 'professor_preference_3', 'applied' ), array_column( $matches, 'reason' ) );
	}

	/**
	 * Within tiers 1 and 2, ties on rank are broken by UFID (alphanumeric), and rank still comes before UFID
	 */
	public function test_preference_ties_broken_by_ufid(): void {
		$matches = $this->match_course(
			$this->course( 1, 100 ),
			array(
				$this->app( '30000000', 1, student_rank: 1, prof_rank: 1 ),
				$this->app( '00000001', 1, student_rank: 1, prof_rank: 2 ),
				$this->app( '10000000', 1, student_rank: 1, prof_rank: 1 ),
				$this->app( 'ZED', 1, student_rank: 1 ),
				$this->app( 'ABE', 1, student_rank: 2 ),
				$this->app( 'MAX', 1, student_rank: 1 ),
			),
			array(
				$this->profile( '30000000', hours: 10 ),
				$this->profile( '00000001', hours: 10 ),
				$this->profile( '10000000', hours: 10 ),
				$this->profile( 'ZED', hours: 10 ),
				$this->profile( 'ABE', hours: 10 ),
				$this->profile( 'MAX', hours: 10 ),
			),
			100
		);

		$this->assertSame( array( '10000000', '30000000', '00000001', 'MAX', 'ZED', 'ABE' ), $this->ufids( $matches ) );
		$this->assertSame(
			array( 'professor_preference_1', 'professor_preference_1', 'professor_preference_2', 'student_preference_1', 'student_preference_1', 'student_preference_2' ),
			array_column( $matches, 'reason' )
		);
	}

	// ---------------------------------------------------------------------
	// taas_run_matching()
	// ---------------------------------------------------------------------

	/**
	 * Every PhD student applies to every course, so tiers 5 and 6 place PhD students
	 * in courses they did not rank. Courses go in order, so course 1 uses 10 of PHD1's
	 * hours under 'applied' before course 2, where the professor ranked PHD1 first.
	 */
	public function test_phd_priority(): void {
		// Course ID => UFID => [student rank, professor rank]; every other application is unranked
		$ranks = array(
			2 => array(
				'PHD1' => array( 1, 1 ),
				'PHD2' => array( 1, 2 ),
			),
		);

		$apps = array();
		foreach ( array( 1, 2, 3 ) as $course_id ) {
			foreach ( array( 'PHD1', 'PHD2', 'PHDNEW', 'PHDTA' ) as $ufid ) {
				[ $student_rank, $prof_rank ] = $ranks[ $course_id ][ $ufid ] ?? array( null, null );
				$apps[]                       = $this->app( $ufid, $course_id, student_rank: $student_rank, prof_rank: $prof_rank );
			}
		}

		$result = taas_run_matching(
			array( $this->course( 1, 30 ), $this->course( 2, 30 ), $this->course( 3, 30 ) ),
			$apps,
			array(
				$this->profile( 'PHD1', status: TAAS_Enrollment_Status::Phd ),
				$this->profile( 'PHD2', status: TAAS_Enrollment_Status::Phd ),
				$this->profile( 'PHDNEW', status: TAAS_Enrollment_Status::Phd ),
				$this->profile( 'PHDTA', status: TAAS_Enrollment_Status::Phd, ta_experience: true ),
			)
		);

		// Course 1: PHDTA by TA experience, then PHD1 fills the last 10 hours
		$this->assertSame( array( 'PHDTA', 'PHD1' ), $this->ufids( $result['matches'][1] ) );
		$this->assertSame( array( 'ta_experience', 'applied' ), array_column( $result['matches'][1], 'reason' ) );
		$this->assertSame( array( 20, 10 ), array_column( $result['matches'][1], 'hours' ) );

		// Course 2: PHD1 gives their other 10 hours, PHD2 fills the rest
		$this->assertSame( array( 'PHD1', 'PHD2' ), $this->ufids( $result['matches'][2] ) );
		$this->assertSame( array( 'professor_preference_1', 'professor_preference_2' ), array_column( $result['matches'][2], 'reason' ) );
		$this->assertSame( array( 10, 20 ), array_column( $result['matches'][2], 'hours' ) );

		// Course 3: only PHDNEW has hours left
		$this->assertSame( array( 'PHDNEW' ), $this->ufids( $result['matches'][3] ) );
		$this->assertSame( 'applied', $result['matches'][3]['PHDNEW']['reason'] );
		$this->assertSame( 20, $result['matches'][3]['PHDNEW']['hours'] );

		$this->assertSame(
			array(
				1 => 0,
				2 => 0,
				3 => 10,
			),
			$result['unfilled_hours']
		);
		$this->assertSame( array(), $result['students_with_hours_left'] );
	}

	/**
	 * A student with more hours than one course needs is split across courses
	 */
	public function test_student_split_across_courses(): void {
		$result = taas_run_matching(
			array( $this->course( 1, 10 ), $this->course( 2, 10 ) ),
			array(
				$this->app( 'S1', 1, student_rank: 1 ),
				$this->app( 'S1', 2, student_rank: 2 ),
			),
			array( $this->profile( 'S1', hours: 20 ) )
		);

		$this->assertSame( 10, $result['matches'][1]['S1']['hours'] );
		$this->assertSame( 'student_preference_1', $result['matches'][1]['S1']['reason'] );
		$this->assertSame( 10, $result['matches'][2]['S1']['hours'] );
		$this->assertSame( 'student_preference_2', $result['matches'][2]['S1']['reason'] );
		$this->assertSame(
			array(
				1 => 0,
				2 => 0,
			),
			$result['unfilled_hours']
		);
		$this->assertSame( array(), $result['students_with_hours_left'] );
	}

	/**
	 * Every course appears in the result, with the hours it still needs after matching
	 */
	public function test_unfilled_hours_reported_for_every_course(): void {
		$result = taas_run_matching(
			array( $this->course( 1, 40 ), $this->course( 2, 20 ), $this->course( 3, 20 ) ),
			array(
				$this->app( 'S1', 1, student_rank: 1 ),
				$this->app( 'S2', 2, student_rank: 1 ),
			),
			array(
				$this->profile( 'S1', hours: 10, status: TAAS_Enrollment_Status::Phd ),
				$this->profile( 'S2', hours: 10, status: TAAS_Enrollment_Status::Phd ),
			)
		);

		$this->assertSame(
			array(
				1 => 30,
				2 => 10,
				3 => 20,
			),
			$result['unfilled_hours']
		);
		$this->assertSame( array( 1, 2, 3 ), array_keys( $result['matches'] ) );
		$this->assertSame( array(), $result['matches'][3] );
	}

	/**
	 * A course whose hours cannot be calculated is skipped, and its applicants stay free for later courses
	 */
	public function test_invalid_course_is_skipped(): void {
		$result = taas_run_matching(
			array( $this->course_with( 1, 5, 0 ), $this->course( 2, 10 ), $this->course_with( 3, 50, 3 ) ),
			array(
				$this->app( 'S1', 1, student_rank: 1 ),
				$this->app( 'S1', 2, student_rank: 2 ),
			),
			array( $this->profile( 'S1', hours: 10, status: TAAS_Enrollment_Status::Phd ) )
		);

		$this->assertSame( array( 1, 3 ), $result['skipped_courses'] );
		$this->assertSame( array( 2 ), array_keys( $result['matches'] ) );
		$this->assertSame( array( 2 => 0 ), $result['unfilled_hours'] );
		$this->assertSame( 10, $result['matches'][2]['S1']['hours'] );
	}

	/**
	 * Students who are not PhD students are never matched, so they are not reported as having hours left
	 */
	public function test_students_with_hours_left_lists_only_phd_students(): void {
		$result = taas_run_matching(
			array( $this->course( 1, 10 ) ),
			array(
				$this->app( 'MS1', 1, student_rank: 1 ),
				$this->app( 'UG1', 1, student_rank: 1 ),
			),
			array(
				$this->profile( 'MS1', hours: 20, status: TAAS_Enrollment_Status::Masters ),
				$this->profile( 'UG1', hours: 10, status: TAAS_Enrollment_Status::Undergraduate ),
				$this->profile( 'PHD1', hours: 15 ),
			)
		);

		$this->assertSame( array(), $result['matches'][1] );
		$this->assertSame( array( 'PHD1' => 15 ), $result['students_with_hours_left'] );
	}

	/**
	 * The phd_only flag defaults to true: undergraduate and Masters applicants are ignored, and the result
	 * is the same as passing true
	 */
	public function test_phd_only_matches_only_phd_students(): void {
		// Every PhD student applies to every course. U1 (undergrad) is the professor's top pick for course 1.
		// M2 (masters 2) ranked course 2 and M1 (masters 1) ranked course 3
		$courses  = array( $this->course( 1, 30 ), $this->course( 2, 20 ), $this->course( 3, 20 ) );
		$apps     = array(
			$this->app( 'P1', 1 ),
			$this->app( 'P2', 1 ),
			$this->app( 'P1', 2 ),
			$this->app( 'P2', 2 ),
			$this->app( 'P1', 3 ),
			$this->app( 'P2', 3 ),
			$this->app( 'U1', 1, student_rank: 1, prof_rank: 1 ),
			$this->app( 'M2', 2, student_rank: 1 ),
			$this->app( 'M1', 3, student_rank: 1 ),
		);
		$profiles = array(
			$this->profile( 'P1', hours: 20 ),
			$this->profile( 'P2', hours: 20 ),
			$this->profile( 'U1', hours: 10, status: TAAS_Enrollment_Status::Undergraduate ),
			$this->profile( 'M1', hours: 20, status: TAAS_Enrollment_Status::Masters ),
			$this->profile( 'M2', hours: 10, status: TAAS_Enrollment_Status::Masters ),
		);

		$result = taas_run_matching( $courses, $apps, $profiles );

		$this->assertSame( array( 'P1', 'P2' ), $this->ufids( $result['matches'][1] ) );
		$this->assertSame( array( 'P2' ), $this->ufids( $result['matches'][2] ) );
		$this->assertSame( array(), $result['matches'][3] );
		$this->assertSame(
			array(
				1 => 0,
				2 => 10,
				3 => 20,
			),
			$result['unfilled_hours']
		);
		$this->assertSame( array(), $result['students_with_hours_left'] );

		$this->assertSame( $result, taas_run_matching( $courses, $apps, $profiles, true ) );
	}

	/**
	 * Without phd_only, PhD students are matched to every course first, then undergraduate and
	 * Masters students fill what is left. U1 (undergrad) is the professor's top pick for course 1, but PhD
	 * students fill it in round 1, so U1 is never matched
	 */
	public function test_without_phd_only_phd_students_go_first_then_others(): void {
		// Every PhD student applies to every course. U1 (undergrad) is the professor's top pick for course 1.
		// M2 (masters 2) ranked course 2 and M1 (masters 1) ranked course 3
		$result = taas_run_matching(
			array( $this->course( 1, 30 ), $this->course( 2, 20 ), $this->course( 3, 20 ) ),
			array(
				$this->app( 'P1', 1 ),
				$this->app( 'P2', 1 ),
				$this->app( 'P1', 2 ),
				$this->app( 'P2', 2 ),
				$this->app( 'P1', 3 ),
				$this->app( 'P2', 3 ),
				$this->app( 'U1', 1, student_rank: 1, prof_rank: 1 ),
				$this->app( 'M2', 2, student_rank: 1 ),
				$this->app( 'M1', 3, student_rank: 1 ),
			),
			array(
				$this->profile( 'P1', hours: 20 ),
				$this->profile( 'P2', hours: 20 ),
				$this->profile( 'U1', hours: 10, status: TAAS_Enrollment_Status::Undergraduate ),
				$this->profile( 'M1', hours: 20, status: TAAS_Enrollment_Status::Masters ),
				$this->profile( 'M2', hours: 10, status: TAAS_Enrollment_Status::Masters ),
			),
			false
		);

		// Course 1: filled by PhD students in round 1
		$this->assertSame( array( 'P1', 'P2' ), $this->ufids( $result['matches'][1] ) );
		$this->assertSame( array( 'applied', 'applied' ), array_column( $result['matches'][1], 'reason' ) );
		$this->assertSame( array( 20, 10 ), array_column( $result['matches'][1], 'hours' ) );

		// Course 2: P2's last 10 hours in round 1, then M2 fills the rest in round 2
		$this->assertSame( array( 'P2', 'M2' ), $this->ufids( $result['matches'][2] ) );
		$this->assertSame( array( 'applied', 'student_preference_1' ), array_column( $result['matches'][2], 'reason' ) );
		$this->assertSame( array( 10, 10 ), array_column( $result['matches'][2], 'hours' ) );

		// Course 3: no PhD hours left, so M1 fills it in round 2
		$this->assertSame( array( 'M1' ), $this->ufids( $result['matches'][3] ) );
		$this->assertSame( 'student_preference_1', $result['matches'][3]['M1']['reason'] );
		$this->assertSame( 20, $result['matches'][3]['M1']['hours'] );

		$this->assertSame(
			array(
				1 => 0,
				2 => 0,
				3 => 0,
			),
			$result['unfilled_hours']
		);
		$this->assertSame( array( 'U1' => 10 ), $result['students_with_hours_left'] );
	}

	/**
	 * Each run clears match_recommendations, then saves every match in priority order, in one transaction
	 */
	public function test_run_matching_replaces_recommendations(): void {
		taas_run_matching(
			array( $this->course( 1, 10 ), $this->course( 2, 20 ) ),
			array(
				$this->app( 'S1', 1, student_rank: 1 ),
				$this->app( 'S1', 2, student_rank: 2 ),
				$this->app( 'S2', 2, student_rank: 1 ),
			),
			array(
				$this->profile( 'S1', hours: 20 ),
				$this->profile( 'S2', hours: 10 ),
			)
		);

		$this->assertSame(
			array( 'START TRANSACTION', 'DELETE FROM `wp_taas_core_match_recommendations`', 'COMMIT' ),
			$this->db->queries
		);
		$this->assertSame(
			array( 'wp_taas_core_match_recommendations' ),
			array_values( array_unique( array_column( $this->db->writes, 'table' ) ) )
		);
		$this->assertSame(
			array(
				array(
					'course_id'         => 1,
					'student_ufid'      => 'S1',
					'recommended_hours' => 10,
					'reason'            => 'student_preference_1',
				),
				array(
					'course_id'         => 2,
					'student_ufid'      => 'S2',
					'recommended_hours' => 10,
					'reason'            => 'student_preference_1',
				),
				array(
					'course_id'         => 2,
					'student_ufid'      => 'S1',
					'recommended_hours' => 10,
					'reason'            => 'student_preference_2',
				),
			),
			array_column( $this->db->writes, 'data' )
		);
	}
}
