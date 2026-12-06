/**
 * 1.1 PR 6 (D9, D11; DSGN onboarding-spec §2): the setup wizard on `page=flareo-setup`. Freemius's opt-in (Allow or
 * Skip) lands here once, on single activation; "Run setup again" reopens it. Steps: Features · MCP Server · AI
 * provider · Chatbot · Done; only the steps for the ticked features appear. Each step has its own `&step=` URL, so
 * the browser's Back works. Every step can be skipped; nothing is required.
 * Nothing here calls an AI provider except "Test connection", which the admin clicks.
 */
import { useCallback, useEffect, useRef, useState, type MouseEvent, type ReactNode, type RefObject } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { adminPage, chatbotUrl, errorText, get, post, providersUrl } from './api';
import { AdapterCard, adapterBlocks } from './AdapterCard';
import { CodeBlock, CopyField, Step, mcpUrl } from './McpScreen';
import { PROVIDER_LABELS, pickable } from './Providers';
import type { McpApp, McpState, ProviderId, ProviderInfo, ProviderTest, SettingsResponse } from './types';
import { Icon, LoadError, Modal, Notice, Shell, SkeletonRows } from './ui';

export type WizardStep = 'features' | 'mcp' | 'provider' | 'chatbot' | 'done';
type Module = 'mcp' | 'chatbot';

/** GET /admin/setup (WPD, PR 6). */
export interface SetupData {
	modules: Record< Module, boolean >;
	progress?: { step?: WizardStep; skipped?: WizardStep[] };
	done?: boolean;
	user: { login: string; display_name: string; email: string };
	post_types: { name: string; label: string }[];
	home_url: string;
}

const LABEL: Record< WizardStep, string > = {
	features: __( 'Features', 'flareo' ),
	mcp: __( 'MCP Server', 'flareo' ),
	provider: __( 'AI provider', 'flareo' ),
	chatbot: __( 'Chatbot', 'flareo' ),
	done: __( 'Done', 'flareo' ),
};

const dashboardUrl = () => window.FlareoAdmin.adminUrl.replace( /admin\.php$/, 'index.php' );
export const setupUrl = ( step?: WizardStep ) => adminPage( 'flareo-setup', step && step !== 'features' ? { step } : {} );

function stepFromUrl(): WizardStep {
	const s = new URLSearchParams( window.location.search ).get( 'step' ) || document.getElementById( 'flareo-admin' )?.dataset.step || '';
	return ( [ 'mcp', 'provider', 'chatbot', 'done' ] as string[] ).includes( s ) ? ( s as WizardStep ) : 'features';
}

/** The steps for the ticked features (the stepper recounts). */
const stepsFor = ( m: Record< Module, boolean > ): WizardStep[] => [ 'features', ...( m.mcp ? ( [ 'mcp' ] as WizardStep[] ) : [] ), ...( m.chatbot ? ( [ 'provider', 'chatbot' ] as WizardStep[] ) : [] ), 'done' ];

export function WizardScreen() {
	const [ data, setData ] = useState< SetupData | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ step, setStepState ] = useState< WizardStep >( stepFromUrl );
	const [ modules, setModules ] = useState< Record< Module, boolean > >( { mcp: true, chatbot: true } );
	const [ skipped, setSkipped ] = useState< WizardStep[] >( [] );
	const [ connected, setConnected ] = useState< McpApp | null >( null );
	const heading = useRef< HTMLHeadingElement >( null );
	const first = useRef( true );

	useEffect( () => {
		get< SetupData >( '/admin/setup' ).then(
			( d ) => {
				setData( d );
				setModules( { mcp: !! d.modules?.mcp, chatbot: !! d.modules?.chatbot } );
				setSkipped( d.progress?.skipped ?? [] );
			},
			( e ) => setError( errorText( e ) )
		);
	}, [ attempt ] );

	// Browser Back/Forward move between steps.
	useEffect( () => {
		const onPop = () => setStepState( stepFromUrl() );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );
	// Each step's h2 takes focus when it opens (not on the first load: the page's own focus stays).
	useEffect( () => {
		if ( first.current ) {
			first.current = false;
			return;
		}
		heading.current?.focus();
		window.scrollTo( 0, 0 );
	}, [ step ] );

	const steps = stepsFor( modules );
	// A step that no longer applies (its feature was unticked) falls forward to the next that does.
	const shown: WizardStep = steps.includes( step ) ? step : steps.find( ( s ) => stepsFor( { mcp: true, chatbot: true } ).indexOf( s ) > stepsFor( { mcp: true, chatbot: true } ).indexOf( step ) ) ?? 'done';
	const index = steps.indexOf( shown );

	const saveProgress = useCallback( ( next: WizardStep, skip: WizardStep[], done = false ) => {
		// Best effort: the wizard still moves on when this fails; "Continue setup" just starts earlier.
		return post( '/admin/setup', { progress: { step: next, skipped: skip }, ...( done ? { done: true } : {} ) } ).catch( () => undefined );
	}, [] );

	const go = ( next: WizardStep, skip = skipped ) => {
		setSkipped( skip );
		window.history.pushState( null, '', setupUrl( next ) );
		setStepState( next );
		saveProgress( next, skip, next === 'done' );
	};
	const forward = ( how: 'done' | 'skip' ) => {
		const skip = how === 'skip' ? Array.from( new Set( [ ...skipped, shown ] ) ) : skipped.filter( ( s ) => s !== shown );
		setSkipped( skip );
		go( steps[ index + 1 ] ?? 'done', skip );
	};
	const back = () => window.history.back();

	return (
		<Shell topbar={ false }>
			<div className="wizard">
			<WizardBand onExit={ () => saveProgress( shown, skipped ) } />
			<div className="wizard__body">
				{ error ? (
					<LoadError
						message={ error }
						onRetry={ () => {
							setError( '' );
							setAttempt( ( n ) => n + 1 );
						} }
					/>
				) : ! data ? (
					<SkeletonRows label={ __( 'Loading setup', 'flareo' ) } />
				) : (
					<>
						<Stepper steps={ steps } current={ shown } skipped={ skipped } />
						{ shown === 'features' && <FeaturesStep heading={ heading } modules={ modules } onDone={ ( m ) => {
							setModules( m );
							const next = stepsFor( m )[ 1 ];
							setSkipped( ( s ) => s.filter( ( x ) => x !== 'features' ) );
							go( next );
						} } onSkip={ () => go( 'done', Array.from( new Set( [ ...skipped, 'features', 'mcp', 'provider', 'chatbot' ] as WizardStep[] ) ) ) } stepOf={ [ index + 1, steps.length ] } /> }
						{ shown === 'mcp' && (
							<McpStep
								heading={ heading }
								data={ data }
								stepOf={ [ index + 1, steps.length ] }
								onBack={ back }
								onNext={ ( how ) => forward( how ) }
								onConnected={ setConnected }
								onTurnedOff={ () => {
									const m = { ...modules, mcp: false };
									const skip = Array.from( new Set( [ ...skipped, 'mcp' as WizardStep ] ) );
									setModules( m );
									setSkipped( skip );
									go( stepsFor( m )[ 1 ], skip );
								} }
							/>
						) }
						{ shown === 'provider' && <ProviderStep heading={ heading } stepOf={ [ index + 1, steps.length ] } onBack={ back } onNext={ forward } /> }
						{ shown === 'chatbot' && <ChatbotStep heading={ heading } data={ data } stepOf={ [ index + 1, steps.length ] } onBack={ back } onNext={ forward } /> }
						{ shown === 'done' && <DoneStep heading={ heading } data={ data } modules={ modules } skipped={ skipped } connected={ connected } stepOf={ [ index + 1, steps.length ] } /> }
					</>
				) }
			</div>
			</div>
		</Shell>
	);
}

/** Exit saves the progress first (up to 2 s), then leaves: a POST fired while navigating may be cancelled. */
function WizardBand( { onExit }: { onExit: () => Promise< unknown > } ) {
	const leave = ( e: MouseEvent< HTMLAnchorElement > ) => {
		if ( e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0 ) return void onExit(); // a new tab: this page stays
		e.preventDefault();
		const href = e.currentTarget.href;
		void Promise.race( [ onExit(), new Promise( ( r ) => window.setTimeout( r, 2000 ) ) ] ).then( () => window.location.assign( href ) );
	};
	return (
		<header className="wizard__band">
			<svg className="brand-mark" aria-hidden="true">
				<use href="#flareo-i-assistant" />
			</svg>
			<span className="wizard__brand">{ __( 'Flareo AI', 'flareo' ) }</span>
			<span className="wizard__crumb">· { __( 'Setup', 'flareo' ) }</span>
			<a className="wizard__exit" href={ adminPage( 'flareo' ) } onClick={ leave }>
				{ __( 'Exit setup', 'flareo' ) }
			</a>
		</header>
	);
}

function Stepper( { steps, current, skipped }: { steps: WizardStep[]; current: WizardStep; skipped: WizardStep[] } ) {
	const at = steps.indexOf( current );
	return (
		<ol className="wizard__stepper" aria-label={ __( 'Setup steps', 'flareo' ) }>
			{ steps.map( ( s, i ) => {
				const state = s === current ? 'current' : skipped.includes( s ) && i < at ? 'skipped' : i < at ? 'done' : 'upcoming';
				return (
					<li key={ s } className={ `wizard__stepper-item wizard__stepper-item--${ state }` } aria-current={ state === 'current' ? 'step' : undefined }>
						<span className="wizard__stepper-dot" aria-hidden="true">
							{ state === 'done' ? <Icon name="check" /> : state === 'skipped' ? '–' : i + 1 }
						</span>
						<span className="wizard__stepper-label">
							{ LABEL[ s ] }
							{ state === 'done' && <span className="screen-reader-text"> { __( '(done)', 'flareo' ) }</span> }
							{ state === 'skipped' && <span className="screen-reader-text"> { __( '(skipped)', 'flareo' ) }</span> }
						</span>
					</li>
				);
			} ) }
		</ol>
	);
}

type HeadingRef = RefObject< HTMLHeadingElement >;

function StepFrame( { heading, stepOf, title, lead, children, footer }: { heading: HeadingRef; stepOf: [ number, number ]; title: string; lead: ReactNode; children: ReactNode; footer: ReactNode } ) {
	return (
		<>
			<div className="wizard__head">
				{ /* translators: 1: this step's number, 2: number of steps. */ }
				<span className="wizard__step-of">{ sprintf( __( 'Step %1$d of %2$d', 'flareo' ), stepOf[ 0 ], stepOf[ 1 ] ) }</span>
				<h2 className="wizard__title" ref={ heading } tabIndex={ -1 }>
					{ title }
				</h2>
				<p className="wizard__lead">{ lead }</p>
			</div>
			<form
				className="wizard__form"
				onSubmit={ ( e ) => e.preventDefault() /* Enter in a field doesn't submit the step. */ }
			>
				<div className="wizard__panel">{ children }</div>
				<div className="wizard__footer">{ footer }</div>
			</form>
		</>
	);
}

const BackButton = ( { onClick }: { onClick: () => void } ) => (
	<button type="button" className="button" onClick={ onClick }>
		{ __( 'Back', 'flareo' ) }
	</button>
);
const SkipLink = ( { onClick, label = __( 'Skip this step', 'flareo' ) }: { onClick: () => void; label?: string } ) => (
	<button type="button" className="button button--link wizard__skip" onClick={ onClick }>
		{ label }
	</button>
);

/* ------------------------------------------------------------------ 1 · Features */

function FeaturesStep( { heading, modules, stepOf, onDone, onSkip }: { heading: HeadingRef; modules: Record< Module, boolean >; stepOf: [ number, number ]; onDone: ( m: Record< Module, boolean > ) => void; onSkip: () => void } ) {
	const [ ticks, setTicks ] = useState( modules );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const none = ! ticks.mcp && ! ticks.chatbot;
	const next = async () => {
		setBusy( true );
		setError( '' );
		try {
			for ( const m of [ 'mcp', 'chatbot' ] as Module[] ) {
				if ( ticks[ m ] !== modules[ m ] ) await post( '/features', { module: m, on: ticks[ m ] } );
			}
			onDone( ticks );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	const cards: { id: Module | 'assistant'; icon: 'sparkles-2' | 'message-circle' | 'assistant'; title: string; desc: string; badge: [ string, string ]; needs: string; disabled?: boolean }[] = [
		{ id: 'mcp', icon: 'sparkles-2', title: __( 'MCP Server', 'flareo' ), desc: __( 'Let Claude, ChatGPT, Cursor or another AI app work on this site. Each app needs your approval to connect, nothing that can’t be undone runs without Permanent access, and most edits can be undone.', 'flareo' ), badge: [ 'badge badge--success', __( 'Uses your AI app', 'flareo' ) ], needs: __( 'Works with the AI app you already use. ChatGPT can make changes only on some plans.', 'flareo' ) },
		{ id: 'chatbot', icon: 'message-circle', title: __( 'AI Chatbot', 'flareo' ), desc: __( 'Answer visitors\' questions from your own pages, with links to the sources.', 'flareo' ), badge: [ 'badge', __( 'Needs an API key', 'flareo' ) ], needs: __( 'Runs on your own AI provider key. Visitors see it only once you add a key and choose to show it.', 'flareo' ) },
		{ id: 'assistant', icon: 'assistant', title: __( 'AI Admin Assistant', 'flareo' ), desc: __( 'Ask for changes to this site in plain words, right in wp-admin and the editor.', 'flareo' ), badge: [ 'badge', __( 'Coming in 1.2', 'flareo' ) ], needs: __( 'Runs on your own AI provider key. Off until you turn it on.', 'flareo' ), disabled: true },
	];
	return (
		<StepFrame
			heading={ heading }
			stepOf={ stepOf }
			title={ __( 'What do you want to use?', 'flareo' ) }
			lead={ __( 'MCP Server and AI Chatbot are on. Choose what you want to use, and turn off what you don\'t. You can skip any step and come back later with "Run setup again" at the top of any Flareo AI page.', 'flareo' ) }
			footer={
				<>
					<SkipLink onClick={ onSkip } label={ __( 'Skip setup', 'flareo' ) } />
					<button type="button" className="button button--primary" disabled={ busy } onClick={ () => void next() }>
						{ busy ? __( 'Saving…', 'flareo' ) : __( 'Continue', 'flareo' ) }
					</button>
				</>
			}
		>
			<fieldset className="choices choices--3">
				<legend className="screen-reader-text">{ __( 'Features', 'flareo' ) }</legend>
				{ cards.map( ( c ) => {
					const on = c.id !== 'assistant' && ticks[ c.id ];
					return (
						<label key={ c.id } className={ `choice${ on ? ' is-on' : '' }${ c.disabled ? ' is-disabled' : '' }` }>
							<input
								className="checkbox__input choice__check"
								type="checkbox"
								checked={ on }
								disabled={ c.disabled || busy }
								onChange={ ( e ) => c.id !== 'assistant' && setTicks( { ...ticks, [ c.id ]: e.target.checked } ) }
								aria-describedby={ `flareo-feature-${ c.id }-desc` }
							/>
							<span className="choice__icon" aria-hidden="true">
								<Icon name={ c.icon } size="md" />
							</span>
							<span className="choice__title">{ c.title }</span>
							<span className="choice__desc" id={ `flareo-feature-${ c.id }-desc` }>
								{ c.desc }
							</span>
							<span className={ c.badge[ 0 ] }>{ c.badge[ 1 ] }</span>
							<span className="choice__needs">{ c.needs }</span>
						</label>
					);
				} ) }
			</fieldset>
			<p className="field__hint" role="status">
				{ none ? __( 'Everything will be turned off. You can turn features on later from the Flareo AI menu.', 'flareo' ) : __( 'Unticked features are turned off. Their code doesn\'t run, and you can turn them on later from their menu item.', 'flareo' ) }
			</p>
			{ error && <Notice kind="danger">{ error }</Notice> }
		</StepFrame>
	);
}

/* ------------------------------------------------------------------ 2 · MCP Server */

type Platform = 'claude-web' | 'chatgpt' | 'claude-desktop' | 'claude-code' | 'cursor' | 'windsurf' | 'vscode' | 'cli';
const PLATFORMS: [ Platform, string, string ][] = [
	[ 'claude-web', 'Claude.ai', __( 'web', 'flareo' ) ],
	[ 'chatgpt', 'ChatGPT', __( 'web', 'flareo' ) ],
	[ 'claude-desktop', 'Claude Desktop', __( 'app', 'flareo' ) ],
	[ 'claude-code', 'Claude Code', __( 'terminal', 'flareo' ) ],
	[ 'cursor', 'Cursor', __( 'editor', 'flareo' ) ],
	[ 'windsurf', 'Windsurf', __( 'editor', 'flareo' ) ],
	[ 'vscode', 'VS Code', __( 'editor', 'flareo' ) ],
	[ 'cli', 'WP-CLI', __( 'local sites', 'flareo' ) ],
];
const PLATFORM_KEY = 'flareo-setup-platform';
const APPROVE_LINE = __( 'This site opens and asks you to approve. Check the app\'s name and your user, then choose Approve.', 'flareo' );

/** The site's domain without dots or "www", for the server's name in an app's config (example: acme). */
const siteSlug = ( url: string ) => {
	try {
		return new URL( url ).hostname.replace( /^www\./, '' ).split( '.' ).slice( 0, -1 ).join( '' ).replace( /[^a-z0-9-]/gi, '' ).toLowerCase() || 'site';
	} catch {
		return 'site';
	}
};

function PlatformSteps( { platform, url, login }: { platform: Platform; url: string; login: string } ) {
	const slug = siteSlug( url );
	const json = ( o: unknown ) => JSON.stringify( o, null, 2 );
	const copy = __( 'Copy', 'flareo' );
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
						<CodeBlock code={ `claude mcp add --transport http ${ slug } ${ url }` } label={ copy } />
					</Step>
					<Step text={ __( 'Start Claude Code and run /mcp. Your browser opens this site to approve.', 'flareo' ) } />
				</ol>
			);
		case 'cursor':
			return (
				<ol className="steps">
					<Step text={ __( 'Add this to ~/.cursor/mcp.json:', 'flareo' ) }>
						<CodeBlock code={ json( { mcpServers: { [ slug ]: { url } } } ) } label={ copy } />
					</Step>
					<Step text={ __( 'Cursor shows the server under <path>Settings → MCP</path>. Choose Connect, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		case 'windsurf':
			return (
				<ol className="steps">
					<Step text={ __( 'Add this to ~/.codeium/windsurf/mcp_config.json:', 'flareo' ) }>
						<CodeBlock code={ json( { mcpServers: { [ slug ]: { serverUrl: url } } } ) } label={ copy } />
					</Step>
					<Step text={ __( 'Refresh the MCP servers in Windsurf, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		case 'vscode':
			return (
				<ol className="steps">
					<Step text={ __( 'Add this to .vscode/mcp.json in your project:', 'flareo' ) }>
						<CodeBlock code={ json( { servers: { [ slug ]: { type: 'http', url } } } ) } label={ copy } />
					</Step>
					<Step text={ __( 'Choose Start above the server in the file, then approve on this site.', 'flareo' ) } />
				</ol>
			);
		default:
			return (
				<ol className="steps">
					<Step text={ __( 'For local and development sites. Run this on the server:', 'flareo' ) }>
						<CodeBlock code={ `wp mcp-adapter serve --server=flareo --user=${ login }` } label={ copy } />
					</Step>
					<Step text={ __( 'Set it as your app\'s STDIO command. The app acts as the user you name after --user.', 'flareo' ) } />
				</ol>
			);
	}
}

/** Polls the connected apps while the step is open: every 3 s for 2 min, then every 10 s, and stops after 10 min. */
function useNewApp( on: boolean ): McpApp | null {
	const [ found, setFound ] = useState< McpApp | null >( null );
	useEffect( () => {
		if ( ! on ) return;
		let stop = false;
		let known: Set< string > | null = null;
		let timer = 0;
		const started = Date.now();
		const tick = async () => {
			try {
				const apps = await get< McpApp[] >( '/admin/mcp/apps' );
				const list = Array.isArray( apps ) ? apps : [];
				if ( known === null ) known = new Set( list.map( ( a ) => `${ a.user_id }-${ a.id }` ) );
				else {
					const fresh = list.find( ( a ) => ! known!.has( `${ a.user_id }-${ a.id }` ) );
					if ( fresh ) {
						setFound( fresh );
						return;
					}
				}
			} catch {
				// A failed poll just waits for the next one.
			}
			const age = Date.now() - started;
			if ( ! stop && age < 10 * 60e3 ) timer = window.setTimeout( () => void tick(), age < 2 * 60e3 ? 3000 : 10000 );
		};
		void tick();
		return () => {
			stop = true;
			window.clearTimeout( timer );
		};
	}, [ on ] );
	return found;
}

function McpStep( { heading, data, stepOf, onBack, onNext, onConnected, onTurnedOff }: { heading: HeadingRef; data: SetupData; stepOf: [ number, number ]; onBack: () => void; onNext: ( how: 'done' | 'skip' ) => void; onConnected: ( a: McpApp ) => void; onTurnedOff: () => void } ) {
	const [ mcp, setMcp ] = useState< McpState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ platform, setPlatform ] = useState< Platform >( () => {
		try {
			const v = window.localStorage.getItem( PLATFORM_KEY ) as Platform | null;
			return v && PLATFORMS.some( ( p ) => p[ 0 ] === v ) ? v : 'claude-web';
		} catch {
			return 'claude-web';
		}
	} );
	const [ confirmOff, setConfirmOff ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		get< McpState >( '/admin/mcp' ).then( setMcp, ( e ) => setError( errorText( e ) ) );
	}, [] );
	const ready = !! mcp && ! adapterBlocks( mcp.adapter );
	const app = useNewApp( ready );
	useEffect( () => {
		if ( app ) onConnected( app );
	}, [ app, onConnected ] );
	const pick = ( p: Platform ) => {
		setPlatform( p );
		try {
			window.localStorage.setItem( PLATFORM_KEY, p );
		} catch {
			// Private mode: remembered for this page only.
		}
	};
	const turnOff = async () => {
		setBusy( true );
		try {
			await post( '/features', { module: 'mcp', on: false } );
			setConfirmOff( false );
			onTurnedOff();
		} catch ( e ) {
			setError( errorText( e ) );
			setConfirmOff( false );
		} finally {
			setBusy( false );
		}
	};
	return (
		<StepFrame
			heading={ heading }
			stepOf={ stepOf }
			title={ __( 'Connect your AI app', 'flareo' ) }
			lead={ __( 'MCP Server is on. Your AI app connects straight to this site, and nothing passes through AnalogWP. No app can do anything until you approve it on this site.', 'flareo' ) }
			footer={
				app ? (
					<>
						<BackButton onClick={ onBack } />
						<button type="button" className="button button--primary wizard__primary" onClick={ () => onNext( 'done' ) }>
							{ __( 'Continue', 'flareo' ) }
						</button>
					</>
				) : (
					<>
						<BackButton onClick={ onBack } />
						<SkipLink onClick={ () => onNext( 'skip' ) } />
						<button type="button" className="button button--primary wizard__primary" onClick={ () => onNext( 'skip' ) }>
							{ __( 'Continue without connecting', 'flareo' ) }
						</button>
					</>
				)
			}
		>
			{ error && <Notice kind="danger">{ error }</Notice> }
			{ ! mcp && ! error && <SkeletonRows rows={ 3 } label={ __( 'Loading MCP Server', 'flareo' ) } /> }
			{ mcp && ! ready && <AdapterCard adapter={ mcp.adapter } heading="h3" /> }
			{ mcp && ready && (
				<>
					<div className="field">
						<label className="field__label" htmlFor="flareo-setup-mcp-url">
							{ __( 'MCP server URL', 'flareo' ) }
						</label>
						<CopyField id="flareo-setup-mcp-url" value={ mcp.url } />
					</div>
					{ ! mcp.https && (
						<Notice kind="warning">
							<strong>{ __( 'This site uses http://.', 'flareo' ) }</strong> { __( 'Claude.ai and ChatGPT need HTTPS. Use Claude Desktop, Claude Code, Cursor, Windsurf, VS Code or WP-CLI, or turn on HTTPS.', 'flareo' ) }
						</Notice>
					) }
					<fieldset className="field">
						<legend className="field__label">{ __( 'Pick your app', 'flareo' ) }</legend>
						<div className="platforms" role="radiogroup" aria-label={ __( 'Pick your app', 'flareo' ) }>
							{ PLATFORMS.map( ( [ id, name, kind ] ) => (
								<label key={ id } className={ `platform${ platform === id ? ' is-on' : '' }` }>
									<input className="platform__input" type="radio" name="flareo-setup-platform" checked={ platform === id } onChange={ () => pick( id ) } />
									<span className="client__avatar" aria-hidden="true">
										{ name.charAt( 0 ) }
									</span>
									<span>
										{ name }
										<small>{ kind }</small>
									</span>
								</label>
							) ) }
						</div>
					</fieldset>
					<PlatformSteps platform={ platform } url={ mcp.url } login={ data.user.login } />
					<div className="live" role="status">
						{ app ? (
							<Notice kind="success">
								<strong>{ /* translators: %s: app name. */ sprintf( __( '%s is connected.', 'flareo' ), app.client_name ) }</strong>{ ' ' }
								{ /* translators: %s: user name. */ sprintf( __( 'It acts as %s. You can connect more apps later in Flareo AI → MCP Server.', 'flareo' ), app.user ) }
							</Notice>
						) : (
							<>
								<span className="live__pulse" aria-hidden="true" />
								<span>
									<strong>{ __( 'Not connected yet.', 'flareo' ) }</strong> { __( 'This updates by itself when you approve an app. You can connect an app any time from Flareo AI → MCP Server.', 'flareo' ) }
								</span>
							</>
						) }
					</div>
				</>
			) }
			<p className="wizard__fine">
				{ __( 'Don\'t want MCP on this site?', 'flareo' ) }{ ' ' }
				<button type="button" className="button button--link" onClick={ () => setConfirmOff( true ) }>
					{ __( 'Turn off MCP Server', 'flareo' ) }
				</button>
			</p>
			{ confirmOff && (
				<Modal
					title={ __( 'Turn off MCP Server?', 'flareo' ) }
					onClose={ () => setConfirmOff( false ) }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setConfirmOff( false ) } disabled={ busy }>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button type="button" className="button button--primary" onClick={ () => void turnOff() } disabled={ busy }>
								{ busy ? __( 'Turning off…', 'flareo' ) : __( 'Turn off', 'flareo' ) }
							</button>
						</>
					}
				>
					<p>{ __( 'Its code stops running, and no AI app can connect. You can turn it back on any time from the Flareo AI menu.', 'flareo' ) }</p>
				</Modal>
			) }
		</StepFrame>
	);
}

/* ------------------------------------------------------------------ 3 · AI provider */

const PROVIDER_LINE: Record< ProviderId, string > = {
	anthropic: __( 'Claude models', 'flareo' ),
	openai: __( 'GPT models', 'flareo' ),
	google: __( 'Gemini models', 'flareo' ),
	compatible: __( 'OpenRouter, Mistral, Ollama…', 'flareo' ),
};
const PROVIDER_HOST: Record< ProviderId, string > = { anthropic: 'api.anthropic.com', openai: 'api.openai.com', google: 'generativelanguage.googleapis.com', compatible: '' };
type TestState = { phase: 'idle' | 'testing' | 'ok' | 'refused' | 'unreachable'; message?: string };

function ProviderStep( { heading, stepOf, onBack, onNext }: { heading: HeadingRef; stepOf: [ number, number ]; onBack: () => void; onNext: ( how: 'done' | 'skip' ) => void } ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ adding, setAdding ] = useState( false );
	const [ provider, setProvider ] = useState< ProviderId >( 'anthropic' );
	const [ key, setKey ] = useState( '' );
	const [ show, setShow ] = useState( false );
	const [ baseUrl, setBaseUrl ] = useState( '' );
	const [ model, setModel ] = useState( '' );
	const [ test, setTest ] = useState< TestState >( { phase: 'idle' } );
	const [ using, setUsing ] = useState( false );
	useEffect( () => {
		get< { providers: ProviderInfo[] } >( '/admin/providers' ).then( ( r ) => setList( r?.providers ?? [] ), ( e ) => setLoadError( errorText( e ) ) );
	}, [] );
	const configured = ( list ?? [] ).filter( pickable );
	const info = list?.find( ( p ) => p.id === provider );
	const name = PROVIDER_LABELS[ provider ];

	const runTest = async () => {
		setTest( { phase: 'testing' } );
		try {
			if ( provider === 'compatible' ) {
				await post( '/admin/providers/compatible', { ...( key.trim() ? { key: key.trim() } : {} ), preset: 'custom', base_url: baseUrl.trim() } );
				await post( '/admin/settings', { provider: 'compatible', compatible: { model: model.trim() } } );
			} else {
				await post( `/admin/providers/${ provider }`, { key: key.trim() } );
			}
			const r = await post< ProviderTest >( `/admin/providers/${ provider }/test` );
			if ( r.ok ) {
				if ( provider !== 'compatible' ) await post( '/admin/settings', { provider } );
				setKey( '' );
				setTest( { phase: 'ok' } );
			} else if ( /^status_40[13]$/.test( r.code ) ) {
				setTest( { phase: 'refused', message: r.message } );
			} else {
				setTest( { phase: 'unreachable', message: r.message } );
			}
		} catch ( e ) {
			setTest( { phase: 'refused', message: errorText( e ) } );
		}
	};
	const useExisting = async ( id: ProviderId ) => {
		setUsing( true );
		try {
			await post( '/admin/settings', { provider: id } );
			onNext( 'done' );
		} catch ( e ) {
			setLoadError( errorText( e ) );
		} finally {
			setUsing( false );
		}
	};
	const canTest = provider === 'compatible' ? !! baseUrl.trim() && !! model.trim() : !! key.trim();
	const modelLabel = info?.models?.[ 0 ]?.label ?? model;
	const host = provider === 'compatible' ? ( () => {
		try {
			return new URL( baseUrl ).hostname;
		} catch {
			return baseUrl;
		}
	} )() : PROVIDER_HOST[ provider ];
	const summary = !! list && configured.length > 0 && ! adding;

	return (
		<StepFrame
			heading={ heading }
			stepOf={ stepOf }
			title={ __( 'Add your AI provider', 'flareo' ) }
			lead={ __( 'The AI Chatbot runs on an API key from your AI provider. You add it once here, and you pay the provider for what you use.', 'flareo' ) }
			footer={
				<>
					<BackButton onClick={ onBack } />
					<SkipLink onClick={ () => onNext( 'skip' ) } label={ __( 'Skip for now', 'flareo' ) } />
					<button type="button" className="button button--primary wizard__primary" disabled={ test.phase !== 'ok' } onClick={ () => onNext( 'done' ) }>
						{ __( 'Continue', 'flareo' ) }
					</button>
				</>
			}
		>
			{ loadError && <Notice kind="danger">{ loadError }</Notice> }
			{ ! list && ! loadError && <SkeletonRows rows={ 3 } label={ __( 'Loading providers', 'flareo' ) } /> }
			{ summary && (
				<div className="summary" data-summary="providers">
					{ configured.map( ( p ) => (
						<div key={ p.id } className="summary__row">
							<span className="choice__icon client__avatar" aria-hidden="true">
								{ PROVIDER_LABELS[ p.id ].charAt( 0 ) }
							</span>
							<div>
								<div className="summary__title">{ PROVIDER_LABELS[ p.id ] }</div>
								<div className="summary__meta">{ __( 'Set up in Connections → API Providers', 'flareo' ) }</div>
							</div>
							<button type="button" className="button button--primary" disabled={ using } onClick={ () => void useExisting( p.id ) }>
								{ __( 'Use this', 'flareo' ) }
							</button>
						</div>
					) ) }
					<div>
						<button type="button" className="button" onClick={ () => setAdding( true ) }>
							{ __( 'Add another', 'flareo' ) }
						</button>
					</div>
				</div>
			) }
			{ list && ! summary && (
				<>
					<fieldset className="field">
						<legend className="field__label">{ __( 'Provider', 'flareo' ) }</legend>
						<div className="choices choices--4" role="radiogroup" aria-label={ __( 'Provider', 'flareo' ) }>
							{ ( [ 'anthropic', 'openai', 'google', 'compatible' ] as ProviderId[] ).map( ( id ) => (
								<label key={ id } className={ `choice choice--compact${ provider === id ? ' is-on' : '' }` }>
									<input
										className="platform__input"
										type="radio"
										name="flareo-setup-provider"
										checked={ provider === id }
										onChange={ () => {
											setProvider( id );
											setTest( { phase: 'idle' } );
										} }
									/>
									<span className="client__avatar" aria-hidden="true">
										{ PROVIDER_LABELS[ id ].charAt( 0 ) }
									</span>
									<span>
										<span className="choice__title">{ PROVIDER_LABELS[ id ] }</span>
										<span className="choice__desc">{ PROVIDER_LINE[ id ] }</span>
									</span>
								</label>
							) ) }
						</div>
					</fieldset>
					{ provider === 'compatible' && (
						<>
							<div className="field">
								<label className="field__label" htmlFor="flareo-setup-base-url">
									{ __( 'Base URL', 'flareo' ) }
								</label>
								<input id="flareo-setup-base-url" className="field__input field__input--wide" type="url" spellCheck={ false } placeholder="https://" value={ baseUrl } onChange={ ( e ) => setBaseUrl( e.target.value ) } />
								<p className="field__hint">{ __( 'The address of the service\'s OpenAI-compatible API. Running a model on your own server with Ollama or LM Studio? Pick OpenAI-compatible. No key is needed.', 'flareo' ) }</p>
							</div>
							<div className="field">
								<label className="field__label" htmlFor="flareo-setup-model">
									{ __( 'Model', 'flareo' ) }
								</label>
								<input id="flareo-setup-model" className="field__input" type="text" spellCheck={ false } value={ model } onChange={ ( e ) => setModel( e.target.value ) } />
							</div>
						</>
					) }
					<div className="field">
						<label className="field__label" htmlFor="flareo-setup-key">
							{ provider === 'compatible' ? __( 'API key (optional)', 'flareo' ) : __( 'API key', 'flareo' ) }
						</label>
						<div className="secret">
							<input
								id="flareo-setup-key"
								className={ `field__input${ test.phase === 'refused' ? ' field__input--error' : test.phase === 'ok' ? ' field__input--success' : '' }` }
								type={ show ? 'text' : 'password' }
								autoComplete="off"
								spellCheck={ false }
								placeholder={ test.phase === 'ok' ? __( 'Saved', 'flareo' ) : __( 'Paste your key', 'flareo' ) }
								value={ key }
								aria-invalid={ test.phase === 'refused' || undefined }
								aria-describedby="flareo-setup-key-hint"
								onChange={ ( e ) => {
									setKey( e.target.value );
									if ( test.phase !== 'testing' ) setTest( { phase: 'idle' } );
								} }
							/>
							<button type="button" className="button" aria-pressed={ show } onClick={ () => setShow( ! show ) }>
								{ show ? __( 'Hide', 'flareo' ) : __( 'Show', 'flareo' ) }
							</button>
						</div>
						<p className="field__hint" id="flareo-setup-key-hint">
							{ __( 'Get a key in your provider\'s console. You pay your provider directly for what you use.', 'flareo' ) }
						</p>
					</div>
					<div>
						<button type="button" className="button button--primary" disabled={ ! canTest || test.phase === 'testing' } onClick={ () => void runTest() }>
							{ test.phase === 'testing' && <span className="spinner spinner--sm" aria-hidden="true" /> }
							{ test.phase === 'testing' ? __( 'Testing…', 'flareo' ) : __( 'Test connection', 'flareo' ) }
						</button>
					</div>
					<div role="status" aria-live="polite">
						{ test.phase === 'ok' && (
							<Notice kind="success">
								<strong>{ /* translators: %s: provider name. */ sprintf( __( 'Connected. %s answered.', 'flareo' ), name ) }</strong>{ ' ' }
								{ /* translators: %s: model name. */ sprintf( __( '%s is ready, and the key is stored encrypted on this site.', 'flareo' ), modelLabel || name ) }
							</Notice>
						) }
						{ test.phase === 'refused' && (
							<Notice kind="danger">
								<strong>{ /* translators: %s: provider name. */ sprintf( __( '%s didn\'t accept this key.', 'flareo' ), name ) }</strong> { __( 'Check it and try again.', 'flareo' ) }
							</Notice>
						) }
						{ test.phase === 'unreachable' && (
							<Notice kind="warning">
								<strong>{ /* translators: %s: provider name. */ sprintf( __( 'Couldn\'t reach %s.', 'flareo' ), name ) }</strong>{ ' ' }
								{ /* translators: %s: host name. */ sprintf( __( 'This site may block outgoing requests. Your host can allow %s.', 'flareo' ), host ) }
							</Notice>
						) }
					</div>
				</>
			) }
			<p className="wizard__fine">{ __( 'If you skip, the chatbot stays hidden from visitors until you add a provider in Connections → API Providers. Nothing is sent to a provider until you test a key.', 'flareo' ) }</p>
		</StepFrame>
	);
}

/* ------------------------------------------------------------------ 4 · Chatbot */

function ChatbotStep( { heading, data, stepOf, onBack, onNext }: { heading: HeadingRef; data: SetupData; stepOf: [ number, number ]; onBack: () => void; onNext: ( how: 'done' | 'skip' ) => void } ) {
	const [ settings, setSettings ] = useState< SettingsResponse | null >( null );
	const [ sources, setSources ] = useState< string[] >( [] );
	const [ adminsOnly, setAdminsOnly ] = useState( true );
	const [ email, setEmail ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		get< SettingsResponse >( '/admin/settings' ).then(
			( r ) => {
				setSettings( r );
				const saved = Array.isArray( r.settings.sources ) ? ( r.settings.sources as string[] ) : [];
				setSources( saved.length ? saved : data.post_types.filter( ( p ) => p.name === 'page' || p.name === 'post' ).map( ( p ) => p.name ) );
				setAdminsOnly( r.settings.admins_only !== false );
				setEmail( ( r.settings.support_email as string ) || data.user.email );
			},
			( e ) => setError( errorText( e ) )
		);
	}, [ data ] );
	const next = async () => {
		setBusy( true );
		setError( '' );
		try {
			await post( '/admin/settings', { sources, admins_only: adminsOnly, support_email: email.trim() } );
			onNext( 'done' );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	return (
		<StepFrame
			heading={ heading }
			stepOf={ stepOf }
			title={ __( 'Set up your chatbot', 'flareo' ) }
			lead={ __( 'It starts visible to administrators only, so you can try it first.', 'flareo' ) }
			footer={
				<>
					<BackButton onClick={ onBack } />
					<SkipLink onClick={ () => onNext( 'skip' ) } />
					<button type="button" className="button button--primary wizard__primary" disabled={ busy || ! settings } onClick={ () => void next() }>
						{ busy ? __( 'Saving…', 'flareo' ) : __( 'Continue', 'flareo' ) }
					</button>
				</>
			}
		>
			{ ! settings && ! error && <SkeletonRows rows={ 3 } label={ __( 'Loading the chatbot\'s settings', 'flareo' ) } /> }
			{ settings && (
				<>
					<fieldset className="field">
						<legend className="field__label">{ __( 'What it answers from', 'flareo' ) }</legend>
						<div className="stack stack--tight">
							{ data.post_types.map( ( p ) => (
								<label key={ p.name } className="checkbox">
									<input className="checkbox__input" type="checkbox" checked={ sources.includes( p.name ) } onChange={ ( e ) => setSources( e.target.checked ? [ ...sources, p.name ] : sources.filter( ( x ) => x !== p.name ) ) } />
									<span>{ p.label }</span>
								</label>
							) ) }
						</div>
						<p className="field__hint">{ __( 'It reads these after you finish. You can add knowledge entries later.', 'flareo' ) }</p>
					</fieldset>
					<fieldset className="field">
						<legend className="field__label">{ __( 'Who sees it', 'flareo' ) }</legend>
						<div className="stack stack--tight">
							<label className="radio">
								<input className="radio__input" type="radio" name="flareo-setup-who" checked={ adminsOnly } onChange={ () => setAdminsOnly( true ) } />
								<span>{ __( 'Admins only while you test', 'flareo' ) }</span>
							</label>
							<label className="radio">
								<input className="radio__input" type="radio" name="flareo-setup-who" checked={ ! adminsOnly } onChange={ () => setAdminsOnly( false ) } />
								<span>{ __( 'Everyone', 'flareo' ) }</span>
							</label>
						</div>
					</fieldset>
					<div className="field">
						<label className="field__label" htmlFor="flareo-setup-email">
							{ __( 'Email for questions it can\'t answer', 'flareo' ) }
						</label>
						<input id="flareo-setup-email" className="field__input field__input--wide" type="email" autoComplete="email" value={ email } onChange={ ( e ) => setEmail( e.target.value ) } />
					</div>
				</>
			) }
			{ error && <Notice kind="danger">{ error }</Notice> }
		</StepFrame>
	);
}

/* ------------------------------------------------------------------ 5 · Done */

function DoneStep( { heading, data, modules, skipped, connected, stepOf }: { heading: HeadingRef; data: SetupData; modules: Record< Module, boolean >; skipped: WizardStep[]; connected: McpApp | null; stepOf: [ number, number ] } ) {
	const [ apps, setApps ] = useState< number | null >( null );
	const [ chat, setChat ] = useState< { provider: string; model: string; adminsOnly: boolean; ready: boolean } | null >( null );
	useEffect( () => {
		if ( modules.mcp ) get< McpApp[] >( '/admin/mcp/apps' ).then( ( a ) => setApps( Array.isArray( a ) ? a.length : 0 ), () => setApps( connected ? 1 : 0 ) );
		if ( modules.chatbot ) {
			Promise.all( [ get< SettingsResponse >( '/admin/settings' ), get< { providers: ProviderInfo[] } >( '/admin/providers' ) ] ).then(
				( [ s, p ] ) => {
					const id = String( s.settings.provider || '' ) as ProviderId;
					const info = p?.providers?.find( ( x ) => x.id === id );
					const modelId = id === 'compatible' ? ( s.settings.compatible as { model?: string } | undefined )?.model ?? '' : String( s.settings[ `${ id }_model` as 'anthropic_model' ] ?? '' );
					setChat( { provider: PROVIDER_LABELS[ id ] ?? id, model: info?.models?.find( ( m ) => m.id === modelId )?.label?.split( ':' )[ 0 ] ?? modelId, adminsOnly: s.settings.admins_only !== false, ready: !! info && pickable( info ) } );
				},
				() => setChat( { provider: '', model: '', adminsOnly: true, ready: false } )
			);
		}
	}, [ modules, connected ] );
	const all = [ 'features', 'mcp', 'provider', 'chatbot' ].every( ( s ) => skipped.includes( s as WizardStep ) || ( s === 'mcp' && ! modules.mcp ) || ( ( s === 'provider' || s === 'chatbot' ) && ! modules.chatbot ) ) && skipped.includes( 'features' );
	const rows: { id: string; icon: 'sparkles-2' | 'message-circle' | 'assistant'; name: string; status: string; action?: ReactNode; off?: boolean }[] = [
		{
			id: 'mcp',
			icon: 'sparkles-2',
			name: __( 'MCP Server', 'flareo' ),
			off: ! modules.mcp,
			status: ! modules.mcp
				? __( 'Off', 'flareo' )
				: apps === null
				? '…'
				: apps === 0
				? __( 'On · no app connected yet. Each app needs your approval.', 'flareo' )
				: /* translators: %s: number of apps. */ sprintf( _n( 'On, %s app connected', 'On, %s apps connected', apps, 'flareo' ), String( apps ) ),
			action: modules.mcp ? (
				<a className="button" href={ mcpUrl() }>
					{ apps ? __( 'Open MCP Server', 'flareo' ) : __( 'Set up', 'flareo' ) }
				</a>
			) : undefined,
		},
		{
			id: 'chatbot',
			icon: 'message-circle',
			name: __( 'AI Chatbot', 'flareo' ),
			off: ! modules.chatbot,
			status: ! modules.chatbot
				? __( 'Off', 'flareo' )
				: ! chat
				? '…'
				: ! chat.ready
				? __( 'On, hidden until you add a provider', 'flareo' )
				: /* translators: 1: provider name, 2: model name. */ sprintf( chat.adminsOnly ? __( 'Visible to admins only · %1$s, %2$s', 'flareo' ) : __( 'Visible to everyone · %1$s, %2$s', 'flareo' ), chat.provider, chat.model ),
			action: ! modules.chatbot ? undefined : chat?.ready ? (
				<a className="button" href={ data.home_url } target="_blank" rel="noopener noreferrer">
					{ __( 'See it on your site', 'flareo' ) }
					<span className="screen-reader-text">{ __( '(opens in a new tab)', 'flareo' ) }</span>
				</a>
			) : (
				<a className="button" href={ providersUrl() }>
					{ __( 'Set up', 'flareo' ) }
				</a>
			),
		},
		{ id: 'assistant', icon: 'assistant', name: __( 'AI Admin Assistant', 'flareo' ), off: true, status: __( 'Turned off. Coming in 1.2.', 'flareo' ) },
	];
	return (
		<StepFrame
			heading={ heading }
			stepOf={ stepOf }
			title={ all ? __( 'Nothing set up yet', 'flareo' ) : __( 'You\'re set up', 'flareo' ) }
			lead={
				all
					? __( 'MCP Server and AI Chatbot are on with their defaults, but nothing is connected and visitors don\'t see a chat box. Set each one up from its page when you\'re ready.', 'flareo' )
					: __( 'Change anything later from each feature\'s page, or use "Run setup again" at the top of any Flareo AI page.', 'flareo' )
			}
			footer={
				all ? (
					<a className="button button--primary wizard__primary wizard__end" href={ dashboardUrl() }>
						{ __( 'Go to the dashboard', 'flareo' ) }
					</a>
				) : (
					<>
						<a className="button wizard__end" href={ dashboardUrl() }>
							{ __( 'Go to the dashboard', 'flareo' ) }
						</a>
						<a className="button button--primary wizard__primary" href={ modules.mcp ? mcpUrl() : modules.chatbot ? chatbotUrl() : providersUrl() }>
							{ __( 'Open Flareo AI', 'flareo' ) }
						</a>
					</>
				)
			}
		>
			<div className="summary">
				{ rows.map( ( r ) => (
					<div key={ r.id } className={ `summary__row${ r.off ? ' summary__row--off' : '' }` } data-row={ r.id }>
						<span className="choice__icon" aria-hidden="true">
							<Icon name={ r.icon } size="md" />
						</span>
						<div>
							<div className="summary__title">{ r.name }</div>
							<div className="summary__meta">{ r.status }</div>
						</div>
						{ r.action ?? <span /> }
					</div>
				) ) }
			</div>
		</StepFrame>
	);
}
