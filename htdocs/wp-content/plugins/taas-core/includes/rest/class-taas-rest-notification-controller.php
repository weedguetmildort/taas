<?php
/**
 * REST controller for match notification emails.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Routes under taas/v1/notifications, all admin-only.
 *
 *   GET  /notifications             a term's totals, release state and what blocks sending
 *   GET  /notifications/courses     each course with matches: its professor email's status
 *   GET  /notifications/students    each decided student: their email's status
 *   POST /notifications/send        queue emails (all by default, or chosen courses and students) and send a first batch
 *   POST /notifications/process     send the next batch, for the admin page to call while it is open
 *
 * Releasing a term (POST /matching/release) queues its emails too. Sending is
 * only for the current cycle's term, after release, with no application Pending,
 * and with mail on (TAAS_Mail_Config). See TAAS_Notification_Queue for statuses.
 */
final class TAAS_REST_Notification_Controller extends TAAS_REST_Controller {

	use TAAS_REST_Term_Params;

	/**
	 * Seconds POST /notifications/send spends on its first batch, so the response stays quick.
	 */
	private const SEND_TIME_BUDGET = 10;

	/**
	 * Applications table.
	 *
	 * @var TAAS_Application_Repository
	 */
	private TAAS_Application_Repository $applications;

	/**
	 * Create the controller.
	 */
	public function __construct() {
		parent::__construct( 'notifications' );

		$this->applications = new TAAS_Application_Repository();
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$reads = array(
			''          => array( 'get_summary', $this->term_args() ),
			'/courses'  => array( 'get_courses', $this->get_collection_params() + $this->term_args() ),
			'/students' => array( 'get_students', $this->get_collection_params() + $this->term_args() ),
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
			'/' . $this->rest_base . '/send',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send' ),
					'permission_callback' => TAAS_Auth::require_role( TAAS_Auth::ROLE_ADMIN ),
					'args'                => array(
						'course_ids'    => array(
							'description' => __( 'Only these courses\' professor emails.', 'taas-core' ),
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
						'student_ufids' => array(
							'description' => __( 'Only these students\' emails.', 'taas-core' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
						),
						'resend'        => array(
							'description' => __( 'Send even when the last email sent says the same.', 'taas-core' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/process',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'process' ),
					'permission_callback' => TAAS_Auth::require_role( TAAS_Auth::ROLE_ADMIN ),
				),
			)
		);
	}

	/**
	 * GET /notifications: a term's totals, release state, and what blocks sending.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_summary( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				list( $semester, $year ) = $term;

				$cycle    = ( new TAAS_Application_Cycle_Repository() )->current();
				$current  = null !== $cycle && $cycle->is_term( $semester, $year ) ? $cycle : null;
				$pending  = $this->applications->progress_for_term( $semester, $year )['applications_pending'];
				$overview = ( new TAAS_Notification_Queue() )->overview( $semester, $year );

				return array(
					'term'                 => $semester->label(),
					'year'                 => $year,
					'mail_mode'            => TAAS_Mail_Config::mode(),
					'rate_per_minute'      => TAAS_Mail_Config::rate_per_minute(),
					'release_mode'         => TAAS_Match_Release::mode(),
					'professor_release_at' => $current?->to_response()['professor_release_at'],
					'student_release_at'   => $current?->to_response()['student_release_at'],
					'applications_pending' => $pending,
					'blockers'             => self::blockers( $current, $pending ),
					'professors'           => self::tally( $overview['professors'] ),
					'students'             => self::tally( $overview['students'] ),
				);
			}
		);
	}

	/**
	 * GET /notifications/courses: each course with matches, and its professor email's status.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_courses( $request ) {
		return $this->overview_page( $request, 'professors' );
	}

	/**
	 * GET /notifications/students: each decided student, and their email's status.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_students( $request ) {
		return $this->overview_page( $request, 'students' );
	}

	/**
	 * POST /notifications/send: queue emails for the current cycle's term and send a first batch.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send( $request ) {
		return $this->respond(
			function () use ( $request ) {
				$course_ids    = $this->id_list( $request, 'course_ids', static fn( $id ) => is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? (int) $id : null );
				$student_ufids = $this->id_list( $request, 'student_ufids', static fn( $ufid ) => is_string( $ufid ) && '' !== $ufid && strlen( $ufid ) <= 8 ? $ufid : null );

				if ( is_wp_error( $course_ids ) ) {
					return $course_ids;
				}

				if ( is_wp_error( $student_ufids ) ) {
					return $student_ufids;
				}

				if ( ! TAAS_Mail_Config::enabled() ) {
					return $this->conflict( 'taas_mail_off', __( 'Email sending is turned off (TAAS_MAIL_MODE).', 'taas-core' ) );
				}

				$cycle = ( new TAAS_Application_Cycle_Repository() )->current();

				if ( null === $cycle ) {
					return $this->no_current_cycle();
				}

				$semester = $cycle->cycle_semester;
				$year     = $cycle->cycle_year;
				$pending  = $this->applications->progress_for_term( $semester, $year )['applications_pending'];

				if ( $pending > 0 ) {
					/* translators: %d: number of applications still Pending. */
					return $this->conflict( 'taas_matches_not_final', sprintf( __( 'Finalize matches first: %d applications are still Pending.', 'taas-core' ), $pending ) );
				}

				$professors = $cycle->professors_released();
				$students   = $cycle->students_released();
				$all        = null === $course_ids && null === $student_ufids;

				$unreleased = ( ! $professors && ! $students )
					|| ( null !== $course_ids && ! $professors )
					|| ( null !== $student_ufids && ! $students );

				if ( $unreleased ) {
					return $this->conflict( 'taas_not_released', __( 'Release the matches to that group before emailing it.', 'taas-core' ) );
				}

				$counts = ( new TAAS_Notification_Queue() )->queue(
					$semester,
					$year,
					$professors && ( $all || null !== $course_ids ),
					$students && ( $all || null !== $student_ufids ),
					$course_ids,
					$student_ufids,
					(bool) $request['resend'],
					self::user_id()
				);

				$progress = ( new TAAS_Notification_Sender() )->process( self::SEND_TIME_BUDGET );

				if ( $progress['remaining'] > 0 ) {
					TAAS_Notification_Sender::schedule( MINUTE_IN_SECONDS );
				}

				return array(
					'term' => $semester->label(),
					'year' => $year,
				) + $counts + array( 'progress' => $progress );
			}
		);
	}

	/**
	 * POST /notifications/process: send the next batch.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function process( $request ) {
		return $this->respond(
			function () {
				$progress = ( new TAAS_Notification_Sender() )->process();

				if ( $progress['remaining'] > 0 && in_array( $progress['state'], array( 'sent', 'throttled', 'waiting' ), true ) ) {
					TAAS_Notification_Sender::schedule( MINUTE_IN_SECONDS );
				}

				return $progress;
			}
		);
	}

	/**
	 * One page of the overview for professors or students.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @param string          $group   professors or students.
	 * @return WP_REST_Response|WP_Error
	 */
	private function overview_page( $request, string $group ) {
		return $this->respond(
			function () use ( $request, $group ) {
				$term = $this->requested_term( $request );

				if ( is_wp_error( $term ) ) {
					return $term;
				}

				$items    = ( new TAAS_Notification_Queue() )->overview( $term[0], $term[1] )[ $group ];
				$per_page = (int) $request['per_page'];
				$offset   = ( (int) $request['page'] - 1 ) * $per_page;

				return $this->paged_response( array_slice( $items, $offset, $per_page ), count( $items ), $per_page );
			}
		);
	}

	/**
	 * Read an optional list of ids from the body.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @param string          $param   Parameter name.
	 * @param callable        $parse   Returns the id, or null if a value is not a valid id.
	 * @return array|null|WP_Error The ids without duplicates, null if the parameter was not sent, or a 400.
	 */
	private function id_list( $request, string $param, callable $parse ) {
		if ( ! $request->has_param( $param ) || null === $request[ $param ] ) {
			return null;
		}

		if ( ! is_array( $request[ $param ] ) ) {
			return $this->invalid_param( $param, __( 'Send a list.', 'taas-core' ) );
		}

		$ids = array();

		foreach ( $request[ $param ] as $value ) {
			$id = $parse( $value );

			if ( null === $id ) {
				return $this->invalid_param( $param, __( 'The list holds a value that is not a valid id.', 'taas-core' ) );
			}

			$ids[] = $id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * What stops emails being sent for a term right now, as codes.
	 *
	 * @param TAAS_Application_Cycle|null $current The current cycle if it is for this term, otherwise null.
	 * @param int                         $pending Applications still Pending in the term.
	 * @return string[]
	 */
	private static function blockers( ?TAAS_Application_Cycle $current, int $pending ): array {
		$blockers = array();

		if ( ! TAAS_Mail_Config::enabled() ) {
			$blockers[] = 'mail_off';
		}

		if ( null === $current ) {
			$blockers[] = 'not_current_term';
		}

		if ( $pending > 0 ) {
			$blockers[] = 'applications_pending';
		}

		if ( null !== $current && ! $current->professors_released() ) {
			$blockers[] = 'professors_not_released';
		}

		if ( null !== $current && ! $current->students_released() ) {
			$blockers[] = 'students_not_released';
		}

		return $blockers;
	}

	/**
	 * Count a group's targets by status.
	 *
	 * @param array $items Overview entries, each with a status.
	 * @return array<string, int>
	 */
	private static function tally( array $items ): array {
		$counts = array(
			'total'    => count( $items ),
			'not_sent' => 0,
			'queued'   => 0,
			'sending'  => 0,
			'sent'     => 0,
			'changed'  => 0,
			'failed'   => 0,
		);

		foreach ( $items as $item ) {
			++$counts[ $item['status'] ];
		}

		return $counts;
	}

	/**
	 * The signed-in admin's WordPress user id, or null (as in local development).
	 *
	 * @return int|null
	 */
	public static function user_id(): ?int {
		$id = TAAS_Auth::current_user()['wp_user_id'] ?? null;

		return null === $id ? null : (int) $id;
	}
}
