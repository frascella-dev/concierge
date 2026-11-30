/**
 * Connections: every AI app and personal token connected to the site, by whom, with what.
 */
import { useState, useEffect } from '@wordpress/element';
import { Button, Spinner, Card, CardBody } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { get, del, post } from '../api';

export const when = ( utc ) => ( utc ? new Date( utc.replace( ' ', 'T' ) + 'Z' ).toLocaleString() : '—' );

export default function Connections( { state, setNotice } ) {
	const [ items, setItems ] = useState( null );
	const load = () => get( '/connections' ).then( ( r ) => setItems( r.connections ) );
	useEffect( () => {
		load();
	}, [] );

	const revoke = ( c ) => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( __( 'Disconnect %1$s for %2$s? The app will have to sign in again.', 'concierge' ), c.client, c.user ) ) ) {
			return;
		}
		del( `/connections/${ c.id }` ).then( () => {
			setNotice( { status: 'success', text: __( 'Disconnected.', 'concierge' ) } );
			load();
		} );
	};
	const revokeAll = () => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Disconnect every AI app and personal token of every user?', 'concierge' ) ) ) {
			return;
		}
		post( '/connections/revoke-all' ).then( ( r ) => {
			setNotice( { status: 'success', text: sprintf( __( '%d connections ended.', 'concierge' ), r.revoked ) } );
			load();
		} );
	};

	if ( items === null ) {
		return <Spinner />;
	}
	return (
		<Card>
			<CardBody>
				<div className="concierge__toolbar">
					<p className="concierge__muted">
						{ __( 'Each connection acts as its user and can never do more than that user can. Personal tokens are created on each user\'s profile.', 'concierge' ) }{ ' ' }
						<a href={ state.profile_url }>{ __( 'Your profile', 'concierge' ) }</a>
					</p>
					{ items.length > 0 && <Button variant="secondary" isDestructive onClick={ revokeAll }>{ __( 'Disconnect all', 'concierge' ) }</Button> }
				</div>
				{ items.length === 0 ? <p>{ __( 'No AI apps are connected yet.', 'concierge' ) }</p> : (
					<table className="widefat striped concierge__table">
						<thead>
							<tr>
								<th>{ __( 'App', 'concierge' ) }</th>
								<th>{ __( 'User', 'concierge' ) }</th>
								<th>{ __( 'Permissions', 'concierge' ) }</th>
								<th>{ __( 'Last used', 'concierge' ) }</th>
								<th>{ __( 'Expires', 'concierge' ) }</th>
								<th />
							</tr>
						</thead>
						<tbody>
							{ items.map( ( c ) => (
								<tr key={ c.id }>
									<td>
										<strong>{ c.client }</strong>
										<div className="concierge__muted">
											{ c.type === 'pat' ? __( 'Personal token', 'concierge' ) : c.verified ? __( 'Verified app', 'concierge' ) : __( 'Not verified', 'concierge' ) }
										</div>
									</td>
									<td>{ c.user }</td>
									<td className="concierge__scopes">{ c.scopes.map( ( s ) => <span key={ s } className="concierge__tag">{ state.scopes[ s ]?.label ?? s }</span> ) }</td>
									<td>{ when( c.last_used ) }{ c.last_ip && <div className="concierge__muted">{ c.last_ip }</div> }</td>
									<td>{ c.expires ? when( c.expires ) : __( 'Never', 'concierge' ) }</td>
									<td><Button variant="tertiary" isDestructive onClick={ () => revoke( c ) }>{ __( 'Disconnect', 'concierge' ) }</Button></td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
			</CardBody>
		</Card>
	);
}
