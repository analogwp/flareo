/**
 * 1.1 (D8, D10): a feature's AI provider and model. Keys and connections live on the AI API Provider page
 * (ProvidersScreen); a feature only points at one of them. `ProviderPicker` lists the providers that are set up,
 * then that provider's models, and never renders a key field. AI Chatbot uses it now, the Admin Assistant in 1.2.
 */
import { useEffect, useState, type CSSProperties, type ReactElement } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { adminPage, errorText, get, providersUrl } from './api';
import type { NativeId, ProviderId, ProviderInfo, ProviderModel, Settings, SettingsResponse } from './types';
import { Notice, Row } from './ui';
import { Select, modelOptions } from './Select';
import type { SetFn } from './SettingsScreen';

export const NATIVE: NativeId[] = [ 'anthropic', 'openai', 'google' ];
export const isNative = ( id: string ): id is NativeId => ( NATIVE as string[] ).includes( id );

/** D30: names for every fixed provider (SMM 18 §14). Custom entries use the owner's name (the server's label). */
export const PROVIDER_LABELS: Partial< Record< string, string > > = {
	anthropic: __( 'Anthropic (Claude)', 'flareo' ),
	openai: __( 'OpenAI', 'flareo' ),
	google: __( 'Google (Gemini)', 'flareo' ),
	openrouter: __( 'OpenRouter', 'flareo' ),
	mistral: __( 'Mistral', 'flareo' ),
	xai: __( 'xAI', 'flareo' ),
	perplexity: __( 'Perplexity', 'flareo' ),
	azure: __( 'Azure OpenAI', 'flareo' ),
	ollama: __( 'Ollama (this server)', 'flareo' ),
	lmstudio: __( 'LM Studio (this server)', 'flareo' ),
};
/** D30 Add list (SMM 18 §14): label · muted hint. */
export const ADD_LABEL: Record< string, string > = {
	anthropic: __( 'Anthropic', 'flareo' ),
	openai: __( 'OpenAI', 'flareo' ),
	google: __( 'Google', 'flareo' ),
	custom: __( 'Custom (OpenAI-compatible)', 'flareo' ),
};
export const ADD_HINT: Record< string, string > = {
	anthropic: __( 'Claude models', 'flareo' ),
	openai: __( 'GPT models', 'flareo' ),
	google: __( 'Gemini models', 'flareo' ),
	openrouter: __( 'Many providers\' models with one key', 'flareo' ),
	mistral: __( 'Mistral models', 'flareo' ),
	xai: __( 'Grok models', 'flareo' ),
	perplexity: __( 'Sonar models, with web search', 'flareo' ),
	azure: __( 'Your own Azure deployment', 'flareo' ),
	ollama: __( 'Local models, no key needed', 'flareo' ),
	lmstudio: __( 'Local models, no key needed', 'flareo' ),
	custom: __( 'Any service with an OpenAI-style API. You can add more than one.', 'flareo' ),
};

/** D30: every provider in the server's order, then Custom (the Add list and the setup wizard). */
export const PROVIDER_ORDER = [ 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ] as const;

/** D26 addendum: each provider's mark, a file in assets/providers/ (no JS cost). Unknown and custom-* ids use the Custom mark. */
const MARKS = [ 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ];
let markRoot: string | undefined;
export function ProviderMark( { id }: { id: string } ) {
	markRoot ??= document.querySelector< HTMLScriptElement >( 'script[src*="/build/admin/admin.js"]' )?.src.replace( /\/build\/admin\/admin\.js.*$/, '/assets/providers/' ) ?? '';
	const key = MARKS.includes( id ) ? id : 'custom';
	return <span className={ `pmark pmark--${ key }` } aria-hidden="true" style={ markRoot ? ( { '--pmark': `url("${ markRoot }${ key }.svg")` } as CSSProperties ) : undefined } />;
}

export const labelOf = ( p: Pick< ProviderInfo, 'id' | 'label' > ) => ( p.id.startsWith( 'custom-' ) ? p.label : PROVIDER_LABELS[ p.id ] ?? p.label );

/** The model a feature answers with: natives keep {id}_model, the rest provider_models[id] (D30). */
export const modelOf = ( s: Partial< Settings >, id: string ): string =>
	isNative( id ) ? String( s[ `${ id }_model` as 'anthropic_model' ] ?? '' ) : s.provider_models?.[ id ] ?? '';

// Screens that mount two lists at once (Connection and Search on Settings) share one request, so the page's preload
// (answered once) covers both; a later reload (after a save) asks again.
let pending: Promise< ProviderInfo[] > | null = null;
const loadProviders = () => {
	pending ??= get< { providers: ProviderInfo[] } >( '/admin/providers' )
		.then( ( r ) => ( Array.isArray( r?.providers ) ? r.providers : [] ) )
		.finally( () => window.setTimeout( () => ( pending = null ) ) );
	return pending;
};

/** The provider list (live models, readiness, used by). Loaded once per screen; reloaded when `saved` changes. */
export function useProviders( saved: unknown ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		loadProviders()
			.then( setList )
			.catch( ( e ) => setError( errorText( e ) ) );
	}, [ saved ] );
	return { list, error };
}

/** What a picker offers: set up, so a feature can point at it (a connection is complete without a model). */
export const pickable = ( p: ProviderInfo ): boolean => p.configured ?? ( isNative( p.id ) ? !! p.key?.set : !! p.ready );

/** "$1 / $5": the price per million tokens in and out, or "price unknown". */
export function priceNote( m: Pick< ProviderModel, 'price' | 'price_source' > ): string {
	if ( ! m.price ) return __( 'price unknown', 'flareo' );
	/* translators: 1: USD per million input tokens, 2: USD per million output tokens. */
	return sprintf( __( '$%1$s / $%2$s', 'flareo' ), String( m.price.in ), String( m.price.out ) );
}

/**
 * AI Chatbot → Chatbot → Connection: the provider (only those set up in AI API Provider) and its model. With none
 * set up, an empty state that links there and to Setup. A provider that lost its key stays listed as "not set up",
 * with a warning, so the saved choice is never silently changed.
 */
export function ProviderPicker( { data, s, set, streamTest }: { data: SettingsResponse; s: Settings; set: SetFn; streamTest: ReactElement } ) {
	const { list, error } = useProviders( data );
	const provider = s.provider as ProviderId | 'mock' | '';
	const nameOf = ( id: string ) => {
		const p = list?.find( ( x ) => x.id === id );
		return p ? labelOf( p ) : PROVIDER_LABELS[ id ] ?? id;
	};
	const offered = ( list ?? [] ).filter( pickable );
	const info = list?.find( ( p ) => p.id === provider );
	const missing = !! list && provider !== '' && provider !== 'mock' && ! offered.some( ( p ) => p.id === provider );
	const mock = !! data.settings.mock_allowed;
	const empty = !! list && offered.length === 0 && ! mock && ! missing;
	return (
		<>
			{ empty ? (
				<Row label={ __( 'Provider', 'flareo' ) }>
					<div className="provider-empty stack stack--tight" data-empty="providers">
						<p className="provider-empty__title">{ __( 'No AI provider is set up yet.', 'flareo' ) }</p>
						<p className="setting__note">{ __( 'Add a provider such as Anthropic, OpenAI, Google or OpenRouter in Connections → API Providers, then pick it here.', 'flareo' ) }</p>
						<div className="setting__inline">
							<a className="button button--primary" href={ providersUrl( { add: 1 } ) }>
								{ __( 'Add a provider →', 'flareo' ) }
							</a>
							<a className="button button--link" href={ adminPage( 'flareo-setup' ) }>
								{ __( 'Run setup', 'flareo' ) }
							</a>
						</div>
					</div>
				</Row>
			) : (
				<Row label={ __( 'Provider', 'flareo' ) } htmlFor="flareo-provider" hint={ __( 'Only providers with a key (or a working connection) in Connections → API Providers are listed.', 'flareo' ) }>
					<Select
						id="flareo-provider"
						width="wide"
						label={ __( 'Provider', 'flareo' ) }
						value={ provider }
						placeholder={ __( 'Choose a provider', 'flareo' ) }
						onChange={ ( v ) => set( 'provider', v as Settings[ 'provider' ] ) }
						options={ [
							...offered.map( ( p ) => ( { value: p.id, label: labelOf( p ) } ) ),
							...( missing ? [ { value: provider, label: /* translators: %s: provider name. */ sprintf( __( '%s (not set up)', 'flareo' ), nameOf( provider ) ) } ] : [] ),
							...( ! list && provider !== '' && provider !== 'mock' ? [ { value: provider, label: nameOf( provider ) } ] : [] ),
							...( mock ? [ { value: 'mock', label: __( 'Test provider (no AI, local sites only)', 'flareo' ) } ] : [] ),
						] }
					/>
					{ missing && (
						<Notice kind="warning">
							{ /* translators: %s: provider name. */ sprintf( __( '%s has no key any more, so the chatbot can\'t answer. Add its key in Connections → API Providers, or pick another provider.', 'flareo' ), nameOf( provider ) ) }
						</Notice>
					) }
					<p className="setting__note">
						<a href={ providersUrl() }>{ __( 'Add or change providers and keys in Connections → API Providers →', 'flareo' ) }</a>
					</p>
				</Row>
			) }
			{ error && <Notice kind="warning">{ /* translators: %s: error message. */ sprintf( __( 'The provider list did not load: %s', 'flareo' ), error ) }</Notice> }
			{ provider !== 'mock' && provider !== '' && ( isNative( provider ) ? <ModelSelect provider={ provider } info={ info } s={ s } set={ set } /> : <ServiceModel id={ provider } info={ info } s={ s } set={ set } /> ) }
			<Row label={ __( 'Streaming', 'flareo' ) } hint={ __( 'Shows whether answers can appear word by word on this server.', 'flareo' ) }>
				{ streamTest }
			</Row>
		</>
	);
}

/** Model: the registry's list for the provider, with prices; a stored model not in the list stays selectable. */
function ModelSelect( { provider, info, s, set }: { provider: NativeId; info?: ProviderInfo; s: Settings; set: SetFn } ) {
	const field = `${ provider }_model` as 'anthropic_model' | 'openai_model' | 'google_model';
	const fromSettings = s.models?.[ provider ] ?? [];
	const models: { id: string; label: string; note: string; context?: number }[] = info?.models?.length
		? info.models.map( ( m ) => ( { id: m.id, label: m.label, note: priceNote( m ), context: m.context } ) )
		: fromSettings.map( ( m ) => ( { id: m.id, label: m.label, note: '' } ) );
	const fallback = fromSettings.find( ( m ) => m.default )?.id ?? models[ 0 ]?.id ?? '';
	const value = ( s[ field ] as string | undefined ) || fallback;
	const listed = models.some( ( m ) => m.id === value );
	return (
		<Row label={ __( 'Model', 'flareo' ) } htmlFor="flareo-model" hint={ __( 'Faster models answer sooner and cost less; the most capable ones are slower and cost more. Prices are per million tokens, in and out.', 'flareo' ) }>
			<Select
				id="flareo-model"
				width="wide"
				label={ __( 'Model', 'flareo' ) }
				searchPlaceholder={ __( 'Search models…', 'flareo' ) }
				value={ value }
				onChange={ ( v ) => set( field, v ) }
				options={ [ ...modelOptions( models ), ...( ! listed && value ? [ { value, label: /* translators: %s: model id. */ sprintf( __( '%s (current, not in the list)', 'flareo' ), value ), id: value } ] : [] ) ] }
			/>
		</Row>
	);
}

/** A preset's or Custom entry's model (D30): typed, or picked from the list loaded in API Providers. Azure: the
 *  deployment. Saved as provider_models[id]; the connection fields only save on API Providers. */
function ServiceModel( { id, info, s, set }: { id: string; info?: ProviderInfo; s: Settings; set: SetFn } ) {
	if ( id === 'azure' ) {
		return (
			<Row label={ __( 'Model', 'flareo' ) }>
				<p className="setting__note">{ __( 'Azure OpenAI answers with the deployment set in Connections → API Providers.', 'flareo' ) }</p>
			</Row>
		);
	}
	const models = info?.models ?? [];
	return (
		<Row label={ __( 'Model', 'flareo' ) } htmlFor="flareo-service-model" hint={ models.length ? __( 'Pick from the service\'s list, or type a model ID it accepts.', 'flareo' ) : __( 'Type the model ID. "Load models" in Connections → API Providers fills a list to pick from.', 'flareo' ) }>
			<Select
				id="flareo-service-model"
				width="wide"
				allowCustom
				label={ __( 'Model', 'flareo' ) }
				searchPlaceholder={ __( 'Search models…', 'flareo' ) }
				placeholder={ __( 'Choose a model', 'flareo' ) }
				value={ modelOf( s, id ) }
				onChange={ ( v ) => set( 'provider_models', { ...s.provider_models, [ id ]: v.trim() } ) }
				options={ modelOptions( models.map( ( m ) => ( { ...m, note: priceNote( m ) } ) ) ) }
			/>
		</Row>
	);
}
