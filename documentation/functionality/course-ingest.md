# Course ingest

Source: [`func-taas-course-ingest.php`](../../htdocs/wp-content/plugins/taas-core/includes/func-taas-course-ingest.php)

## Summary

Course ingest imports a semester's courses from a spreadsheet (`.xlsx` or `.csv`) into the `courses` table. It also adds each course's professor to the `professors` table if that professor isn't there yet.

Each row is checked against the live database schema and saved on its own. A bad row is skipped and reported, and the rest of the file still imports. If a course already exists (same term, year, code, name and UFO), it is updated in place, so its `course_id` stays the same and its applications stay linked.

The entry point is `taas_import_courses( $file_path )`. It is called from:

| Caller | Where |
| --- | --- |
| `POST /wp-json/taas/v1/courses/import` (admin only) | [`class-taas-rest-course-controller.php`](../../htdocs/wp-content/plugins/taas-core/includes/rest/class-taas-rest-course-controller.php) `import_items()`. See [admin.md](../api/admin.md#post-import-courses). |
| CLI script | [`bin/import-courses.php`](../../bin/import-courses.php) |

**The taas-core plugin must be active** for the REST route and the CLI script to work. These functions only exist after the plugin's main file, `taas-core.php`, loads this file when WordPress starts the plugin. The unit tests are the exception: they load the file themselves and don't need WordPress (see [How to test](#how-to-test)).

## The spreadsheet

The first row holds the headers. For `.xlsx`, only the first sheet is read. Headers can be in any order and must match exactly, including case and spacing. Any other column is ignored.

| Header | Required | Schema field | Accepted values |
| --- | --- | --- | --- |
| `Prefix` | yes | `courses.course_code` | Text, up to 20 characters |
| `Title` | yes | `courses.course_name` | Text, up to 255 characters |
| `Semester` | yes | `courses.course_semester` | `Fall`, `Spring`, `Summer A`, `Summer B`, `Summer C` (case, spaces, `_` and `-` ignored), or the number `1` to `5` |
| `Year` | yes | `courses.course_year` | A whole number from 1901 to 2155 |
| `UFO` | yes | `courses.is_online` | Exactly `UFO` (online, `1`) or `In-person` (`0`) |
| `Description` | no | `courses.course_description` | Text, up to 1000 characters |
| `Lab Hour` (or `Lab`, `Lab Hours`) | yes | `courses.lab_hours` | `0`, `1` or `2` |
| `Current Enrollment` | yes | `courses.enrollment` | A whole number, 0 or more |
| `Maximum Enrollment` | yes | `courses.max_enrollment` | A whole number, 0 or more |
| `Professor Teaching` | yes | `professors.professor_name` | Text, used only when adding a new professor |
| `GLID` | yes | `professors.professor_email` | The professor's email, used to find or add them |

"Required" means the column must exist. It doesn't mean every cell must be filled in: see [blank cells](#blank-cells).

A `.csv` must be comma-separated UTF-8. The byte order mark Excel adds with "CSV UTF-8" is removed for you.

## How it works

Most rules come from two constants at the top of the file:

- `TAAS_COURSE_HEADERS` maps each header to its schema field and says whether the header is required.
- `TAAS_COURSE_HEADER_ALIASES` lists other spellings accepted for a header (`Lab` and `Lab Hours` for `Lab Hour`).

To support a new column or edit the spelling of accepted columns, add it to `TAAS_COURSE_HEADERS` and/or `TAAS_COURSE_HEADER_ALIASES`. Its type, length and default are read from the database, not set in PHP.

### 1. Check the file: `taas_import_courses()`

1. Throws `InvalidArgumentException` if the extension isn't `.xlsx` or `.csv`.
2. Throws `RuntimeException` if the file doesn't exist or can't be read.
3. Reads the field definitions of `courses` and `professors` with `taas_table_fields()`, which runs `SHOW COLUMNS` and keys the result by field name. These definitions drive every later check.

### 2. Read rows: `taas_read_xlsx_rows()` / `taas_read_csv_rows()`

Both are generators that yield one row at a time as an array of cells, keyed by row number (the header row is 1).

- **XLSX**: uses PhpSpreadsheet, forced to the XLSX reader so it doesn't guess the format from the contents. It reads the first sheet up to the last row and column that hold data, using each cell's formatted value. A file that isn't a real XLSX throws `\PhpOffice\PhpSpreadsheet\Exception`.
- **CSV**: uses `fgetcsv()` and doesn't need PhpSpreadsheet, so CSV import works even where Composer's dependencies can't be loaded.

### 3. Match headers: `taas_map_headers()`

The header row is matched against `TAAS_COURSE_HEADERS`, after aliases are resolved. The result maps each cell index to `{ header, schema_field, required }`. If a header appears twice, only the first one is used.

If any required header is missing, it throws `UnexpectedValueException` ("Missing required headers: ...") and **nothing is imported**.

### 4. Validate each row: `taas_parse_course_row()` and `taas_cast_cell()`

Rows where every cell is blank are skipped silently and don't count toward any total.

For every other row, each mapped cell is trimmed and converted by `taas_cast_cell()` to the type its schema field expects. It returns `null` if the value doesn't fit:

| Field or type | Rule |
| --- | --- |
| `course_semester` | Name lookup with `TAAS_Semester::try_from_label()`, then number lookup with `TAAS_Semester::tryFrom()` |
| `is_online` | `UFO` → `1`, `In-person` → `0`, anything else is invalid |
| `year` columns | Whole number from 1901 to 2155 |
| `int` columns | Whole number in MySQL's int range (0 and up if unsigned) |
| `bigint` columns | Whole number in PHP's int range |
| Text columns (`varchar` etc.) | Any text no longer than the column's length |

After that, `taas_parse_course_row()` applies two extra rules: `lab_hours` must be 0, 1 or 2, and `enrollment` / `max_enrollment` can't be negative.

#### Blank cells

- If the column has a database default, or allows `NULL`, the default is used (`NULL` for a nullable column with no default). The message `Missing value, used default` is added. Examples: blank `Lab Hour` becomes `0`, and blank `Description` becomes `NULL`.
- Otherwise the row is rejected with `Missing value, row skipped`. Examples: `Prefix`, `Title`, `Semester`, `Year`, `Professor Teaching`, `GLID`.

A value that doesn't fit its field rejects the row with `Invalid value, row skipped`. Every problem in the row is reported, not only the first one.

The function returns `[ $data, $messages ]`. `$data` is the row keyed by schema field, or `null` if the row was rejected.

### 5. Save each row

Each valid row is saved inside its own `TAAS_Transaction::run()`, so a failure rolls back only that row:

1. **Professor**: `TAAS_Professor_Repository::find_or_create()` looks the professor up by email only (lowercased). If they don't exist yet, it adds them with the row's name and no UFID. The UFID is filled in the first time they sign in through Shibboleth. An existing professor keeps their stored name, whatever the spreadsheet says. The professor's name and email are then removed from the row and replaced by `professor_id`.
2. **Weekly hours**: `weekly_hours` is calculated with `taas_calc_weekly_hours()` (in [`func-matching.php`](../../htdocs/wp-content/plugins/taas-core/includes/func-matching.php)): 10 TA hours per 35 / 30 / 25 students for 0 / 1 / 2 lab hours, rounded to the nearest 5. It is `NULL` if enrollment is under 10.
3. **Insert or update**: looks for a course with the same `course_semester`, `course_year`, `course_code`, `course_name` and `is_online`.
   - None found: the course is inserted and counted in `courses`.
   - Found: the course is updated in place and counted in `replaced`. Only the columns in the file are written, so leaving out the `Description` column keeps the existing description, and `course_notes` is never touched. If a later row in the same file matches an earlier one, it replaces it too.
4. A database error throws `RuntimeException`. The transaction rolls back, the row is counted in `skipped`, and the message `Could not save the row, row skipped` is added under the header `Course`.

### 6. Result

After the last row, the totals are logged with `TAAS_Logger::info( 'Courses imported.' )` and returned:

```php
array(
	'courses'  => 41, // courses added
	'replaced' => 2,  // existing courses updated
	'skipped'  => 1,  // rows not saved
	'messages' => array(
		array( 'row' => 7, 'header' => 'Year', 'message' => 'Invalid value, row skipped' ),
	),
)
```

`row` is the spreadsheet row number, counting the header row as 1. `messages` also includes `used default` notes for rows that were saved.

## How to test

### Unit tests

The tests are in [`tests/taas-backend-test/CourseImportTest.php`](../../tests/taas-backend-test/CourseImportTest.php). They run without WordPress or a database, using a fake `$wpdb` ([`tests/support/class-taas-course-import-fake-wpdb.php`](../../tests/support/class-taas-course-import-fake-wpdb.php)) and XLSX files built on the fly with PhpSpreadsheet.

```sh
composer install
vendor/bin/phpunit --filter CourseImportTest   # just the import tests
composer test                                   # the whole suite, as CI runs it
composer lint                                   # PHPCS, also run in CI
```

If you change the import rules, add or update a test here.

### Manual test against the local site

Start the Docker environment (see the [repo README](../../README.md#local-setup)) and make sure the taas-core plugin is active in wp-admin. Then run the CLI importer inside the container:

```sh
docker compose up -d
docker compose exec wordpress php /var/www/taas/bin/import-courses.php /var/www/taas/real-data/<file>.xlsx   # or <file>.csv
```

It prints the totals and each message, for example:

```
Courses: 41 added, 2 replaced, 1 skipped
  Row 7, Year: Invalid value, row skipped
```

`real-data/` is gitignored and holds real course files. Never commit them.

### Manual test through the REST API

Signed in as an admin on the local site (with `TAAS_LOCAL_DEV`, set the role in `.env` or with `?taas_role=`), send the file as `multipart/form-data` in the `file` field to:

```
POST http://localhost:8080/wp-json/taas/v1/courses/import
```

The response body is the result array above. See [admin.md](../api/admin.md#post-import-courses) for status codes.
