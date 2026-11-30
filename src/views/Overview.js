/**
 * Overview: whether AI apps can get in, who is connected, what they did this week, and what
 * waits for you (proposals, a site that is not ready).
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

import { errorMessage, formatAgo, formatNumber, get, pageUrl, post } from '../api';
import { Card, Copy, Empty, Header, Loading, StatusBadge } from '../components';
import { Checks } from './Connect';

export default function Overview() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		get( '/overview' ).then( setData, ( e ) => setError( errorMessage( e ) ) );
	}, [] );

	const toggle = () => {
		setBusy( true );
		post( '/settings', { enabled: false } ).then( () => window.location.reload(), ( e ) => {
			setError( errorMessage( e ) );
			setBusy( false );
		} );
	};
	// Paused, the notice under the header offers to resume.
	const actions = data?.enabled && <Button variant="secondary" isDestructive onClick={ toggle } isBusy={ busy } disabled={ busy }>{ __( 'Pause AI access', 'concierge' ) }</Button>;

	return (
		<div className="concierge-app">
			<Header view="overview" title={ __( 'Overview', 'concierge' ) } actions={ actions } />
			{ error && <Notice status="error" isDismissible={ false } className="concierge-notice">{ error }</Notice> }
			{ ! data && ! error && <Loading /> }
			{ data && (
				<div className="concierge-dashboard">
					<a className={ 'concierge-stat is-accent' + ( data.enabled ? '' : ' is-paused' ) } href={ pageUrl( 'tools' ) }>
						<span className="concierge-stat__label">{ __( 'AI access', 'concierge' ) }</span>
						<span className="concierge-stat__value">{ data.enabled ? __( 'On', 'concierge' ) : __( 'Paused', 'concierge' ) }</span>
						<span className="concierge-stat__note">
							{ sprintf( /* translators: %s: number of tools. */ _n( '%s tool offered', '%s tools offered', data.tools, 'concierge' ), formatNumber( data.tools ) ) }
						</span>
					</a>
					<a className="concierge-stat" href={ pageUrl( 'connections' ) }>
						<span className="concierge-stat__label">{ __( 'Connections', 'concierge' ) }</span>
						<span className="concierge-stat__value">{ formatNumber( data.connections.total ) }</span>
						<span className="concierge-stat__note">
							{ data.connections.total
								? sprintf( /* translators: 1: people, 2: when a connection was last used. */ _n( '%1$s person · last used %2$s', '%1$s people · last used %2$s', data.connections.people, 'concierge' ), formatNumber( data.connections.people ), data.connections.last_used ? formatAgo( data.connections.last_used ) : __( 'never', 'concierge' ) )
								: __( 'No AI app connected yet', 'concierge' ) }
						</span>
					</a>
					<a className="concierge-stat" href={ pageUrl( 'activity' ) }>
						<span className="concierge-stat__label">{ __( 'Calls in the last 7 days', 'concierge' ) }</span>
						<span className="concierge-stat__value">{ formatNumber( data.week.calls ) }</span>
						<span className="concierge-stat__note">
							{ sprintf(
								/* translators: 1: changes made, 2: calls refused or failed. */
								__( '%1$s changes · %2$s refused or failed', 'concierge' ),
								formatNumber( data.week.changes ),
								formatNumber( data.week.failed + data.week.refused )
							) }
						</span>
					</a>

					{ data.proposals > 0 && (
						<Card
							className="concierge-dashboard__full concierge-card--attention"
							title={ sprintf( /* translators: %s: number of proposals. */ _n( '%s proposed change to review', '%s proposed changes to review', data.proposals, 'concierge' ), formatNumber( data.proposals ) ) }
							subtitle={ __( 'With “Drafts only” on, edits to published content wait for you as proposals.', 'concierge' ) }
							actions={ <Button variant="primary" href={ pageUrl( 'activity' ) }>{ __( 'Review', 'concierge' ) }</Button> }
						/>
					) }

					<Card title={ __( 'Latest calls', 'concierge' ) } flush className="concierge-dashboard__wide concierge-dashboard__tall" actions={ <Button variant="link" href={ pageUrl( 'activity' ) }>{ __( 'All', 'concierge' ) }</Button> }>
						{ data.recent.length === 0 ? (
							<Empty title={ __( 'Nothing yet', 'concierge' ) } action={ <Button variant="secondary" href={ pageUrl( 'connect' ) }>{ __( 'Connect an app', 'concierge' ) }</Button> }>
								{ __( 'Every call an AI app makes on this site shows up here, with what it changed and a button to undo it.', 'concierge' ) }
							</Empty>
						) : (
							<ul className="concierge-mini-list">
								{ data.recent.map( ( row ) => (
									<li key={ row.id }>
										<a href={ pageUrl( 'activity' ) }>
											<span className="concierge-mini-list__title">
												<code>{ row.tool }</code>
												<StatusBadge status={ row.status } />
											</span>
											<span className="concierge-mini-list__meta">
												{ [ row.client || row.channel, row.user, formatAgo( row.created_at ) ].filter( Boolean ).join( ' · ' ) }
												{ row.changes.length > 0 && ` · ${ sprintf( /* translators: %d: number of changes. */ _n( '%d change', '%d changes', row.changes.length, 'concierge' ), row.changes.length ) }` }
											</span>
										</a>
									</li>
								) ) }
							</ul>
						) }
					</Card>

					<Card title={ __( 'Your site’s MCP address', 'concierge' ) } subtitle={ __( 'Paste it in Claude, ChatGPT or any MCP app.', 'concierge' ) }>
						<div className="concierge-endpoint">
							<code>{ data.endpoint }</code>
						</div>
						<div className="concierge-buttons">
							<Copy text={ data.endpoint } variant="primary" />
							<Button variant="secondary" href={ pageUrl( 'connect' ) }>{ __( 'How to connect', 'concierge' ) }</Button>
						</div>
					</Card>

					<Card title={ __( 'Is the site ready?', 'concierge' ) } actions={ <Button variant="link" href={ pageUrl( 'connect' ) }>{ __( 'Details', 'concierge' ) }</Button> }>
						<Checks compact />
					</Card>
				</div>
			) }
		</div>
	);
}
