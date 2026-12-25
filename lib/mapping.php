<?php
/**
 * Turns Harvest records into InvoiceShelf request bodies.
 *
 * These functions only transform data. They never call either API.
 *
 * @package HarvestInvoiceShelfMigration
 */

const INVOICE_STATE_DRAFT     = 'draft';
const INVOICE_STATE_OPEN      = 'open';
const INVOICE_STATE_PAID      = 'paid';
const INVOICE_STATE_CLOSED    = 'closed';
const SUBJECT_FIELD_SLUG      = 'CUSTOM_INVOICE_SUBJECT';
const WRITE_OFF_REASON        = 'Written off';
const PROJECT_IDENTIFIER_MAX  = 32;
const EXPECTED_CURRENCY       = 'USD';
const PROJECT_STATUS_ACTIVE   = 'ACTIVE';
const PROJECT_STATUS_ARCHIVED = 'ARCHIVED';

/**
 * Converts a dollar amount to whole cents.
 *
 * @since 1.0.0
 *
 * @param float|int|string $amount Dollars.
 * @return int
 */
function dollars_to_cents( $amount ): int {
	$cents = (int) round( (float) $amount * 100 );
	return $cents;
}

/**
 * Converts hours to whole minutes.
 *
 * @since 1.0.0
 *
 * @param float|int|string $hours Hours.
 * @return int
 */
function hours_to_minutes( $hours ): int {
	$minutes = (int) round( (float) $hours * 60 );
	return $minutes;
}

/**
 * Returns the hours that become a time entry's duration.
 *
 * @since 1.0.0
 *
 * @param array $entry A Harvest time entry.
 * @return float
 */
function entry_hours( array $entry ): float {
	$field = config_get( ENV_HOURS_FIELD, 'rounded_hours' );
	$hours = (float) ( $entry[ $field ] ?? $entry['hours'] );
	return $hours;
}

/**
 * Turns Harvest's plain-text notes into the HTML InvoiceShelf stores.
 *
 * @since 1.0.0
 *
 * @param string|null $notes Plain-text notes.
 * @return string|null Null when there is nothing to store.
 */
function notes_to_html( ?string $notes ): ?string {
	$trimmed = trim( (string) $notes );
	if ( '' === $trimmed ) {
		return null;
	}

	$escaped     = htmlspecialchars( $trimmed, ENT_QUOTES, 'UTF-8' );
	$normalized  = str_replace( "\r\n", "\n", $escaped );
	$with_breaks = nl2br( $normalized, false );
	$html        = '<p>' . $with_breaks . '</p>';

	return $html;
}

/**
 * Groups contacts under their client id.
 *
 * @since 1.0.0
 *
 * @param array $contacts All Harvest contacts.
 * @return array Client id => list of contacts.
 */
function group_contacts_by_client( array $contacts ): array {
	$grouped = array();

	foreach ( $contacts as $contact ) {
		$client_id               = $contact['client']['id'];
		$grouped[ $client_id ][] = $contact;
	}

	return $grouped;
}

/**
 * Finds the client contact who received the latest of an invoice's messages.
 *
 * Recipients who are not one of the client's contacts, such as a copy sent to
 * yourself, are passed over.
 *
 * @since 1.0.0
 *
 * @param array $messages One invoice's messages.
 * @param array $contacts The client's contacts.
 * @return array|null
 */
function find_recipient_contact( array $messages, array $contacts ): ?array {
	usort( $messages, 'compare_messages_newest_first' );

	foreach ( $messages as $message ) {
		foreach ( $message['recipients'] ?? array() as $recipient ) {
			$contact = find_contact_by_email( (string) $recipient['email'], $contacts );

			if ( null !== $contact ) {
				return $contact;
			}
		}
	}

	return null;
}

/**
 * Orders invoice messages from newest to oldest.
 *
 * @since 1.0.0
 *
 * @param array $left  A Harvest invoice message.
 * @param array $right A Harvest invoice message.
 * @return int
 */
function compare_messages_newest_first( array $left, array $right ): int {
	$result = $right['created_at'] <=> $left['created_at'];
	return $result;
}

/**
 * Finds the contact with an email address, ignoring letter case.
 *
 * @since 1.0.0
 *
 * @param string $email    The email address.
 * @param array  $contacts The client's contacts.
 * @return array|null
 */
function find_contact_by_email( string $email, array $contacts ): ?array {
	if ( '' === $email ) {
		return null;
	}

	foreach ( $contacts as $contact ) {
		if ( 0 === strcasecmp( $email, (string) $contact['email'] ) ) {
			return $contact;
		}
	}

	return null;
}

/**
 * Builds the body for a new InvoiceShelf customer.
 *
 * @since 1.0.0
 *
 * @param array      $client  A Harvest client.
 * @param array|null $contact The client's invoice contact, if any.
 * @return array
 */
function build_customer_payload( array $client, ?array $contact ): array {
	$payload = array( 'name' => $client['name'] );

	if ( null !== $contact ) {
		$full_name = trim( $contact['first_name'] . ' ' . $contact['last_name'] );

		if ( '' !== (string) $contact['email'] ) {
			$payload['email'] = $contact['email'];
		}
		if ( '' !== $full_name ) {
			$payload['contact_name'] = $full_name;
		}
		if ( '' !== (string) $contact['phone_office'] ) {
			$payload['phone'] = $contact['phone_office'];
		}
	}

	return $payload;
}

/**
 * Builds the body for a new project.
 *
 * @since 1.0.0
 *
 * @param array $project     A Harvest project.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @return array
 */
function build_project_payload( array $project, int $customer_id ): array {
	$payload = array(
		'name'        => $project['name'],
		'customer_id' => $customer_id,
		'status'      => $project['is_active'] ? PROJECT_STATUS_ACTIVE : PROJECT_STATUS_ARCHIVED,
	);

	if ( '' !== (string) ( $project['code'] ?? '' ) ) {
		$payload['identifier'] = substr( $project['code'], 0, PROJECT_IDENTIFIER_MAX );
	}
	if ( null !== ( $project['hourly_rate'] ?? null ) ) {
		$payload['default_rate'] = dollars_to_cents( $project['hourly_rate'] );
	}
	if ( '' !== (string) ( $project['colour'] ?? '' ) ) {
		$payload['colour'] = strtolower( $project['colour'] );
	}

	return $payload;
}

/**
 * Builds the body for a new task.
 *
 * @since 1.0.0
 *
 * @param array $entry       A Harvest time entry that uses the task.
 * @param int   $project_id  The InvoiceShelf project id.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @param int   $status_id   The InvoiceShelf task status id.
 * @return array
 */
function build_task_payload( array $entry, int $project_id, int $customer_id, int $status_id ): array {
	$payload = array(
		'name'           => $entry['task']['name'],
		'project_id'     => $project_id,
		'customer_id'    => $customer_id,
		'task_status_id' => $status_id,
		'billable'       => (bool) $entry['task_assignment']['billable'],
	);

	return $payload;
}

/**
 * Builds the body for a new time entry.
 *
 * @since 1.0.0
 *
 * @param array $entry   A Harvest time entry.
 * @param int   $task_id The InvoiceShelf task id.
 * @return array
 */
function build_time_entry_payload( array $entry, int $task_id ): array {
	$hours       = entry_hours( $entry );
	$description = $entry['notes'];

	// InvoiceShelf refuses negative time, so an adjustment is kept as a note.
	if ( $hours < 0 ) {
		$adjustment  = 'Harvest adjustment: ' . $hours . ' hours';
		$description = trim( $adjustment . "\n" . $description );
		$hours       = 0;
	}

	$payload = array(
		'task_id'          => $task_id,
		'started_at'       => $entry['spent_date'],
		'duration_minutes' => hours_to_minutes( $hours ),
		'description'      => $description,
		'billable'         => (bool) $entry['billable'],
	);

	if ( null !== $entry['billable_rate'] ) {
		$payload['rate'] = dollars_to_cents( $entry['billable_rate'] );
	}

	return $payload;
}

/**
 * Names an invoice line. InvoiceShelf requires a name, so a line without a
 * description takes the invoice subject, or failing that the line's kind.
 *
 * @since 1.0.0
 *
 * @param array $line    A Harvest invoice line.
 * @param array $invoice The Harvest invoice.
 * @return string
 */
function line_name( array $line, array $invoice ): string {
	if ( '' !== trim( (string) $line['description'] ) ) {
		return $line['description'];
	}

	if ( '' !== trim( (string) $invoice['subject'] ) ) {
		return $invoice['subject'];
	}

	return $line['kind'];
}

/**
 * Builds the body for a new invoice.
 *
 * Credit lines keep their negative price. InvoiceShelf recalculates the totals,
 * so the totals sent here only need to be present.
 *
 * @since 1.0.0
 *
 * @param array $invoice     A Harvest invoice with its line items.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @return array
 */
function build_invoice_payload( array $invoice, int $customer_id ): array {
	$items = array();

	foreach ( $invoice['line_items'] as $line ) {
		$items[] = array(
			'name'          => line_name( $line, $invoice ),
			'quantity'      => (float) $line['quantity'],
			'price'         => dollars_to_cents( $line['unit_price'] ),
			'discount_type' => 'fixed',
			'discount'      => 0,
			'discount_val'  => 0,
			'tax'           => 0,
		);
	}

	$total = dollars_to_cents( $invoice['amount'] );

	$payload = array(
		'invoice_date'  => $invoice['issue_date'],
		'due_date'      => $invoice['due_date'],
		'customer_id'   => $customer_id,
		'invoice_number' => $invoice['number'],
		'exchange_rate' => 1,
		'discount'      => 0,
		'discount_val'  => 0,
		'sub_total'     => $total,
		'total'         => $total,
		'tax'           => 0,
		'template_name' => config_get( ENV_TEMPLATE_NAME, 'invoice1' ),
		'notes'         => notes_to_html( $invoice['notes'] ),
		'customFields'  => array(
			array(
				'slug'  => SUBJECT_FIELD_SLUG,
				'value' => (string) $invoice['subject'],
			),
		),
		'items'         => $items,
	);

	return $payload;
}

/**
 * Builds the body for a payment against one invoice.
 *
 * @since 1.0.0
 *
 * @param string $number      The payment number.
 * @param string $date        The date paid, as YYYY-MM-DD.
 * @param int    $amount      The amount in cents.
 * @param int    $customer_id The InvoiceShelf customer id.
 * @param int    $invoice_id  The InvoiceShelf invoice id.
 * @return array
 */
function build_payment_payload( string $number, string $date, int $amount, int $customer_id, int $invoice_id ): array {
	$payload = array(
		'payment_date'   => $date,
		'customer_id'    => $customer_id,
		'amount'         => $amount,
		'exchange_rate'  => 1,
		'payment_number' => $number,
		'allocations'    => array(
			array(
				'invoice_id' => $invoice_id,
				'amount'     => $amount,
			),
		),
	);

	return $payload;
}

/**
 * Works out which line quantities to credit to write off part of an invoice.
 *
 * InvoiceShelf credits quantities to two decimals, not amounts, and refuses a
 * credit larger than the unpaid balance. So the credit is rounded down and may
 * leave a few cents unpaid.
 *
 * @since 1.0.0
 *
 * @param array $lines    The Harvest invoice lines.
 * @param array $item_ids The InvoiceShelf line ids, in the same order.
 * @param int   $unpaid   The unpaid amount in cents.
 * @return array Rows of id and quantity.
 */
function build_credit_items( array $lines, array $item_ids, int $unpaid ): array {
	$items     = array();
	$remaining = $unpaid;

	foreach ( $lines as $index => $line ) {
		$price = dollars_to_cents( $line['unit_price'] );

		if ( $price <= 0 ) {
			continue;
		}

		$line_hundredths   = (int) round( (float) $line['quantity'] * 100 );
		$wanted_hundredths = intdiv( $remaining * 100, $price );
		$hundredths        = min( $line_hundredths, $wanted_hundredths );

		if ( $hundredths <= 0 ) {
			continue;
		}

		$items[]    = array(
			'id'       => $item_ids[ $index ],
			'quantity' => $hundredths / 100,
		);
		$remaining -= (int) round( $price * $hundredths / 100 );
	}

	return $items;
}

/**
 * Lists things in a Harvest invoice that this import does not carry over.
 *
 * @since 1.0.0
 *
 * @param array $invoice A Harvest invoice.
 * @return array List of warning strings.
 */
function invoice_warnings( array $invoice ): array {
	$warnings = array();

	if ( 0.0 !== (float) $invoice['tax_amount'] || 0.0 !== (float) $invoice['tax2_amount'] ) {
		$warnings[] = 'has tax, which is not imported';
	}
	if ( 0.0 !== (float) $invoice['discount_amount'] ) {
		$warnings[] = 'has a discount, which is not imported';
	}
	if ( EXPECTED_CURRENCY !== $invoice['currency'] ) {
		$warnings[] = 'is in ' . $invoice['currency'];
	}

	$line_total = 0;
	foreach ( $invoice['line_items'] as $line ) {
		$line_total += dollars_to_cents( $line['unit_price'] * $line['quantity'] );
	}
	if ( $line_total !== dollars_to_cents( $invoice['amount'] ) ) {
		$warnings[] = 'lines add up to ' . $line_total . ' cents but Harvest says ' . dollars_to_cents( $invoice['amount'] );
	}

	return $warnings;
}

/**
 * Groups time entries by project and task.
 *
 * @since 1.0.0
 *
 * @param array $entries Harvest time entries.
 * @return array Key "projectId:taskId" => task name and entries.
 */
function group_entries_by_project_task( array $entries ): array {
	$groups = array();

	foreach ( $entries as $entry ) {
		$key = task_key( $entry );

		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array(
				'task_name' => $entry['task']['name'],
				'entries'   => array(),
			);
		}

		$groups[ $key ]['entries'][] = $entry;
	}

	return $groups;
}

/**
 * Returns the key that identifies a project and task pair.
 *
 * @since 1.0.0
 *
 * @param array $entry A Harvest time entry.
 * @return string
 */
function task_key( array $entry ): string {
	$key = $entry['project']['id'] . ':' . $entry['task']['id'];
	return $key;
}

/**
 * Picks the invoice line that an invoice's time entries are filed under: the
 * first line that charges money, so credits are avoided.
 *
 * @since 1.0.0
 *
 * @param array $lines The Harvest invoice lines.
 * @return int The position of the line.
 */
function pick_billing_line( array $lines ): int {
	foreach ( $lines as $index => $line ) {
		if ( (float) $line['quantity'] * (float) $line['unit_price'] > 0 ) {
			return $index;
		}
	}

	return 0;
}
