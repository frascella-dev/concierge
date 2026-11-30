/**
 * The admin API (concierge/v1/admin) through WordPress's apiFetch (nonce included), the
 * page's config, and the formats every view shares.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const base = '/concierge/v1/admin';

export const config = window.conciergeAdmin || {};

/** The admin user's locale, as WordPress declares it on <html> (e.g. "it-IT"). */
export const locale = document.documentElement.lang || 'en-US';

export const get = ( path, query ) => {
	const params = query ? '?' + new URLSearchParams( Object.entries( query ).filter( ( [ , v ] ) => v !== '' && v !== undefined && v !== null ) ) : '';
	return apiFetch( { path: base + path + params } );
};
export const post = ( path, data ) => apiFetch( { path: base + path, method: 'POST', data } );
export const del = ( path ) => apiFetch( { path: base + path, method: 'DELETE' } );
export const exportUrl = ( query ) =>
	`${ config.restRoot }concierge/v1/admin/activity/export?${ new URLSearchParams( { ...query, _wpnonce: config.nonce } ) }`;

/** The API's error message, or a generic one when the server gave none. */
export function errorMessage( error ) {
	return error?.message || __( 'Something went wrong. Please try again.', 'concierge' );
}

export function pageUrl( view, params = {} ) {
	const url = new URL( config.pages?.[ view ] || window.location.href );
	Object.entries( params ).forEach( ( [ k, v ] ) => url.searchParams.set( k, v ) );
	return url.toString();
}

const numberFormat = new Intl.NumberFormat( locale );
export const formatNumber = ( n ) => numberFormat.format( n || 0 );

/** The server stores UTC as "Y-m-d H:i:s". */
const parse = ( utc ) => ( utc ? new Date( utc.replace( ' ', 'T' ) + 'Z' ) : null );

export function formatDate( utc, withTime = true ) {
	const date = parse( utc );
	if ( ! date ) {
		return '—';
	}
	return new Intl.DateTimeFormat( locale, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
		...( withTime ? { hour: '2-digit', minute: '2-digit' } : {} ),
	} ).format( date );
}

/** "3 minutes ago" for recent moments; the date itself for older ones. */
export function formatAgo( utc ) {
	const date = parse( utc );
	if ( ! date ) {
		return '—';
	}
	const diff = ( Date.now() - date.getTime() ) / 1000;
	const rtf = new Intl.RelativeTimeFormat( locale, { numeric: 'auto' } );
	if ( diff < 3600 ) {
		return rtf.format( -Math.max( 1, Math.round( diff / 60 ) ), 'minute' );
	}
	if ( diff < 86400 ) {
		return rtf.format( -Math.round( diff / 3600 ), 'hour' );
	}
	if ( diff < 86400 * 14 ) {
		return rtf.format( -Math.round( diff / 86400 ), 'day' );
	}
	return formatDate( utc, false );
}
