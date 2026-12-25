<?php
/**
 * Helpers used by the import steps.
 *
 * @package HarvestInvoiceShelfMigration
 */

/**
 * Picks the invoices to import: not drafts, and inside the --from and --invoice options.
 *
 * @since 1.0.0
 *
 * @param array $invoices All Harvest invoices.
 * @param array $context  The run options.
 * @return array Invoices in issue date order.
 */
function select_invoices( array $invoices, array $context ): array {
	$selected = array();

	foreach ( $invoices as $invoice ) {
		if ( INVOICE_STATE_DRAFT === $invoice['state'] ) {
			continue;
		}
		if ( null !== $context['from'] && $invoice['issue_date'] < $context['from'] ) {
			continue;
		}
		if ( null !== $context['invoice'] && $invoice['number'] !== $context['invoice'] ) {
			continue;
		}
		$selected[] = $invoice;
	}

	usort( $selected, 'compare_invoices' );

	return $selected;
}

/**
 * Orders invoices by issue date, then id.
 *
 * @since 1.0.0
 *
 * @param array $left  A Harvest invoice.
 * @param array $right A Harvest invoice.
 * @return int
 */
function compare_invoices( array $left, array $right ): int {
	$result = array( $left['issue_date'], $left['id'] ) <=> array( $right['issue_date'], $right['id'] );
	return $result;
}

/**
 * Picks the time entries to import.
 *
 * An entry is imported when it was billed on a selected invoice, or when it is
 * unbilled and not older than --from. Running timers are skipped.
 *
 * @since 1.0.0
 *
 * @param array $entries  All Harvest time entries.
 * @param array $invoices The selected invoices.
 * @param array $context  The run options.
 * @return array
 */
function select_entries( array $entries, array $invoices, array $context ): array {
	$invoice_ids = array();
	foreach ( $invoices as $invoice ) {
		$invoice_ids[ $invoice['id'] ] = true;
	}

	$selected = array();

	foreach ( $entries as $entry ) {
		if ( $entry['is_running'] ) {
			continue;
		}

		$invoice_id = $entry['invoice']['id'] ?? null;

		if ( null !== $invoice_id ) {
			if ( isset( $invoice_ids[ $invoice_id ] ) ) {
				$selected[] = $entry;
			}
			continue;
		}

		if ( null === $context['from'] || $entry['spent_date'] >= $context['from'] ) {
			$selected[] = $entry;
		}
	}

	return $selected;
}

/**
 * Groups time entries under the Harvest invoice they were billed on.
 *
 * @since 1.0.0
 *
 * @param array $entries Harvest time entries.
 * @return array Invoice id => entries.
 */
function group_entries_by_invoice( array $entries ): array {
	$grouped = array();

	foreach ( $entries as $entry ) {
		$invoice_id = $entry['invoice']['id'] ?? null;
		if ( null !== $invoice_id ) {
			$grouped[ $invoice_id ][] = $entry;
		}
	}

	return $grouped;
}

/**
 * Looks up the InvoiceShelf id for a Harvest id.
 *
 * A dry run has not created anything yet, so a missing id returns 0 there.
 * A real run stops, because an earlier step has not been run.
 *
 * @since 1.0.0
 *
 * @param array      $state      The saved state.
 * @param string     $section    Which section of the state to look in.
 * @param int|string $harvest_id The Harvest id.
 * @param bool       $execute    Whether this is a real run.
 * @param string     $what       A label for the error message.
 * @return int
 */
function lookup_id( array $state, string $section, $harvest_id, bool $execute, string $what ): int {
	$key = (string) $harvest_id;

	if ( isset( $state[ $section ][ $key ] ) ) {
		$id = (int) $state[ $section ][ $key ];
		return $id;
	}

	if ( $execute ) {
		fail( __FUNCTION__, 'No ' . $what . ' is saved for Harvest id ' . $key . '. Run the earlier step first.' );
	}

	return 0;
}

/**
 * Stops when a client is not in the expected currency.
 *
 * @since 1.0.0
 *
 * @param array $client A Harvest client.
 * @return void
 */
function assert_expected_currency( array $client ): void {
	if ( EXPECTED_CURRENCY !== $client['currency'] ) {
		fail( __FUNCTION__, 'Client "' . $client['name'] . '" is in ' . $client['currency'] . ', not ' . EXPECTED_CURRENCY . '.' );
	}
}

/**
 * Picks the contact to save on a customer.
 *
 * Works back from the client's newest invoice until a message went to one of the
 * client's contacts. When none did, the client's first contact is used.
 *
 * @since 1.0.0
 *
 * @param int   $client_id The Harvest client id.
 * @param array $contacts  The client's contacts.
 * @param array $invoices  All Harvest invoices.
 * @return array|null Null when the client has no contacts.
 */
function choose_invoice_contact( int $client_id, array $contacts, array $invoices ): ?array {
	if ( count( $contacts ) < 2 ) {
		return $contacts[0] ?? null;
	}

	usort( $invoices, 'compare_invoices' );

	foreach ( array_reverse( $invoices ) as $invoice ) {
		if ( $client_id !== $invoice['client']['id'] || INVOICE_STATE_DRAFT === $invoice['state'] ) {
			continue;
		}

		$contact = find_recipient_contact( harvest_get_invoice_messages( $invoice['id'] ), $contacts );

		if ( null !== $contact ) {
			return $contact;
		}
	}

	return $contacts[0];
}

/**
 * Prints client problems: other currencies, and missing contacts.
 *
 * @since 1.0.0
 *
 * @param array $clients  Harvest clients.
 * @param array $contacts Contacts grouped by client id.
 * @return void
 */
function report_clients( array $clients, array $contacts ): void {
	out( '--- Clients: ' . count( $clients ) );

	foreach ( $clients as $client ) {
		if ( EXPECTED_CURRENCY !== $client['currency'] ) {
			out( '  ' . $client['name'] . ' is in ' . $client['currency'] . '.' );
		}
		if ( ! isset( $contacts[ $client['id'] ] ) ) {
			out( '  ' . $client['name'] . ' has no contacts, so no email.' );
		}
	}
}

/**
 * Prints invoice counts and per-invoice warnings.
 *
 * @since 1.0.0
 *
 * @param array $all      Every Harvest invoice.
 * @param array $selected The invoices that would be imported.
 * @return void
 */
function report_invoices( array $all, array $selected ): void {
	$counts = array();
	foreach ( $all as $invoice ) {
		$counts[ $invoice['state'] ] = ( $counts[ $invoice['state'] ] ?? 0 ) + 1;
	}

	out( '--- Invoices in Harvest: ' . count( $all ) . ' (' . json_encode( $counts ) . ')' );
	out( 'Invoices to import: ' . count( $selected ) );

	foreach ( $selected as $invoice ) {
		foreach ( invoice_warnings( $invoice ) as $warning ) {
			out( '  Invoice ' . $invoice['number'] . ' ' . $warning . '.' );
		}
	}
}

/**
 * Prints how many billed time entries will be linked to invoices.
 *
 * @since 1.0.0
 *
 * @param array $invoices The selected invoices.
 * @param array $entries  All Harvest time entries.
 * @return void
 */
function report_billing( array $invoices, array $entries ): void {
	$by_invoice    = group_entries_by_invoice( $entries );
	$entry_count   = 0;
	$invoice_count = 0;

	foreach ( $invoices as $invoice ) {
		if ( ! isset( $by_invoice[ $invoice['id'] ] ) ) {
			continue;
		}

		$entry_count += count( $by_invoice[ $invoice['id'] ] );
		$invoice_count++;
	}

	out( 'Billed time entries to link: ' . $entry_count . ', across ' . $invoice_count . ' invoices.' );
}

/**
 * Records the payments Harvest holds against a partly paid invoice.
 *
 * @since 1.0.0
 *
 * @param array $invoice     The Harvest invoice.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @param int   $invoice_id  The InvoiceShelf invoice id.
 * @return void
 */
function record_partial_payments( array $invoice, int $customer_id, int $invoice_id ): void {
	foreach ( harvest_get_invoice_payments( $invoice['id'] ) as $index => $payment ) {
		$number = $invoice['number'];

		if ( $index > 0 ) {
			$number .= '-' . ( $index + 1 );
		}

		$amount  = dollars_to_cents( $payment['amount'] );
		$payload = build_payment_payload( $number, $payment['paid_date'], $amount, $customer_id, $invoice_id );

		invoiceshelf_create( '/payments', $payload );
		out( 'Recorded payment ' . $number . ' for invoice ' . $invoice['number'] );
	}
}

/**
 * Writes off whatever is unpaid on a closed invoice with a credit note.
 *
 * @since 1.0.0
 *
 * @param array $invoice The Harvest invoice.
 * @param array $record  The saved state for the invoice.
 * @return void
 */
function write_off_unpaid( array $invoice, array $record ): void {
	$total  = dollars_to_cents( $invoice['amount'] );
	$unpaid = dollars_to_cents( $invoice['due_amount'] );
	$items  = array();

	if ( $unpaid < $total ) {
		$items = build_credit_items( $invoice['line_items'], $record['item_ids'], $unpaid );

		// An empty list would credit the whole invoice.
		if ( array() === $items ) {
			out( 'Invoice ' . $invoice['number'] . ': the unpaid amount is too small to credit.' );
			return;
		}
	}

	invoiceshelf_write_off( $record['id'], WRITE_OFF_REASON, $items );
	out( 'Wrote off invoice ' . $invoice['number'] );
}

/**
 * Pulls the new line ids out of a create invoice response.
 *
 * The ids are matched to the lines by position, so the count must agree.
 *
 * @since 1.0.0
 *
 * @param array $response The create invoice response.
 * @param array $payload  The body that was sent.
 * @return array List of invoice item ids, in line order.
 */
function extract_item_ids( array $response, array $payload ): array {
	$items = $response['data']['items'] ?? array();

	if ( count( $items ) !== count( $payload['items'] ) ) {
		fail( __FUNCTION__, 'Sent ' . count( $payload['items'] ) . ' lines but got ' . count( $items ) . ' back for invoice ' . $payload['invoice_number'] . '.' );
	}

	$ids = array();
	foreach ( $items as $item ) {
		$ids[] = (int) $item['id'];
	}

	return $ids;
}

/**
 * Builds the rows for the billing confirm call.
 *
 * Harvest records which invoice billed an entry but not which line, so all of an
 * invoice's entries are filed under one of its lines.
 *
 * @since 1.0.0
 *
 * @param array $invoice The Harvest invoice.
 * @param array $record  The saved state for the invoice.
 * @param array $entries Harvest entries billed on this invoice.
 * @param array $state   The saved state.
 * @return array Empty when no time was billed on the invoice.
 */
function build_confirm_items( array $invoice, array $record, array $entries, array $state ): array {
	if ( array() === $entries ) {
		return array();
	}

	$entry_ids = array();

	foreach ( $entries as $entry ) {
		$entry_ids[] = lookup_id( $state, STATE_ENTRIES, $entry['id'], true, 'time entry' );
	}

	$index = pick_billing_line( $invoice['line_items'] );
	$items = array(
		array(
			'invoice_item_id' => $record['item_ids'][ $index ],
			'entry_ids'       => $entry_ids,
		),
	);

	return $items;
}
