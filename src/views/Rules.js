/**
 * Rules: what AI clients are told, what they may touch, how much, from where, and how they
 * sign in. Sections on the side, one Save, like the siblings' Settings.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, ComboboxControl, SelectControl, TextControl, TextareaControl, ToggleControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

import { Card, Header, Loading, PageNotice, Sections, common, useSettings } from '../components';

const sectionList = () => [
	[ 'brief', __( 'Site brief', 'concierge' ) ],
	[ 'content', __( 'Content', 'concierge' ) ],
	[ 'people', __( 'People and limits', 'concierge' ) ],
	[ 'network', __( 'Network', 'concierge' ) ],
	[ 'signin', __( 'Sign-in', 'concierge' ) ],
];

const lines = ( text ) => text.split( /\n+/ ).map( ( l ) => l.trim() ).filter( Boolean );

/** A list edited as text, one item per line. */
function LinesField( { label, help, value, onChange, rows = 4 } ) {
	const [ text, setText ] = useState( value.join( '\n' ) );
	useEffect( () => {
		if ( lines( text ).join( '\n' ) !== value.join( '\n' ) ) {
			setText( value.join( '\n' ) );
		}
	}, [ value ] ); // eslint-disable-line react-hooks/exhaustive-deps
	return (
		<TextareaControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			rows={ rows }
			className="is-mono"
			value={ text }
			onChange={ ( t ) => {
				setText( t );
				onChange( lines( t ) );
			} }
		/>
	);
}

function NumberField( { label, help, value, min = 0, max, onChange } ) {
	return (
		<TextControl
			{ ...common }
			type="number"
			min={ min }
			max={ max }
			label={ label }
			help={ help }
			value={ String( value ) }
			onChange={ ( v ) => {
				const n = parseInt( v, 10 );
				onChange( Number.isNaN( n ) ? min : n );
			} }
		/>
	);
}

function Protected( { state, draft, set } ) {
	const [ known, setKnown ] = useState( state.protected );
	const [ options, setOptions ] = useState( [] );
	const ids = draft.protected_posts;

	const search = ( term ) => {
		if ( term.length < 2 ) {
			return;
		}
		apiFetch( { path: `/wp/v2/search?type=post&per_page=20&search=${ encodeURIComponent( term ) }` } ).then( ( res ) =>
			setOptions( res.filter( ( r ) => ! ids.includes( r.id ) ).map( ( r ) => ( { value: String( r.id ), label: `${ r.title || __( '(no title)', 'concierge' ) } (${ r.subtype })`, title: r.title, type: r.subtype } ) ) )
		);
	};

	return (
		<div>
			<ComboboxControl
				{ ...common }
				label={ __( 'Protected content', 'concierge' ) }
				help={ __( 'AI clients can read these but never change or delete them: the home page, legal pages, anything that must stay as it is.', 'concierge' ) }
				value={ null }
				options={ options }
				onFilterValueChange={ search }
				onChange={ ( value ) => {
					const picked = options.find( ( o ) => o.value === value );
					if ( picked ) {
						setKnown( [ ...known, { id: Number( value ), title: picked.title, type: picked.type } ] );
						set( { protected_posts: [ ...ids, Number( value ) ] } );
					}
				} }
			/>
			{ ids.length > 0 && (
				<ul className="concierge-chips">
					{ ids.map( ( id ) => {
						const p = known.find( ( k ) => k.id === id ) || { id, title: `#${ id }`, type: '' };
						return (
							<li key={ id }>
								<span>{ p.title || `#${ id }` } <span className="concierge-hint">{ p.type }</span></span>
								<Button size="small" icon="no-alt" label={ __( 'Remove', 'concierge' ) } onClick={ () => set( { protected_posts: ids.filter( ( x ) => x !== id ) } ) } />
							</li>
						);
					} ) }
				</ul>
			) }
		</div>
	);
}

export default function Rules() {
	const form = useSettings();
	const { state, draft, set, notice, setNotice, saveButton } = form;
	const toggleIn = ( key, value, on ) => {
		const list = new Set( draft[ key ] );
		if ( on ) {
			list.add( value );
		} else {
			list.delete( value );
		}
		set( { [ key ]: [ ...list ] } );
	};

	return (
		<div className="concierge-app">
			<Header view="rules" title={ __( 'Rules', 'concierge' ) } actions={ saveButton } />
			<PageNotice notice={ notice } onRemove={ () => setNotice( null ) } />
			{ ! draft ? <Loading /> : (
				<Sections sections={ sectionList() } label={ __( 'Rules sections', 'concierge' ) }>
					{ ( section ) => (
						<>
							{ section === 'brief' && (
								<>
									<Card title={ __( 'Site brief', 'concierge' ) } subtitle={ __( 'Tone, language, audience, house rules (“never publish without asking”, “British English”, “product names in bold”). Clients read it when they connect.', 'concierge' ) }>
										<TextareaControl __nextHasNoMarginBottom hideLabelFromVision label={ __( 'Site brief', 'concierge' ) } value={ draft.brief } onChange={ ( brief ) => set( { brief } ) } rows={ 12 } placeholder={ __( 'We write for small business owners, in a warm and plain tone…', 'concierge' ) } />
									</Card>
									<Card title={ __( 'What clients receive', 'concierge' ) } subtitle={ __( 'Your brief, plus the rules in force on this site. Updated when you save.', 'concierge' ) }>
										<pre className="concierge-code is-light">{ state.instructions }</pre>
									</Card>
								</>
							) }

							{ section === 'content' && (
								<Card title={ __( 'Content', 'concierge' ) } subtitle={ __( 'What AI clients may change, and how.', 'concierge' ) }>
									<div className="concierge-fields">
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Drafts only', 'concierge' ) }
											help={ __( 'AI clients never publish, and edits to published content arrive as proposals you review and apply. Deleting is refused.', 'concierge' ) }
											checked={ draft.draft_only }
											onChange={ ( draft_only ) => set( { draft_only } ) }
										/>
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Ask before destructive actions', 'concierge' ) }
											help={ __( 'Clients that support it show a confirmation before deleting, emptying or overwriting. Claude and ChatGPT also ask on their side.', 'concierge' ) }
											checked={ draft.confirm_destructive }
											onChange={ ( confirm_destructive ) => set( { confirm_destructive } ) }
										/>
										<Protected state={ state } draft={ draft } set={ set } />
										<fieldset className="concierge-checklist">
											<legend className="concierge-field__label">{ __( 'Content types AI clients can work on', 'concierge' ) }</legend>
											<p className="concierge-hint">{ __( 'None ticked means all of them.', 'concierge' ) }</p>
											{ state.post_types.map( ( t ) => (
												<CheckboxControl __nextHasNoMarginBottom key={ t.value } label={ t.label } checked={ draft.post_types.includes( t.value ) } onChange={ ( on ) => toggleIn( 'post_types', t.value, on ) } />
											) ) }
										</fieldset>
									</div>
								</Card>
							) }

							{ section === 'people' && (
								<Card title={ __( 'People and limits', 'concierge' ) } subtitle={ __( 'A client never gets more than its person could do in WordPress.', 'concierge' ) }>
									<div className="concierge-fields">
										<fieldset className="concierge-checklist">
											<legend className="concierge-field__label">{ __( 'Roles that can connect AI clients', 'concierge' ) }</legend>
											{ state.roles.map( ( r ) => (
												<CheckboxControl __nextHasNoMarginBottom key={ r.value } label={ r.label } checked={ draft.roles.includes( r.value ) } onChange={ ( on ) => toggleIn( 'roles', r.value, on ) } />
											) ) }
										</fieldset>
										<div className="concierge-fields concierge-fields--grid">
											<NumberField label={ __( 'Calls per minute, per connection', 'concierge' ) } help={ __( '0 means no limit.', 'concierge' ) } min={ 0 } max={ 10000 } value={ draft.rate_limit } onChange={ ( rate_limit ) => set( { rate_limit } ) } />
											<NumberField label={ __( 'Items in one bulk action', 'concierge' ) } min={ 1 } max={ 500 } value={ draft.bulk_limit } onChange={ ( bulk_limit ) => set( { bulk_limit } ) } />
										</div>
									</div>
								</Card>
							) }

							{ section === 'network' && (
								<Card title={ __( 'Network', 'concierge' ) } subtitle={ __( 'Where calls may come from.', 'concierge' ) }>
									<div className="concierge-fields">
										<LinesField
											label={ __( 'Allowed IP addresses', 'concierge' ) }
											help={ __( 'One address or range (CIDR) per line. Empty means any address.', 'concierge' ) }
											value={ draft.ip_allowlist }
											onChange={ ( ip_allowlist ) => set( { ip_allowlist } ) }
										/>
										<div className="concierge-buttons">
											{ Object.entries( state.ip_presets ).map( ( [ id, preset ] ) => (
												<Button key={ id } variant="secondary" size="compact" onClick={ () => set( { ip_allowlist: [ ...new Set( [ ...draft.ip_allowlist, ...preset.ranges ] ) ] } ) }>
													{ sprintf( /* translators: %s: a provider's name. */ __( 'Add %s', 'concierge' ), preset.label ) }
												</Button>
											) ) }
										</div>
										<p className="concierge-hint">{ __( 'Claude.ai calls from Anthropic’s published ranges. ChatGPT does not publish fixed ranges, and local tools call from your own address: add those too, or they will be refused.', 'concierge' ) }</p>
										<LinesField
											label={ __( 'Extra allowed origins', 'concierge' ) }
											help={ __( 'Browsers that call the endpoint send an Origin, and unknown ones are refused. Add the origin of a web-based client here (https://app.example.com).', 'concierge' ) }
											value={ draft.allowed_origins }
											rows={ 2 }
											onChange={ ( allowed_origins ) => set( { allowed_origins } ) }
										/>
									</div>
								</Card>
							) }

							{ section === 'signin' && (
								<Card title={ __( 'Sign-in', 'concierge' ) } subtitle={ __( 'Which apps may sign in, and for how long.', 'concierge' ) }>
									<div className="concierge-fields">
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Clients identified by URL (CIMD)', 'concierge' ) }
											help={ __( 'How Claude and ChatGPT introduce themselves today: the client is a web address that describes it.', 'concierge' ) }
											checked={ draft.cimd }
											onChange={ ( cimd ) => set( { cimd } ) }
										/>
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Clients that register themselves (DCR)', 'concierge' ) }
											help={ __( 'The older way, still used by many tools. Limited to 20 new unknown clients an hour.', 'concierge' ) }
											checked={ draft.dcr }
											onChange={ ( dcr ) => set( { dcr } ) }
										/>
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Only well-known clients', 'concierge' ) }
											help={ __( 'Claude, ChatGPT and local tools on this computer. Everything else is refused at sign-in.', 'concierge' ) }
											checked={ draft.trusted_clients_only }
											onChange={ ( trusted_clients_only ) => set( { trusted_clients_only } ) }
										/>
										<div className="concierge-fields concierge-fields--grid">
											<SelectControl
												{ ...common }
												label={ __( 'Access tokens last', 'concierge' ) }
												value={ String( draft.access_ttl ) }
												options={ [
													{ value: '900', label: __( '15 minutes', 'concierge' ) },
													{ value: '3600', label: __( '1 hour', 'concierge' ) },
													{ value: '14400', label: __( '4 hours', 'concierge' ) },
													{ value: '86400', label: __( '1 day', 'concierge' ) },
												] }
												onChange={ ( v ) => set( { access_ttl: Number( v ) } ) }
											/>
											<SelectControl
												{ ...common }
												label={ __( 'A connection unused for this long signs out', 'concierge' ) }
												value={ String( draft.refresh_ttl ) }
												options={ [
													{ value: String( 7 * 86400 ), label: __( '7 days', 'concierge' ) },
													{ value: String( 30 * 86400 ), label: __( '30 days', 'concierge' ) },
													{ value: String( 90 * 86400 ), label: __( '90 days', 'concierge' ) },
													{ value: String( 365 * 86400 ), label: __( '1 year', 'concierge' ) },
												] }
												onChange={ ( v ) => set( { refresh_ttl: Number( v ) } ) }
											/>
										</div>
									</div>
								</Card>
							) }
						</>
					) }
				</Sections>
			) }
		</div>
	);
}
