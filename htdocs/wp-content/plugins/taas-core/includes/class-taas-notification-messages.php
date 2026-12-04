<?php
/**
 * Who gets which match email, and what it says.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Builds the match emails from a term's applications. Pure: no database, no sending.
 *
 * The targets() method turns the term's courses and its applications into one
 * target per email, keyed by TAAS_Notification::target_key():
 *
 *   Every course in the term -> one professor_course email to its professor, listing
 *     its Matched TAs, or saying no TA was assigned.
 *   A student with at least one Matched application -> one student_matched email listing every match.
 *   A student whose applications were all Rejected -> one student_not_selected email.
 *
 * A student with a Pending application and no match yet gets no target: their
 * result is not decided, and sending waits for zero Pending anyway.
 *
 * hash() fingerprints what an email says, without its recipient's address, so a
 * match changed after sending shows up as a different hash.
 */
final class TAAS_Notification_Messages {

	/**
	 * One target per email, see the class docblock.
	 *
	 * @param array $rows         Rows from TAAS_Application_Repository::notification_rows(), in its order.
	 * @param array $term_courses Rows from TAAS_Course_Repository::notification_courses(): every course in the term.
	 * @return array{professors: array<string, array>, students: array<string, array>}
	 */
	public static function targets( array $rows, array $term_courses ): array {
		$courses  = array();
		$students = array();
		$pending  = array();

		// Every course gets an email, so a professor whose course has no TA hears that too.
		foreach ( $term_courses as $course ) {
			$courses[ TAAS_Notification::course_key( $course['course_id'] ) ] = self::course_target( $course );
		}

		foreach ( $rows as $row ) {
			$student_key = TAAS_Notification::student_key( $row['student_ufid'] );

			$students[ $student_key ] ??= array(
				'kind'          => TAAS_Notification_Kind::Student_Not_Selected,
				'student_ufid'  => $row['student_ufid'],
				'student_name'  => $row['student_name'],
				'student_email' => $row['student_email'],
				'courses'       => array(),
			);

			if ( TAAS_Match_Status::Pending->value === $row['match_status'] ) {
				$pending[ $student_key ] = true;
				continue;
			}

			if ( TAAS_Match_Status::Matched->value !== $row['match_status'] ) {
				continue;
			}

			$students[ $student_key ]['kind']      = TAAS_Notification_Kind::Student_Matched;
			$students[ $student_key ]['courses'][] = array(
				'course_code'     => $row['course_code'],
				'course_name'     => $row['course_name'],
				'assigned_hours'  => $row['assigned_hours'],
				'professor_name'  => $row['professor_name'],
				'professor_email' => $row['professor_email'],
			);

			$course_key = TAAS_Notification::course_key( $row['course_id'] );

			$courses[ $course_key ] ??= self::course_target( $row );

			$courses[ $course_key ]['tas'][] = array(
				'student_name'   => $row['student_name'],
				'student_email'  => $row['student_email'],
				'assigned_hours' => $row['assigned_hours'],
			);
		}

		// Undecided students have no email until their last application is decided.
		foreach ( array_keys( $pending ) as $student_key ) {
			if ( TAAS_Notification_Kind::Student_Matched !== $students[ $student_key ]['kind'] ) {
				unset( $students[ $student_key ] );
			}
		}

		return array(
			'professors' => $courses,
			'students'   => $students,
		);
	}

	/**
	 * A course's professor target with no TAs yet.
	 *
	 * @param array $course A course row, or an application row, which has the same course fields.
	 * @return array
	 */
	private static function course_target( array $course ): array {
		return array(
			'kind'            => TAAS_Notification_Kind::Professor_Course,
			'course_id'       => $course['course_id'],
			'course_code'     => $course['course_code'],
			'course_name'     => $course['course_name'],
			'weekly_hours'    => $course['weekly_hours'],
			'professor_name'  => $course['professor_name'],
			'professor_email' => $course['professor_email'],
			'tas'             => array(),
		);
	}

	/**
	 * Where a target's email goes.
	 *
	 * @param array $target One target from targets().
	 * @return string
	 */
	public static function recipient( array $target ): string {
		return TAAS_Notification_Kind::Professor_Course === $target['kind'] ? $target['professor_email'] : $target['student_email'];
	}

	/**
	 * Fingerprint of what a target's email says, leaving out its recipient's address.
	 *
	 * @param array $target One target from targets().
	 * @return string 64 hex characters.
	 */
	public static function hash( array $target ): string {
		if ( TAAS_Notification_Kind::Professor_Course === $target['kind'] ) {
			$content = array(
				$target['kind']->value,
				$target['course_code'],
				$target['course_name'],
				$target['weekly_hours'],
				$target['professor_name'],
				array_map( static fn( array $ta ) => array_values( $ta ), $target['tas'] ),
			);
		} else {
			$content = array(
				$target['kind']->value,
				$target['student_name'],
				array_map( static fn( array $course ) => array_values( $course ), $target['courses'] ),
			);
		}

		return hash( 'sha256', (string) wp_json_encode( $content ) );
	}

	/**
	 * A target's email.
	 *
	 * @param array $target  One target from targets().
	 * @param array $context term (e.g. Spring 2027), signature, invite_replies (bool), professor_url, student_url.
	 * @return array{subject: string, text: string, html: string}
	 */
	public static function message( array $target, array $context ): array {
		$content = match ( $target['kind'] ) {
			TAAS_Notification_Kind::Professor_Course     => self::professor_course( $target, $context ),
			TAAS_Notification_Kind::Student_Matched      => self::student_matched( $target, $context ),
			TAAS_Notification_Kind::Student_Not_Selected => self::student_not_selected( $target, $context ),
		};

		$content['closing'] = empty( $context['invite_replies'] ) ? array() : array( 'If you have any questions, reply to this email.' );

		return array(
			'subject' => $content['subject'],
			'text'    => self::text( $content, (string) $context['signature'] ),
			'html'    => self::html( $content, (string) $context['signature'] ),
		);
	}

	/**
	 * The professor's email for one course.
	 *
	 * @param array $target  Professor target.
	 * @param array $context See message().
	 * @return array Content, see text().
	 */
	private static function professor_course( array $target, array $context ): array {
		$course = $target['course_code'] . ' ' . $target['course_name'];

		if ( empty( $target['tas'] ) ) {
			return array(
				'subject'  => sprintf( 'TA assignments for %s, %s', $target['course_code'], $context['term'] ),
				'greeting' => sprintf( 'Hello %s,', $target['professor_name'] ),
				'before'   => array( sprintf( 'No teaching assistants have been assigned to %s for %s.', $course, $context['term'] ) ),
				'items'    => array(),
				'after'    => array(),
				'link'     => self::link( 'You can sign in to TAAS here:', $context['professor_url'] ?? '' ),
			);
		}

		$assigned = array_sum( array_column( $target['tas'], 'assigned_hours' ) );
		$total    = null === $target['weekly_hours']
			? sprintf( 'In total, %d weekly TA hours are assigned to this course.', $assigned )
			: sprintf( 'In total, %d of the course\'s %d weekly TA hours are assigned.', $assigned, $target['weekly_hours'] );

		return array(
			'subject'  => sprintf( 'TA assignments for %s, %s', $target['course_code'], $context['term'] ),
			'greeting' => sprintf( 'Hello %s,', $target['professor_name'] ),
			'before'   => array(
				sprintf(
					1 === count( $target['tas'] )
						? 'The following teaching assistant has been assigned to %s for %s:'
						: 'The following teaching assistants have been assigned to %s for %s:',
					$course,
					$context['term']
				),
			),
			'items'    => array_map(
				static fn( array $ta ) => sprintf( '%s (%s): %s per week', $ta['student_name'], $ta['student_email'], self::hours( $ta['assigned_hours'] ) ),
				$target['tas']
			),
			'after'    => array( $total ),
			'link'     => self::link( 'You can sign in to TAAS here:', $context['professor_url'] ?? '' ),
		);
	}

	/**
	 * A matched student's email, listing every course they were matched to.
	 *
	 * @param array $target  Student target.
	 * @param array $context See message().
	 * @return array Content, see text().
	 */
	private static function student_matched( array $target, array $context ): array {
		return array(
			'subject'  => sprintf( 'Your TA assignment for %s', $context['term'] ),
			'greeting' => sprintf( 'Hello %s,', $target['student_name'] ),
			'before'   => array( sprintf( 'Congratulations! You have been assigned as a teaching assistant for %s:', $context['term'] ) ),
			'items'    => array_map(
				static fn( array $course ) => sprintf(
					'%s %s: %s per week. Instructor: %s (%s)',
					$course['course_code'],
					$course['course_name'],
					self::hours( $course['assigned_hours'] ),
					$course['professor_name'],
					$course['professor_email']
				),
				$target['courses']
			),
			'after'    => array(),
			'link'     => self::link( 'You can also see your assignment on your application status page:', $context['student_url'] ?? '' ),
		);
	}

	/**
	 * The email for a student who was not selected. Kept generic and kind on purpose.
	 *
	 * @param array $target  Student target.
	 * @param array $context See message().
	 * @return array Content, see text().
	 */
	private static function student_not_selected( array $target, array $context ): array {
		return array(
			'subject'  => sprintf( 'Your TA application for %s', $context['term'] ),
			'greeting' => sprintf( 'Hello %s,', $target['student_name'] ),
			'before'   => array(
				sprintf( 'Thank you for applying to be a teaching assistant for %s.', $context['term'] ),
				'All TA positions for this term have now been filled. We appreciate your interest and encourage you to apply again in a future term.',
			),
			'items'    => array(),
			'after'    => array(),
			'link'     => null,
		);
	}

	/**
	 * A link line, or null when the page's URL is unknown.
	 *
	 * @param string $label Text before the URL.
	 * @param string $url   Page URL.
	 * @return array{label: string, url: string}|null
	 */
	private static function link( string $label, string $url ): ?array {
		return '' === $url ? null : array(
			'label' => $label,
			'url'   => $url,
		);
	}

	/**
	 * Hours with the right plural, e.g. 1 hour, 10 hours.
	 *
	 * @param int $hours Hours.
	 * @return string
	 */
	private static function hours( int $hours ): string {
		return 1 === $hours ? '1 hour' : $hours . ' hours';
	}

	/**
	 * The plain-text body.
	 *
	 * @param array  $content   greeting, before[], items[], after[], link (label, url) or null, closing[].
	 * @param string $signature Sign-off name.
	 * @return string
	 */
	private static function text( array $content, string $signature ): string {
		$blocks = array_merge( array( $content['greeting'] ), $content['before'] );

		if ( ! empty( $content['items'] ) ) {
			$blocks[] = implode( "\n", array_map( static fn( string $item ) => '- ' . $item, $content['items'] ) );
		}

		$blocks = array_merge( $blocks, $content['after'] );

		if ( null !== $content['link'] ) {
			$blocks[] = $content['link']['label'] . "\n" . $content['link']['url'];
		}

		$blocks   = array_merge( $blocks, $content['closing'] );
		$blocks[] = "Thank you,\n" . $signature;

		return implode( "\n\n", $blocks ) . "\n";
	}

	/**
	 * The HTML body, with every value escaped.
	 *
	 * @param array  $content   See text().
	 * @param string $signature Sign-off name.
	 * @return string
	 */
	private static function html( array $content, string $signature ): string {
		$paragraph = static fn( string $text ) => '<p>' . esc_html( $text ) . '</p>';

		$parts = array_merge(
			array( $paragraph( $content['greeting'] ) ),
			array_map( $paragraph, $content['before'] )
		);

		if ( ! empty( $content['items'] ) ) {
			$parts[] = '<ul>' . implode( '', array_map( static fn( string $item ) => '<li>' . esc_html( $item ) . '</li>', $content['items'] ) ) . '</ul>';
		}

		$parts = array_merge( $parts, array_map( $paragraph, $content['after'] ) );

		if ( null !== $content['link'] ) {
			$parts[] = '<p>' . esc_html( $content['link']['label'] ) . '<br><a href="' . esc_url( $content['link']['url'] ) . '">' . esc_html( $content['link']['url'] ) . '</a></p>';
		}

		$parts   = array_merge( $parts, array_map( $paragraph, $content['closing'] ) );
		$parts[] = '<p>Thank you,<br>' . esc_html( $signature ) . '</p>';

		return '<!DOCTYPE html><html><body style="font-family: Arial, sans-serif; font-size: 15px; line-height: 1.5; color: #222222;">'
			. implode( "\n", $parts )
			. '</body></html>';
	}
}
