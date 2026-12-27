import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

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
		transactions: ( query ) =>
			apiFetch( { path: addQueryArgs( path( 'transactions' ), query ) } ),
		cards: ( query ) =>
			apiFetch( { path: addQueryArgs( path( 'cards' ), query ) } ),
		deleteCard: ( id ) =>
			apiFetch( { path: path( `cards/${ id }` ), method: 'DELETE' } ),
		logs: () => apiFetch( { path: path( 'logs' ) } ),
		logFile: ( name ) =>
			apiFetch( { path: path( `logs/${ encodeURIComponent( name ) }` ) } ),
		diagnostics: () => apiFetch( { path: path( 'diagnostics' ) } ),
	};
}
