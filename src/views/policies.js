/**
 * Rules: what AI clients may touch, how much, from where, and how they sign in.
 */
import { useState, useEffect } from '@wordpress/element';
import { Card, CardBody, CardHeader, ToggleControl, CheckboxControl, TextControl, TextareaControl, SelectControl, Button, ComboboxControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/** A number field that saves when it loses focus, not on every keystroke. */
function NumberField( { label, help, value, min = 0, max, onSave } ) {
	const [ draft, setDraft ] = useState( String( value ) );
	useEffect( () => setDraft( String( value ) ), [ value ] );
	return (
		<TextControl
			__nextHasNoMarginBottom
			type="number"
			min={ min }
			max={ max }
			label={ label }
			help={ help }
			value={ draft }
			onChange={ setDraft }
			onBlur={ () => {
				const n = parseInt( draft, 10 );
				if ( ! Number.isNaN( n ) && n !== value ) {
					onSave( n );
				}
			} }
		/>
	);
}

/** A list (one item per line) that saves on blur. */
function LinesField( { label, help, value, onSave, rows = 4 } ) {
	const [ draft, setDraft ] = useState( value.join( '\n' ) );
	useEffect( () => setDraft( value.join( '\n' ) ), [ value ] );
	return (
		<TextareaControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			rows={ rows }
			className="concierge__mono"
			value={ draft }
			onChange={ setDraft }
			onBlur={ () => {
				const lines = draft.split( /\n+/ ).map( ( l ) => l.trim() ).filter( Boolean );
				if ( lines.join( '\n' ) !== value.join( '\n' ) ) {
					onSave( lines );
				}
			} }
		/>
	);
}

function ProtectedPicker( { state, save } ) {
	const [ items, setItems ] = useState( state.protected );
	const [ options, setOptions ] = useState( [] );
	const ids = state.settings.protected_posts;

	useEffect( () => setItems( state.protected.filter( ( p ) => ids.includes( p.id ) ).concat( items.filter( ( p ) => ids.includes( p.id ) && ! state.protected.some( ( q ) => q.id === p.id ) ) ) ), [ ids ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const search = ( term ) => {
		if ( term.length < 2 ) {
			return;
		}
		apiFetch( { path: `/wp/v2/search?type=post&per_page=20&search=${ encodeURIComponent( term ) }` } ).then( ( res ) =>
			setOptions( res.filter( ( r ) => ! ids.includes( r.id ) ).map( ( r ) => ( { value: String( r.id ), label: `${ r.title || __( '(no title)', 'concierge' ) } (${ r.subtype })`, title: r.title, type: r.subtype } ) ) )
		);
	};

	return (
		<>
			<ComboboxControl
				__nextHasNoMarginBottom
				label={ __( 'Protected content', 'concierge' ) }
				help={ __( 'AI clients can read these but never change or delete them: the home page, legal pages, anything that must stay as it is.', 'concierge' ) }
				value={ null }
				options={ options }
				onFilterValueChange={ search }
				onChange={ ( value ) => {
					const picked = options.find( ( o ) => o.value === value );
					if ( ! picked ) {
						return;
					}
					setItems( [ ...items, { id: Number( value ), title: picked.title, type: picked.type } ] );
					save( { protected_posts: [ ...ids, Number( value ) ] } );
				} }
			/>
			{ items.length > 0 && (
				<ul className="concierge__chips">
					{ items.map( ( p ) => (
						<li key={ p.id }>
							<span>{ p.title || `#${ p.id }` } <span className="concierge__muted">{ p.type }</span></span>
							<Button size="small" icon="no-alt" label={ __( 'Remove', 'concierge' ) } onClick={ () => save( { protected_posts: ids.filter( ( id ) => id !== p.id ) } ) } />
						</li>
					) ) }
				</ul>
			) }
		</>
	);
}

export default function Policies( { state, save } ) {
	const { settings } = state;
	const toggleIn = ( key, value, on ) => {
		const list = new Set( settings[ key ] );
		on ? list.add( value ) : list.delete( value );
		return save( { [ key ]: [ ...list ] } );
	};

	return (
		<div className="concierge__grid">
			<Card>
				<CardHeader><strong>{ __( 'Content', 'concierge' ) }</strong></CardHeader>
				<CardBody className="concierge__stack">
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Drafts only', 'concierge' ) }
						help={ __( 'AI clients never publish, and edits to published content arrive as proposals you review and apply. Deleting is refused.', 'concierge' ) }
						checked={ settings.draft_only }
						onChange={ ( draft_only ) => save( { draft_only } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Ask before destructive actions', 'concierge' ) }
						help={ __( 'Clients that support it show a confirmation before deleting, emptying or overwriting. Claude and ChatGPT also ask on their side.', 'concierge' ) }
						checked={ settings.confirm_destructive }
						onChange={ ( confirm_destructive ) => save( { confirm_destructive } ) }
					/>
					<ProtectedPicker state={ state } save={ save } />
					<fieldset>
						<legend>{ __( 'Content types AI clients can work on', 'concierge' ) }</legend>
						<p className="concierge__muted">{ __( 'None ticked means all of them.', 'concierge' ) }</p>
						{ state.post_types.map( ( t ) => (
							<CheckboxControl __nextHasNoMarginBottom key={ t.value } label={ t.label } checked={ settings.post_types.includes( t.value ) } onChange={ ( on ) => toggleIn( 'post_types', t.value, on ) } />
						) ) }
					</fieldset>
				</CardBody>
			</Card>

			<Card>
				<CardHeader><strong>{ __( 'Who and how much', 'concierge' ) }</strong></CardHeader>
				<CardBody className="concierge__stack">
					<fieldset>
						<legend>{ __( 'Roles that can connect AI clients', 'concierge' ) }</legend>
						<p className="concierge__muted">{ __( 'A client never gets more than its person could do in WordPress.', 'concierge' ) }</p>
						{ state.roles.map( ( r ) => (
							<CheckboxControl __nextHasNoMarginBottom key={ r.value } label={ r.label } checked={ settings.roles.includes( r.value ) } onChange={ ( on ) => toggleIn( 'roles', r.value, on ) } />
						) ) }
					</fieldset>
					<NumberField label={ __( 'Calls per minute, per connection', 'concierge' ) } help={ __( '0 means no limit.', 'concierge' ) } min={ 0 } max={ 10000 } value={ settings.rate_limit } onSave={ ( rate_limit ) => save( { rate_limit } ) } />
					<NumberField label={ __( 'Items in one bulk action', 'concierge' ) } min={ 1 } max={ 500 } value={ settings.bulk_limit } onSave={ ( bulk_limit ) => save( { bulk_limit } ) } />
				</CardBody>
			</Card>

			<Card>
				<CardHeader><strong>{ __( 'Network', 'concierge' ) }</strong></CardHeader>
				<CardBody className="concierge__stack">
					<LinesField
						label={ __( 'Allowed IP addresses', 'concierge' ) }
						help={ __( 'One address or range (CIDR) per line. Empty means any address.', 'concierge' ) }
						value={ settings.ip_allowlist }
						onSave={ ( ip_allowlist ) => save( { ip_allowlist } ) }
					/>
					<div className="concierge__buttons">
						{ Object.entries( state.ip_presets ).map( ( [ id, preset ] ) => (
							<Button key={ id } variant="secondary" size="small" onClick={ () => save( { ip_allowlist: [ ...new Set( [ ...settings.ip_allowlist, ...preset.ranges ] ) ] } ) }>
								{ sprintf( __( 'Add %s', 'concierge' ), preset.label ) }
							</Button>
						) ) }
					</div>
					<p className="concierge__muted">{ __( 'Claude.ai calls from Anthropic\'s published ranges. ChatGPT does not publish fixed ranges, and local tools call from your own address: add those too, or they will be refused.', 'concierge' ) }</p>
					<LinesField
						label={ __( 'Extra allowed origins', 'concierge' ) }
						help={ __( 'Browsers that call the endpoint send an Origin, and unknown ones are refused. Add the origin of a web-based client here (https://app.example.com).', 'concierge' ) }
						value={ settings.allowed_origins }
						rows={ 2 }
						onSave={ ( allowed_origins ) => save( { allowed_origins } ) }
					/>
				</CardBody>
			</Card>

			<Card>
				<CardHeader><strong>{ __( 'Sign-in', 'concierge' ) }</strong></CardHeader>
				<CardBody className="concierge__stack">
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Clients identified by URL (CIMD)', 'concierge' ) }
						help={ __( 'How Claude and ChatGPT introduce themselves today: the client is a web address that describes it.', 'concierge' ) }
						checked={ settings.cimd }
						onChange={ ( cimd ) => save( { cimd } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Clients that register themselves (DCR)', 'concierge' ) }
						help={ __( 'The older way, still used by many tools. Limited to 20 new unknown clients an hour.', 'concierge' ) }
						checked={ settings.dcr }
						onChange={ ( dcr ) => save( { dcr } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Only well-known clients', 'concierge' ) }
						help={ __( 'Claude, ChatGPT and local tools on this computer. Everything else is refused at sign-in.', 'concierge' ) }
						checked={ settings.trusted_clients_only }
						onChange={ ( trusted_clients_only ) => save( { trusted_clients_only } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Access tokens last', 'concierge' ) }
						value={ String( settings.access_ttl ) }
						options={ [
							{ value: '900', label: __( '15 minutes', 'concierge' ) },
							{ value: '3600', label: __( '1 hour', 'concierge' ) },
							{ value: '14400', label: __( '4 hours', 'concierge' ) },
							{ value: '86400', label: __( '1 day', 'concierge' ) },
						] }
						onChange={ ( v ) => save( { access_ttl: Number( v ) } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'A connection unused for this long signs out', 'concierge' ) }
						value={ String( settings.refresh_ttl ) }
						options={ [
							{ value: String( 7 * 86400 ), label: __( '7 days', 'concierge' ) },
							{ value: String( 30 * 86400 ), label: __( '30 days', 'concierge' ) },
							{ value: String( 90 * 86400 ), label: __( '90 days', 'concierge' ) },
							{ value: String( 365 * 86400 ), label: __( '1 year', 'concierge' ) },
						] }
						onChange={ ( v ) => save( { refresh_ttl: Number( v ) } ) }
					/>
				</CardBody>
			</Card>
		</div>
	);
}
