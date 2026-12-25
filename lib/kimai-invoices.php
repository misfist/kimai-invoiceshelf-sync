<?php
/**
 * Prepares InvoiceShelf invoices for loading into Kimai.
 *
 * Kimai's API cannot create invoices, so this writes a SQL file and downloads the
 * PDFs. Loading them into Kimai is done by hand on the server.
 *
 * @package HarvestInvoiceShelfMigration
 */

use GuzzleHttp\Client;

const KIMAI_INVOICE_FOLDER      = 'kimai-invoices';
const KIMAI_INVOICE_SQL_FILE    = 'invoices.sql';
const KIMAI_INVOICE_PDF_FOLDER  = 'pdf';
const KIMAI_INVOICE_FILE_PREFIX = 'invoiceshelf-';
const KIMAI_INVOICE_TIME        = '12:00:00';
const KIMAI_INVOICE_MAX_DUE     = 999;
const KIMAI_STATUS_NEW          = 'new';
const KIMAI_STATUS_PENDING      = 'pending';
const KIMAI_STATUS_PAID         = 'paid';
const KIMAI_STATUS_CANCELED     = 'canceled';
const SHELF_TYPE_CREDIT_NOTE    = 'CREDIT_NOTE';
const SHELF_STATUS_DRAFT        = 'DRAFT';
const SHELF_PAID                = 'PAID';
const SHELF_SUBJECT_FIELD       = 'CUSTOM_INVOICE_SUBJECT';
const PDF_SIGNATURE             = '%PDF';

/**
 * Lists the invoices to add to Kimai. With --execute, also downloads their PDFs
 * and writes the SQL file, creating any customer Kimai is missing.
 *
 * Credit notes are not added as invoices. They are noted on the invoice they
 * credit, and a fully credited invoice is marked as canceled.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_kimai_invoices( array $context ): void {
	$me        = kimai_read( KIMAI_ME_PATH );
	$customers = kimai_read( KIMAI_CUSTOMERS_PATH, array( 'visible' => KIMAI_VISIBILITY_ALL ) );
	$names     = array_column( invoiceshelf_get_all( '/customers' ), 'name', 'id' );
	$all       = invoiceshelf_get_all( '/invoices' );
	$credits   = group_credit_notes( $all );
	$paid_on   = find_payment_dates( invoiceshelf_get_all( '/payments' ) );
	$folder    = MIGRATION_ROOT . '/' . KIMAI_INVOICE_FOLDER;
	$statement = array();
	$counts    = array();
	$failed    = array();

	if ( $context['execute'] && ! is_dir( $folder . '/' . KIMAI_INVOICE_PDF_FOLDER ) ) {
		mkdir( $folder . '/' . KIMAI_INVOICE_PDF_FOLDER, 0775, true );
	}

	usort( $all, 'compare_invoice_dates' );

	foreach ( $all as $invoice ) {
		if ( SHELF_TYPE_CREDIT_NOTE === $invoice['type'] ) {
			continue;
		}

		$number  = $invoice['invoice_number'];
		$name    = $names[ $invoice['customer_id'] ] ?? '';
		$matches = records_named( $customers, $name );

		if ( '' === $name || count( $matches ) > 1 ) {
			$failed[] = $number . ' | no single customer for "' . $name . '"';
			continue;
		}

		$customer = $matches[0] ?? create_kimai_record( $customers, KIMAI_CUSTOMERS_PATH, build_kimai_customer_payload( $name, $me['timezone'] ), $context['execute'] );
		$record   = build_kimai_invoice( $invoice, $credits[ $invoice['id'] ] ?? array(), $paid_on[ $invoice['id'] ] ?? null );
		$line     = $number . ' | ' . $invoice['invoice_date'] . ' | ' . $name . ' | ' . number_format( $record['total'], 2 ) . ' | ' . $record['status'] . ' | paid ' . ( $record['payment_date'] ?? '-' );

		$counts[ $record['status'] ] = ( $counts[ $record['status'] ] ?? 0 ) + 1;

		if ( ! $context['execute'] ) {
			out( 'Would add: ' . $line );
			continue;
		}

		$path = $folder . '/' . KIMAI_INVOICE_PDF_FOLDER . '/' . $record['invoice_filename'];

		if ( ! file_exists( $path ) && ! download_invoice_pdf( $invoice['invoice_pdf_url'], $path ) ) {
			$failed[] = $number . ' | the PDF could not be downloaded';
			continue;
		}

		$record['customer_id'] = (int) $customer['id'];
		$record['user_id']     = (int) $me['id'];
		$record['timezone']    = $me['timezone'];
		$statement[]           = build_insert_statement( $record );
		out( 'Prepared: ' . $line );
	}

	if ( $context['execute'] ) {
		write_invoice_sql( $folder . '/' . KIMAI_INVOICE_SQL_FILE, $statement );
		out( 'Written to ' . $folder );
	}

	foreach ( $counts as $status => $count ) {
		out( $status . ': ' . $count );
	}

	out( 'Left out: ' . count( $failed ) . '.' );

	foreach ( $failed as $line ) {
		out( '  ' . $line );
	}
}

/**
 * Orders invoices by date, then id.
 *
 * @since 1.0.0
 *
 * @param array $left  An invoice.
 * @param array $right An invoice.
 * @return int
 */
function compare_invoice_dates( array $left, array $right ): int {
	$order = array( $left['invoice_date'], $left['id'] ) <=> array( $right['invoice_date'], $right['id'] );
	return $order;
}

/**
 * Groups credit notes by the invoice they credit.
 *
 * @since 1.0.0
 *
 * @param array $invoices All InvoiceShelf documents.
 * @return array Invoice id => its credit notes.
 */
function group_credit_notes( array $invoices ): array {
	$groups = array();

	foreach ( $invoices as $invoice ) {
		if ( SHELF_TYPE_CREDIT_NOTE === $invoice['type'] ) {
			$groups[ $invoice['related_invoice_id'] ][] = $invoice;
		}
	}

	return $groups;
}

/**
 * Finds the date of the latest payment on each invoice.
 *
 * @since 1.0.0
 *
 * @param array $payments InvoiceShelf payments.
 * @return array Invoice id => YYYY-MM-DD.
 */
function find_payment_dates( array $payments ): array {
	$dates = array();

	foreach ( $payments as $payment ) {
		$date = substr( $payment['payment_date'], 0, 10 );

		foreach ( $payment['allocations'] ?? array() as $allocation ) {
			$invoice_id = $allocation['invoice_id'];

			if ( $date > ( $dates[ $invoice_id ] ?? '' ) ) {
				$dates[ $invoice_id ] = $date;
			}
		}
	}

	return $dates;
}

/**
 * Builds the Kimai invoice columns that come from InvoiceShelf.
 *
 * @since 1.0.0
 *
 * @param array       $invoice An InvoiceShelf invoice.
 * @param array       $credits Its credit notes.
 * @param string|null $paid_on The latest payment date.
 * @return array Column => value.
 */
function build_kimai_invoice( array $invoice, array $credits, ?string $paid_on ): array {
	$date     = substr( $invoice['invoice_date'], 0, 10 );
	$due      = substr( $invoice['due_date'] ?? $date, 0, 10 );
	$due_days = (int) ( new DateTimeImmutable( $date ) )->diff( new DateTimeImmutable( $due ) )->format( '%r%a' );
	$net      = $invoice['total'] - $invoice['tax'];
	$credited = 0;
	$comment  = array();
	$subject  = find_invoice_subject( $invoice );

	if ( '' !== $subject ) {
		$comment[] = $subject;
	}

	foreach ( $credits as $credit ) {
		$amount    = abs( $credit['total'] );
		$credited += $amount;
		$comment[] = 'Credit note ' . $credit['invoice_number'] . ': ' . number_format( $amount / KIMAI_CENTS_PER_DOLLAR, 2 );
	}

	if ( $credited > 0 && $credited >= $invoice['total'] ) {
		$status = KIMAI_STATUS_CANCELED;
	} elseif ( SHELF_PAID === $invoice['paid_status'] ) {
		$status = KIMAI_STATUS_PAID;
	} elseif ( SHELF_STATUS_DRAFT === $invoice['status'] ) {
		$status = KIMAI_STATUS_NEW;
	} else {
		$status = KIMAI_STATUS_PENDING;
	}

	$record = array(
		'invoice_number'   => $invoice['invoice_number'],
		'comment'          => implode( "\n", $comment ),
		'created_at'       => $date . ' ' . KIMAI_INVOICE_TIME,
		'total'            => $invoice['total'] / KIMAI_CENTS_PER_DOLLAR,
		'tax'              => $invoice['tax'] / KIMAI_CENTS_PER_DOLLAR,
		'currency'         => $invoice['currency']['code'] ?? KIMAI_NEW_CURRENCY,
		'due_days'         => min( KIMAI_INVOICE_MAX_DUE, max( 0, $due_days ) ),
		'vat'              => $net > 0 ? round( $invoice['tax'] / $net * 100, 2 ) : 0,
		'status'           => $status,
		'invoice_filename' => KIMAI_INVOICE_FILE_PREFIX . preg_replace( '/[^A-Za-z0-9_-]+/', '-', $invoice['invoice_number'] ) . '.pdf',
		'payment_date'     => KIMAI_STATUS_PAID === $status ? $paid_on : null,
	);

	return $record;
}

/**
 * Reads the invoice's subject custom field.
 *
 * @since 1.0.0
 *
 * @param array $invoice An InvoiceShelf invoice.
 * @return string Empty when there is none.
 */
function find_invoice_subject( array $invoice ): string {
	$subject = '';

	foreach ( $invoice['fields'] ?? array() as $field ) {
		if ( SHELF_SUBJECT_FIELD === ( $field['custom_field']['slug'] ?? '' ) ) {
			$subject = trim( (string) ( $field['string_answer'] ?? '' ) );
		}
	}

	return $subject;
}

/**
 * Downloads one invoice PDF.
 *
 * @since 1.0.0
 *
 * @param string $url  The PDF address.
 * @param string $path Where to save it.
 * @return bool Whether a PDF was saved.
 */
function download_invoice_pdf( string $url, string $path ): bool {
	$client  = new Client(
		array(
			'http_errors' => false,
			'timeout'     => 120,
		)
	);
	$headers = array(
		'Authorization' => 'Bearer ' . config_get( ENV_INVOICESHELF_TOKEN ),
		'company'       => config_get( ENV_INVOICESHELF_COMPANY, '' ),
	);

	for ( $attempt = 1; $attempt <= INVOICESHELF_MAX_RETRIES; $attempt++ ) {
		$response = $client->request( 'GET', $url, array( 'headers' => array_filter( $headers ) ) );

		if ( INVOICESHELF_HTTP_LIMITED !== $response->getStatusCode() ) {
			break;
		}

		out( 'InvoiceShelf request limit reached. Waiting ' . INVOICESHELF_RETRY_WAIT . ' seconds.' );
		sleep( INVOICESHELF_RETRY_WAIT );
	}

	$body = (string) $response->getBody();

	if ( ! str_starts_with( $body, PDF_SIGNATURE ) ) {
		return false;
	}

	file_put_contents( $path, $body );
	return true;
}

/**
 * Writes a value as SQL.
 *
 * @since 1.0.0
 *
 * @param string|int|float|null $value The value.
 * @return string
 */
function sql_value( $value ): string {
	if ( null === $value ) {
		return 'NULL';
	}

	if ( is_int( $value ) || is_float( $value ) ) {
		return (string) $value;
	}

	$escaped = str_replace( array( '\\', "'" ), array( '\\\\', "''" ), $value );
	$quoted  = "'" . $escaped . "'";
	return $quoted;
}

/**
 * Builds the statement that adds one invoice.
 *
 * @since 1.0.0
 *
 * @param array $record Column => value.
 * @return string
 */
function build_insert_statement( array $record ): string {
	$columns = implode( ",\n    ", array_keys( $record ) );
	$values  = implode( ",\n    ", array_map( 'sql_value', $record ) );

	$statement  = "INSERT INTO kimai2_invoices (\n    " . $columns . "\n)\n";
	$statement .= "VALUES (\n    " . $values . "\n);\n";
	return $statement;
}

/**
 * Writes the SQL file. Either every invoice is added or none is.
 *
 * @since 1.0.0
 *
 * @param string $path       Where to save it.
 * @param array  $statements One statement per invoice.
 * @return void
 */
function write_invoice_sql( string $path, array $statements ): void {
	$sql  = "SET NAMES utf8mb4;\nSTART TRANSACTION;\n\n";
	$sql .= implode( "\n", $statements );
	$sql .= "\nCOMMIT;\n";

	file_put_contents( $path, $sql );
}
