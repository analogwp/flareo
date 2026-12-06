/**
 * 1.1 D15 (DSGN onboarding-spec §3b): Flareo AI → Settings (`flareo-settings`, Core, always the last menu item).
 * Only plugin-wide settings: Features (the same /features route and confirms as the feature pages), Setup ("Run
 * setup again"), Usage data (the Freemius SDK's own status and opt in/out, no Flareo text) and Plugin data ("Delete
 * data on uninstall", moved here from AI API Provider). The site spend cap stays in AI API Provider.
 *
 * Preloaded (Admin_Page::preload_paths( 'plugin-settings' )): GET /features and GET /admin/plugin. The status lines
 * (apps, waiting requests, the chatbot's provider) load after the first paint.
 */
import { useEffect, useId, useState, type ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { errorText, get, post } from './api';
import { PROVIDER_LABELS } from './Providers';
import type { McpApp, McpState, PluginData, ProviderId, ProviderInfo, SettingsResponse } from './types';
import { AppNotices, Icon, LoadError, Modal, Notice, Shell, SkeletonRows, Toast } from './ui';
import { setupUrl } from './WizardScreen';

type Module = 'mcp' | 'chatbot' | 'assistant';
type Features = Partial< Record< Module, boolean > >;

/** A toast that outlives the reload a module switch needs (modules boot on plugins_loaded). */
const TOAST_KEY = 'flareo-settings-toast';

const NAMES: Record< Module, string > = {
	mcp: __( 'MCP Server', 'flareo' ),
	chatbot: __( 'AI Chatbot', 'flareo' ),
	assistant: __( 'AI Admin Assistant', 'flareo' ),
};
const ICONS: Record< Module, 'sparkles-2' | 'message-circle' | 'assistant' > = { mcp: 'sparkles-2', chatbot: 'message-circle', assistant: 'assistant' };
/** The feature pages' own turn-off confirms (onboarding-spec §5), word for word. */
const OFF_BODY: Record< Module, string > = {
	mcp: __( 'Every connected app loses access right away, and requests waiting for approval are declined. Connections and the change log are kept.', 'flareo' ),
	chatbot: __( 'The chat disappears from your site for every visitor. Settings, knowledge and conversations are kept.', 'flareo' ),
	assistant: __( 'No one can use the assistant until it\'s back on. Its settings and the change log are kept.', 'flareo' ),
};

export function PluginSettingsScreen() {
	const [ features, setFeatures ] = useState< Features | null >( null );
	const [ plugin, setPlugin ] = useState< PluginData | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ toast, setToast ] = useState< { text: string; kind: 'success' | 'danger' } | null >( null );
	useEffect( () => {
		Promise.all( [ get< Features >( '/features' ), get< PluginData >( '/admin/plugin' ) ] ).then(
			( [ f, p ] ) => {
				setFeatures( f ?? {} );
				setPlugin( p );
			},
			( e ) => setError( errorText( e ) )
		);
	}, [ attempt ] );
	useEffect( () => {
		try {
			const text = window.sessionStorage.getItem( TOAST_KEY );
			if ( text ) {
				window.sessionStorage.removeItem( TOAST_KEY );
				setToast( { text, kind: 'success' } );
			}
		} catch {
			// Private mode: no toast after the reload.
		}
	}, [] );

	return (
		<Shell>
			<div className="plugin__body plugin-settings">
				<AppNotices />
				<header className="page-header">
					<h2 className="page-header__title" id="flareo-plugin-settings-title">
						{ __( 'Settings', 'flareo' ) }
					</h2>
					<p className="page-header__lead">{ __( 'For the whole Flareo AI plugin. Each feature\'s own settings are on its page.', 'flareo' ) }</p>
				</header>
				{ error ? (
					<section className="card">
						<div className="card__body">
							<LoadError
								message={ /* translators: %s: error message. */ sprintf( __( 'The settings did not load: %s', 'flareo' ), error ) }
								onRetry={ () => {
									setError( '' );
									setAttempt( ( n ) => n + 1 );
								} }
							/>
						</div>
					</section>
				) : ! features || ! plugin ? (
					<section className="card">
						<div className="card__body">
							<SkeletonRows rows={ 6 } label={ __( 'Loading settings', 'flareo' ) } />
						</div>
					</section>
				) : (
					<div className="plugin-settings__cards">
						<FeaturesCard features={ features } onFail={ ( text ) => setToast( { text, kind: 'danger' } ) } />
						<SetupCard />
						<UsageCard usage={ plugin.usage_data } />
						<DataCard plugin={ plugin } onSaved={ ( p ) => {
							setPlugin( p );
							setToast( { text: __( 'Saved.', 'flareo' ), kind: 'success' } );
						} } onFail={ ( text ) => setToast( { text, kind: 'danger' } ) } />
					</div>
				) }
			</div>
			{ toast && <Toast text={ toast.text } kind={ toast.kind } onDone={ () => setToast( null ) } /> }
		</Shell>
	);
}

function Card( { id, title, lead, children }: { id: string; title: string; lead?: string; children: ReactNode } ) {
	return (
		<section className="card" aria-labelledby={ id }>
			<div className="card__header">
				<h3 className="card__title" id={ id }>
					{ title }
				</h3>
				{ lead && <p className="card__description">{ lead }</p> }
			</div>
			<div className="card__body">{ children }</div>
		</section>
	);
}

/* ------------------------------------------------------------------ Features */

function FeaturesCard( { features, onFail }: { features: Features; onFail: ( text: string ) => void } ) {
	// The AI Admin Assistant row arrives with its page in 1.2 (onboarding-spec §3b: no row in 1.1).
	const modules: Module[] = [ 'mcp', 'chatbot' ];
	const status = useStatus( features );
	const [ confirm, setConfirm ] = useState< Module | null >( null );
	const [ busy, setBusy ] = useState< Module | null >( null );
	const set = async ( m: Module, on: boolean ) => {
		setBusy( m );
		try {
			await post( '/features', { module: m, on } );
			try {
				/* translators: %s: feature name. */
				window.sessionStorage.setItem( TOAST_KEY, sprintf( on ? __( '%s is on.', 'flareo' ) : __( '%s is off.', 'flareo' ), NAMES[ m ] ) );
			} catch {
				// Private mode: the reload shows the new state without the toast.
			}
			window.location.reload();
		} catch {
			setBusy( null );
			setConfirm( null );
			onFail(
				on
					? /* translators: %s: feature name. */ sprintf( __( 'Couldn\'t turn on %s. It\'s still off. Try again.', 'flareo' ), NAMES[ m ] )
					: /* translators: %s: feature name. */ sprintf( __( 'Couldn\'t turn off %s. It\'s still on. Try again.', 'flareo' ), NAMES[ m ] )
			);
		}
	};
	return (
		<Card id="flareo-features-title" title={ __( 'Features', 'flareo' ) } lead={ __( 'Turn a feature off and none of its code runs. Its settings and data are kept.', 'flareo' ) }>
			<div className="summary">
				{ modules.map( ( m ) => {
					const on = !! features[ m ];
					return (
						<div key={ m } className={ `summary__row${ on ? '' : ' summary__row--off' }` } data-row={ m }>
							<span className="choice__icon" aria-hidden="true">
								<Icon name={ ICONS[ m ] } size="md" />
							</span>
							<div>
								<div className="summary__title" id={ `flareo-feature-${ m }` }>
									{ NAMES[ m ] }
								</div>
								<div className="summary__meta">{ status[ m ] }</div>
							</div>
							{ busy === m && on === false ? (
								<span className="feature-switch__busy" role="status">
									<span className="spinner spinner--sm" aria-hidden="true" />
									{ __( 'Turning on…', 'flareo' ) }
								</span>
							) : (
								<label className="toggle feature-switch">
									<input
										className="toggle__input"
										type="checkbox"
										checked={ on }
										disabled={ busy !== null }
										aria-labelledby={ `flareo-feature-${ m }` }
										onChange={ ( e ) => ( e.target.checked ? void set( m, true ) : setConfirm( m ) ) }
									/>
									<span className="toggle__track" aria-hidden="true" />
									<span aria-hidden="true">{ on ? __( 'On', 'flareo' ) : __( 'Off', 'flareo' ) }</span>
								</label>
							) }
						</div>
					);
				} ) }
			</div>
			{ confirm && (
				<Modal
					/* translators: %s: feature name. */
					title={ sprintf( __( 'Turn off %s?', 'flareo' ), NAMES[ confirm ] ) }
					onClose={ () => busy === null && setConfirm( null ) }
					footer={
						<>
							<button type="button" className="button" onClick={ () => setConfirm( null ) } disabled={ busy !== null } data-autofocus>
								{ __( 'Cancel', 'flareo' ) }
							</button>
							<button type="button" className="button button--primary" onClick={ () => void set( confirm, false ) } disabled={ busy !== null }>
								{ busy ? __( 'Turning off…', 'flareo' ) : __( 'Turn off', 'flareo' ) }
							</button>
						</>
					}
				>
					<p>{ OFF_BODY[ confirm ] }</p>
					{ confirm === 'mcp' && !! status.pending && (
						<p className="text-danger-strong">
							{ /* translators: %s: number of requests. */ sprintf( _n( '%s request waiting for approval will be declined.', '%s requests waiting for approval will be declined.', status.pending, 'flareo' ), String( status.pending ) ) }
						</p>
					) }
				</Modal>
			) }
		</Card>
	);
}

/** Each row's status line, as Setup words it; "…" until it loads, plain "On" if it can't. */
function useStatus( features: Features ): Record< Module, string > & { pending: number } {
	const [ mcp, setMcp ] = useState< { apps: number; pending: number } | null | false >( null );
	const [ chat, setChat ] = useState< { everyone: boolean; provider: string; model: string } | null | false >( null );
	useEffect( () => {
		if ( features.mcp ) {
			Promise.all( [ get< McpState >( '/admin/mcp' ), get< McpApp[] >( '/admin/mcp/apps' ) ] ).then(
				( [ s, a ] ) => setMcp( { apps: Array.isArray( a ) ? a.length : 0, pending: Number( s?.pending ) || 0 } ),
				() => setMcp( false )
			);
		}
		if ( features.chatbot ) {
			Promise.all( [ get< SettingsResponse >( '/admin/settings' ), get< { providers: ProviderInfo[] } >( '/admin/providers' ) ] ).then(
				( [ s, p ] ) => {
					const id = String( s.settings.provider || '' ) as ProviderId;
					const info = p?.providers?.find( ( x ) => x.id === id );
					const modelId = id === 'compatible' ? ( s.settings.compatible as { model?: string } | undefined )?.model ?? '' : String( s.settings[ `${ id }_model` as 'anthropic_model' ] ?? '' );
					setChat( id && info ? { everyone: s.settings.admins_only === false, provider: PROVIDER_LABELS[ id ] ?? id, model: info.models?.find( ( m ) => m.id === modelId )?.label?.split( ':' )[ 0 ] ?? modelId } : { everyone: false, provider: '', model: '' } );
				},
				() => setChat( false )
			);
		}
	}, [ features.mcp, features.chatbot ] );
	const on = __( 'On', 'flareo' );
	const mcpLine = ! features.mcp
		? __( 'Off · connected apps and the change log are kept', 'flareo' )
		: mcp === null
		? '…'
		: mcp === false
		? on
		: [
				on,
				mcp.apps ? /* translators: %s: number of apps. */ sprintf( _n( '%s app connected', '%s apps connected', mcp.apps, 'flareo' ), String( mcp.apps ) ) : __( 'no app connected yet', 'flareo' ),
				...( mcp.pending ? [ /* translators: %s: number of requests. */ sprintf( _n( '%s request waiting', '%s requests waiting', mcp.pending, 'flareo' ), String( mcp.pending ) ) ] : [] ),
		  ].join( ' · ' );
	const chatLine = ! features.chatbot
		? __( 'Off · settings, knowledge and conversations are kept', 'flareo' )
		: chat === null
		? '…'
		: chat === false
		? on
		: ! chat.provider
		? __( 'On · hidden until you add a provider', 'flareo' )
		: /* translators: 1: provider name, 2: model name. */ sprintf( chat.everyone ? __( 'On for everyone · %1$s, %2$s', 'flareo' ) : __( 'On for admins only · %1$s, %2$s', 'flareo' ), chat.provider, chat.model );
	return { mcp: mcpLine, chatbot: chatLine, assistant: features.assistant ? on : __( 'Off by default', 'flareo' ), pending: mcp ? mcp.pending : 0 };
}

/* ------------------------------------------------------------------ Setup, Usage data */

function SetupCard() {
	return (
		<Card id="flareo-setup-title" title={ __( 'Setup', 'flareo' ) }>
			<div className="plugin-settings__row">
				<p>{ __( 'Go through setup again. Your current settings stay until you change them.', 'flareo' ) }</p>
				<a className="button" href={ setupUrl() }>
					{ __( 'Run setup again', 'flareo' ) }
				</a>
			</div>
		</Card>
	);
}

/**
 * The Freemius SDK's own state and action, with no Flareo text (owner, 1.0.1): its status word and its own Opt in /
 * Opt out, which open the SDK's screens (opt in) or the Plugins screen where its Opt Out dialog is.
 */
function UsageCard( { usage }: { usage: PluginData[ 'usage_data' ] } ) {
	if ( ! usage || usage.status === 'unavailable' ) return null;
	const badge = { on: [ 'badge badge--success', __( 'Opted in', 'flareo' ) ], off: [ 'badge', __( 'Opted out', 'flareo' ) ], pending: [ 'badge', __( 'Waiting for email confirmation', 'flareo' ) ] }[ usage.status ];
	return (
		<Card id="flareo-usage-title" title={ __( 'Usage data', 'flareo' ) }>
			<div className="setting__inline" data-usage={ usage.status }>
				<span className={ badge[ 0 ] }>{ badge[ 1 ] }</span>
				{ usage.action && usage.url && (
					<a className="button" href={ usage.url }>
						{ usage.action === 'opt_out' ? __( 'Opt out', 'flareo' ) : __( 'Opt in', 'flareo' ) }
					</a>
				) }
			</div>
		</Card>
	);
}

/* ------------------------------------------------------------------ Plugin data */

function DataCard( { plugin, onSaved, onFail }: { plugin: PluginData; onSaved: ( p: PluginData ) => void; onFail: ( text: string ) => void } ) {
	const [ value, setValue ] = useState( plugin.delete_on_uninstall );
	const [ busy, setBusy ] = useState( false );
	const hint = useId();
	useEffect( () => setValue( plugin.delete_on_uninstall ), [ plugin.delete_on_uninstall ] );
	// Saves at once (onboarding-spec §3b); put back if the save fails.
	const change = async ( on: boolean ) => {
		setValue( on );
		setBusy( true );
		try {
			onSaved( await post< PluginData >( '/admin/plugin', { delete_on_uninstall: on } ) );
		} catch ( e ) {
			setValue( ! on );
			onFail( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	return (
		<Card id="flareo-data-title" title={ __( 'Plugin data', 'flareo' ) }>
			<label className="toggle toggle--hint-below">
				<input className="toggle__input" type="checkbox" checked={ value } disabled={ busy } aria-describedby={ hint } onChange={ ( e ) => void change( e.target.checked ) } />
				<span className="toggle__track" aria-hidden="true" />
				<span>
					{ __( 'Delete all Flareo AI data when the plugin is deleted', 'flareo' ) }
					<span className="toggle__hint" id={ hint }>
						{ __( 'Removes settings, API keys, knowledge, conversations, connected apps and the change log for every feature. Deactivating the plugin keeps everything.', 'flareo' ) }
					</span>
				</span>
			</label>
			{ value && (
				<Notice kind="warning">
					<strong>{ __( 'Deleting Flareo AI will erase all its data for good,', 'flareo' ) }</strong> { __( 'including conversations, knowledge and the change log. Deactivating keeps everything.', 'flareo' ) }
				</Notice>
			) }
		</Card>
	);
}
