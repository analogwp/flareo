/**
 * 1.1 D19 (DSGN ia-d19-spec): Connections, the landing page (`page=flareo`). Three page tabs in the band (real links,
 * `&tab=`): MCP Server (`mcp`; the old Connect tab) · API Providers (`providers`; the old AI API Provider page) · Change
 * log (`changes`). MCP Server has the Server card (the module switch, the MCP URL and "Check the server", or the MCP
 * Adapter card until the adapter is active), the connect steps per app type, connected apps, and the Safety card
 * (administrators; other plugins' abilities moved to Context → Abilities). With MCP Server off (D11) the page opens on
 * API Providers, and the MCP Server and Change log tabs show the off card, loading none of the module's routes.
 * Nothing here calls an AI provider by itself. "Check the server" calls this site only.
 */
import { useEffect, useRef, useState, type ReactNode } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { connectionsUrl, contextUrl, errorText, get, mcpOn, post, type ApiError, type ConnectionsTab } from './api';
import { ADAPTER_DONE_KEY, AdapterCard, AdapterNewerNote, adapterBlocks } from './AdapterCard';
import { ProvidersPanel } from './ProvidersScreen';
import { Select } from './Select';
import type { McpApp, McpChange, McpChanges, McpSettings, McpState, OthersState, SelfTest } from './types';
import { AppNotices, Drawer, Icon, LoadError, MakerCard, Modal, Notice, PageNav, Row, Shell, SkeletonRows, Spinner, Toast, Toggle } from './ui';

export type McpTab = ConnectionsTab;
export const mcpUrl = connectionsUrl;

const STATUS_LABEL: Record< string, string > = {
	applied: __( 'Applied', 'flareo' ),
	undone: __( 'Undone', 'flareo' ),
};
const STATUS_BADGE: Record< string, string > = { applied: 'badge badge--success' };

/**
 * The tab from the page (PHP prints data-tab from ?tab=; the harness passes ?tab= too). The old Connect tab and the
 * old AI API Provider screen land on their new tabs; no tab opens MCP Server, or API Providers while MCP is off.
 */
function currentTab(): McpTab {
	const el = document.getElementById( 'flareo-admin' );
	const t = el?.dataset.tab || new URLSearchParams( window.location.search ).get( 'tab' ) || ( el?.dataset.screen === 'providers' ? 'providers' : '' );
	if ( t === 'mcp' || t === 'connect' ) return 'mcp';
	if ( t === 'providers' || t === 'changes' ) return t;
	return mcpOn() ? 'mcp' : 'providers';
}

/** D25 (SMM 18 §11): each tab's lead. */
const LEAD_MCP = __( 'Approve the AI apps that can work on this site, choose Read, Edit or both, and revoke any time.', 'flareo' );
const LEAD_CHANGES = __( 'Every change your AI apps made on this site, before and after, with Undo for most of them.', 'flareo' );

export function McpScreen() {
	const tab = currentTab();
	const on = mcpOn();
	const [ toast, setToast ] = useState( () => {
		try {
			if ( window.sessionStorage.getItem( ADAPTER_DONE_KEY ) ) {
				window.sessionStorage.removeItem( ADAPTER_DONE_KEY );
				return __( 'MCP Adapter is active. You can connect an AI app now.', 'flareo' );
			}
		} catch {
			// No storage: no toast.
		}
		return '';
	} );
	const off = __( 'Off', 'flareo' );
	const nav = (
		<PageNav
			label={ __( 'Connections', 'flareo' ) }
			current={ tab }
			tabs={ [
				{ id: 'mcp', label: __( 'MCP Server', 'flareo' ), href: connectionsUrl( 'mcp' ), off: on ? undefined : off },
				{ id: 'providers', label: __( 'API Providers', 'flareo' ), href: connectionsUrl( 'providers' ) },
				{ id: 'changes', label: __( 'Change log', 'flareo' ), href: connectionsUrl( 'changes' ), off: on ? undefined : off },
			] }
		/>
	);

	return (
		<Shell nav={ nav }>
			<div className="plugin__body">
				<AppNotices />
				{ /* D25: the active tab owns the heading and lead; API Providers draws its own (in its card, as the loading frame). */ }
				{ tab !== 'providers' && (
					<header className="page-header">
						<h2 className="page-header__title">{ tab === 'changes' ? __( 'Change log', 'flareo' ) : __( 'MCP Server', 'flareo' ) }</h2>
						<p className="page-header__lead">{ tab === 'changes' ? LEAD_CHANGES : LEAD_MCP }</p>
					</header>
				) }
				{ tab === 'providers' ? <ProvidersPanel setToast={ setToast } /> : on ? <McpTabs tab={ tab } setToast={ setToast } /> : <McpOff /> }
			</div>
			{ toast && <Toast text={ toast } onDone={ () => setToast( '' ) } /> }
		</Shell>
	);
}

/** MCP Server and Change log: both need the module's /admin/mcp state. */
function McpTabs( { tab, setToast }: { tab: McpTab; setToast: ( t: string ) => void } ) {
	const [ state, setState ] = useState< McpState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	useEffect( () => {
		get< McpState >( '/admin/mcp' ).then( setState, ( e ) => setError( errorText( e ) ) );
	}, [ attempt ] );
	if ( error ) {
		return (
			<LoadError
				message={ error }
				onRetry={ () => {
					setError( '' );
					setAttempt( ( n ) => n + 1 );
				} }
			/>
		);
	}
	if ( ! state ) return <SkeletonRows label={ __( 'Loading MCP Server', 'flareo' ) } />;
	return tab === 'changes' ? <ChangesTab state={ state } setToast={ setToast } /> : <ConnectTab state={ state } setState={ setState } setToast={ setToast } />;
}

/** D19 + SMM 18 §3: MCP Server and Change log while the module is off. The log is kept; none of its code loads (D11). */
export function McpOff( { body }: { body?: string } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const turnOn = async () => {
		setBusy( true );
		setError( '' );
		try {
			await post( '/features', { module: 'mcp', on: true } );
			window.location.reload();
		} catch ( e ) {
			setError( errorText( e ) );
			setBusy( false );
		}
	};
	return (
		<section className="card" aria-labelledby="flareo-mcp-off">
			<div className="card__body stack">
				<div className="gate" data-module="mcp">
					<span className="gate__tile choice__icon" aria-hidden="true">
						<Icon name="sparkles-2" />
					</span>
					<div>
						<h3 className="gate__title" id="flareo-mcp-off">
							{ __( 'MCP Server is turned off', 'flareo' ) }
						</h3>
						<p className="gate__desc">{ body ?? __( 'No AI app can reach this site, and the MCP server doesn’t exist until you turn it back on. Your connected apps and change log are kept. Apps you didn’t revoke reconnect when it’s back on.', 'flareo' ) }</p>
					</div>
					{ window.FlareoAdmin.canManage ? (
						<button type="button" className="button button--primary" disabled={ busy } onClick={ () => void turnOn() }>
							{ busy ? __( 'Turning on…', 'flareo' ) : __( 'Turn on MCP Server', 'flareo' ) }
						</button>
					) : (
						<p className="setting__note">{ __( 'Ask an administrator to turn it on.', 'flareo' ) }</p>
					) }
				</div>
				{ error && <Notice kind="danger">{ error }</Notice> }
			</div>
		</section>
	);
}

/* =============================================================== Connect */

function ConnectTab( { state, setState, setToast }: { state: McpState; setState: ( s: McpState ) => void; setToast: ( t: string ) => void } ) {
	const blocked = adapterBlocks( state.adapter );
	return (
		<div className="columns">
			<div className="columns__main">
				<ServerCard state={ state } blocked={ blocked } />
				{ ! blocked && <ConnectCard state={ state } /> }
				<AppsCard setToast={ setToast } blocked={ blocked } />
			</div>
			<aside className="columns__aside" aria-label={ __( 'Safety', 'flareo' ) }>
				{ state.can.manage && state.settings && <SafetyCard settings={ state.settings } onSaved={ ( settings ) => setState( { ...state, settings } ) } setToast={ setToast } /> }
				<MakerCard />
			</aside>
		</div>
	);
}

function Card( { title, description, action, children, id }: { title: string; description?: string; action?: ReactNode; children: ReactNode; id?: string } ) {
	return (
		<section className="card" aria-labelledby={ id }>
			<div className="card__header">
				<div className="card__heading">
					<h3 className="card__title" id={ id }>
						{ title }
					</h3>
					{ description && <p className="card__description">{ description }</p> }
				</div>
				{ action }
			</div>
			<div className="card__body stack">{ children }</div>
		</section>
	);
}

function ServerCard( { state, blocked }: { state: McpState; blocked: boolean } ) {
	const [ confirmOff, setConfirmOff ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ offError, setOffError ] = useState( '' );
	const turnOff = async () => {
		setBusy( true );
		setOffError( '' );
		try {
			await post( '/features', { module: 'mcp', on: false } );
			window.location.reload();
		} catch ( e ) {
			setOffError( errorText( e ) );
			setBusy( false );
		}
	};
	return (
		<Card
			id="flareo-mcp-server"
			title={ __( 'Server', 'flareo' ) }
			description={ __( 'Let your AI app (Claude, ChatGPT, Cursor and others) work on this site. Apps connect straight here once you approve them.', 'flareo' ) }
		>
			{ /* D25 (owner): the switch is the first control in the body, so the description gets the full width. Off, this
			   card isn't drawn: the tab shows the "MCP Server is turned off" card with Turn on (McpOff). */ }
			{ state.can.manage && <Toggle label={ __( 'MCP Server is on', 'flareo' ) } checked onChange={ () => setConfirmOff( true ) } /> }
			{ ! state.https && (
				<Notice kind="warning">
					<strong>{ __( 'This site uses http://.', 'flareo' ) }</strong> { __( 'Claude.ai and ChatGPT need HTTPS. Use Claude Desktop, Cursor or WP-CLI, or turn on HTTPS.', 'flareo' ) }
				</Notice>
			) }
			{ blocked ? (
				<>
					<AdapterCard adapter={ state.adapter } />
					<p className="setting__note">{ __( 'Your MCP server URL and the steps for your app appear here once MCP Adapter is active.', 'flareo' ) }</p>
				</>
			) : (
				<>
					<div className="field">
						<label className="field__label" htmlFor="flareo-mcp-url">
							{ __( 'MCP server URL', 'flareo' ) }
						</label>
						<CopyField id="flareo-mcp-url" value={ state.url } />
						<p className="field__hint">{ __( 'Paste this into your AI app. It\'s this site\'s own address: nothing passes through AnalogWP.', 'flareo' ) }</p>
					</div>
					{ ! state.oauth && <Notice kind="info">{ __( 'This site lives in a subfolder, so web apps can\'t sign in here. Use an Application Password from Users → Profile with Claude Desktop or Cursor.', 'flareo' ) }</Notice> }
					{ state.can.manage && <SelfTestRow /> }
					<AdapterNewerNote adapter={ state.adapter } />
				</>
			) }
			{ offError && <Notice kind="danger">{ offError }</Notice> }
			{ confirmOff && (
				<Modal
					title={ __( 'Turn off MCP Server?', 'flareo' ) }
					onClose={ () => setConfirmOff( false ) }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setConfirmOff( false ) } disabled={ busy } data-autofocus>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button type="button" className="button button--primary" onClick={ () => void turnOff() } disabled={ busy }>
								{ busy ? __( 'Turning off…', 'flareo' ) : __( 'Turn off', 'flareo' ) }
							</button>
						</>
					}
				>
					<p>{ __( 'Every connected app loses access right away. Connections and the change log are kept.', 'flareo' ) }</p>
				</Modal>
			) }
		</Card>
	);
}

/** Read-only value + Copy (mcp-spec §6). Clipboard blocked: the value is selected and the hint says how to copy. */
export function CopyField( { id, value }: { id: string; value: string } ) {
	const ref = useRef< HTMLInputElement >( null );
	return (
		<div className="copy-field">
			<input ref={ ref } id={ id } className="copy-field__value" type="text" readOnly value={ value } onFocus={ ( e ) => e.currentTarget.select() } spellCheck={ false } />
			<CopyButton text={ value } onBlocked={ () => ref.current?.select() } />
		</div>
	);
}

function CopyButton( { text, onBlocked, label }: { text: string; onBlocked?: () => void; label?: string } ) {
	const [ state, setState ] = useState< '' | 'copied' | 'blocked' >( '' );
	useEffect( () => {
		if ( state !== 'copied' ) return;
		const t = window.setTimeout( () => setState( '' ), 2000 );
		return () => window.clearTimeout( t );
	}, [ state ] );
	const copy = async () => {
		try {
			await navigator.clipboard.writeText( text );
			setState( 'copied' );
		} catch {
			setState( 'blocked' );
			onBlocked?.();
		}
	};
	return (
		<>
			<button type="button" className={ `button button--small${ state === 'copied' ? ' is-copied' : '' }` } onClick={ () => void copy() } aria-label={ label }>
				{ state === 'copied' && <Icon name="check" /> }
				{ state === 'copied' ? __( 'Copied', 'flareo' ) : __( 'Copy', 'flareo' ) }
			</button>
			<span className="screen-reader-text" aria-live="polite">
				{ state === 'copied' ? __( 'Copied to clipboard', 'flareo' ) : '' }
			</span>
			{ state === 'blocked' && <span className="field__hint copy-field__blocked">{ __( 'Press Ctrl+C (⌘C on Mac) to copy.', 'flareo' ) }</span> }
		</>
	);
}

const SELF_TEST: Record< string, { kind: 'success' | 'warning' | 'danger'; title: string } > = {
	good: { kind: 'success', title: __( 'The server answers, and sign-in works.', 'flareo' ) },
	fallback: { kind: 'warning', title: __( 'Your host removes the Authorization header.', 'flareo' ) },
	blocked: { kind: 'warning', title: __( 'A firewall blocks some requests.', 'flareo' ) },
	unreachable: { kind: 'danger', title: __( 'The server can\'t be reached.', 'flareo' ) },
	off: { kind: 'danger', title: __( 'MCP Adapter isn\'t active.', 'flareo' ) },
};

function SelfTestRow() {
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState< SelfTest | null >( null );
	const [ error, setError ] = useState( '' );
	const run = async ( path: string ) => {
		setBusy( true );
		setError( '' );
		try {
			setResult( await post< SelfTest >( path ) );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	const shown = result ? SELF_TEST[ result.status ] ?? SELF_TEST.unreachable : null;
	return (
		<div className="stack stack--tight">
			<div className="setting__inline">
				<button type="button" className="button button--small" disabled={ busy } onClick={ () => void run( '/admin/mcp/self-test' ) }>
					{ busy ? __( 'Checking…', 'flareo' ) : __( 'Check the server', 'flareo' ) }
				</button>
				{ busy && <Spinner /> }
			</div>
			<div role="status" aria-live="polite">
				{ shown && result && (
					<Notice kind={ shown.kind }>
						<strong>{ shown.title }</strong> { result.status === 'good' ? __( 'Web apps can connect.', 'flareo' ) : result.fix }
						{ result.htaccess_fixable && (
							<>
								{ ' ' }
								<button type="button" className="button button--small" disabled={ busy } onClick={ () => void run( '/admin/mcp/self-test/fix' ) }>
									{ __( 'Add the .htaccess line', 'flareo' ) }
								</button>
							</>
						) }
					</Notice>
				) }
				{ error && <Notice kind="danger">{ error }</Notice> }
			</div>
		</div>
	);
}

type Client = 'web' | 'desktop' | 'cli';
const CLIENT_KEY = 'flareo-mcp-client';

function ConnectCard( { state }: { state: McpState } ) {
	const [ client, setClient ] = useState< Client >( () => {
		try {
			const v = window.localStorage.getItem( CLIENT_KEY );
			return v === 'desktop' || v === 'cli' ? v : 'web';
		} catch {
			return 'web';
		}
	} );
	const pick = ( c: Client ) => {
		setClient( c );
		try {
			window.localStorage.setItem( CLIENT_KEY, c );
		} catch {
			// Private mode: remembered for this page only.
		}
	};
	const slug = ( ( () => {
		try {
			return new URL( state.url ).hostname;
		} catch {
			return 'my-site';
		}
	} )() ).replace( /^www\./, '' ).replace( /[^a-z0-9]+/gi, '-' ).replace( /^-|-$/g, '' ).toLowerCase() || 'my-site';
	const config = JSON.stringify( { mcpServers: { [ slug ]: { url: state.url } } }, null, 2 );
	// MCP Adapter's own STDIO bridge, pointed at Flareo's server; it runs as the user named.
	const user = window.FlareoAdmin.userLogin || __( 'your-username', 'flareo' );
	const options: [ Client, string ][] = [
		[ 'web', __( 'Claude.ai or ChatGPT', 'flareo' ) ],
		[ 'desktop', __( 'Claude Desktop or Cursor', 'flareo' ) ],
		[ 'cli', __( 'WP-CLI', 'flareo' ) ],
	];
	return (
		<Card id="flareo-mcp-connect" title={ __( 'Connect an app', 'flareo' ) } description={ __( 'Pick where you use AI. You approve every new connection on this site.', 'flareo' ) }>
			<div className="segmented segmented--wrap" role="radiogroup" aria-label={ __( 'Where you use AI', 'flareo' ) }>
				{ options.map( ( [ id, label ] ) => (
					<label key={ id } className={ `segmented__option${ client === id ? ' segmented__option--current' : '' }` }>
						<input className="segmented__input" type="radio" name="flareo-mcp-client" checked={ client === id } onChange={ () => pick( id ) } />
						{ label }
					</label>
				) ) }
			</div>
			{ client === 'web' && <p className="field__hint">{ __( 'In ChatGPT, only Business, Enterprise and Edu plans can make changes. Other plans can read only.', 'flareo' ) }</p> }
			<ol className="steps" data-client={ client }>
				{ client === 'web' && (
					<>
						<Step text={ __( 'In Claude.ai, open <path>Settings → Connectors → Add custom connector</path>. In ChatGPT, open <path>Settings → Plugins</path> and add a custom MCP server.', 'flareo' ) } />
						<Step text={ __( 'Paste the MCP server URL from above, then choose Add or Connect.', 'flareo' ) } />
						<Step text={ __( 'This site opens and asks you to approve. Check the app\'s name and your user, then choose Approve.', 'flareo' ) } />
					</>
				) }
				{ client === 'desktop' && (
					<>
						<Step text={ __( 'Add this site to your app\'s MCP settings. In Cursor that\'s mcp.json; Claude Desktop also takes the URL under <path>Settings → Connectors</path>.', 'flareo' ) }>
							<CodeBlock code={ config } label={ __( 'Copy the configuration', 'flareo' ) } />
						</Step>
						<Step text={ __( 'Start a chat. This site opens in your browser to approve.', 'flareo' ) } />
						<Step text={ __( 'No browser on that machine? Use an Application Password from <path>Users → Profile</path> instead.', 'flareo' ) } />
					</>
				) }
				{ client === 'cli' && (
					<>
						<Step text={ __( 'For local and development sites. Run this on the server:', 'flareo' ) }>
							<CodeBlock code={ `wp mcp-adapter serve --server=flareo --user=${ user }` } label={ __( 'Copy the command', 'flareo' ) } />
						</Step>
						<Step text={ __( 'Set it as your app\'s STDIO command. The app acts as the user you name after --user.', 'flareo' ) } />
					</>
				) }
			</ol>
			<p className="field__hint">{ __( 'Your app will list 4 tools. They reach every Flareo ability, and other plugins’ abilities you allow.', 'flareo' ) }</p>
		</Card>
	);
}

/** One numbered step: its text, where <path>…</path> marks a menu path ("Settings → Connectors", set in 600), then
 *  any code block. */
export function Step( { text, children }: { text: string; children?: ReactNode } ) {
	return (
		<li className="steps__item">
			<div className="steps__body">
				<p className="steps__text">{ createInterpolateElement( text, { path: <span className="steps__path" /> } ) }</p>
				{ children }
			</div>
		</li>
	);
}

export function CodeBlock( { code, label }: { code: string; label: string } ) {
	return (
		<div className="code-block">
			<pre className="code-block__pre" tabIndex={ 0 }>
				<code>{ code }</code>
			</pre>
			<span className="code-block__copy">
				<CopyButton text={ code } label={ label } />
			</span>
		</div>
	);
}

/** Letter tile + name + host (never a logo an app sends: anyone can claim any name). */
export function ClientId( { name, host }: { name: string; host?: string } ) {
	const letter = ( name.trim().charAt( 0 ) || '?' ).toUpperCase();
	return (
		<span className="client">
			<span className="client__avatar" aria-hidden="true">
				{ letter }
			</span>
			<span>
				<span className="client__name">{ name || __( 'Unnamed app', 'flareo' ) }</span>
				{ host && <span className="client__host">{ host }</span> }
			</span>
		</span>
	);
}

const fmtDate = ( unix: number ) => ( unix ? new Date( unix * 1000 ).toLocaleDateString( undefined, { year: 'numeric', month: 'short', day: 'numeric' } ) : '' );
function relative( unix: number ): string {
	if ( ! unix ) return __( 'Never', 'flareo' );
	const s = Math.max( 0, Date.now() / 1000 - unix );
	if ( s < 60 ) return __( 'Just now', 'flareo' );
	if ( s < 3600 ) return sprintf( /* translators: %s: minutes. */ _n( '%s minute ago', '%s minutes ago', Math.floor( s / 60 ), 'flareo' ), String( Math.floor( s / 60 ) ) );
	if ( s < 86400 ) return sprintf( /* translators: %s: hours. */ _n( '%s hour ago', '%s hours ago', Math.floor( s / 3600 ), 'flareo' ), String( Math.floor( s / 3600 ) ) );
	return fmtDate( unix );
}

/** D22: an app's access is Read, Edit or both (two independent scopes). Old scope names map; anything else is ignored. */
type Access = { read: boolean; edit: boolean };
const accessOf = ( scope: string[] = [] ): Access => ( {
	read: scope.some( ( s ) => /(^|\.)read$/.test( s ) ),
	edit: scope.some( ( s ) => /(^|\.)(edit|write)$/.test( s ) ),
} );
const accessLabel = ( a: Access ) => ( a.read && a.edit ? __( 'Read + Edit', 'flareo' ) : a.edit ? __( 'Edit', 'flareo' ) : a.read ? __( 'Read', 'flareo' ) : '' );

function AccessBadge( { scope }: { scope: string[] } ) {
	const a = accessOf( scope );
	const label = accessLabel( a );
	return label ? <span className={ a.edit ? 'badge badge--accent' : 'badge' }>{ label }</span> : null;
}

/** D22: the same two checkboxes as the approve screen; at least one. Applies from the app's next request. */
function AccessDialog( { app, onClose, onSaved }: { app: McpApp; onClose: () => void; onSaved: ( a: McpApp, text: string ) => void } ) {
	const [ v, setV ] = useState< Access >( () => accessOf( app.scope ) );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const none = ! v.read && ! v.edit;
	const save = async () => {
		if ( none ) return;
		setBusy( true );
		setError( '' );
		try {
			const scope = [ ...( v.read ? [ 'read' ] : [] ), ...( v.edit ? [ 'edit' ] : [] ) ];
			const saved = await post< McpApp >( `/admin/mcp/apps/${ app.user_id }/${ app.id }`, { scope } );
			const next = saved && Array.isArray( saved.scope ) ? saved : { ...app, scope };
			/* translators: 1: app name, 2: Read, Edit or Read + Edit. */
			onSaved( next, sprintf( __( '%1$s’s access is now %2$s.', 'flareo' ), app.client_name || __( 'The app', 'flareo' ), accessLabel( accessOf( next.scope ) ) ) );
		} catch ( e ) {
			setError( errorText( e ) );
			setBusy( false );
		}
	};
	const box = ( key: keyof Access, text: string ) => (
		<label className="checkbox">
			<input className="checkbox__input" type="checkbox" checked={ v[ key ] } disabled={ busy } onChange={ ( e ) => setV( ( x ) => ( { ...x, [ key ]: e.target.checked } ) ) } aria-describedby={ none ? 'flareo-access-error' : undefined } />
			<span>{ text }</span>
		</label>
	);
	return (
		<Modal
			/* translators: %s: app name. */
			title={ sprintf( __( 'Change access: %s', 'flareo' ), app.client_name ) }
			onClose={ onClose }
			footer={
				<>
					<button type="button" className="button" onClick={ onClose } disabled={ busy }>
						{ __( 'Cancel', 'flareo' ) }
					</button>
					<button type="button" className="button button--primary" onClick={ () => void save() } disabled={ busy || none }>
						{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save', 'flareo' ) }
					</button>
				</>
			}
		>
			<fieldset className="access-choice">
				<legend className="access-choice__legend">{ __( 'What can this app do?', 'flareo' ) }</legend>
				{ box( 'read', __( 'Read: can look at this site, but not change anything.', 'flareo' ) ) }
				{ box( 'edit', __( 'Edit: can change anything you can change on this site.', 'flareo' ) ) }
				{ none ? (
					<p className="field__message field__message--error" id="flareo-access-error" role="alert">
						{ __( 'Tick Read, Edit or both.', 'flareo' ) }
					</p>
				) : (
					v.read && v.edit && <p className="field__hint">{ __( 'This app can do anything you can do on this site.', 'flareo' ) }</p>
				) }
				<p className="field__hint">{ __( 'It applies from the app’s next request.', 'flareo' ) }</p>
			</fieldset>
			{ error && <Notice kind="danger">{ error }</Notice> }
		</Modal>
	);
}

function AppsCard( { setToast, blocked }: { setToast: ( t: string ) => void; blocked: boolean } ) {
	const [ apps, setApps ] = useState< McpApp[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ revoking, setRevoking ] = useState< McpApp | null >( null );
	const [ changing, setChanging ] = useState< McpApp | null >( null );
	const [ busy, setBusy ] = useState( false );
	const opener = useRef< HTMLElement | null >( null );
	useEffect( () => {
		get< McpApp[] >( '/admin/mcp/apps' ).then( ( a ) => setApps( Array.isArray( a ) ? a : [] ), ( e ) => setError( errorText( e ) ) );
	}, [ attempt ] );
	const site = window.location.hostname;
	const revoke = async ( app: McpApp ) => {
		setBusy( true );
		try {
			await apiFetch( { path: `/p21-flareo/v1/admin/mcp/apps/${ app.user_id }/${ app.id }`, method: 'DELETE' } );
			setApps( ( a ) => ( a ?? [] ).filter( ( x ) => ! ( x.id === app.id && x.user_id === app.user_id ) ) );
			/* translators: %s: app name. */
			setToast( sprintf( __( '%s is disconnected.', 'flareo' ), app.client_name || __( 'The app', 'flareo' ) ) );
			setRevoking( null );
		} catch ( e ) {
			setError( errorText( e ) );
			setRevoking( null );
		} finally {
			setBusy( false );
		}
	};
	return (
		<Card id="flareo-mcp-apps" title={ __( 'Connected apps', 'flareo' ) } description={ __( 'Each app acts as the user shown, with that user\'s permissions.', 'flareo' ) }>
			{ error && (
				<LoadError
					message={ error }
					onRetry={ () => {
						setError( '' );
						setAttempt( ( n ) => n + 1 );
					} }
				/>
			) }
			{ ! apps && ! error && <SkeletonRows rows={ 3 } label={ __( 'Loading connected apps', 'flareo' ) } /> }
			{ apps && apps.length === 0 && (
				<div className="empty-state">
					<div className="empty-state__icon" aria-hidden="true">
						<Icon name="sparkles" size="lg" />
					</div>
					<h4 className="empty-state__title">{ __( 'No apps connected yet', 'flareo' ) }</h4>
					<p className="empty-state__description">{ blocked ? __( 'Once MCP Adapter is active, connect an app with the steps that appear above. Each app shows up here after you approve it.', 'flareo' ) : __( 'Follow the steps above. Each app shows up here after you approve it.', 'flareo' ) }</p>
				</div>
			) }
			{ apps && apps.length > 0 && (
				<div className="list-table list-table--flush list-table--stack">
					<table className="list-table__table">
						<thead>
							<tr>
								<th className="list-table__head-cell">{ __( 'App', 'flareo' ) }</th>
								<th className="list-table__head-cell">{ __( 'Acts as', 'flareo' ) }</th>
								<th className="list-table__head-cell">{ __( 'Access', 'flareo' ) }</th>
								<th className="list-table__head-cell">{ __( 'Connected', 'flareo' ) }</th>
								<th className="list-table__head-cell">{ __( 'Last used', 'flareo' ) }</th>
								<th className="list-table__head-cell">
									<span className="screen-reader-text">{ __( 'Revoke', 'flareo' ) }</span>
								</th>
							</tr>
						</thead>
						<tbody>
							{ apps.map( ( a ) => (
								<tr key={ `${ a.user_id }-${ a.id }` } className="list-table__row">
									<td data-label={ __( 'App', 'flareo' ) } className="list-table__cell">
										<ClientId name={ a.client_name } host={ a.verified } />
									</td>
									<td data-label={ __( 'Acts as', 'flareo' ) } className="list-table__cell">{ a.user || __( '(deleted user)', 'flareo' ) }</td>
									<td data-label={ __( 'Access', 'flareo' ) } className="list-table__cell">
										<AccessBadge scope={ a.scope } />
									</td>
									<td data-label={ __( 'Connected', 'flareo' ) } className="list-table__cell list-table__cell--muted">{ fmtDate( a.created ) }</td>
									<td data-label={ __( 'Last used', 'flareo' ) } className="list-table__cell list-table__cell--muted">{ relative( a.last_used ) }</td>
									<td className="list-table__cell">
										<span className="cluster cluster--tight apps__actions">
										<button
											type="button"
											className="button button--small"
											/* translators: %s: app name. */
											aria-label={ sprintf( __( 'Change access: %s', 'flareo' ), a.client_name ) }
											onClick={ ( e ) => {
												opener.current = e.currentTarget;
												setChanging( a );
											} }
										>
											{ __( 'Change access', 'flareo' ) }
										</button>
										<button
											type="button"
											className="button button--small"
											/* translators: %s: app name. */
											aria-label={ sprintf( __( 'Revoke %s', 'flareo' ), a.client_name ) }
											onClick={ ( e ) => {
												opener.current = e.currentTarget;
												setRevoking( a );
											} }
										>
											{ __( 'Revoke', 'flareo' ) }
										</button>
										</span>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			{ changing && (
				<AccessDialog
					app={ changing }
					onClose={ () => {
						setChanging( null );
						requestAnimationFrame( () => opener.current?.focus() );
					} }
					onSaved={ ( next, text ) => {
						setApps( ( list ) => ( list ?? [] ).map( ( x ) => ( x.id === next.id && x.user_id === next.user_id ? next : x ) ) );
						setToast( text );
						setChanging( null );
						requestAnimationFrame( () => opener.current?.focus() );
					} }
				/>
			) }
			{ revoking && (
				<Modal
					/* translators: %s: app name. */
					title={ sprintf( __( 'Revoke %s?', 'flareo' ), revoking.client_name ) }
					onClose={ () => {
						setRevoking( null );
						opener.current?.focus();
					} }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setRevoking( null ) } disabled={ busy }>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button type="button" className="button button--danger" onClick={ () => void revoke( revoking ) } disabled={ busy }>
								{ busy ? __( 'Revoking…', 'flareo' ) : __( 'Revoke', 'flareo' ) }
							</button>
						</>
					}
				>
					<p>{ /* translators: 1: app name, 2: site host. */ sprintf( __( '%1$s loses access to %2$s right away. Its past changes stay in the change log, and you can still undo them.', 'flareo' ), revoking.client_name, site ) }</p>
				</Modal>
			) }
		</Card>
	);
}

function SafetyCard( { settings, onSaved, setToast }: { settings: McpSettings; onSaved: ( s: McpSettings ) => void; setToast: ( t: string ) => void } ) {
	const [ draft, setDraft ] = useState< Partial< McpSettings > >( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ confirm, setConfirm ] = useState< 'revoke-all' | null >( null );
	const v = { ...settings, ...draft };
	const dirty = Object.keys( draft ).length > 0;
	const save = async ( changes: Partial< McpSettings >, text: string ) => {
		setBusy( true );
		setError( '' );
		try {
			onSaved( await post< McpSettings >( '/admin/mcp/settings', changes ) );
			setToast( text );
			return true;
		} catch ( e ) {
			setError( errorText( e ) );
			return false;
		} finally {
			setBusy( false );
		}
	};
	const revokeAll = async () => {
		setBusy( true );
		try {
			const r = await post< { revoked: number } >( '/admin/mcp/apps/revoke-all' );
			/* translators: %s: number of apps. */
			setToast( sprintf( _n( '%s app disconnected.', '%s apps disconnected.', r?.revoked ?? 0, 'flareo' ), String( r?.revoked ?? 0 ) ) );
			window.setTimeout( () => window.location.reload(), 600 );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
			setConfirm( null );
		}
	};
	return (
		<section className="card" aria-labelledby="flareo-mcp-safety">
			<div className="card__header card__header--stacked">
				<h3 className="card__title" id="flareo-mcp-safety">
					{ __( 'Safety', 'flareo' ) }
				</h3>
				<p className="card__description">{ __( 'Administrators only.', 'flareo' ) }</p>
			</div>
			<div className="card__body stack">
				{ /* D19: the other-plugins switch and list moved to Context → Abilities (pointer for 1.1 upgraders; drop in 1.2). */ }
				<p className="setting__note">
					{ __( 'Other plugins’ abilities are now in Context → Abilities.', 'flareo' ) } <a href={ contextUrl( 'abilities' ) }>{ __( 'Go to Abilities', 'flareo' ) }</a>
				</p>
				<Toggle
					label={ __( 'Also allow MCP Adapter\'s default server', 'flareo' ) }
					hint={ __( 'MCP Adapter has its own server that lists the public abilities of every plugin on this site, and any logged-in user, even a subscriber, can see that list. It skips Flareo AI’s change log and undo. Leave it off unless another tool needs it', 'flareo' ) }
					checked={ settings.default_server }
					disabled={ busy }
					onChange={ ( on ) => void save( { default_server: on }, on ? __( 'The default server is on.', 'flareo' ) : __( 'The default server is off.', 'flareo' ) ) }
				/>
				{ settings.default_server && (
					<Notice kind="warning">
						<strong>{ __( 'The default server is on.', 'flareo' ) }</strong> { __( 'Apps that use it skip Flareo AI\'s change log and undo.', 'flareo' ) }
					</Notice>
				) }
				<p className="setting__note">{ __( 'If you deactivate or delete Flareo AI, MCP Adapter\'s default server turns back on for logged-in users. Deactivate MCP Adapter too if nothing else uses it.', 'flareo' ) }</p>
				<div className="settings">
					<Row label={ __( 'Keep the change log for', 'flareo' ) } htmlFor="flareo-mcp-retention" hint={ __( 'Or the last 10,000 changes, whichever is fewer.', 'flareo' ) }>
						<Select
							id="flareo-mcp-retention"
							label={ __( 'Keep the change log for', 'flareo' ) }
							value={ String( v.retention_days ) }
							onChange={ ( d ) => setDraft( ( x ) => ( { ...x, retention_days: Number( d ) } ) ) }
							options={ [
								{ value: '30', label: __( '30 days', 'flareo' ) },
								{ value: '90', label: __( '90 days', 'flareo' ) },
								{ value: '365', label: __( '1 year', 'flareo' ) },
							] }
						/>
					</Row>
					<Row label={ __( 'Requests per minute, per app', 'flareo' ) } htmlFor="flareo-mcp-rate">
						<input id="flareo-mcp-rate" className="field__input field__input--narrow" type="number" min={ 1 } max={ 600 } value={ v.rate_per_minute } onChange={ ( e ) => setDraft( ( d ) => ( { ...d, rate_per_minute: Math.max( 1, Math.min( 600, Number( e.target.value ) || 1 ) ) } ) ) } />
					</Row>
				</div>
				{ dirty && (
					<div className="setting__inline">
						<button type="button" className="button button--primary button--small" disabled={ busy } onClick={ () => void save( draft, __( 'Changes saved.', 'flareo' ) ).then( ( ok ) => ok && setDraft( {} ) ) }>
							{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save changes', 'flareo' ) }
						</button>
						<button type="button" className="button button--small" disabled={ busy } onClick={ () => setDraft( {} ) }>
							{ __( 'Discard', 'flareo' ) }
						</button>
					</div>
				) }
				{ error && <Notice kind="danger">{ error }</Notice> }
				<div className="card__divider" />
				<div className="stack stack--tight">
					<h4 className="card__section-title">{ __( 'Danger zone', 'flareo' ) }</h4>
					<div>
						<button type="button" className="button button--danger button--small" onClick={ () => setConfirm( 'revoke-all' ) }>
							{ __( 'Disconnect all apps', 'flareo' ) }
						</button>
					</div>
					<p className="field__hint">{ __( 'Ends every connection now. Each app has to be approved again.', 'flareo' ) }</p>
				</div>
			</div>
			{ confirm === 'revoke-all' && (
				<Modal
					title={ __( 'Disconnect all apps?', 'flareo' ) }
					onClose={ () => setConfirm( null ) }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setConfirm( null ) } disabled={ busy }>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button type="button" className="button button--danger" disabled={ busy } onClick={ () => void revokeAll() }>
								{ busy ? __( 'Disconnecting…', 'flareo' ) : __( 'Disconnect all', 'flareo' ) }
							</button>
						</>
					}
				>
					<p>{ __( 'Every connected app loses access to this site right away. Their past changes stay in the change log, and you can still undo them.', 'flareo' ) }</p>
				</Modal>
			) }
		</section>
	);
}

/* ======================================================= Other plugins */

/** D14: another plugin's ability in the log: the server logs { plugin: namespace, kind } as its before data. */
export function otherOf( row: Pick< McpChange, 'object_type' | 'ability' | 'before_data' > ): { plugin: string; kind: string; label?: string } | null {
	if ( row.object_type !== 'ability' || row.ability.startsWith( 'flareo/' ) ) return null;
	const b = ( row.before_data ?? {} ) as Record< string, unknown >;
	return { plugin: typeof b.plugin === 'string' ? b.plugin : row.ability.split( '/' )[ 0 ], kind: typeof b.kind === 'string' ? b.kind : 'write', label: typeof b.plugin_label === 'string' ? b.plugin_label : undefined };
}

/** Plugin names by namespace, from /admin/mcp/others (loaded once by the tabs that show other plugins' rows). */
const pluginNames: Record< string, string > = {};
const pluginLabel = ( ns: string ) => pluginNames[ ns ] || ns;
export function usePluginNames( rows: Pick< McpChange, 'object_type' | 'ability' | 'before_data' >[] | null | undefined ) {
	const [ , setLoaded ] = useState( 0 );
	const need = !! rows?.some( ( r ) => otherOf( r ) );
	useEffect( () => {
		if ( ! need || Object.keys( pluginNames ).length ) return;
		get< OthersState >( '/admin/mcp/others' ).then(
			( r ) => {
				for ( const src of r?.sources ?? [] ) pluginNames[ src.id ] = src.label;
				setLoaded( ( n ) => n + 1 );
			},
			() => undefined // Names fall back to the namespace.
		);
	}, [ need ] );
	for ( const r of rows ?? [] ) {
		const o = otherOf( r );
		if ( o?.label && ! pluginNames[ o.plugin ] ) pluginNames[ o.plugin ] = o.label;
	}
}

function FragmentRow( { k, v }: { k: string; v: ReactNode } ) {
	return (
		<>
			<dt>{ k }</dt>
			<dd>{ v }</dd>
		</>
	);
}

/* ============================================================ Change log */

const RANGES: [ string, string ][] = [
	[ '7', __( 'Last 7 days', 'flareo' ) ],
	[ '1', __( 'Today', 'flareo' ) ],
	[ '30', __( 'Last 30 days', 'flareo' ) ],
	[ '', __( 'All time', 'flareo' ) ],
];
const VIEWS: [ string, string ][] = [
	[ '', __( 'All', 'flareo' ) ],
	[ 'applied', __( 'Applied', 'flareo' ) ],
	[ 'undone', __( 'Undone', 'flareo' ) ],
];
const day = ( d: Date ) => d.toISOString().slice( 0, 10 );

/** The filters live in the URL (&status=&client=&range=&search=&p=), so a filtered view can be bookmarked. */
function readFilters() {
	const q = new URLSearchParams( window.location.search );
	return { status: q.get( 'status' ) ?? '', client: q.get( 'client' ) ?? '', range: q.get( 'range' ) ?? '', search: q.get( 'search' ) ?? '', page: Math.max( 1, Number( q.get( 'p' ) ) || 1 ) };
}

function ChangesTab( { state, setToast }: { state: McpState; setToast: ( t: string ) => void } ) {
	const [ f, setF ] = useState( readFilters );
	const [ typed, setTyped ] = useState( f.search );
	const [ data, setData ] = useState< McpChanges | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ open, setOpen ] = useState< McpChange | null >( null );
	const [ conflict, setConflict ] = useState< { row: McpChange; by: string; at: string } | null >( null );
	const [ undoing, setUndoing ] = useState( 0 );
	const opener = useRef< HTMLElement | null >( null );

	useEffect( () => {
		const q = new URLSearchParams( { page: String( f.page ), per_page: '20', status: f.status } );
		if ( f.client ) q.set( 'client', f.client );
		if ( f.search ) q.set( 'search', f.search );
		if ( f.range ) {
			const from = new Date();
			from.setUTCDate( from.getUTCDate() - ( Number( f.range ) - 1 ) );
			q.set( 'from', day( from ) );
		}
		setError( '' );
		get< McpChanges >( `/admin/mcp/changes?${ q.toString() }` ).then( setData, ( e ) => setError( errorText( e ) ) );
		// Keep the URL in step (no reload), so the view can be bookmarked or shared.
		const url = new URL( window.location.href );
		for ( const [ k, v ] of Object.entries( { status: f.status, client: f.client, range: f.range, search: f.search, p: f.page > 1 ? String( f.page ) : '' } ) ) {
			if ( v ) url.searchParams.set( k, v );
			else url.searchParams.delete( k );
		}
		window.history.replaceState( null, '', url.toString() );
	}, [ f, attempt ] );

	const set = ( patch: Partial< typeof f > ) => setF( ( x ) => ( { ...x, page: 1, ...patch } ) );
	const pages = data ? Math.max( 1, Math.ceil( data.total / 20 ) ) : 1;
	// D21: no access classes. Whether a change can be undone comes from the server (`undoable`); until it sends that,
	// the old per-ability class map decides (permanent and view rows have no undo).
	const classOf = ( r: McpChange ) => ( state.abilities ?? state.tools )?.[ r.ability ] ?? '';
	const clients = Array.from( new Map( ( data?.items ?? [] ).map( ( r ) => [ r.client_id, r.client_name ] ) ) );
	if ( f.client && ! clients.some( ( [ id ] ) => id === f.client ) ) clients.push( [ f.client, f.client ] );

	const undo = async ( row: McpChange, force = false ) => {
		setUndoing( row.id );
		try {
			await post( `/admin/mcp/changes/${ row.id }/undo`, force ? { force: true } : {} );
			/* translators: %s: object title. */
			setToast( sprintf( __( 'Change undone. %s is back to the earlier version.', 'flareo' ), row.object_title || __( 'The post', 'flareo' ) ) );
			setConflict( null );
			setOpen( null );
			setAttempt( ( n ) => n + 1 );
		} catch ( e ) {
			const err = e as ApiError & { data?: { edited_by?: string; edited_at?: string } };
			if ( err?.code === 'conflict' ) setConflict( { row, by: err.data?.edited_by || __( 'someone', 'flareo' ), at: err.data?.edited_at || '' } );
			/* translators: %s: reason. */ else setToast( sprintf( __( 'Couldn\'t undo: %s', 'flareo' ), errorText( e ).replace( /^Couldn't undo: /, '' ) ) );
		} finally {
			setUndoing( 0 );
		}
	};
	usePluginNames( data?.items );
	// Another plugin's change can't be undone from Flareo (D14).
	const noUndo = ( r: McpChange ) => ( r.undoable === undefined ? [ 'permanent', 'view' ].includes( classOf( r ) ) : ! r.undoable );
	const undoable = ( r: McpChange ) => r.status === 'applied' && ! otherOf( r ) && ! noUndo( r );
	const undoNone = ( r: McpChange ) =>
		r.status === 'undone' ? '' : r.status === 'applied' && otherOf( r ) ? __( 'Another plugin’s change: can’t undo here', 'flareo' ) : r.status === 'applied' && noUndo( r ) ? __( 'Can\'t be undone', 'flareo' ) : r.status === 'applied' ? '' : __( 'Nothing changed', 'flareo' );

	return (
		<section className="card card--flush">
			{ /* D25 (owner): one toolbar row, status pills left, filters right (wrapping under them, flush left). */ }
			<div className="list-toolbar">
				<ul className="views" aria-label={ __( 'Filter by status', 'flareo' ) }>
					{ VIEWS.map( ( [ value, label ] ) => {
						const n = value ? data?.counts?.[ value ] : Object.values( data?.counts ?? {} ).reduce( ( a, b ) => a + b, 0 );
						return (
							<li key={ value } className="views__item">
								<a
									className={ `views__view${ value === f.status ? ' views__view--current' : '' }` }
									href="#"
									aria-current={ value === f.status ? 'true' : undefined }
									onClick={ ( e ) => {
										e.preventDefault();
										set( { status: value } );
									} }
								>
									{ label }
									{ n !== undefined && <span className="views__count"> ({ n })</span> }
								</a>
							</li>
						);
					} ) }
				</ul>
				<form
					className="list-table__toolbar filters"
					role="search"
					onSubmit={ ( e ) => {
						e.preventDefault();
						set( { search: typed.trim() } );
					} }
				>
					<label className="screen-reader-text" htmlFor="flareo-log-client">
						{ __( 'App', 'flareo' ) }
					</label>
					<Select id="flareo-log-client" label={ __( 'App', 'flareo' ) } value={ f.client } onChange={ ( v ) => set( { client: v } ) } options={ [ { value: '', label: __( 'All apps', 'flareo' ) }, ...clients.map( ( [ id, name ] ) => ( { value: id, label: name || id } ) ) ] } />
					<label className="screen-reader-text" htmlFor="flareo-log-range">
						{ __( 'Period', 'flareo' ) }
					</label>
					<Select id="flareo-log-range" label={ __( 'Period', 'flareo' ) } value={ f.range } onChange={ ( v ) => set( { range: v } ) } options={ RANGES.map( ( [ v, l ] ) => ( { value: v, label: l } ) ) } />
					<label className="screen-reader-text" htmlFor="flareo-log-search">
						{ __( 'Search changes', 'flareo' ) }
					</label>
					<input id="flareo-log-search" className="field__input" type="search" placeholder={ __( 'Search changes', 'flareo' ) } value={ typed } onChange={ ( e ) => setTyped( e.target.value ) } />
					<button type="submit" className="button button--small">
						{ __( 'Search', 'flareo' ) }
					</button>
				</form>
			</div>
			{ error && (
				<LoadError
					message={ error }
					onRetry={ () => {
						setError( '' );
						setAttempt( ( n ) => n + 1 );
					} }
				/>
			) }
			{ ! data && ! error && <SkeletonRows label={ __( 'Loading the change log', 'flareo' ) } /> }
			{ data && data.total === 0 && ! f.status && ! f.client && ! f.search && ! f.range ? (
				<div className="empty-state">
					<div className="empty-state__icon" aria-hidden="true">
						<Icon name="book" size="lg" />
					</div>
					<h3 className="empty-state__title">{ __( 'No changes yet', 'flareo' ) }</h3>
					<p className="empty-state__description">{ __( 'When a connected AI app changes something on this site, it shows up here. Most changes can be undone.', 'flareo' ) }</p>
				</div>
			) : (
				data && (
					<div className="list-table list-table--stack">
						<table className="list-table__table">
							<thead>
								<tr>
									<th className="list-table__head-cell">{ __( 'When', 'flareo' ) }</th>
									<th className="list-table__head-cell">{ __( 'Change', 'flareo' ) }</th>
									<th className="list-table__head-cell">{ __( 'App', 'flareo' ) }</th>
									<th className="list-table__head-cell">{ __( 'User', 'flareo' ) }</th>
									<th className="list-table__head-cell">{ __( 'Status', 'flareo' ) }</th>
									<th className="list-table__head-cell">
										<span className="screen-reader-text">{ __( 'Undo', 'flareo' ) }</span>
									</th>
								</tr>
							</thead>
							<tbody>
								{ data.items.length === 0 && (
									<tr className="list-table__row">
										<td className="list-table__cell list-table__cell--muted" colSpan={ 6 }>
											{ __( 'No changes match these filters.', 'flareo' ) }
										</td>
									</tr>
								) }
								{ data.items.map( ( r ) => (
									<tr key={ r.id } className="list-table__row">
										<td data-label={ __( 'When', 'flareo' ) } className="list-table__cell list-table__cell--muted">{ when( r.created_at ) }</td>
										<td className="list-table__cell">
											<a
												className="list-table__primary log__change"
												href={ `#change-${ r.id }` }
												onClick={ ( e ) => {
													e.preventDefault();
													opener.current = e.currentTarget;
													setOpen( r );
												} }
											>
												{ r.summary }
											</a>
											<code className="log__tool mono muted">{ r.ability }</code>
										</td>
										<td data-label={ __( 'App', 'flareo' ) } className="list-table__cell">
											<ClientId name={ r.client_name } />
										</td>
										<td data-label={ __( 'User', 'flareo' ) } className="list-table__cell">{ r.user || '—' }</td>
										<td data-label={ __( 'Status', 'flareo' ) } className="list-table__cell">
											<span className={ STATUS_BADGE[ r.status ] ?? 'badge' }>{ STATUS_LABEL[ r.status ] ?? r.status }</span>
										</td>
										<td className="list-table__cell">
											{ undoable( r ) ? (
												<button type="button" className="button button--small" disabled={ undoing === r.id } onClick={ () => void undo( r ) } /* translators: %s: change summary. */ aria-label={ sprintf( __( 'Undo: %s', 'flareo' ), r.summary ) }>
													{ undoing === r.id ? __( 'Undoing…', 'flareo' ) : __( '↶ Undo', 'flareo' ) }
												</button>
											) : (
												<span className="log__undo-none">{ undoNone( r ) }</span>
											) }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
						{ pages > 1 && (
							<div className="list-table__toolbar list-table__toolbar--bottom">
								<span className="list-table__count">{ /* translators: %s: number of changes. */ sprintf( _n( '%s change', '%s changes', data.total, 'flareo' ), data.total.toLocaleString() ) }</span>
								<div className="list-table__pagination">
									<button className="button button--small" type="button" disabled={ f.page <= 1 } onClick={ () => setF( ( x ) => ( { ...x, page: x.page - 1 } ) ) }>
										{ __( 'Newer', 'flareo' ) }
									</button>
									<span className="list-table__count">{ /* translators: 1: current page, 2: number of pages. */ sprintf( __( '%1$d of %2$d', 'flareo' ), f.page, pages ) }</span>
									<button className="button button--small" type="button" disabled={ f.page >= pages } onClick={ () => setF( ( x ) => ( { ...x, page: x.page + 1 } ) ) }>
										{ __( 'Older', 'flareo' ) }
									</button>
								</div>
							</div>
						) }
					</div>
				)
			) }
			{ open && (
				<Drawer
					title={ open.summary }
					onClose={ () => {
						setOpen( null );
						opener.current?.focus();
					} }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setOpen( null ) }>
								{ __( 'Close', 'flareo' ) }
							</button>
							{ undoable( open ) && (
								<button type="button" className="button button--primary" disabled={ undoing === open.id } onClick={ () => void undo( open ) }>
									{ __( 'Undo this change', 'flareo' ) }
								</button>
							) }
						</>
					}
				>
					<dl className="kv">
						<dt>{ __( 'When', 'flareo' ) }</dt>
						<dd>{ when( open.created_at ) }</dd>
						<dt>{ __( 'App', 'flareo' ) }</dt>
						<dd>{ open.client_name }</dd>
						<dt>{ __( 'User', 'flareo' ) }</dt>
						<dd>{ open.user || '—' }</dd>
						<dt>{ __( 'Ability', 'flareo' ) }</dt>
						<dd>
							<code className="mono">{ open.ability }</code>
						</dd>
						{ open.object_id > 0 && (
							<>
								<dt>{ __( 'Object', 'flareo' ) }</dt>
								<dd>{ open.object_url ? <a href={ open.object_url }>{ open.object_title || `#${ open.object_id }` }</a> : open.object_title || `${ open.object_type } #${ open.object_id }` }</dd>
							</>
						) }
						{ open.note && (
							<>
								<dt>{ __( 'Note', 'flareo' ) }</dt>
								<dd>{ open.note }</dd>
							</>
						) }
					</dl>
					<Diff before={ open.before_data } after={ open.after_data } />
					{ undoable( open ) && <p className="setting__note">{ __( 'Undo puts back the version from before this change. It is logged too.', 'flareo' ) }</p> }
				</Drawer>
			) }
			{ conflict && (
				<Modal
					/* translators: %s: app name. */
					title={ sprintf( __( 'Undo %s\'s change?', 'flareo' ), conflict.row.client_name ) }
					onClose={ () => setConflict( null ) }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setConflict( null ) }>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button type="button" className="button button--primary" disabled={ undoing === conflict.row.id } onClick={ () => void undo( conflict.row, true ) }>
								{ __( 'Undo anyway', 'flareo' ) }
							</button>
						</>
					}
				>
					<p>
						{ /* translators: 1: object title, 2: app name, 3: user who edited, 4: when. */ sprintf(
							__( '\'%1$s\' was edited again after %2$s\'s change, by %3$s %4$s. Undo puts back the version from before %2$s\'s change, so %3$s\'s newer edit is replaced too. Both stay in the post\'s revisions.', 'flareo' ),
							conflict.row.object_title || __( 'The post', 'flareo' ),
							conflict.row.client_name,
							conflict.by,
							conflict.at ? relative( Date.parse( conflict.at ) / 1000 ) : ''
						) }
					</p>
				</Modal>
			) }
		</section>
	);
}

/** "Today 14:02", "Yesterday 09:12", "Dec 4, 16:30" in the browser's time (the server stores UTC). */
function when( utc: string ): string {
	const d = new Date( `${ utc.replace( ' ', 'T' ) }Z` );
	if ( Number.isNaN( d.getTime() ) ) return utc;
	const time = d.toLocaleTimeString( undefined, { hour: '2-digit', minute: '2-digit' } );
	const today = new Date();
	const y = new Date( today );
	y.setDate( today.getDate() - 1 );
	if ( d.toDateString() === today.toDateString() ) return sprintf( /* translators: %s: time. */ __( 'Today %s', 'flareo' ), time );
	if ( d.toDateString() === y.toDateString() ) return sprintf( /* translators: %s: time. */ __( 'Yesterday %s', 'flareo' ), time );
	return `${ d.toLocaleDateString( undefined, { month: 'short', day: 'numeric' } ) }, ${ time }`;
}

/** What changed, per field: <del> the old, <ins> the new (never colour alone: strike and weight too). */
function Diff( { before, after }: { before: unknown; after: unknown } ) {
	const b = ( before && typeof before === 'object' ? before : {} ) as Record< string, unknown >;
	const a = ( after && typeof after === 'object' ? after : {} ) as Record< string, unknown >;
	const fields = Array.from( new Set( [ ...Object.keys( b ), ...Object.keys( a ) ] ) ).filter( ( k ) => ! k.startsWith( '_' ) && k !== 'modified_gmt' && JSON.stringify( b[ k ] ) !== JSON.stringify( a[ k ] ) );
	if ( ! fields.length ) return null;
	const text = ( v: unknown ) => ( v === undefined || v === null ? '' : typeof v === 'string' ? ( v.length > 280 ? `${ v.slice( 0, 280 ) }…` : v ) : JSON.stringify( v ) );
	return (
		<div className="drawer__section">
			<h3 className="drawer__section-title">{ __( 'What changed', 'flareo' ) }</h3>
			<dl className="diff">
				{ fields.map( ( k ) => (
					<FragmentRow
						key={ k }
						k={ k }
						v={
							<>
								{ text( b[ k ] ) && <del>{ text( b[ k ] ) }</del> } { text( a[ k ] ) && <ins>{ text( a[ k ] ) }</ins> }
							</>
						}
					/>
				) ) }
			</dl>
		</div>
	);
}
