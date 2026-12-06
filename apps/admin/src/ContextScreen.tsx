/**
 * 1.1 D19 (DSGN ia-d19-spec; SMM 18 §9): Context (`page=flareo-context`, Core), where the AI's context lives. Tabs
 * Abilities · Skills · Rules (owner: Skills and Rules are "Coming soon" cards in 1.1). Abilities: every ability Flareo AI offers, grouped by area, with what it does, the access
 * it needs and whether Drafts only allows it. Read-only, with search (label, id and description; case and accents
 * ignored). Below it, administrators get the Other plugins' abilities switch and list (moved from MCP Server → Safety).
 * Data: GET /admin/context/abilities (WPD); works with MCP Server off (the list is for reference).
 */
import { useEffect, useMemo, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { contextUrl, errorText, get, mcpOn, post, type ContextTab } from './api';
import { McpOff } from './McpScreen';
import type { ContextAbility, OthersState } from './types';
import { AppNotices, Icon, PageNav, LoadError, Notice, Shell, SkeletonRows, Toast, Toggle } from './ui';

/**
 * SMM 18 §9 group headings, in DSGN's order, each with the server's areas (WPD: the 4b/PR 5 groups) it holds. The
 * server lists only areas this site has (woo with WooCommerce, chatbot with AI Chatbot on). An area it adds later
 * shows under its own key, last.
 */
const GROUPS: { id: string; label: string; areas: string[] }[] = [
	{ id: 'posts', label: __( 'Posts and pages', 'flareo' ), areas: [ 'posts' ] },
	{ id: 'seo', label: __( 'SEO', 'flareo' ), areas: [ 'seo' ] },
	{ id: 'woo', label: __( 'WooCommerce products', 'flareo' ), areas: [ 'woo' ] },
	{ id: 'media', label: __( 'Media', 'flareo' ), areas: [ 'media' ] },
	{ id: 'terms', label: __( 'Categories, tags, menus and comments', 'flareo' ), areas: [ 'terms', 'menus', 'comments' ] },
	{ id: 'plugins', label: __( 'Plugins and themes', 'flareo' ), areas: [ 'plugins' ] },
	{ id: 'users', label: __( 'Users', 'flareo' ), areas: [ 'users' ] },
	{ id: 'site', label: __( 'Site info and settings', 'flareo' ), areas: [ 'site' ] },
	{ id: 'chatbot', label: __( 'Chatbot', 'flareo' ), areas: [ 'chatbot' ] },
];
const ACCESS: Record< string, [ string, string ] > = {
	view: [ 'badge', __( 'View', 'flareo' ) ],
	edit: [ 'badge badge--accent', __( 'Edit', 'flareo' ) ],
	permanent: [ 'badge badge--warning', __( 'Permanent', 'flareo' ) ],
};
/** With Drafts only: the word, its screen-reader suffix is added at render. */
const DRAFTS: Record< string, [ string, string ] > = {
	allowed: [ 'yes', __( 'Allowed', 'flareo' ) ],
	drafts: [ 'part', __( 'Drafts only', 'flareo' ) ],
	not_allowed: [ 'no', __( 'Not allowed', 'flareo' ) ],
};

/** Lowercased, accents off: "Café" → "cafe". */
const fold = ( s: string ) => s.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();

/** Context → Abilities: the list (or the MCP-off card) and, below, the other plugins' card. */
function AbilitiesTab( { setToast }: { setToast: ( t: string ) => void } ) {
	const [ items, setItems ] = useState< ContextAbility[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ query, setQuery ] = useState( '' );
	useEffect( () => {
		if ( ! mcpOn() ) return; // The registry is MCP Server's code: with it off there is nothing to list (D11).
		get< { items: ContextAbility[] } | ContextAbility[] >( '/admin/context/abilities' ).then(
			( r ) => setItems( Array.isArray( r ) ? r : r?.items ?? [] ),
			( e ) => setError( errorText( e ) )
		);
	}, [ attempt ] );
	const keys = useMemo( () => ( items ?? [] ).map( ( a ) => fold( `${ a.label } ${ a.name } ${ a.description }` ) ), [ items ] );
	const q = fold( query.trim() );
	const groups = useMemo( () => {
		const hits = ( items ?? [] ).filter( ( a, i ) => ! q || keys[ i ].includes( q ) );
		const known = GROUPS.map( ( g ) => ( { id: g.id, label: g.label, rows: hits.filter( ( a ) => g.areas.includes( a.area ) ) } ) );
		const extra = Array.from( new Set( hits.map( ( a ) => a.area ).filter( ( id ) => ! GROUPS.some( ( g ) => g.areas.includes( id ) ) ) ) ).map( ( id ) => ( { id, label: id, rows: hits.filter( ( a ) => a.area === id ) } ) );
		return [ ...known, ...extra ].filter( ( g ) => g.rows.length );
	}, [ items, keys, q ] );
	const count = groups.reduce( ( n, g ) => n + g.rows.length, 0 );

	return (
		<>
				{ ! mcpOn() ? (
					<McpOff body={ __( 'Turn on MCP Server to see and use abilities: what your AI apps can do on this site, at the access you give each app.', 'flareo' ) } />
				) : (
				<section className="card" aria-labelledby="flareo-abilities-title">
					<div className="card__header card__header--stacked">
						<div className="abilities-head">
							<h3 className="card__title" id="flareo-abilities-title">
								{ __( 'Abilities', 'flareo' ) }
							</h3>
							<span className="abilities__count" aria-live="polite">
								{ items && ( count ? /* translators: %s: number of abilities. */ sprintf( _n( '%s ability', '%s abilities', count, 'flareo' ), count.toLocaleString() ) : __( 'No matches', 'flareo' ) ) }
							</span>
							<input className="field__input field__input--search" type="search" value={ query } onChange={ ( e ) => setQuery( e.target.value ) } placeholder={ __( 'Search abilities…', 'flareo' ) } aria-label={ __( 'Search abilities', 'flareo' ) } />
						</div>
						<p className="card__description">{ __( 'Every ability Flareo AI offers, grouped by area. An app sees only the abilities its access allows, and only for what its WordPress user can do. This list is for reference; set each app’s access when you approve it in Connections → MCP Server.', 'flareo' ) }</p>
					</div>
					<div className="card__body">
						{ error ? (
							<LoadError
								message={ error }
								onRetry={ () => {
									setError( '' );
									setAttempt( ( n ) => n + 1 );
								} }
							/>
						) : ! items ? (
							<SkeletonRows label={ __( 'Loading abilities', 'flareo' ) } />
						) : ! count ? (
							<p className="abilities-empty">{ __( 'No matches', 'flareo' ) }</p>
						) : (
							<table className="abilities">
								<thead>
									<tr>
										<th scope="col">{ __( 'Ability', 'flareo' ) }</th>
										<th scope="col">{ __( 'What it does', 'flareo' ) }</th>
										<th scope="col">{ __( 'Access needed', 'flareo' ) }</th>
										<th scope="col">{ __( 'With Drafts only', 'flareo' ) }</th>
									</tr>
								</thead>
								{ groups.map( ( g ) => (
									<tbody key={ g.id } data-area={ g.id }>
										<tr className="abilities__group">
											<th scope="rowgroup" colSpan={ 4 }>
												{ g.label }
											</th>
										</tr>
										{ g.rows.map( ( a ) => {
											const [ badge, access ] = ACCESS[ a.access ] ?? ACCESS.view;
											const [ tone, drafts ] = DRAFTS[ a.drafts ] ?? DRAFTS.not_allowed;
											return (
												<tr key={ a.name } data-ability={ a.name }>
													<th scope="row">
														<span className="abilities__name">{ a.label }</span>
														<code className="abilities__id">{ a.name }</code>
													</th>
													<td className="abilities__desc">{ a.description }</td>
													<td>
														<span className={ badge }>{ access }</span>
													</td>
													<td data-label={ __( 'With Drafts only', 'flareo' ) }>
														<span className={ `abilities__drafts abilities__drafts--${ tone }` }>
															{ tone === 'yes' ? <Icon name="check" /> : <span className="abilities__mark" aria-hidden="true">{ tone === 'part' ? '◐' : '–' }</span> }
															{ drafts }
															<span className="screen-reader-text"> { __( 'with Drafts only', 'flareo' ) }</span>
														</span>
													</td>
												</tr>
											);
										} ) }
									</tbody>
								) ) }
							</table>
						) }
					</div>
				</section>
				) }
				{ mcpOn() && window.FlareoAdmin.canManage && <OtherAbilities setToast={ setToast } /> }
		</>
	);
}

/** The tab from the page (PHP prints data-tab from ?tab=; the harness passes ?tab= too). Anything else opens Abilities. */
function currentTab(): ContextTab {
	const t = document.getElementById( 'flareo-admin' )?.dataset.tab || new URLSearchParams( window.location.search ).get( 'tab' ) || '';
	return t === 'skills' || t === 'rules' ? t : 'abilities';
}

/**
 * D19 (owner; SMM 18 §10): Skills and Rules show in 1.1 as a "Coming soon" card each: one line about what the tab will hold, with
 * no controls, no data and no requests (this overrides the no-placeholder rule for these two tabs only).
 */
const SOON: Record< 'skills' | 'rules', { title: string; text: string } > = {
	skills: { title: __( 'Skills', 'flareo' ), text: __( 'Skills will be reusable instructions your AI can use for common jobs on this site.', 'flareo' ) },
	rules: { title: __( 'Rules', 'flareo' ), text: __( 'Rules will be site-wide guidance for the AI on this site, such as your voice and things to avoid.', 'flareo' ) },
};

export function ContextScreen() {
	const tab = currentTab();
	const [ toast, setToast ] = useState( '' );
	const nav = (
		<PageNav
			label={ __( 'Context', 'flareo' ) }
			current={ tab }
			tabs={ [
				{ id: 'abilities', label: __( 'Abilities', 'flareo' ), href: contextUrl( 'abilities' ) },
				{ id: 'skills', label: __( 'Skills', 'flareo' ), href: contextUrl( 'skills' ) },
				{ id: 'rules', label: __( 'Rules', 'flareo' ), href: contextUrl( 'rules' ) },
			] }
		/>
	);
	return (
		<Shell nav={ nav }>
			<div className="plugin__body">
				<AppNotices />
				<header className="page-header">
					<h2 className="page-header__title">{ __( 'Context', 'flareo' ) }</h2>
					<p className="page-header__lead">{ __( 'What AI can do on this site, and the access each ability needs. Connected apps only ever see the abilities their access allows.', 'flareo' ) }</p>
				</header>
				{ tab === 'abilities' ? (
					<AbilitiesTab setToast={ setToast } />
				) : (
					<section className="card coming-soon" aria-labelledby="flareo-soon-title" data-tab={ tab }>
						<div className="card__header">
							<h3 className="card__title" id="flareo-soon-title">
								{ SOON[ tab ].title }
							</h3>
							<span className="badge">{ __( 'Coming soon', 'flareo' ) }</span>
						</div>
						<div className="card__body">
							<p className="coming-soon__text">{ SOON[ tab ].text }</p>
						</div>
					</section>
				) }
			</div>
			{ toast && <Toast text={ toast } onDone={ () => setToast( '' ) } /> }
		</Shell>
	);
}

/**
 * D14 (4b-2), moved here from MCP Server → Safety by D19: other plugins' abilities. A switch (on by default) and, while on, one checkbox per
 * plugin that shares abilities. Both act at once, with a toast. Unticked plugins' abilities never reach an app; their
 * writes need the app's Permanent access (D18; the server decides, this only says so).
 */
function OtherAbilities( { setToast }: { setToast: ( t: string ) => void } ) {
	const [ data, setData ] = useState< OthersState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	useEffect( () => {
		get< OthersState >( '/admin/mcp/others' ).then( setData, ( e ) => setError( errorText( e ) ) );
	}, [] );
	const save = async ( change: { enabled?: boolean; sources?: Record< string, boolean > }, key: string, text: string ) => {
		setBusy( key );
		setError( '' );
		// Shown at once; put back if the save fails.
		const before = data;
		setData( ( d ) => d && { enabled: change.enabled ?? d.enabled, sources: d.sources.map( ( x ) => ( change.sources && x.id in change.sources ? { ...x, on: change.sources[ x.id ] } : x ) ) } );
		try {
			setData( await post< OthersState >( '/admin/mcp/others', change ) );
			setToast( text );
		} catch ( e ) {
			setData( before );
			setError( errorText( e ) );
		} finally {
			setBusy( '' );
		}
	};
	if ( ! data ) return error ? <Notice kind="danger">{ error }</Notice> : <SkeletonRows rows={ 2 } label={ __( 'Loading other plugins’ abilities', 'flareo' ) } />;
	const sources = [ ...data.sources ].sort( ( a, b ) => a.label.localeCompare( b.label ) );
	const meta = ( c: { read: number; write: number; destructive: number } ) => {
		const n = c.read + c.write + c.destructive;
		const w = c.write + c.destructive;
		/* translators: %s: number of abilities. */
		const all = sprintf( _n( '%s ability', '%s abilities', n, 'flareo' ), String( n ) );
		return w
			? /* translators: 1: "3 abilities", 2: how many of them make changes. */ sprintf( _n( '%1$s · %2$s makes changes', '%1$s · %2$s make changes', w, 'flareo' ), all, String( w ) )
			: /* translators: %s: "3 abilities". */ sprintf( __( '%s · read-only', 'flareo' ), all );
	};
	return (
		<section className="card other-abilities" aria-labelledby="flareo-others-title">
			<div className="card__header">
				<h3 className="card__title" id="flareo-others-title">
					{ __( 'Other plugins’ abilities', 'flareo' ) }
				</h3>
			</div>
			<div className="card__body stack">
			<Toggle
				label={ __( 'Other plugins’ abilities', 'flareo' ) }
				hint={ data.enabled ? __( 'Lets connected apps use what other plugins on this site share. Reading needs View; changes need Permanent access, because Flareo AI can’t undo them', 'flareo' ) : __( 'Apps see only Flareo AI’s own abilities. Your plugin choices are kept for when you turn it back on', 'flareo' ) }
				checked={ data.enabled }
				disabled={ !! busy }
				onChange={ ( on ) => void save( { enabled: on }, 'enabled', on ? __( 'Other plugins’ abilities are on.', 'flareo' ) : __( 'Other plugins’ abilities are off.', 'flareo' ) ) }
			/>
			{ data.enabled && sources.length === 0 && <p className="plugin-list__empty">{ __( 'No other plugin on this site shares abilities yet.', 'flareo' ) }</p> }
			{ data.enabled && sources.length > 0 && (
				<>
					<fieldset className="plugin-list">
						<legend className="plugin-list__legend">{ __( 'Plugins whose abilities apps can use', 'flareo' ) }</legend>
						{ sources.map( ( src ) => (
							<label key={ src.id } className="plugin-list__item">
								<input
									className="checkbox__input"
									type="checkbox"
									checked={ src.on }
									disabled={ !! busy }
									onChange={ ( e ) =>
										void save(
											{ sources: { [ src.id ]: e.target.checked } },
											src.id,
											/* translators: %s: plugin name. */
											sprintf( e.target.checked ? __( '%s’s abilities are allowed.', 'flareo' ) : __( '%s’s abilities are hidden from apps.', 'flareo' ), src.label )
										)
									}
								/>
								<span>
									<span className="plugin-list__name">{ src.label }</span>
									<span className="plugin-list__meta">{ meta( src.counts ) }</span>
								</span>
							</label>
						) ) }
					</fieldset>
					<p className="field__hint">{ __( 'New plugins are allowed when they appear. Untick one to hide its abilities from every app.', 'flareo' ) }</p>
				</>
			) }
			{ error && <Notice kind="danger">{ error }</Notice> }
			</div>
		</section>
	);
}

