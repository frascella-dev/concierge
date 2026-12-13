/**
 * Connections: every AI app and personal token connected to the site, by whom, with what.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Modal } from '@frascella-dev/banco-wp-ui-kit';

import { del, errorMessage, formatAgo, formatDate, get, post } from '../api';
import { Badge, Card, Empty, Header, Loading, PageNotice } from '../components';

export default function Connections() {
	const [ state, setState ] = useState( null );
	const [ items, setItems ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ ending, setEnding ] = useState( null ); // a connection, or 'all'
	const [ busy, setBusy ] = useState( false );

	const load = () => get( '/connections' ).then( ( r ) => setItems( r.connections ), ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );
	useEffect( () => {
		get( '/state' ).then( setState );
		load();
	}, [] );

	const end = () => {
		setBusy( true );
		const request = ending === 'all' ? post( '/connections/revoke-all' ) : del( `/connections/${ ending.id }` );
		request
			.then( ( r ) => {
				setNotice( {
					status: 'success',
					text: ending === 'all'
						? sprintf( /* translators: %d: number of connections. */ __( '%d connections ended.', 'concierge' ), r.revoked )
						: __( 'Disconnected.', 'concierge' ),
				} );
				load();
			}, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) )
			.finally( () => {
				setBusy( false );
				setEnding( null );
			} );
	};

	const actions = items?.length > 0 && <Button variant="secondary" isDestructive onClick={ () => setEnding( 'all' ) }>{ __( 'Disconnect all', 'concierge' ) }</Button>;

	return (
		<div className="banco-app">
			<Header view="connections" title={ __( 'Connections', 'concierge' ) } actions={ actions } />
			<PageNotice notice={ notice } onRemove={ () => setNotice( null ) } />
			{ ( ! items || ! state ) && ! notice && <Loading /> }
			{ items && state && (
				<Card
					flush
					title={ __( 'AI apps and personal tokens', 'concierge' ) }
					subtitle={ __( 'Each connection acts as its user and can never do more than that user can. Personal tokens are created on each user’s profile.', 'concierge' ) }
					actions={ <Button variant="link" href={ state.profile_url }>{ __( 'Your profile', 'concierge' ) }</Button> }
				>
					{ items.length === 0 ? (
						<Empty title={ __( 'No AI apps are connected yet', 'concierge' ) }>{ __( 'When someone connects Claude, ChatGPT or another app, it shows up here with what it may do.', 'concierge' ) }</Empty>
					) : (
						<table className="banco-table">
							<thead>
								<tr>
									<th>{ __( 'App', 'concierge' ) }</th>
									<th>{ __( 'User', 'concierge' ) }</th>
									<th>{ __( 'Last used', 'concierge' ) }</th>
									<th>{ __( 'Expires', 'concierge' ) }</th>
									<th className="is-actions"><span className="screen-reader-text">{ __( 'Actions', 'concierge' ) }</span></th>
								</tr>
							</thead>
							<tbody>
								{ items.map( ( c ) => (
									<tr key={ c.id }>
										<td>
											<span className="banco-table__primary">
												{ c.client }{ ' ' }
												{ c.type === 'pat'
													? <Badge>{ __( 'Personal token', 'concierge' ) }</Badge>
													: c.verified ? <Badge tone="good">{ __( 'Verified app', 'concierge' ) }</Badge> : <Badge tone="warn">{ __( 'Not verified', 'concierge' ) }</Badge> }
											</span>
											<span className="banco-tags">
												{ c.scopes.map( ( s ) => <span key={ s } className="banco-tag">{ state.scopes[ s ]?.label ?? s }</span> ) }
											</span>
										</td>
										<td>{ c.user }</td>
										<td>
											{ c.last_used ? <span title={ formatDate( c.last_used ) }>{ formatAgo( c.last_used ) }</span> : '—' }
											{ c.last_ip && <span className="banco-table__secondary">{ c.last_ip }</span> }
										</td>
										<td>{ c.expires ? formatDate( c.expires, false ) : __( 'Never', 'concierge' ) }</td>
										<td className="is-actions">
											<Button variant="tertiary" size="small" isDestructive onClick={ () => setEnding( c ) }>{ __( 'Disconnect', 'concierge' ) }</Button>
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					) }
				</Card>
			) }
			{ ending && (
				<Modal title={ ending === 'all' ? __( 'Disconnect every app?', 'concierge' ) : __( 'Disconnect this app?', 'concierge' ) } onRequestClose={ () => setEnding( null ) } size="small">
					<p className="banco-modal-lead">
						{ ending === 'all'
							? __( 'Every AI app and personal token of every user stops working now. Apps will have to sign in again.', 'concierge' )
							: sprintf( /* translators: 1: app, 2: user. */ __( '%1$s stops working for %2$s now. The app will have to sign in again.', 'concierge' ), ending.client, ending.user ) }
					</p>
					<div className="banco-modal-actions">
						<Button variant="tertiary" onClick={ () => setEnding( null ) }>{ __( 'Cancel', 'concierge' ) }</Button>
						<Button variant="primary" isDestructive onClick={ end } isBusy={ busy } disabled={ busy }>{ __( 'Disconnect', 'concierge' ) }</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
