/**
 * Activity: every call AI clients made, what each one changed, and the undo button.
 * Proposals (edits to published content made in drafts-only mode) wait here for review.
 */
import { useState, useEffect, Fragment } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, SelectControl, TextControl, Spinner, Notice } from '@wordpress/components';
import { __, sprintf, _n } from '@wordpress/i18n';
import { get, post, del, exportUrl } from '../api';
import { when } from './connections';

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
		post( `/proposals/${ p.id }/apply` )
			.then( () => {
				setNotice( { status: 'success', text: sprintf( __( 'Applied to “%s”. You can undo it from the log below.', 'concierge' ), p.original_title ) } );
				load();
			} )
			.catch( ( e ) => setNotice( { status: 'error', text: e.message } ) );
	const discard = ( p ) =>
		del( `/proposals/${ p.id }` )
			.then( () => {
				setNotice( { status: 'success', text: __( 'Proposal discarded.', 'concierge' ) } );
				load();
			} )
			.catch( ( e ) => setNotice( { status: 'error', text: e.message } ) );

	return (
		<Card className="concierge__proposals">
			<CardHeader>
				<strong>{ sprintf( _n( '%d proposed change to review', '%d proposed changes to review', items.length, 'concierge' ), items.length ) }</strong>
			</CardHeader>
			<CardBody>
				<ul className="concierge__list">
					{ items.map( ( p ) => (
						<li key={ p.id }>
							<div className="concierge__row">
								<div>
									<strong>{ p.original_title }</strong>
									<div className="concierge__muted">{ sprintf( __( 'Proposed %s', 'concierge' ), when( p.modified ) ) }</div>
								</div>
								<div className="concierge__buttons">
									<Button variant="tertiary" onClick={ () => setOpen( open === p.id ? null : p.id ) }>{ open === p.id ? __( 'Hide changes', 'concierge' ) : __( 'See changes', 'concierge' ) }</Button>
									<Button variant="tertiary" href={ p.preview } target="_blank">{ __( 'Preview', 'concierge' ) }</Button>
									<Button variant="tertiary" href={ p.edit }>{ __( 'Edit', 'concierge' ) }</Button>
									<Button variant="secondary" isDestructive onClick={ () => discard( p ) }>{ __( 'Discard', 'concierge' ) }</Button>
									<Button variant="primary" onClick={ () => apply( p ) }>{ __( 'Apply', 'concierge' ) }</Button>
								</div>
							</div>
							{ open === p.id && (
								p.diff
									? <div className="concierge__diff" dangerouslySetInnerHTML={ { __html: p.diff } } />
									: <p className="concierge__muted">{ __( 'The text is the same; only the title or settings differ.', 'concierge' ) }</p>
							) }
						</li>
					) ) }
				</ul>
			</CardBody>
		</Card>
	);
}

function Status( { status } ) {
	const labels = { ok: __( 'done', 'concierge' ), error: __( 'failed', 'concierge' ), denied: __( 'refused', 'concierge' ) };
	return <span className={ `concierge__tag is-${ status }` }>{ labels[ status ] ?? status }</span>;
}

export default function Activity( { setNotice } ) {
	const [ filters, setFilters ] = useState( { status: '', tool: '', object: '' } );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ open, setOpen ] = useState( {} );
	const [ busy, setBusy ] = useState( null );

	const query = { ...filters, page, per_page: PER_PAGE };
	const load = () => get( '/activity', query ).then( setData ).catch( ( e ) => setNotice( { status: 'error', text: e.message } ) );
	useEffect( () => {
		load();
	}, [ page, filters.status ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const revert = ( body, force = false ) => {
		setBusy( JSON.stringify( body ) );
		post( '/activity/revert', { ...body, force } )
			.then( () => {
				setNotice( { status: 'success', text: __( 'Undone. The undo is in the log too, so it can be undone as well.', 'concierge' ) } );
				load();
			} )
			.catch( ( e ) => {
				if ( e.code === 'changed_since' && ! force ) {
					// eslint-disable-next-line no-alert
					if ( window.confirm( `${ e.message }\n\n${ __( 'Undo anyway, overwriting the later changes?', 'concierge' ) }` ) ) {
						revert( body, true );
						return;
					}
				}
				setNotice( { status: 'error', text: e.message } );
			} )
			.finally( () => setBusy( null ) );
	};

	const pages = data ? Math.max( 1, Math.ceil( data.total / PER_PAGE ) ) : 1;

	return (
		<>
			<Proposals setNotice={ setNotice } />
			<Card>
				<CardHeader>
					<div className="concierge__toolbar concierge__filters">
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Result', 'concierge' ) }
							value={ filters.status }
							options={ [
								{ value: '', label: __( 'All', 'concierge' ) },
								{ value: 'ok', label: __( 'Done', 'concierge' ) },
								{ value: 'error', label: __( 'Failed', 'concierge' ) },
								{ value: 'denied', label: __( 'Refused', 'concierge' ) },
							] }
							onChange={ ( status ) => {
								setPage( 1 );
								setFilters( { ...filters, status } );
							} }
						/>
						<TextControl __nextHasNoMarginBottom label={ __( 'Tool', 'concierge' ) } placeholder="content_update" value={ filters.tool } onChange={ ( tool ) => setFilters( { ...filters, tool } ) } onKeyDown={ ( e ) => e.key === 'Enter' && ( setPage( 1 ), load() ) } />
						<TextControl __nextHasNoMarginBottom label={ __( 'Object', 'concierge' ) } placeholder="post:42" value={ filters.object } onChange={ ( object ) => setFilters( { ...filters, object } ) } onKeyDown={ ( e ) => e.key === 'Enter' && ( setPage( 1 ), load() ) } />
						<Button variant="secondary" onClick={ () => {
							setPage( 1 );
							load();
						} }>{ __( 'Filter', 'concierge' ) }</Button>
						<Button variant="tertiary" href={ exportUrl( filters ) }>{ __( 'Export CSV', 'concierge' ) }</Button>
					</div>
				</CardHeader>
				<CardBody>
					{ ! data && <Spinner /> }
					{ data && data.items.length === 0 && <p className="concierge__muted">{ __( 'Nothing yet. Every call an AI client makes will show up here.', 'concierge' ) }</p> }
					{ data && data.items.length > 0 && (
						<table className="concierge__table concierge__log">
							<thead>
								<tr>
									<th>{ __( 'When', 'concierge' ) }</th>
									<th>{ __( 'Who', 'concierge' ) }</th>
									<th>{ __( 'Tool', 'concierge' ) }</th>
									<th>{ __( 'Result', 'concierge' ) }</th>
									<th>{ __( 'Changes', 'concierge' ) }</th>
									<th />
								</tr>
							</thead>
							<tbody>
								{ data.items.map( ( row ) => {
									const undoable = row.changes.filter( ( c ) => ! c.reverted );
									return (
										<Fragment key={ row.id }>
											<tr className={ open[ row.id ] ? 'is-open' : '' }>
												<td title={ row.created_at + ' UTC' }>{ when( row.created_at ) }</td>
												<td>
													{ row.user }
													<div className="concierge__muted">{ row.client || row.channel }</div>
												</td>
												<td><code>{ row.tool }</code></td>
												<td>
													<Status status={ row.status } />
													{ row.status !== 'ok' && row.message && <div className="concierge__muted concierge__clip">{ row.message }</div> }
												</td>
												<td>
													{ row.changes.length > 0
														? sprintf( _n( '%d change', '%d changes', row.changes.length, 'concierge' ), row.changes.length ) + ( undoable.length < row.changes.length ? ' · ' + __( 'undone', 'concierge' ) : '' )
														: '—' }
												</td>
												<td className="concierge__actions">
													<Button variant="tertiary" size="small" onClick={ () => setOpen( { ...open, [ row.id ]: ! open[ row.id ] } ) }>
														{ open[ row.id ] ? __( 'Less', 'concierge' ) : __( 'Details', 'concierge' ) }
													</Button>
													{ undoable.length > 0 && (
														<Button variant="secondary" size="small" isBusy={ busy === JSON.stringify( { log_id: row.id } ) } onClick={ () => revert( { log_id: row.id } ) }>
															{ __( 'Undo', 'concierge' ) }
														</Button>
													) }
												</td>
											</tr>
											{ open[ row.id ] && (
												<tr className="concierge__details">
													<td colSpan={ 6 }>
														{ row.message && <p>{ row.message }</p> }
														{ row.changes.length > 0 && (
															<ul className="concierge__list">
																{ row.changes.map( ( c ) => (
																	<li key={ c.id } className="concierge__row">
																		<span><code>{ c.object }</code> { c.summary }</span>
																		{ c.reverted
																			? <span className="concierge__tag">{ __( 'undone', 'concierge' ) }</span>
																			: <Button variant="tertiary" size="small" isBusy={ busy === JSON.stringify( { change_id: c.id } ) } onClick={ () => revert( { change_id: c.id } ) }>{ __( 'Undo this', 'concierge' ) }</Button> }
																	</li>
																) ) }
															</ul>
														) }
														{ row.arguments && <pre>{ JSON.stringify( row.arguments, null, 2 ) }</pre> }
														<p className="concierge__muted">
															{ sprintf( __( '%1$d ms · %2$s · IP %3$s', 'concierge' ), row.duration_ms, row.channel, row.ip || '—' ) }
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
					{ data && pages > 1 && (
						<div className="concierge__pager">
							<Button variant="tertiary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>{ __( 'Newer', 'concierge' ) }</Button>
							<span className="concierge__muted">{ sprintf( __( 'Page %1$d of %2$d', 'concierge' ), page, pages ) }</span>
							<Button variant="tertiary" disabled={ page >= pages } onClick={ () => setPage( page + 1 ) }>{ __( 'Older', 'concierge' ) }</Button>
						</div>
					) }
					{ data && data.items.length > 0 && <Notice status="info" isDismissible={ false } className="concierge__hint">{ __( 'AI clients can also undo their own changes with the change_revert tool: ask them to.', 'concierge' ) }</Notice> }
				</CardBody>
			</Card>
		</>
	);
}
