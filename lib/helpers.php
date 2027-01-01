<?php
/**
 * Helpers used by the sync steps.
 *
 * @package HarvestInvoiceShelfMigration
 */

/**
 * Stops when a customer is not in the expected currency.
 *
 * @since 1.0.0
 *
 * @param array $client A customer with a name and a currency.
 * @return void
 */
function assert_expected_currency( array $client ): void {
	if ( EXPECTED_CURRENCY !== $client['currency'] ) {
		fail( __FUNCTION__, 'Client "' . $client['name'] . '" is in ' . $client['currency'] . ', not ' . EXPECTED_CURRENCY . '.' );
	}
}
