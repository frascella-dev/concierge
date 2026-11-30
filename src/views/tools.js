/**
 * Tools: which modules and tools AI clients get, how they are offered, and a runner to try
 * one from here (logged like any other call).
 */
import { useState, useEffect, useMemo } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, ToggleControl, SelectControl, Spinner, TextareaControl, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { get, post } from '../api';

function Badges( { tool } ) {
	return (
		<span className="concierge__badges">
			{ tool.readonly ? <span className="concierge__tag is-read">{ __( 'read-only', 'concierge' ) }</span> : null }
			{ tool.destructive ? <span className="concierge__tag is-danger">{ __( 'destructive', 'concierge' ) }</span> : null }
			<span className="concierge__tag">{ tool.scope }</span>
		</span>
	);
}

function Runner( { tools } ) {
	const [ name, setName ] = useState( '' );
	const [ input, setInput ] = useState( '{}' );
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState( null );
	const tool = tools.find( ( t ) => t.name === name );

	const example = ( t ) => {
		const props = t?.input?.properties ?? {};
		const out = {};
		( t?.input?.required ?? [] ).forEach( ( k ) => {
			const p = props[ k ] ?? {};
			out[ k ] = p.default ?? ( p.type === 'integer' ? 1 : p.type === 'array' ? [] : p.type === 'object' ? {} : '' );
		} );
		return JSON.stringify( out, null, 2 );
	};

	const run = () => {
		let parsed;
		try {
			parsed = JSON.parse( input || '{}' );
		} catch ( e ) {
			setResult( { ok: false, error: __( 'The input is not valid JSON.', 'concierge' ) } );
			return;
		}
		setBusy( true );
		post( '/tools/run', { tool: name, input: parsed } )
			.then( setResult )
			.catch( ( e ) => setResult( { ok: false, error: e.message } ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<Card>
			<CardHeader><strong>{ __( 'Try a tool', 'concierge' ) }</strong></CardHeader>
			<CardBody>
				<p className="concierge__muted">{ __( 'Runs as you, through the same rules and log as an AI client (scopes do not apply here).', 'concierge' ) }</p>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Tool', 'concierge' ) }
					value={ name }
					options={ [ { value: '', label: __( 'Choose…', 'concierge' ) }, ...tools.filter( ( t ) => t.enabled ).map( ( t ) => ( { value: t.name, label: `${ t.name } — ${ t.label }` } ) ) ] }
					onChange={ ( v ) => {
						setName( v );
						setInput( example( tools.find( ( t ) => t.name === v ) ) );
						setResult( null );
					} }
				/>
				{ tool && <p className="concierge__muted">{ tool.description }</p> }
				<TextareaControl __nextHasNoMarginBottom label={ __( 'Arguments (JSON)', 'concierge' ) } value={ input } onChange={ setInput } rows={ 6 } className="concierge__mono" />
				<Button variant="primary" onClick={ run } disabled={ ! name || busy } isBusy={ busy }>{ __( 'Run', 'concierge' ) }</Button>
				{ result && (
					<div className="concierge__result">
						{ result.ok ? null : <Notice status="error" isDismissible={ false }>{ result.error }</Notice> }
						{ result.ok && <pre>{ JSON.stringify( result.result, null, 2 ) }</pre> }
						{ result.changes?.length > 0 && <p>{ sprintf( __( 'Recorded as change %s in Activity.', 'concierge' ), result.changes.join( ', ' ) ) }</p> }
					</div>
				) }
			</CardBody>
		</Card>
	);
}

export default function Tools( { state, save } ) {
	const [ catalog, setCatalog ] = useState( null );
	const [ open, setOpen ] = useState( {} );
	const load = () => get( '/tools' ).then( setCatalog );
	useEffect( () => {
		load();
	}, [] );
	const { settings } = state;

	const byModule = useMemo( () => {
		const out = {};
		( catalog?.tools ?? [] ).forEach( ( t ) => {
			( out[ t.module ] ??= [] ).push( t );
		} );
		return out;
	}, [ catalog ] );

	if ( ! catalog ) {
		return <Spinner />;
	}

	const setModule = ( id, on ) => save( { modules: { ...settings.modules, [ id ]: on } } ).then( load );
	const setTool = ( tool, on ) => {
		if ( tool.third_party ) {
			const list = new Set( settings.third_party );
			on ? list.add( tool.ability ) : list.delete( tool.ability );
			return save( { third_party: [ ...list ] } ).then( load );
		}
		const list = new Set( settings.disabled_tools );
		on ? list.delete( tool.short ) : list.add( tool.short );
		return save( { disabled_tools: [ ...list ] } ).then( load );
	};

	return (
		<div className="concierge__grid">
			<Card className="concierge__span">
				<CardBody>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'How tools are offered', 'concierge' ) }
						value={ settings.exposure }
						options={ [
							{ value: 'direct', label: __( 'Every tool directly (best for Claude and ChatGPT)', 'concierge' ) },
							{ value: 'hybrid', label: __( 'Content tools directly, the rest through search', 'concierge' ) },
							{ value: 'gateway', label: __( 'Three tools that search and run the others (for clients with tool limits)', 'concierge' ) },
						] }
						onChange={ ( exposure ) => save( { exposure } ) }
					/>
				</CardBody>
			</Card>
			{ catalog.modules.filter( ( m ) => m.available || byModule[ m.id ] ).map( ( m ) => {
				const tools = byModule[ m.id ] ?? [];
				const on = !! settings.modules[ m.id ];
				const count = tools.filter( ( t ) => t.enabled ).length;
				const devNote = m.id === 'developer' && ! state.developer_constants.CONCIERGE_DEVELOPER;
				return (
					<Card key={ m.id } className="concierge__span">
						<CardHeader>
							<div>
								<strong>{ m.label }</strong>
								{ m.group === 'integration' && <span className="concierge__tag">{ __( 'integration', 'concierge' ) }</span> }
								<div className="concierge__muted">{ m.description }</div>
							</div>
							<div className="concierge__module-actions">
								<span className="concierge__muted">{ sprintf( __( '%1$d of %2$d tools on', 'concierge' ), count, tools.length ) }</span>
								<Button variant="tertiary" onClick={ () => setOpen( { ...open, [ m.id ]: ! open[ m.id ] } ) } disabled={ tools.length === 0 }>
									{ open[ m.id ] ? __( 'Hide tools', 'concierge' ) : __( 'Show tools', 'concierge' ) }
								</Button>
								<ToggleControl __nextHasNoMarginBottom label={ on ? __( 'On', 'concierge' ) : __( 'Off', 'concierge' ) } checked={ on } onChange={ ( v ) => setModule( m.id, v ) } />
							</div>
						</CardHeader>
						{ devNote && on && (
							<CardBody>
								<Notice status="warning" isDismissible={ false }>
									{ __( 'Reading files, the database and the debug log works now. Writing files, WP-CLI and other code tools also need define( \'CONCIERGE_DEVELOPER\', true ); in wp-config.php, so nobody can switch them on from this screen alone.', 'concierge' ) }
								</Notice>
							</CardBody>
						) }
						{ open[ m.id ] && (
							<CardBody>
								<ul className="concierge__tools">
									{ tools.map( ( t ) => (
										<li key={ t.ability }>
											<ToggleControl __nextHasNoMarginBottom checked={ t.enabled } disabled={ ! on } onChange={ ( v ) => setTool( t, v ) } label={ <span><code>{ t.name }</code> { t.label }</span> } />
											<div className="concierge__tool-meta">
												<Badges tool={ t } />
												<span className="concierge__muted">{ t.description }</span>
											</div>
										</li>
									) ) }
								</ul>
							</CardBody>
						) }
					</Card>
				);
			} ) }
			<div className="concierge__span"><Runner tools={ catalog.tools } /></div>
		</div>
	);
}
