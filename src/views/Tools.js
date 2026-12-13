/**
 * Tools: which modules and tools AI clients get, how they are offered, and a runner to try
 * one from here (logged like any other call). Switches save as you flip them.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Notice, TextareaControl, ToggleControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { SelectField } from '@frascella-dev/banco-wp-ui-kit';

import { errorMessage, formatNumber, get, post } from '../api';
import { Badge, Card, Header, Loading, PageNotice, common } from '../components';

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
			.then( setResult, ( e ) => setResult( { ok: false, error: errorMessage( e ) } ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<Card title={ __( 'Try a tool', 'concierge' ) } subtitle={ __( 'Runs as you, through the same rules and log as an AI client (scopes do not apply here).', 'concierge' ) }>
			<div className="banco-fields">
				<SelectField
					{ ...common }
					label={ __( 'Tool', 'concierge' ) }
					value={ name }
					options={ [ { value: '', label: __( 'Choose…', 'concierge' ) }, ...tools.filter( ( t ) => t.enabled ).map( ( t ) => ( { value: t.name, label: `${ t.name } — ${ t.label }` } ) ) ] }
					onChange={ ( v ) => {
						setName( v );
						setInput( example( tools.find( ( t ) => t.name === v ) ) );
						setResult( null );
					} }
					help={ tool?.description }
				/>
				<TextareaControl __nextHasNoMarginBottom label={ __( 'Arguments (JSON)', 'concierge' ) } value={ input } onChange={ setInput } rows={ 6 } className="is-mono" />
				<div>
					<Button variant="primary" onClick={ run } disabled={ ! name || busy } isBusy={ busy }>{ __( 'Run', 'concierge' ) }</Button>
				</div>
				{ result && (
					<div className="concierge-result">
						{ ! result.ok && <Notice status="error" isDismissible={ false }>{ result.error }</Notice> }
						{ result.ok && <pre className="concierge-code">{ JSON.stringify( result.result, null, 2 ) }</pre> }
						{ result.changes?.length > 0 && <p className="banco-hint">{ sprintf( /* translators: %s: change ids. */ __( 'Recorded as change %s in Activity.', 'concierge' ), result.changes.join( ', ' ) ) }</p> }
					</div>
				) }
			</div>
		</Card>
	);
}

export default function Tools() {
	const [ settings, setSettings ] = useState( null );
	const [ constants, setConstants ] = useState( {} );
	const [ catalog, setCatalog ] = useState( null );
	const [ open, setOpen ] = useState( {} );
	const [ notice, setNotice ] = useState( null );

	const load = () => get( '/tools' ).then( setCatalog );
	useEffect( () => {
		get( '/state' ).then( ( s ) => {
			setSettings( s.settings );
			setConstants( s.developer_constants );
		}, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );
		load();
	}, [] );

	const byModule = useMemo( () => {
		const out = {};
		( catalog?.tools ?? [] ).forEach( ( t ) => {
			( out[ t.module ] ??= [] ).push( t );
		} );
		return out;
	}, [ catalog ] );

	const save = ( changes ) =>
		post( '/settings', changes ).then( ( res ) => {
			setSettings( res.settings );
			setNotice( { status: 'success', text: __( 'Saved.', 'concierge' ) } );
			return load();
		}, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );

	const setModule = ( id, on ) => save( { modules: { ...settings.modules, [ id ]: on } } );
	const setTool = ( tool, on ) => {
		if ( tool.third_party ) {
			const list = new Set( settings.third_party );
			if ( on ) {
				list.add( tool.ability );
			} else {
				list.delete( tool.ability );
			}
			return save( { third_party: [ ...list ] } );
		}
		const list = new Set( settings.disabled_tools );
		if ( on ) {
			list.delete( tool.short );
		} else {
			list.add( tool.short );
		}
		return save( { disabled_tools: [ ...list ] } );
	};

	const ready = settings && catalog;
	const enabled = ready ? catalog.tools.filter( ( t ) => t.enabled ).length : 0;

	return (
		<div className="banco-app">
			<Header view="tools" title={ __( 'Tools', 'concierge' ) } />
			<PageNotice notice={ notice } onRemove={ () => setNotice( null ) } />
			{ ! ready && <Loading /> }
			{ ready && (
				<>
					<Card
						title={ __( 'How tools are offered', 'concierge' ) }
						subtitle={ sprintf( /* translators: %s: number of tools. */ _n( '%s tool is on.', '%s tools are on.', enabled, 'concierge' ), formatNumber( enabled ) ) }
					>
						<SelectField
							{ ...common }
							hideLabelFromVision
							label={ __( 'How tools are offered', 'concierge' ) }
							value={ settings.exposure }
							options={ [
								{ value: 'direct', label: __( 'Every tool directly (best for Claude and ChatGPT)', 'concierge' ) },
								{ value: 'hybrid', label: __( 'Content tools directly, the rest through search', 'concierge' ) },
								{ value: 'gateway', label: __( 'Three tools that search and run the others (for clients with tool limits)', 'concierge' ) },
							] }
							onChange={ ( exposure ) => save( { exposure } ) }
						/>
					</Card>

					{ catalog.modules.filter( ( m ) => m.available || byModule[ m.id ] ).map( ( m ) => {
						const tools = byModule[ m.id ] ?? [];
						const on = !! settings.modules[ m.id ];
						const count = tools.filter( ( t ) => t.enabled ).length;
						const devNote = m.id === 'developer' && on && ! constants.CONCIERGE_DEVELOPER;
						return (
							<Card
								key={ m.id }
								flush={ ! open[ m.id ] && ! devNote }
								className={ 'concierge-module' + ( on ? '' : ' is-off' ) }
								title={ <>{ m.label } { m.group === 'integration' && <Badge tone="brand">{ __( 'integration', 'concierge' ) }</Badge> }</> }
								subtitle={ m.description }
								actions={
									<div className="concierge-module__actions">
										<span className="banco-hint">{ sprintf( /* translators: 1: tools on, 2: tools in the module. */ __( '%1$d of %2$d on', 'concierge' ), count, tools.length ) }</span>
										<Button variant="tertiary" size="small" onClick={ () => setOpen( { ...open, [ m.id ]: ! open[ m.id ] } ) } disabled={ tools.length === 0 } aria-expanded={ !! open[ m.id ] }>
											{ open[ m.id ] ? __( 'Hide tools', 'concierge' ) : __( 'Show tools', 'concierge' ) }
										</Button>
										<ToggleControl __nextHasNoMarginBottom label={ <span className="screen-reader-text">{ m.label }</span> } checked={ on } onChange={ ( v ) => setModule( m.id, v ) } />
									</div>
								}
							>
								{ devNote && (
									<Notice status="warning" isDismissible={ false }>
										{ __( 'Reading files, the database and the debug log works now. Writing files, WP-CLI and other code tools also need define( \'CONCIERGE_DEVELOPER\', true ); in wp-config.php, so nobody can switch them on from this screen alone.', 'concierge' ) }
									</Notice>
								) }
								{ open[ m.id ] && (
									<ul className="concierge-tools">
										{ tools.map( ( t ) => (
											<li key={ t.ability }>
												<ToggleControl __nextHasNoMarginBottom checked={ t.enabled } disabled={ ! on } onChange={ ( v ) => setTool( t, v ) } label={ <span><code>{ t.name }</code> { t.label }</span> } />
												<div className="concierge-tools__meta">
													{ t.readonly && <Badge tone="good">{ __( 'read-only', 'concierge' ) }</Badge> }
													{ t.destructive && <Badge tone="bad">{ __( 'destructive', 'concierge' ) }</Badge> }
													<Badge>{ t.scope }</Badge>
													<span className="banco-hint">{ t.description }</span>
												</div>
											</li>
										) ) }
									</ul>
								) }
							</Card>
						);
					} ) }

					<Runner tools={ catalog.tools } />
				</>
			) }
		</div>
	);
}
