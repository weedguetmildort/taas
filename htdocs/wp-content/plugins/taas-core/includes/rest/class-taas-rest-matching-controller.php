<?php
/**
 * REST controller for admin matching.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Routes under taas/v1/matching, all admin-only.
 *
 *   GET  /matching/recommendations                     recommended matches for a term
 *   GET  /matching/recommendations/{course_id}         recommended matches for one course
 *   GET  /matching/courses                             current matches by course
 *   GET  /matching/courses/{course_id}                 current matches for one course
 *   GET  /matching/courses/{course_id}/applicants      the list the admin chooses from
 *   GET  /matching/students                            current matches by student
 *   GET  /matching/students/{student_ufid}             current matches for one student
 *   GET  /matching/progress                            a term's totals
 *   POST /matching/run                                 run the matching algorithm for a term (phd_only=false adds undergrad/Masters)
 *   POST /matching/finalize                            reject everything still Pending
 *   GET  /matching/release                             the current cycle's release state
 *   PATCH /matching/release                            change the release mode
 *   POST /matching/release                             release matches to professors and/or students, and queue their emails
 *
 * The admin makes each match with PATCH /applications/{application_id}. The
 * recommendation routes read what the last POST /matching/run saved to match_recommendations.
 * TAAS_Match_Release holds the release rules.
 */
final class TAAS_REST_Matching_Controller extends TAAS_REST_Controller {

	use TAAS_REST_Term_Params;

	/**
	 * Applications table.
	 *
	 * @var TAAS_Application_Repository
	 */
	private TAAS_Application_Repository $applications;

	/**
	 * Courses table.
	 *
	 * @var TAAS_Course_Repository
	 */
	private TAAS_Course_Repository $courses;

	/**
	 * Match recommendations table.
	 *
	 * @var TAAS_Match_Recommendation_Repository
	 */
	private TAAS_Match_Recommendation_Repository $recommendations;

	/**
	 * Create the controller.
	 */
	public function __construct() {
		parent::__construct( 'matching' );

		$this->applications    = new TAAS_Application_Repository();
		$this->courses         = new TAAS_Course_Repository();
		$this->recommendations = new TAAS_Match_Recommendation_Repository();
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$reads = array(
			'/recommendations'                            => array( 'get_recommendations', $this->get_collection_params() + $this->term_args() + array( 'student_ufid' => array( 'type' => 'string' ) ) ),
			'/recommendations/' . self::COURSE_ID_PATTERN => array( 'get_course_recommendations', array() ),
			'/courses'                                    => array( 'get_courses', $this->get_collection_params() + $this->term_args() ),
			'/courses/' . self::COURSE_ID_PATTERN         => array( 'get_course', array() ),
			'/courses/' . self::COURSE_ID_PATTERN . '/applicants' => array( 'get_applicants', array() ),
			'/students'                                   => array( 'get_students', $this->get_collection_params() + $this->term_args() ),
			'/students/(?P<student_ufid>[A-Za-z0-9_-]+)'  => array( 'get_student', $this->term_args() ),
			'/progress'                                   => array( 'get_progress', $this->term_args() ),
		);

		foreach ( $reads as $route => $spec ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . $route,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, $spec[0] ),
						'permission_callback' => $this->read_permission(),
						'args'                => $spec[1],
					),
				)
			);
		}

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/run',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run' ),
					'permission_callback' => TAAS_Auth::require_role( TAAS_Auth::ROLE_ADMIN ),
					'args'                => $this->term_args() + array(
						'phd_only' => array(
							'description' => __( 'Match only PhD students. If false, PhD students are matched first, then undergraduate and Masters students fill the hours left.', 'taas-core' ),
							'type'        => 'boolean',
							'default'     => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/finalize',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'finalize' ),
					'permission_callback' => TAAS_Auth::require_role( TAAS_Auth::ROLE_ADMIN ),
					'args'                => $this->term_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/release',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_release' ),
					'permission_callback' => $this->read_permission(),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_release_mode' ),
					'permission_callback' => TAAS_Auth::require_role( TAAS_Auth::ROLE_ADMIN ),
					'args'                => array(
						'mode' => array(
							'description' => __( 'together or professors_first.', 'taas-core' ),
							'type'        => 'string',
							'required'    => true,
							'enum'        => TAAS_Match_Release::modes(),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'release' ),
					'permission_callback' => TAAS_Auth::require_role( TAAS_Auth::ROLE_ADMIN ),
					'args'                => array(
						'audience' => array(
							'description' => __( 'all, professors or students. Defaults to the next group the release mode expects.', 'taas-core' ),
							'type'        => 'string',
							'enum'        => TAAS_Match_Release::audiences(),
						),
						'notify'   => array(
							'description' => __( 'Also queue the emails for everyone released. Ignored while mail is off.', 'taas-core' ),
							'type'        => 'boolean',
							'default'     => true,
						),
					),
				),
			)
		);
	}

	/**
	 * GET /matching/release: the current cycle's release state.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_release( $request ) {
		return $this->respond(
			function () {
				$cycle = ( new TAAS_Application_Cycle_Repository() )->current();

				return null === $cycle ? $this->no_current_cycle() : $this->release_state( $cycle );
			}
		);
	}

	/**
	 * PATCH /matching/release: change the release mode.
	 *
	 * Allowed at any time. It only changes which audiences POST /matching/release accepts.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_release_mode( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$mode = (string) $request['mode'];

				if ( ! in_array( $mode, TAAS_Match_Release::modes(), true ) ) {
					return $this->invalid_param( 'mode', __( 'mode must be together or professors_first.', 'taas-core' ) );
				}

				TAAS_Match_Release::set_mode( $mode );

				$cycle = ( new TAAS_Application_Cycle_Repository() )->current();

				return null === $cycle ? array( 'mode' => $mode ) : $this->release_state( $cycle );
			}
		);
	}

	/**
	 * POST /matching/release: release the current cycle's matches, and queue the emails.
	 *
	 * Only the current cycle's term can be released, once admin_matching has
	 * started and nothing is Pending. Releasing a group again changes nothing,
	 * and with notify it queues only the emails not already sent.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function release( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$mode     = TAAS_Match_Release::mode();
				$audience = $request->has_param( 'audience' ) ? (string) $request['audience'] : null;

				if ( null !== $audience && ! in_array( $audience, TAAS_Match_Release::audiences(), true ) ) {
					return $this->invalid_param( 'audience', __( 'audience must be all, professors or students.', 'taas-core' ) );
				}

				// Lock the cycle from the checks to the save, so two releases or a cycle change cannot interleave.
				$cycle = TAAS_Transaction::run(
					function () use ( $mode, $audience ) {
						$current = ( new TAAS_Application_Cycle_Repository() )->current( true );

						if ( null === $current ) {
							return $this->no_current_cycle();
						}

						$audience = $audience ?? TAAS_Match_Release::default_audience( $mode, $current );
						$pending  = $this->applications->progress_for_term( $current->cycle_semester, $current->cycle_year )['applications_pending'];
						$error    = TAAS_Match_Release::release_error( $current, $audience, $mode, $pending );

						if ( null !== $error ) {
							return $error;
						}

						$groups   = TAAS_Match_Release::groups( $audience );
						$released = $current->with_release( $groups['professors'], $groups['students'], new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );

						( new TAAS_Application_Cycle_Repository() )->save( $released );

						return $released;
					}
				);

				if ( is_wp_error( $cycle ) ) {
					return $cycle;
				}

				$notifications = null;

				if ( false !== $request['notify'] && TAAS_Mail_Config::enabled() ) {
					$notifications = ( new TAAS_Notification_Queue() )->queue(
						$cycle->cycle_semester,
						$cycle->cycle_year,
						$cycle->professors_released(),
						$cycle->students_released(),
						null,
						null,
						false,
						TAAS_REST_Notification_Controller::user_id()
					);

					TAAS_Notification_Sender::schedule();
				}

				return $this->release_state( $cycle ) + array(
					'mail_mode'     => TAAS_Mail_Config::mode(),
					'notifications' => $notifications,
				);
			}
		);
	}

	/**
	 * The release state of a cycle, in the shape the release routes send.
	 *
	 * @param TAAS_Application_Cycle $cycle Current cycle.
	 * @return array<string, mixed>
	 * @throws RuntimeException If the query fails.
	 */
	private function release_state( TAAS_Application_Cycle $cycle ): array {
		$mode     = TAAS_Match_Release::mode();
		$response = $cycle->to_response();
		$all_done = $cycle->professors_released() && $cycle->students_released();

		return array(
			'term'                 => $response['term'],
			'year'                 => $response['year'],
			'mode'                 => $mode,
			'professor_release_at' => $response['professor_release_at'],
			'student_release_at'   => $response['student_release_at'],
			'applications_pending' => $this->applications->progress_for_term( $cycle->cycle_semester, $cycle->cycle_year )['applications_pending'],
			'next_audience'        => $all_done ? null : TAAS_Match_Release::default_audience( $mode, $cycle ),
		);
	}

	/**
	 * GET /matching/recommendations: a term's recommended matches.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_recommendations( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				$items = $this->course_recommendations( $this->courses->find_by_term( $term[0], $term[1] ) );

				if ( $request->has_param( 'student_ufid' ) ) {
					$items = self::only_student( $items, (string) $request['student_ufid'] );
				}

				$per_page = (int) $request['per_page'];
				$offset   = ( (int) $request['page'] - 1 ) * $per_page;

				$page = $this->with_course_details( array_slice( $items, $offset, $per_page ) );

				return $this->paged_response( $page, count( $items ), $per_page );
			}
		);
	}

	/**
	 * GET /matching/recommendations/{course_id}: one course's recommended matches.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_course_recommendations( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$course = $this->courses->find( (int) $this->path_param( $request, 'course_id' ) );

				return null === $course ? $this->not_found() : $this->with_course_details( $this->course_recommendations( array( $course ) ) )[0];
			}
		);
	}

	/**
	 * GET /matching/courses: one page of a term's courses with their matches.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_courses( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				$per_page = (int) $request['per_page'];
				$entries  = $this->courses->search_with_professor( $semester, $year, null, null, $per_page, ( (int) $request['page'] - 1 ) * $per_page );

				return $this->paged_response(
					$this->course_matches( $entries ),
					$this->courses->count_search( $semester, $year ),
					$per_page
				);
			}
		);
	}

	/**
	 * GET /matching/courses/{course_id}: one course with its matches.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_course( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$entry = $this->courses->find_with_professor( (int) $this->path_param( $request, 'course_id' ) );

				return null === $entry ? $this->not_found() : $this->course_matches( array( $entry ) )[0];
			}
		);
	}

	/**
	 * GET /matching/courses/{course_id}/applicants: the list the admin chooses from.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_applicants( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$course = $this->courses->find( (int) $this->path_param( $request, 'course_id' ) );

				if ( null === $course ) {
					return $this->not_found();
				}

				return array(
					'course_id'    => $course->course_id,
					'course_notes' => $course->course_notes,
					'applicants'   => $this->applications->matching_applicants( $course->course_id ),
				);
			}
		);
	}

	/**
	 * GET /matching/students: one page of a term's applicants with their matches.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_students( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				$per_page = (int) $request['per_page'];
				$students = $this->applications->students_for_term( $semester, $year, null, $per_page, ( (int) $request['page'] - 1 ) * $per_page );

				return $this->paged_response(
					$this->student_matches( $students, $semester, $year ),
					$this->applications->count_students_for_term( $semester, $year ),
					$per_page
				);
			}
		);
	}

	/**
	 * GET /matching/students/{student_ufid}: one applicant with their matches.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_student( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				$students = $this->applications->students_for_term( $semester, $year, $this->path_param( $request, 'student_ufid' ) );

				return empty( $students ) ? $this->not_found() : $this->student_matches( $students, $semester, $year )[0];
			}
		);
	}

	/**
	 * GET /matching/progress: a term's totals.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_progress( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				return $this->applications->progress_for_term( $semester, $year ) + array(
					'hours_required' => $this->courses->total_weekly_hours( $semester, $year ),
				);
			}
		);
	}

	/**
	 * POST /matching/run: run the matching algorithm for a term.
	 *
	 * Considers every Pending or Matched application in the term. With phd_only (the
	 * default) only PhD students are matched; without it, PhD matching runs again and
	 * undergraduate and Masters students fill the hours left. The algorithm replaces
	 * every saved recommendation with this run's; it changes no application.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				$result = taas_run_matching(
					$this->courses->find_by_term( $semester, $year ),
					$this->applications->find_for_matching( $semester, $year ),
					( new TAAS_Student_Profile_Repository() )->find_for_matching( $semester, $year ),
					false !== $request['phd_only']
				);

				$students_with_hours_left = array();

				foreach ( $result['students_with_hours_left'] as $student_ufid => $hours ) {
					$students_with_hours_left[] = array(
						'student_ufid' => (string) $student_ufid,
						'hours'        => $hours,
					);
				}

				return array(
					'term'                     => $semester->label(),
					'year'                     => $year,
					'recommendations_made'     => array_sum( array_map( 'count', $result['matches'] ) ),
					'unfilled_hours'           => array_sum( $result['unfilled_hours'] ),
					'students_with_hours_left' => $students_with_hours_left,
					'skipped_courses'          => $result['skipped_courses'], // e.g. enrollment under 10
				);
			}
		);
	}

	/**
	 * POST /matching/finalize: reject every application in a term still Pending.
	 *
	 * Only runs for the current cycle's term during admin_matching. No active stage
	 * is not enough, since that is also the case between earlier stages, before HR
	 * or professors have seen the applications. Safe to run again.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function finalize( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				$cycle = ( new TAAS_Application_Cycle_Repository() )->current();

				$is_open = null !== $cycle
					&& $cycle->is_stage_active( TAAS_Cycle_Stage::Admin_Matching )
					&& $semester === $cycle->cycle_semester
					&& $year === $cycle->cycle_year;

				if ( ! $is_open ) {
					return $this->conflict( 'taas_matching_not_open', __( 'Matches can only be finalized for the current cycle\'s term during admin_matching.', 'taas-core' ) );
				}

				$rejected = $this->applications->reject_pending_for_term( $semester, $year );

				return array(
					'term'                  => $semester->label(),
					'year'                  => $year,
					'applications_rejected' => $rejected,
					'matches_made'          => $this->applications->progress_for_term( $semester, $year )['matches_made'],
				);
			}
		);
	}

	/**
	 * Build response data for courses with their recommended matches.
	 *
	 * A course with no recommendations gets an empty list, with all its weekly_hours unfilled.
	 *
	 * @param TAAS_Course[] $courses Courses to describe.
	 * @return array<int, array<string, mixed>>
	 * @throws RuntimeException If the query fails.
	 */
	private function course_recommendations( array $courses ): array {
		$by_course = array();

		$course_ids = array_map( static fn( TAAS_Course $course ) => $course->course_id, $courses );

		foreach ( $this->recommendations->for_courses( $course_ids ) as $recommendation ) {
			$course_id = $recommendation['course_id'];
			unset( $recommendation['course_id'] );

			$by_course[ $course_id ][] = $recommendation;
		}

		return array_map(
			static function ( TAAS_Course $course ) use ( $by_course ) {
				$recommendations = $by_course[ $course->course_id ] ?? array();

				return array(
					'course_id'       => $course->course_id,
					'course_code'     => $course->course_code,
					'course_name'     => $course->course_name,
					'weekly_hours'    => $course->weekly_hours,
					'unfilled_hours'  => null === $course->weekly_hours ? null : $course->weekly_hours - array_sum( array_column( $recommendations, 'hours' ) ),
					'recommendations' => $recommendations,
				);
			},
			$courses
		);
	}

	/**
	 * Add the professor and top ranked applicant to each returned course.
	 *
	 * @param array<int, array<string, mixed>> $items Recommendation items.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_course_details( array $items ): array {
		$details = $this->recommendations->course_details( array_column( $items, 'course_id' ) );

		return array_map(
			static fn( array $item ) => $item + ( $details[ $item['course_id'] ] ?? array(
				'professor_name'     => null,
				'top_ranked_student' => null,
			) ),
			$items
		);
	}

	/**
	 * Narrow recommendations to the courses recommending one student, with only them in each list.
	 *
	 * @param array  $items        Recommendation items.
	 * @param string $student_ufid Student's UFID.
	 * @return array<int, array<string, mixed>>
	 */
	private static function only_student( array $items, string $student_ufid ): array {
		$narrowed = array();

		foreach ( $items as $item ) {
			$item['recommendations'] = array_values(
				array_filter(
					$item['recommendations'],
					static fn( array $recommendation ) => (string) $recommendation['student_ufid'] === $student_ufid
				)
			);

			if ( ! empty( $item['recommendations'] ) ) {
				$narrowed[] = $item;
			}
		}

		return $narrowed;
	}

	/**
	 * Build response data for courses with their matches.
	 *
	 * @param array<int, array{course: TAAS_Course, professor_name: string, professor_email: string}> $entries Courses joined to their professors.
	 * @return array<int, array<string, mixed>>
	 * @throws RuntimeException If the query fails.
	 */
	private function course_matches( array $entries ): array {
		$by_course = array();

		$course_ids = array_map( static fn( array $entry ) => $entry['course']->course_id, $entries );

		foreach ( $this->applications->matches_for_courses( $course_ids ) as $match ) {
			$by_course[ $match['course_id'] ][] = array(
				'application_id' => $match['application_id'],
				'student_ufid'   => $match['student_ufid'],
				'student_name'   => $match['student_name'],
				'assigned_hours' => $match['assigned_hours'],
			);
		}

		return array_map(
			static function ( array $entry ) use ( $by_course ) {
				$course  = $entry['course'];
				$matches = $by_course[ $course->course_id ] ?? array();

				return array(
					'course_id'      => $course->course_id,
					'course_code'    => $course->course_code,
					'course_name'    => $course->course_name,
					'professor_name' => $entry['professor_name'],
					'weekly_hours'   => $course->weekly_hours,
					'assigned_hours' => array_sum( array_column( $matches, 'assigned_hours' ) ),
					'matches'        => $matches,
				);
			},
			$entries
		);
	}

	/**
	 * Build response data for students with their matches in a term.
	 *
	 * @param array<int, array{student_ufid: string, student_name: string, student_email: string, available_hours: ?int}> $students Students from students_for_term().
	 * @param TAAS_Semester                                                                                               $semester Semester of the term.
	 * @param int                                                                                                         $year     Year of the term.
	 * @return array<int, array<string, mixed>>
	 * @throws RuntimeException If the query fails.
	 */
	private function student_matches( array $students, TAAS_Semester $semester, int $year ): array {
		$decisions = array();
		$top_rank  = array();

		$applications = $this->applications->ranked_or_decided_for_students( array_column( $students, 'student_ufid' ), $semester, $year );
		foreach ( $applications as $application ) {
			$ufid = $application['student_ufid'];
			$rank = $application['rank'];
			if ( null !== $rank && ( ! isset( $top_rank[ $ufid ] ) || $rank < $top_rank[ $ufid ]['rank'] ) ) {
				$top_rank[ $ufid ] = array(
					'rank'        => $rank,
					'course_code' => $application['course_code'],
				);
			}

			if ( TAAS_Match_Status::Pending === $application['status'] ) {
				continue;
			}
			$decisions[ $ufid ][ $application['status']->value ][] = array(
				'application_id' => $application['application_id'],
				'course_id'      => $application['course_id'],
				'course_code'    => $application['course_code'],
				'assigned_hours' => $application['assigned_hours'],
			);
		}

		return array_map(
			static function ( array $student ) use ( $decisions, $top_rank ) {
				$ufid    = $student['student_ufid'];
				$matches = $decisions[ $ufid ][ TAAS_Match_Status::Matched->value ] ?? array();

				return $student + array(
					'assigned_hours'        => array_sum( array_column( $matches, 'assigned_hours' ) ),
					'matches'               => $matches,
					'top_ranked_course'     => $top_rank[ $ufid ]['course_code'] ?? null,
					'declined_applications' => $decisions[ $ufid ][ TAAS_Match_Status::Rejected->value ] ?? array(),
				);
			},
			$students
		);
	}
}
