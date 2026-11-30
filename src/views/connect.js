/**
 * Connect: the address to paste, how to do it in each client, and whether the site is ready.
 */
import { useState, useEffect } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, Spinner, ExternalLink } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { __ } from '@wordpress/i18n';
import { get } from '../api';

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
		name: 'Cursor, VS Code, others',
		where: __( 'any MCP client', 'concierge' ),
		code: JSON.stringify( { mcpServers: { wordpress: { url } } }, null, 2 ),
		steps: [ __( 'Add it as a remote (HTTP) MCP server. Clients without sign-in use a personal token from your profile.', 'concierge' ) ],
	},
];

function Copy( { text, label } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( text, () => {
		setCopied( true );
		setTimeout( () => setCopied( false ), 1500 );
	} );
	return <Button variant="secondary" ref={ ref }>{ copied ? __( 'Copied', 'concierge' ) : label ?? __( 'Copy', 'concierge' ) }</Button>;
}

const STATUS = { good: '✓', recommended: '!', critical: '✕' };

export default function Connect( { state } ) {
	const [ checks, setChecks ] = useState( null );
	const run = () => {
		setChecks( null );
		get( '/diagnostics' ).then( ( r ) => setChecks( r.checks ) ).catch( () => setChecks( [] ) );
	};
	useEffect( run, [] );

	return (
		<div className="concierge__grid">
			<Card className="concierge__span">
				<CardBody>
					<h2>{ __( 'Your site\'s MCP address', 'concierge' ) }</h2>
					<div className="concierge__endpoint">
						<code>{ state.endpoint }</code>
						<Copy text={ state.endpoint } />
					</div>
					<p className="concierge__muted">
						{ __( 'Paste it in your AI app. Each person signs in with their own WordPress account and chooses what the app may do; you can see and end every connection under Connections.', 'concierge' ) }
					</p>
				</CardBody>
			</Card>

			{ CLIENTS( state.endpoint ).map( ( client ) => (
				<Card key={ client.name }>
					<CardHeader><strong>{ client.name }</strong><span className="concierge__muted">{ client.where }</span></CardHeader>
					<CardBody>
						{ client.code && (
							<div className="concierge__code">
								<pre>{ client.code }</pre>
								<Copy text={ client.code } />
							</div>
						) }
						<ol>{ client.steps.map( ( s ) => <li key={ s }>{ s }</li> ) }</ol>
					</CardBody>
				</Card>
			) ) }

			<Card className="concierge__span">
				<CardHeader>
					<strong>{ __( 'Is the site ready?', 'concierge' ) }</strong>
					<Button variant="tertiary" onClick={ run }>{ __( 'Check again', 'concierge' ) }</Button>
				</CardHeader>
				<CardBody>
					{ checks === null ? <Spinner /> : (
						<ul className="concierge__checks">
							{ checks.map( ( c ) => (
								<li key={ c.id } className={ `is-${ c.status }` }>
									<span className="concierge__check-icon" aria-hidden="true">{ STATUS[ c.status ] }</span>
									<div>
										<strong>{ c.label }</strong>
										<p>{ c.detail }</p>
										{ c.fix && <code>{ c.fix }</code> }
									</div>
								</li>
							) ) }
						</ul>
					) }
					<p className="concierge__muted">
						{ __( 'These checks run from the server itself. Claude.ai and ChatGPT also need the site to be public, on HTTPS, and not behind a firewall that blocks their servers.', 'concierge' ) }{ ' ' }
						<ExternalLink href="https://github.com/frascella-dev/concierge/blob/main/docs/connecting.md">{ __( 'Troubleshooting', 'concierge' ) }</ExternalLink>
					</p>
				</CardBody>
			</Card>
		</div>
	);
}
