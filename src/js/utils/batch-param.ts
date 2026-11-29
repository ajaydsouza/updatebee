/**
 * Read and clear the Logs batch query parameter.
 */

const BATCH_ID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

/**
 * Whether a value is a version-4 UUID.
 *
 * @param value Candidate batch id.
 */
export const isBatchId = ( value: string ): boolean => {
	return BATCH_ID_PATTERN.test( value );
};

/**
 * Read a valid batch id from a query string.
 *
 * @param search Query string to read. Defaults to the current location.
 */
export const readBatchParam = (
	search: string = window.location.search
): string => {
	const value = new URLSearchParams( search ).get( 'batch' ) ?? '';

	return isBatchId( value ) ? value : '';
};

/**
 * Remove the batch query argument from the current URL.
 */
export const clearBatchParam = (): void => {
	const url = new URL( window.location.href );

	url.searchParams.delete( 'batch' );
	window.history.replaceState( null, '', url.toString() );
};

/**
 * Logs URL filtered to one update run.
 *
 * @param logsUrl Base Logs screen URL.
 * @param batchId Version-4 batch id.
 */
export const logsUrlForBatch = ( logsUrl: string, batchId: string ): string => {
	if ( '' === logsUrl || ! isBatchId( batchId ) ) {
		return '';
	}

	const url = new URL( logsUrl, window.location.href );
	url.searchParams.set( 'batch', batchId );

	return url.toString();
};
