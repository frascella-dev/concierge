/**
 * Pieces shared by the views: the same header, cards and lists as Chiaro, Agenda and Postino.
 */
import { Children, useEffect, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { __, sprintf } from '@wordpress/i18n';

import { config, errorMessage, get, pageUrl, post } from './api';

/** Field props every form control gets: no bottom margin, the 40px size. */
export const common = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

const tabList = () => [
	[ 'overview', __( 'Overview', 'concierge' ) ],
	[ 'connect', __( 'Connect', 'concierge' ) ],
	[ 'connections', __( 'Connections', 'concierge' ) ],
	[ 'tools', __( 'Tools', 'concierge' ) ],
	[ 'activity', __( 'Activity', 'concierge' ) ],
	[ 'rules', __( 'Rules', 'concierge' ) ],
	[ 'settings', __( 'Settings', 'concierge' ) ],
];

/** While AI access is paused, every page says so and offers to resume it. */
function Paused() {
	const [ busy, setBusy ] = useState( false );
	if ( config.enabled !== false ) {
		return null;
	}
	const resume = () => {
		setBusy( true );
		post( '/settings', { enabled: true } ).then( () => window.location.reload(), () => setBusy( false ) );
	};
	return (
		<Notice status="warning" isDismissible={ false } className="concierge-notice concierge-paused">
			<span>{ __( 'AI access is paused: every call from AI apps is refused until you resume it.', 'concierge' ) }</span>
			<Button variant="primary" size="compact" onClick={ resume } isBusy={ busy } disabled={ busy }>{ __( 'Resume AI access', 'concierge' ) }</Button>
		</Notice>
	);
}

/** The header: icon, name, the page's title, and the views as tabs. */
export function Header( { view, title, actions } ) {
	return (
		<>
			<header className="concierge-header">
				<div className="concierge-header__top">
					<div className="concierge-brand">
						<img src={ config.icon } alt="" width="44" height="44" />
						<div>
							<span className="concierge-brand__kicker">
								{ sprintf(
									/* translators: %s: site name. */
									__( 'Concierge · %s', 'concierge' ),
									config.site
								) }
							</span>
							<h1 className="concierge-brand__title">{ title }</h1>
						</div>
					</div>
					{ actions && <div className="concierge-header__actions">{ actions }</div> }
				</div>
				<nav className="concierge-tabs" aria-label={ __( 'Concierge sections', 'concierge' ) }>
					{ tabList().map( ( [ key, label ] ) => (
						<a
							key={ key }
							href={ pageUrl( key ) }
							className={ 'concierge-tab' + ( key === view ? ' is-active' : '' ) }
							aria-current={ key === view ? 'page' : undefined }
						>
							{ label }
						</a>
					) ) }
				</nav>
			</header>
			<Paused />
		</>
	);
}

export function Card( { title, subtitle, actions, children, className = '', flush = false } ) {
	return (
		<section className={ `concierge-card ${ className }` }>
			{ ( title || actions ) && (
				<div className="concierge-card__head">
					<div>
						{ title && <h2 className="concierge-card__title">{ title }</h2> }
						{ subtitle && <p className="concierge-card__subtitle">{ subtitle }</p> }
					</div>
					{ actions && <div className="concierge-card__actions">{ actions }</div> }
				</div>
			) }
			{ Children.toArray( children ).length > 0 && (
				<div className={ flush ? 'concierge-card__body is-flush' : 'concierge-card__body' }>{ children }</div>
			) }
		</section>
	);
}

export function Loading( { label = __( 'Loading…', 'concierge' ) } ) {
	return (
		<div className="concierge-loading">
			<Spinner />
			<span>{ label }</span>
		</div>
	);
}

export function Empty( { title, children, action } ) {
	return (
		<div className="concierge-empty">
			<p className="concierge-empty__title">{ title }</p>
			{ children && <p className="concierge-empty__text">{ children }</p> }
			{ action }
		</div>
	);
}

/** A pill: `tone` is one of neutral, good, warn, bad, brand. */
export function Badge( { tone = 'neutral', children, title } ) {
	return <span className={ `concierge-badge is-${ tone }` } title={ title }>{ children }</span>;
}

/** What a logged call ended as. */
export function StatusBadge( { status } ) {
	const map = {
		ok: [ 'good', __( 'Done', 'concierge' ) ],
		error: [ 'bad', __( 'Failed', 'concierge' ) ],
		denied: [ 'warn', __( 'Refused', 'concierge' ) ],
		undone: [ 'neutral', __( 'Undone', 'concierge' ) ],
	};
	const [ tone, label ] = map[ status ] || [ 'neutral', status ];
	return <Badge tone={ tone }>{ label }</Badge>;
}

export function Copy( { text, label, variant = 'secondary', size } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( text, () => {
		setCopied( true );
		setTimeout( () => setCopied( false ), 1500 );
	} );
	return <Button variant={ variant } size={ size } ref={ ref }>{ copied ? __( 'Copied', 'concierge' ) : label ?? __( 'Copy', 'concierge' ) }</Button>;
}

/** Previous / next for a paged list, with where you are. Nothing when there is one page. */
export function Pager( { page, pages, onChange } ) {
	if ( ! pages || pages <= 1 ) {
		return null;
	}
	return (
		<div className="concierge-pager">
			<span>{ sprintf( /* translators: 1: page, 2: pages. */ __( 'Page %1$d of %2$d', 'concierge' ), page, pages ) }</span>
			<div>
				<Button variant="secondary" size="small" disabled={ page <= 1 } onClick={ () => onChange( page - 1 ) }>{ __( 'Newer', 'concierge' ) }</Button>
				<Button variant="secondary" size="small" disabled={ page >= pages } onClick={ () => onChange( page + 1 ) }>{ __( 'Older', 'concierge' ) }</Button>
			</div>
		</div>
	);
}

/** Sections on the side, one at a time, remembered in the URL's hash: the siblings' Settings. */
export function Sections( { sections, label, children } ) {
	const keys = sections.map( ( [ key ] ) => key );
	const fromHash = window.location.hash.slice( 1 );
	const [ section, setSection ] = useState( keys.includes( fromHash ) ? fromHash : keys[ 0 ] );
	useEffect( () => {
		window.history.replaceState( {}, '', `#${ section }` );
	}, [ section ] );
	return (
		<div className="concierge-settings">
			<nav className="concierge-side" aria-label={ label }>
				{ sections.map( ( [ key, name ] ) => (
					<button key={ key } type="button" className={ 'concierge-side__item' + ( section === key ? ' is-active' : '' ) } aria-current={ section === key ? 'true' : undefined } onClick={ () => setSection( key ) }>{ name }</button>
				) ) }
			</nav>
			<div className="concierge-settings__main">{ children( section ) }</div>
		</div>
	);
}

/**
 * The settings, as a draft saved with one button: what Rules and Settings edit.
 * Returns everything a view needs to show the form, the Save button and the notice.
 */
export function useSettings() {
	const [ state, setState ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		get( '/state' ).then( ( s ) => {
			setState( s );
			setDraft( JSON.parse( JSON.stringify( s.settings ) ) );
		}, ( e ) => setNotice( { status: 'error', text: errorMessage( e ) } ) );
	}, [] );

	const set = ( patch ) => setDraft( ( d ) => ( { ...d, ...patch } ) );
	const dirty = !! state && JSON.stringify( state.settings ) !== JSON.stringify( draft );
	const save = async () => {
		setBusy( true );
		try {
			// Only what changed here: a switch flipped on another page since stays as it is.
			const changed = Object.fromEntries( Object.entries( draft ).filter( ( [ k, v ] ) => JSON.stringify( v ) !== JSON.stringify( state.settings[ k ] ) ) );
			const res = await post( '/settings', changed );
			setState( ( s ) => ( { ...s, settings: res.settings, instructions: res.instructions } ) );
			setDraft( JSON.parse( JSON.stringify( res.settings ) ) );
			setNotice( { status: 'success', text: __( 'Settings saved.', 'concierge' ) } );
		} catch ( e ) {
			setNotice( { status: 'error', text: errorMessage( e ) } );
		}
		setBusy( false );
	};

	// Leaving with unsaved changes asks first, as Postino's composer does.
	useEffect( () => {
		const warn = ( e ) => {
			if ( dirty ) {
				e.preventDefault();
				e.returnValue = '';
			}
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	const saveButton = state && (
		<Button variant="primary" onClick={ save } isBusy={ busy } disabled={ busy || ! dirty }>
			{ dirty ? __( 'Save changes', 'concierge' ) : __( 'Saved', 'concierge' ) }
		</Button>
	);

	return { state, draft, set, dirty, save, busy, notice, setNotice, saveButton };
}

/** The notice under the header: success or error, dismissible. */
export function PageNotice( { notice, onRemove } ) {
	if ( ! notice ) {
		return null;
	}
	return <Notice status={ notice.status } onRemove={ onRemove } className="concierge-notice">{ notice.text }</Notice>;
}
