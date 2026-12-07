/**
 * 1.1 D26 (owner; ARCH PLAN-MCP D26): one "Pick your app" picker and its steps, shared by the setup wizard (step 2)
 * and Connections → MCP Server → Connect an app. 8 platforms, each with its own steps and config or command; the
 * choice is remembered in one localStorage key, so both screens open on the same app. Also the copy helpers both use.
 */
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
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
/** [ id, name, kind, former name ]. The former name gets its own line (DSGN picker-spec), so a line breaks only there. */
export const PLATFORMS: [ Platform, string, string, string? ][] = [
	[ 'claude-web', 'Claude.ai', __( 'web', 'flareo' ) ],
	[ 'chatgpt', 'ChatGPT', __( 'web', 'flareo' ) ],
	[ 'claude-desktop', 'Claude Desktop', __( 'app', 'flareo' ) ],
	[ 'claude-code', 'Claude Code', __( 'terminal', 'flareo' ) ],
	// D26: renamed apps keep their ids (a saved choice still works); the subtitle carries the old name for recognition.
	[ 'cursor', 'Grok Build', __( 'editor', 'flareo' ), __( 'formerly Cursor', 'flareo' ) ],
	[ 'windsurf', 'Devin Desktop', __( 'editor', 'flareo' ), __( 'formerly Windsurf', 'flareo' ) ],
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
	// D26: SMM 18 §12, checked against each app's docs on 2026-12-06.
	const hint = ( text: string ) => <p className="field__hint">{ createInterpolateElement( text, { path: <span className="steps__path" /> } ) }</p>;
	switch ( platform ) {
		case 'claude-web':
			return (
				<>
					<ol className="steps">
						<Step text={ __( 'In Claude.ai, open <path>Customize → Connectors</path>, choose + Add, then Add custom connector.', 'flareo' ) } />
						<Step text={ __( 'Paste the MCP server URL, then choose Continue and Add.', 'flareo' ) } />
						<Step text={ APPROVE_LINE } />
					</ol>
					{ hint( __( 'On a Team or Enterprise plan, an owner adds it first in <path>Organization settings → Connectors</path>. Then you choose Connect.', 'flareo' ) ) }
				</>
			);
		case 'chatgpt':
			return (
				<>
					<Notice kind="info">{ __( 'ChatGPT can make changes only on Business, Enterprise and Edu plans. On Pro, it can only read your site.', 'flareo' ) }</Notice>
					<ol className="steps">
						<Step text={ __( 'In ChatGPT, open <path>Plugins</path>, choose +, then Add custom MCP server.', 'flareo' ) } />
						<Step text={ __( 'Name it, paste the MCP server URL, and choose OAuth. Accept the warning, then choose Create.', 'flareo' ) } />
						<Step text={ APPROVE_LINE } />
					</ol>
				</>
			);
		case 'claude-desktop':
			return (
				<>
					<ol className="steps">
						<Step text={ __( 'In Claude Desktop, open <path>Customize → Connectors</path>, choose + Add, then Add custom connector.', 'flareo' ) } />
						<Step text={ __( 'Paste the MCP server URL, then choose Continue and Add.', 'flareo' ) } />
						<Step text={ APPROVE_LINE } />
					</ol>
					{ hint( __( 'Added it in Claude.ai already? It\'s in Claude Desktop too.', 'flareo' ) ) }
				</>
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
					<Step text={ __( 'Turn the server on in <path>Customize</path>. When Grok Build asks you to sign in, this site opens to approve.', 'flareo' ) } />
				</ol>
			);
		case 'windsurf':
			return (
				<ol className="steps">
					<Step text={ /* translators: 1: the config file on macOS and Linux, 2: the same file on Windows. */ sprintf( __( 'Add this to %1$s (on Windows, %2$s):', 'flareo' ), '~/.config/devin/mcp_config.json', '%APPDATA%\\devin\\mcp_config.json' ) }>
						<CodeBlock code={ json( { mcpServers: { [ slug ]: { url, transport: 'http' } } } ) } label={ copyConfig } />
					</Step>
					<Step text={ __( 'In Devin Desktop, open <path>Customize → MCPs</path> and refresh the list, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		case 'vscode':
			return (
				<ol className="steps">
					<Step text={ __( 'In VS Code, run <path>MCP: Add Server</path> from the Command Palette and choose HTTP.', 'flareo' ) } />
					<Step text={ /* translators: %s: a short name for this site's server, e.g. "acme". */ sprintf( __( 'Paste the MCP server URL and give it the name %s.', 'flareo' ), slug ) } />
					<Step text={ __( 'When VS Code asks you to sign in, this site opens to approve.', 'flareo' ) } />
				</ol>
			);
		default:
			return (
				<ol className="steps">
					<Step text={ __( 'For local and development sites. Run this on the server:', 'flareo' ) }>
						<CodeBlock code={ `wp mcp-adapter serve --server=flareo --user=${ /^[\w.@-]+$/.test( login ) ? login : `'${ login.replace( /'/g, `'\\''` ) }'` }` } label={ copyCommand } />
					</Step>
					<Step text={ __( 'Set it as your app\'s STDIO command. The app acts as the user you name after --user. If the app runs outside your WordPress folder, add --path=/path/to/your/site.', 'flareo' ) } />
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

const LOGO: Record< Platform, string > = { 'claude-web': 'claude', chatgpt: 'openai', 'claude-desktop': 'claude', 'claude-code': 'claude', cursor: 'grok', windsurf: 'devin', vscode: 'vscode', cli: 'wp' };

/** The tile's logo: decorative (the name is next to it), one colour, the tile's ink. D36 budget: the marks are files in
 *  assets/brands/ (from DSGN design/brands, cropped square), drawn as CSS masks, so they cost admin.js nothing. */
let brandRoot: string | undefined;
function PlatformMark( { id }: { id: Platform } ) {
	brandRoot ??= document.querySelector< HTMLScriptElement >( 'script[src*="/build/admin/admin.js"]' )?.src.replace( /\/build\/admin\/admin\.js.*$/, '/assets/brands/' ) ?? '';
	return <span className="platform__logo" aria-hidden="true" style={ brandRoot ? ( { '--logo': `url("${ brandRoot }${ LOGO[ id ] }.svg")` } as CSSProperties ) : undefined } />;
}

/** "Pick your app": 8 tiles as a radio group. `name` keeps two pickers on one page apart. */
export function ConnectPicker( { platform, onPick, name }: { platform: Platform; onPick: ( p: Platform ) => void; name: string } ) {
	return (
		<fieldset className="field">
			<legend className="field__label">{ __( 'Pick your app', 'flareo' ) }</legend>
			<div className="app-picker">
			{ /* The fieldset is the group, named by its legend (WPD: a role and label here named it twice). */ }
			<div className="platforms">
				{ PLATFORMS.map( ( [ id, label, kind, was ] ) => (
					<label key={ id } className={ `platform${ platform === id ? ' is-on' : '' }` } data-platform={ id }>
						<input className="platform__input" type="radio" name={ name } checked={ platform === id } onChange={ () => onPick( id ) } />
						<PlatformMark id={ id } />
						<span className="platform__text">
							<span className="platform__name">{ label }</span>
							<small>{ kind }</small>
							{ was && <small>{ was }</small> }
						</span>
					</label>
				) ) }
			</div>
			</div>
		</fieldset>
	);
}
