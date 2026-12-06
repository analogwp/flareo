/**
 * 1.1 (D8, D10, D12; D19: now Connections → API Providers): the provider keys, Core and always on. Every provider's key and connection in one
 * place: the key by where it comes from (wp-config.php, saved here, WordPress Connectors), the OpenAI-compatible
 * connection, "Used by" (which features point at it), Test and Load models (admin clicks only, §9a row 7: nothing
 * here calls a provider by itself). Below: the site's monthly budget and Plugin data (delete on uninstall).
 * Saves go to /admin/providers/{id} and /admin/plugin (Core), never /admin/settings (the chatbot module's).
 */
import { useEffect, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chatbotUrl, errorText, get, post, type ApiError } from './api';
import { PROVIDER_LABELS, priceNote } from './Providers';
import { BudgetMeter } from './Usage';
import { Select, modelOptions } from './Select';
import type { CompatibleProfile, KeyStatus, PluginData, ProviderId, ProviderInfo, ProviderModel, ProviderTest, ProviderUse } from './types';
import { Icon, LoadError, MakerCard, Modal, Notice, Row, SkeletonRows, showToast, Spinner } from './ui';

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

/** D27: set up = a feature could pick it (Providers::pickable), or its key needs pasting again, or compatible has a saved address. */
const isSetUp = ( p: ProviderInfo ) => p.key?.source === 'unreadable' || !! ( p.configured ?? p.ready ?? p.key?.set ) || ( p.id === 'compatible' && !! p.connection?.base_url );
const labelOf = ( p: ProviderInfo ) => PROVIDER_LABELS[ p.id ] ?? p.label;

/** "5 mins ago" (like human_time_diff), from the server's ISO time. */
const ago = ( iso: string ) => {
	const s = Math.max( 0, ( Date.now() - Date.parse( iso ) ) / 1000 );
	if ( ! Number.isFinite( s ) || s < 60 ) return __( 'just now', 'flareo' );
	const [ n, unit ] = s < 3600 ? [ s / 60, 'm' ] : s < 86400 ? [ s / 3600, 'h' ] : [ s / 86400, 'd' ];
	const k = Math.round( n );
	/* translators: %s: a number. */
	return sprintf( unit === 'm' ? _n( '%s min ago', '%s mins ago', k, 'flareo' ) : unit === 'h' ? _n( '%s hour ago', '%s hours ago', k, 'flareo' ) : _n( '%s day ago', '%s days ago', k, 'flareo' ), String( k ) );
};

/** D27: the row's status badge (SMM 18 §13). */
function StatusBadge( { info }: { info: ProviderInfo } ) {
	const t = info.test;
	const [ kind, text ] =
		info.key?.source === 'unreadable'
			? [ ' badge--danger', __( 'Key unreadable', 'flareo' ) ]
			: ! t
			? [ '', __( 'Saved · not tested', 'flareo' ) ]
			: t.ok
			? /* translators: %s: how long ago, e.g. "5 mins ago". */ [ ' badge--success', sprintf( __( 'Connected · tested %s', 'flareo' ), ago( t.at ) ) ]
			: [ ' badge--danger', __( 'Test failed', 'flareo' ) ];
	return <span className={ `badge${ kind }` }>{ text }</span>;
}

/** D19 + D27: Connections → API Providers. Set-up providers are rows that open one at a time; "Add provider" offers the rest. */
export function ProvidersPanel( { setToast }: { setToast: ( t: string ) => void } ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const q = new URLSearchParams( window.location.search );
	const [ open, setOpen ] = useState< ProviderId | null >( null );
	const [ adding, setAdding ] = useState< ProviderId | null >( null );
	const [ picking, setPicking ] = useState( q.get( 'add' ) === '1' );
	const [ savedNote, setSavedNote ] = useState< ProviderId | null >( null );
	const [ ask, setAsk ] = useState< { label: string; go: () => void } | null >( null );
	const [ focus, setFocus ] = useState< string | null >( null );
	const dirty = useRef( false );
	// First paint uses the copy printed into the page (preloaded), so this resolves without a request.
	useEffect( () => {
		get< { providers: ProviderInfo[] } >( '/admin/providers' )
			.then( ( r ) => {
				const l = Array.isArray( r?.providers ) ? r.providers : [];
				setList( l );
				// Deep link ?provider=<id>: that row open, or its new card when it isn't set up yet.
				const want = l.find( ( p ) => p.id === q.get( 'provider' ) );
				if ( want ) ( isSetUp( want ) ? setOpen : setAdding )( want.id );
			} )
			.catch( ( e ) => setError( errorText( e ) ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ attempt ] );
	useEffect( () => {
		if ( ! focus ) return;
		document.getElementById( focus )?.focus();
		setFocus( null );
	}, [ focus, list, open, adding, picking ] );
	const replace = ( item: ProviderInfo ) => setList( ( l ) => ( l ?? [] ).map( ( p ) => ( p.id === item.id ? { ...p, ...item } : p ) ) );
	const current = list?.find( ( p ) => p.id === ( adding ?? open ) );
	/** Unsaved edits in the open card: ask first (SMM §13), then go. */
	const guard = ( go: () => void ) => {
		if ( dirty.current && current ) setAsk( { label: labelOf( current ), go } );
		else go();
	};
	const leave = () => {
		dirty.current = false;
		setSavedNote( null );
	};
	const rows = ( list ?? [] ).filter( isSetUp ).sort( ( a, b ) => labelOf( a ).localeCompare( labelOf( b ) ) );
	const free = ( list ?? [] ).filter( ( p ) => ! isSetUp( p ) && p.id !== adding );
	const section = ( p: ProviderInfo, isNew = false ) => (
		<ProviderSection
			key={ p.id }
			info={ p }
			isNew={ isNew }
			savedNote={ savedNote === p.id }
			onDirty={ ( d ) => ( dirty.current = d ) }
			onCancel={ () =>
				guard( () => {
					leave();
					setAdding( null );
					setPicking( true );
					setFocus( 'flareo-add-provider' );
				} )
			}
			onSaved={ ( item, text ) => {
				replace( item );
				setToast( text );
				dirty.current = false;
				const now = { ...p, ...item };
				if ( isNew && isSetUp( now ) ) {
					setAdding( null );
					setOpen( p.id );
				}
				if ( isSetUp( now ) ) setSavedNote( p.id );
				else if ( ! isNew ) {
					// Its key was removed: the row goes, and the provider is back in the Add list.
					setOpen( null );
					setSavedNote( null );
				}
			} }
			onTested={ ( r ) => {
				replace( { ...p, test: { ok: r.ok, at: new Date().toISOString(), code: r.code } } );
				setSavedNote( null );
				if ( r.ok && ! isNew ) {
					// After Save + a passing Test the card closes to its row, focus on the row (SMM §13).
					setOpen( null );
					showToast( {
						/* translators: %s: provider name. */
						text: sprintf( __( '%s is connected.', 'flareo' ), labelOf( p ) ),
						/* translators: %s: seconds, e.g. 0.8. */
						detail: sprintf( __( 'Answered in %s s.', 'flareo' ), ( r.latency_ms / 1000 ).toLocaleString( undefined, { maximumFractionDigits: 1 } ) ),
					} );
					setFocus( `flareo-prow-${ p.id }` );
				}
			} }
		/>
	);

	return (
		<div className="columns">
			<div className="columns__main">
				<header className="page-header">
					<h2 className="page-header__title" id="flareo-providers-title">
						{ __( 'API Providers', 'flareo' ) }
					</h2>
					<p className="page-header__lead">{ __( 'Your AI keys, in one place. Each feature picks one of these providers and its own model; the keys stay on this site, encrypted.', 'flareo' ) }</p>
				</header>
				<section className="card providers__list" aria-labelledby="flareo-providers-title">
					{ error ? (
						<div className="providers__pad">
							<LoadError
								message={ /* translators: %s: error message. */ sprintf( __( 'The providers did not load: %s', 'flareo' ), error ) }
								onRetry={ () => {
									setError( '' );
									setAttempt( ( n ) => n + 1 );
								} }
							/>
						</div>
					) : ! list ? (
						<div className="providers__pad">
							<SkeletonRows label={ __( 'Loading providers', 'flareo' ) } />
						</div>
					) : (
						<>
							{ adding && current && <div className="prow prow--open">{ section( current, true ) }</div> }
							{ rows.map( ( p ) => {
								const isOpen = open === p.id;
								const id = `flareo-prow-${ p.id }`;
								const preset = p.id === 'compatible' ? p.presets?.find( ( x ) => x.id === p.connection?.preset )?.label : '';
								const source = p.key?.source === 'constant' ? __( 'from wp-config.php', 'flareo' ) : p.key?.source === 'connectors' ? __( 'from Connectors', 'flareo' ) : '';
								const users = [ ...new Set( ( p.used_by ?? [] ).map( featureName ) ) ];
								return (
									<div key={ p.id } className={ `prow${ isOpen ? ' prow--open' : '' }` } data-row={ p.id }>
										<button
											type="button"
											id={ id }
											className="prow__btn"
											aria-expanded={ isOpen }
											aria-controls={ isOpen ? `${ id }-region` : undefined }
											aria-labelledby={ `${ id }-title` }
											aria-describedby={ `${ id }-meta` }
											onClick={ () =>
												guard( () => {
													leave();
													setAdding( null );
													setOpen( isOpen ? null : p.id );
													setFocus( id );
												} )
											}
										>
											<span className="prow__title" id={ `${ id }-title` }>
												{ labelOf( p ) }
												{ preset && <span className="prow__preset">· { preset }</span> }
												<StatusBadge info={ p } />
											</span>
											<span className="prow__meta" id={ `${ id }-meta` }>
												{ source && (
													<>
														<span>{ source }</span>
														<span aria-hidden="true">·</span>
													</>
												) }
												{ users.length ? (
													<>
														<span>{ __( 'Used by:', 'flareo' ) }</span>
														{ users.map( ( u ) => (
															<span key={ u } className="prow__chip">
																{ u }
															</span>
														) ) }
													</>
												) : (
													<span>{ __( 'Not used yet', 'flareo' ) }</span>
												) }
											</span>
											<span className="prow__chev">
												<Icon name="chevron-down" size="md" />
											</span>
										</button>
										{ isOpen && (
											<div className="prow__region" role="region" id={ `${ id }-region` } aria-labelledby={ id }>
												{ section( p ) }
											</div>
										) }
									</div>
								);
							} ) }
							{ ! rows.length && ! adding && ! picking ? (
								<div className="empty-state">
									<span className="empty-state__icon" aria-hidden="true">
										<Icon name="key" size="md" />
									</span>
									<h3 className="empty-state__title">{ __( 'No AI provider yet', 'flareo' ) }</h3>
									<p className="empty-state__description">{ __( 'Add one for the AI Chatbot. MCP Server doesn\'t need one: it runs on your own AI app.', 'flareo' ) }</p>
									<div className="empty-state__actions">
										<button
											type="button"
											className="button button--primary"
											onClick={ () => {
												setPicking( true );
												setFocus( 'flareo-add-provider' );
											} }
										>
											<Icon name="plus" />
											{ __( 'Add provider', 'flareo' ) }
										</button>
									</div>
								</div>
							) : (
								! adding &&
								free.length > 0 && (
									<div className="providers__add">
										{ picking ? (
											<>
												<label className="setting__label" htmlFor="flareo-add-provider">
													{ __( 'Add provider', 'flareo' ) }
												</label>
												<div className="setting__inline">
													<Select
														id="flareo-add-provider"
														width="wide"
														label={ __( 'Add provider', 'flareo' ) }
														placeholder={ __( 'Choose a provider', 'flareo' ) }
														value=""
														options={ free.map( ( p ) => ( { value: p.id, label: labelOf( p ), id: p.id === 'compatible' ? __( 'OpenRouter, Azure, Ollama and others', 'flareo' ) : undefined } ) ) }
														onChange={ ( v ) =>
															guard( () => {
																leave();
																setOpen( null );
																setPicking( false );
																setAdding( v as ProviderId );
																setFocus( `flareo-provider-${ v }` );
															} )
														}
													/>
													<button
														type="button"
														className="button"
														onClick={ () => {
															setPicking( false );
															setFocus( 'flareo-add-open' );
														} }
													>
														{ __( 'Cancel', 'flareo' ) }
													</button>
												</div>
											</>
										) : (
											<button
												type="button"
												id="flareo-add-open"
												className="button"
												onClick={ () => {
													setPicking( true );
													setFocus( 'flareo-add-provider' );
												} }
											>
												<Icon name="plus" />
												{ __( 'Add provider', 'flareo' ) }
											</button>
										) }
									</div>
								)
							) }
						</>
					) }
				</section>
			</div>
			<aside className="columns__aside" aria-label={ __( 'Flareo AI', 'flareo' ) }>
				<BudgetCard onSaved={ setToast } />
				<MakerCard />
			</aside>
			{ ask && (
				<Modal
					title={ __( 'Discard changes?', 'flareo' ) }
					onClose={ () => setAsk( null ) }
					footer={
						<>
							<button type="button" className="button" data-autofocus onClick={ () => setAsk( null ) }>
								{ __( 'Keep editing', 'flareo' ) }
							</button>
							<button
								type="button"
								className="button button--danger"
								onClick={ () => {
									const go = ask.go;
									setAsk( null );
									dirty.current = false;
									go();
								} }
							>
								{ __( 'Discard', 'flareo' ) }
							</button>
						</>
					}
				>
					{ /* translators: %s: provider name. */ }
					<p>{ sprintf( __( 'Your changes to %s aren\'t saved.', 'flareo' ), ask.label ) }</p>
				</Modal>
			) }
		</div>
	);
}

/* ------------------------------------------------------------- one provider */

type SectionProps = {
	info: ProviderInfo;
	isNew: boolean;
	savedNote: boolean;
	onDirty: ( dirty: boolean ) => void;
	onCancel: () => void;
	onSaved: ( item: ProviderInfo, text: string ) => void;
	onTested: ( r: ProviderTest ) => void;
};

function ProviderSection( { info, isNew, savedNote, onDirty, onCancel, onSaved, onTested }: SectionProps ) {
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
	useEffect( () => setConn( { ...NO_CONNECTION, ...info.connection } ), [ info.connection ] );

	const connChanged = id === 'compatible' && ( Object.keys( NO_CONNECTION ) as ( keyof Connection )[] ).some( ( f ) => ( conn[ f ] ?? '' ) !== ( saved[ f ] ?? '' ) );
	const dirty = key.trim() !== '' || connChanged;
	useEffect( () => {
		onDirty( dirty );
	}, [ dirty ] ); // eslint-disable-line react-hooks/exhaustive-deps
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
			{ isNew && (
				<div className="provider__head">
					<h3 className="card__section-title" id={ `flareo-provider-${ id }` } tabIndex={ -1 }>
						{ label }
					</h3>
					<span className="badge">{ __( 'Not saved yet', 'flareo' ) }</span>
				</div>
			) }
			<div className="settings">
				{ id === 'compatible' && <ConnectionRows info={ info } conn={ conn } setConn={ setConn } /> }
				<KeyRow id={ id } status={ status } value={ key } onChange={ setKey } needsKey={ needsKey } hostChange={ id === 'compatible' && hostOf( conn.base_url ) !== hostOf( saved.base_url ) } onRemove={ remove } busy={ busy } />
				{ uses.length > 0 && (
					<Row label={ __( 'Used by', 'flareo' ) }>
						<UsedBy uses={ uses } />
					</Row>
				) }
				{ testable.length > 0 && (
					<Row label={ __( 'Model to test with', 'flareo' ) } htmlFor="flareo-test-model" hint={ __( 'Only for Test connection. Each feature picks its own model.', 'flareo' ) }>
						<Select id="flareo-test-model" width="wide" label={ __( 'Model to test with', 'flareo' ) } searchPlaceholder={ __( 'Search models…', 'flareo' ) } value={ pickedModel } onChange={ setTestModel } options={ modelOptions( testable.map( ( m ) => ( { ...m, note: priceNote( m ) } ) ) ) } />
					</Row>
				) }
				<Row label="">
					<div className="setting__inline">
						<button type="button" className="button button--primary" disabled={ ! dirty || busy } onClick={ submit } aria-describedby={ `flareo-provider-${ id }` }>
							{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save', 'flareo' ) }
						</button>
						{ isNew ? (
							<button type="button" className="button" onClick={ onCancel } disabled={ busy }>
								{ __( 'Cancel', 'flareo' ) }
							</button>
						) : (
							dirty &&
							! busy && (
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
							)
						) }
						{ id === 'compatible' && <LoadModels info={ info } dirty={ dirty } azure={ conn.preset === 'azure' } onLoaded={ ( models ) => onSaved( { ...info, models }, sprintf( /* translators: %s: number of models. */ __( '%s models loaded.', 'flareo' ), String( models.length ) ) ) } /> }
						<TestButton id={ id } dirty={ dirty } onResult={ onTested } model={ pickedModel } needsModel={ id === 'compatible' && conn.preset !== 'azure' && !! saved.base_url && ! pickedModel && ! saved.test_model } />
					</div>
					<div role="status" aria-live="polite">
						{ savedNote && ! dirty && <Notice kind="info">{ __( 'Saved. Test the connection to finish.', 'flareo' ) }</Notice> }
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
				<Select
					id="flareo-preset"
					width="wide"
					label={ __( 'Service', 'flareo' ) }
					value={ conn.preset }
					placeholder={ __( 'Choose a service', 'flareo' ) }
					onChange={ ( v ) => {
						const p = presets.find( ( x ) => x.id === v );
						change( { preset: v, base_url: p ? p.base_url : conn.base_url } );
					} }
					options={ presets.map( ( p ) => ( { value: p.id, label: p.label } ) ) }
				/>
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
function TestButton( { id, dirty, model, needsModel, onResult }: { id: ProviderId; dirty: boolean; model: string; needsModel: boolean; onResult: ( r: ProviderTest ) => void } ) {
	const [ state, setState ] = useState< { busy: boolean; result: ProviderTest | null; error: string } >( { busy: false, result: null, error: '' } );
	const run = async () => {
		setState( { busy: true, result: null, error: '' } );
		try {
			const r = await post< ProviderTest >( `/admin/providers/${ id }/test`, id === 'compatible' && model ? { model } : undefined );
			setState( { busy: false, result: r, error: '' } );
			// Only a request that was made counts (no key, no address: nothing recorded, as on the server).
			if ( r.ok || ! ( TEST_CODES[ r.code ] || r.code === 'bad_model' ) ) onResult( r );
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

/* ------------------------------------------------------------ the budget */

/** D28: the site's monthly budget in the aside, with its own Save (it saves only the budget, to /admin/plugin, Core). */
function BudgetCard( { onSaved }: { onSaved: ( text: string ) => void } ) {
	const [ data, setData ] = useState< PluginData | null >( null );
	const [ draft, setDraft ] = useState< number | null >( null );
	const [ error, setError ] = useState( '' );
	const [ loadError, setLoadError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		get< PluginData >( '/admin/plugin' ).then( setData, ( e ) => setLoadError( errorText( e ) ) );
	}, [ attempt ] );
	const budget = draft ?? data?.budget_month_usd ?? 0;
	const save = async () => {
		setBusy( true );
		setError( '' );
		try {
			setData( await post< PluginData >( '/admin/plugin', { budget_month_usd: budget } ) );
			setDraft( null );
			onSaved( __( 'Changes saved.', 'flareo' ) );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	return (
		<section className="card budget" aria-labelledby="flareo-plugin-title">
			<h3 className="card__title" id="flareo-plugin-title">
				{ __( 'Monthly budget', 'flareo' ) }
			</h3>
			{ loadError ? (
				<LoadError
					message={ loadError }
					onRetry={ () => {
						setLoadError( '' );
						setAttempt( ( n ) => n + 1 );
					} }
				/>
			) : ! data ? (
				<SkeletonRows rows={ 3 } label={ __( 'Loading', 'flareo' ) } />
			) : (
				<>
					<div className="stack stack--tight">
						<label className="screen-reader-text" htmlFor="flareo-budget">
							{ __( 'Budget', 'flareo' ) }
						</label>
						<div className="setting__inline">
							<span aria-hidden="true">$</span>
							<input
								id="flareo-budget"
								className="field__input field__input--narrow"
								type="number"
								inputMode="decimal"
								min={ 0 }
								step={ 1 }
								value={ budget }
								onChange={ ( e ) => setDraft( Math.max( 0, Number( e.target.value ) || 0 ) ) }
								aria-describedby="flareo-budget-state flareo-budget-help"
							/>
							<span className="setting__note">{ __( 'USD per month', 'flareo' ) }</span>
						</div>
						<BudgetMeter budget={ budget } spent={ data.spent_month_usd } />
						<p className="setting__note" id="flareo-budget-help">
							{ __( 'For every Flareo AI feature that calls your provider. When this month\'s estimate reaches it, AI answers stop until the 1st (UTC); visitors can still email the team. 0 = no cap. Apps connected over MCP run on their own subscription and never count here.', 'flareo' ) }
						</p>
					</div>
					<div className="card__footer">
						<button type="button" className="button button--primary" disabled={ draft === null || draft === data.budget_month_usd || busy } onClick={ () => void save() }>
							{ busy ? __( 'Saving…', 'flareo' ) : __( 'Save', 'flareo' ) }
						</button>
					</div>
					{ error && <Notice kind="danger">{ error }</Notice> }
				</>
			) }
		</section>
	);
}
