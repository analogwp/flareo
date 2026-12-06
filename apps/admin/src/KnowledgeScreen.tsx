/**
 * Flareo AI → Knowledge (built to the design mockups): notes
 * The bot reads before it answers. A Alpha list-table with views, search and bulk actions; Edit, Add and Import in
 * side drawers; Delete in a confirm modal. Entries are plain Markdown, always shown as text (a textarea), never
 * rendered. Files are read in the browser; only their text is sent.
 */
import { useCallback, useEffect, useRef, useState, type DragEvent } from 'react';
import { chatbotUrl, del, errorField, errorText, get, post, put } from './api';
import {
	ACCEPT,
	MAX_BYTES,
	MAX_FILES,
	PROBLEM_TEXT,
	byteLength,
	countWords,
	formatWords,
	readKnowledgeFile,
	titleKey,
	type ReadFile,
} from './knowledge-files';
import type { KnowledgeEntry, KnowledgeImportResult, KnowledgeList } from './types';
import { AppNotices, Drawer, Icon, LoadError, Modal, Notice, Shell, SkeletonRows, Spinner, Toast, Toggle, focusOpener } from './ui';
import { IndexPanelView, LeftOutNotice, useIndexStatus } from './IndexStatus';
import { Select } from './Select';
import { __, _n, sprintf } from '@wordpress/i18n';

type Status = 'all' | 'active' | 'draft';
type Bulk = '' | 'activate' | 'draft' | 'delete';
type Panel = { kind: 'edit'; id: number } | { kind: 'new' } | { kind: 'import' } | null;

const VIEWS: { value: Status; label: string }[] = [
	{ value: 'all', label: __( 'All', 'flareo' ) },
	{ value: 'active', label: __( 'Active', 'flareo' ) },
	{ value: 'draft', label: __( 'Draft', 'flareo' ) },
];

const minute = ( t: string | null ) => ( t ? t.slice( 0, 16 ) : '' );
const day = ( t: string | null ) => ( t ? t.slice( 0, 10 ) : '' );
/* translators: %s: number of entries. */
const entries = ( n: number ) => sprintf( _n( '%s entry', '%s entries', n, 'flareo' ), n.toLocaleString() );

/** ?edit={id}: the deep link Conversations "Used:" opens. */
function editParam(): number {
	const v = Number( new URLSearchParams( window.location.search ).get( 'edit' ) );
	return Number.isInteger( v ) && v > 0 ? v : 0;
}
function clearEditParam() {
	const u = new URL( window.location.href );
	if ( ! u.searchParams.has( 'edit' ) ) return;
	u.searchParams.delete( 'edit' );
	window.history.replaceState( null, '', u.toString() );
}

export function KnowledgeScreen() {
	const [ status, setStatus ] = useState< Status >( 'all' );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState< KnowledgeList | null >( null );
	const [ error, setError ] = useState( '' );
	const [ selected, setSelected ] = useState< number[] >( [] );
	const [ bulk, setBulk ] = useState< Bulk >( '' );
	const [ panel, setPanel ] = useState< Panel >( () => ( editParam() ? { kind: 'edit', id: editParam() } : null ) );
	const [ deleting, setDeleting ] = useState< { ids: number[]; title?: string } | null >( null );
	const [ toast, setToast ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ tick, setTick ] = useState( 0 );

	const reload = useCallback( () => setTick( ( n ) => n + 1 ), [] );
	// The index status is shared by the Search index card and the D11 left-out warning; it is read again after any
	// change to the entries (saving, activating or deleting one changes what fits).
	const ixState = useIndexStatus();
	const ixReload = ixState.reload;
	useEffect( () => {
		if ( tick ) void ixReload();
	}, [ tick ] );

	useEffect( () => {
		const params = new URLSearchParams( { status, search: query, page: String( page ), per_page: '20' } );
		setError( '' );
		get< KnowledgeList >( `/admin/knowledge?${ params.toString() }` )
			.then( ( d ) => {
				setData( d );
				setSelected( ( s ) => s.filter( ( id ) => d.items.some( ( e ) => e.id === id ) ) );
			} )
			.catch( ( e ) => setError( errorText( e ) ) );
	}, [ status, query, page, tick ] );

	const closePanel = () => {
		setPanel( null );
		clearEditParam();
	};

	async function setEntryStatus( e: KnowledgeEntry, next: 'active' | 'draft' ) {
		setBusy( true );
		try {
			await put( `/admin/knowledge/${ e.id }`, { status: next } );
			setToast( next === 'active' ? /* translators: %s: entry title. */ sprintf( __( '“%s” is active.', 'flareo' ), e.title ) : /* translators: %s: entry title. */ sprintf( __( '“%s” moved to draft.', 'flareo' ), e.title ) );
			reload();
		} catch ( err ) {
			setError( errorText( err ) );
		} finally {
			setBusy( false );
		}
	}

	async function applyBulk( action: Bulk, ids: number[] ) {
		if ( ! action || ! ids.length ) return;
		if ( action === 'delete' ) {
			setDeleting( { ids } );
			return;
		}
		setBusy( true );
		try {
			const r = await post< { done: number[]; failed: { id: number }[] } >( '/admin/knowledge/bulk', { action, ids } );
			setToast( action === 'activate' ? /* translators: %s: number of entries. */ sprintf( _n( '%s entry made active.', '%s entries made active.', r.done.length, 'flareo' ), r.done.length.toLocaleString() ) : /* translators: %s: number of entries. */ sprintf( _n( '%s entry moved to draft.', '%s entries moved to draft.', r.done.length, 'flareo' ), r.done.length.toLocaleString() ) );
			setSelected( [] );
			setBulk( '' );
			reload();
		} catch ( err ) {
			setError( errorText( err ) );
		} finally {
			setBusy( false );
		}
	}

	async function confirmDelete() {
		if ( ! deleting ) return;
		setBusy( true );
		try {
			if ( deleting.ids.length === 1 && deleting.title !== undefined ) {
				await del( `/admin/knowledge/${ deleting.ids[ 0 ] }` );
				setToast( /* translators: %s: entry title. */ sprintf( __( '“%s” deleted.', 'flareo' ), deleting.title ) );
			} else {
				const r = await post< { done: number[] } >( '/admin/knowledge/bulk', { action: 'delete', ids: deleting.ids } );
				setToast( /* translators: %s: number of entries. */ sprintf( _n( '%s entry deleted.', '%s entries deleted.', r.done.length, 'flareo' ), r.done.length.toLocaleString() ) );
			}
			setSelected( ( s ) => s.filter( ( id ) => ! deleting.ids.includes( id ) ) );
			setBulk( '' );
			setDeleting( null );
			if ( panel?.kind === 'edit' && deleting.ids.includes( panel.id ) ) closePanel();
			reload();
		} catch ( err ) {
			setError( errorText( err ) );
			setDeleting( null );
		} finally {
			setBusy( false );
		}
	}

	const counts = data?.counts;
	const empty = !! data && data.counts.all === 0;
	const items = data?.items ?? [];
	const allChecked = items.length > 0 && items.every( ( e ) => selected.includes( e.id ) );

	return (
		<Shell tab="knowledge">
			<div className="plugin__body plugin__body--full">
				<AppNotices />
				{ /* D17: entries first; the search index in a sidebar, as on MCP Server → Connect (below the entries ≤ 960 px). */ }
				<div className="columns knowledge-columns">
				<div className="columns__main">
				<section className="card card--flush">
					<div className="card__header">
						<header className="page-header">
							<h2 className="page-header__title">{ __( 'Knowledge', 'flareo' ) }</h2>
							<p className="page-header__lead">{ __( 'Notes the chatbot reads before it answers: prices, policies, how-tos. Write them in Markdown, or import .md files.', 'flareo' ) }</p>
						</header>
						{ ! empty && (
							<div className="card__header-actions">
								<button className="button" type="button" onClick={ ( e ) => {
									focusOpener( e );
									setPanel( { kind: 'import' } );
								} }>
									{ __( 'Import files', 'flareo' ) }
								</button>
								<button className="button button--primary" type="button" onClick={ ( e ) => {
									focusOpener( e );
									setPanel( { kind: 'new' } );
								} }>
									{ __( 'Add entry', 'flareo' ) }
								</button>
							</div>
						) }
					</div>
					{ ( ixState.ix?.kb_left_out?.length ?? 0 ) > 0 && (
						<div className="knowledge__notice">
							<LeftOutNotice ix={ ixState.ix } onEdit={ ( id ) => setPanel( { kind: 'edit', id } ) } />
						</div>
					) }
					<div className="knowledge__notice">
						<Notice kind="warning">{ __( 'Active entries go to your AI provider with every question, whatever the search mode, and the bot can share anything in them with any visitor. Don\'t put passwords, internal contacts or anything private here.', 'flareo' ) }</Notice>
					</div>
					{ error && (
						<div className="knowledge__notice">
							<LoadError
								message={ error }
								onRetry={ () => {
									setError( '' );
									reload();
								} }
							/>
						</div>
					) }
					{ ! data && ! error && (
						<div className="knowledge__notice">
							<SkeletonRows rows={ 6 } label={ __( 'Loading entries', 'flareo' ) } />
						</div>
					) }
					{ empty ? (
						<div className="empty-state">
							<div className="empty-state__icon" aria-hidden="true">
								<Icon name="book" size="lg" />
							</div>
							<h3 className="empty-state__title">{ __( 'No knowledge yet', 'flareo' ) }</h3>
							<p className="empty-state__description">{ __( 'Add what the chatbot should know that your site\'s pages don\'t say: prices, policies, opening hours. Write an entry, or import the .md files you already have.', 'flareo' ) }</p>
							<div className="empty-state__actions">
								<button className="button" type="button" onClick={ ( e ) => {
									focusOpener( e );
									setPanel( { kind: 'import' } );
								} }>
									{ __( 'Import files', 'flareo' ) }
								</button>
								<button className="button button--primary" type="button" onClick={ ( e ) => {
									focusOpener( e );
									setPanel( { kind: 'new' } );
								} }>
									{ __( 'Add entry', 'flareo' ) }
								</button>
							</div>
						</div>
					) : (
						data && (
							<>
								<ul className="views" aria-label={ __( 'Filter by status', 'flareo' ) }>
									{ VIEWS.map( ( v ) => (
										<li key={ v.value } className="views__item">
											<a
												className={ `views__view${ v.value === status ? ' views__view--current' : '' }` }
												href="#"
												aria-current={ v.value === status ? 'true' : undefined }
												onClick={ ( e ) => {
													e.preventDefault();
													setStatus( v.value );
													setPage( 1 );
													setSelected( [] );
												} }
											>
												{ v.label } <span className="views__count">({ counts ? counts[ v.value ] : 0 })</span>
											</a>
										</li>
									) ) }
								</ul>
								<div className="list-table list-table--flush">
									<div className="list-table__toolbar">
										<form
											className="list-table__group"
											onSubmit={ ( e ) => {
												e.preventDefault();
												void applyBulk( bulk, selected );
											} }
										>
											<Select
												id="flareo-bulk"
												label={ __( 'Bulk actions', 'flareo' ) }
												ariaLabel={ __( 'Bulk actions', 'flareo' ) }
												value={ bulk }
												onChange={ ( v ) => setBulk( v as Bulk ) }
												options={ [
													{ value: '', label: __( 'Bulk actions', 'flareo' ) },
													{ value: 'activate', label: __( 'Make active', 'flareo' ) },
													{ value: 'draft', label: __( 'Move to draft', 'flareo' ) },
													{ value: 'delete', label: __( 'Delete', 'flareo' ) },
												] }
											/>
											<button className="button" type="submit" disabled={ busy || ! bulk || ! selected.length }>
												{ __( 'Apply', 'flareo' ) }
											</button>
										</form>
										<form
											className="list-table__group"
											role="search"
											onSubmit={ ( e ) => {
												e.preventDefault();
												setQuery( search.trim() );
												setPage( 1 );
												setSelected( [] );
											} }
										>
											<input className="field__input field__input--search" type="search" value={ search } onChange={ ( e ) => setSearch( e.target.value ) } placeholder={ __( 'Search knowledge', 'flareo' ) } aria-label={ __( 'Search titles and text', 'flareo' ) } />
											<button className="button" type="submit">
												{ __( 'Search', 'flareo' ) }
											</button>
										</form>
										<span className="list-table__count">{ entries( data.total ) }</span>
									</div>
									<div className="knowledge-table-wrap">
									<table className="list-table__table">
										<thead>
											<tr>
												<td className="list-table__check-cell">
													<input
														className="checkbox__input"
														type="checkbox"
														aria-label={ __( 'Select all', 'flareo' ) }
														checked={ allChecked }
														onChange={ ( e ) => setSelected( e.target.checked ? items.map( ( i ) => i.id ) : [] ) }
													/>
												</td>
												<th className="list-table__head-cell">{ __( 'Title', 'flareo' ) }</th>
												<th className="list-table__head-cell">{ __( 'Source', 'flareo' ) }</th>
												<th className="list-table__head-cell">{ __( 'Length', 'flareo' ) }</th>
												<th className="list-table__head-cell">{ __( 'Status', 'flareo' ) }</th>
												<th className="list-table__head-cell">{ __( 'Updated (UTC)', 'flareo' ) }</th>
											</tr>
										</thead>
										<tbody>
											{ items.length === 0 && (
												<tr className="list-table__row">
													<td className="list-table__cell" colSpan={ 6 }>
														{ query ? /* translators: %s: search text. */ sprintf( __( 'No entries match “%s”.', 'flareo' ), query ) : status === 'active' ? __( 'No active entries.', 'flareo' ) : __( 'No drafts.', 'flareo' ) }
													</td>
												</tr>
											) }
											{ items.map( ( e ) => (
												<tr key={ e.id } className="list-table__row">
													<td className="list-table__check-cell">
														<input
															className="checkbox__input"
															type="checkbox"
															aria-label={ /* translators: %s: entry title. */ sprintf( __( 'Select %s', 'flareo' ), e.title ) }
															checked={ selected.includes( e.id ) }
															onChange={ ( ev ) => setSelected( ( s ) => ( ev.target.checked ? [ ...s, e.id ] : s.filter( ( id ) => id !== e.id ) ) ) }
														/>
													</td>
													<td className="list-table__cell">
														<a
															className="list-table__primary"
															href={ chatbotUrl( 'knowledge', { edit: e.id } ) }
															onClick={ ( ev ) => {
																ev.preventDefault();
																focusOpener( ev );
																setPanel( { kind: 'edit', id: e.id } );
															} }
														>
															{ e.title }
														</a>
														{ /* D17: ≤ 600 px the Source, Length and Updated columns hide; their values show here instead. */ }
														<p className="knowledge__row-meta">{ [ e.source || __( 'Written here', 'flareo' ), formatWords( e.words ), minute( e.updated_at ) ].join( ' · ' ) }</p>
														<div className="list-table__actions">
															<a
																className="list-table__action"
																href="#"
																aria-label={ /* translators: %s: entry title. */ sprintf( __( 'Edit %s', 'flareo' ), e.title ) }
																onClick={ ( ev ) => {
																	ev.preventDefault();
																	focusOpener( ev );
																	setPanel( { kind: 'edit', id: e.id } );
																} }
															>
																{ __( 'Edit', 'flareo' ) }
															</a>
															<span className="list-table__actions-sep">|</span>
															<a
																className="list-table__action"
																href="#"
																aria-label={ e.status === 'active' ? /* translators: %s: entry title. */ sprintf( __( 'Move to draft: %s', 'flareo' ), e.title ) : /* translators: %s: entry title. */ sprintf( __( 'Make active: %s', 'flareo' ), e.title ) }
																onClick={ ( ev ) => {
																	ev.preventDefault();
																	if ( ! busy ) void setEntryStatus( e, e.status === 'active' ? 'draft' : 'active' );
																} }
															>
																{ e.status === 'active' ? __( 'Move to draft', 'flareo' ) : __( 'Make active', 'flareo' ) }
															</a>
															<span className="list-table__actions-sep">|</span>
															<a
																className="list-table__action list-table__action--danger"
																href="#"
																aria-label={ /* translators: %s: entry title. */ sprintf( __( 'Delete %s', 'flareo' ), e.title ) }
																onClick={ ( ev ) => {
																	ev.preventDefault();
																	focusOpener( ev );
																	setDeleting( { ids: [ e.id ], title: e.title } );
																} }
															>
																{ __( 'Delete', 'flareo' ) }
															</a>
														</div>
													</td>
													<td className="list-table__cell list-table__cell--muted">{ e.source || __( 'Written here', 'flareo' ) }</td>
													<td className="list-table__cell">{ formatWords( e.words ) }</td>
													<td className="list-table__cell">{ e.status === 'active' ? <span className="badge badge--success">{ __( 'Active', 'flareo' ) }</span> : <span className="badge">{ __( 'Draft', 'flareo' ) }</span> }</td>
													<td className="list-table__cell list-table__cell--muted">{ minute( e.updated_at ) }</td>
												</tr>
											) ) }
										</tbody>
									</table>
									</div>
									<div className="list-table__toolbar list-table__toolbar--bottom">
										<span className="list-table__count knowledge__footer">
											{ data.counts.active > 0
												? /* translators: 1: number of active entries, 2: their word count, e.g. "1,200 words". */ sprintf( _n( 'The chatbot uses the %1$s active entry · %2$s', 'The chatbot uses the %1$s active entries · %2$s', data.counts.active, 'flareo' ), data.counts.active.toLocaleString(), formatWords( data.active_words ) )
												: __( 'The chatbot doesn\'t use any entries yet. Make one active to use it.', 'flareo' ) }
										</span>
										{ data.pages > 1 && (
											<div className="list-table__pagination">
												<button className="button button--small" type="button" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>
													{ __( 'Previous', 'flareo' ) }
												</button>
												<span className="list-table__count">
													{ /* translators: 1: current page, 2: number of pages. */ sprintf( __( '%1$d of %2$d', 'flareo' ), page, data.pages ) }
												</span>
												<button className="button button--small" type="button" disabled={ page >= data.pages } onClick={ () => setPage( page + 1 ) }>
													{ __( 'Next', 'flareo' ) }
												</button>
											</div>
										) }
									</div>
								</div>
							</>
						)
					) }
				</section>
				</div>
				<aside className="columns__aside" aria-labelledby="flareo-index-title">
					{ /* A7: the search index (rest-v1 §3.1): mode, why, progress, Rebuild. */ }
					{ /* The aside is the landmark (named by the heading); the card stays a plain section, so it isn't named twice. */ }
					<section className="card index-card">
						<div className="card__header">
							<h2 className="card__title" id="flareo-index-title">
								{ __( 'Search index', 'flareo' ) }
							</h2>
						</div>
						<div className="card__body">
							<IndexPanelView state={ ixState } provider="" />
						</div>
					</section>
				</aside>
				</div>
			</div>
			{ toast && (
				<div className="knowledge__toast">
					<Toast text={ toast } onDone={ () => setToast( '' ) } />
				</div>
			) }
			{ panel?.kind === 'edit' && (
				<EntryDrawer
					key={ `edit-${ panel.id }` }
					id={ panel.id }
					onClose={ closePanel }
					onSaved={ ( t ) => {
						setToast( t );
						closePanel();
						reload();
					} }
					onDelete={ ( e ) => setDeleting( { ids: [ e.id ], title: e.title } ) }
				/>
			) }
			{ panel?.kind === 'new' && (
				<EntryDrawer
					key="new"
					onClose={ closePanel }
					onSaved={ ( t ) => {
						setToast( t );
						closePanel();
						reload();
					} }
				/>
			) }
			{ panel?.kind === 'import' && (
				<ImportDrawer
					onClose={ closePanel }
					onDone={ ( t, close ) => {
						setToast( t );
						if ( close ) closePanel();
						reload();
					} }
				/>
			) }
			{ deleting && (
				<Modal
					title={ deleting.title !== undefined ? __( 'Delete this entry?', 'flareo' ) : /* translators: %s: number of entries. */ sprintf( _n( 'Delete %s entry?', 'Delete %s entries?', deleting.ids.length, 'flareo' ), deleting.ids.length.toLocaleString() ) }
					onClose={ () => setDeleting( null ) }
					footer={
						<>
							<button className="button" type="button" onClick={ () => setDeleting( null ) }>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button className="button button--danger" type="button" disabled={ busy } onClick={ () => void confirmDelete() }>
								{ __( 'Delete', 'flareo' ) }
							</button>
						</>
					}
				>
					{ deleting.title !== undefined && <p className="knowledge__modal-name">“{ deleting.title }”</p> }
					{ _n( 'The chatbot stops using it at once. You cannot undo this. To keep it without using it, move it to draft.', 'The chatbot stops using them at once. You cannot undo this. To keep them without using them, move them to draft.', deleting.ids.length, 'flareo' ) }
				</Modal>
			) }
		</Shell>
	);
}

/** A file picker that reads one .md/.txt file in the browser. */
function FilePick( { label, hint, onRead }: { label: string; hint: string; onRead: ( f: ReadFile ) => void } ) {
	const [ problem, setProblem ] = useState( '' );
	return (
		<div className={ problem ? 'field field--error' : 'field' }>
			<span className="field__label">{ label }</span>
			<div className="upload">
				<input
					className="upload__input"
					type="file"
					accept={ ACCEPT }
					aria-label={ /* translators: %s: field label. */ sprintf( __( '%s: choose an .md or .txt file', 'flareo' ), label ) }
					onChange={ async ( e ) => {
						const file = e.target.files?.[ 0 ];
						e.target.value = '';
						if ( ! file ) return;
						const r = await readKnowledgeFile( file );
						setProblem( r.ok ? '' : /* translators: 1: file name, 2: the problem. */ sprintf( __( '%1$s: %2$s.', 'flareo' ), file.name, PROBLEM_TEXT[ r.problem ?? 'empty' ] ) );
						if ( r.ok ) onRead( r );
					} }
				/>
			</div>
			{ problem ? (
				<span className="field__message" role="alert">
					{ problem }
				</span>
			) : (
				<span className="field__hint">{ hint }</span>
			) }
		</div>
	);
}

/** Edit (with an id) or Add (without). */
function EntryDrawer( { id, onClose, onSaved, onDelete }: { id?: number; onClose: () => void; onSaved: ( toast: string ) => void; onDelete?: ( e: KnowledgeEntry ) => void } ) {
	const editing = id !== undefined;
	const [ entry, setEntry ] = useState< KnowledgeEntry | null >( null );
	const [ title, setTitle ] = useState( '' );
	const [ content, setContent ] = useState( '' );
	const [ active, setActive ] = useState( true );
	const [ source, setSource ] = useState< string | null >( null ); // a file picked in this drawer
	const [ errors, setErrors ] = useState< { title?: string; content?: string } >( {} );
	const [ failed, setFailed ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const titleRef = useRef< HTMLInputElement >( null );

	useEffect( () => {
		if ( ! editing ) return;
		get< KnowledgeEntry >( `/admin/knowledge/${ id }` )
			.then( ( e ) => {
				setEntry( e );
				setTitle( e.title );
				setContent( e.content ?? '' );
				setActive( e.status === 'active' );
			} )
			.catch( ( e ) => setFailed( ( e as { code?: string } )?.code === 'not_found' ? __( 'This entry no longer exists.', 'flareo' ) : errorText( e ) ) );
	}, [ editing, id ] );

	// The title field renders once the entry has loaded: move focus there then (the drawer focused Close first).
	useEffect( () => {
		if ( entry ) titleRef.current?.focus();
	}, [ entry ] );

	function check(): boolean {
		const next: typeof errors = {};
		if ( ! title.trim() ) next.title = __( 'Enter a title.', 'flareo' );
		else if ( title.trim().length > 200 ) next.title = __( 'Keep the title under 200 characters.', 'flareo' );
		if ( ! content.trim() ) next.content = __( 'Write what the chatbot should know.', 'flareo' );
		else if ( byteLength( content ) > MAX_BYTES ) next.content = __( 'Keep the content under 1 MB.', 'flareo' );
		setErrors( next );
		if ( next.title ) titleRef.current?.focus();
		else if ( next.content ) document.getElementById( editing ? 'flareo-kb-edit-content' : 'flareo-kb-new-content' )?.focus();
		return ! next.title && ! next.content;
	}

	async function save() {
		if ( ! check() ) return;
		setSaving( true );
		setFailed( '' );
		const body: Record< string, unknown > = { title: title.trim(), content, status: active ? 'active' : 'draft' };
		if ( source !== null ) body.source = source;
		try {
			if ( editing ) {
				await put( `/admin/knowledge/${ id }`, body );
				onSaved( /* translators: %s: entry title. */ sprintf( __( '“%s” saved.', 'flareo' ), title.trim() ) );
			} else {
				await post( '/admin/knowledge', body );
				onSaved( active ? /* translators: %s: entry title. */ sprintf( __( '“%s” added.', 'flareo' ), title.trim() ) : /* translators: %s: entry title. */ sprintf( __( '“%s” added as a draft.', 'flareo' ), title.trim() ) );
			}
		} catch ( e ) {
			const f = errorField( e );
			if ( f === 'title' || f === 'content' ) setErrors( { [ f ]: errorText( e ) } );
			else setFailed( errorText( e ) );
			setSaving( false );
		}
	}

	const prefix = editing ? 'flareo-kb-edit' : 'flareo-kb-new';
	const loading = editing && ! entry && ! failed;
	const words = countWords( content );

	return (
		<Drawer
			title={ editing ? __( 'Edit entry', 'flareo' ) : __( 'Add entry', 'flareo' ) }
			wide
			onClose={ onClose }
			footer={
				<>
					{ editing && entry && onDelete && (
						<button className="button button--link knowledge__delete" type="button" onClick={ () => onDelete( entry ) }>
							{ __( 'Delete', 'flareo' ) }
						</button>
					) }
					<button className="button" type="button" onClick={ onClose }>
						{ __( 'Cancel', 'flareo' ) }
					</button>
					<button className="button button--primary" type="button" disabled={ saving || loading || ( editing && ! entry ) } onClick={ () => void save() }>
						{ saving ? __( 'Saving…', 'flareo' ) : editing ? __( 'Save', 'flareo' ) : __( 'Add entry', 'flareo' ) }
					</button>
				</>
			}
		>
			{ failed && <Notice kind="danger">{ failed }</Notice> }
			{ loading ? (
				<Spinner />
			) : editing && ! entry ? null : (
				<>
					<div className="drawer__section">
						<div className="stack">
							{ ! editing && (
								<FilePick
									label={ __( 'Start from a file (optional)', 'flareo' ) }
									hint={ __( 'Fills the title and content from an .md file.', 'flareo' ) }
									onRead={ ( f ) => {
										setTitle( f.title );
										setContent( f.content );
										setSource( f.name );
										setErrors( {} );
									} }
								/>
							) }
							<div className={ errors.title ? 'field field--error' : 'field' }>
								<label className="field__label" htmlFor={ `${ prefix }-title` }>
									{ __( 'Title', 'flareo' ) }
								</label>
								<input
									ref={ titleRef }
									className="field__input"
									id={ `${ prefix }-title` }
									type="text"
									value={ title }
									maxLength={ 200 }
									placeholder={ editing ? undefined : __( 'For example: Opening hours', 'flareo' ) }
									aria-invalid={ errors.title ? 'true' : undefined }
									aria-describedby={ errors.title ? `${ prefix }-title-error ${ prefix }-title-hint` : `${ prefix }-title-hint` }
									data-autofocus
									onChange={ ( e ) => setTitle( e.target.value ) }
								/>
								{ errors.title && (
									<span className="field__message" id={ `${ prefix }-title-error` }>
										{ errors.title }
									</span>
								) }
								{ /* ARCH Q3: a cited entry shows to visitors as a source card with this title. */ }
								<span className="field__hint" id={ `${ prefix }-title-hint` }>
									{ __( 'Shown to visitors when cited.', 'flareo' ) }
								</span>
							</div>
							<div className={ errors.content ? 'field field--error' : 'field' }>
								<label className="field__label" htmlFor={ `${ prefix }-content` }>
									{ __( 'Content', 'flareo' ) }
								</label>
								<textarea
									className="field__textarea field__textarea--code"
									id={ `${ prefix }-content` }
									rows={ 14 }
									value={ content }
									spellCheck={ false }
									placeholder={ editing ? undefined : __( 'Write what the chatbot should know. Markdown works: # headings, lists, **bold**.', 'flareo' ) }
									aria-invalid={ errors.content ? 'true' : undefined }
									aria-describedby={ `${ prefix }-content-hint` }
									onChange={ ( e ) => setContent( e.target.value ) }
								/>
								{ errors.content ? (
									<span className="field__message" id={ `${ prefix }-content-hint` }>
										{ errors.content }
									</span>
								) : (
									<span className="field__hint" id={ `${ prefix }-content-hint` }>
										{ editing ? __( 'Markdown. The chatbot reads it as written.', 'flareo' ) : __( 'Short, clear facts work best. One topic per entry.', 'flareo' ) } { formatWords( words ) }.
									</span>
								) }
							</div>
							{ editing && (
								<FilePick
									label={ __( 'Replace from a file', 'flareo' ) }
									hint={ __( 'The file\'s text replaces the content above. Check it, then save.', 'flareo' ) }
									onRead={ ( f ) => {
										setContent( f.content );
										setSource( f.name );
										setErrors( {} );
									} }
								/>
							) }
						</div>
					</div>
					<div className="drawer__section">
						<h4 className="drawer__section-title">{ __( 'Status', 'flareo' ) }</h4>
						<Toggle label={ __( 'The chatbot uses this entry', 'flareo' ) } hint={ __( 'Turn off to keep it as a draft.', 'flareo' ) } checked={ active } onChange={ setActive } />
					</div>
					{ ( editing || source ) && (
						<div className="drawer__section">
							<h4 className="drawer__section-title">{ __( 'Source', 'flareo' ) }</h4>
							<p className="drawer__text">
								{ source
									? /* translators: %s: file name. */ sprintf( __( 'From %s. Save to keep it. Edits here do not change the file.', 'flareo' ), source )
									: entry && entry.source
										? entry.imported_at ? /* translators: 1: file name, 2: date. */ sprintf( __( 'Imported from %1$s on %2$s. Edits here do not change the file.', 'flareo' ), entry.source, day( entry.imported_at ) ) : /* translators: %s: file name. */ sprintf( __( 'Imported from %s. Edits here do not change the file.', 'flareo' ), entry.source )
										: __( 'Written here.', 'flareo' ) }
							</p>
						</div>
					) }
				</>
			) }
		</Drawer>
	);
}

interface Pending extends ReadFile {
	key: string;
	replaces: boolean;
	duplicate: boolean;
	use: boolean;
}

function ImportDrawer( { onClose, onDone }: { onClose: () => void; onDone: ( toast: string, close: boolean ) => void } ) {
	const [ titles, setTitles ] = useState< Set< string > | null >( null );
	const [ files, setFiles ] = useState< Pending[] >( [] );
	const [ active, setActive ] = useState( false );
	const [ over, setOver ] = useState( false );
	const [ tooMany, setTooMany ] = useState( 0 );
	const [ failed, setFailed ] = useState( '' );
	const [ refused, setRefused ] = useState< KnowledgeImportResult[] >( [] );
	const [ sending, setSending ] = useState( false );

	useEffect( () => {
		get< { id: number; title: string }[] >( '/admin/knowledge/titles' )
			.then( ( t ) => setTitles( new Set( t.map( ( x ) => titleKey( x.title ) ) ) ) )
			.catch( ( e ) => setFailed( errorText( e ) ) );
	}, [] );

	/** Re-derive "replaces" and in-batch duplicates (the later file of two with one title is left out). */
	const mark = useCallback(
		( list: Pending[] ): Pending[] => {
			const seen = new Set< string >();
			return list.map( ( f ) => {
				if ( ! f.ok ) return f;
				const k = titleKey( f.title );
				const duplicate = seen.has( k );
				seen.add( k );
				return { ...f, replaces: !! titles?.has( k ), duplicate, use: duplicate ? false : f.use };
			} );
		},
		[ titles ]
	);

	useEffect( () => setFiles( ( l ) => mark( l ) ), [ mark ] );

	async function add( list: FileList | File[] ) {
		const incoming = Array.from( list );
		const room = MAX_FILES - files.length;
		setTooMany( incoming.length > room ? incoming.length - Math.max( room, 0 ) : 0 );
		const read = await Promise.all( incoming.slice( 0, Math.max( room, 0 ) ).map( readKnowledgeFile ) );
		setRefused( [] );
		setFiles( ( l ) =>
			mark( [
				...l,
				...read.map( ( r, i ) => ( { ...r, key: `${ Date.now() }-${ i }-${ r.name }`, replaces: false, duplicate: false, use: r.ok } ) ),
			] )
		);
	}

	const usable = files.filter( ( f ) => f.ok && f.use );
	const replacing = usable.filter( ( f ) => f.replaces ).length;

	async function run() {
		if ( ! usable.length ) return;
		setSending( true );
		setFailed( '' );
		try {
			const r = await post< { results: KnowledgeImportResult[] } >( '/admin/knowledge/import', {
				files: usable.map( ( f ) => ( { name: f.name, title: f.title, content: f.content } ) ),
				active,
			} );
			const created = r.results.filter( ( x ) => x.result === 'created' ).length;
			const replaced = r.results.filter( ( x ) => x.result === 'replaced' ).length;
			const no = r.results.filter( ( x ) => x.result === 'refused' );
			const total = created + replaced;
			const summary =
				created && replaced
					? /* translators: 1: files imported, 2: of them new, 3: of them replacing an entry's text. */ sprintf( _n( 'Imported %1$s file: %2$s new, %3$s replaced.', 'Imported %1$s files: %2$s new, %3$s replaced.', total, 'flareo' ), total.toLocaleString(), created.toLocaleString(), replaced.toLocaleString() )
					: created
					? /* translators: 1: files imported, 2: of them new. */ sprintf( _n( 'Imported %1$s file: %2$s new.', 'Imported %1$s files: %2$s new.', total, 'flareo' ), total.toLocaleString(), created.toLocaleString() )
					: /* translators: 1: files imported, 2: of them replacing an entry's text. */ sprintf( _n( 'Imported %1$s file: %2$s replaced.', 'Imported %1$s files: %2$s replaced.', total, 'flareo' ), total.toLocaleString(), replaced.toLocaleString() );
			if ( no.length ) {
				// Keep the drawer open on what the server refused; the rest is done.
				setRefused( no );
				setFiles( ( l ) => l.filter( ( f ) => no.some( ( x ) => x.name === f.name ) ) );
				setSending( false );
				if ( created + replaced ) onDone( summary, false );
				return;
			}
			onDone( summary, true );
		} catch ( e ) {
			setFailed( errorText( e ) );
			setSending( false );
		}
	}

	const onDrop = ( e: DragEvent< HTMLLabelElement > ) => {
		e.preventDefault();
		setOver( false );
		if ( e.dataTransfer.files.length ) void add( e.dataTransfer.files );
	};

	return (
		<Drawer
			title={ __( 'Import files', 'flareo' ) }
			onClose={ onClose }
			footer={
				<>
					<button className="button" type="button" onClick={ onClose }>
						{ __( 'Cancel', 'flareo' ) }
					</button>
					<button className="button button--primary" type="button" disabled={ ! usable.length || sending || ! titles } onClick={ () => void run() }>
						{ sending ? __( 'Importing…', 'flareo' ) : /* translators: %s: number of files. */ sprintf( _n( 'Import %s file', 'Import %s files', usable.length, 'flareo' ), usable.length.toLocaleString() ) }
					</button>
				</>
			}
		>
			{ failed && <Notice kind="danger">{ failed }</Notice> }
			<div className="drawer__section">
				<label
					className={ `upload upload--dropzone${ over ? ' upload--over' : '' }` }
					onDragOver={ ( e ) => {
						e.preventDefault();
						setOver( true );
					} }
					onDragLeave={ () => setOver( false ) }
					onDrop={ onDrop }
				>
					<input
						className="upload__input"
						type="file"
						accept={ ACCEPT }
						multiple
						data-autofocus
						onChange={ ( e ) => {
							if ( e.target.files?.length ) void add( e.target.files );
							e.target.value = '';
						} }
					/>
					<Icon name="cloud-upload" size="lg" />
					<span className="upload__text">{ __( 'Choose .md files or drag them here', 'flareo' ) }</span>
					<span className="upload__hint">{ __( 'Each file becomes one entry. Up to 1 MB per file.', 'flareo' ) }</span>
				</label>
				<p className="drawer__text">{ __( 'The title comes from the file\'s first # heading, or from its name.', 'flareo' ) }</p>
				{ tooMany > 0 && <Notice kind="warning">{ /* translators: 1: files left out, 2: the most files at a time. */ sprintf( _n( '%1$s file was left out: up to %2$s files at a time.', '%1$s files were left out: up to %2$s files at a time.', tooMany, 'flareo' ), tooMany.toLocaleString(), MAX_FILES.toLocaleString() ) }</Notice> }
			</div>
			{ files.length > 0 && (
				<div className="drawer__section">
					<h4 className="drawer__section-title">{ /* translators: %s: number of files. */ sprintf( __( 'Ready to import (%s)', 'flareo' ), usable.length.toLocaleString() ) }</h4>
					<div className="stack stack--tight">
						{ files.map( ( f ) => (
							<label key={ f.key } className="checkbox checkbox--hint-below">
								<input
									className="checkbox__input"
									type="checkbox"
									checked={ f.ok && f.use }
									disabled={ ! f.ok || f.duplicate }
									onChange={ ( e ) => setFiles( ( l ) => l.map( ( x ) => ( x.key === f.key ? { ...x, use: e.target.checked } : x ) ) ) }
								/>
								<span>
									{ f.ok ? f.title : f.name }
									<span className="checkbox__hint">
										{ f.ok
											? /* translators: 1: file name, 2: word count, 3: what happens to it. */ sprintf( __( '%1$s · %2$s · %3$s', 'flareo' ), f.name, formatWords( f.words ), f.duplicate ? __( 'same title as a file above, left out', 'flareo' ) : f.replaces ? __( 'replaces the current text', 'flareo' ) : __( 'new', 'flareo' ) )
											: /* translators: 1: file name, 2: the problem. */ sprintf( __( '%1$s · can\'t import: %2$s', 'flareo' ), f.name, PROBLEM_TEXT[ f.problem ?? 'empty' ] ) }
									</span>
								</span>
							</label>
						) ) }
					</div>
					{ replacing > 0 && (
						<Notice kind="warning">
							{ /* translators: %s: number of files. */ sprintf( _n( '%s file has the same title as an entry. Importing replaces that entry’s text.', '%s files have the same title as entries. Importing replaces those entries’ text.', replacing, 'flareo' ), replacing.toLocaleString() ) }
						</Notice>
					) }
					{ refused.length > 0 && (
						<Notice kind="danger">
							{ /* translators: %s: list of files and reasons. */ sprintf( __( 'Not imported: %s.', 'flareo' ), refused.map( ( r ) => `${ r.name } (${ PROBLEM_TEXT[ r.reason ?? 'empty' ] ?? r.reason })` ).join( ', ' ) ) }
						</Notice>
					) }
				</div>
			) }
			<div className="drawer__section">
				<h4 className="drawer__section-title">{ __( 'Status', 'flareo' ) }</h4>
				<Toggle label={ __( 'Make new entries active', 'flareo' ) } hint={ __( 'Off: new entries start as drafts, so you can check them first.', 'flareo' ) } checked={ active } onChange={ setActive } />
			</div>
		</Drawer>
	);
}
