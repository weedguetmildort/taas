# Backlog

Known work that isn't done yet, and decisions that are still open.

This is a good place to note any half-finished TODOs during implementation: if something has to be left incomplete, add it here so it isn't lost in a code comment or a commit message. Remove an item once it's done or no longer needed.

This is not intended to replace project management and tickets, but rather to note unfinished wiring during simultaneous development, items waiting on open questions, or other similar notes that shouldn't get lost but are too small or temporary for dedicated tickets.

[`documentation/api/`](api/README.md) only describes the API as it works today, so anything planned belongs here until it exists.

## API routes

- **Exports:** add four routes, each returning an `.xlsx` file in the course import format. Their rows and columns are undecided.
  - `GET /exports/student-preferences`, filterable by `?student_ufid=`
  - `GET /exports/instructor-preferences`, filterable by `?course_id=`
  - `GET /exports/assignments-by-course`, filterable by `?course_id=`
  - `GET /exports/assignments-by-student`, filterable by `?student_ufid=`
- **Student route conventions:** decide whether to align [the student routes](api/student.md#how-these-routes-differ-from-the-conventions) with the rest of the API. They send stored values and terms as integers and `course_id` as a string, and most validation errors have no `data.params`.

## Matching

- **Weekly hours formula:** make it customizable by the admin. It stays in `taas_calc_weekly_hours()` in `func-matching.php` until then. Its location and how to edit it are documented in [matching.md](functionality/matching.md) (section 1 of "How it works").

## Notifications

How release and the emails work is in [notifications.md](functionality/notifications.md).

- **Sender address:** waiting on UF/CISE IT for a `ufl.edu` sender (such as `taas-noreply@cise.ufl.edu`), authorized for this server so it passes SPF and DKIM, plus its rate limit. Then set `TAAS_MAIL_FROM`, `TAAS_MAIL_REPLY_TO`, `TAAS_MAIL_RATE_PER_MINUTE` and, if IT gives an SMTP relay, `TAAS_SMTP_*` in the server's `wp-config.php`. Test with `TAAS_MAIL_MODE` `redirect` first, then `live`. Production stays `off` until then.
- **Admin UI:** a panel for the progress, Finalize, Release & notify (labelled by release mode), the release mode setting, and per-course and per-student Send/Resend with statuses. The routes all exist. Coordinate where it goes with `feat/hooking-up-the-matching-algorithm`, which builds the matching page.
- **Undeliverable addresses:** when an email fails because of its address, pause that person's emails and ask them to update their address on their dashboard the next time they sign in, then resend once the email verification at sign-in (being built separately) confirms a new one. Agree on the hook that verification fires.
- **Bounces:** `sent` only means the mail server took the email. A bounce that comes back later isn't read. Reading the sender mailbox (IMAP or Microsoft Graph, if IT allows) and matching `X-TAAS-Notification-Id` would mark those failed.
- **Courses with no match:** they get no email. Decide whether their professor should get a "no TAs this term" email.
- **Professor link:** professor emails link to the professor home page, since no page shows a professor's matches yet. Point them at that page once it exists.

## Students and HR

- **PhD applications:** create all of a PhD student's applications on their behalf, as part of the student layer.
- **Re-adding a ranked course:** decide whether a professor's rank is cleared or kept when a student re-adds a course they withdrew from. Until then the edit returns 409 and says the admin must review it, but no admin route can do that, since `PATCH /applications/{application_id}` rejects withdrawn applications.
- **Already applied:** decide what a second submission for the same term should do. It currently returns 409, and students edit through their status page instead, which only works during `student_application`.
- **Use HR decisions in matching:** the HR page saves decisions per term submission. Apply those decisions when selecting matching inputs.

## Auth

- **Nonce:** confirm that requests need an `X-WP-Nonce` header in production, and how pages obtain it.
- **Student affiliation values:** `taas_student` is synced from `eduperson_affiliations`, matching `student` (UF sends `STUDENT$`). Only one student account has been checked. If other students, such as graduate students, arrive with a different value, add it to `TAAS_Shibboleth::STUDENT_AFFILIATIONS`. HR and admin stay assigned in wp-admin.

## Course ingestion

- **Professor name format:** decide whether to change how `professor_name` is loaded. The course export gives names as `Lastname, First`, and the import stores them as given (only collapsing whitespace), so imported professors are named differently from the seed data (`Dr. Alice Nguyen`). This affects how names are displayed, sorted and searched. Note that an existing professor's name is never updated by the import, so changing the format later won't fix rows already stored.

## Frontend

- **Closed state:** HR and professor pages need one, driven by `GET /application-cycle` and 403 `taas_stage_closed`.
- **Course pages:** drop the Course Type filter and the Number of Sections and Course Level columns, since that data isn't in the course import.
- **Matching page:** replace the Approve Match buttons, the Awaiting Ranking status, and the Top Ranked Student and Top Ranked Course columns.
- **Stop Accepting Applications button:** replace it with a change to `student_application`'s `end_at`.
- **Download Student Data button:** replace it once the exports exist.
