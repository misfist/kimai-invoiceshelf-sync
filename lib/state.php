<?php
/**
 * Remembers which Kimai records were already copied or pushed.
 *
 * The state file maps each Kimai id to the InvoiceShelf id it became, so a step
 * can be run again without creating duplicates.
 *
 * @package HarvestInvoiceShelfMigration
 */

const STATE_KIMAI        = 'kimai_entries';
const STATE_KIMAI_PUSHED = 'kimai_pushed';
const STATE_KIMAI_HIDDEN = 'kimai_hidden';
const STATE_KIMAI_STARTS = 'kimai_project_starts';

/**
 * Returns the path of the state file.
 *
 * @since 1.0.0
 *
 * @return string
 */
function state_path(): string {
	$path = MIGRATION_ROOT . '/state/state.json';
	return $path;
}

/**
 * Loads the saved state, or an empty one on the first run.
 *
 * @since 1.0.0
 *
 * @return array
 */
function state_load(): array {
	$empty = array(
		STATE_KIMAI        => array(),
		STATE_KIMAI_PUSHED => array(),
		STATE_KIMAI_HIDDEN => array(),
		STATE_KIMAI_STARTS => array(),
	);

	if ( ! file_exists( state_path() ) ) {
		return $empty;
	}

	$decoded = json_decode( (string) file_get_contents( state_path() ), true );
	if ( ! is_array( $decoded ) ) {
		fail( __FUNCTION__, 'The state file is not valid JSON: ' . state_path() );
	}

	$state = array_merge( $empty, $decoded );
	return $state;
}

/**
 * Saves the state to disk.
 *
 * @since 1.0.0
 *
 * @param array $state The state to save.
 * @return void
 */
function state_save( array $state ): void {
	$directory = dirname( state_path() );
	if ( ! is_dir( $directory ) ) {
		mkdir( $directory, 0775, true );
	}

	file_put_contents( state_path(), json_encode( $state, JSON_PRETTY_PRINT ) );
}
