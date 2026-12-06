/**
 * 1.1 (D8, D10): a feature's AI provider and model. Keys and connections live on the AI API Provider page
 * (ProvidersScreen); a feature only points at one of them. `ProviderPicker` lists the providers that are set up,
 * then that provider's models, and never renders a key field. AI Chatbot uses it now, the Admin Assistant in 1.2.
 */
import { useEffect, useState, type ReactElement } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { adminPage, errorText, get, providersUrl } from './api';
import type { ProviderId, ProviderInfo, ProviderModel, Settings, SettingsResponse } from './types';
import { Notice, Row } from './ui';
import type { SetFn } from './SettingsScreen';

export const PROVIDER_LABELS: Record< ProviderId, string > = {
	anthropic: __( 'Anthropic (Claude)', 'flareo' ),
	openai: __( 'OpenAI', 'flareo' ),
	google: __( 'Google (Gemini)', 'flareo' ),
	compatible: __( 'OpenAI-compatible', 'flareo' ),
};

/** The provider list (presets, live models, readiness, used by). Loaded once per screen; reloaded after a save. */
export function useProviders( saved: unknown ) {
	const [ list, setList ] = useState< ProviderInfo[] | null >( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		get< { providers: ProviderInfo[] } >( '/admin/providers' )
			.then( ( r ) => setList( Array.isArray( r?.providers ) ? r.providers : [] ) )
			.catch( ( e ) => setError( errorText( e ) ) );
	}, [ saved ] );
	return { list, error };
}

/** What a picker offers: set up, so a feature can point at it (compatible: the connection, without a model). */
export const pickable = ( p: ProviderInfo ): boolean => p.configured ?? ( p.id === 'compatible' ? !! p.ready : !! p.key?.set );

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
						<p className="setting__note">{ __( 'Add a key for Anthropic, OpenAI, Google or an OpenAI-compatible service in Connections → API Providers, then pick it here.', 'flareo' ) }</p>
						<div className="setting__inline">
							<a className="button button--primary" href={ providersUrl() }>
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
					<select id="flareo-provider" className="field__select field__input--wide" value={ provider } onChange={ ( e ) => set( 'provider', e.target.value as Settings[ 'provider' ] ) }>
						{ provider === '' && <option value="">{ __( 'Choose a provider…', 'flareo' ) }</option> }
						{ offered.map( ( p ) => (
							<option key={ p.id } value={ p.id }>
								{ PROVIDER_LABELS[ p.id ] }
							</option>
						) ) }
						{ missing && (
							<option value={ provider }>{ /* translators: %s: provider name. */ sprintf( __( '%s (not set up)', 'flareo' ), PROVIDER_LABELS[ provider as ProviderId ] ?? provider ) }</option>
						) }
						{ ! list && provider !== '' && provider !== 'mock' && <option value={ provider }>{ PROVIDER_LABELS[ provider as ProviderId ] ?? provider }</option> }
						{ mock && <option value="mock">{ __( 'Test provider (no AI, local sites only)', 'flareo' ) }</option> }
					</select>
					{ missing && (
						<Notice kind="warning">
							{ /* translators: %s: provider name. */ sprintf( __( '%s has no key any more, so the chatbot can\'t answer. Add its key in Connections → API Providers, or pick another provider.', 'flareo' ), PROVIDER_LABELS[ provider as ProviderId ] ?? provider ) }
						</Notice>
					) }
					<p className="setting__note">
						<a href={ providersUrl() }>{ __( 'Add or change providers and keys in Connections → API Providers →', 'flareo' ) }</a>
					</p>
				</Row>
			) }
			{ error && <Notice kind="warning">{ /* translators: %s: error message. */ sprintf( __( 'The provider list did not load: %s', 'flareo' ), error ) }</Notice> }
			{ provider === 'compatible' && <CompatibleModel info={ info } s={ s } set={ set } /> }
			{ provider !== 'mock' && provider !== 'compatible' && provider !== '' && <ModelSelect provider={ provider } info={ info } s={ s } set={ set } /> }
			<Row label={ __( 'Streaming', 'flareo' ) } hint={ __( 'Shows whether answers can appear word by word on this server.', 'flareo' ) }>
				{ streamTest }
			</Row>
		</>
	);
}

/** Model: the registry's list for the provider, with prices; a stored model not in the list stays selectable. */
function ModelSelect( { provider, info, s, set }: { provider: Exclude< ProviderId, 'compatible' >; info?: ProviderInfo; s: Settings; set: SetFn } ) {
	const field = `${ provider }_model` as 'anthropic_model' | 'openai_model' | 'google_model';
	const fromSettings = s.models?.[ provider ] ?? [];
	const models: { id: string; label: string; note: string }[] = info?.models?.length
		? info.models.map( ( m ) => ( { id: m.id, label: m.label, note: priceNote( m ) } ) )
		: fromSettings.map( ( m ) => ( { id: m.id, label: m.label, note: '' } ) );
	const fallback = fromSettings.find( ( m ) => m.default )?.id ?? models[ 0 ]?.id ?? '';
	const value = ( s[ field ] as string | undefined ) || fallback;
	const listed = models.some( ( m ) => m.id === value );
	return (
		<Row label={ __( 'Model', 'flareo' ) } htmlFor="flareo-model" hint={ __( 'Faster models answer sooner and cost less; the most capable ones are slower and cost more. Prices are per million tokens, in and out.', 'flareo' ) }>
			<select id="flareo-model" className="field__select field__input--wide" value={ value } onChange={ ( e ) => set( field, e.target.value ) }>
				{ models.map( ( m ) => (
					<option key={ m.id } value={ m.id }>
						{ m.note ? /* translators: 1: model name, 2: model id, 3: price. */ sprintf( __( '%1$s (%2$s) · %3$s', 'flareo' ), m.label, m.id, m.note ) : /* translators: 1: model name, 2: model id. */ sprintf( __( '%1$s (%2$s)', 'flareo' ), m.label, m.id ) }
					</option>
				) ) }
				{ ! listed && value ? <option value={ value }>{ /* translators: %s: model id. */ sprintf( __( '%s (current, not in the list)', 'flareo' ), value ) }</option> : null }
			</select>
		</Row>
	);
}

/** The OpenAI-compatible model: typed, or picked from the list loaded in AI API Provider. Azure: the deployment.
 *  Only `compatible.model` is sent: /admin/settings refuses the connection fields (400 moved_to_providers, 1.1). */
function CompatibleModel( { info, s, set }: { info?: ProviderInfo; s: Settings; set: SetFn } ) {
	const c = { preset: '', base_url: '', model: '', ...s.compatible };
	const azure = ( info?.connection?.preset ?? c.preset ) === 'azure';
	if ( azure ) {
		return (
			<Row label={ __( 'Model', 'flareo' ) }>
				<p className="setting__note">{ __( 'Azure OpenAI answers with the deployment set in Connections → API Providers.', 'flareo' ) }</p>
			</Row>
		);
	}
	const models = info?.models ?? [];
	return (
		<Row label={ __( 'Model', 'flareo' ) } htmlFor="flareo-compatible-model" hint={ models.length ? __( 'Type the model name, or start typing to pick from the service\'s list.', 'flareo' ) : __( 'Type the model name. "Load models" in Connections → API Providers fills a list to pick from.', 'flareo' ) }>
			<input id="flareo-compatible-model" className="field__input field__input--wide" type="text" spellCheck={ false } list="flareo-compatible-models" value={ c.model } onChange={ ( e ) => set( 'compatible', { model: e.target.value.trim() } as Settings[ 'compatible' ] ) } />
			<datalist id="flareo-compatible-models">
				{ models.map( ( m ) => (
					<option key={ m.id } value={ m.id }>
						{ priceNote( m ) }
					</option>
				) ) }
			</datalist>
		</Row>
	);
}
