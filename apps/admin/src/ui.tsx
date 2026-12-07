/**
 * Small React wrappers around the admin kit's markup (Alpha class names, styled by src/base.css since 1.0).
 * Screens compose these; they add no styles of their own.
 */
import { Children, Fragment, useEffect, useId, useRef, useState, useSyncExternalStore, type ReactNode } from 'react';
import { SPRITE, type IconName } from './icons';
import { chatbotUrl, post, type ChatbotTab } from './api';
import { __ } from '@wordpress/i18n';

export function Icon( { name, size = 'sm' }: { name: IconName; size?: 'sm' | 'md' | 'lg' } ) {
	return (
		<svg className={ size === 'md' ? 'icon' : `icon icon--${ size }` } aria-hidden="true">
			<use href={ `#flareo-i-${ name }` } />
		</svg>
	);
}

const THEME_KEY = 'flareo-admin-theme';

function readTheme(): '' | 'dark' {
	try {
		return window.localStorage.getItem( THEME_KEY ) === 'dark' ? 'dark' : '';
	} catch {
		return '';
	}
}

/** The AI Chatbot page's own tabs (D10): real links, each a page load with its own preload. */
const CHATBOT_TABS: { id: ChatbotTab; label: string }[] = [
	{ id: 'settings', label: __( 'Settings', 'flareo' ) },
	{ id: 'knowledge', label: __( 'Knowledge', 'flareo' ) },
	{ id: 'conversations', label: __( 'Conversations', 'flareo' ) },
];

/** A feature page's own tabs in the band (DSGN pagenav-spec): real links, each a page load with its own preload. */
export interface PageTab {
	id: string;
	label: string;
	href: string;
	/** D19: the tab's module is off: an "Off" marker after the label (part of the link's name). */
	off?: string;
}

export function PageNav( { label, current, tabs }: { label: string; current: string; tabs: PageTab[] } ) {
	// On a narrow screen the row scrolls sideways (it never wraps): bring the current tab into view, moving only
	// the row, never the page.
	const ref = useRef< HTMLElement >( null );
	useEffect( () => {
		const nav = ref.current;
		const tab = nav?.querySelector< HTMLElement >( '[aria-current="page"]' );
		if ( ! nav || ! tab || nav.scrollWidth <= nav.clientWidth ) return;
		const n = nav.getBoundingClientRect();
		const t = tab.getBoundingClientRect();
		if ( t.left < n.left || t.right > n.right ) nav.scrollLeft += t.left < n.left ? t.left - n.left - 28 : t.right - n.right + 28;
	}, [ current ] );
	return (
		<nav ref={ ref } className="tabs tabs--nav plugin__pagenav" aria-label={ label }>
			{ tabs.map( ( t ) => (
				<a key={ t.id } className={ `tabs__tab${ t.id === current ? ' tabs__tab--current' : '' }` } href={ t.href } aria-current={ t.id === current ? 'page' : undefined }>
					{ t.label }
					{ t.off && <span className="tabs__off">{ t.off }</span> }
				</a>
			) ) }
		</nav>
	);
}

export function ChatbotNav( { current }: { current: ChatbotTab } ) {
	return <PageNav label={ __( 'AI Chatbot', 'flareo' ) } current={ current } tabs={ CHATBOT_TABS.map( ( t ) => ( { ...t, href: chatbotUrl( t.id ) } ) ) } />;
}

/** The plugin frame: wrapper (scope + dark mode), icon sprite, top bar, and on the AI Chatbot page its tabs. */
/**
 * D34: the page-level save bar. Always rendered, fixed to the bottom of the viewport; only its state changes (clean,
 * dirty, saving). The buttons use aria-disabled, so they stay in the tab order and are announced; a click does nothing
 * then. The status line is a polite live region. While dirty, leaving the page asks first.
 */
export function SaveBar( { dirty, busy, onDiscard, onSave }: { dirty: boolean; busy: boolean; onDiscard: () => void; onSave: () => void } ) {
	useEffect( () => {
		if ( ! dirty ) return;
		const warn = ( e: BeforeUnloadEvent ) => {
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );
	const off = busy || ! dirty;
	const state = busy ? 'saving' : dirty ? 'dirty' : 'clean';
	// SMM 18 §16: announce "Saving changes…" and, after a save, "All changes saved"; never on load, and never "Unsaved
	// changes". A failed save is announced by its danger toast (an alert).
	const [ said, setSaid ] = useState( '' );
	const wasBusy = useRef( false );
	useEffect( () => {
		if ( busy ) setSaid( __( 'Saving changes…', 'flareo' ) );
		else if ( wasBusy.current ) setSaid( dirty ? '' : __( 'All changes saved', 'flareo' ) );
		else if ( dirty ) setSaid( '' );
		wasBusy.current = busy;
	}, [ busy, dirty ] );
	return (
		<div className={ `save-bar save-bar--${ state }` }>
			<span className="save-bar__message">
				<Icon name={ state === 'clean' ? 'circle-check' : 'alert-circle' } />
				{ busy ? __( 'Saving changes…', 'flareo' ) : dirty ? __( 'Unsaved changes', 'flareo' ) : __( 'All changes saved', 'flareo' ) }
			</span>
			<span className="screen-reader-text" role="status">
				{ said }
			</span>
			<div className="save-bar__actions">
				<button className="button" type="button" aria-disabled={ off } onClick={ () => ! off && onDiscard() }>
					{ __( 'Discard', 'flareo' ) }
				</button>
				<button className="button button--primary" type="button" aria-disabled={ off } aria-busy={ busy || undefined } onClick={ () => ! off && onSave() }>
					{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save changes', 'flareo' ) }
				</button>
			</div>
		</div>
	);
}

/** `nav`: another page's own tabs (MCP Server); `tab` draws the AI Chatbot's. */
export function Shell( { children, topbar = true, tab, nav }: { children: ReactNode; topbar?: boolean; tab?: ChatbotTab; nav?: ReactNode } ) {
	const [ theme, setTheme ] = useState< '' | 'dark' >( readTheme );
	// Give the page the same light/dark signal a site's switcher gives (<html data-theme>), so the live preview
	// chat box on "Follow the page" follows the admin's own mode. wp-admin's styles don't use this attribute.
	useEffect( () => {
		document.documentElement.setAttribute( 'data-theme', theme === 'dark' ? 'dark' : 'light' );
	}, [ theme ] );
	// While switching, the page's colours ease over (data-theme-switching, styles.css); never at load.
	const [ switching, setSwitching ] = useState( false );
	useEffect( () => {
		if ( ! switching ) return;
		const t = window.setTimeout( () => setSwitching( false ), 300 );
		return () => window.clearTimeout( t );
	}, [ switching, theme ] );
	const toggle = () => {
		const next = theme === 'dark' ? '' : 'dark';
		setSwitching( true );
		setTheme( next );
		try {
			window.localStorage.setItem( THEME_KEY, next );
		} catch {
			// Private mode: the choice lasts for this page only.
		}
	};
	return (
		<div className="flareo-admin" data-theme={ theme === 'dark' ? 'dark' : 'light' } data-theme-switching={ switching ? '' : undefined }>
			<div hidden aria-hidden="true">
				<svg dangerouslySetInnerHTML={ { __html: SPRITE } } />
			</div>
			{ topbar && (
				<header className="plugin__topbar">
					<h1 className="plugin__brand">
						<span className="cluster">
							{ window.FlareoAdmin?.botIcon?.url ? (
								// The bot's icon (§8.8): the same one the chat box shows.
								<img className="brand-mark brand-mark--face" src={ window.FlareoAdmin.botIcon.url } alt="" width={ 24 } height={ 24 } />
							) : (
								<svg className="brand-mark" aria-hidden="true">
									<use href="#flareo-i-assistant" />
								</svg>
							) }
							{ __( 'Flareo AI', 'flareo' ) }
						</span>
					</h1>
					<div className="plugin__topbar-actions">
						{ /* Moon in light ("switch to dark"), sun in dark ("switch to light"): shown by CSS from data-theme,
						     so the PHP frame (Admin_Page::skeleton) and the app agree on the first paint. */ }
						<button className="plugin__theme-toggle" type="button" aria-label={ theme === 'dark' ? __( 'Switch to light look', 'flareo' ) : __( 'Switch to dark look', 'flareo' ) } onClick={ toggle }>
							<span className="theme-toggle__icon theme-toggle__icon--moon">
								<Icon name="moon" />
							</span>
							<span className="theme-toggle__icon theme-toggle__icon--sun">
								<Icon name="sun" />
							</span>
						</button>
					</div>
				</header>
			) }
			{ topbar && tab && <ChatbotNav current={ tab } /> }
			{ topbar && ! tab && nav }
			{ children }
			<ToastRegion />
		</div>
	);
}

/** Groups separated by a divider (the body carries card__body--sections). */
export function Sections( { children }: { children: ReactNode } ) {
	const items = Children.toArray( children ).filter( Boolean );
	return (
		<>
			{ items.map( ( item, i ) => (
				<Fragment key={ i }>
					{ i > 0 && <div className="card__divider" /> }
					{ item }
				</Fragment>
			) ) }
		</>
	);
}

export function Group( { title, action, children }: { title: string; action?: ReactNode; children: ReactNode } ) {
	return (
		<div className="stack">
			{ action === undefined ? (
				<h3 className="card__section-title">{ title }</h3>
			) : (
				// A header action (D33 Reset to default): the heading takes focus when the action goes away.
				<div className="card__header">
					<h3 className="card__section-title" tabIndex={ -1 }>{ title }</h3>
					{ action && <div className="card__header-actions">{ action }</div> }
				</div>
			) }
			<div className="settings">{ children }</div>
		</div>
	);
}

/** A settings row: label left, control right, hint below the control. */
export function Row( { label, htmlFor, hint, children }: { label: ReactNode; htmlFor?: string; hint?: ReactNode; children: ReactNode } ) {
	return (
		<div className="setting">
			{ htmlFor ? (
				<label className="setting__label" htmlFor={ htmlFor }>
					{ label }
				</label>
			) : (
				<div className="setting__label">{ label }</div>
			) }
			<div className="setting__control stack stack--tight">
				{ children }
				{ hint && <p className="field__hint">{ hint }</p> }
			</div>
		</div>
	);
}

/** Sentence case with a full stop, for hints shown on their own line. */
function sentence( text: string ): string {
	const t = text.charAt( 0 ).toUpperCase() + text.slice( 1 );
	return /[.!?]$/.test( t ) ? t : `${ t }.`;
}

/** BIOS toggle; a hint sits on its own line below the label, in muted text (toggle--hint-below). */
export function Toggle( { label, hint, checked, disabled, onChange }: { label: string; hint?: string; checked: boolean; disabled?: boolean; onChange: ( v: boolean ) => void } ) {
	return (
		<label className={ hint ? 'toggle toggle--hint-below' : 'toggle' }>
			<input className="toggle__input" type="checkbox" checked={ checked } disabled={ disabled } onChange={ ( e ) => onChange( e.target.checked ) } />
			<span className="toggle__track" aria-hidden="true" />
			<span>
				{ label }
				{ hint && <span className="toggle__hint">{ sentence( hint ) }</span> }
			</span>
		</label>
	);
}

export function Check( { label, hint, checked, onChange, disabled = false }: { label: string; hint?: string; checked: boolean; onChange: ( v: boolean ) => void; disabled?: boolean } ) {
	return (
		<label className="checkbox">
			<input className="checkbox__input" type="checkbox" checked={ checked } disabled={ disabled } onChange={ ( e ) => onChange( e.target.checked ) } />
			<span>
				{ label }
				{ hint && <span className="checkbox__hint"> — { hint }</span> }
			</span>
		</label>
	);
}

export type NoticeKind = 'info' | 'success' | 'warning' | 'danger';

export function Notice( { kind = 'info', children }: { kind?: NoticeKind; children: ReactNode } ) {
	return (
		// `inline`: wp-admin's common.js moves every div.notice present at page load up under the screen's first
		// heading (here, into the top bar) unless it has .inline (found on a live site, 0.2.0).
		<div className={ kind === 'info' ? 'notice inline' : `notice notice--${ kind } inline` } role={ kind === 'danger' ? 'alert' : 'status' }>
			{ children }
		</div>
	);
}

export type ToastKind = 'success' | 'danger' | 'info';
export interface ToastInput {
	text: string;
	kind?: ToastKind;
	detail?: string;
	action?: { label: string; onClick: () => void };
}
type ToastItem = ToastInput & { id: number; leaving?: boolean };

// One stack for the page (ARCH toast v2): newest at the bottom, at most 3; a 4th drops the oldest.
let toasts: ToastItem[] = [];
let toastId = 0;
const toastSubs = new Set< () => void >();
const setToasts = ( next: ToastItem[] ) => {
	toasts = next;
	toastSubs.forEach( ( f ) => f() );
};
const subscribeToasts = ( f: () => void ) => {
	toastSubs.add( f );
	return () => void toastSubs.delete( f );
};

/** Shows a toast in the page's toast region (bottom right). A repeat of a shown toast replaces it. */
export function showToast( t: string | ToastInput ) {
	const item: ToastItem = { kind: 'success', ...( typeof t === 'string' ? { text: t } : t ), id: ++toastId };
	const live = toasts.filter( ( x ) => ! x.leaving && ! ( x.text === item.text && x.kind === item.kind ) );
	setToasts( [ ...live.slice( -2 ), item ] );
	window.dispatchEvent( new CustomEvent( 'flareo-admin:toast', { detail: { kind: item.kind } } ) ); // D34: the preview may make room
}

function dismissToast( id: number ) {
	if ( ! toasts.some( ( x ) => x.id === id && ! x.leaving ) ) return;
	setToasts( toasts.map( ( x ) => ( x.id === id ? { ...x, leaving: true } : x ) ) );
	window.setTimeout( () => setToasts( toasts.filter( ( x ) => x.id !== id ) ), 120 );
}

/** Where toasts show: fixed to the viewport's end corner, inside .flareo-admin (Shell mounts it once). */
function ToastRegion() {
	const list = useSyncExternalStore( subscribeToasts, () => toasts );
	return (
		<div className="toast-region">
			{ list.map( ( t ) => (
				<ToastCard key={ t.id } t={ t } />
			) ) }
		</div>
	);
}

const TOAST_ICON: Record< ToastKind, IconName > = { success: 'circle-check', danger: 'alert-circle', info: 'info-circle' };

/** One toast. Success and info leave after 5 s (paused on hover or focus); danger stays until dismissed. Focus never moves here. */
function ToastCard( { t }: { t: ToastItem } ) {
	const kind = t.kind ?? 'success';
	const timed = kind !== 'danger';
	const [ hover, setHover ] = useState( false );
	const [ focus, setFocus ] = useState( false );
	const paused = hover || focus;
	const left = useRef( 5000 );
	useEffect( () => {
		if ( ! timed || paused || t.leaving ) return;
		const start = Date.now();
		const h = window.setTimeout( () => dismissToast( t.id ), left.current );
		return () => {
			window.clearTimeout( h );
			left.current -= Date.now() - start;
		};
	}, [ timed, paused, t.leaving, t.id ] );
	return (
		<div
			className={ `toast toast--${ kind }${ paused ? ' toast--paused' : '' }${ t.leaving ? ' toast--leaving' : '' }` }
			role={ kind === 'danger' ? 'alert' : 'status' }
			onMouseEnter={ () => setHover( true ) }
			onMouseLeave={ () => setHover( false ) }
			onFocus={ () => setFocus( true ) }
			onBlur={ ( e ) => setFocus( e.currentTarget.contains( e.relatedTarget as Node | null ) ) }
		>
			<span className="toast__icon">
				<Icon name={ TOAST_ICON[ kind ] } size="md" />
			</span>
			<div className="toast__body">
				<span className="toast__title">{ t.text }</span>
				{ t.detail && <span className="toast__detail">{ t.detail }</span> }
				{ t.action && (
					<button
						className="toast__action"
						type="button"
						onClick={ () => {
							t.action?.onClick();
							dismissToast( t.id );
						} }
					>
						{ t.action.label }
					</button>
				) }
			</div>
			<button className="modal__close toast__dismiss" type="button" aria-label={ __( 'Dismiss', 'flareo' ) } onClick={ () => dismissToast( t.id ) }>
				<Icon name="x" />
			</button>
			{ timed && <span className="toast__time" aria-hidden="true" /> }
		</div>
	);
}

/** Plain text with `backticks` as <code>: the only markup a notice's text may carry. React escapes the rest. */
function withCode( text: string ) {
	return text.split( /`([^`]+)`/ ).map( ( part, i ) => ( i % 2 ? <code key={ i }>{ part }</code> : part ) );
}

/**
 * The plugin's own notices (0.2.5): the bot rename, a stale build, the Turnstile outage, old constant names, failed
 * handoff emails, failing mail. PHP sends them in window.FlareoAdmin.notices; they render here, first in the page
 * body, aligned with the cards, in light and dark. wp-admin's admin_notices would put them in the header instead.
 * Dismissing hides it at once and tells the server (POST /admin/notices/{id}/dismiss).
 */
export function AppNotices() {
	// The build notice is printed by PHP in the page frame (it must show even when this app is old or missing);
	// when it is there, it is not drawn twice.
	const [ list, setList ] = useState< AppNotice[] >( () => ( window.FlareoAdmin?.notices ?? [] ).filter( ( n ) => ! ( n.id === 'build-stale' && document.getElementById( 'flareo-build-notice' ) ) ) );
	if ( ! list.length ) return null;
	const dismiss = ( id: string, choice?: string ) => {
		setList( ( l ) => l.filter( ( n ) => n.id !== id ) );
		if ( window.FlareoAdmin?.notices ) window.FlareoAdmin.notices = window.FlareoAdmin.notices.filter( ( n ) => n.id !== id ); // gone on other screens of this page too
		post( `/admin/notices/${ encodeURIComponent( id ) }/dismiss`, choice ? { choice } : undefined ).catch( () => {} ); // hidden either way
	};
	return (
		<div className="app-notices stack stack--tight">
			{ list.map( ( n ) => (
				<Notice key={ n.id } kind={ n.tone }>
					<span className="app-notice" data-notice={ n.id }>
						<span className="app-notice__text">
							{ n.title && <strong>{ n.title } </strong> }
							{ withCode( n.text ) }
							{ n.details?.map( ( d ) => (
								<span key={ d } className="app-notice__detail">
									{ d }
								</span>
							) ) }
						</span>
						<span className="app-notice__actions">
							{ n.action && (
								<a className="button button--small" href={ n.action.url }>
									{ n.action.label }
								</a>
							) }
							{ n.choices?.map( ( c, i ) =>
								c.url && c.same ? (
									<a key={ c.id } className={ i === 0 ? 'button button--small button--primary' : 'button button--small' } href={ c.url } data-choice={ c.id }>
										{ c.label }
									</a>
								) : c.url ? (
									<a key={ c.id } className="button button--small button--primary" href={ c.url } target="_blank" rel="noopener noreferrer" onClick={ () => dismiss( n.id, c.id ) }>
										{ c.label }
										<span className="screen-reader-text">{ ' ' }{ __( '(opens in a new tab)', 'flareo' ) }</span>
									</a>
								) : (
									<button key={ c.id } type="button" className={ i === ( n.choices?.length ?? 0 ) - 1 ? 'button button--small button--link' : 'button button--small' } onClick={ () => dismiss( n.id, c.id ) }>
										{ c.label }
									</button>
								)
							) }
							{ n.dismissible && (
								<button type="button" className="app-notice__dismiss" aria-label={ __( 'Dismiss this notice', 'flareo' ) } onClick={ () => dismiss( n.id ) }>
									<Icon name="x" />
								</button>
							) }
						</span>
					</span>
				</Notice>
			) ) }
		</div>
	);
}

/** Placeholder rows (Alpha skeleton), the same as the page frame PHP prints before the app runs. */
export function SkeletonRows( { rows = 5, label }: { rows?: number; label?: string } ) {
	const widths = [ '', ' skeleton__line--half', '', ' skeleton__line--third', '' ];
	return (
		<div className="skeleton" role="status" aria-label={ label ?? __( 'Loading', 'flareo' ) }>
			{ Array.from( { length: rows }, ( _, i ) => (
				<span key={ i } className={ `skeleton__line${ widths[ i % widths.length ] }` } />
			) ) }
		</div>
	);
}

/** A failed or timed-out load: the reason and "Try again". Never a screen stuck on loading. */
export function LoadError( { message, onRetry }: { message: string; onRetry: () => void } ) {
	return (
		<Notice kind="danger">
			<span className="load-error">
				<span>{ message }</span>
				<button type="button" className="button button--small" onClick={ onRetry }>
					{ __( 'Try again', 'flareo' ) }
				</button>
			</span>
		</Notice>
	);
}

export function Spinner() {
	return <span className="spinner spinner--sm" role="status" aria-label={ __( 'Loading', 'flareo' ) } />;
}

/** The maker's card in every aside (§19.3 item 6): neutral, links to AnalogWP. A plain card, no tint. */
export function MakerCard() {
	return (
		<section className="card">
			<div className="card__header card__header--stacked">
				<div className="card__icon card__icon--ink" aria-hidden="true">
					<Icon name="assistant" size="lg" /> { /* The Flareo mark, as in the header (owner). */ }
				</div>
				<div className="card__heading">
					<h3 className="card__title">{ __( 'Made by AnalogWP', 'flareo' ) }</h3>
					<p className="card__description">{ __( 'Flareo AI is free and open source.', 'flareo' ) }</p>
				</div>
			</div>
			<div className="card__footer cluster">
				{ /* The owner's words. The name says where it goes, and starts with the visible text (WCAG 2.5.3). */ }
				<a className="button button--primary" href="https://analogwp.com/" target="_blank" rel="noopener noreferrer" aria-label={ __( 'Take a look at analogwp.com (opens in a new tab)', 'flareo' ) }>
					{ __( 'Take a look', 'flareo' ) }
				</a>
			</div>
		</section>
	);
}

const FOCUSABLE = __( 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])', 'flareo' );

/**
 * A modal dialog's focus: moved in on open (to [data-autofocus], else the first control), kept inside with Tab,
 * Escape closes, and focus goes back to what opened it.
 */
function useDialog( onClose: () => void ) {
	const ref = useRef< HTMLDivElement >( null );
	const close = useRef( onClose );
	close.current = onClose;
	useEffect( () => {
		const back = document.activeElement as HTMLElement | null;
		const root = ref.current;
		const first = root?.querySelector< HTMLElement >( '[data-autofocus]' ) || root?.querySelector< HTMLElement >( FOCUSABLE );
		first?.focus();
		const onKey = ( e: KeyboardEvent ) => {
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				close.current();
				return;
			}
			if ( e.key !== 'Tab' || ! root ) return;
			const items = Array.from( root.querySelectorAll< HTMLElement >( FOCUSABLE ) ).filter( ( el ) => el.getClientRects().length > 0 );
			if ( ! items.length ) return;
			const a = items[ 0 ];
			const z = items[ items.length - 1 ];
			if ( e.shiftKey && document.activeElement === a ) {
				e.preventDefault();
				z.focus();
			} else if ( ! e.shiftKey && document.activeElement === z ) {
				e.preventDefault();
				a.focus();
			}
		};
		// Focus that lands outside (Safari's Tab skips links and buttons, so the Tab check above can miss the edge)
		// comes back to the first control.
		const onFocusIn = ( e: FocusEvent ) => {
			if ( root && e.target instanceof Node && ! root.contains( e.target ) ) ( root.querySelector< HTMLElement >( FOCUSABLE ) ?? root ).focus();
		};
		document.addEventListener( 'keydown', onKey );
		document.addEventListener( 'focusin', onFocusIn );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			document.removeEventListener( 'focusin', onFocusIn );
			if ( back && document.contains( back ) ) back.focus();
		};
	}, [] );
	return ref;
}

/** Alpha side drawer (a modal dialog). `wide` is the plugin's drawer--wide for long Markdown. */
export function Drawer( { title, wide, onClose, footer, children }: { title: string; wide?: boolean; onClose: () => void; footer: ReactNode; children: ReactNode } ) {
	const ref = useDialog( onClose );
	const id = useId();
	return (
		<div
			className="drawer-overlay"
			ref={ ref }
			onMouseDown={ ( e ) => {
				if ( e.target === e.currentTarget ) onClose();
			} }
		>
			<aside className={ `drawer${ wide ? ' drawer--wide' : '' }` } role="dialog" aria-modal="true" aria-labelledby={ id }>
				<div className="drawer__header">
					<h3 className="drawer__title" id={ id }>
						{ title }
					</h3>
					<button className="drawer__close" type="button" aria-label={ __( 'Close', 'flareo' ) } onClick={ onClose }>
						<Icon name="x" size="md" />
					</button>
				</div>
				<div className="drawer__body">{ children }</div>
				<div className="drawer__footer">{ footer }</div>
			</aside>
		</div>
	);
}

/** Alpha confirm modal. */
export function Modal( { title, onClose, footer, children }: { title: string; onClose: () => void; footer: ReactNode; children: ReactNode } ) {
	const ref = useDialog( onClose );
	const id = useId();
	return (
		<div
			className="modal-overlay"
			ref={ ref }
			onMouseDown={ ( e ) => {
				if ( e.target === e.currentTarget ) onClose();
			} }
		>
			<div className="modal" role="dialog" aria-modal="true" aria-labelledby={ id }>
				<div className="modal__header">
					<h3 className="modal__title" id={ id }>
						{ title }
					</h3>
					<button className="modal__close" type="button" aria-label={ __( 'Close', 'flareo' ) } onClick={ onClose }>
						<Icon name="x" size="md" />
					</button>
				</div>
				<div className="modal__body">{ children }</div>
				<div className="modal__footer">{ footer }</div>
			</div>
		</div>
	);
}

/** Focus what was clicked before opening a dialog from it: Safari doesn't focus links and buttons on click, and the
 *  dialog returns focus to the element that had it. */
export const focusOpener = ( e: { currentTarget: EventTarget } ) => ( e.currentTarget as HTMLElement ).focus();
