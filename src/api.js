/**
 * The admin API (concierge/v1/admin), through WordPress's apiFetch (nonce included).
 */
import apiFetch from '@wordpress/api-fetch';

const base = '/concierge/v1/admin';

export const get = (path, query) => {
	const params = query ? '?' + new URLSearchParams( Object.entries( query ).filter( ( [ , v ] ) => v !== '' && v !== undefined && v !== null ) ) : '';
	return apiFetch( { path: base + path + params } );
};
export const post = ( path, data ) => apiFetch( { path: base + path, method: 'POST', data } );
export const del = ( path ) => apiFetch( { path: base + path, method: 'DELETE' } );
export const exportUrl = ( query ) =>
	`${ window.conciergeAdmin.restRoot }concierge/v1/admin/activity/export?${ new URLSearchParams( { ...query, _wpnonce: window.conciergeAdmin.nonce } ) }`;
