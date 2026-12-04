# Admin Routes

Routes for the admin. All of them work in every stage, and a user without the admin role gets 403. WordPress administrators hold every role, admin included. The base path, sign-in and shared errors are in the [API overview](README.md).

The admin also uses the routes in [common.md](common.md), including `GET /application-cycle` and `GET /courses`.

## Application cycle

### PUT: set application cycle

`PUT /application-cycle`

Starts a new cycle, replacing the current one and all of its dates.

**Request body:**

```json
{
  "term": "Spring",
  "year": 2027,
  "stage_dates": {
    "student_application": {
      "start_at": "2026-10-15T04:00:00Z",
      "end_at": "2026-11-16T04:59:59Z"
    },
    "hr_review": null,
    "professor_ranking": null,
    "admin_matching": null
  }
}
```

`term` and `year` are required. `stage_dates` is optional, and with no dates no stage is active.

**Response:** 200 OK, in the same shape as [GET: current application cycle](common.md#get-current-application-cycle). `stage` reflects the new dates straight away, so a `start_at` that has already come starts that stage immediately.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_invalid_param` | See [Date rules](#date-rules) |

### PATCH: change dates

`PATCH /application-cycle`

**Request body:** `stage_dates`, which is required. To schedule HR review:

```json
{
  "stage_dates": {
    "hr_review": {
      "start_at": "2026-11-16T05:00:00Z",
      "end_at": "2026-11-23T04:59:59Z"
    }
  }
}
```

Only the stages named change, and the others keep their dates.

**Response:** 200 OK, in the same shape as [GET: current application cycle](common.md#get-current-application-cycle).

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_invalid_param` | See [Date rules](#date-rules) |
| 404 | `taas_no_current_cycle` | No cycle has been set |

**How the admin controls stages:**

| To | Send for that stage |
| --- | --- |
| Schedule it | Future `start_at` and `end_at`. It starts and ends by itself |
| Start it now | `start_at` set to the current time |
| End it early or pause it | `end_at` set to the current time |
| Extend or reopen it | A later `end_at` |
| Go back to it | New dates for it; other stages keep their own schedules |
| Stop it from starting | `null`, or a different `start_at` |

`stage` can't be set directly, and is ignored if sent. Ending a stage early replaces its planned `end_at`, so to resume on the original schedule after a pause, send that date again.

Applications close when `student_application` reaches its `end_at`, which the admin can move earlier.

### Date rules

These apply to `stage_dates` on PUT and PATCH:

- A stage's entry has both `start_at` and `end_at`, either of which can be `null`, or is `null` itself to clear its dates.
- Timestamps must be UTC, like `2026-11-16T04:59:59Z`.
- `end_at` can't be before `start_at`.
- Stage windows may overlap, touch, or have gaps. Each stage opens at its own start and closes at its own end (exclusive). A missing end leaves it open; a missing start never opens it.

## Courses

To read courses, use [GET: course listings](common.md#get-course-listings) and [GET: one course](common.md#get-one-course).

### POST: add a course

`POST /courses`

**Request body:**

```json
{
  "course_code": "COP3502C",
  "course_name": "Programming Fundamentals 1",
  "term": "Spring",
  "year": 2027,
  "professor_id": 3,
  "enrollment": 175,
  "max_enrollment": 200,
  "lab_hours": 2,
  "is_online": false,
  "course_description": null
}
```

| Field | Required | Notes |
| --- | --- | --- |
| `course_code` | yes | Up to 20 characters |
| `course_name` | yes | Up to 255 characters |
| `term`, `year` | yes | |
| `professor_id` | yes | Must be an existing professor, from [GET: professors](#get-professors) |
| `enrollment` | no | Whole number, default 0 |
| `max_enrollment` | no | Whole number, default 0 |
| `lab_hours` | no | 0, 1 or 2, default 0 |
| `is_online` | no | Default `false` |
| `course_description` | no | Up to 1000 characters, or `null` |
| `eligible_student_types` | no | Add the flags for eligible students. Undergraduate is 1, master’s is 2, and PhD is 4. Defaults to 7 for all three. |

`weekly_hours` is calculated and `course_notes` is written by the professor, so neither is accepted here.

**Response:** 201 Created with the new course, in the same shape as one item in [GET: course listings](common.md#get-course-listings).

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_invalid_param` | A field is invalid, or `professor_id` isn't an existing professor |
| 409 | `taas_course_exists` | The same term, year, code, name and delivery mode already exist |

### PATCH: edit a course

`PATCH /courses/{course_id}`

**Request body:** any of the fields from POST: add a course. Fields left out keep their values, and `weekly_hours` is recalculated.

**Response:** 200 OK with the updated course, in the same shape as one item in [GET: course listings](common.md#get-course-listings).

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_invalid_param` | A field is invalid, or `professor_id` isn't an existing professor |
| 404 | `taas_not_found` | No such course |
| 409 | `taas_course_exists` | The edit would duplicate another course |
| 409 | `taas_course_has_applications` | `term` or `year` changes on a course that has applications |

### DELETE: delete a course

`DELETE /courses/{course_id}`

**Response:** 204 No Content.

| Status | `code` | When |
| --- | --- | --- |
| 404 | `taas_not_found` | No such course |

### POST: import courses

`POST /courses/import`

Adds or replaces courses from an `.xlsx` or `.csv` file.

**Request body:** `multipart/form-data`, with the file in the `file` field.

**The file:** the first row (of the first sheet, for `.xlsx`) holds the headers, in any order. Headers must match exactly, and any other header is ignored.
A `.csv` must be comma-separated UTF-8, as Excel saves with "CSV UTF-8".

| Header | Required | Saved as |
| --- | --- | --- |
| `Prefix` | yes | `course_code` |
| `Title` | yes | `course_name` |
| `Semester` | yes | `term`: a name, like `Fall`, or its number |
| `Year` | yes | `year` |
| `UFO` | yes | `is_online`: `UFO` or `In-person` |
| `Description` | no | `course_description` |
| `Lab Hour` (or `Lab`, `Lab Hours`) | yes | `lab_hours` |
| `Current Enrollment` | yes | `enrollment` |
| `Maximum Enrollment` | yes | `max_enrollment` |
| `Professor Teaching` | yes | The professor's name, used only when adding them |
| `GLID` | yes | The professor's email |

How each row is handled:

- Each row is imported in its own transaction. A blank cell uses the database default, including `NULL` for a nullable column, and reports the fallback in `messages`. Invalid values and blank cells without a default skip the row.
- A blank description sets it to `NULL`. Omitting the Description column preserves the description of an existing course.
- The professor is found by email, ignoring case, and added without a UFID if new. An existing professor keeps their name. See [GET: professors](#get-professors).
- A row with the same term, year, code, name and delivery mode as an existing course updates it and keeps its `course_id`, so its applications stay linked.
- `weekly_hours` is calculated, as on [POST: add a course](#post-add-a-course). `course_notes` is left alone.

**Response:** 200 OK, including when some rows were skipped.

```json
{
  "courses": 41,
  "replaced": 2,
  "skipped": 1,
  "messages": [
    { "row": 7, "header": "Year", "message": "Invalid value, row skipped" }
  ]
}
```

| Field | Notes |
| --- | --- |
| `courses` | Courses added |
| `replaced` | Courses replaced |
| `skipped` | Rows not saved |
| `messages` | Every problem found. `row` is the spreadsheet row number, counting the header row as 1 |

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_missing_callback_param` | No `file` was sent |
| 400 | `rest_invalid_param` | The upload failed, the file isn't named `.xlsx` or `.csv`, an `.xlsx` can't be read as one, or a required header is missing. `data.params.file` says which |
| 503 | `taas_import_unavailable` | An `.xlsx` was sent and the server doesn't have PhpSpreadsheet. `.csv` doesn't need it |
| 409 | `taas_course_has_applications` | The course has any application, including withdrawn ones |

## Professors

### GET: professors

`GET /professors`

Lists professors, and is used by the course forms to pick one.

**Paginated:** yes, ordered by `professor_id`. With `search`, ordered by name.

**Request params:** `?search=smi` (optional), which matches part of the name or email.

**Response body:**

```json
[
  {
    "professor_id": 3,
    "professor_ufid": "87654321",
    "professor_name": "Dr. Smith",
    "professor_email": "smith@ufl.edu"
  }
]
```

`professor_ufid` is `null` until the professor first signs in. Course import adds professors by email, since the admin does not have their UFIDs.

### GET: one professor

`GET /professors/{professor_id}`

**Response:** one professor, in the same shape as one item in GET: professors, or 404 `taas_not_found`.

## Students

These routes are read-only views of student records.

### GET: students

`GET /students`

**Paginated:** yes, ordered by UFID

**Response body:**

```json
[
  {
    "student_ufid": "20000001",
    "student_name": "Jordan Blake",
    "student_email": "jblake@ufl.edu"
  }
]
```

### GET: one student

`GET /students/{student_ufid}`

**Response:** one student, in the same shape as one item in GET: students, or 404 `taas_not_found`.

### GET: student profiles

`GET /student-profiles`

**Paginated:** yes, ordered by UFID

**Response body:**

```json
[
  {
    "student_ufid": "20000002",
    "phone": "3525550102",
    "admitted_semester": "Spring 2026",
    "available_hours": 10,
    "major": "Computer Science",
    "gpa": 3.85,
    "enrollment_status": "PhD",
    "resume_url": null,
    "english_test_score": "45–54 SPEAK / 23–27 TOEFL iBT",
    "has_ta_experience": false,
    "eap5836_status": "Taken",
    "eap5837_status": "Currently Enrolled",
    "country_code": "IN",
    "additional_info": null
  }
]
```

Every field except `student_ufid` and `has_ta_experience` is *nullable*.

| Field | Notes |
| --- | --- |
| `available_hours` | `null` means the student has not provided it, which is different from 0 |
| `major` | May list several, like `"Computer Science, Business"` |
| `gpa` | 0.00 to 4.00 |
| `enrollment_status` | The student's current program |
| `resume_url` | A link to an external document |
| `has_ta_experience` | Has TA'd any course before |
| `eap5836_status`, `eap5837_status` | EAP course status |
| `country_code` | ISO 3166-1 alpha-2 |
| `additional_info` | The student's notes for anyone reading their profile, up to 1000 characters |

### GET: one student profile

`GET /student-profiles/{student_ufid}`

**Response:** one profile, in the same shape as one item in GET: student profiles, or 404 `taas_not_found`.

### GET: academic backgrounds

`GET /academic-backgrounds`

One row per degree or program a student has completed or is completing, so a student can have several.

**Paginated:** yes, ordered by `background_id`

**Response body:**

```json
[
  {
    "background_id": 1,
    "student_ufid": "20000001",
    "university": "University of Florida",
    "degree_type": "BS",
    "major": "Computer Science",
    "minor": null,
    "grad_date": "2025-05-01",
    "gpa": 3.72,
    "grad_label": "05/2025"
  }
]
```

| Field | Notes |
| --- | --- |
| `major`, `minor`, `gpa` | *Nullable* |
| `grad_date` | `YYYY-MM-DD`, always the 1st of the month |
| `grad_label` | `grad_date` as `MM/YYYY`, for display |

### GET: one academic background

`GET /academic-backgrounds/{background_id}`

**Response:** one row, in the same shape as one item in GET: academic backgrounds, or 404 `taas_not_found`.

## Applications

### GET: applications

`GET /applications`

**Paginated:** yes, ordered by `application_id`

**Response:** a list of applications, each in the same shape as the [PATCH response](#patch-make-change-or-undo-a-match-or-reject-an-applicant). To list one course's applicants, use [GET: a course's applicants](#get-a-courses-applicants).

### GET: one application

`GET /applications/{application_id}`

**Response:** one application, in the same shape as the [PATCH response](#patch-make-change-or-undo-a-match-or-reject-an-applicant), or 404 `taas_not_found`.

### PATCH: make, change or undo a match, or reject an applicant

`PATCH /applications/{application_id}`

**Request body, to make a match or change its hours:**

```json
{
  "match_status": "Matched",
  "assigned_hours": 20
}
```

**Request body, to undo a match:**

```json
{
  "match_status": "Pending"
}
```

**Request body, to reject one applicant:**

```json
{
  "match_status": "Rejected"
}
```

**Response:** 200 OK with the updated application:

```json
{
  "application_id": 1,
  "student_ufid": "12345678",
  "applied_course_id": 101,
  "has_taken_course": true,
  "has_ta_for_course": false,
  "student_statement": null,
  "student_preference_rank": 1,
  "professor_preference_rank": 1,
  "match_status": "Matched",
  "assigned_hours": 20
}
```

**Rules:**

- `match_status` is required, and may be `Matched`, `Pending` or `Rejected`, including on a `Rejected` application, so a rejection can be reversed.
- `assigned_hours` is required, and at least 1, when setting `Matched`.
- Setting `Pending` or `Rejected` resets `assigned_hours` to 0, and any hours sent are ignored.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_missing_callback_param` | `match_status` is missing, or `assigned_hours` is missing when setting `Matched` |
| 400 | `rest_invalid_param` | `match_status` is another value, or `assigned_hours` is under 1 when setting `Matched` |
| 404 | `taas_not_found` | No such application |
| 409 | `taas_application_withdrawn` | The application is withdrawn, so it can't be changed |
| 409 | `taas_matches_released` | Setting `Pending` on an application whose term has been [released](#post-release-matches). `Matched` and `Rejected` are still allowed |

The server does not compare a match to the recommendations, rankings, the course's remaining hours or the student's `available_hours`. This route does not send offers or notifications. A match changed after its emails were sent shows as `changed` in [GET: notifications](#get-notifications), so the admin can resend them.

## Matching

The admin decides every match. A match is not a separate record. It is an application with `match_status` = `Matched` and `assigned_hours` = the TA hours the admin assigned, so only an applicant to a course can be matched to it. A course can have several matches, because `weekly_hours` is the total TA hours for the course.

Professor rankings inform the admin but never block anything. A course with no rankings can still have its applicants matched.

The admin works in four steps:

1. **Review recommendations** from the matching algorithm, after [running it](#post-run-the-matching-algorithm). These are only advice.
2. **Make matches** with [PATCH /applications/{application_id}](#patch-make-change-or-undo-a-match-or-reject-an-applicant), recommended or not.
3. **Finalize**, which rejects every application still `Pending`.
4. **Release** the matches to professors and the results to students, which also emails them. See [POST: release matches](#post-release-matches) and [Notifications](#notifications).

### GET: recommended matches

`GET /matching/recommendations`

Every course in the term, with what the matching algorithm's last run recommended for it. Each run replaces the previous run's recommendations. A course with no recommendations has `recommendations: []` and `unfilled_hours` equal to `weekly_hours`.

**Paginated:** yes

**Request params (all optional):**

| Param | Notes |
| --- | --- |
| `term`, `year` | Defaults to the current application cycle's term |
| `student_ufid` | Returns only the courses recommending this student, with only that student in each `recommendations` list |

**Response body:**

```json
[
  {
    "course_id": 101,
    "course_code": "COP3502C",
    "course_name": "Programming Fundamentals 1",
    "professor_name": "Dr. Smith",
    "top_ranked_student": "Sam Lee",
    "weekly_hours": 70,
    "unfilled_hours": 30,
    "recommendations": [
      {
        "application_id": 1,
        "student_ufid": "12345678",
        "student_name": "Jane Doe",
        "hours": 20,
        "reason": "professor_preference_1",
        "match_status": "Pending"
      }
    ]
  }
]
```

| Field | Notes |
| --- | --- |
| `top_ranked_student` | Name of the course's highest ranked non-withdrawn applicant, or `null` if none is ranked |
| `unfilled_hours` | How many of the course's `weekly_hours` the recommendations leave uncovered. It does not reflect matches the admin has made |
| `recommendations` | In the order the algorithm chose the students |
| `hours` | How many hours the algorithm recommends for that student |
| `match_status` | Current status of the application for this recommendation |
| `reason` | Why the algorithm chose the student |

| `reason` | Meaning |
| --- | --- |
| `professor_preference_N` | Professor ranked them N and they also ranked the course |
| `student_preference_N` | They ranked this course N |
| `ta_for_course` | Previously TA'd this course |
| `taken_course` | Has taken this course |
| `ta_experience` | Has TA'd another course |
| `applied` | Any other applicant |

To accept a recommendation, send its `application_id` and `hours` to [PATCH /applications/{application_id}](#patch-make-change-or-undo-a-match-or-reject-an-applicant).

### GET: recommended matches for one course

`GET /matching/recommendations/{course_id}`

**Response:** one course, in the same shape as one item in GET: recommended matches, or 404 `taas_not_found`. A course with no recommendations returns 200 with `recommendations: []` and `unfilled_hours` equal to `weekly_hours`.

### GET: a course's applicants

`GET /matching/courses/{course_id}/applicants`

The list the admin chooses from when making a match. Returns 404 `taas_not_found` for an unknown course.

**Paginated:** no

**Response body:**

```json
{
  "course_id": 101,
  "course_notes": "Text from the professor, max 1000 characters",
  "applicants": [
    {
      "application_id": 1,
      "student_ufid": "12345678",
      "student_name": "Jane Doe",
      "professor_preference_rank": 1,
      "student_preference_rank": 1,
      "available_hours": 20,
      "has_taken_course": true,
      "has_ta_for_course": false,
      "match_status": "Matched",
      "assigned_hours": 20
    },
    {
      "application_id": 2,
      "student_ufid": "23456789",
      "student_name": "Sam Lee",
      "professor_preference_rank": null,
      "student_preference_rank": 1,
      "available_hours": null,
      "has_taken_course": false,
      "has_ta_for_course": false,
      "match_status": "Pending",
      "assigned_hours": 0
    }
  ]
}
```

This lists every non-withdrawn applicant. Students the professor ranked come first in rank order, followed by unranked students by name, all tied at the bottom. `student_preference_rank` doesn't affect the order. `available_hours: null` means the student has not provided it, which is different from 0.

### GET: current matches by course

`GET /matching/courses`

**Paginated:** yes, ordered by `course_code`, then `course_name`

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Response body:**

```json
[
  {
    "course_id": 101,
    "course_code": "COP3502C",
    "course_name": "Programming Fundamentals 1",
    "professor_name": "Dr. Smith",
    "weekly_hours": 70,
    "assigned_hours": 20,
    "matches": [
      {
        "application_id": 1,
        "student_ufid": "12345678",
        "student_name": "Jane Doe",
        "assigned_hours": 20
      }
    ]
  }
]
```

`matches` lists the course's `Matched` applications, and the course's `assigned_hours` is their total. Courses have no match status, so display follows from `matches`, `assigned_hours` and `weekly_hours`.

### GET: current matches for one course

`GET /matching/courses/{course_id}`

**Response:** one course, in the same shape as one item in GET: current matches by course, or 404 `taas_not_found`.

### GET: current matches by student

`GET /matching/students`

**Paginated:** yes, ordered by `student_name`

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Response body:**

```json
[
  {
    "student_ufid": "12345678",
    "student_name": "Jane Doe",
    "student_email": "jane@ufl.edu",
    "available_hours": 20,
    "assigned_hours": 20,
    "top_ranked_course": "COP3502C",
    "declined_applications": [],
    "matches": [
      {
        "application_id": 1,
        "course_id": 101,
        "course_code": "COP3502C",
        "assigned_hours": 20
      }
    ]
  }
]
```

This lists every student with a non-withdrawn application that term. A student can have several matches, for example 10 hours on each of two courses, and `assigned_hours` is their total. `matches` is `[]` for a student with no matches.

`top_ranked_course` is the code of the student's highest ranked non-withdrawn course, or `null` if none was ranked. `declined_applications` lists rejected course applications in the same shape as `matches`. Both fields come from applications and remain available after another matching run replaces the recommendations.

### GET: current matches for one student

`GET /matching/students/{student_ufid}`

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Response:** one student, in the same shape as one item in GET: current matches by student. Returns 404 `taas_not_found` if the student has no non-withdrawn application that term.

### GET: matching progress

`GET /matching/progress`

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Response body:**

```json
{
  "matches_made": 15,
  "applications_pending": 40,
  "applications_declined": 5,
  "hours_assigned": 300,
  "hours_required": 2400
}
```

| Field | Notes |
| --- | --- |
| `matches_made` | `Matched` applications for the term |
| `applications_pending` | `Pending` applications for the term, which is how many finalizing would reject |
| `applications_declined` | `Rejected` applications for the term |
| `hours_assigned` | Total `assigned_hours` on `Matched` applications |
| `hours_required` | Total of the term's `weekly_hours` |

Review progress counts matched and rejected applications as reviewed, and pending applications as remaining. Withdrawn applications are excluded. For one course's hours, use GET: current matches for one course.

### POST: run the matching algorithm

`POST /matching/run`

Runs the matching algorithm over the term's courses and every `Pending` or `Matched` application in it, using each applicant's current profile. The results replace every saved recommendation, including another term's, and are read with [GET: recommended matches](#get-recommended-matches). No application changes.

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Request body:** none

**Response:** 200 OK:

```json
{
  "term": "Spring",
  "year": 2027,
  "recommendations_made": 25,
  "unfilled_hours": 30,
  "students_with_hours_left": [
    { "student_ufid": "12345678", "hours": 10 }
  ],
  "skipped_courses": [104]
}
```

| Field | Notes |
| --- | --- |
| `recommendations_made` | Recommendations saved, across all courses |
| `unfilled_hours` | Total hours the recommendations leave uncovered, across all courses. Skipped courses are not counted |
| `students_with_hours_left` | PhD applicants with available hours the algorithm did not use, and how many |
| `skipped_courses` | `course_id`s of courses whose TA hours can't be calculated (enrollment under 10, or `lab_hours` not 0, 1 or 2). They get no recommendations, and their applicants stay available to other courses |

| Status | `code` | When |
| --- | --- | --- |
| 404 | `taas_no_current_cycle` | No term was sent, and no cycle has been set |

See [matching.md](../functionality/matching.md) for how the algorithm chooses students.

Running it again is safe, and replaces the previous run's recommendations.

### POST: finalize matches

`POST /matching/finalize`

Sets every `Pending` application in the term to `Rejected`. `Matched`, `Rejected` and `Withdrawn` applications do not change. A matched student's other `Pending` applications become `Rejected`, while their match stays.

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Request body:** none

**Response:** 200 OK:

```json
{
  "term": "Spring",
  "year": 2027,
  "applications_rejected": 40,
  "matches_made": 15
}
```

| Status | `code` | When |
| --- | --- | --- |
| 404 | `taas_no_current_cycle` | No term was sent, and no cycle has been set |
| 409 | `taas_matching_not_open` | The `admin_matching` window is closed, or the term isn't the current cycle's |

`stage` being `null` isn't enough, because it is also `null` between earlier stages, before HR or professors have seen the applications. To finalize after `admin_matching` has ended, first move its `end_at` later.

Only this route rejects applications in bulk. `admin_matching` ending leaves applications as they are, so a date passing never rejects students without the admin deciding to.

Running it again is safe, and rejects only what has become `Pending` since. A rejected application can still be changed with PATCH. This route does not send notifications.

### Releasing matches

Until the admin releases the current cycle's term, professors cannot read their matches ([GET: matched students](professor.md#get-matched-students) returns 403) and students see every application in the term as `Pending` ([student.md](student.md#get-one-application)). A release is never undone.

The **release mode** decides how the admin releases:

| `mode` | Releases |
| --- | --- |
| `together` (default) | Professors and students in one action, with `audience` `all` |
| `professors_first` | Professors first (`audience` `professors`), then students in a second action (`audience` `students`). `all` still releases everyone not yet released |

### GET: release state

`GET /matching/release`

**Response body:**

```json
{
  "term": "Spring",
  "year": 2027,
  "mode": "together",
  "professor_release_at": null,
  "student_release_at": null,
  "applications_pending": 0,
  "next_audience": "all"
}
```

| Field | Notes |
| --- | --- |
| `professor_release_at`, `student_release_at` | When each group was released, or `null` |
| `applications_pending` | `Pending` applications in the term. Releasing needs 0 |
| `next_audience` | What a release with no `audience` would release, or `null` once everyone is released |

Returns 404 `taas_no_current_cycle` if no cycle has been set.

### PATCH: change the release mode

`PATCH /matching/release`

**Request body:**

```json
{ "mode": "professors_first" }
```

**Response:** 200 OK with the release state, as GET: release state. Returns 400 `rest_invalid_param` for any other mode. The mode can change at any time. It only changes which audiences POST accepts.

### POST: release matches

`POST /matching/release`

Releases the current cycle's term and, unless `notify` is `false`, queues the emails for everyone released, as [POST: send emails](#post-send-emails) would with no ids.

**Request body (all optional):**

```json
{
  "audience": "all",
  "notify": true
}
```

| Field | Notes |
| --- | --- |
| `audience` | `all`, `professors` or `students`. Defaults to `next_audience` |
| `notify` | Default `true`. Ignored while email is off, so the release still happens |

**Response:** 200 OK with the release state, plus:

```json
{
  "mail_mode": "live",
  "notifications": {
    "queued": 42,
    "unchanged": 0,
    "in_progress": 0,
    "not_found": { "course_ids": [], "student_ufids": [] }
  }
}
```

`notifications` is `null` when nothing was queued because `notify` was `false` or email is off.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_invalid_param` | `audience` is another value |
| 404 | `taas_no_current_cycle` | No cycle has been set |
| 409 | `taas_matching_not_open` | `admin_matching` hasn't started. Unlike finalize, release still works after it ends |
| 409 | `taas_matches_not_final` | Applications in the term are still `Pending`. Finalize first |
| 409 | `taas_release_mode` | `professors` or `students` while the mode is `together` |
| 409 | `taas_professors_not_released` | `students` before professors were released |

Releasing a group again changes nothing and keeps its first date. Once released, an application can't be set back to `Pending`. Setting the cycle to a different term with PUT /application-cycle starts that term unreleased.

## Notifications

Emails tell professors and students about a released term's results:

| Email | Recipient | Sent when |
| --- | --- | --- |
| `professor_course` | A course's professor, one per course | Every course in the term. It lists every TA, their email and hours, or says no TA was assigned |
| `student_matched` | The student | They have at least one `Matched` application. It lists every course, its hours and instructor |
| `student_not_selected` | The student | All their applications were `Rejected`. The wording is generic and kind, with no reasons |

Students who withdrew every application get nothing. If a course with no TA gets one later, its email shows as `changed`. Emails are built from the current matches when they are sent, and go to the current `students` and `professors` email addresses.

Sending is queued and rate-limited, and runs in the background. Nothing is sent while any of these hold, and `GET /notifications` lists them in `blockers`:

| Blocker | Meaning |
| --- | --- |
| `mail_off` | Email is turned off on the server (`TAAS_MAIL_MODE`, see [notifications.md](../functionality/notifications.md#configuration)) |
| `not_current_term` | The term asked about isn't the current cycle's |
| `applications_pending` | Applications in the term are still `Pending` |
| `professors_not_released`, `students_not_released` | That group's emails wait for its release |

Each course and student has a **status**, from their latest email:

| Status | Meaning |
| --- | --- |
| `not_sent` | No email yet, or only a test send to the redirect address |
| `queued`, `sending` | On its way |
| `sent` | The mail server accepted it, and the matches haven't changed since. Not proof it reached the inbox |
| `changed` | Sent, but the matches changed afterwards, so it's out of date. Send again to fix |
| `failed` | Not sent. `last.last_error` says why |

### GET: notifications

`GET /notifications`

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Response body:**

```json
{
  "term": "Spring",
  "year": 2027,
  "mail_mode": "live",
  "rate_per_minute": 30,
  "release_mode": "together",
  "professor_release_at": "2026-12-10T15:00:00Z",
  "student_release_at": "2026-12-10T15:00:00Z",
  "applications_pending": 0,
  "blockers": [],
  "professors": { "total": 40, "not_sent": 0, "queued": 12, "sending": 0, "sent": 27, "changed": 1, "failed": 0 },
  "students": { "total": 150, "not_sent": 0, "queued": 90, "sending": 0, "sent": 60, "changed": 0, "failed": 0 }
}
```

`mail_mode` is `off`, `redirect` (every email goes to a test address) or `live`. The release dates are `null` for a term other than the current cycle's.

### GET: professor emails by course

`GET /notifications/courses`

Every course in the term, including those with no TA (`tas` is 0).

**Paginated:** yes, by `course_code`. **Request params:** `term` and `year` (optional)

**Response body:**

```json
[
  {
    "course_id": 101,
    "course_code": "COP3502C",
    "course_name": "Programming Fundamentals 1",
    "professor_name": "Dr. Smith",
    "professor_email": "smith@ufl.edu",
    "tas": 3,
    "status": "sent",
    "last": {
      "notification_id": 17,
      "kind": "professor_course",
      "status": "sent",
      "recipient_email": "smith@ufl.edu",
      "attempts": 1,
      "last_error": null,
      "queued_at": "2026-12-10T15:00:00Z",
      "sent_at": "2026-12-10T15:00:04Z"
    }
  }
]
```

`last` is the course's latest email, or `null`.

### GET: student emails

`GET /notifications/students`

**Paginated:** yes, by `student_name`. **Request params:** `term` and `year` (optional)

**Response body:**

```json
[
  {
    "student_ufid": "12345678",
    "student_name": "Jane Doe",
    "student_email": "jane@ufl.edu",
    "kind": "student_matched",
    "courses": 2,
    "status": "queued",
    "last": null
  }
]
```

`kind` is the email the student would get now, and `courses` how many matches it lists. A student with a `Pending` application and no match isn't listed until it's decided.

### POST: send emails

`POST /notifications/send`

Queues emails for the current cycle's term, then sends a first batch before responding. With no body, it queues every email not yet sent, or changed since, for every released group. This is the bulk "send all".

**Request body (all optional):**

```json
{
  "course_ids": [101],
  "student_ufids": ["12345678"],
  "resend": false
}
```

| Field | Notes |
| --- | --- |
| `course_ids` | Only these courses' professor emails |
| `student_ufids` | Only these students' emails |
| `resend` | Send even when the last email sent says the same. Default `false`, which skips those |

Sending one at a time is `course_ids` or `student_ufids` with one id. An email already queued or sending is never queued twice.

**Response:** 200 OK:

```json
{
  "term": "Spring",
  "year": 2027,
  "queued": 1,
  "unchanged": 0,
  "in_progress": 0,
  "not_found": { "course_ids": [], "student_ufids": [] },
  "progress": { "state": "sent", "sent": 1, "failed": 0, "retrying": 0, "cancelled": 0, "remaining": 0 }
}
```

| Field | Notes |
| --- | --- |
| `unchanged` | Skipped: already sent and unchanged |
| `in_progress` | Skipped: already queued or sending |
| `not_found` | Ids with no email: a course not in the term, or a student with no decided application in it |
| `progress` | The first batch, as POST: send the next batch returns |

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_invalid_param` | `course_ids` or `student_ufids` isn't a list of valid ids |
| 404 | `taas_no_current_cycle` | No cycle has been set |
| 409 | `taas_mail_off` | Email is turned off on the server |
| 409 | `taas_matches_not_final` | Applications in the term are still `Pending` |
| 409 | `taas_not_released` | Nothing is released, or ids were sent for a group that isn't |

### POST: send the next batch

`POST /notifications/process`

Sends the next batch of queued emails. The queue also runs in the background through WP-Cron, so this is for the admin page to call every few seconds while it shows progress. Calling it from several places at once is safe.

**Response:** 200 OK:

```json
{ "state": "sent", "sent": 30, "failed": 0, "retrying": 0, "cancelled": 0, "remaining": 120 }
```

| `state` | Meaning |
| --- | --- |
| `sent` | A batch was attempted. See the counts |
| `idle` | Nothing is queued |
| `throttled` | This minute's sending limit is used up. Try again shortly |
| `waiting` | Emails are queued but waiting to retry after a mail server error |
| `busy` | Another request is sending right now |
| `blocked` | Applications in the term are still `Pending` |
| `off` | Email is turned off on the server |
| `no_cycle` | No cycle is set, so anything queued was cancelled |

`retrying` counts emails the mail server failed to take, which are retried later with growing delays (1, 5, 15, then 60 minutes, five attempts in all). A batch stops at the first such failure. `failed` counts emails that won't be retried: a bad or rejected address, or five failed attempts.

## Exports

### GET: export a CSV

`GET /exports/{type}`

Downloads one term's data as a CSV file. `type` is one of the exports below.

**Request params:** `term` and `year` (optional), defaulting to the current application cycle's term

**Response:** 200 OK with `Content-Type: text/csv; charset=utf-8`, the body being the file itself, not JSON. `Content-Disposition` names it `taas-{type}-{term}-{year}.csv`, e.g. `taas-course-staffing-spring-2027.csv`.

**The file:**

- UTF-8 with a byte order mark, so Excel opens it as UTF-8. CRLF line endings and RFC 4180 quoting
- One header row, then the data rows
- Repeated groups (`TA 1 …`, `Pref 1 …`) take as many columns as the longest row needs, but never fewer than the export's minimum below. Unused cells are blank
- Blank cells mean the value hasn't been given, e.g. a course whose TA hours can't be calculated
- Withdrawn applications are left out of every export
- A cell that would run as a spreadsheet formula, one starting with `=`, `+`, `-`, `@`, a tab or a carriage return, gets a leading `'` so it shows as text. Numbers such as `-5` are left as they are
- A course in one cell reads `CEN3031 - Intro to Software Engineering - Rani, Neha`, with ` (UFO)` after the title for an online offering

**Course columns**, shared by the course exports. They're the [import](#post-import-courses) headers, so a course export can be imported again:

| Header | Value |
| --- | --- |
| `Prefix` | `course_code` |
| `Title` | `course_name` |
| `Semester` | `Fall`, `Spring`, `Summer A`, `Summer B` or `Summer C` |
| `Year` | `course_year` |
| `UFO` | `UFO` or `In-person` |
| `Lab Hour` | `lab_hours` |
| `Current Enrollment` | `enrollment` |
| `Maximum Enrollment` | `max_enrollment` |
| `Professor Teaching` | The professor's name |
| `GLID` | The professor's email |

**Applicant columns**, shared by the applicant exports. An applicant is a student with any application in the term that isn't withdrawn. Applicants are sorted by UFID:

| Header | Value |
| --- | --- |
| `UFID` | `student_ufid` |
| `UF Email` | `student_email` |
| `Student Name` | `student_name` |
| `Program` | `PhD`, `Masters`, `Undergraduate` or `Not enrolled` |
| `Semester Admitted` | `admitted_semester`, as the student typed it |
| `GPA` | Two decimals, e.g. `3.69` |
| `English Test Score` | The score range, e.g. `55–60 SPEAK / 28–30 TOEFL iBT` |
| `Country` | `country_code`, e.g. `US` |
| `HR Decision` | `Approved`, `Rejected` or `Unreviewed` |
| `TA Hours` | `available_hours` |

**The exports:**

| `type` | One row per | Columns after the shared ones | Fewest groups |
| --- | --- | --- | --- |
| `course-staffing` | Course | `Course TA Hours`, `TA Hours Assigned`, `TA Hours Left`, then `TA n UFID`, `TA n Email`, `TA n Name`, `TA n Hours` for each `Matched` application, most hours first | 5 |
| `match-recommendations` | Course | `Course TA Hours`, `TA Hours Recommended`, `TA Hours Left`, then `TA n UFID`, `TA n Email`, `TA n Name`, `TA n Hours`, `TA n Reason` for each of the last [run's](#post-run-the-matching-algorithm) recommendations, in the order it made them | 5 |
| `ta-assignments` | Applicant | `Hours Assigned`, `Assignment Status` (`Assigned`, `Partially Assigned` or `Unassigned`), then `Course n`, `Course n Hours` for each `Matched` application | 2 |
| `student-preferences` | Applicant | `Preference n` for each course the student ranked, in rank order | 5 |
| `instructor-rankings` | Course | `Pref n UFID`, `Pref n Email`, `Pref n Name` for each applicant the professor ranked, in rank order. The course columns leave out `Maximum Enrollment` | 9 |
| `students` | Applicant | The profile columns below, then `Degree n University`, `Degree n Type`, `Degree n Major`, `Degree n Minor`, `Degree n Graduation`, `Degree n GPA` for each degree, oldest first | 2 |
| `ta-applications` | Applicant | The profile columns below, `HR Reviewed By`, `HR Reviewed At`, `HR Comment`, `Applications`, `Hours Assigned`, then `Course n`, `Course n Student Rank`, `Course n Instructor Rank`, `Course n Taken`, `Course n Previously TA'd`, `Course n Statement`, `Course n Status`, `Course n Hours` for each application, in the student's rank order with unranked ones last | 5 |

**Profile columns**, in `students` and `ta-applications` after the applicant columns. They read the student's current profile, not what they submitted for the term. A student with no profile has them blank:

| Header | Value |
| --- | --- |
| `Phone` | `phone` |
| `Major` | `major` |
| `TA Experience` | `Yes` or `No` |
| `EAP 5836`, `EAP 5837` | `Taken`, `Currently Enrolled`, `Not Yet Taken` or `N/A` |
| `FWS Eligibility` | `Yes`, `No` or `Not Applicable` |
| `FWS Award Letter` | `fws_award_letter_url` |
| `Resume` | `resume_url` |
| `Advisor Name` | `advisor_name` |
| `Advisor Email` | `advisor_email` |
| `Additional Info` | `additional_info` |

In `students`, `Degree n Type` is `AA`, `BS`, `MS` or `PhD` and `Degree n Graduation` is `MM/YYYY`.

In `ta-applications`, `HR Reviewed At` is UTC, e.g. `2026-11-20 14:30:00`. `Applications` counts the applications that aren't withdrawn, and `Hours Assigned` adds up the `Matched` ones' hours. `Course n Taken` and `Course n Previously TA'd` are `Yes` or `No`, and `Course n Status` is `Pending`, `Matched` or `Rejected`.

Course rows are sorted by `Prefix`, then `Title`, and every course in the term has a row. `TA Hours Left` is `Course TA Hours` minus the hours given, and is negative when a course has more than it needs.

`TA n Reason` says which step of the algorithm picked the student: `Professor preference n`, `Student preference n`, `Has TA'd this course`, `Has taken this course`, `Has TA experience` or `Applied`.

`Assignment Status` is `Partially Assigned` when the hours assigned are fewer than `TA Hours`.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `rest_missing_callback_param` | Only one of `term` and `year` was sent |
| 404 | `rest_no_route` | `type` isn't one of the exports |
| 404 | `taas_no_current_cycle` | No term was sent, and no cycle has been set |

## Changelog

Changes to these routes, newest first.

| Date | Route | Change |
| --- | --- | --- |
| 2026-12-02 | `GET`, `PATCH`, `POST /matching/release` | Added |
| 2026-12-02 | `GET /notifications`, `GET /notifications/courses`, `GET /notifications/students`, `POST /notifications/send`, `POST /notifications/process` | Added |
| 2026-12-02 | `PATCH /applications/{application_id}` | Returns 409 `taas_matches_released` for `Pending` once the term is released |
| 2026-11-30 | `GET /exports/{type}` | Added the `students` and `ta-applications` exports |
| 2026-11-15 | `GET /exports/{type}` | Added |
| 2026-11-12 | `POST /matching/run` | Added |
| 2026-11-12 | `GET /matching/recommendations`, `GET /matching/recommendations/{course_id}` | Return the last `POST /matching/run`'s recommendations instead of `[]` |
