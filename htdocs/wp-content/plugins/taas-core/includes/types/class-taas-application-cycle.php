<?php
/**
 * Row type for the application_cycle table.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * The current application cycle: one term's run through the stages.
 *
 * Immutable. from_row() accepts a row from $wpdb (object or ARRAY_A) and
 * to_row() returns column => value, ready for $wpdb->replace().
 *
 * $stage_dates holds only the stages that have dates, keyed by stage label, as
 * array{start_at: ?DateTimeImmutable, end_at: ?DateTimeImmutable}. All dates are UTC.
 * Active stages are not stored: each stage is open according to its own dates.
 *
 * The release dates record when the admin released the term's matches to
 * professors and its results to students. Null means not released yet. A release
 * is never undone, and only TAAS_REST_Matching_Controller::release() sets one.
 */
final class TAAS_Application_Cycle {

	/**
	 * The primary key of the one row this table holds.
	 */
	public const CURRENT_ID = 1;

	/**
	 * Timestamp format used by the API.
	 */
	private const API_DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

	/**
	 * Create an application cycle row.
	 *
	 * @param TAAS_Semester          $cycle_semester       Semester of the cycle.
	 * @param int                    $cycle_year           Year of the cycle.
	 * @param array                  $stage_dates          Dates by stage label, see the class docblock.
	 * @param DateTimeImmutable|null $professor_release_at When matches were released to professors, or null.
	 * @param DateTimeImmutable|null $student_release_at   When results were released to students, or null.
	 * @throws InvalidArgumentException If the year is invalid.
	 */
	public function __construct(
		public readonly TAAS_Semester $cycle_semester,
		public readonly int $cycle_year,
		public readonly array $stage_dates = array(),
		public readonly ?DateTimeImmutable $professor_release_at = null,
		public readonly ?DateTimeImmutable $student_release_at = null,
	) {
		TAAS_Guard::year( 'cycle_year', $cycle_year );
	}

	/**
	 * Build an instance from a database row.
	 *
	 * @param array|object $row Database row.
	 * @throws UnexpectedValueException If cycle_semester is missing or invalid.
	 */
	public static function from_row( array|object $row ): self {
		$r = TAAS_Cast::row( $row );

		$semester = TAAS_Cast::enum_or_null( TAAS_Semester::class, $r['cycle_semester'] ?? null );

		if ( null === $semester ) {
			throw new UnexpectedValueException( 'Invalid application_cycle row: bad cycle_semester.' );
		}

		$dates = array();

		foreach ( TAAS_Cycle_Stage::cases() as $stage ) {
			$start_at = TAAS_Cast::utc_datetime_or_null( $r[ $stage->label() . '_start_at' ] ?? null );
			$end_at   = TAAS_Cast::utc_datetime_or_null( $r[ $stage->label() . '_end_at' ] ?? null );

			if ( null !== $start_at || null !== $end_at ) {
				$dates[ $stage->label() ] = array(
					'start_at' => $start_at,
					'end_at'   => $end_at,
				);
			}
		}

		return new self(
			$semester,
			TAAS_Cast::int( $r['cycle_year'] ?? 0 ),
			$dates,
			TAAS_Cast::utc_datetime_or_null( $r['professor_release_at'] ?? null ),
			TAAS_Cast::utc_datetime_or_null( $r['student_release_at'] ?? null )
		);
	}

	/**
	 * Parse an API timestamp, e.g. 2026-11-16T04:59:59Z.
	 *
	 * @param string $value Timestamp from a request.
	 * @return DateTimeImmutable|null Null if it is not a real UTC timestamp in that format.
	 */
	public static function parse_api_date( string $value ): ?DateTimeImmutable {
		// createFromFormat() throws a ValueError on a null byte, which JSON can send as \u0000.
		if ( str_contains( $value, "\0" ) ) {
			return null;
		}

		$date   = DateTimeImmutable::createFromFormat( '!' . self::API_DATE_FORMAT, $value, new DateTimeZone( 'UTC' ) );
		$errors = DateTimeImmutable::getLastErrors();

		// Reject impossible dates (2026-02-31) that PHP would otherwise roll over.
		if ( false === $date || ( false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			return null;
		}

		return $date;
	}

	/**
	 * All stages whose own start/end window contains the given time.
	 *
	 * @param DateTimeImmutable|null $now Time to check; null for the real clock.
	 * @return list<TAAS_Cycle_Stage>
	 */
	public function active_stages( ?DateTimeImmutable $now = null ): array {
		$now = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		return array_values(
			array_filter(
				TAAS_Cycle_Stage::cases(),
				function ( TAAS_Cycle_Stage $stage ) use ( $now ) {
					$dates = $this->stage_dates[ $stage->label() ] ?? array();
					$start = $dates['start_at'] ?? null;
					$end = $dates['end_at'] ?? null;
					return null !== $start && $start <= $now && ( null === $end || $now < $end );
				}
			)
		);
	}

	/**
	 * Whether the requested stage's own window is open.
	 *
	 * @param TAAS_Cycle_Stage       $stage Stage to check.
	 * @param DateTimeImmutable|null $now Time to check; null for the real clock.
	 * @return bool
	 */
	public function is_stage_active( TAAS_Cycle_Stage $stage, ?DateTimeImmutable $now = null ): bool {
		return in_array( $stage, $this->active_stages( $now ), true );
	}

	/**
	 * Latest-starting active stage, retained for older API consumers.
	 * Use is_stage_active() for access checks when stages overlap.
	 *
	 * @param DateTimeImmutable|null $now Time to check; null for the real clock.
	 * @return TAAS_Cycle_Stage|null
	 */
	public function active_stage( ?DateTimeImmutable $now = null ): ?TAAS_Cycle_Stage {
		$active = null;
		$latest = null;
		foreach ( $this->active_stages( $now ) as $stage ) {
			$start = $this->stage_dates[ $stage->label() ]['start_at'];
			if ( null === $latest || $start > $latest ) {
				$active = $stage;
				$latest = $start;
			}
		}
		return $active;
	}

	/**
	 * Whether the admin has released this cycle's matches to professors.
	 *
	 * Once released, professors can read their courses and matches in any stage.
	 *
	 * @param DateTimeImmutable|null $now Time to check; null for the real clock.
	 * @return bool
	 */
	public function professors_released( ?DateTimeImmutable $now = null ): bool {
		return null !== $this->professor_release_at
			&& $this->professor_release_at <= ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Whether the admin has released this cycle's results to students.
	 *
	 * Until then students see every application in this cycle's term as Pending.
	 *
	 * @param DateTimeImmutable|null $now Time to check; null for the real clock.
	 * @return bool
	 */
	public function students_released( ?DateTimeImmutable $now = null ): bool {
		return null !== $this->student_release_at
			&& $this->student_release_at <= ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Whether this cycle is for the given term.
	 *
	 * @param TAAS_Semester $semester Semester to compare.
	 * @param int           $year     Year to compare.
	 * @return bool
	 */
	public function is_term( TAAS_Semester $semester, int $year ): bool {
		return $semester === $this->cycle_semester && $year === $this->cycle_year;
	}

	/**
	 * Whether a stage's start_at has come, whether or not it has ended since.
	 *
	 * @param TAAS_Cycle_Stage       $stage Stage to check.
	 * @param DateTimeImmutable|null $now   Time to check; null for the real clock.
	 * @return bool
	 */
	public function has_stage_started( TAAS_Cycle_Stage $stage, ?DateTimeImmutable $now = null ): bool {
		$start = $this->stage_dates[ $stage->label() ]['start_at'] ?? null;

		return null !== $start && $start <= ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * A copy with new stage dates, or for a new term, keeping the releases only when the term stays the same.
	 *
	 * @param TAAS_Semester $semester    Semester of the new cycle.
	 * @param int           $year        Year of the new cycle.
	 * @param array         $stage_dates Dates by stage label, see the class docblock.
	 * @return self
	 */
	public function with_schedule( TAAS_Semester $semester, int $year, array $stage_dates ): self {
		$same_term = $this->is_term( $semester, $year );

		return new self(
			$semester,
			$year,
			$stage_dates,
			$same_term ? $this->professor_release_at : null,
			$same_term ? $this->student_release_at : null
		);
	}

	/**
	 * A copy with the given audiences released at $now. An audience already released keeps its first date.
	 *
	 * @param bool              $professors Release matches to professors.
	 * @param bool              $students   Release results to students.
	 * @param DateTimeImmutable $now        Release time, UTC.
	 * @return self
	 */
	public function with_release( bool $professors, bool $students, DateTimeImmutable $now ): self {
		return new self(
			$this->cycle_semester,
			$this->cycle_year,
			$this->stage_dates,
			$this->professor_release_at ?? ( $professors ? $now : null ),
			$this->student_release_at ?? ( $students ? $now : null )
		);
	}

	/**
	 * Return the row as column => value, ready for $wpdb->replace().
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		$row = array(
			'cycle_id'       => self::CURRENT_ID,
			'cycle_semester' => $this->cycle_semester->value,
			'cycle_year'     => $this->cycle_year,
		);

		foreach ( TAAS_Cycle_Stage::cases() as $stage ) {
			$dates = $this->stage_dates[ $stage->label() ] ?? null;

			$row[ $stage->label() . '_start_at' ] = ( $dates['start_at'] ?? null )?->format( 'Y-m-d H:i:s' );
			$row[ $stage->label() . '_end_at' ]   = ( $dates['end_at'] ?? null )?->format( 'Y-m-d H:i:s' );
		}

		$row['professor_release_at'] = $this->professor_release_at?->format( 'Y-m-d H:i:s' );
		$row['student_release_at']   = $this->student_release_at?->format( 'Y-m-d H:i:s' );

		return $row;
	}

	/**
	 * Return the cycle in the shape the API sends.
	 *
	 * @param DateTimeImmutable|null $now Time to report the active stage for; null for the real clock.
	 * @return array<string, mixed>
	 */
	public function to_response( ?DateTimeImmutable $now = null ): array {
		$now = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$stage_dates = array();

		foreach ( TAAS_Cycle_Stage::cases() as $stage ) {
			$dates = $this->stage_dates[ $stage->label() ] ?? null;

			$stage_dates[ $stage->label() ] = null === $dates ? null : array(
				'start_at' => $dates['start_at']?->format( self::API_DATE_FORMAT ),
				'end_at'   => $dates['end_at']?->format( self::API_DATE_FORMAT ),
			);
		}

		return array(
			'term'                 => $this->cycle_semester->label(),
			'year'                 => $this->cycle_year,
			'stage'                => $this->active_stage( $now )?->label(),
			'stages'               => array_map( static fn( TAAS_Cycle_Stage $stage ) => $stage->label(), $this->active_stages( $now ) ),
			'stage_dates'          => $stage_dates,
			'professor_release_at' => $this->professor_release_at?->format( self::API_DATE_FORMAT ),
			'student_release_at'   => $this->student_release_at?->format( self::API_DATE_FORMAT ),
		);
	}
}
