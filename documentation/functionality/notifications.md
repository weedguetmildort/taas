# Releasing matches and emailing results

Sources: [`class-taas-match-release.php`](../../htdocs/wp-content/plugins/taas-core/includes/class-taas-match-release.php), [`class-taas-notification-messages.php`](../../htdocs/wp-content/plugins/taas-core/includes/class-taas-notification-messages.php), [`class-taas-notification-queue.php`](../../htdocs/wp-content/plugins/taas-core/includes/class-taas-notification-queue.php), [`class-taas-notification-sender.php`](../../htdocs/wp-content/plugins/taas-core/includes/class-taas-notification-sender.php), [`class-taas-mail-config.php`](../../htdocs/wp-content/plugins/taas-core/includes/class-taas-mail-config.php)

## Summary

Once the admin has made and finalized the matches, they **release** them. Releasing is what lets professors and students see the results, and it queues an email to each of them. The routes are in [admin.md](../api/admin.md#releasing-matches).

- **Nobody sees results early.** Until release, professors can't read their matches and students see every application in the current term as `Pending`.
- **Release needs a final term.** `admin_matching` has started and no application is `Pending`, which `POST /matching/finalize` ensures. A released application can't go back to `Pending`.
- **Together, or professors first.** The release mode is `together` by default. `professors_first` splits it into two actions, and student emails wait for the second.
- **Emails are queued, not sent on the spot.** They go out in rate-limited batches in the background, so the number of applicants doesn't matter.
- **Nothing is sent twice by accident.** An email already sent is skipped unless what it would say has changed, or the admin asks to resend.
- **Email is off until the server turns it on**, with `TAAS_MAIL_MODE` in `wp-config.php`. Releasing still works while it is off.

## Who gets what

`TAAS_Notification_Messages::targets()` turns the term's courses and non-withdrawn applications into one target per email:

| Email (`kind`) | One per | When | Says |
| --- | --- | --- | --- |
| `professor_course` | Course | Every course in the term | Each TA's name, email and weekly hours, and the course's total. A course with no TA gets "No teaching assistants have been assigned to …" instead |
| `student_matched` | Student | They have at least one `Matched` application | Each course, its hours, and its instructor's name and email |
| `student_not_selected` | Student | Every application they have is `Rejected` | A generic thank-you. No reasons, no courses, no negative wording |

No email goes to a student who withdrew every application, or to a student whose only open application is still `Pending`. A course that gets its first TA after its "no TAs" email went out shows as `changed`, so its professor can be sent the update.

Each email has an HTML and a plain-text version, is signed with `TAAS_MAIL_FROM_NAME`, and invites replies only when `TAAS_MAIL_REPLY_TO` is set. It links to the professor home page or the student's status page. Students are never copied on each other's emails.

To change the wording, edit `professor_course()`, `student_matched()` or `student_not_selected()` in `class-taas-notification-messages.php`, then update `NotificationTest`.

## How it works

```
POST /matching/release            sets the release dates on the cycle, then queues the emails
POST /notifications/send          queues emails: all by default, or chosen courses and students
  └─ TAAS_Notification_Queue      one notifications row per email to send
TAAS_Notification_Sender          sends what is queued, in batches
  ├─ WP-Cron (taas_send_notifications), every minute while emails are waiting
  └─ POST /notifications/process, called by the admin page while it is open
```

### The queue

The `notifications` table keeps every email ever queued. A course's or student's **latest** row is its current state, and older rows are its history.

When the admin sends, each target is queued unless:

- its latest email is already `queued` or `sending`, or
- its latest email was `sent` and the **content hash** still matches. The hash is a SHA-256 fingerprint of what the email says, without the recipient's address, so changing a match after sending makes it `changed` and sendable again. `resend` skips this check.

### Sending

`TAAS_Notification_Sender::process()` sends one batch:

1. **Takes a MySQL named lock**, so only one request sends at a time across every web node. A request that finds it taken returns `busy`.
2. **Marks any row left in `sending` as `failed`.** Only a request that died leaves one there, and it may or may not have gone out, so the admin decides whether to resend it.
3. **Cancels queued rows for any other term.**
4. **Stops while any application in the term is `Pending`** (`blocked`).
5. **Respects the rate limit**: at most `TAAS_MAIL_RATE_PER_MINUTE` attempts in the last 60 seconds, counted across every node.
6. **Builds each email from the current matches** and hands it to `wp_mail()`, with an `X-TAAS-Notification-Id` header so a bounce can be traced back to its row.

A failure is either:

- **the recipient's** (an invalid address, a rejected recipient, a 5.1.x code): marked `failed` straight away and never retried, or
- **the mail server's** (anything else, including 5.7.x "relaying denied"): put back in the queue and retried after 1, 5, 15 and then 60 minutes, five attempts in all. The batch stops at the first one, so a server that is down isn't hammered and nobody is wrongly marked failed.

`sent` means the mail server accepted the email, not that it reached the inbox. Bounces that arrive later aren't read yet (see the [backlog](../backlog.md#notifications)).

## Configuration

Every setting is a constant in the server's `wp-config.php`, so nothing about the mail setup is in the repository. With none of them set, email is off.

| Constant | Default | Meaning |
| --- | --- | --- |
| `TAAS_MAIL_MODE` | `off` | `off`: nothing is queued or sent. `redirect`: every email goes to `TAAS_MAIL_REDIRECT_TO`, with the real recipient in the subject, for testing on the server. `live`: emails go to their recipients |
| `TAAS_MAIL_REDIRECT_TO` | | Test address for `redirect`. Without a valid one, `redirect` is `off` |
| `TAAS_MAIL_FROM` | WordPress's default | Sender address, such as `taas-noreply@cise.ufl.edu`. It must be one UF IT has authorized for this server, or the emails fail SPF/DKIM and land in junk |
| `TAAS_MAIL_FROM_NAME` | `CISE TA Assignments` | Sender name, also used to sign the emails |
| `TAAS_MAIL_REPLY_TO` | | Where replies go, such as the TA coordinator. Unset: the emails don't invite replies |
| `TAAS_MAIL_RATE_PER_MINUTE` | `30` | Most send attempts a minute. Set it to the limit IT gives |
| `TAAS_SMTP_HOST`, `TAAS_SMTP_PORT` | unset, `25` | Send through this SMTP server. Unset: PHP's `mail()`, which on the server is `/usr/sbin/sendmail` |
| `TAAS_SMTP_USER`, `TAAS_SMTP_PASSWORD` | | Sign in to the SMTP server. Unset: no sign-in |
| `TAAS_SMTP_SECURE` | | `tls` or `ssl`. Unset: STARTTLS when the server offers it |

The `TAAS_SMTP_*` settings apply to every email WordPress sends, not only TAAS's.

Emails sent in `redirect` mode don't count as sent: switching to `live` and sending all sends the real ones.

## How to test

### Unit tests

[`tests/taas-core/NotificationTest.php`](../../tests/taas-core/NotificationTest.php) covers who gets which email, the wording, the hashes, the queue decisions and how errors are classified. [`tests/taas-core/MatchReleaseTest.php`](../../tests/taas-core/MatchReleaseTest.php) covers the release rules and what students see before release.

```sh
vendor/bin/phpunit --filter 'NotificationTest|MatchReleaseTest'
```

### Locally, with Mailpit

`docker compose up -d` also starts [Mailpit](https://mailpit.axllent.org/), and local WordPress sends every email there (`TAAS_MAIL_MODE` is `live` locally). Read them at <http://localhost:8025>. Nothing reaches a real inbox.

Signed in as the admin (`?taas_role=admin`):

1. Set a cycle with `admin_matching` open: `PUT /wp-json/taas/v1/application-cycle`.
2. Match a few applications with `PATCH /applications/{id}`, then `POST /matching/finalize`.
3. `POST /matching/release`. Then `POST /notifications/process` until `remaining` is 0, or wait for WP-Cron.
4. Check Mailpit, and `GET /notifications` for the totals.
