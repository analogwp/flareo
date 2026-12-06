/**
 * 1.1 (D8, D10, D12): the AI API Provider page, Core and always on. Every provider's key and connection in one
 * place: the key by where it comes from (wp-config.php, saved here, WordPress Connectors), the OpenAI-compatible
 * connection, "Used by" (which features point at it), Test and Load models (admin clicks only, §9a row 7: nothing
 * here calls a provider by itself). Below: the site's monthly budget and Plugin data (delete on uninstall).
 * Saves go to /admin/providers/{id} and /admin/plugin (Core), never /admin/settings (the chatbot module's).
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { chatbotUrl, errorText, get, post, type ApiError } from './api';
import { PROVIDER_LABELS, priceNote } from './Providers';
import { BudgetMeter } from './Usage';
import type { CompatibleProfile, KeyStatus, PluginData, ProviderId, ProviderInfo, ProviderModel, ProviderTest, ProviderUse } from './types';
import { AppNotices, LoadError, MakerCard, Modal, Notice, Row, Sections, Shell, SkeletonRows, Spinner, Toast, Toggle } from './ui';

type Connection = Omit< CompatibleProfile, 'model' | 'embed_model' >;
const NO_CONNECTION: Connection = { preset: '', base_url: '', api_version: '', deployment: '' };

const CONSTANTS: Record< ProviderId, string > = {
	anthropic: 'P21_FLAREO_ANTHROPIC_KEY',
	openai: 'P21_FLAREO_OPENAI_KEY',
	google: 'P21_FLAREO_GOOGLE_KEY',
	compatible: 'P21_FLAREO_COMPATIBLE_KEY',
};
const COMPATIBLE_HOST = 'P21_FLAREO_COMPATIBLE_HOST';

const FEATURES: Record< string, string > = {
	chatbot: __( 'AI Chatbot', 'flareo' ),
	assistant: __( 'AI Admin Assistant', 'flareo' ),
};
const USES: Record< string, string > = {
	answers: __( 'answers', 'flareo' ),
	search: __( 'search index', 'flareo' ),
};
/** Where a feature picks its provider. The Assistant's page arrives in 1.2. */
const featureUrl = ( u: ProviderUse ): string | null => ( u.feature === 'chatbot' ? `${ chatbotUrl() }#agent` : null );
const featureName = ( u: ProviderUse ) => FEATURES[ u.feature ] ?? u.feature;

/** A base URL's host, lowercased ('' when it has none), like Settings::host() on the server. */
const hostOf = ( url = '' ) => {
	try {
		return new URL( url.trim() ).hostname.toLowerCase();
	} catch {
		return '';
	}
};

export function ProvidersScreen() {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ toast, setToast ] = useState( '' );
	// First paint uses the copy printed into the page (preloaded), so this resolves without a request.
	useEffect( () => {
		get< { providers: ProviderInfo[] } >( '/admin/providers' )
			.then( ( r ) => setList( Array.isArray( r?.providers ) ? r.providers : [] ) )
			.catch( ( e ) => setError( errorText( e ) ) );
	}, [ attempt ] );
	const replace = ( item: ProviderInfo ) => setList( ( l ) => ( l ?? [] ).map( ( p ) => ( p.id === item.id ? item : p ) ) );

	return (
		<Shell>
			<div className="plugin__body">
				<AppNotices />
				<div className="columns">
					<div className="columns__main">
						<section className="card card--flush" aria-labelledby="flareo-providers-title">
							<div className="card__header">
								<header className="page-header">
									<h2 className="page-header__title" id="flareo-providers-title">
										{ __( 'AI API Provider', 'flareo' ) }
									</h2>
									<p className="page-header__lead">{ __( 'Your AI keys, in one place. Each feature picks one of these providers and its own model; the keys stay on this site, encrypted.', 'flareo' ) }</p>
								</header>
							</div>
							<div className="card__body card__body--sections">
								{ error ? (
									<LoadError
										message={ /* translators: %s: error message. */ sprintf( __( 'The providers did not load: %s', 'flareo' ), error ) }
										onRetry={ () => {
											setError( '' );
											setAttempt( ( n ) => n + 1 );
										} }
									/>
								) : ! list ? (
									<SkeletonRows label={ __( 'Loading providers', 'flareo' ) } />
								) : (
									<Sections>
										{ list.map( ( p ) => (
											<ProviderSection key={ p.id } info={ p } onSaved={ ( item, text ) => {
												replace( item );
												setToast( text );
											} } />
										) ) }
									</Sections>
								) }
							</div>
						</section>
						<PluginCard onSaved={ setToast } />
					</div>
					<aside className="columns__aside" aria-label={ __( 'Flareo AI', 'flareo' ) }>
						<MakerCard />
					</aside>
				</div>
			</div>
			{ toast && <Toast text={ toast } onDone={ () => setToast( '' ) } /> }
		</Shell>
	);
}

/* ------------------------------------------------------------- one provider */

function ProviderSection( { info, onSaved }: { info: ProviderInfo; onSaved: ( item: ProviderInfo, text: string ) => void } ) {
	const id = info.id;
	const label = PROVIDER_LABELS[ id ] ?? info.label;
	const status: KeyStatus = info.key ?? { set: false, source: 'none', last4: '' };
	const saved: Connection = { ...NO_CONNECTION, ...info.connection };
	const [ key, setKey ] = useState( '' );
	const [ conn, setConn ] = useState< Connection >( saved );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ blocked, setBlocked ] = useState< ProviderUse[] | null >( null );
	const [ confirming, setConfirming ] = useState( false );
	// A new answer from the server (after a save) is the new baseline.
	useEffect( () => setConn( { ...NO_CONNECTION, ...info.connection } ), [ info ] );

	const connChanged = id === 'compatible' && ( Object.keys( NO_CONNECTION ) as ( keyof Connection )[] ).some( ( f ) => ( conn[ f ] ?? '' ) !== ( saved[ f ] ?? '' ) );
	const dirty = key.trim() !== '' || connChanged;
	const ready = info.configured ?? info.ready ?? status.set;
	const preset = info.presets?.find( ( x ) => x.id === conn.preset );
	const needsKey = id !== 'compatible' || preset?.needs_key !== false;
	const uses = info.used_by ?? [];
	// D8: "add a key, test it" works before any feature picks a model. Test sends a model from the loaded list (first by
	// default, else the one last tested); the server saves it as the provider's test model. Azure tests its deployment.
	const testable = id === 'compatible' && conn.preset !== 'azure' ? info.models ?? [] : [];
	const [ testModel, setTestModel ] = useState( '' );
	const pickedModel = [ testModel, saved.test_model ?? '' ].find( ( m ) => m && testable.some( ( x ) => x.id === m ) ) ?? testable[ 0 ]?.id ?? '';

	const save = async ( body: Record< string, unknown >, text: string ): Promise< boolean > => {
		setBusy( true );
		setError( '' );
		setBlocked( null );
		try {
			const item = await post< ProviderInfo >( `/admin/providers/${ id }`, body );
			setKey( '' );
			onSaved( item, text );
			return true;
		} catch ( e ) {
			const err = e as ApiError & { data?: { used_by?: ProviderUse[] } };
			if ( err?.code === 'provider_in_use' ) setBlocked( err.data?.used_by ?? uses.filter( ( u ) => u.on ) );
			else setError( errorText( e ) );
			return false;
		} finally {
			setBusy( false );
		}
	};
	const submit = () => {
		const body: Record< string, unknown > = {};
		if ( key.trim() ) body.key = key.trim();
		// The connection fields only: the test model is saved by Test (D8).
		if ( connChanged ) for ( const f of Object.keys( NO_CONNECTION ) as ( keyof Connection )[] ) body[ f ] = conn[ f ];
		/* translators: %s: provider name. */
		void save( body, sprintf( __( '%s saved.', 'flareo' ), label ) );
	};
	const remove = () => {
		const on = uses.filter( ( u ) => u.on );
		if ( on.length ) {
			setBlocked( on );
			return;
		}
		setConfirming( true );
	};

	return (
		<div className="stack provider" data-provider={ id }>
			<div className="provider__head">
				<h3 className="card__section-title" id={ `flareo-provider-${ id }` }>
					{ label }
				</h3>
				{ status.source === 'unreadable' ? (
					<span className="badge badge--danger">{ __( 'Key unreadable', 'flareo' ) }</span>
				) : ready ? (
					<span className="badge badge--success">{ __( 'Set up', 'flareo' ) }</span>
				) : (
					<span className="badge">{ __( 'Not set up', 'flareo' ) }</span>
				) }
			</div>
			<div className="settings">
				{ id === 'compatible' && <ConnectionRows info={ info } conn={ conn } setConn={ setConn } /> }
				<KeyRow id={ id } status={ status } value={ key } onChange={ setKey } needsKey={ needsKey } hostChange={ id === 'compatible' && hostOf( conn.base_url ) !== hostOf( saved.base_url ) } onRemove={ remove } busy={ busy } />
				<Row label={ __( 'Used by', 'flareo' ) }>
					<UsedBy uses={ uses } />
				</Row>
				{ testable.length > 0 && (
					<Row label={ __( 'Model to test with', 'flareo' ) } htmlFor="flareo-test-model" hint={ __( 'Only for Test connection. Each feature picks its own model.', 'flareo' ) }>
						<select id="flareo-test-model" className="field__select field__input--wide" value={ pickedModel } onChange={ ( e ) => setTestModel( e.target.value ) }>
							{ testable.map( ( m ) => (
								<option key={ m.id } value={ m.id }>
									{ m.label || m.id }
								</option>
							) ) }
						</select>
					</Row>
				) }
				<Row label="">
					<div className="setting__inline">
						<button type="button" className="button button--primary" disabled={ ! dirty || busy } onClick={ submit } aria-describedby={ `flareo-provider-${ id }` }>
							{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save', 'flareo' ) }
						</button>
						{ dirty && ! busy && (
							<button
								type="button"
								className="button"
								onClick={ () => {
									setKey( '' );
									setConn( saved );
									setError( '' );
								} }
							>
								{ __( 'Discard', 'flareo' ) }
							</button>
						) }
						{ id === 'compatible' && <LoadModels info={ info } dirty={ dirty } azure={ conn.preset === 'azure' } onLoaded={ ( models ) => onSaved( { ...info, models }, sprintf( /* translators: %s: number of models. */ __( '%s models loaded.', 'flareo' ), String( models.length ) ) ) } /> }
						<TestButton id={ id } dirty={ dirty } model={ pickedModel } needsModel={ id === 'compatible' && conn.preset !== 'azure' && !! saved.base_url && ! pickedModel && ! saved.test_model } />
					</div>
					<div role="status" aria-live="polite">
						{ error && <Notice kind="danger">{ error }</Notice> }
						{ blocked && <InUse label={ label } uses={ blocked } /> }
					</div>
				</Row>
			</div>
			{ confirming && (
				<RemoveKeyDialog
					label={ label }
					uses={ uses }
					busy={ busy }
					onClose={ () => setConfirming( false ) }
					onConfirm={ async () => {
						/* translators: %s: provider name. */
						await save( { key: '', confirm: uses.length > 0 }, sprintf( __( 'The saved %s key was removed.', 'flareo' ), label ) );
						setConfirming( false );
					} }
				/>
			) }
		</div>
	);
}

/** "Used by": each feature that points at this provider, linked to where it picks it; an off one is greyed. */
function UsedBy( { uses }: { uses: ProviderUse[] } ) {
	if ( ! uses.length ) return <p className="setting__note">{ __( 'Not used by any feature yet.', 'flareo' ) }</p>;
	return (
		<ul className="used-by">
			{ uses.map( ( u, i ) => {
				const url = featureUrl( u );
				return (
					<li key={ i } className={ u.on ? 'used-by__item' : 'used-by__item used-by__item--off' }>
						{ url && u.on ? <a href={ url }>{ featureName( u ) }</a> : <span>{ featureName( u ) }</span> }
						<span className="used-by__meta">
							{ ' · ' }
							{ USES[ u.use ] ?? u.use }
							{ u.model ? ` · ${ u.model }` : '' }
						</span>
						{ ! u.on && <span className="badge">{ __( 'turned off', 'flareo' ) }</span> }
					</li>
				);
			} ) }
		</ul>
	);
}

/** 409 provider_in_use: what uses it, with a link to change each one first. */
function InUse( { label, uses }: { label: string; uses: ProviderUse[] } ) {
	return (
		<Notice kind="warning">
			{ /* translators: %s: provider name. */ sprintf( __( 'The %s key can\'t be removed while a feature that is on uses it. Choose another provider there first:', 'flareo' ), label ) }
			<ul className="used-by used-by--notice">
				{ uses.map( ( u, i ) => {
					const url = featureUrl( u );
					return (
						<li key={ i }>
							{ url ? <a href={ url }>{ featureName( u ) }</a> : featureName( u ) } · { USES[ u.use ] ?? u.use }
						</li>
					);
				} ) }
			</ul>
		</Notice>
	);
}

function RemoveKeyDialog( { label, uses, busy, onClose, onConfirm }: { label: string; uses: ProviderUse[]; busy: boolean; onClose: () => void; onConfirm: () => void } ) {
	return (
		<Modal
			/* translators: %s: provider name. */
			title={ sprintf( __( 'Remove the saved %s key?', 'flareo' ), label ) }
			onClose={ onClose }
			footer={
				<>
					<button type="button" className="button" onClick={ onClose } disabled={ busy }>
						{ __( 'Cancel', 'flareo' ) }
					</button>
					<button type="button" className="button button--danger" onClick={ onConfirm } disabled={ busy }>
						{ busy ? __( 'Removing…', 'flareo' ) : __( 'Remove key', 'flareo' ) }
					</button>
				</>
			}
		>
			<p>{ __( 'The key is deleted from this site. A key in wp-config.php or WordPress Connectors is not affected.', 'flareo' ) }</p>
			{ uses.length > 0 && (
				<Notice kind="warning">
					{ __( 'Turned-off features use this provider. Their provider choice will be cleared, so pick one again when you turn them back on:', 'flareo' ) }
					<ul className="used-by used-by--notice">
						{ uses.map( ( u, i ) => (
							<li key={ i }>
								{ featureName( u ) } · { USES[ u.use ] ?? u.use }
							</li>
						) ) }
					</ul>
				</Notice>
			) }
		</Modal>
	);
}

/** The OpenAI-compatible connection: preset, base URL; Azure: deployment and API version. No model: that's the feature's. */
function ConnectionRows( { info, conn, setConn }: { info: ProviderInfo; conn: Connection; setConn: ( c: Connection ) => void } ) {
	const presets = info.presets ?? [];
	const preset = presets.find( ( x ) => x.id === conn.preset );
	const azure = conn.preset === 'azure';
	const change = ( patch: Partial< Connection > ) => setConn( { ...conn, ...patch } );
	return (
		<>
			<Row label={ __( 'Service', 'flareo' ) } htmlFor="flareo-preset" hint={ __( 'Any service with an OpenAI-style chat API. A preset fills in its address.', 'flareo' ) }>
				<select
					id="flareo-preset"
					className="field__select field__input--wide"
					value={ conn.preset }
					onChange={ ( e ) => {
						const p = presets.find( ( x ) => x.id === e.target.value );
						change( { preset: e.target.value, base_url: p ? p.base_url : conn.base_url } );
					} }
				>
					<option value="">{ __( 'Choose a service…', 'flareo' ) }</option>
					{ presets.map( ( p ) => (
						<option key={ p.id } value={ p.id }>
							{ p.label }
						</option>
					) ) }
				</select>
			</Row>
			<Row label={ __( 'Base URL', 'flareo' ) } htmlFor="flareo-base-url" hint={ azure ? __( 'Your Azure resource, for example https://NAME.openai.azure.com', 'flareo' ) : __( 'https only; http only for a server on this machine (Ollama, LM Studio).', 'flareo' ) }>
				<input id="flareo-base-url" className="field__input field__input--wide" type="url" inputMode="url" spellCheck={ false } placeholder="https://" value={ conn.base_url } onChange={ ( e ) => change( { base_url: e.target.value.trim() } ) } />
			</Row>
			{ azure && (
				<>
					<Row label={ __( 'Deployment', 'flareo' ) } htmlFor="flareo-deployment" hint={ __( 'The deployment name in Azure AI Foundry. Azure lists no models, so type it.', 'flareo' ) }>
						<input id="flareo-deployment" className="field__input" type="text" spellCheck={ false } value={ conn.deployment ?? '' } onChange={ ( e ) => change( { deployment: e.target.value.trim() } ) } />
					</Row>
					<Row label={ __( 'API version', 'flareo' ) } htmlFor="flareo-api-version">
						<input id="flareo-api-version" className="field__input" type="text" spellCheck={ false } placeholder="2024-10-21" value={ conn.api_version ?? '' } onChange={ ( e ) => change( { api_version: e.target.value.trim() } ) } />
					</Row>
				</>
			) }
			{ /* Custom is keyless in models.json (it may be local), but it can be any host: no "your own server" claim. */ }
			{ preset && ! preset.needs_key && 'custom' !== preset.id && <Notice kind="info">{ __( 'This service runs on your own server and needs no key.', 'flareo' ) }</Notice> }
		</>
	);
}

/** The key, by where it comes from (rest-v1 §2 "Key state"; precedence: wp-config.php, then Flareo, then Connectors). */
function KeyRow( { id, status, value, onChange, needsKey, hostChange, onRemove, busy }: { id: ProviderId; status: KeyStatus; value: string; onChange: ( v: string ) => void; needsKey: boolean; hostChange: boolean; onRemove: () => void; busy: boolean } ) {
	const field = `flareo-key-${ id }`;
	if ( status.source === 'constant' ) {
		return (
			<Row label={ __( 'API key', 'flareo' ) }>
				<p className="setting__note">
					<span className="badge badge--success">{ __( 'wp-config.php', 'flareo' ) }</span> { /* translators: 1: constant name, 2: the key's last 4 characters. */ sprintf( __( 'Set by %1$s (…%2$s). It wins over any other key.', 'flareo' ), CONSTANTS[ id ], status.last4 ) }
				</p>
				{ id === 'compatible' && <HostPin status={ status } /> }
			</Row>
		);
	}
	return (
		<Row
			label={ __( 'API key', 'flareo' ) }
			htmlFor={ field }
			hint={ status.source === 'connectors' ? __( 'Optional. A key pasted here is used instead of the one from Connectors. Stored encrypted, never shown again.', 'flareo' ) : needsKey ? __( 'Stored encrypted. It is never shown again or sent to the browser.', 'flareo' ) : __( 'Optional for this service.', 'flareo' ) }
		>
			{ status.source === 'connectors' && (
				<p className="setting__note" data-key-source="connectors">
					<span className="badge badge--success">{ __( 'Connectors', 'flareo' ) }</span> { /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Using the key from WordPress Connectors (…%s). Flareo does not store it.', 'flareo' ), status.last4 ) }
				</p>
			) }
			{ status.source === 'unreadable' && <Notice kind="warning">{ __( 'The saved key can\'t be read (the site\'s security keys changed). Paste it again.', 'flareo' ) }</Notice> }
			<div className="setting__inline">
				<input
					id={ field }
					className="field__input field__input--wide"
					type="password"
					autoComplete="off"
					spellCheck={ false }
					placeholder={ status.source === 'settings' && status.set ? /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Saved (…%s). Type to replace.', 'flareo' ), status.last4 ) : status.source === 'connectors' ? __( 'Paste a key to use instead', 'flareo' ) : __( 'Paste the key', 'flareo' ) }
					value={ value }
					onChange={ ( e ) => onChange( e.target.value ) }
				/>
				{ status.source === 'settings' && status.set && (
					<button type="button" className="button button--link" onClick={ onRemove } disabled={ busy }>
						{ __( 'Remove saved key', 'flareo' ) }
					</button>
				) }
			</div>
			{ id === 'compatible' && hostChange && status.source === 'settings' && status.set && ! value && (
				<Notice kind="warning">{ __( 'Saving the new base URL removes the saved key, so it is never sent to a different service. Paste the key for the new address.', 'flareo' ) }</Notice>
			) }
			<p className="setting__note">
				{ id === 'compatible'
					? /* translators: 1: key constant, 2: host constant. */ sprintf( __( 'Or define %1$s in wp-config.php, and %2$s with the service\'s host name so the key only ever goes there.', 'flareo' ), CONSTANTS[ id ], COMPATIBLE_HOST )
					: /* translators: %s: constant name. */ sprintf( __( 'Or define %s in wp-config.php.', 'flareo' ), CONSTANTS[ id ] ) }
			</p>
		</Row>
	);
}

/** D13 (audit M1): where the wp-config key for the compatible profile goes. Unpinned: a warning naming the host. */
function HostPin( { status }: { status: KeyStatus } ) {
	const host = status.host || __( 'no address yet', 'flareo' );
	if ( status.host_pinned ) {
		return <p className="setting__note">{ /* translators: 1: host name, 2: constant name. */ sprintf( __( 'Sent only to %1$s, as %2$s requires.', 'flareo' ), host, COMPATIBLE_HOST ) }</p>;
	}
	if ( status.host_pinned === false ) {
		return (
			<Notice kind="warning">
				{ /* translators: 1: host name, 2: constant name. */ sprintf( __( 'This key goes to %1$s, the base URL saved here, and would follow it if the address changed. Define %2$s in wp-config.php to lock the key to that host.', 'flareo' ), host, COMPATIBLE_HOST ) }
			</Notice>
		);
	}
	return null;
}

const TEST_CODES: Record< string, string > = {
	no_key: __( 'There is no API key for this provider yet.', 'flareo' ),
	no_base_url: __( 'Fill in the base URL first.', 'flareo' ),
	needs_model: __( 'Load models, then pick one to test with.', 'flareo' ),
	// Since the D8 fix only Azure answers this: its deployment stands in for the model.
	not_configured: __( 'Fill in the Azure deployment and API version first.', 'flareo' ),
};

/**
 * One tiny request (≤ 16 tokens) with the saved key. OpenAI-compatible sends the model picked to test with (no feature
 * has to use the provider yet, D8); the built-ins test their default model. Unsaved changes must be saved first.
 */
function TestButton( { id, dirty, model, needsModel }: { id: ProviderId; dirty: boolean; model: string; needsModel: boolean } ) {
	const [ state, setState ] = useState< { busy: boolean; result: ProviderTest | null; error: string } >( { busy: false, result: null, error: '' } );
	const run = async () => {
		setState( { busy: true, result: null, error: '' } );
		try {
			setState( { busy: false, result: await post< ProviderTest >( `/admin/providers/${ id }/test`, id === 'compatible' && model ? { model } : undefined ), error: '' } );
		} catch ( e ) {
			setState( { busy: false, result: null, error: errorText( e ) } );
		}
	};
	const r = state.result;
	return (
		<>
			<button type="button" className="button" disabled={ state.busy || dirty } onClick={ run } title={ __( 'Sends one very short question with the saved settings. It costs a fraction of a cent.', 'flareo' ) }>
				{ state.busy ? __( 'Testing…', 'flareo' ) : __( 'Test connection', 'flareo' ) }
			</button>
			{ state.busy && <Spinner /> }
			{ dirty && <span className="setting__note">{ __( 'Save your changes first.', 'flareo' ) }</span> }
			{ needsModel && ! dirty && ! r && <span className="badge">{ __( 'Load models to test', 'flareo' ) }</span> }
			<span className="provider__result" role="status">
				{ r && r.ok && <Notice kind="success">{ /* translators: %s: milliseconds. */ sprintf( __( 'Connected. The provider answered in %s ms.', 'flareo' ), String( r.latency_ms ) ) }</Notice> }
				{ r && ! r.ok && (
					<Notice kind="danger">
						{ TEST_CODES[ r.code ] ?? ( r.code === 'bad_model' ? r.message : /* translators: 1: error code, 2: message. */ sprintf( __( 'The provider refused: %1$s %2$s', 'flareo' ), r.code, r.message ) ) }
					</Notice>
				) }
				{ state.error && <Notice kind="danger">{ state.error }</Notice> }
			</span>
		</>
	);
}

/** OpenAI-compatible: the service's model list, for the features' pickers. Azure lists none. */
function LoadModels( { info, dirty, azure, onLoaded }: { info: ProviderInfo; dirty: boolean; azure: boolean; onLoaded: ( models: ProviderModel[] ) => void } ) {
	const [ state, setState ] = useState( { busy: false, error: '' } );
	if ( azure ) return null;
	const run = async () => {
		setState( { busy: true, error: '' } );
		try {
			const r = await post< { models: ProviderModel[] } >( '/admin/providers/compatible/models/refresh' );
			setState( { busy: false, error: '' } );
			onLoaded( Array.isArray( r?.models ) ? r.models : [] );
		} catch ( e ) {
			setState( { busy: false, error: errorText( e ) } );
		}
	};
	const count = info.models?.length ?? 0;
	return (
		<>
			<button type="button" className="button" disabled={ state.busy || dirty || ! info.connection?.base_url } onClick={ run }>
				{ state.busy ? __( 'Loading…', 'flareo' ) : __( 'Load models', 'flareo' ) }
			</button>
			{ count > 0 && ! state.error && (
				<span className="setting__note" title={ info.models?.map( ( m ) => `${ m.id } (${ priceNote( m ) })` ).join( '\n' ) }>
					{ /* translators: %s: number of models. */ sprintf( __( '%s models loaded. Each feature picks its own.', 'flareo' ), String( count ) ) }
				</span>
			) }
			{ state.error && <Notice kind="warning">{ state.error }</Notice> }
		</>
	);
}

/* ------------------------------------------------- budget and plugin data */

/** The site's monthly budget (every feature that calls a provider) and Plugin data, saved to /admin/plugin (Core). */
function PluginCard( { onSaved }: { onSaved: ( text: string ) => void } ) {
	const [ data, setData ] = useState< PluginData | null >( null );
	const [ draft, setDraft ] = useState< Partial< Pick< PluginData, 'budget_month_usd' | 'delete_on_uninstall' > > >( {} );
	const [ error, setError ] = useState( '' );
	const [ loadError, setLoadError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		get< PluginData >( '/admin/plugin' ).then( setData, ( e ) => setLoadError( errorText( e ) ) );
	}, [ attempt ] );
	const v = data ? { ...data, ...draft } : null;
	const dirty = Object.keys( draft ).length > 0;
	const save = async () => {
		setBusy( true );
		setError( '' );
		try {
			setData( await post< PluginData >( '/admin/plugin', draft ) );
			setDraft( {} );
			onSaved( __( 'Changes saved.', 'flareo' ) );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	return (
		<section className="card card--flush" aria-labelledby="flareo-plugin-title">
			<div className="card__header">
				<h2 className="card__title" id="flareo-plugin-title">
					{ __( 'Budget and plugin data', 'flareo' ) }
				</h2>
			</div>
			<div className="card__body card__body--sections">
				{ loadError ? (
					<LoadError
						message={ loadError }
						onRetry={ () => {
							setLoadError( '' );
							setAttempt( ( n ) => n + 1 );
						} }
					/>
				) : ! v ? (
					<SkeletonRows rows={ 3 } label={ __( 'Loading', 'flareo' ) } />
				) : (
					<Sections>
						<div className="stack">
							<h3 className="card__section-title">{ __( 'Monthly budget', 'flareo' ) }</h3>
							<div className="settings">
								<Row
									label={ __( 'Budget', 'flareo' ) }
									htmlFor="flareo-budget"
									hint={ __( 'For every Flareo AI feature that calls your provider. When this month\'s estimate reaches it, AI answers stop until the 1st (UTC); visitors can still email the team. 0 = no cap. Apps connected over MCP run on their own subscription and never count here.', 'flareo' ) }
								>
									<div className="setting__inline">
										<span aria-hidden="true">$</span>
										<input
											id="flareo-budget"
											className="field__input field__input--narrow"
											type="number"
											inputMode="decimal"
											min={ 0 }
											step={ 1 }
											value={ v.budget_month_usd }
											onChange={ ( e ) => setDraft( ( d ) => ( { ...d, budget_month_usd: Math.max( 0, Number( e.target.value ) || 0 ) } ) ) }
											aria-describedby="flareo-budget-state"
										/>
										<span className="setting__note">{ __( 'USD per month', 'flareo' ) }</span>
									</div>
									<BudgetMeter budget={ v.budget_month_usd } spent={ v.spent_month_usd } />
								</Row>
							</div>
						</div>
						<div className="stack">
							<h3 className="card__section-title">{ __( 'Plugin data', 'flareo' ) }</h3>
							<div className="settings">
								<Row label={ __( 'On delete', 'flareo' ) }>
									<Toggle
										label={ __( 'Delete all Flareo AI data when the plugin is deleted', 'flareo' ) }
										hint={ __( 'Chats, knowledge entries, settings and connected apps, for every feature, on or off. This cannot be undone. Off: they stay for a reinstall. API keys are always deleted', 'flareo' ) }
										checked={ v.delete_on_uninstall }
										onChange={ ( on ) => setDraft( ( d ) => ( { ...d, delete_on_uninstall: on } ) ) }
									/>
								</Row>
							</div>
						</div>
						<div className="setting__inline">
							<button type="button" className="button button--primary" disabled={ ! dirty || busy } onClick={ () => void save() }>
								{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save changes', 'flareo' ) }
							</button>
							{ dirty && ! busy && (
								<button type="button" className="button" onClick={ () => setDraft( {} ) }>
									{ __( 'Discard', 'flareo' ) }
								</button>
							) }
							{ error && <Notice kind="danger">{ error }</Notice> }
						</div>
					</Sections>
				) }
			</div>
		</section>
	);
}
