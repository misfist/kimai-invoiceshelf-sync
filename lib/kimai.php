<?php
/**
 * Reads data from the Kimai API. Nothing here writes to Kimai.
 *
 * @package HarvestInvoiceShelfMigration
 */

use GuzzleHttp\Client;

const KIMAI_API_PATH   = '/api';
const KIMAI_PAGE_SIZE  = 500;
const KIMAI_HTTP_OK    = 200;
const KIMAI_START_DATE = '2026-11-01';

/**
 * Reads the timesheets that begin in a date range, with their customer,
 * project and activity.
 *
 * @since 1.0.0
 *
 * @param string      $from The first date, as YYYY-MM-DD.
 * @param string|null $to   The last date, as YYYY-MM-DD. Null for no end.
 * @return array
 */
function kimai_get_timesheets( string $from, ?string $to = null ): array {
	$client  = new Client(
		array(
			'http_errors' => false,
			'timeout'     => 60,
		)
	);
	$base    = rtrim( config_get( ENV_KIMAI_URL ), '/' ) . KIMAI_API_PATH . '/timesheets';
	$headers = array(
		'Authorization' => 'Bearer ' . config_get( ENV_KIMAI_TOKEN ),
		'Accept'        => 'application/json',
	);
	$records = array();
	$page    = 1;

	do {
		$query    = array(
			'begin' => $from . 'T00:00:00',
			'full'  => 'true',
			'size'  => KIMAI_PAGE_SIZE,
			'page'  => $page,
		);

		if ( null !== $to ) {
			$query['end'] = $to . 'T23:59:59';
		}

		$response = $client->request(
			'GET',
			$base,
			array(
				'headers' => $headers,
				'query'   => $query,
			)
		);
		$status   = $response->getStatusCode();

		if ( KIMAI_HTTP_OK !== $status ) {
			fail( __FUNCTION__, 'Kimai answered ' . $status . ': ' . $response->getBody() );
		}

		$decoded = json_decode( (string) $response->getBody(), true );
		if ( ! is_array( $decoded ) ) {
			fail( __FUNCTION__, 'Kimai did not return JSON. Check KIMAI_URL.' );
		}

		$records     = array_merge( $records, $decoded );
		$total_pages = (int) $response->getHeaderLine( 'X-Total-Pages' );
		$page++;
	} while ( $page <= $total_pages );

	out( 'Kimai timesheets from ' . $from . ( null === $to ? '' : ' to ' . $to ) . ': ' . count( $records ) . ' records.' );
	return $records;
}
