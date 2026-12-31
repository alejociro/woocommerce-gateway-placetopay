import apiFetch from '@wordpress/api-fetch';

/**
 * REST routes of the admin page, under the namespace of the gateway (one per white label).
 *
 * @param {string} namespace
 */
export function createApi( namespace ) {
	const path = ( route ) => `/${ namespace }/admin/${ route }`;

	return {
		saveSettings: ( values ) =>
			apiFetch( { path: path( 'settings' ), method: 'POST', data: { values } } ),
		testConnection: ( data ) =>
			apiFetch( { path: path( 'connection' ), method: 'POST', data } ),
		logs: () => apiFetch( { path: path( 'logs' ) } ),
		logFile: ( name ) =>
			apiFetch( { path: path( `logs/${ encodeURIComponent( name ) }` ) } ),
		diagnostics: () => apiFetch( { path: path( 'diagnostics' ) } ),
	};
}
