/**
 * Activity: every call AI clients made, what each one changed, and the undo button.
 * Proposals (edits to published content made in drafts-only mode) wait here for review.
 */
import { Fragment, useEffect, useState } from '@wordpress/element';
import { Button, Modal, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

import { del, errorMessage, exportUrl, formatAgo, formatDate, get, post } from '../api';
import { Card, Empty, Header, Loading, PageNotice, Pager, StatusBadge, common } from '../components';

const PER_PAGE = 50;

function Proposals( { setNotice } ) {
	const [ items, setItems ] = useState( null );
	const [ open, setOpen ] = useState( null );
	const load = () => get( '/proposals' ).then( ( r ) => setItems( r.proposals ) );
	useEffect( () => {
		load();
	}, [] );

	if ( ! items || items.length === 0 ) {
		return null;
	}
	const apply = ( p ) =>
		post( `/proposals/${ p.id }/apply` ).then( () => {
			setNotice( { status: 'success', text: sprintf( /* translators: %s: page title. */ __( 'Applied to “%s”. You can undo it from the log below.', 'concierge' ), p.original_title ) } );
			load();
		}, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );
	const discard = ( p ) =>
		del( `/proposals/${ p.id }` ).then( () => {
			setNotice( { status: 'success', text: __( 'Proposal discarded.', 'concierge' ) } );
			load();
		}, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );

	return (
		<Card
			flush
			className="concierge-card--attention"
			title={ sprintf( /* translators: %d: number of proposals. */ _n( '%d proposed change to review', '%d proposed changes to review', items.length, 'concierge' ), items.length ) }
			subtitle={ __( 'With “Drafts only” on, edits to published content wait here. Apply one to publish it; it can be undone like any change.', 'concierge' ) }
		>
			<ul className="concierge-proposals">
				{ items.map( ( p ) => (
					<li key={ p.id }>
						<div className="concierge-proposals__row">
							<div>
								<span className="concierge-table__primary">{ p.original_title }</span>
								<span className="concierge-table__secondary">{ sprintf( /* translators: %s: when. */ __( 'Proposed %s', 'concierge' ), formatAgo( p.modified ) ) }</span>
							</div>
							<div className="concierge-buttons">
								<Button variant="tertiary" size="compact" onClick={ () => setOpen( open === p.id ? null : p.id ) } aria-expanded={ open === p.id }>{ open === p.id ? __( 'Hide changes', 'concierge' ) : __( 'See changes', 'concierge' ) }</Button>
								<Button variant="tertiary" size="compact" href={ p.preview } target="_blank">{ __( 'Preview', 'concierge' ) }</Button>
								<Button variant="tertiary" size="compact" href={ p.edit }>{ __( 'Edit', 'concierge' ) }</Button>
								<Button variant="secondary" size="compact" isDestructive onClick={ () => discard( p ) }>{ __( 'Discard', 'concierge' ) }</Button>
								<Button variant="primary" size="compact" onClick={ () => apply( p ) }>{ __( 'Apply', 'concierge' ) }</Button>
							</div>
						</div>
						{ open === p.id && (
							p.diff
								? <div className="concierge-diff" dangerouslySetInnerHTML={ { __html: p.diff } } />
								: <p className="concierge-hint">{ __( 'The text is the same; only the title or settings differ.', 'concierge' ) }</p>
						) }
					</li>
				) ) }
			</ul>
		</Card>
	);
}

const statusFilters = () => [
	[ '', __( 'All', 'concierge' ) ],
	[ 'ok', __( 'Done', 'concierge' ) ],
	[ 'error', __( 'Failed', 'concierge' ) ],
	[ 'denied', __( 'Refused', 'concierge' ) ],
];

export default function Activity() {
	const [ filters, setFilters ] = useState( { status: '', tool: '', object: '' } );
	const [ applied, setApplied ] = useState( filters );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ open, setOpen ] = useState( {} );
	const [ busy, setBusy ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ conflict, setConflict ] = useState( null ); // { body, message }

	const load = () => get( '/activity', { ...applied, page, per_page: PER_PAGE } ).then( setData, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );
	useEffect( () => {
		load();
	}, [ page, applied ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const filter = ( next = filters ) => {
		setPage( 1 );
		setApplied( next );
	};

	const revert = ( body, force = false ) => {
		setBusy( JSON.stringify( body ) );
		post( '/activity/revert', { ...body, force } )
			.then( () => {
				setNotice( { status: 'success', text: __( 'Undone. The undo is in the log too, so it can be undone as well.', 'concierge' ) } );
				setConflict( null );
				load();
			}, ( e ) => {
				if ( e.code === 'changed_since' && ! force ) {
					setConflict( { body, message: e.message } );
					return;
				}
				setNotice( { status: 'error', text: errorMessage( e ) } );
			} )
			.finally( () => setBusy( null ) );
	};

	const pages = data ? Math.max( 1, Math.ceil( data.total / PER_PAGE ) ) : 1;
	const enter = ( e ) => e.key === 'Enter' && filter();

	return (
		<div className="concierge-app">
			<Header view="activity" title={ __( 'Activity', 'concierge' ) } actions={ <Button variant="secondary" href={ exportUrl( applied ) }>{ __( 'Export CSV', 'concierge' ) }</Button> } />
			<PageNotice notice={ notice } onRemove={ () => setNotice( null ) } />
			<Proposals setNotice={ setNotice } />

			<div className="concierge-toolbar">
				<div className="concierge-filters" role="tablist" aria-label={ __( 'Result', 'concierge' ) }>
					{ statusFilters().map( ( [ key, label ] ) => (
						<button
							key={ key || 'all' }
							type="button"
							role="tab"
							aria-selected={ applied.status === key }
							className={ 'concierge-filter' + ( applied.status === key ? ' is-active' : '' ) }
							onClick={ () => {
								const next = { ...filters, status: key };
								setFilters( next );
								filter( next );
							} }
						>
							{ label }
						</button>
					) ) }
				</div>
				<div className="concierge-toolbar__search">
					<TextControl { ...common } hideLabelFromVision label={ __( 'Tool', 'concierge' ) } placeholder={ __( 'Tool, e.g. content_update', 'concierge' ) } value={ filters.tool } onChange={ ( tool ) => setFilters( { ...filters, tool } ) } onKeyDown={ enter } />
					<TextControl { ...common } hideLabelFromVision label={ __( 'Object', 'concierge' ) } placeholder={ __( 'Object, e.g. post:42', 'concierge' ) } value={ filters.object } onChange={ ( object ) => setFilters( { ...filters, object } ) } onKeyDown={ enter } />
					<Button variant="secondary" __next40pxDefaultSize onClick={ () => filter() }>{ __( 'Filter', 'concierge' ) }</Button>
				</div>
			</div>

			<Card flush subtitle={ data && data.items.length > 0 ? __( 'AI clients can also undo their own changes with the change_revert tool: ask them to.', 'concierge' ) : null } title={ data && data.items.length > 0 ? sprintf( /* translators: %d: number of calls. */ _n( '%d call', '%d calls', data.total, 'concierge' ), data.total ) : null }>
				{ ! data && <Loading /> }
				{ data && data.items.length === 0 && (
					<Empty title={ __( 'Nothing here yet', 'concierge' ) }>{ __( 'Every call an AI client makes shows up here, with what it changed and a button to undo it.', 'concierge' ) }</Empty>
				) }
				{ data && data.items.length > 0 && (
					<table className="concierge-table concierge-log">
						<thead>
							<tr>
								<th>{ __( 'Tool', 'concierge' ) }</th>
								<th>{ __( 'Who', 'concierge' ) }</th>
								<th>{ __( 'When', 'concierge' ) }</th>
								<th>{ __( 'Result', 'concierge' ) }</th>
								<th className="is-actions"><span className="screen-reader-text">{ __( 'Actions', 'concierge' ) }</span></th>
							</tr>
						</thead>
						<tbody>
							{ data.items.map( ( row ) => {
								const undoable = row.changes.filter( ( c ) => ! c.reverted );
								return (
									<Fragment key={ row.id }>
										<tr className={ open[ row.id ] ? 'is-open' : '' }>
											<td>
												<code>{ row.tool }</code>
												<span className="concierge-table__secondary">
													{ row.changes.length > 0
														? sprintf( /* translators: %d: number of changes. */ _n( '%d change', '%d changes', row.changes.length, 'concierge' ), row.changes.length ) + ( undoable.length < row.changes.length ? ' · ' + __( 'undone', 'concierge' ) : '' )
														: ( row.status !== 'ok' && row.message ) || __( 'No changes', 'concierge' ) }
												</span>
											</td>
											<td>
												{ row.user }
												<span className="concierge-table__secondary">{ row.client || row.channel }</span>
											</td>
											<td title={ formatDate( row.created_at ) }>{ formatAgo( row.created_at ) }</td>
											<td><StatusBadge status={ row.status } /></td>
											<td className="is-actions">
												<div className="concierge-buttons">
													<Button variant="tertiary" size="small" onClick={ () => setOpen( { ...open, [ row.id ]: ! open[ row.id ] } ) } aria-expanded={ !! open[ row.id ] }>
														{ open[ row.id ] ? __( 'Less', 'concierge' ) : __( 'Details', 'concierge' ) }
													</Button>
													{ undoable.length > 0 && (
														<Button variant="secondary" size="small" isBusy={ busy === JSON.stringify( { log_id: row.id } ) } onClick={ () => revert( { log_id: row.id } ) }>
															{ __( 'Undo', 'concierge' ) }
														</Button>
													) }
												</div>
											</td>
										</tr>
										{ open[ row.id ] && (
											<tr className="concierge-log__details">
												<td colSpan={ 5 }>
													{ row.message && <p>{ row.message }</p> }
													{ row.changes.length > 0 && (
														<ul className="concierge-changes">
															{ row.changes.map( ( c ) => (
																<li key={ c.id }>
																	<span><code>{ c.object }</code> { c.summary }</span>
																	{ c.reverted
																		? <StatusBadge status="undone" />
																		: <Button variant="tertiary" size="small" isBusy={ busy === JSON.stringify( { change_id: c.id } ) } onClick={ () => revert( { change_id: c.id } ) }>{ __( 'Undo this', 'concierge' ) }</Button> }
																</li>
															) ) }
														</ul>
													) }
													{ row.arguments && <pre className="concierge-code">{ JSON.stringify( row.arguments, null, 2 ) }</pre> }
													<p className="concierge-hint">
														{ sprintf( /* translators: 1: duration, 2: channel, 3: IP address. */ __( '%1$d ms · %2$s · IP %3$s', 'concierge' ), row.duration_ms, row.channel, row.ip || '—' ) }
														{ row.objects.length > 0 && ' · ' + row.objects.join( ', ' ) }
													</p>
												</td>
											</tr>
										) }
									</Fragment>
								);
							} ) }
						</tbody>
					</table>
				) }
				{ data && <Pager page={ page } pages={ pages } onChange={ setPage } /> }
			</Card>

			{ conflict && (
				<Modal title={ __( 'Changed since', 'concierge' ) } onRequestClose={ () => setConflict( null ) } size="small">
					<p className="concierge-modal-lead">{ conflict.message }</p>
					<p>{ __( 'Undo anyway, overwriting the later changes?', 'concierge' ) }</p>
					<div className="concierge-modal-actions">
						<Button variant="tertiary" onClick={ () => setConflict( null ) }>{ __( 'Cancel', 'concierge' ) }</Button>
						<Button variant="primary" isDestructive onClick={ () => revert( conflict.body, true ) } isBusy={ !! busy } disabled={ !! busy }>{ __( 'Undo anyway', 'concierge' ) }</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
