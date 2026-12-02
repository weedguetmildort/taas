<?php
/**
 * Rules for releasing a term's matches to professors and results to students.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Who may see a term's matches, and when the admin may release them.
 *
 * Until the admin releases the current cycle's term, professors cannot read their
 * matches and students see every application in that term as Pending. The
 * release dates live on the application cycle (TAAS_Application_Cycle). The
 * release mode decides whether both groups are released by one action
 * (together) or professors first and students later (professors_first).
 *
 * A release is never undone, and needs the term to be final: admin_matching has
 * started and no application is still Pending, which POST /matching/finalize ensures.
 */
final class TAAS_Match_Release {

	/**
	 * Release professors and students in one action.
	 */
	public const MODE_TOGETHER = 'together';

	/**
	 * Release professors first, then students in a second action.
	 */
	public const MODE_PROFESSORS_FIRST = 'professors_first';

	/**
	 * Audience values POST /matching/release accepts.
	 */
	public const AUDIENCE_ALL        = 'all';
	public const AUDIENCE_PROFESSORS = 'professors';
	public const AUDIENCE_STUDENTS   = 'students';

	/**
	 * Option holding the release mode.
	 */
	private const MODE_OPTION = 'taas_release_mode';

	/**
	 * Every release mode.
	 *
	 * @return string[]
	 */
	public static function modes(): array {
		return array( self::MODE_TOGETHER, self::MODE_PROFESSORS_FIRST );
	}

	/**
	 * Every audience.
	 *
	 * @return string[]
	 */
	public static function audiences(): array {
		return array( self::AUDIENCE_ALL, self::AUDIENCE_PROFESSORS, self::AUDIENCE_STUDENTS );
	}

	/**
	 * The current release mode, together unless the admin chose otherwise.
	 *
	 * @return string One of the MODE_* constants.
	 */
	public static function mode(): string {
		$mode = get_option( self::MODE_OPTION, self::MODE_TOGETHER );

		return in_array( $mode, self::modes(), true ) ? $mode : self::MODE_TOGETHER;
	}

	/**
	 * Save the release mode.
	 *
	 * @param string $mode One of the MODE_* constants.
	 * @return void
	 * @throws InvalidArgumentException If the mode is unknown.
	 */
	public static function set_mode( string $mode ): void {
		if ( ! in_array( $mode, self::modes(), true ) ) {
			throw new InvalidArgumentException( 'Unknown release mode.' );
		}

		update_option( self::MODE_OPTION, $mode, false );
	}

	/**
	 * The audience a release with no audience given should use.
	 *
	 * @param string                 $mode  Release mode.
	 * @param TAAS_Application_Cycle $cycle Current cycle.
	 * @return string
	 */
	public static function default_audience( string $mode, TAAS_Application_Cycle $cycle ): string {
		if ( self::MODE_PROFESSORS_FIRST === $mode ) {
			return $cycle->professors_released() ? self::AUDIENCE_STUDENTS : self::AUDIENCE_PROFESSORS;
		}

		return self::AUDIENCE_ALL;
	}

	/**
	 * Why the cycle's term cannot be released to this audience now, or null if it can.
	 *
	 * The audience all is accepted in either mode and releases whoever is not
	 * released yet. The audiences professors and students are only accepted in
	 * professors_first mode, and students only once professors are released.
	 *
	 * @param TAAS_Application_Cycle $cycle    Current cycle.
	 * @param string                 $audience One of the AUDIENCE_* constants.
	 * @param string                 $mode     Release mode.
	 * @param int                    $pending  Applications still Pending in the cycle's term.
	 * @param DateTimeImmutable|null $now      Time to check; null for the real clock.
	 * @return WP_Error|null
	 */
	public static function release_error( TAAS_Application_Cycle $cycle, string $audience, string $mode, int $pending, ?DateTimeImmutable $now = null ): ?WP_Error {
		if ( ! $cycle->has_stage_started( TAAS_Cycle_Stage::Admin_Matching, $now ) ) {
			return self::conflict( 'taas_matching_not_open', __( 'Matches can only be released once admin_matching has started.', 'taas-core' ) );
		}

		if ( $pending > 0 ) {
			return self::conflict(
				'taas_matches_not_final',
				/* translators: %d: number of applications still Pending. */
				sprintf( __( 'Finalize matches first: %d applications are still Pending.', 'taas-core' ), $pending )
			);
		}

		if ( self::AUDIENCE_ALL !== $audience && self::MODE_PROFESSORS_FIRST !== $mode ) {
			return self::conflict( 'taas_release_mode', __( 'The release mode is together, so release everyone at once with audience all.', 'taas-core' ) );
		}

		if ( self::AUDIENCE_STUDENTS === $audience && ! $cycle->professors_released( $now ) ) {
			return self::conflict( 'taas_professors_not_released', __( 'Release matches to professors before releasing results to students.', 'taas-core' ) );
		}

		return null;
	}

	/**
	 * Which groups an audience releases.
	 *
	 * @param string $audience One of the AUDIENCE_* constants.
	 * @return array{professors: bool, students: bool}
	 */
	public static function groups( string $audience ): array {
		return array(
			'professors' => self::AUDIENCE_STUDENTS !== $audience,
			'students'   => self::AUDIENCE_PROFESSORS !== $audience,
		);
	}

	/**
	 * Whether students must not see the results of applications in this term yet.
	 *
	 * Only the current cycle's term is held back. Other terms show what is stored.
	 *
	 * @param TAAS_Semester               $semester Term's semester.
	 * @param int                         $year     Term's year.
	 * @param TAAS_Application_Cycle|null $cycle    Current cycle, or null if none is set.
	 * @return bool
	 */
	public static function hides_student_results( TAAS_Semester $semester, int $year, ?TAAS_Application_Cycle $cycle ): bool {
		return null !== $cycle && $cycle->is_term( $semester, $year ) && ! $cycle->students_released();
	}

	/**
	 * The match_status value a student may see: Matched and Rejected read as Pending while results are hidden.
	 *
	 * @param int  $status Stored match_status.
	 * @param bool $hidden Whether the term's results are hidden from students.
	 * @return int
	 */
	public static function student_visible_status( int $status, bool $hidden ): int {
		$decided = array( TAAS_Match_Status::Matched->value, TAAS_Match_Status::Rejected->value );

		return $hidden && in_array( $status, $decided, true ) ? TAAS_Match_Status::Pending->value : $status;
	}

	/**
	 * A 409 error.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for debugging.
	 * @return WP_Error
	 */
	private static function conflict( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 409 ) );
	}
}
