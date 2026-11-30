/**
 * Concierge's admin screen: connect, connections, tools, policies, activity, brief, settings.
 */
import { createRoot, useEffect, useState, useCallback } from '@wordpress/element';
import { TabPanel, Spinner, Notice, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { get, post } from './api';
import Connect from './views/connect';
import Connections from './views/connections';
import Tools from './views/tools';
import Policies from './views/policies';
import Activity from './views/activity';
import Brief from './views/brief';
import Settings from './views/settings';
import './admin.scss';

function App() {
	const [ state, setState ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ notice, setNotice ] = useState( null );

	useEffect( () => {
		get( '/state' ).then( setState ).catch( ( e ) => setError( e.message ) );
	}, [] );

	const save = useCallback( ( changes, message ) =>
		post( '/settings', changes )
			.then( ( res ) => {
				setState( ( s ) => ( { ...s, settings: res.settings, instructions: res.instructions } ) );
				setNotice( { status: 'success', text: message ?? __( 'Saved.', 'concierge' ) } );
				return res;
			} )
			.catch( ( e ) => {
				setNotice( { status: 'error', text: e.message } );
				throw e;
			} ), [] );

	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! state ) {
		return <Spinner />;
	}
	const { settings } = state;
	const tabs = [
		{ name: 'connect', title: __( 'Connect', 'concierge' ), render: () => <Connect state={ state } /> },
		{ name: 'connections', title: __( 'Connections', 'concierge' ), render: () => <Connections state={ state } setNotice={ setNotice } /> },
		{ name: 'tools', title: __( 'Tools', 'concierge' ), render: () => <Tools state={ state } save={ save } setNotice={ setNotice } /> },
		{ name: 'policies', title: __( 'Rules', 'concierge' ), render: () => <Policies state={ state } save={ save } /> },
		{ name: 'activity', title: __( 'Activity', 'concierge' ), render: () => <Activity setNotice={ setNotice } /> },
		{ name: 'brief', title: __( 'Site brief', 'concierge' ), render: () => <Brief state={ state } save={ save } /> },
		{ name: 'settings', title: __( 'Settings', 'concierge' ), render: () => <Settings state={ state } save={ save } /> },
	];
	const initial = new URLSearchParams( window.location.search ).get( 'tab' ) || 'connect';

	return (
		<div className="concierge">
			<header className="concierge__header">
				<div className="concierge__brand">
					<img src={ window.conciergeAdmin?.icon } alt="" width="44" height="44" />
					<div>
						<h1>Concierge</h1>
						<p className="concierge__muted">{ __( 'The MCP server for this site. AI clients act as the person who connected them, within these rules.', 'concierge' ) }</p>
					</div>
				</div>
				<div className={ `concierge__switch ${ settings.enabled ? 'is-on' : 'is-off' }` }>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ settings.enabled ? __( 'AI access is on', 'concierge' ) : __( 'AI access is paused', 'concierge' ) }
						checked={ settings.enabled }
						onChange={ ( enabled ) => save( { enabled }, enabled ? __( 'AI access resumed.', 'concierge' ) : __( 'AI access paused: every call is refused until you turn it back on.', 'concierge' ) ) }
					/>
				</div>
			</header>
			{ notice && (
				<Notice status={ notice.status } onRemove={ () => setNotice( null ) } className="concierge__notice">
					{ notice.text }
				</Notice>
			) }
			<TabPanel className="concierge__tabs" tabs={ tabs } initialTabName={ initial } onSelect={ ( tab ) => {
				const url = new URL( window.location.href );
				url.searchParams.set( 'tab', tab );
				window.history.replaceState( null, '', url );
				setNotice( null );
			} }>
				{ ( tab ) => <div className="concierge__panel">{ tab.render() }</div> }
			</TabPanel>
		</div>
	);
}

const root = document.getElementById( 'concierge-admin' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
