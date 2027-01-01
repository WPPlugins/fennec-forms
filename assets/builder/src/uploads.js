/**
 * Upload size helpers shared by the builder preview (no WordPress dependencies, so node tests can import them).
 */

/**
 * Bytes as the front end shows them (WordPress size_format(), no decimals).
 * @param {number} bytes
 */
export function formatSize( bytes ) {
	const units = [ 'B', 'KB', 'MB', 'GB' ];
	let unit = 0;
	while ( bytes >= 1024 && unit < units.length - 1 ) {
		bytes /= 1024;
		unit++;
	}
	return `${ Math.round( bytes ) } ${ units[ unit ] }`;
}

/**
 * Largest file a field accepts: the configured size, never above the server limit (File::max_bytes()).
 * @param {Object} field
 * @param {number} serverBytes wp_max_upload_size(), 0 when unknown.
 */
export function fileMaxBytes( field, serverBytes ) {
	const mb =
		Number( field.config?.max_mb ) > 0 ? Number( field.config.max_mb ) : 10;
	const configured = Math.floor( mb * 1024 * 1024 );
	return serverBytes > 0 ? Math.min( configured, serverBytes ) : configured;
}
