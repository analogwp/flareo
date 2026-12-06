/**
 * A7: the knowledge index (rest-v1 §3.1–3.2). Which search the chatbot uses (whole site, hybrid or keyword) and why,
 * the embedding progress while a rebuild runs (polled every 3 s, only while it runs), and "Rebuild now". Shown on the
 * Knowledge screen, with a short version in Settings → Chatbot → Knowledge. The search settings (`retrieval`,
 * `embed_provider`) are in Settings, next to it.
 */
import { useEffect, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chatbotUrl, errorText, get, post } from './api';
import type { IndexStatus, ProviderInfo, Settings } from './types';
import { Notice, Row } from './ui';
import { Select, modelOptions } from './Select';
import { PROVIDER_LABELS, isNative, labelOf, pickable, priceNote, useProviders } from './Providers';
import type { Draft } from './SettingsScreen';

const POLL_MS = 3000;

export const MODE_LABEL: Record< IndexStatus[ 'mode' ], string > = {
	whole: __( 'Whole site', 'flareo' ),
	hybrid: __( 'Hybrid search', 'flareo' ),
	keyword: __( 'Keyword search', 'flareo' ),
	empty: __( 'Nothing indexed', 'flareo' ),
};

const PROVIDER_NAME: Record< string, string > = { anthropic: 'Anthropic', openai: 'OpenAI', google: 'Google', mock: __( 'The test provider', 'flareo' ) };

/** Why the server chose this mode, in one sentence an owner can act on. */
export function reasonText( ix: IndexStatus, provider = '' ): string {
	switch ( ix.reason ) {
		case 'fits_context':
			/* translators: 1: tokens of content, 2: tokens allowed. */
			return sprintf( __( 'All your content fits in one prompt (%1$s of %2$s tokens), so every question gets the whole site.', 'flareo' ), ix.whole_corpus_tokens.toLocaleString(), ix.context_budget.toLocaleString() );
		case 'embeddings_ready':
			/* translators: %s: embedding model id. */
			return sprintf( __( 'Your content is too large for one prompt, so each question gets the best-matching sections: word matches plus meaning (embeddings, %s).', 'flareo' ), ix.embed_model || '—' );
		case 'no_embed_provider':
			/* translators: %s: provider name, such as Anthropic. */
			return sprintf( __( '%s has no embeddings API, so search is keyword-only. Pick an embeddings provider below for matches by meaning.', 'flareo' ), PROVIDER_NAME[ provider ] ?? PROVIDER_LABELS[ provider ] ?? __( 'The chat provider', 'flareo' ) );
		case 'embedding_in_progress':
			return __( 'Embeddings are being built. Until they are ready, search is keyword-only.', 'flareo' );
		case 'forced_keyword':
			return __( 'Keyword search, as chosen under Search below.', 'flareo' );
		case 'whole_too_large':
			return wholeTooLarge( ix );
		case 'forced_whole':
			return __( 'The whole site goes into every prompt, as chosen under Search below. Large sites cost more per question.', 'flareo' );
		case 'no_sources':
			return __( 'Nothing to answer from yet. Add knowledge entries, or pick post types under Answer from.', 'flareo' );
		default:
			return '';
	}
}

/** D6: whole mode is off limits for this content (WPD #30). Unknown (an older server) counts as allowed. */
export const wholeBlocked = ( ix?: IndexStatus | null ) => ix?.whole_allowed === false;

/** D6 reason (SMM 06-stage1-strings.md §2): the content's size and the limit. */
export function wholeTooLarge( ix: IndexStatus ): string {
	return sprintf(
		/* translators: 1: tokens of content, 2: the whole-site limit in tokens. */
		__( 'Your content is too large to send whole (about %1$s tokens; the limit is %2$s), so each question gets the best-matching sections.', 'flareo' ),
		ix.whole_corpus_tokens.toLocaleString(),
		( ix.whole_max_tokens ?? ix.context_budget ).toLocaleString()
	);
}

const running = ( ix: IndexStatus | null ) => !! ix && ( ix.queue?.running || ix.reason === 'embedding_in_progress' && ix.embedded < ix.chunks && ! ix.embed_error );

/** The status, kept fresh while a rebuild or embedding runs. */
export function useIndexStatus( initial?: IndexStatus | null ) {
	const [ ix, setIx ] = useState< IndexStatus | null >( initial ?? null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const timer = useRef< number >();
	const load = () =>
		get< IndexStatus >( '/admin/index/status' ).then(
			( r ) => {
				setIx( r );
				setError( '' );
			},
			( e ) => setError( errorText( e ) )
		);
	useEffect( () => {
		if ( ! initial ) void load();
	}, [] );
	useEffect( () => {
		window.clearTimeout( timer.current );
		if ( running( ix ) ) timer.current = window.setTimeout( load, POLL_MS );
		return () => window.clearTimeout( timer.current );
	}, [ ix ] );
	const rebuild = async () => {
		setBusy( true );
		setError( '' );
		try {
			setIx( await post< IndexStatus >( '/admin/index/rebuild' ) );
		} catch ( e ) {
			setError( errorText( e ) );
		} finally {
			setBusy( false );
		}
	};
	return { ix, error, busy, rebuild, reload: load };
}

/** Mode badge, why, progress, facts and Rebuild. compact: the one-row version for Settings. */
export function IndexPanel( { initial, provider, compact }: { initial?: IndexStatus | null; provider: string; compact?: boolean } ) {
	return <IndexPanelView state={ useIndexStatus( initial ) } provider={ provider } compact={ compact } />;
}

/** The panel for a status the screen already holds (Knowledge shares it with the left-out warning, D11). */
export function IndexPanelView( { state, provider, compact }: { state: ReturnType< typeof useIndexStatus >; provider: string; compact?: boolean } ) {
	const { ix, error, busy, rebuild } = state;
	if ( ! ix ) {
		return error ? <Notice kind="danger">{ error }</Notice> : <p className="setting__note">{ __( 'Loading the index status…', 'flareo' ) }</p>;
	}
	const live = running( ix );
	const pct = ix.chunks ? Math.round( ( ix.embedded / ix.chunks ) * 100 ) : 0;
	const showProgress = live || ( ix.reason === 'embedding_in_progress' && ix.chunks > 0 );
	return (
		<div className="index-status stack stack--tight" data-mode={ ix.mode }>
			<div className="setting__inline">
				<span className={ `badge${ ix.mode === 'empty' ? ' badge--danger' : ix.mode === 'keyword' ? '' : ' badge--success' }` }>{ MODE_LABEL[ ix.mode ] ?? ix.mode }</span>
				{ live && <span className="badge badge--accent">{ __( 'Rebuilding', 'flareo' ) }</span> }
				{ ix.docs !== undefined && <span className="setting__note">{ /* translators: %s: number of pages. */ sprintf( _n( '%s page', '%s pages', ix.docs, 'flareo' ), ix.docs.toLocaleString() ) }</span> }
				<span className="setting__note">{ /* translators: %s: number of knowledge entries. */ sprintf( _n( '%s knowledge entry', '%s knowledge entries', ix.sources?.knowledge_entries ?? 0, 'flareo' ), ( ix.sources?.knowledge_entries ?? 0 ).toLocaleString() ) }</span>
			</div>
			<p className="index-status__why">{ reasonText( ix, provider ) }</p>
			{ showProgress && (
				<div className={ `progress${ ix.embed_error ? ' progress--danger' : '' }` }>
					<div className="progress__head">
						<span className="progress__label" id="flareo-embed-progress">
							{ __( 'Embedding sections', 'flareo' ) }
						</span>
						<span className="progress__value">{ /* translators: 1: sections done, 2: all sections. */ sprintf( __( '%1$s of %2$s', 'flareo' ), ix.embedded.toLocaleString(), ix.chunks.toLocaleString() ) }</span>
					</div>
					<div className="progress__track" role="progressbar" aria-labelledby="flareo-embed-progress" aria-valuemin={ 0 } aria-valuemax={ ix.chunks } aria-valuenow={ ix.embedded } aria-valuetext={ /* translators: %s: percent. */ sprintf( __( '%s%%', 'flareo' ), String( pct ) ) }>
						<div className="progress__bar" style={ { [ '--fill' as string ]: `${ pct }%` } } />
					</div>
					{ live && typeof ix.queue?.rebuilt === 'number' && <p className="setting__note">{ /* translators: %s: number of pages. */ sprintf( _n( '%s page re-indexed so far.', '%s pages re-indexed so far.', ix.queue.rebuilt, 'flareo' ), ix.queue.rebuilt.toLocaleString() ) }</p> }
				</div>
			) }
			{ ix.embed_error && <Notice kind="warning">{ /* translators: %s: error message from the embeddings provider. */ sprintf( __( 'Embedding stopped: %s Search stays keyword-only until a rebuild finishes.', 'flareo' ), ix.embed_error ) }</Notice> }
			{ ix.fulltext === false && ! compact && <p className="setting__note">{ __( 'This database has no FULLTEXT search, so Flareo ranks words itself. It works the same, a little slower on large sites.', 'flareo' ) }</p> }
			{ ! compact && (
				<dl className="facts">
					<div className="facts__item">
						<dt>{ __( 'Sections', 'flareo' ) }</dt>
						<dd>{ ix.chunks.toLocaleString() }</dd>
					</div>
					<div className="facts__item">
						<dt>{ __( 'Embeddings', 'flareo' ) }</dt>
						<dd>{ ix.embed_model ? /* translators: 1: model id, 2: dimensions. */ sprintf( __( '%1$s, %2$s dimensions', 'flareo' ), ix.embed_model, String( ix.dims ) ) : __( 'None', 'flareo' ) }</dd>
					</div>
					<div className="facts__item">
						<dt>{ __( 'Whole site', 'flareo' ) }</dt>
						<dd>{ /* translators: 1: tokens, 2: tokens allowed. */ sprintf( __( '%1$s of %2$s tokens', 'flareo' ), ix.whole_corpus_tokens.toLocaleString(), ix.context_budget.toLocaleString() ) }</dd>
					</div>
					<div className="facts__item">
						<dt>{ __( 'Last built', 'flareo' ) }</dt>
						<dd>{ ix.last_built ? formatTime( ix.last_built ) : __( 'Not yet', 'flareo' ) }</dd>
					</div>
				</dl>
			) }
			<div className="setting__inline index-status__rebuild">
				<button type="button" className="button" disabled={ busy || live } onClick={ rebuild }>
					{ busy ? __( 'Starting…', 'flareo' ) : __( 'Rebuild now', 'flareo' ) }
				</button>
				<span className="setting__note">{ live ? __( 'Runs in the background. You can leave this page.', 'flareo' ) : __( 'It also updates by itself when you publish or edit content.', 'flareo' ) }</span>
			</div>
			{ error && <Notice kind="danger">{ error }</Notice> }
		</div>
	);
}

/** ISO time in the admin's locale, without seconds. */
function formatTime( iso: string ): string {
	const d = new Date( iso );
	return Number.isNaN( d.getTime() ) ? iso : d.toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } );
}

type SetFn = < K extends keyof Draft >( key: K, value: Draft[ K ] ) => void;

/** Search (retrieval) and Embeddings (embed_provider), saved with the other settings. */
export function SearchRows( { s, set, ix }: { s: Settings; set: SetFn; ix?: IndexStatus | null } ) {
	// D30: every set-up provider that can embed, by name; a saved choice that isn't set up any more stays listed.
	const { list } = useProviders( 0 );
	const embedders = ( list ?? [] ).filter( ( p ) => p.can?.embed && pickable( p ) );
	const saved = s.embed_provider ?? '';
	const keep = saved && saved !== 'none' && ! embedders.some( ( p ) => p.id === saved ) ? [ { value: saved, label: PROVIDER_LABELS[ saved ] ?? list?.find( ( p ) => p.id === saved )?.label ?? saved } ] : [];
	// D30: the provider that builds the index (the chat provider when "same" and it can embed). A non-native one needs
	// an embedding model (embed_models[id]); natives use their fixed one.
	const chat = list?.find( ( p ) => p.id === s.provider );
	const target = saved === 'none' ? '' : saved || ( chat?.can?.embed ? chat.id : '' );
	// D6: whole mode can't be forced above auto's tested limit; the option is greyed out and says why.
	const blocked = wholeBlocked( ix );
	return (
		<>
			<Row label={ __( 'Search', 'flareo' ) } htmlFor="flareo-retrieval" hint={ __( 'Automatic sends the whole site when it fits in one prompt, else the best-matching sections.', 'flareo' ) }>
				<div className="stack stack--tight">
					<Select
						id="flareo-retrieval"
						label={ __( 'Search', 'flareo' ) }
						value={ s.retrieval ?? 'auto' }
						describedBy={ blocked ? 'flareo-whole-why' : undefined }
						onChange={ ( v ) => set( 'retrieval', v as Settings[ 'retrieval' ] ) }
						options={ [
							{ value: 'auto', label: __( 'Automatic (recommended)', 'flareo' ) },
							{ value: 'keyword', label: __( 'Keyword search only', 'flareo' ) },
							{ value: 'whole', label: blocked ? __( 'Always the whole site (too large)', 'flareo' ) : __( 'Always the whole site', 'flareo' ), disabled: blocked },
						] }
					/>
					{ blocked && ix && (
						<p className="setting__note" id="flareo-whole-why">
							{ wholeTooLarge( ix ) }
						</p>
					) }
				</div>
			</Row>
			<Row label={ __( 'Embeddings', 'flareo' ) } htmlFor="flareo-embed" hint={ __( 'Matches questions by meaning, not just words. Your content is sent to this provider to build the index. "None" sends nothing for search.', 'flareo' ) }>
				<Select
					id="flareo-embed"
					label={ __( 'Embeddings', 'flareo' ) }
					value={ s.embed_provider ?? '' }
					onChange={ ( v ) => set( 'embed_provider', v as Settings[ 'embed_provider' ] ) }
					options={ [
						{ value: '', label: __( 'Same as the chat provider, when it can', 'flareo' ) },
						...embedders.map( ( p ) => ( { value: p.id, label: labelOf( p ) } ) ),
						...keep,
						{ value: 'none', label: __( 'None (keyword search)', 'flareo' ) },
					] }
				/>
			</Row>
			{ target && ! isNative( target ) && <EmbedModel id={ target } info={ list?.find( ( p ) => p.id === target ) } s={ s } set={ set } /> }
		</>
	);
}

/** D30: a preset's or Custom entry's embedding model, saved as embed_models[id]. The service's list offers the models
 *  whose id says "embed"; any other id it accepts can be typed. */
function EmbedModel( { id, info, s, set }: { id: string; info?: ProviderInfo; s: Settings; set: SetFn } ) {
	const models = ( info?.models ?? [] ).filter( ( m ) => /embed/i.test( m.id ) );
	return (
		<Row label={ __( 'Embedding model', 'flareo' ) } htmlFor="flareo-embed-model" hint={ __( 'The model that turns your content into embeddings. Pick one from the service\'s list or type a model ID it accepts. Without one, search is keyword-only.', 'flareo' ) }>
			<Select
				id="flareo-embed-model"
				width="wide"
				allowCustom
				label={ __( 'Embedding model', 'flareo' ) }
				searchPlaceholder={ __( 'Search models…', 'flareo' ) }
				placeholder={ __( 'Choose a model', 'flareo' ) }
				value={ s.embed_models?.[ id ] ?? '' }
				onChange={ ( v ) => set( 'embed_models', { ...s.embed_models, [ id ]: v.trim() } ) }
				options={ modelOptions( models.map( ( m ) => ( { ...m, note: priceNote( m ) } ) ) ) }
			/>
		</Row>
	);
}

/**
 * D11: Active entries past half the context budget never reach the prompt (the newest are left out). Says how many,
 * and lists them, each opening its edit drawer. Strings: SMM 06-stage1-strings.md §3.
 */
export function LeftOutNotice( { ix, onEdit }: { ix: IndexStatus | null; onEdit: ( id: number ) => void } ) {
	const left = ix?.kb_left_out ?? [];
	if ( ! left.length ) return null;
	return (
		<Notice kind="warning">
			<p>
				{ sprintf(
					/* translators: %d: number of knowledge entries. */
					_n(
						'%d entry is left out because your knowledge base is over its size limit, so the bot can\'t use it. Shorten entries or move some to Draft.',
						'%d entries are left out because your knowledge base is over its size limit, so the bot can\'t use them. Shorten entries or move some to Draft.',
						left.length,
						'flareo'
					),
					left.length
				) }
			</p>
			<p className="left-out__head" id="flareo-left-out">
				<strong>{ __( 'Left out: over the size limit', 'flareo' ) }</strong>
			</p>
			<ul className="left-out__list" aria-labelledby="flareo-left-out">
				{ left.map( ( e ) => (
					<li key={ e.id }>
						<a
							href={ chatbotUrl( 'knowledge', { edit: e.id } ) }
							onClick={ ( ev ) => {
								ev.preventDefault();
								onEdit( e.id );
							} }
						>
							{ e.title || __( '(no title)', 'flareo' ) }
						</a>
					</li>
				) ) }
			</ul>
		</Notice>
	);
}
