# Matching

Source: [`func-matching.php`](../../htdocs/wp-content/plugins/taas-core/includes/func-matching.php)

## Summary

The matching algorithm proposes which students should TA which courses in a term, and for how many hours a week. It goes through the courses one at a time. For each course, it picks applicants in priority order (professor's picks first, then student preferences, etc.) until the course's TA hours are filled or it runs out of applicants.

The results are **recommendations only**. Each run replaces everything in the `match_recommendations` table with its own picks and writes nothing else. No application's `match_status` or `assigned_hours` changes, and no offers go out. The admin reviews the recommendations and makes the real matches with `PATCH /applications/{application_id}` (see [admin.md](../api/admin.md#matching)).

**Which students are matched depends on `$phd_only`** (defaults to `true`):

- `true`: only PhD students are matched. Applications from Masters and undergraduate students are ignored.
- `false`: matching runs in two rounds. Round 1 matches PhD students to every course, exactly as with `true`. Round 2 then goes through the courses again and matches undergraduate and Masters students to the hours round 1 left unfilled. Every PhD student is placed before any undergraduate or Masters student is considered.

The entry point is `taas_run_matching( $courses, $apps, $profiles, $phd_only = true )`. It is called from:

| Caller | Where |
| --- | --- |
| `POST /wp-json/taas/v1/matching/run` (admin only) | [`class-taas-rest-matching-controller.php`](../../htdocs/wp-content/plugins/taas-core/includes/rest/class-taas-rest-matching-controller.php) `run()`. See [admin.md](../api/admin.md#post-run-the-matching-algorithm).

The same file also holds `taas_calc_weekly_hours()`, the formula for a course's total TA hours. Course ingest and the course REST controller use it to fill in `courses.weekly_hours`.

**The taas-core plugin must be active** for the REST route to work. These functions only exist after the plugin's main file, `taas-core.php`, loads this file. The unit tests are the exception: they load the file themselves and don't need WordPress (see [How to test](#how-to-test)).

## Assumptions

If any of these stops being true, the algorithm needs to change.

- Every application passed in has already been approved by HR.
- Every PhD student applies to every course. Tier 6 (`applied`) is therefore the catch-all for unplaced PhD students, and there is no separate pass over PhD students who didn't apply.
- Undergraduate and Masters students only apply to the courses they choose. In round 2, tier 6 only reaches the students who applied to that course.
- Courses are processed in the order given, so earlier courses get first pick of the students in each round.
- Matches can be partial. A student's hours can be split across several courses, and a course can be filled by several students.
- The admin has the final say and can change anything the algorithm proposes.

## How it works

The file has four functions. Each one calls the next.

```
taas_run_matching()          every course in the term, one or two rounds, saves the results
 └─ taas_match_course()      one course, tiers 1–6
     └─ taas_match_candidate()   one student for one course
taas_calc_weekly_hours()     TA hours a course needs
```

### 1. TA hours per course: `taas_calc_weekly_hours( $enrollment, $lab_hours )`

A course gets 10 TA hours a week for every:

| `lab_hours` | Students per 10 TA hours |
| --- | --- |
| 0 | 35 |
| 1 | 30 |
| 2 | 25 |

The result is rounded to the nearest multiple of 5. For example, 100 students with no lab is 28.57 hours, which rounds to 30.

It returns `null` if enrollment is under 10, or if `lab_hours` isn't 0, 1 or 2. To change the formula, edit the `match` and the rounding in this function.

### 2. Set up: `taas_run_matching( $courses, $apps, $profiles, $phd_only = true )`

1. Keys the profiles by `student_ufid`.
2. Groups the applications by `applied_course_id`, in two sets: PhD applicants, and undergraduate and Masters applicants. The second set is only used when `$phd_only` is `false`.
3. Calculates each course's hours with `taas_calc_weekly_hours()`. A course that returns `null` is **skipped**: it gets no matches, is left out of `matches` and `unfilled_hours`, and is listed in `skipped_courses`. Its applicants stay free for the other courses.
4. Starts an empty `$hours_left` map (student UFID → hours not yet given out). It is shared across every course and both rounds, so hours a student gives to one course can't be given to another. A student missing from the map still has their full `available_hours`.

### 3. Each round

Round 1 goes through every course in order with the PhD applications. If `$phd_only` is `false`, round 2 then goes through every course in the same order with the undergraduate and Masters applications, starting from each course's hours left after round 1. A course round 1 filled gets nothing in round 2.

Round 2's matches are added after round 1's, so each course's matches list its PhD students first.

### 4. Each course: `taas_match_course()`

For each course in order, the course's applications for the current round are run through six tiers. Each tier is a filtered (and for tiers 1–2, sorted) list of the course's applicants, and each applicant in it is offered to `taas_match_candidate()`. A tier stops as soon as the course is full.

| Tier | Who | Order within the tier | `reason` saved |
| --- | --- | --- | --- |
| 1 | The professor ranked the student **and** the student ranked the course (`professor_preference_rank` and `student_preference_rank` both set) | Professor's rank, then UFID | `professor_preference_N` (N = professor's rank) |
| 2 | The student ranked the course (`student_preference_rank` set) | Student's rank, then UFID | `student_preference_N` (N = student's rank) |
| 3 | Has TA'd this course before (`has_ta_for_course`) | Application order | `ta_for_course` |
| 4 | Has taken this course (`has_taken_course`) | Application order | `taken_course` |
| 5 | Has TA'd any course (profile's `has_ta_experience`) | Application order | `ta_experience` |
| 6 | Anyone else who applied | Application order | `applied` |

A professor's pick that the student didn't rank isn't in tier 1. It is only reached in a later tier, if at all.

A student is matched to a course **at most once**, under the first tier that reaches them while they still have hours. If they come up again in a later tier for the same course, they are skipped.

"Application order" is the order of `$apps`.

### 5. Each student: `taas_match_candidate()`

1. If the course has no hours left, returns `null`.
2. Looks up the student's hours left: from `$hours_left` if they've been matched already, otherwise their profile's `available_hours`. If that is `null` or 0, returns `null`.
3. Gives the course `min( student's hours left, course's hours left )`, subtracts that from both, and returns `{ student_ufid, hours, reason }`.

So a student with 20 hours and a course needing 10 gives 10 and keeps 10 for a later course. A course needing 20 and a student with 10 takes all 10 and keeps looking.

### 6. Save and return

All matches are turned into `TAAS_Match_Recommendation` objects and saved with `TAAS_Match_Recommendation_Repository::replace_all()`. In one transaction, it deletes **every** row in `match_recommendations` (including other terms') and inserts the new ones, in the order they were made. If saving fails, the transaction rolls back, the previous recommendations stay, and `RuntimeException` is thrown.

The function then returns:

```php
array(
	'matches'                  => array(               // course_id => matches, in the order made
		12 => array(
			'12345678' => array( 'student_ufid' => '12345678', 'hours' => 10, 'reason' => 'student_preference_1' ),
		),
	),
	'unfilled_hours'           => array( 12 => 0 ),     // course_id => hours still needed
	'students_with_hours_left' => array( '87654321' => 15 ), // matchable students with unused hours, in profile order
	'skipped_courses'          => array( 14 ),          // course_ids whose hours couldn't be calculated
)
```

`students_with_hours_left` lists every student who could have been matched and still has hours, including students who were never matched at all. With `$phd_only` = `true` that is PhD students only; with `false` it also includes undergraduate and Masters students. 

**UFID keys:** `matches` and `students_with_hours_left` are keyed by UFID, but PHP turns an all-digit key like `'12345678'` into an int. When you need the UFID as a string, read `student_ufid` from the value.

## Where the inputs come from

`taas_run_matching()` doesn't query the database for its inputs. The REST route passes:

| Argument | Source |
| --- | --- |
| `$courses` | `TAAS_Course_Repository::find_by_term()`: every course in the term, in `course_id` order |
| `$apps` | `TAAS_Application_Repository::find_for_matching()`: every `Pending` or `Matched` application in the term, in `application_id` order |
| `$profiles` | `TAAS_Student_Profile_Repository::find_for_matching()`: the profiles of those applicants, in UFID order |

Because course order decides who gets first pick, courses with lower `course_id`s get first pick today.

## How to test

### Unit tests

The tests are in [`tests/taas-backend-test/MatchingTest.php`](../../tests/taas-backend-test/MatchingTest.php). They run without WordPress or a database, using a fake `$wpdb` ([`tests/support/class-taas-fake-wpdb.php`](../../tests/support/class-taas-fake-wpdb.php)) that records the queries and inserts `replace_all()` makes. Helpers at the top of the class (`course()`, `course_with()`, `profile()`, `app()`) build the inputs, so a new case only takes a few lines.

```sh
composer install
vendor/bin/phpunit --filter MatchingTest   # just the matching tests
composer test                               # the whole suite, as CI runs it
composer lint                               # PHPCS, also run in CI
```

If you change the tiers, the rounds, the hours formula or the result shape, add or update a test here.

### Manual test through the REST API

Start the Docker environment (see the [repo README](../../README.md#local-setup)), make sure the taas-core plugin is active in wp-admin, and load demo data if the term has no applications.

Then, signed in as an admin on the local site (with `TAAS_LOCAL_DEV`, set the role in `.env` or with `?taas_role=`):

1. Run the algorithm: `POST http://localhost:8080/wp-json/taas/v1/matching/run?term=<term>&year=<year>` (leave out `term` and `year` to use the current cycle's term). Check `recommendations_made`, `unfilled_hours`, `students_with_hours_left` and `skipped_courses`.
2. Read what it saved: `GET http://localhost:8080/wp-json/taas/v1/matching/recommendations` (or `/matching/recommendations/{course_id}` for one course). Check each course's `reason` values follow the tier order.
3. Check nothing else changed: the applications' `match_status` and `assigned_hours` should be the same as before the run.

Running it again is safe, and replaces the previous recommendations.
