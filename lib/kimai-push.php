<?php
/**
 * Recreates Kimai time from InvoiceShelf.
 *
 * Customers, projects and activities already in Kimai are matched by name and
 * left alone. Missing ones are created. Nothing is deleted from Kimai, and
 * nothing is written to InvoiceShelf.
 *
 * @package HarvestInvoiceShelfMigration
 */

use GuzzleHttp\Client;

const KIMAI_HISTORY_START      = '2000-01-01';
const KIMAI_DAY_START_MINUTE   = 540; // 9:00 AM.
const KIMAI_MINUTES_PER_DAY    = 1440;
const KIMAI_DATE_FORMAT        = 'Y-m-d\TH:i:s';
const KIMAI_DATE_ONLY_TIME     = '00:00:00';
const KIMAI_VISIBILITY_ALL     = 3;
const KIMAI_NEW_COUNTRY        = 'US';
const KIMAI_NEW_CURRENCY       = 'USD';
const KIMAI_NEW_LANGUAGE       = 'en';
const KIMAI_CENTS_PER_DOLLAR   = 100;
const KIMAI_SECONDS_PER_MINUTE = 60;
const KIMAI_CUSTOMERS_PATH     = '/customers';
const KIMAI_PROJECTS_PATH      = '/projects';
const KIMAI_ACTIVITIES_PATH    = '/activities';
const KIMAI_TIMESHEETS_PATH    = '/timesheets';
const KIMAI_ME_PATH            = '/users/me';
const KIMAI_PATCH_MIDNIGHT     = 'T00:00:00';
const KIMAI_RECORD_PATHS       = array(
	'customers'  => KIMAI_CUSTOMERS_PATH,
	'projects'   => KIMAI_PROJECTS_PATH,
	'activities' => KIMAI_ACTIVITIES_PATH,
);

/**
 * Creates a Kimai timesheet for every InvoiceShelf time entry.
 *
 * Billed time is marked as exported. Run it after Kimai's old time entries have
 * been wiped. It can be run again if it stops partway.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_push_kimai( array $context ): void {
	$state      = state_load();
	$me         = kimai_read( KIMAI_ME_PATH );
	$timezone   = new DateTimeZone( $me['timezone'] );
	$timesheets = kimai_get_timesheets( KIMAI_HISTORY_START );
	$present    = array_flip( array_column( $timesheets, 'id' ) );

	// An empty Kimai has been wiped, so nothing remembered about it still holds.
	$pushed = array() === $timesheets ? array() : $state[ STATE_KIMAI_PUSHED ];
	$others = array_diff_key( $present, array_flip( $pushed ) );

	if ( array() !== $others ) {
		$warning = 'Kimai still has ' . count( $others ) . ' time entries this step did not create.';

		if ( $context['execute'] ) {
			fail( __FUNCTION__, $warning . ' Wipe them first.' );
		}

		out( 'WARNING: ' . $warning );
	}

	$source  = read_invoiceshelf_time();
	$kimai   = array(
		'customers'  => kimai_read( KIMAI_CUSTOMERS_PATH, array( 'visible' => KIMAI_VISIBILITY_ALL ) ),
		'projects'   => kimai_read(
			KIMAI_PROJECTS_PATH,
			array(
				'visible'     => KIMAI_VISIBILITY_ALL,
				'ignoreDates' => 1,
			)
		),
		'activities' => kimai_read( KIMAI_ACTIVITIES_PATH, array( 'visible' => KIMAI_VISIBILITY_ALL ) ),
	);
	show_hidden_kimai_records( $kimai, $state, $context['execute'] );

	$slots   = array();
	$created = 0;
	$minutes = 0;
	$failed  = array();

	foreach ( $source['entries'] as $entry ) {
		// Worked out for every entry, so a second run gives each the same time.
		$begin = choose_begin( $entry, $timezone, $slots );
		$key   = (string) $entry['id'];

		if ( isset( $pushed[ $key ], $present[ $pushed[ $key ] ] ) ) {
			continue;
		}

		$task     = $source['tasks'][ $entry['task_id'] ] ?? null;
		$project  = $source['projects'][ $task['project_id'] ?? 0 ] ?? null;
		$customer = $source['customers'][ $project['customer_id'] ?? 0 ] ?? null;
		$label    = '#' . $entry['id'] . ' | ' . $begin->format( 'Y-m-d' ) . ' | ' . round( $entry['duration_minutes'] / 60, 2 ) . ' h';

		if ( null === $customer ) {
			$failed[] = $label . ' | no task, project or customer found in InvoiceShelf';
			continue;
		}

		$label      .= ' | ' . $customer['name'] . ' | ' . $project['name'] . ' | ' . $task['name'];
		$activity_id = find_or_create_activity( $kimai, $customer['name'], $project['name'], $task['name'], $me['timezone'], $context['execute'] );

		if ( null === $activity_id ) {
			$failed[] = $label . ' | more than one match for a name in Kimai';
			continue;
		}

		if ( ! $context['execute'] ) {
			out( 'Would create: ' . $label );
			$created++;
			$minutes += $entry['duration_minutes'];
			continue;
		}

		lift_project_start( $kimai['projects'], $activity_id['project'], $begin, $state );

		$payload  = build_push_payload( $entry, $begin, $activity_id['project'], $activity_id['activity'] );
		$response = kimai_send( 'POST', KIMAI_TIMESHEETS_PATH, $payload );

		if ( ! $response['ok'] ) {
			$failed[] = $label . ' | Kimai refused it: ' . $response['body'];
			out( 'FAILED: ' . $label . ' | ' . $response['body'] );
			continue;
		}

		$pushed[ $key ]              = (int) $response['data']['id'];
		$state[ STATE_KIMAI_PUSHED ] = $pushed;
		$state[ STATE_KIMAI ]        = array_flip( $pushed ); // Stops the kimai step copying these back.
		state_save( $state );
		report_differences( $label, $payload, $response['data'], $entry['duration_minutes'] );
		out( 'Created: ' . $label );
		$created++;
		$minutes += $entry['duration_minutes'];
	}

	$verb = $context['execute'] ? 'Created ' : 'Would create ';
	out( $verb . $created . ' time entries, ' . intdiv( $minutes, 60 ) . 'h ' . ( $minutes % 60 ) . 'min.' );
	out( 'Not copied: ' . count( $failed ) . '.' );

	foreach ( $failed as $line ) {
		out( '  ' . $line );
	}
}

/**
 * Makes Kimai's hidden customers, projects and activities visible for this run,
 * because Kimai accepts nothing new for hidden ones.
 *
 * What was hidden is saved first, and is hidden again when the script ends.
 *
 * @since 1.0.0
 *
 * @param array $kimai   Kimai customers, projects and activities.
 * @param array $state   The saved state.
 * @param bool  $execute Whether to write.
 * @return void
 */
function show_hidden_kimai_records( array $kimai, array &$state, bool $execute ): void {
	$hidden = $state[ STATE_KIMAI_HIDDEN ];

	foreach ( KIMAI_RECORD_PATHS as $kind => $path ) {
		$ids = $hidden[ $kind ] ?? array();

		foreach ( $kimai[ $kind ] as $record ) {
			if ( ! $record['visible'] ) {
				$ids[] = $record['id'];
			}
		}

		$hidden[ $kind ] = array_values( array_unique( $ids ) );
		out( ( $execute ? 'Showing' : 'Would show' ) . ' for this run, hidden ' . $kind . ': ' . count( $hidden[ $kind ] ) );
	}

	if ( ! $execute ) {
		return;
	}

	$state[ STATE_KIMAI_HIDDEN ] = $hidden;
	state_save( $state );
	register_shutdown_function( 'restore_kimai_project_starts' );
	register_shutdown_function( 'hide_kimai_records_again' );

	foreach ( KIMAI_RECORD_PATHS as $kind => $path ) {
		foreach ( $hidden[ $kind ] as $id ) {
			$response = kimai_send( 'PATCH', $path . '/' . $id, array( 'visible' => true ) );

			if ( ! $response['ok'] ) {
				out( 'Could not show ' . $path . '/' . $id . ': ' . $response['body'] );
			}
		}
	}
}

/**
 * Removes a project's start date for this run when an entry is older than it,
 * because Kimai refuses such entries.
 *
 * The date is saved first, and is put back when the script ends.
 *
 * @since 1.0.0
 *
 * @param array             $projects   Kimai projects.
 * @param int               $project_id The entry's project.
 * @param DateTimeImmutable $begin      When the entry begins.
 * @param array             $state      The saved state.
 * @return void
 */
function lift_project_start( array &$projects, int $project_id, DateTimeImmutable $begin, array &$state ): void {
	foreach ( $projects as &$project ) {
		if ( $project['id'] !== $project_id || empty( $project['start'] ) ) {
			continue;
		}

		$start = substr( $project['start'], 0, 10 );

		if ( $begin->format( 'Y-m-d' ) >= $start ) {
			continue;
		}

		$state[ STATE_KIMAI_STARTS ][ $project_id ] = $start;
		state_save( $state );

		$response = kimai_send( 'PATCH', KIMAI_PROJECTS_PATH . '/' . $project_id, array( 'start' => null ) );

		if ( ! $response['ok'] ) {
			out( 'Could not lift the start date of ' . $project['name'] . ': ' . $response['body'] );
			continue;
		}

		$project['start'] = null;
		out( 'Lifted the start date of ' . $project['name'] . ' (' . $start . ') for this run.' );
	}
}

/**
 * Puts back the project start dates this step removed. Any that could not be put
 * back stay in the saved state, for the next run.
 *
 * @since 1.0.0
 *
 * @return void
 */
function restore_kimai_project_starts(): void {
	$state = state_load();
	$left  = array();

	foreach ( $state[ STATE_KIMAI_STARTS ] as $project_id => $start ) {
		$response = kimai_send( 'PATCH', KIMAI_PROJECTS_PATH . '/' . $project_id, array( 'start' => $start . KIMAI_PATCH_MIDNIGHT ) );

		if ( ! $response['ok'] || substr( (string) ( $response['data']['start'] ?? '' ), 0, 10 ) !== $start ) {
			$left[ $project_id ] = $start;
			out( 'Could not put back the start date ' . $start . ' of project ' . $project_id . ': ' . $response['body'] );
			continue;
		}

		out( 'Put back the start date ' . $start . ' of project ' . $project_id . '.' );
	}

	$state[ STATE_KIMAI_STARTS ] = $left;
	state_save( $state );
}

/**
 * Hides everything this step made visible. Anything that could not be hidden
 * stays in the saved state, for the next run.
 *
 * @since 1.0.0
 *
 * @return void
 */
function hide_kimai_records_again(): void {
	$state = state_load();
	$left  = array();

	out( 'Hiding the records that were hidden before.' );

	foreach ( KIMAI_RECORD_PATHS as $kind => $path ) {
		foreach ( $state[ STATE_KIMAI_HIDDEN ][ $kind ] ?? array() as $id ) {
			$response = kimai_send( 'PATCH', $path . '/' . $id, array( 'visible' => false ) );

			if ( ! $response['ok'] ) {
				$left[ $kind ][] = $id;
				out( 'Could not hide ' . $path . '/' . $id . ': ' . $response['body'] );
			}
		}
	}

	$state[ STATE_KIMAI_HIDDEN ] = $left;
	state_save( $state );
}

/**
 * Reads the InvoiceShelf time entries, oldest first, and what they belong to.
 *
 * @since 1.0.0
 *
 * @return array
 */
function read_invoiceshelf_time(): array {
	$entries = invoiceshelf_get_all( '/tasks-projects/time-entries' );
	usort( $entries, 'compare_time_entries' );

	$source = array(
		'entries'   => $entries,
		'tasks'     => array_column( invoiceshelf_get_all( '/tasks-projects/tasks' ), null, 'id' ),
		'projects'  => array_column( invoiceshelf_get_all( '/tasks-projects/projects' ), null, 'id' ),
		'customers' => array_column( invoiceshelf_get_all( '/customers' ), null, 'id' ),
	);

	out( 'InvoiceShelf time entries: ' . count( $entries ) . '.' );
	return $source;
}

/**
 * Orders time entries by start, then id.
 *
 * @since 1.0.0
 *
 * @param array $left  A time entry.
 * @param array $right A time entry.
 * @return int
 */
function compare_time_entries( array $left, array $right ): int {
	$order = array( $left['started_at'], $left['id'] ) <=> array( $right['started_at'], $right['id'] );
	return $order;
}

/**
 * Chooses when a timesheet begins.
 *
 * An entry with a real start and end keeps its start. An entry with only a date
 * starts at 9:00 AM, or after the date's previous such entry.
 *
 * @since 1.0.0
 *
 * @param array        $entry    An InvoiceShelf time entry.
 * @param DateTimeZone $timezone The Kimai user's timezone.
 * @param array        $slots    Date => the next free minute of that day.
 * @return DateTimeImmutable
 */
function choose_begin( array $entry, DateTimeZone $timezone, array &$slots ): DateTimeImmutable {
	$started   = new DateTimeImmutable( $entry['started_at'] );
	$date_only = empty( $entry['ended_at'] ) && KIMAI_DATE_ONLY_TIME === $started->format( 'H:i:s' );

	if ( ! $date_only ) {
		$local = $started->setTimezone( $timezone );
		return $local;
	}

	$date   = $started->format( 'Y-m-d' );
	$minute = $slots[ $date ] ?? KIMAI_DAY_START_MINUTE;

	// A very long day starts earlier, so that it ends before midnight.
	if ( $minute + $entry['duration_minutes'] > KIMAI_MINUTES_PER_DAY ) {
		$minute = max( 0, KIMAI_MINUTES_PER_DAY - $entry['duration_minutes'] - 1 );
	}

	$slots[ $date ] = $minute + $entry['duration_minutes'];

	$midnight = new DateTimeImmutable( $date . ' ' . KIMAI_DATE_ONLY_TIME, $timezone );
	$begin    = $midnight->setTime( intdiv( $minute, 60 ), $minute % 60 );
	return $begin;
}

/**
 * Finds the Kimai project and activity for an entry, creating what is missing.
 *
 * In a dry run nothing is created, and a stand-in id of 0 is remembered so each
 * missing record is only announced once.
 *
 * @since 1.0.0
 *
 * @param array  $kimai         Kimai customers, projects and activities.
 * @param string $customer_name Customer name.
 * @param string $project_name  Project name.
 * @param string $activity_name Activity name.
 * @param string $timezone      Timezone for a new customer.
 * @param bool   $execute       Whether to write.
 * @return array|null Project and activity ids. Null when a name matches more than once.
 */
function find_or_create_activity( array &$kimai, string $customer_name, string $project_name, string $activity_name, string $timezone, bool $execute ): ?array {
	$customers        = records_named( $kimai['customers'], $customer_name );

	if ( count( $customers ) > 1 ) {
		return null;
	}

	$customer = $customers[0] ?? create_kimai_record( $kimai['customers'], KIMAI_CUSTOMERS_PATH, build_kimai_customer_payload( $customer_name, $timezone ), $execute );
	$owned    = records_belonging( $kimai['projects'], 'customer', $customer['id'] );
	$projects = records_named( $owned, $project_name );

	if ( count( $projects ) > 1 ) {
		return null;
	}

	$project_payload = array(
		'name'             => $project_name,
		'customer'         => $customer['id'],
		'visible'          => true,
		'billable'         => true,
		'globalActivities' => true,
	);
	$project         = $projects[0] ?? create_kimai_record( $kimai['projects'], KIMAI_PROJECTS_PATH, $project_payload, $execute );
	$activities      = records_named( records_belonging( $kimai['activities'], 'project', $project['id'] ), $activity_name );

	// No activity of the project's own, so a global one will do.
	if ( array() === $activities ) {
		$activities = records_named( records_belonging( $kimai['activities'], 'project', null ), $activity_name );
	}

	if ( count( $activities ) > 1 ) {
		return null;
	}

	$activity_payload = array(
		'name'     => $activity_name,
		'project'  => $project['id'],
		'visible'  => true,
		'billable' => true,
	);
	$activity         = $activities[0] ?? create_kimai_record( $kimai['activities'], KIMAI_ACTIVITIES_PATH, $activity_payload, $execute );

	$ids = array(
		'project'  => (int) $project['id'],
		'activity' => (int) $activity['id'],
	);
	return $ids;
}

/**
 * Builds the body for a new Kimai customer.
 *
 * @since 1.0.0
 *
 * @param string $name     Customer name.
 * @param string $timezone Customer timezone.
 * @return array
 */
function build_kimai_customer_payload( string $name, string $timezone ): array {
	$payload = array(
		'name'     => $name,
		'country'  => KIMAI_NEW_COUNTRY,
		'currency' => KIMAI_NEW_CURRENCY,
		'language' => KIMAI_NEW_LANGUAGE,
		'timezone' => $timezone,
		'visible'  => true,
		'billable' => true,
	);

	return $payload;
}

/**
 * Finds every record with a name, ignoring letter case and outer spaces.
 *
 * @since 1.0.0
 *
 * @param array  $records Records with a name.
 * @param string $name    The name to find.
 * @return array
 */
function records_named( array $records, string $name ): array {
	$matches = array();

	foreach ( $records as $record ) {
		if ( 0 === strcasecmp( trim( $record['name'] ), trim( $name ) ) ) {
			$matches[] = $record;
		}
	}

	return $matches;
}

/**
 * Keeps the records that belong to a parent.
 *
 * @since 1.0.0
 *
 * @param array           $records Kimai records.
 * @param string          $field   The parent field.
 * @param int|string|null $parent  The parent id, or null for none.
 * @return array
 */
function records_belonging( array $records, string $field, $parent ): array {
	$kept = array();

	foreach ( $records as $record ) {
		if ( ( $record[ $field ] ?? null ) === $parent ) {
			$kept[] = $record;
		}
	}

	return $kept;
}

/**
 * Creates a Kimai customer, project or activity and adds it to the known list.
 *
 * @since 1.0.0
 *
 * @param array  $records The known records of this kind.
 * @param string $path    Collection path.
 * @param array  $payload The record to create.
 * @param bool   $execute Whether to write.
 * @return array
 */
function create_kimai_record( array &$records, string $path, array $payload, bool $execute ): array {
	if ( $execute ) {
		$response = kimai_send( 'POST', $path, $payload );

		if ( ! $response['ok'] ) {
			fail( __FUNCTION__, 'Kimai refused ' . $path . ' ' . $payload['name'] . ': ' . $response['body'] );
		}

		$record = array_merge( $payload, array( 'id' => (int) $response['data']['id'] ) );
		out( 'Created in ' . $path . ': ' . $payload['name'] );
	} else {
		// A text id cannot collide with a real one.
		$record = array_merge( $payload, array( 'id' => 'new-' . count( $records ) ) );
		out( 'Would create in ' . $path . ': ' . $payload['name'] );
	}

	$records[] = $record;
	return $record;
}

/**
 * Builds the body for a timesheet from an InvoiceShelf time entry.
 *
 * @since 1.0.0
 *
 * @param array             $entry       An InvoiceShelf time entry.
 * @param DateTimeImmutable $begin       When it begins.
 * @param int               $project_id  Kimai project id.
 * @param int               $activity_id Kimai activity id.
 * @return array
 */
function build_push_payload( array $entry, DateTimeImmutable $begin, int $project_id, int $activity_id ): array {
	$end     = $begin->modify( '+' . $entry['duration_minutes'] . ' minutes' );
	$payload = array(
		'project'     => $project_id,
		'activity'    => $activity_id,
		'begin'       => $begin->format( KIMAI_DATE_FORMAT ),
		'end'         => $end->format( KIMAI_DATE_FORMAT ),
		'description' => $entry['description'] ?? '',
		'billable'    => (bool) $entry['billable'],
		'hourlyRate'  => $entry['rate'] / KIMAI_CENTS_PER_DOLLAR,
		'exported'    => null !== $entry['invoice_id'],
	);

	return $payload;
}

/**
 * Prints a warning when Kimai saved something other than what was sent.
 *
 * @since 1.0.0
 *
 * @param string $label   Describes the entry.
 * @param array  $payload What was sent.
 * @param array  $saved   What Kimai saved.
 * @param int    $minutes The expected duration.
 * @return void
 */
function report_differences( string $label, array $payload, array $saved, int $minutes ): void {
	if ( $minutes * KIMAI_SECONDS_PER_MINUTE !== (int) $saved['duration'] ) {
		out( 'DIFFERENT DURATION (check Kimai rounding): ' . $label );
	}

	foreach ( array( 'billable', 'exported' ) as $field ) {
		if ( (bool) $saved[ $field ] !== $payload[ $field ] ) {
			out( 'DIFFERENT ' . strtoupper( $field ) . ': ' . $label );
		}
	}
}

/**
 * Sends one request to Kimai.
 *
 * @since 1.0.0
 *
 * @param string $method HTTP method.
 * @param string $path   Path after /api, starting with a slash.
 * @param array  $data   Query values for GET, otherwise the JSON body.
 * @return array Whether it worked, the raw body and the decoded body.
 */
function kimai_send( string $method, string $path, array $data = array() ): array {
	$client  = new Client(
		array(
			'http_errors' => false,
			'timeout'     => 60,
		)
	);
	$url     = rtrim( config_get( ENV_KIMAI_URL ), '/' ) . KIMAI_API_PATH . $path;
	$options = array(
		'headers' => array(
			'Authorization' => 'Bearer ' . config_get( ENV_KIMAI_TOKEN ),
			'Accept'        => 'application/json',
		),
	);

	$options[ 'GET' === $method ? 'query' : 'json' ] = $data;

	$response = $client->request( $method, $url, $options );
	$status   = $response->getStatusCode();
	$body     = (string) $response->getBody();
	$decoded  = json_decode( $body, true );
	$result   = array(
		'ok'   => $status >= 200 && $status < 300 && isset( $decoded ),
		'body' => $status . ' ' . $body,
		'data' => $decoded,
	);

	return $result;
}

/**
 * Reads from Kimai, stopping the script when it does not answer properly.
 *
 * @since 1.0.0
 *
 * @param string $path  Path after /api.
 * @param array  $query Query values.
 * @return array
 */
function kimai_read( string $path, array $query = array() ): array {
	$response = kimai_send( 'GET', $path, $query );

	if ( ! $response['ok'] ) {
		fail( __FUNCTION__, 'Kimai answered for ' . $path . ': ' . $response['body'] );
	}

	$records = $response['data'];
	return $records;
}
