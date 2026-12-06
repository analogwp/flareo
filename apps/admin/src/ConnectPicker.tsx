/**
 * 1.1 D26 (owner; ARCH PLAN-MCP D26): one "Pick your app" picker and its steps, shared by the setup wizard (step 2)
 * and Connections → MCP Server → Connect an app. 8 platforms, each with its own steps and config or command; the
 * choice is remembered in one localStorage key, so both screens open on the same app. Also the copy helpers both use.
 */
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Icon, Notice } from './ui';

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

export type Platform = 'claude-web' | 'chatgpt' | 'claude-desktop' | 'claude-code' | 'cursor' | 'windsurf' | 'vscode' | 'cli';
export const PLATFORMS: [ Platform, string, string ][] = [
	[ 'claude-web', 'Claude.ai', __( 'web', 'flareo' ) ],
	[ 'chatgpt', 'ChatGPT', __( 'web', 'flareo' ) ],
	[ 'claude-desktop', 'Claude Desktop', __( 'app', 'flareo' ) ],
	[ 'claude-code', 'Claude Code', __( 'terminal', 'flareo' ) ],
	[ 'cursor', 'Cursor', __( 'editor', 'flareo' ) ],
	[ 'windsurf', 'Windsurf', __( 'editor', 'flareo' ) ],
	[ 'vscode', 'VS Code', __( 'editor', 'flareo' ) ],
	[ 'cli', 'WP-CLI', __( 'local sites', 'flareo' ) ],
];
const APPROVE_LINE = __( 'This site opens and asks you to approve. Check the app\'s name and your user, then choose Approve.', 'flareo' );

/** The site's domain without dots or "www", for the server's name in an app's config (example: acme). */
const siteSlug = ( url: string ) => {
	try {
		return new URL( url ).hostname.replace( /^www\./, '' ).split( '.' ).slice( 0, -1 ).join( '' ).replace( /[^a-z0-9-]/gi, '' ).toLowerCase() || 'site';
	} catch {
		return 'site';
	}
};

export function PlatformSteps( { platform, url, login }: { platform: Platform; url: string; login: string } ) {
	const slug = siteSlug( url );
	const json = ( o: unknown ) => JSON.stringify( o, null, 2 );
	const copyConfig = __( 'Copy the configuration', 'flareo' );
	const copyCommand = __( 'Copy the command', 'flareo' );
	switch ( platform ) {
		case 'claude-web':
			return (
				<ol className="steps">
					<Step text={ __( 'In Claude.ai, open <path>Settings → Connectors → Add custom connector</path>.', 'flareo' ) } />
					<Step text={ __( 'Paste the MCP server URL, then choose Add.', 'flareo' ) } />
					<Step text={ APPROVE_LINE } />
				</ol>
			);
		case 'chatgpt':
			return (
				<>
					<Notice kind="info">{ __( 'ChatGPT can make changes only on Business, Enterprise and Edu plans. Other plans can read your site.', 'flareo' ) }</Notice>
					<ol className="steps">
						<Step text={ __( 'In ChatGPT, open <path>Settings → Plugins</path> and add a custom MCP server.', 'flareo' ) } />
						<Step text={ __( 'Paste the MCP server URL, then choose Connect.', 'flareo' ) } />
						<Step text={ APPROVE_LINE } />
					</ol>
				</>
			);
		case 'claude-desktop':
			return (
				<ol className="steps">
					<Step text={ __( 'In Claude Desktop, open <path>Settings → Connectors → Add custom connector</path>.', 'flareo' ) } />
					<Step text={ __( 'Paste the MCP server URL, then choose Add.', 'flareo' ) } />
					<Step text={ APPROVE_LINE } />
				</ol>
			);
		case 'claude-code':
			return (
				<ol className="steps">
					<Step text={ __( 'Run this in your terminal:', 'flareo' ) }>
						<CodeBlock code={ `claude mcp add --transport http ${ slug } ${ url }` } label={ copyCommand } />
					</Step>
					<Step text={ __( 'Start Claude Code and run /mcp. Your browser opens this site to approve.', 'flareo' ) } />
				</ol>
			);
		case 'cursor':
			return (
				<ol className="steps">
					<Step text={ __( 'Add this to ~/.cursor/mcp.json:', 'flareo' ) }>
						<CodeBlock code={ json( { mcpServers: { [ slug ]: { url } } } ) } label={ copyConfig } />
					</Step>
					<Step text={ __( 'Cursor shows the server under <path>Settings → MCP</path>. Choose Connect, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		case 'windsurf':
			return (
				<ol className="steps">
					<Step text={ __( 'Add this to ~/.codeium/windsurf/mcp_config.json:', 'flareo' ) }>
						<CodeBlock code={ json( { mcpServers: { [ slug ]: { serverUrl: url } } } ) } label={ copyConfig } />
					</Step>
					<Step text={ __( 'Refresh the MCP servers in Windsurf, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		case 'vscode':
			return (
				<ol className="steps">
					<Step text={ __( 'Add this to .vscode/mcp.json in your project:', 'flareo' ) }>
						<CodeBlock code={ json( { servers: { [ slug ]: { type: 'http', url } } } ) } label={ copyConfig } />
					</Step>
					<Step text={ __( 'Choose Start above the server in the file, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		default:
			return (
				<ol className="steps">
					<Step text={ __( 'For local and development sites. Run this on the server:', 'flareo' ) }>
						<CodeBlock code={ `wp mcp-adapter serve --server=flareo --user=${ login }` } label={ copyCommand } />
					</Step>
					<Step text={ __( 'Set it as your app\'s STDIO command. The app acts as the user you name after --user.', 'flareo' ) } />
				</ol>
			);
	}
}

/** One key for both screens. Older keys (the wizard's, the MCP tab's 3 segments) are read once, then this one wins. */
const PLATFORM_KEY = 'flareo-platform';
const OLD_KEYS: [ string, Record< string, Platform > ][] = [
	[ 'flareo-setup-platform', {} ],
	[ 'flareo-mcp-client', { web: 'claude-web', desktop: 'claude-desktop', cli: 'cli' } ],
];
const isPlatform = ( v: string | null ): v is Platform => !! v && PLATFORMS.some( ( p ) => p[ 0 ] === v );

function savedPlatform(): Platform {
	try {
		const v = window.localStorage.getItem( PLATFORM_KEY );
		if ( isPlatform( v ) ) return v;
		for ( const [ key, map ] of OLD_KEYS ) {
			const o = window.localStorage.getItem( key );
			const p = o && ( map[ o ] ?? o );
			if ( isPlatform( p ) ) return p;
		}
	} catch {
		// No storage: the default.
	}
	return 'claude-web';
}

/** The chosen platform and a setter that remembers it (private mode: for this page only). */
export function usePlatform(): [ Platform, ( p: Platform ) => void ] {
	const [ platform, setPlatform ] = useState< Platform >( savedPlatform );
	const pick = ( p: Platform ) => {
		setPlatform( p );
		try {
			window.localStorage.setItem( PLATFORM_KEY, p );
		} catch {
			// Private mode: remembered for this page only.
		}
	};
	return [ platform, pick ];
}

/** The tile's mark. D26: the brand's logo (local SVG, decorative); until DSGN's files land, the letter tile. */
function PlatformMark( { name }: { name: string } ) {
	return (
		<span className="client__avatar" aria-hidden="true">
			{ name.charAt( 0 ) }
		</span>
	);
}

/** "Pick your app": 8 tiles as a radio group. `name` keeps two pickers on one page apart. */
export function ConnectPicker( { platform, onPick, name }: { platform: Platform; onPick: ( p: Platform ) => void; name: string } ) {
	return (
		<fieldset className="field">
			<legend className="field__label">{ __( 'Pick your app', 'flareo' ) }</legend>
			<div className="platforms" role="radiogroup" aria-label={ __( 'Pick your app', 'flareo' ) }>
				{ PLATFORMS.map( ( [ id, label, kind ] ) => (
					<label key={ id } className={ `platform${ platform === id ? ' is-on' : '' }` } data-platform={ id }>
						<input className="platform__input" type="radio" name={ name } checked={ platform === id } onChange={ () => onPick( id ) } />
						<PlatformMark name={ label } />
						<span>
							{ label }
							<small>{ kind }</small>
						</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}
