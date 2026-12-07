/**
 * 1.1 D19 (DSGN ia-d19-spec; SMM 18 §9): Context (`page=flareo-context`, Core), where the AI's context lives. Tabs
 * Abilities · Skills · Rules (D36: Skills and Rules are built in 1.1, as a lazy chunk: src/skills). Abilities: every ability Flareo AI offers, grouped by area, with what it does
 * (D20–D22: no Drafts only or access columns; read abilities carry a Read tag). D23: the other plugins' card sits in a
 * right sidebar (Knowledge's columns), below the list ≤ 960 px. Read-only, with search (label, id and description; case and accents
 * ignored). Below it, administrators get the Other plugins' abilities switch and list (moved from MCP Server → Safety).
 * Data: GET /admin/context/abilities (WPD); works with MCP Server off (the list is for reference).
 */
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { KIT } from './kit';
import { __, _n, sprintf } from '@wordpress/i18n';
import { adminPage, contextUrl, errorText, get, mcpOn, post, type ContextTab } from './api';
import { McpOff } from './McpScreen';
import { Select } from './Select';
import type { ContextAbility, OthersState } from './types';
import { AppNotices, PageNav, LoadError, Notice, Shell, SkeletonRows, showToast, Toggle } from './ui';

/**
 * D24 (DSGN ia-d19-spec; SMM 18 §9 D24): the categories, in DSGN's order, keyed by the server's area. An area the
 * server adds later shows under its own key, before Other plugins. Other plugins' abilities (area `other`) get one
 * sub-category per plugin (`other-{plugin id}`).
 */
const CATS: [ string, string ][] = [
	[ 'posts', __( 'Posts & pages', 'flareo' ) ],
	[ 'media', __( 'Media', 'flareo' ) ],
	[ 'terms', __( 'Categories & tags', 'flareo' ) ],
	[ 'menus', __( 'Menus', 'flareo' ) ],
	[ 'comments', __( 'Comments', 'flareo' ) ],
	[ 'users', __( 'Users', 'flareo' ) ],
	[ 'site', __( 'Site info & settings', 'flareo' ) ],
	[ 'plugins', __( 'Plugins & themes', 'flareo' ) ],
	[ 'skills', __( 'Skills & rules', 'flareo' ) ],
	[ 'woo', __( 'WooCommerce', 'flareo' ) ],
	[ 'chatbot', __( 'AI Chatbot', 'flareo' ) ],
];
const ALL = 'all';
const OTHER = 'other';

/** Lowercased, accents off: "Café" → "cafe". */
const fold = ( s: string ) => s.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();

type Cat = { key: string; label: string; rows: ContextAbility[]; sub?: boolean };

/** The categories this site has (0-ability ones hidden), with their abilities, in nav order. */
function categories( items: ContextAbility[] ): Cat[] {
	const out: Cat[] = CATS.map( ( [ key, label ] ) => ( { key, label, rows: items.filter( ( a ) => a.area === key ) } ) );
	for ( const area of new Set( items.map( ( a ) => a.area ) ) ) {
		if ( area !== OTHER && ! CATS.some( ( [ k ] ) => k === area ) ) out.push( { key: area, label: area, rows: items.filter( ( a ) => a.area === area ) } );
	}
	const others = items.filter( ( a ) => a.area === OTHER );
	out.push( { key: OTHER, label: __( 'Other plugins', 'flareo' ), rows: others } );
	const plugins = new Map< string, string >();
	for ( const a of others ) if ( a.plugin ) plugins.set( a.plugin.id, a.plugin.label );
	for ( const [ id, label ] of [ ...plugins ].sort( ( x, y ) => x[ 1 ].localeCompare( y[ 1 ] ) ) ) out.push( { key: `${ OTHER }-${ id }`, label, rows: others.filter( ( a ) => a.plugin?.id === id ), sub: true } );
	return out.filter( ( c ) => c.rows.length );
}

const catFromUrl = () => new URLSearchParams( window.location.search ).get( 'cat' ) || ALL;
const catHref = ( key: string ) => adminPage( 'flareo-context', key === ALL ? { tab: 'abilities' } : { tab: 'abilities', cat: key } );
/* translators: 1: category name, 2: number of abilities. */
const catSr = ( label: string, n: number ) => sprintf( _n( '%1$s, %2$s ability', '%1$s, %2$s abilities', n, 'flareo' ), label, String( n ) );

/** A description clamped to 2 lines; More / Less only when it really is clamped (checked again on resize). */
function Desc( { text }: { text: string } ) {
	const ref = useRef< HTMLDivElement >( null );
	const [ clamped, setClamped ] = useState( false );
	const [ open, setOpen ] = useState( false );
	useLayoutEffect( () => {
		const check = () => {
			const el = ref.current;
			if ( el && ! open ) setClamped( el.scrollHeight > el.clientHeight + 1 );
		};
		check();
		window.addEventListener( 'resize', check );
		return () => window.removeEventListener( 'resize', check );
	}, [ text, open ] );
	return (
		<div className={ open ? 'is-open' : undefined }>
			<div ref={ ref } className="ab-clamp">
				{ text }
			</div>
			{ ( clamped || open ) && (
				<button type="button" className="button button--link ab-more" aria-expanded={ open } onClick={ () => setOpen( ! open ) }>
					{ open ? __( 'Less', 'flareo' ) : __( 'More', 'flareo' ) }
				</button>
			) }
		</div>
	);
}

function Row( { a }: { a: ContextAbility } ) {
	return (
		<tr data-ability={ a.name }>
			<th scope="row">
				<span className="abilities__name">
					{ a.label }
					{ a.readonly && (
						<>
							<span className="badge abilities__tag" aria-hidden="true">
								{ __( 'Read', 'flareo' ) }
							</span>
							<span className="screen-reader-text">{ __( 'Read ability', 'flareo' ) }</span>
						</>
					) }
				</span>
				<code className="abilities__id">{ a.name }</code>
			</th>
			<td className="abilities__desc">
				<Desc text={ a.description } />
			</td>
		</tr>
	);
}

/**
 * Context → Abilities (D24): the category nav (chips ≤ 960 px, a select ≤ 600 px), the table of the chosen category
 * with a search inside it, and, for administrators, the other plugins' card (D23). The choice is `&cat=`.
 */
function AbilitiesTab( { setToast }: { setToast: ( t: string ) => void } ) {
	const [ items, setItems ] = useState< ContextAbility[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ query, setQuery ] = useState( '' );
	const [ cat, setCat ] = useState( catFromUrl );
	const [ others, setOthers ] = useState< OthersState | null >( null );
	// A category emptied while open (its plugin unticked in the aside) stays until you leave it.
	const [ kept, setKept ] = useState< Cat | null >( null );
	const head = useRef< HTMLHeadingElement >( null );
	const settled = useRef( false );
	useEffect( () => {
		if ( ! mcpOn() ) return; // The registry is MCP Server's code: with it off there is nothing to list (D11).
		get< { items: ContextAbility[] } | ContextAbility[] >( '/admin/context/abilities' ).then(
			( r ) => setItems( Array.isArray( r ) ? r : r?.items ?? [] ),
			( e ) => setError( errorText( e ) )
		);
	}, [ attempt ] );
	useEffect( () => {
		const onPop = () => {
			setCat( catFromUrl() );
			setKept( null );
		};
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );

	const cats = useMemo( () => categories( items ?? [] ), [ items ] );
	const all: Cat = { key: ALL, label: __( 'All', 'flareo' ), rows: items ?? [] };
	const found = cat === ALL ? all : cats.find( ( c ) => c.key === cat ) ?? ( kept?.key === cat ? { ...kept, rows: [] } : null );
	// An unknown or hidden category on load falls back to All (replaceState, so Back doesn't return to it).
	useEffect( () => {
		if ( ! items || found ) return;
		const u = new URL( window.location.href );
		u.searchParams.delete( 'cat' );
		window.history.replaceState( null, '', u.toString() );
		setCat( ALL );
	}, [ items, found ] );
	useEffect( () => {
		if ( found && found.key !== ALL && found.rows.length ) setKept( found );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ found?.key, found?.rows.length ] );
	const current = found ?? all;
	const navCats = kept && kept.key === cat && ! cats.some( ( c ) => c.key === cat ) ? [ ...cats, { ...kept, rows: [] } ] : cats;

	const choose = ( key: string, focus = true ) => {
		const u = new URL( window.location.href );
		if ( key === ALL ) u.searchParams.delete( 'cat' );
		else u.searchParams.set( 'cat', key );
		if ( key !== cat ) window.history.pushState( null, '', u.toString() );
		setCat( key );
		setKept( null );
		settled.current = focus;
	};
	useEffect( () => {
		if ( settled.current ) head.current?.focus();
		settled.current = false;
	}, [ cat ] );

	const q = fold( query.trim() );
	const hits = useMemo( () => ( q ? current.rows.filter( ( a ) => fold( `${ a.label } ${ a.name } ${ a.description }` ).includes( q ) ) : current.rows ), [ current, q ] );
	// On All (and Other plugins), group rows name each category or plugin.
	const groups = useMemo( () => {
		if ( current.key !== ALL && current.key !== OTHER ) return [ { key: current.key, label: '', rows: hits } ];
		const by = current.key === ALL ? cats.filter( ( c ) => c.key !== OTHER ) : cats.filter( ( c ) => c.sub );
		return by
			.map( ( c ) => ( { key: c.key, label: c.sub && current.key === ALL ? sprintf( /* translators: %s: plugin name. */ __( 'Other plugins · %s', 'flareo' ), c.label ) : c.label, rows: hits.filter( ( a ) => c.rows.includes( a ) ) } ) )
			.filter( ( g ) => g.rows.length );
	}, [ current, cats, hits ] );

	if ( ! mcpOn() ) return <McpOff body={ __( 'Turn on MCP Server to see and use abilities: what your AI apps can do on this site, at the access you give each app.', 'flareo' ) } />;

	const named = current.key === ALL ? '' : current.label;
	const nav = (
		<nav className="ab-nav" aria-label={ __( 'Ability categories', 'flareo' ) }>
			<ul className="ab-nav__list">
				{ [ all, ...navCats ].flatMap( ( c, i ) => [
					// Dividers after All and before Other plugins.
					...( i === 1 || ( c.key === OTHER && i > 1 ) ? [ <li key={ `sep-${ c.key }` } className="ab-nav__sep" aria-hidden="true" /> ] : [] ),
					<li key={ c.key } className={ c.sub ? 'ab-nav__sub' : undefined }>
						<a
							className="ab-nav__item"
							href={ catHref( c.key ) }
							aria-current={ c.key === current.key ? 'page' : undefined }
							onClick={ ( e ) => {
								if ( e.metaKey || e.ctrlKey || e.shiftKey || e.button ) return;
								e.preventDefault();
								choose( c.key );
							} }
						>
							<span className="ab-nav__name" aria-hidden="true">
								{ c.label }
							</span>
							<span className="ab-nav__count" aria-hidden="true">
								{ c.rows.length }
							</span>
							<span className="screen-reader-text">{ catSr( c.label, c.rows.length ) }</span>
						</a>
					</li>,
				] ) }
			</ul>
		</nav>
	);
	const select = (
		<div className="ab-select">
			<label className="field__label" htmlFor="flareo-ab-cat">
				{ __( 'Category', 'flareo' ) }
			</label>
			<Select
				id="flareo-ab-cat"
				width="wide"
				label={ __( 'Category', 'flareo' ) }
				value={ current.key }
				onChange={ choose }
				options={ [ all, ...navCats ].map( ( c ) => ( { value: c.key, label: /* translators: 1: category name, 2: number of abilities. */ sprintf( __( '%1$s (%2$s)', 'flareo' ), c.label, String( c.rows.length ) ), sub: !! c.sub } ) ) }
			/>
		</div>
	);
	const emptied = !! items && current.key !== ALL && ! current.rows.length;
	const otherName = current.key.startsWith( `${ OTHER }-` ) ? current.label : '';
	const main = (
		<section className="card ab-main" aria-labelledby="flareo-ab-title">
			<div className="card__header card__header--stacked">
				<div className="ab-head">
					<h3 className="ab-head__title" id="flareo-ab-title" ref={ head } tabIndex={ -1 }>
						{ named || __( 'All abilities', 'flareo' ) }
						{ items && <span className="ab-head__count">{ /* translators: %s: number of abilities. */ sprintf( _n( '%s ability', '%s abilities', current.rows.length, 'flareo' ), current.rows.length.toLocaleString() ) }</span> }
					</h3>
					<input
						className="field__input field__input--search"
						type="search"
						value={ query }
						onChange={ ( e ) => setQuery( e.target.value ) }
						/* translators: %s: category name. */
						placeholder={ named ? sprintf( __( 'Search %s…', 'flareo' ), named ) : __( 'Search abilities…', 'flareo' ) }
						/* translators: %s: category name. */
						aria-label={ named ? sprintf( __( 'Search %s', 'flareo' ), named ) : __( 'Search abilities', 'flareo' ) }
					/>
				</div>
				<p className="ab-results" role="status">
					{ q && items ? ( hits.length ? /* translators: %s: number of results. */ sprintf( _n( '%s result', '%s results', hits.length, 'flareo' ), hits.length.toLocaleString() ) : __( 'No matches', 'flareo' ) ) : '' }
				</p>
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
				) : emptied ? (
					<div className="ab-empty">
						{ /* translators: %s: category name. */ }
						<p className="ab-empty__title">{ sprintf( __( 'No abilities in %s right now.', 'flareo' ), current.label ) }</p>
						{ ( otherName || current.key === OTHER ) && (
							<p>
								{ others && ! others.enabled
									? __( 'Other plugins’ abilities are turned off.', 'flareo' )
									: /* translators: %s: plugin name. */ sprintf( __( '%s isn’t allowed in Other plugins’ abilities any more.', 'flareo' ), current.label ) }
							</p>
						) }
						<button type="button" className="button button--link" onClick={ () => choose( ALL ) }>
							{ __( 'Show all abilities', 'flareo' ) }
						</button>
					</div>
				) : ! hits.length ? (
					<div className="ab-empty">
						{ named ? (
							<>
								{ /* translators: %s: category name. */ }
								<p className="ab-empty__title">{ sprintf( __( 'No matches in %s.', 'flareo' ), named ) }</p>
								<button type="button" className="button button--link" onClick={ () => choose( ALL ) }>
									{ __( 'Search all abilities', 'flareo' ) }
								</button>
							</>
						) : (
							<p className="ab-empty__title">{ __( 'No matches', 'flareo' ) }</p>
						) }
					</div>
				) : (
					<table className="abilities abilities--compact">
						<thead>
							<tr>
								<th scope="col">{ __( 'Ability', 'flareo' ) }</th>
								<th scope="col">{ __( 'What it does', 'flareo' ) }</th>
							</tr>
						</thead>
						{ groups.map( ( g ) => (
							<tbody key={ g.key } data-area={ g.key }>
								{ g.label && (
									<tr className="abilities__group">
										<th scope="rowgroup" colSpan={ 2 }>
											{ g.label }
										</th>
									</tr>
								) }
								{ g.rows.map( ( a ) => (
									<Row key={ a.name } a={ a } />
								) ) }
							</tbody>
						) ) }
					</table>
				) }
			</div>
		</section>
	);
	const side = window.FlareoAdmin.canManage;
	return (
		<div className={ `ab-layout${ side ? '' : ' ab-layout--solo' }` }>
			{ nav }
			{ select }
			{ main }
			{ side && (
				<aside className="ab-aside" aria-labelledby="flareo-others-title">
					<OtherAbilities
						setToast={ setToast }
						onChange={ ( d, saved ) => {
							setOthers( d );
							if ( saved ) setAttempt( ( n ) => n + 1 ); // after a change, the list follows what's allowed
						} }
					/>
				</aside>
			) }
		</div>
	);
}

/** The tab from the page (PHP prints data-tab from ?tab=; the harness passes ?tab= too). Anything else opens Abilities. */
function currentTab(): ContextTab {
	const t = document.getElementById( 'flareo-admin' )?.dataset.tab || new URLSearchParams( window.location.search ).get( 'tab' ) || '';
	return t === 'skills' || t === 'rules' ? t : 'abilities';
}

/** D25 (SMM 18 §11; D36 leads, SMM 21): each tab's heading and lead. */
const HEAD: Record< ContextTab, { title: string; lead: string } > = {
	abilities: { title: __( 'Abilities', 'flareo' ), lead: __( 'Everything AI apps can do on this site, limited by each app\'s Read and Edit access and its user\'s role.', 'flareo' ) },
	skills: { title: __( 'Skills', 'flareo' ), lead: __( 'How-to guides your AI apps load when a job calls for them. Write one once, and every app does it your way.', 'flareo' ) },
	rules: { title: __( 'Rules', 'flareo' ), lead: __( 'Short instructions every AI app follows on this site: your voice, your conventions, what to avoid.', 'flareo' ) },
};

/**
 * D36: Skills and Rules are a lazy chunk (build/admin-skills: skills.js and skills.css, next to admin.js, with its
 * ?ver), loaded when either tab opens. It takes the UI kit from window.FlareoAdminKit (src/kit.ts).
 */
let chunk: Promise< NonNullable< Window[ 'FlareoSkills' ] > > | null = null;
function loadChunk() {
	chunk ??= new Promise( ( resolve, reject ) => {
		window.FlareoAdminKit = KIT;
		const own = document.querySelector< HTMLScriptElement >( 'script[src*="/build/admin/admin.js"]' );
		const url = ( ext: string ) => own?.src.replace( /\/build\/admin\/admin\.js/, `/build/admin-skills/skills.${ ext }` ) ?? '';
		const load = < T extends HTMLLinkElement | HTMLScriptElement >( el: T ) =>
			new Promise< void >( ( ok, no ) => {
				el.onload = () => ok();
				el.onerror = () => {
					el.remove();
					no();
				};
				document.head.append( el );
			} );
		const css = Object.assign( document.createElement( 'link' ), { rel: 'stylesheet', href: url( 'css' ) } );
		const js = Object.assign( document.createElement( 'script' ), { src: url( 'js' ) } );
		Promise.all( [ load( css ), load( js ) ] ).then(
			() => ( window.FlareoSkills ? resolve( window.FlareoSkills ) : reject() ),
			() => {
				chunk = null;
				reject();
			}
		);
	} );
	return chunk;
}

function LazyTab( { tab }: { tab: 'skills' | 'rules' } ) {
	const [ mod, setMod ] = useState( window.FlareoSkills ?? null );
	const [ failed, setFailed ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	useEffect( () => {
		loadChunk().then( setMod, () => setFailed( true ) );
	}, [ attempt ] );
	if ( mod ) return tab === 'skills' ? <mod.SkillsTab /> : <mod.RulesTab />;
	return (
		<section className="card" aria-labelledby="flareo-tab-title">
			{ failed ? (
				<LoadError
					message={ __( 'This tab did not load. Check your connection.', 'flareo' ) }
					onRetry={ () => {
						setFailed( false );
						setAttempt( ( n ) => n + 1 );
					} }
				/>
			) : (
				<SkeletonRows label={ tab === 'skills' ? __( 'Loading skills', 'flareo' ) : __( 'Loading rules', 'flareo' ) } />
			) }
		</section>
	);
}

export function ContextScreen() {
	const tab = currentTab();
	const setToast = showToast;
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
				{ /* D25: the active tab owns the heading and lead (no "Context" heading: the menu and tab bar say it). */ }
				<header className="page-header">
					<h2 className="page-header__title" id="flareo-tab-title">
						{ HEAD[ tab ].title }
					</h2>
					<p className="page-header__lead">{ HEAD[ tab ].lead }</p>
				</header>
				{ tab === 'abilities' ? (
					<AbilitiesTab setToast={ setToast } />
				) : (
					<LazyTab key={ tab } tab={ tab } />
				) }
			</div>
		</Shell>
	);
}

/**
 * D14 (4b-2), moved here from MCP Server → Safety by D19: other plugins' abilities. A switch (on by default) and, while on, one checkbox per
 * plugin that shares abilities. Both act at once, with a toast. Unticked plugins' abilities never reach an app (D21: the
 * switch decides what's listed, not what's allowed).
 */
function OtherAbilities( { setToast, onChange }: { setToast: ( t: string ) => void; onChange?: ( d: OthersState, saved: boolean ) => void } ) {
	const [ data, setData ] = useState< OthersState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	useEffect( () => {
		get< OthersState >( '/admin/mcp/others' ).then(
			( d ) => {
				setData( d );
				onChange?.( d, false );
			},
			( e ) => setError( errorText( e ) )
		);
	}, [] );
	const save = async ( change: { enabled?: boolean; sources?: Record< string, boolean > }, key: string, text: string ) => {
		setBusy( key );
		setError( '' );
		// Shown at once; put back if the save fails.
		const before = data;
		setData( ( d ) => d && { enabled: change.enabled ?? d.enabled, sources: d.sources.map( ( x ) => ( change.sources && x.id in change.sources ? { ...x, on: change.sources[ x.id ] } : x ) ) } );
		try {
			const saved = await post< OthersState >( '/admin/mcp/others', change );
			setData( saved );
			onChange?.( saved, true );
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
				hint={ data.enabled ? __( 'Lets connected apps use what other plugins on this site share. Apps use them under the same Read and Edit access. Flareo AI can’t undo their changes.', 'flareo' ) : __( 'Apps see only Flareo AI’s own abilities. Your plugin choices are kept for when you turn it back on', 'flareo' ) }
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

