<?php
/**
 * Turns customer and project records into InvoiceShelf request bodies.
 *
 * These functions only transform data. They never call either API.
 *
 * @package HarvestInvoiceShelfMigration
 */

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
 * Builds the body for a new InvoiceShelf customer.
 *
 * @since 1.0.0
 *
 * @param array      $client  A customer with a name.
 * @param array|null $contact The customer's contact, if any.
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
 * @param array $project     A project.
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
