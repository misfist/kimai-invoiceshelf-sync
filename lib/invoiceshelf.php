<?php
/**
 * Writes data to the InvoiceShelf API.
 *
 * @package HarvestInvoiceShelfMigration
 */

use GuzzleHttp\Client;

const INVOICESHELF_API_PATH     = '/api/v1';
const INVOICESHELF_MAX_RETRIES  = 5;
const INVOICESHELF_RETRY_WAIT   = 60;
const INVOICESHELF_HTTP_LIMITED = 429;
const INVOICESHELF_LIST_LIMIT   = 500;
const IMPORTED_TASK_STATUS      = 'Archived';

/**
 * Sends one request to InvoiceShelf and returns the decoded JSON.
 *
 * Waits and tries again when InvoiceShelf says there were too many requests. Any
 * other answer than a success stops the script with InvoiceShelf's message.
 *
 * @since 1.0.0
 *
 * @param string $method HTTP method.
 * @param string $path   Path after /api/v1, starting with a slash.
 * @param array  $body   JSON body for POST requests.
 * @return array
 */
function invoiceshelf_request( string $method, string $path, array $body = array() ): array {
	$client  = new Client(
		array(
			'http_errors' => false,
			'timeout'     => 120,
		)
	);
	$url     = rtrim( config_get( ENV_INVOICESHELF_URL ), '/' ) . INVOICESHELF_API_PATH . $path;
	$headers = array(
		'Authorization' => 'Bearer ' . config_get( ENV_INVOICESHELF_TOKEN ),
		'Accept'        => 'application/json',
	);

	$company = config_get( ENV_INVOICESHELF_COMPANY, '' );
	if ( '' !== $company ) {
		$headers['company'] = $company;
	}

	$options = array( 'headers' => $headers );
	if ( 'POST' === $method ) {
		$options['json'] = $body;
	}

	for ( $attempt = 1; $attempt <= INVOICESHELF_MAX_RETRIES; $attempt++ ) {
		$response = $client->request( $method, $url, $options );
		$status   = $response->getStatusCode();

		if ( INVOICESHELF_HTTP_LIMITED === $status ) {
			$wait = (int) ( $response->getHeaderLine( 'Retry-After' ) ?: INVOICESHELF_RETRY_WAIT );
			out( 'InvoiceShelf request limit reached. Waiting ' . $wait . ' seconds.' );
			sleep( $wait );
			continue;
		}

		if ( $status < 200 || $status >= 300 ) {
			fail( __FUNCTION__, 'InvoiceShelf answered ' . $status . ' for ' . $method . ' ' . $path . ': ' . $response->getBody() );
		}

		$decoded = json_decode( (string) $response->getBody(), true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		return $decoded;
	}

	fail( __FUNCTION__, 'InvoiceShelf kept refusing the request after ' . INVOICESHELF_MAX_RETRIES . ' tries: ' . $method . ' ' . $path );
}

/**
 * Reads every page of one InvoiceShelf list.
 *
 * @since 1.0.0
 *
 * @param string $path Collection path, with or without a query string.
 * @return array
 */
function invoiceshelf_get_all( string $path ): array {
	$separator = str_contains( $path, '?' ) ? '&' : '?';
	$records   = array();
	$page      = 1;

	do {
		$query     = $separator . 'limit=' . INVOICESHELF_LIST_LIMIT . '&page=' . $page;
		$response  = invoiceshelf_request( 'GET', $path . $query );
		$records   = array_merge( $records, $response['data'] ?? array() );
		$last_page = (int) ( $response['meta']['last_page'] ?? 1 );
		$page++;
	} while ( $page <= $last_page );

	return $records;
}

/**
 * Creates a record and returns the whole response.
 *
 * @since 1.0.0
 *
 * @param string $path    Collection path, such as /customers.
 * @param array  $payload The record to create.
 * @return array
 */
function invoiceshelf_create( string $path, array $payload ): array {
	$response = invoiceshelf_request( 'POST', $path, $payload );
	return $response;
}

/**
 * Pulls the new record's id out of a create response.
 *
 * @since 1.0.0
 *
 * @param array $response The decoded create response.
 * @return int
 */
function response_id( array $response ): int {
	if ( ! isset( $response['data']['id'] ) ) {
		fail( __FUNCTION__, 'The response had no data.id: ' . json_encode( $response ) );
	}

	$id = (int) $response['data']['id'];
	return $id;
}

/**
 * Finds a task status by name, ignoring letter case.
 *
 * Stops when there is no such status, because it has to be created in
 * InvoiceShelf first.
 *
 * @since 1.0.0
 *
 * @param string $name The status name.
 * @return int The status id.
 */
function invoiceshelf_find_task_status( string $name ): int {
	$response = invoiceshelf_request( 'GET', '/tasks-projects/task-statuses' );

	foreach ( $response['data'] ?? array() as $status ) {
		if ( 0 === strcasecmp( $name, $status['name'] ) ) {
			$id = (int) $status['id'];
			return $id;
		}
	}

	fail( __FUNCTION__, 'InvoiceShelf has no task status named "' . $name . '". Create it first.' );
}
