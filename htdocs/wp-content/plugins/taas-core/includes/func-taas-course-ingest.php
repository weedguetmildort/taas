<?php
/**
 * Import courses from an XLSX or CSV file into the database
 *
 * @package TAAS_Core
 */

defined( 'ABSPATH' ) || exit;

use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Map each spreadsheet header to the right schema field, and note whether the header is required
 *
 * Notes:
 * - Headers must match exactly, including case and spacing
 * - Any other header is ignored
 * - Columns come from the courses table, except professor_name and professor_email, which
 * come from the professors table and are used to find or add the course's professor
 * - Type, length and default for each column are read from the database, not set here
 * - Order of headers do not matter
 */
const TAAS_COURSE_HEADERS = array(
	// Header           => array( schema_field, required )
	'Prefix'             => array( 'course_code', true ),
	'Title'              => array( 'course_name', true ),
	'Semester'           => array( 'course_semester', true ),
	'Year'               => array( 'course_year', true ),
	'UFO'                => array( 'is_online', true ),
	'Description'        => array( 'course_description', false ),
	'Lab Hour'           => array( 'lab_hours', true ),
	'Current Enrollment' => array( 'enrollment', true ),
	'Maximum Enrollment' => array( 'max_enrollment', true ),
	'Professor Teaching' => array( 'professor_name', true ),
	'GLID'               => array( 'professor_email', true ),
);

/**
 * Other spellings accepted for a header in TAAS_COURSE_HEADERS, which still match exactly
 */
const TAAS_COURSE_HEADER_ALIASES = array(
	// Alias     => header in TAAS_COURSE_HEADERS
	'Lab'       => 'Lab Hour',
	'Lab Hours' => 'Lab Hour',
);

/**
 * Match the header row to TAAS_COURSE_HEADERS
 *
 * @param array $cells Header row cells
 * @return array<int, array{header: string, schema_field: string, required: bool}> Known headers, keyed by cell index
 * @throws UnexpectedValueException If a required header is missing.
 */
function taas_map_headers( array $cells ): array {
	$wanted = array();

	// Create array of TAAS_COURSE_HEADERS for lookup later
	foreach ( TAAS_COURSE_HEADERS as $header => $spec ) {
		$wanted[ $header ] = array(
			'header'       => $header,
			'schema_field' => $spec[0],
			'required'     => $spec[1],
		);
	}

	$map = array();

	// Go through header row and find wanted headers
	foreach ( $cells as $index => $cell ) {
		$key = TAAS_COURSE_HEADER_ALIASES[ (string) $cell ] ?? (string) $cell;

		// If header is found in our wanted array, move header to map array and use index as key
		if ( isset( $wanted[ $key ] ) ) {
			$map[ $index ] = $wanted[ $key ];
			unset( $wanted[ $key ] );
		}
	}

	// Anything left in wanted array was not found in the file
	$missing = array();

	// Check if any required headers were missing
	foreach ( $wanted as $header => $spec ) {
		if ( $spec['required'] ) {
			$missing[] = $header;
		}
	}

	// If required header(s) missing, throw exception and do not ingest file at all
	if ( ! empty( $missing ) ) {
		throw new UnexpectedValueException( 'Missing required headers: ' . esc_html( implode( ', ', $missing ) ) );
	}

	return $map;
}

/**
 * Describe a table's fields as the database schema defines them
 *
 * @param string $table Table name without the WordPress prefix: 'courses' or 'professors'
 * @return array<string, array> SHOW COLUMNS rows (Field, Type, Null, Default, ...), keyed by field name
 * @throws RuntimeException If the table cannot be described.
 */
function taas_table_fields( string $table ): array {
	global $wpdb;

	// Get rows of the table, where each row represents one field of the table and its name, type, etc.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', TAAS_Schema::table( $table ) ), ARRAY_A );

	if ( empty( $rows ) ) {
		throw new RuntimeException( 'Could not read fields for ' . esc_html( $table ) . ': ' . esc_html( $wpdb->last_error ) );
	}

	// Uses each row's 'Field' value as the key with the rows as their values
	return array_column( $rows, null, 'Field' );
}

/**
 * Convert a cell to the type its column expects. Handles type verification.
 *
 * @param string $value  Trimmed, non-empty cell value
 * @param array  $field The field's SHOW COLUMNS row
 * @return mixed The converted value, or null if it does not fit the column
 */
function taas_cast_cell( string $value, array $field ) {
	// If this field is course_semester, see if we can find semester by name or number
	if ( 'course_semester' === $field['Field'] ) {
		// Check if the semester can be found by name, then check if found by number; otherwise, it's null
		$semester = TAAS_Semester::try_from_label( $value )
			?? ( ctype_digit( $value ) ? TAAS_Semester::tryFrom( (int) $value ) : null );

		return $semester?->value;
	}

	// If this field is is_online, check which value matches
	if ( 'is_online' === $field['Field'] ) {
		return match ( $value ) {
			'UFO'       => 1,
			'In-person' => 0,
			default     => null,
		};
	}

	// Split the field's type into a name and an optional size, e.g. "varchar(20)" into "varchar" and 20
	$type        = strtolower( $field['Type'] );
	$type_name   = strtok( $type, '( ' );
	$type_size   = preg_match( '/\((\d+)\)/', $type, $match ) ? (int) $match[1] : null;
	$is_unsigned = str_contains( $type, 'unsigned' );

	// Check type of field
	if ( 'year' === $type_name ) {
		// Year fields: a whole number MySQL can store as a year
		$min = 1901;
		$max = 2155;
	} elseif ( 'int' === $type_name ) {
		// Integer fields: a whole number in MySQL's int range
		$min = $is_unsigned ? 0 : -2147483648;
		$max = $is_unsigned ? 4294967295 : 2147483647;
	} elseif ( 'bigint' === $type_name ) {
		// Bigint fields: a whole number in MySQL's bigint range, capped at the largest int PHP can hold
		$min = $is_unsigned ? 0 : PHP_INT_MIN;
		$max = PHP_INT_MAX;
	} else {
		// Text fields: anything fits as long as it is not too long
		if ( null !== $type_size && mb_strlen( $value ) > $type_size ) {
			return null;
		}

		return $value;
	}

	// Check the value is a whole number between min and max
	$number = filter_var(
		$value,
		FILTER_VALIDATE_INT,
		array(
			'options' => array(
				'min_range' => $min,
				'max_range' => $max,
			),
		)
	);

	if ( false === $number ) {
		return null;
	}

	return $number;
}

/**
 * Validate one data row against the database fields
 *
 * Blank cells use the database column default, including NULL for nullable columns.
 * Invalid values and blank cells without a default reject the row.
 *
 * @param array $cells   Row cells
 * @param array $headers Output of taas_map_headers()
 * @param array $fields Fields keyed by name, from taas_table_fields()
 * @return array{0: array|null, 1: array} The row keyed by field (null if rejected), and its messages
 */
function taas_parse_course_row( array $cells, array $headers, array $fields ): array {
	$data     = array();
	$messages = array();
	$valid    = true;

	// Go through each header of row
	foreach ( $headers as $index => $spec ) {
		$field = $fields[ $spec['schema_field'] ]; // From spreadsheet header specs, get corresponding field from schema and its details (type, etc.)
		$value = trim( (string) ( $cells[ $index ] ?? '' ) ); // Get value at cell
		$cast  = '' === $value ? null : taas_cast_cell( $value, $field ); // Convert value to the field's type

		// If there's no value, but the field has a default value or is nullable, use default value/store null value
		if ( '' === $value && ( null !== $field['Default'] || 'YES' === $field['Null'] ) ) {
			$data[ $spec['schema_field'] ] = $field['Default'];
			$messages[] = array(
				'header'  => $spec['header'],
				'message' => 'Missing value, used default',
			);
			continue;
		}

		// If lab_hours is not a valid value, cast null
		if ( 'lab_hours' === $spec['schema_field'] && ! in_array( $cast, array( 0, 1, 2 ), true ) ) {
			$cast = null;
		}

		// Ensure enrollments aren't negative
		if ( in_array( $spec['schema_field'], array( 'enrollment', 'max_enrollment' ), true ) && $cast < 0 ) {
			$cast = null;
		}

		// Value is stored in data array
		if ( null !== $cast ) {
			$data[ $spec['schema_field'] ] = $cast;
			continue;
		}

		// Otherwise, value was invalid 
		$valid      = false;
		$messages[] = array(
			'header'  => $spec['header'],
			'message' => '' === $value ? 'Missing value, row skipped' : 'Invalid value, row skipped',
		);
	}

	return array( $valid ? $data : null, $messages );
}

/**
 * Read the first sheet of an XLSX file, one row at a time
 *
 * PhpSpreadsheet is needed only by this reader, so CSV imports work without it.
 *
 * @param string $file_path Path to a .xlsx file
 * @return Generator<int, array> Row cells, keyed by row number counting the header row as 1
 * @throws \PhpOffice\PhpSpreadsheet\Exception If the file isn't a readable XLSX.
 */
function taas_read_xlsx_rows( string $file_path ): Generator {
	// Read it only as XLSX, since PhpSpreadsheet would otherwise guess the format from the contents
	$spreadsheet = IOFactory::load( $file_path, 0, array( IOFactory::READER_XLSX ) );

	try {
		$sheet       = $spreadsheet->getSheet( 0 );
		$last_column = $sheet->getHighestDataColumn();
		$last_row    = $sheet->getHighestDataRow();

		// Get each row and its columns
		for ( $row_number = 1; $row_number <= $last_row; $row_number++ ) {
			yield $row_number => $sheet->rangeToArray( "A{$row_number}:{$last_column}{$row_number}", null, true, false )[0];
		}
	} finally {
		$spreadsheet->disconnectWorksheets();
	}
}

/**
 * Read a CSV file, one row at a time
 *
 * The UTF-8 byte order mark that Excel adds when saving as "CSV UTF-8" is removed from the first header.
 *
 * @param string $file_path Path to a .csv file
 * @return Generator<int, array> Row cells, keyed by row number counting the header row as 1
 * @throws RuntimeException If the file cannot be opened.
 */
function taas_read_csv_rows( string $file_path ): Generator {
	$handle = fopen( $file_path, 'rb' );

	if ( false === $handle ) {
		throw new RuntimeException( 'File does not exist or cannot be read.' );
	}

	try {
		$row_number = 0;

		while ( false !== ( $cells = fgetcsv( $handle, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( 0 === $row_number++ ) {
				$cells[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $cells[0] );
			}

			yield $row_number => $cells;
		}
	} finally {
		fclose( $handle );
	}
}

/**
 * Import every course in an XLSX or CSV file
 *
 * The file's first row holds the headers, in any order. Each row is
 * imported on its own: a bad row is skipped and reported, and the rest carry on.
 *
 * Notes:
 * - Each row's professor is found by GLID (email) alone, and added if new, with the database assigning their id.
 *   An existing professor keeps their name, however a row spells it. Later rows with the same GLID reuse that id.
 *   Their UFID is filled in when they first sign in.
 * - A course with the same term, year, code, name and UFO is updated in place.
 * - A missing required header throws UnexpectedValueException, from taas_map_headers(), and a file
 *   that isn't a readable XLSX throws \PhpOffice\PhpSpreadsheet\Exception.
 * - XLSX needs PhpSpreadsheet to be loaded. CSV does not.
 *
 * @param string $file_path Path to a .xlsx or .csv file
 * @return array{courses: int, replaced: int, skipped: int, messages: array<array{row: int, header: string, message: string}>}
 * @throws InvalidArgumentException If the file is not .xlsx or .csv.
 * @throws RuntimeException If the file does not exist or cannot be read.
 */
function taas_import_courses( string $file_path ): array {
	global $wpdb;

	$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

	// Ensure the file is a valid format and readable
	if ( 'xlsx' !== $extension && 'csv' !== $extension ) {
		throw new InvalidArgumentException( 'Unsupported file type. Please use .xlsx or .csv.' );
	}
	if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
		throw new RuntimeException( 'File does not exist or cannot be read.' );
	}

	$fields     = taas_table_fields( 'courses' ) + taas_table_fields( 'professors' );
	$courses    = TAAS_Schema::table( 'courses' );
	$professors = new TAAS_Professor_Repository();

	$result = array(
		'courses'  => 0,
		'replaced' => 0,
		'skipped'  => 0,
		'messages' => array(),
	);

	// Read the rows of the file then map the headers to the schema
	$rows    = 'csv' === $extension ? taas_read_csv_rows( $file_path ) : taas_read_xlsx_rows( $file_path );
	$headers = taas_map_headers( $rows->current() ?? array() );

	// Go through each row after the header and process the course
	foreach ( $rows as $row_number => $cells ) {
		if ( 1 === $row_number ) {
			continue;
		}

		// If the entire row is empty, then skip the row
		if ( empty( array_filter( $cells, fn( $value ) => '' !== trim( (string) $value ) ) ) ) {
			continue;
		}

		list( $course, $messages ) = taas_parse_course_row( $cells, $headers, $fields );

		$outcome = 'skipped';

		// If there's data, insert/update the course in the database
		if ( null !== $course ) {
			try {
				$outcome = TAAS_Transaction::run(
					function () use ( $wpdb, $courses, $professors, $course ): string {
						// Create professor in professors table if they don't exist yet
						$course['professor_id'] = $professors->find_or_create( $course['professor_email'], $course['professor_name'] );
						unset( $course['professor_name'], $course['professor_email'] );

						// Calculate the course's weekly hours based on enrollment and lab hours
						$course['weekly_hours'] = taas_calc_weekly_hours( (int) $course['enrollment'], (int) $course['lab_hours'] );

						// Check if the course exists already
						$existing_id           = $wpdb->get_var(
							$wpdb->prepare(
								'SELECT course_id FROM %i WHERE course_semester = %d AND course_year = %d AND course_code = %s AND course_name = %s AND is_online = %d',
								$courses,
								$course['course_semester'],
								$course['course_year'],
								$course['course_code'],
								$course['course_name'],
								$course['is_online']
							)
						);

						if ( '' !== $wpdb->last_error ) {
							throw new RuntimeException( 'Could not look up the course.' );
						}

						// Insert/update the course
						$saved = null === $existing_id
							? $wpdb->insert( $courses, $course )
							: $wpdb->update( $courses, $course, array( 'course_id' => (int) $existing_id ) );
						if ( false === $saved ) {
							throw new RuntimeException( 'Could not save the course.' );
						}

						// Return whether the course was inserted or updated/replaced
						return null === $existing_id ? 'courses' : 'replaced';
					}
				);
			} catch ( RuntimeException $e ) {
				$messages[] = array(
					'header'  => 'Course',
					'message' => 'Could not save the row, row skipped',
				);
			}
		}

		// Update counter in result array
		++$result[ $outcome ];

		// Add messages
		foreach ( $messages as $message ) {
			$result['messages'][] = array( 'row' => $row_number ) + $message;
		}
	}

	// Log the course ingests
	TAAS_Logger::info(
		'Courses imported.',
		array(
			'courses'  => $result['courses'],
			'replaced' => $result['replaced'],
			'skipped'  => $result['skipped'],
		)
	);

	return $result;
}
