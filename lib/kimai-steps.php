<?php
/**
 * Copies Kimai time into InvoiceShelf.
 *
 * Customers, projects and tasks are matched by name. Any that InvoiceShelf is
 * missing are created.
 *
 * @package HarvestInvoiceShelfMigration
 */

const KIMAI_DATE_LENGTH = 10; // The length of YYYY-MM-DD.

const KIMAI_USER_RATE_PREFERENCE = 'hourly_rate';
const KIMAI_VISIBILITY_VISIBLE   = 1;

/**
 * Creates InvoiceShelf time entries from Kimai timesheets.
 *
 * Only a timesheet that has not been copied before is added. A copy that was
 * edited or deleted in InvoiceShelf is never brought back or overwritten, and
 * later changes in Kimai are ignored. Timesheets without an end are skipped. The
 * module's rounding increment must be 1 minute while this runs.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_kimai( array $context ): void {
	$from       = $context['from'] ?? KIMAI_START_DATE;
	$to         = $context['to'];
	$state      = state_load();
	$timesheets = kimai_get_timesheets( $from, $to );
	$records    = array(
		'customers' => invoiceshelf_get_all( '/customers' ),
		'projects'  => invoiceshelf_get_all( '/tasks-projects/projects' ),
		'tasks'     => invoiceshelf_get_all( '/tasks-projects/tasks' ),
	);
	$status_id  = invoiceshelf_find_task_status( IMPORTED_TASK_STATUS );
	$created    = 0;
	$minutes    = 0;

	create_missing_kimai_projects( $records, $context['execute'] );

	foreach ( $timesheets as $timesheet ) {
		$key = (string) $timesheet['id'];

		if ( isset( $state[ STATE_KIMAI ][ $key ] ) || empty( $timesheet['end'] ) ) {
			continue;
		}

		$label = describe_timesheet( $timesheet );
		$task  = find_or_create_task( $records, $timesheet, $status_id, $context['execute'] );

		if ( null === $task ) {
			out( 'SKIPPED, more than one match for a name in InvoiceShelf: ' . $label );
			continue;
		}

		$created++;
		$minutes += (int) round( $timesheet['duration'] / 60 );

		if ( ! $context['execute'] ) {
			out( 'Would create: ' . $label );
			continue;
		}

		$payload                      = build_kimai_entry_payload( $timesheet, (int) $task['id'] );
		$response                     = invoiceshelf_create( '/tasks-projects/time-entries', $payload );
		$state[ STATE_KIMAI ][ $key ] = response_id( $response );
		state_save( $state );
		out( 'Created: ' . $label );
	}

	$verb = $context['execute'] ? 'Created ' : 'Would create ';
	out( $verb . $created . ' time entries, ' . intdiv( $minutes, 60 ) . 'h ' . ( $minutes % 60 ) . 'min.' );
}

/**
 * Finds the InvoiceShelf task for a timesheet, creating the customer, project
 * and task that are missing.
 *
 * In a dry run nothing is created. A made-up negative id stands in for each
 * missing record, so it is only announced once.
 *
 * @since 1.0.0
 *
 * @param array $records   InvoiceShelf customers, projects and tasks, which grow as records are created.
 * @param array $timesheet A Kimai timesheet.
 * @param int   $status_id The InvoiceShelf task status id for new tasks.
 * @param bool  $execute   Whether to write.
 * @return array|null Null when a name matches more than one record.
 */
function find_or_create_task( array &$records, array $timesheet, int $status_id, bool $execute ): ?array {
	$customer = find_or_create_customer( $records, $timesheet['project']['customer'], $execute );

	if ( null === $customer ) {
		return null;
	}

	$project = find_or_create_project( $records, $timesheet['project'], $customer, $execute );

	if ( null === $project ) {
		return null;
	}

	$tasks = records_named( filter_by( $records['tasks'], 'project_id', (int) $project['id'] ), $timesheet['activity']['name'] );

	if ( count( $tasks ) > 1 ) {
		return null;
	}

	if ( array() === $tasks ) {
		$task_payload = build_kimai_task_payload( $timesheet, (int) $project['id'], (int) $customer['id'], $status_id );
		$task         = create_shelf_record( $records['tasks'], '/tasks-projects/tasks', $task_payload, $execute );
	} else {
		$task = $tasks[0];
	}

	return $task;
}

/**
 * Creates every visible Kimai project that InvoiceShelf does not have yet.
 *
 * A project is created whether or not it has time, so it can be invoiced from an
 * estimate. Its customer is created too when that is missing. Hidden customers
 * and projects are left out. Tasks are created later, when time arrives.
 *
 * @since 1.0.0
 *
 * @param array $records InvoiceShelf customers, projects and tasks, which grow as records are created.
 * @param bool  $execute Whether to write.
 * @return void
 */
function create_missing_kimai_projects( array &$records, bool $execute ): void {
	$visible_filter  = array( 'visible' => KIMAI_VISIBILITY_VISIBLE );
	$kimai_customers = array_column( kimai_read( KIMAI_CUSTOMERS_PATH, $visible_filter ), null, 'id' );
	$kimai_projects  = kimai_read( KIMAI_PROJECTS_PATH, array_merge( $visible_filter, array( 'ignoreDates' => 1 ) ) );

	foreach ( $kimai_projects as $kimai_project ) {
		$kimai_customer = $kimai_customers[ (int) $kimai_project['customer'] ] ?? null;

		if ( null === $kimai_customer ) {
			continue;
		}

		$customers = records_named( $records['customers'], $kimai_customer['name'] );

		if ( count( $customers ) > 1 ) {
			out( 'SKIPPED, more than one customer named "' . $kimai_customer['name'] . '" in InvoiceShelf.' );
			continue;
		}

		if ( array() !== $customers ) {
			$existing = records_named( filter_by( $records['projects'], 'customer_id', (int) $customers[0]['id'] ), $kimai_project['name'] );

			if ( array() !== $existing ) {
				continue;
			}
		}

		$customer = find_or_create_customer( $records, $kimai_customer, $execute );

		if ( null !== $customer ) {
			find_or_create_project( $records, $kimai_project, $customer, $execute );
		}
	}
}

/**
 * Finds the InvoiceShelf customer for a Kimai customer, creating it when missing.
 *
 * @since 1.0.0
 *
 * @param array $records        InvoiceShelf customers, projects and tasks.
 * @param array $kimai_customer A Kimai customer.
 * @param bool  $execute        Whether to write.
 * @return array|null Null when the name matches more than one customer.
 */
function find_or_create_customer( array &$records, array $kimai_customer, bool $execute ): ?array {
	$customers = records_named( $records['customers'], $kimai_customer['name'] );

	if ( count( $customers ) > 1 ) {
		return null;
	}

	if ( array() !== $customers ) {
		return $customers[0];
	}

	assert_expected_currency( $kimai_customer );

	// Kimai's customer list leaves out the email, so the full record is read.
	$full_customer = kimai_read( KIMAI_CUSTOMERS_PATH . '/' . (int) $kimai_customer['id'] );
	$payload       = build_customer_payload( $kimai_customer, null );

	// Without a currency, InvoiceShelf asks for an exchange rate on every invoice.
	$payload['currency_id'] = find_customer_currency_id( $full_customer );

	if ( '' !== (string) ( $full_customer['email'] ?? '' ) ) {
		$payload['email'] = $full_customer['email'];
	}
	if ( '' !== (string) ( $full_customer['phone'] ?? '' ) ) {
		$payload['phone'] = $full_customer['phone'];
	}

	$customer = create_shelf_record( $records['customers'], '/customers', $payload, $execute );

	return $customer;
}

/**
 * Picks the InvoiceShelf currency for a new customer.
 *
 * The currency on the Kimai customer is used when InvoiceShelf has it. Otherwise
 * the company-wide currency is used.
 *
 * @since 1.0.0
 *
 * @param array $kimai_customer The full Kimai customer record.
 * @return int The InvoiceShelf currency id.
 */
function find_customer_currency_id( array $kimai_customer ): int {
	$code        = (string) ( $kimai_customer['currency'] ?? '' );
	$currency_id = '' !== $code ? find_invoiceshelf_currency_id( $code ) : null;

	if ( null === $currency_id ) {
		$currency_id = find_company_currency_id();
	}

	return $currency_id;
}

/**
 * Finds InvoiceShelf's id for a currency code.
 *
 * @since 1.0.0
 *
 * @param string $code The currency code, such as USD.
 * @return int|null Null when InvoiceShelf has no currency with that code.
 */
function find_invoiceshelf_currency_id( string $code ): ?int {
	$response   = invoiceshelf_request( 'GET', '/currencies' );
	$currencies = $response['data'] ?? $response;

	foreach ( $currencies as $currency ) {
		if ( 0 === strcasecmp( (string) ( $currency['code'] ?? '' ), $code ) ) {
			return (int) $currency['id'];
		}
	}

	return null;
}

/**
 * Reads the company-wide currency setting from InvoiceShelf.
 *
 * Stops when the setting cannot be read, so a customer is never created with no
 * currency.
 *
 * @since 1.0.0
 *
 * @param void
 * @return int The InvoiceShelf currency id.
 */
function find_company_currency_id(): int {
	$query    = http_build_query( array( 'settings' => array( 'currency' ) ) );
	$response = invoiceshelf_request( 'GET', '/company/settings?' . $query );

	if ( empty( $response['currency'] ) ) {
		fail( __FUNCTION__, 'InvoiceShelf did not return the company currency setting.' );
	}

	$currency_id = (int) $response['currency'];
	return $currency_id;
}

/**
 * Finds the InvoiceShelf project for a Kimai project, creating it when missing.
 *
 * A new project carries the Kimai number, color and default rate.
 *
 * @since 1.0.0
 *
 * @param array $records        InvoiceShelf customers, projects and tasks.
 * @param array $kimai_project  A Kimai project.
 * @param array $customer       The InvoiceShelf customer it belongs to.
 * @param bool  $execute        Whether to write.
 * @return array|null Null when the name matches more than one project.
 */
function find_or_create_project( array &$records, array $kimai_project, array $customer, bool $execute ): ?array {
	$projects = records_named( filter_by( $records['projects'], 'customer_id', (int) $customer['id'] ), $kimai_project['name'] );

	if ( count( $projects ) > 1 ) {
		return null;
	}

	if ( array() !== $projects ) {
		return $projects[0];
	}

	$project_payload = build_project_payload(
		array(
			'name'        => $kimai_project['name'],
			'code'        => $kimai_project['number'] ?? '',
			'colour'      => $kimai_project['color'] ?? '',
			'hourly_rate' => kimai_default_hourly_rate( $kimai_project ),
			'is_active'   => true,
		),
		(int) $customer['id']
	);
	$project         = create_shelf_record( $records['projects'], '/tasks-projects/projects', $project_payload, $execute );

	return $project;
}

/**
 * Creates a customer, project or task in InvoiceShelf and adds it to the known
 * records.
 *
 * @since 1.0.0
 *
 * @param array  $known   The known records of this kind.
 * @param string $path    Collection path.
 * @param array  $payload The record to create.
 * @param bool   $execute Whether to write.
 * @return array The new record, with its id.
 */
function create_shelf_record( array &$known, string $path, array $payload, bool $execute ): array {
	if ( $execute ) {
		$id = response_id( invoiceshelf_create( $path, $payload ) );
		out( 'Created in ' . $path . ': ' . $payload['name'] );
	} else {
		$id = -( count( $known ) + 1 );
		out( 'Would create in ' . $path . ': ' . $payload['name'] );
	}

	$record  = array_merge( $payload, array( 'id' => $id ) );
	$known[] = $record;
	return $record;
}

/**
 * Keeps the records whose field has a value.
 *
 * @since 1.0.0
 *
 * @param array  $records Records to filter.
 * @param string $field   The field name.
 * @param int    $value   The value to keep.
 * @return array
 */
function filter_by( array $records, string $field, int $value ): array {
	$kept = array();

	foreach ( $records as $record ) {
		if ( (int) ( $record[ $field ] ?? 0 ) === $value ) {
			$kept[] = $record;
		}
	}

	return $kept;
}

/**
 * Describes a timesheet in one line.
 *
 * @since 1.0.0
 *
 * @param array $timesheet A Kimai timesheet.
 * @return string
 */
function describe_timesheet( array $timesheet ): string {
	$parts = array(
		substr( $timesheet['begin'], 0, 10 ),
		$timesheet['project']['customer']['name'],
		$timesheet['project']['name'],
		$timesheet['activity']['name'],
		round( $timesheet['duration'] / 3600, 2 ) . ' h',
	);

	$line = implode( ' | ', $parts );
	return $line;
}

/**
 * Finds the hourly rate Kimai would use for a project's time.
 *
 * Kimai looks at the project's rate, then the customer's, then the user's own
 * hourly rate. A project that has none of them gets null.
 *
 * @since 1.0.0
 *
 * @param array $project A Kimai project, as it comes with a timesheet.
 * @return float|null Dollars an hour.
 */
function kimai_default_hourly_rate( array $project ): ?float {
	$user        = kimai_read( KIMAI_ME_PATH );
	$user_id     = (int) $user['id'];
	$customer    = $project['customer'];
	$customer_id = is_array( $customer ) ? (int) $customer['id'] : (int) $customer;

	$project_rates  = kimai_read( KIMAI_PROJECTS_PATH . '/' . (int) $project['id'] . '/rates' );
	$customer_rates = kimai_read( KIMAI_CUSTOMERS_PATH . '/' . $customer_id . '/rates' );

	$rate = pick_kimai_rate( $project_rates, $user_id );

	if ( null === $rate ) {
		$rate = pick_kimai_rate( $customer_rates, $user_id );
	}

	if ( null === $rate ) {
		foreach ( $user['preferences'] as $preference ) {
			if ( KIMAI_USER_RATE_PREFERENCE === $preference['name'] && (float) $preference['value'] > 0 ) {
				$rate = (float) $preference['value'];
			}
		}
	}

	return $rate;
}

/**
 * Picks the hourly rate that applies to the user from a Kimai record's rates.
 *
 * A rate set for the user wins over one set for everyone. Fixed prices are
 * skipped, because a default rate is per hour.
 *
 * @since 1.0.0
 *
 * @param array $rates   The rows Kimai lists for a project or customer.
 * @param int   $user_id The Kimai user id.
 * @return float|null Dollars an hour.
 */
function pick_kimai_rate( array $rates, int $user_id ): ?float {
	$for_everyone = null;
	$for_user     = null;

	foreach ( $rates as $row ) {
		if ( ! empty( $row['isFixed'] ) || (float) $row['rate'] <= 0 ) {
			continue;
		}

		if ( null === $row['user'] ) {
			$for_everyone = (float) $row['rate'];
		} elseif ( $user_id === (int) $row['user']['id'] ) {
			$for_user = (float) $row['rate'];
		}
	}

	$rate = $for_user ?? $for_everyone;

	return $rate;
}

/**
 * Builds the body for a task that Kimai has and InvoiceShelf does not.
 *
 * @since 1.0.0
 *
 * @param array $timesheet   A Kimai timesheet that uses the activity.
 * @param int   $project_id  The InvoiceShelf project id.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @param int   $status_id   The InvoiceShelf task status id.
 * @return array
 */
function build_kimai_task_payload( array $timesheet, int $project_id, int $customer_id, int $status_id ): array {
	$payload = array(
		'name'           => $timesheet['activity']['name'],
		'project_id'     => $project_id,
		'customer_id'    => $customer_id,
		'task_status_id' => $status_id,
		'billable'       => (bool) $timesheet['billable'],
	);

	return $payload;
}

/**
 * Builds the body for a time entry from a Kimai timesheet.
 *
 * Only the date and the duration are sent. Kimai's clock times are left out,
 * because they are not real when time is entered as a duration.
 *
 * @since 1.0.0
 *
 * @param array $timesheet A Kimai timesheet.
 * @param int   $task_id   The InvoiceShelf task id.
 * @return array
 */
function build_kimai_entry_payload( array $timesheet, int $task_id ): array {
	$payload = array(
		'task_id'          => $task_id,
		'started_at'       => substr( $timesheet['begin'], 0, KIMAI_DATE_LENGTH ),
		'duration_minutes' => (int) round( $timesheet['duration'] / 60 ),
		'description'      => $timesheet['description'] ?? null,
		'billable'         => (bool) $timesheet['billable'],
	);

	// Kimai's rate is the entry's total, so the hourly rate is worked back from it.
	if ( $timesheet['duration'] > 0 ) {
		$hourly          = $timesheet['rate'] / ( $timesheet['duration'] / 3600 );
		$payload['rate'] = dollars_to_cents( $hourly );
	}

	return $payload;
}
