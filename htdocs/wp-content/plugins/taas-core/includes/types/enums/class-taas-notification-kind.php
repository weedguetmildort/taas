<?php
/**
 * Enum for notifications.kind.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * The emails sent about a term's results. Stored as these strings.
 */
enum TAAS_Notification_Kind: string {

	/** To a course's professor, for every course in the term: every TA matched to it, or that none was. */
	case Professor_Course = 'professor_course';

	/** To a student with at least one match: every course they were matched to. */
	case Student_Matched = 'student_matched';

	/** To a student with applications in the term but no match. */
	case Student_Not_Selected = 'student_not_selected';

	/**
	 * Whether this email goes to a student, so it waits for the release to students.
	 */
	public function is_for_students(): bool {
		return self::Professor_Course !== $this;
	}
}
