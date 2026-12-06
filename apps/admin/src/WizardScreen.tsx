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
import { ConnectPicker, CopyField, PlatformSteps, usePlatform } from './ConnectPicker';
import { mcpUrl } from './McpScreen';
import { ADD_HINT, ADD_LABEL, PROVIDER_LABELS, PROVIDER_ORDER, isNative, labelOf, modelOf, pickable } from './Providers';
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
		{ id: 'mcp', icon: 'sparkles-2', title: __( 'MCP Server', 'flareo' ), desc: __( 'Let Claude, ChatGPT, Grok Build or another AI app work on this site. Each app needs your approval to connect, can do anything you can, and most changes can be undone.', 'flareo' ), badge: [ 'badge badge--success', __( 'Uses your AI app', 'flareo' ) ], needs: __( 'Works with the AI app you already use. ChatGPT can make changes only on some plans.', 'flareo' ) },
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
	const [ platform, pick ] = usePlatform();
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
							<strong>{ __( 'This site uses http://.', 'flareo' ) }</strong> { __( 'Claude.ai and ChatGPT need HTTPS. Use Claude Desktop, Claude Code, Grok Build, Devin Desktop, VS Code or WP-CLI, or turn on HTTPS.', 'flareo' ) }
						</Notice>
					) }
					<ConnectPicker platform={ platform } onPick={ pick } name="flareo-setup-platform" />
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

// D30: the same providers as Connections → API Providers' Add list, each on its own tile (SMM 18 §14). The tile
// shows only the fields its provider needs: a key; a model for a service (it tests with it, D8); an address for
// Azure, Ollama, LM Studio and Custom; Azure's deployment; Custom's name.
type SetupId = ( typeof PROVIDER_ORDER )[ number ];
const PROVIDER_HOST: Partial< Record< SetupId, string > > = { anthropic: 'api.anthropic.com', openai: 'api.openai.com', google: 'generativelanguage.googleapis.com', openrouter: 'openrouter.ai', mistral: 'api.mistral.ai', xai: 'api.x.ai', perplexity: 'api.perplexity.ai' };
const DEFAULT_URL: Partial< Record< SetupId, string > > = { ollama: 'http://localhost:11434/v1', lmstudio: 'http://localhost:1234/v1' };
const TILE_HINT: Partial< Record< SetupId, string > > = { custom: __( 'Any OpenAI-style API', 'flareo' ) };
const hostOf = ( url: string ) => {
	try {
		return new URL( url.trim() ).hostname.toLowerCase();
	} catch {
		return '';
	}
};
type TestState = { phase: 'idle' | 'testing' | 'ok' | 'refused' | 'unreachable'; message?: string };

function ProviderStep( { heading, stepOf, onBack, onNext }: { heading: HeadingRef; stepOf: [ number, number ]; onBack: () => void; onNext: ( how: 'done' | 'skip' ) => void } ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ adding, setAdding ] = useState( false );
	const [ provider, setProvider ] = useState< SetupId >( 'anthropic' );
	const [ key, setKey ] = useState( '' );
	const [ show, setShow ] = useState( false );
	const [ model, setModel ] = useState( '' );
	const [ baseUrl, setBaseUrl ] = useState( '' );
	const [ deployment, setDeployment ] = useState( '' );
	const [ apiVersion, setApiVersion ] = useState( '' );
	const [ customName, setCustomName ] = useState( '' );
	// A Custom entry made by an earlier Test here: retries update it rather than add another.
	const [ customId, setCustomId ] = useState( '' );
	const [ test, setTest ] = useState< TestState >( { phase: 'idle' } );
	const [ using, setUsing ] = useState( false );
	useEffect( () => {
		get< { providers: ProviderInfo[] } >( '/admin/providers' ).then( ( r ) => setList( r?.providers ?? [] ), ( e ) => setLoadError( errorText( e ) ) );
	}, [] );
	const configured = ( list ?? [] ).filter( pickable );
	const native = isNative( provider );
	const custom = provider === 'custom';
	const azure = provider === 'azure';
	const local = provider === 'ollama' || provider === 'lmstudio';
	const needsKey = ! local && ! custom;
	const needsModel = ! native && ! azure;
	const hasUrl = azure || local || custom;
	const name = custom ? customName.trim() || ADD_LABEL.custom : PROVIDER_LABELS[ provider ] ?? provider;
	const pick = ( id: SetupId ) => {
		setProvider( id );
		setBaseUrl( DEFAULT_URL[ id ] ?? '' );
		setTest( { phase: 'idle' } );
	};

	const runTest = async () => {
		setTest( { phase: 'testing' } );
		try {
			let id: string = provider;
			const k = key.trim() ? { key: key.trim() } : {};
			if ( custom && ! customId ) {
				// With no name typed it is named after the host; when that name is taken (the 1.0 entry the migration kept
				// is often named after the same host) try "host 2", "host 3"… A typed name that is taken says so.
				const auto = ! customName.trim();
				const name = customName.trim() || hostOf( baseUrl );
				let made: ProviderInfo | null = null;
				for ( let n = 1; ! made; n++ ) {
					try {
						made = await post< ProviderInfo >( '/admin/providers/custom', { name: n === 1 ? name : `${ name } ${ n }`, base_url: baseUrl.trim(), ...k } );
					} catch ( e ) {
						if ( ! auto || n >= 9 || ( e as { code?: string } ).code !== 'duplicate_name' ) throw e;
					}
				}
				id = made.id;
				setCustomId( id );
			} else {
				if ( custom ) id = customId;
				const conn = hasUrl ? { base_url: baseUrl.trim(), ...( azure ? { deployment: deployment.trim(), api_version: apiVersion.trim() } : {} ), ...( custom && customName.trim() ? { name: customName.trim() } : {} ) } : {};
				await post( `/admin/providers/${ id }`, { ...k, ...conn } );
			}
			// A service tests with a model from its own list (D8), so load the list first.
			if ( needsModel ) await post( `/admin/providers/${ id }/models/refresh` ).catch( () => undefined );
			const r = await post< ProviderTest >( `/admin/providers/${ id }/test`, needsModel ? { model: model.trim() } : undefined );
			if ( r.ok ) {
				await post( '/admin/settings', needsModel ? { provider: id, provider_models: { [ id ]: model.trim() } } : { provider: id } );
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
	const canTest = ( ! needsKey || !! key.trim() ) && ( ! needsModel || !! model.trim() ) && ( ! hasUrl || !! baseUrl.trim() ) && ( ! azure || ( !! deployment.trim() && !! apiVersion.trim() ) );
	const info = list?.find( ( p ) => p.id === provider );
	const modelLabel = needsModel ? model.trim() : info?.models?.[ 0 ]?.label ?? '';
	const host = PROVIDER_HOST[ provider ] ?? hostOf( baseUrl );
	const summary = !! list && configured.length > 0 && ! adding;
	const field = ( id: string, label: string, value: string, set: ( v: string ) => void, extra: { hint?: string; placeholder?: string; type?: string } = {} ) => (
		<div className="field">
			<label className="field__label" htmlFor={ id }>
				{ label }
			</label>
			<input id={ id } className="field__input field__input--wide" type={ extra.type ?? 'text' } spellCheck={ false } placeholder={ extra.placeholder } value={ value } onChange={ ( e ) => set( e.target.value ) } aria-describedby={ extra.hint ? `${ id }-hint` : undefined } />
			{ extra.hint && (
				<p className="field__hint" id={ `${ id }-hint` }>
					{ extra.hint }
				</p>
			) }
		</div>
	);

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
								{ labelOf( p ).charAt( 0 ) }
							</span>
							<div>
								<div className="summary__title">{ labelOf( p ) }</div>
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
						<div className="choices choices--4">
							{ PROVIDER_ORDER.map( ( id ) => (
								<label key={ id } className={ `choice choice--compact${ provider === id ? ' is-on' : '' }` }>
									<input className="platform__input" type="radio" name="flareo-setup-provider" checked={ provider === id } onChange={ () => pick( id ) } />
									<span className="client__avatar" aria-hidden="true">
										{ ( ADD_LABEL[ id ] ?? PROVIDER_LABELS[ id ] ?? id ).charAt( 0 ) }
									</span>
									<span>
										<span className="choice__title">{ ADD_LABEL[ id ] ?? PROVIDER_LABELS[ id ] }</span>
										<span className="choice__desc">{ TILE_HINT[ id ] ?? ADD_HINT[ id ] }</span>
									</span>
								</label>
							) ) }
						</div>
					</fieldset>
					{ custom && field( 'flareo-setup-name', __( 'Name', 'flareo' ), customName, setCustomName, { placeholder: __( 'e.g. Company server', 'flareo' ), hint: __( 'Shown in this list and in each feature\'s provider choice.', 'flareo' ) } ) }
					{ hasUrl &&
						field( 'flareo-setup-base-url', __( 'Base URL', 'flareo' ), baseUrl, setBaseUrl, {
							type: 'url',
							placeholder: 'https://',
							hint: azure ? __( 'Your Azure resource, for example https://NAME.openai.azure.com', 'flareo' ) : __( 'https only; http only for a server on this machine (Ollama, LM Studio).', 'flareo' ),
						} ) }
					{ azure && (
						<>
							{ field( 'flareo-setup-deployment', __( 'Deployment', 'flareo' ), deployment, setDeployment, { hint: __( 'The deployment name in Azure AI Foundry. Azure lists no models, so type it.', 'flareo' ) } ) }
							{ field( 'flareo-setup-api-version', __( 'API version', 'flareo' ), apiVersion, setApiVersion, { placeholder: '2024-10-21' } ) }
						</>
					) }
					{ needsModel && field( 'flareo-setup-model', __( 'Model', 'flareo' ), model, setModel, { hint: __( 'The model ID as the service lists it. You can change it later in the chatbot\'s settings.', 'flareo' ) } ) }
					{ local ? (
						<p className="field__hint">{ provider === 'ollama' ? __( 'Runs on this server, so no key is needed. Ollama must be running on port 11434.', 'flareo' ) : __( 'Runs on this server, so no key is needed. Start LM Studio\'s local server on port 1234.', 'flareo' ) }</p>
					) : (
						<div className="field">
							<label className="field__label" htmlFor="flareo-setup-key">
								{ needsKey ? __( 'API key', 'flareo' ) : __( 'API key (optional)', 'flareo' ) }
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
								{ custom ? __( 'Only if your server asks for one.', 'flareo' ) : __( 'Get a key in your provider\'s console. You pay your provider directly for what you use.', 'flareo' ) }
							</p>
						</div>
					) }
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
								<strong>{ /* translators: %s: provider name. */ sprintf( __( '%s didn\'t accept this key.', 'flareo' ), name ) }</strong> { test.message && ! needsKey ? test.message : __( 'Check it and try again.', 'flareo' ) }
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
					const modelId = modelOf( s.settings, id );
					setChat( { provider: info ? labelOf( info ) : id, model: info?.models?.find( ( m ) => m.id === modelId )?.label?.split( ':' )[ 0 ] ?? modelId, adminsOnly: s.settings.admins_only !== false, ready: !! info && pickable( info ) } );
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
