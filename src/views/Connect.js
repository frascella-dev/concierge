/**
 * Connect: the address to paste, how to do it in each client, and whether the site is ready.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, ExternalLink } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { get } from '../api';
import { Card, Copy, Header, Loading } from '../components';

const CLIENTS = ( url ) => [
	{
		name: 'Claude',
		where: __( 'claude.ai, Claude Desktop and mobile', 'concierge' ),
		steps: [
			__( 'Settings → Connectors → Add custom connector.', 'concierge' ),
			__( 'Paste the address above and choose Connect.', 'concierge' ),
			__( 'Sign in to WordPress and choose what Claude may do.', 'concierge' ),
		],
	},
	{
		name: 'ChatGPT',
		where: __( 'chatgpt.com', 'concierge' ),
		steps: [
			__( 'Settings → Apps & Connectors → Advanced settings → turn on Developer mode.', 'concierge' ),
			__( 'Create: paste the address as MCP Server URL, authentication OAuth.', 'concierge' ),
			__( 'Sign in to WordPress and approve.', 'concierge' ),
		],
	},
	{
		name: 'Claude Code',
		where: __( 'in a terminal', 'concierge' ),
		code: `claude mcp add --transport http wordpress ${ url }`,
		steps: [ __( 'Then run /mcp in Claude Code and choose Authenticate.', 'concierge' ) ],
	},
	{
		name: __( 'Cursor, VS Code, others', 'concierge' ),
		where: __( 'any MCP client', 'concierge' ),
		code: JSON.stringify( { mcpServers: { wordpress: { url } } }, null, 2 ),
		steps: [ __( 'Add it as a remote (HTTP) MCP server. Clients without sign-in use a personal token from your profile.', 'concierge' ) ],
	},
];

const ICON = { good: '✓', recommended: '!', critical: '✕' };

/** The site's readiness checks; `compact` shows names and results only (the overview). */
export function Checks( { compact = false, reload = 0 } ) {
	const [ checks, setChecks ] = useState( null );
	useEffect( () => {
		setChecks( null );
		get( '/diagnostics' ).then( ( r ) => setChecks( r.checks ), () => setChecks( [] ) );
	}, [ reload ] );

	if ( checks === null ) {
		return <Loading label={ __( 'Checking…', 'concierge' ) } />;
	}
	return (
		<ul className={ 'concierge-checks' + ( compact ? ' is-compact' : '' ) }>
			{ checks.map( ( c ) => (
				<li key={ c.id } className={ `is-${ c.status }` }>
					<span className="concierge-checks__icon" aria-hidden="true">{ ICON[ c.status ] }</span>
					<div>
						<strong>{ c.label }</strong>
						{ ! compact && <p>{ c.detail }</p> }
						{ ! compact && c.fix && <code>{ c.fix }</code> }
					</div>
				</li>
			) ) }
		</ul>
	);
}

export default function Connect() {
	const [ state, setState ] = useState( null );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		get( '/state' ).then( setState );
	}, [] );

	return (
		<div className="concierge-app">
			<Header view="connect" title={ __( 'Connect', 'concierge' ) } />
			{ ! state ? <Loading /> : (
				<>
					<Card title={ __( 'Your site’s MCP address', 'concierge' ) } subtitle={ __( 'Paste it in your AI app. Each person signs in with their own WordPress account and chooses what the app may do; you can see and end every connection under Connections.', 'concierge' ) }>
						<div className="concierge-endpoint">
							<code>{ state.endpoint }</code>
							<Copy text={ state.endpoint } variant="primary" />
						</div>
					</Card>

					<div className="concierge-grid">
						{ CLIENTS( state.endpoint ).map( ( client ) => (
							<Card key={ client.name } title={ client.name } subtitle={ client.where }>
								{ client.code && (
									<div className="concierge-snippet">
										<pre>{ client.code }</pre>
										<Copy text={ client.code } size="small" />
									</div>
								) }
								<ol className="concierge-steps">{ client.steps.map( ( s ) => <li key={ s }>{ s }</li> ) }</ol>
							</Card>
						) ) }
					</div>

					<Card
						title={ __( 'Is the site ready?', 'concierge' ) }
						subtitle={ __( 'These checks run from the server itself. Claude.ai and ChatGPT also need the site to be public, on HTTPS, and not behind a firewall that blocks their servers.', 'concierge' ) }
						actions={ <Button variant="secondary" onClick={ () => setReload( reload + 1 ) }>{ __( 'Check again', 'concierge' ) }</Button> }
					>
						<Checks reload={ reload } />
						<p className="concierge-hint">
							<ExternalLink href="https://github.com/frascella-dev/concierge/blob/main/docs/connecting.md">{ __( 'Troubleshooting', 'concierge' ) }</ExternalLink>
						</p>
					</Card>
				</>
			) }
		</div>
	);
}
