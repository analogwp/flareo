import { useCallback, useEffect, useState, type CSSProperties, type ReactNode } from 'react';
import { adminPage, chatbotUrl, contextUrl, errorText, get, post, type ApiError } from './api';
import { brandStandContrast, COLOUR_DEFAULTS, onBrandContrast, pairContrast } from './contrast';
import { LivePreview, pickedThumbs } from './Preview';
import type { IconName } from './icons';
import type { CheckStep, Settings, SettingsResponse, TeamMember } from './types';
import { AppNotices, Check, LoadError, MakerCard, Group, Icon, Notice, Row, SaveBar, Sections, Shell, SkeletonRows, Spinner, showToast, Toggle } from './ui';
import { ProviderPicker } from './Providers';
import { IndexPanel, SearchRows } from './IndexStatus';
import { UsageRows } from './Usage';
import { PlacementGroup } from './Placement';
import { Select } from './Select';
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

export type Draft = Omit< Partial< Settings >, 'anthropic_key' | 'openai_key' | 'google_key' | 'compatible_key' | 'smtp_password' | 'turnstile_secret' > & { anthropic_key?: string; openai_key?: string; google_key?: string; compatible_key?: string; smtp_password?: string; turnstile_secret?: string };
export type SetFn = < K extends keyof Draft >( key: K, value: Draft[ K ] ) => void;

const AI_STATUS: Record< string, string > = {
	'': __( 'Answering from your content.', 'flareo' ),
	ai_off: __( 'AI answers are switched off.', 'flareo' ),
	provider_not_allowed: __( 'The chosen provider is not available on this site.', 'flareo' ),
	no_provider: __( 'No AI provider is chosen (Chatbot → Connection).', 'flareo' ),
	no_sources: __( 'Add an active knowledge base entry (Flareo AI → Knowledge) or choose a post type (Settings → Chatbot → Knowledge).', 'flareo' ),
	no_key: __( 'The AI provider has no API key (Connections → API Providers).', 'flareo' ),
};

type Tab = 'chat-box' | 'agent' | 'human';

/** The bot's icon (§8.8): one setting (`launcher_icon`) for the launcher, the teaser, the cards, the chat and the menu. */
const BOT_ICONS: { id: Exclude< NonNullable< Settings[ 'launcher_icon' ] >, 'image' >; label: string }[] = [
	{ id: 'assistant', label: __( 'Flareo logo', 'flareo' ) },
	{ id: 'face', label: __( 'Bubble face', 'flareo' ) },
	{ id: 'chat', label: __( 'Chat', 'flareo' ) },
	{ id: 'sparkles', label: __( 'Sparkles', 'flareo' ) },
	{ id: 'help', label: __( 'Help', 'flareo' ) },
];
const TABS: { id: Tab; label: string; icon: IconName }[] = [
	{ id: 'chat-box', label: __( 'Chat box', 'flareo' ), icon: 'message-circle' },
	{ id: 'agent', label: __( 'Chatbot', 'flareo' ), icon: 'sparkles-2' },
	{ id: 'human', label: __( 'Human support', 'flareo' ), icon: 'headset' },
];

/** #chat-box, #agent, #human or #setup; anything else is the first tab. */
function hashView(): Tab | 'setup' {
	const h = window.location.hash.replace( '#', '' );
	return h === 'setup' || TABS.some( ( t ) => t.id === h ) ? ( h as Tab | 'setup' ) : 'chat-box';
}

export function SettingsScreen() {
	const [ data, setData ] = useState< SettingsResponse | null >( null );
	const [ draft, setDraft ] = useState< Draft >( {} );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ view, setView ] = useState( hashView() );
	// §7.7: "Try with real AI" in the live preview. Page state only, off on every load (it costs like a question).
	const [ realAi, setRealAi ] = useState( false );

	useEffect( () => {
		const onHash = () => {
			setView( hashView() );
			window.scrollTo( 0, 0 );
		};
		window.addEventListener( 'hashchange', onHash );
		return () => window.removeEventListener( 'hashchange', onHash );
	}, [] );

	// 1.0's #setup view is the setup wizard now (1.1).
	useEffect( () => {
		if ( view === 'setup' ) window.location.replace( adminPage( 'flareo-setup' ) );
	}, [ view ] );

	// First paint uses the copy printed into the page (preloaded), so this resolves without a request.
	const [ attempt, setAttempt ] = useState( 0 );
	useEffect( () => {
		get< SettingsResponse >( '/admin/settings' )
			.then( setData )
			.catch( ( e ) => setError( errorText( e ) ) );
	}, [ attempt ] );
	const retry = () => {
		setError( '' );
		setAttempt( ( n ) => n + 1 );
	};


	if ( ! data ) {
		return <SettingsLoading error={ error } onRetry={ retry } />;
	}

	const { anthropic_key: _a, openai_key: _o, google_key: _g, compatible_key: _c, smtp_password: _p, turnstile_secret: _t, ...plain } = draft;
	const s: Settings = { ...data.settings, ...plain };
	const set: SetFn = ( key, value ) => setDraft( ( d ) => ( { ...d, [ key ]: value } ) );
	const dirty = Object.keys( draft ).length > 0;

	/** Saves the draft (or the given changes) and takes the new state from the answer. */
	const save = async ( changes: Draft = draft ): Promise< boolean > => {
		setBusy( true );
		setError( '' );
		try {
			const next = await post< SettingsResponse >( '/admin/settings', changes );
			setData( next );
			setDraft( {} ); // D34: the bar says "All changes saved"; no toast.
			return true;
		} catch ( e ) {
			// D34: the bar stays dirty; the toast sits above it until dismissed. A refusal (4xx) says what to fix, as the
			// server words it (provider not ready, test the keys first…); a network or server error is the title only.
			const err = e as ApiError;
			const status = err?.data?.status ?? 0;
			// SMM 18 §16, DSGN: a refusal drops "so try again" (retrying won't help until the owner fixes what it names).
			const why = status >= 400 && status < 500 ? new DOMParser().parseFromString( err.message ?? '', 'text/html' ).body.textContent?.trim() ?? '' : '';
			showToast( why ? { kind: 'danger', text: __( 'Couldn\'t save. Your changes are still here.', 'flareo' ), detail: why } : { kind: 'danger', text: __( 'Couldn\'t save. Your changes are still here, so try again.', 'flareo' ) } );
			return false;
		} finally {
			setBusy( false );
		}
	};

	if ( view === 'setup' ) return null;

	const tab = view;
	const props: TabProps = { data, s, set, setData, draft, dirty, busy, setBusy, setError, realAi, setRealAi };
	const live = ! data.killed && ! data.settings.admins_only;

	return (
		<Shell tab="settings">
			<LivePreview s={ s } data={ data } visible realAi={ realAi } instructions={ instructionsText( s, draft, data ) } />
			<div className="plugin__body">
				<AppNotices />
				{ error && <Notice kind="danger">{ error }</Notice> }
				<div className="columns">
					<div className="columns__main">
						<section className="card card--flush">
							<div className="card__header">
								<header className="page-header">
									<h2 className="page-header__title">{ __( 'Settings', 'flareo' ) }</h2>
									<p className="page-header__lead">{ __( 'The chat box on your site: a chatbot that answers from your content, and your team for the rest.', 'flareo' ) }</p>
								</header>
							</div>
							<nav className="tabs tabs--card tabs--nav tabs--sticky" aria-label={ __( 'Settings sections', 'flareo' ) }>
								{ TABS.map( ( t ) => (
									<a key={ t.id } className={ `tabs__tab${ t.id === tab ? ' tabs__tab--current' : '' }` } href={ `#${ t.id }` } aria-current={ t.id === tab ? 'true' : undefined }>
										<Icon name={ t.icon } />
										{ t.label }
									</a>
								) ) }
							</nav>
							<div className="card__body card__body--sections">
								{ tab === 'chat-box' && (
									<Notice kind={ data.killed ? 'warning' : 'info' }>
										<strong>{ data.killed ? __( 'The chat box is off.', 'flareo' ) : live ? __( 'The chat box is live for every visitor.', 'flareo' ) : __( 'The chat box shows to administrators only.', 'flareo' ) }</strong> { /* translators: %s: AI status sentence. */ sprintf( __( 'AI: %s', 'flareo' ), AI_STATUS[ data.ai_status ] ?? data.ai_status ) }
									</Notice>
								) }
								{ tab === 'chat-box' && <ChatBoxTab { ...props } /> }
								{ tab === 'agent' && <AgentTab { ...props } /> }
								{ tab === 'human' && <HumanTab { ...props } /> }
								<Notice kind="warning">{ __( 'The look and texts are part of every page. After you save, clear your page cache (Cloudflare or a cache plugin) so visitors see the change.', 'flareo' ) }</Notice>
							</div>
						</section>
					</div>
					<aside className="columns__aside" aria-label={ __( 'Flareo AI', 'flareo' ) }>
						<SetupCard data={ data } />
						<MakerCard />
					</aside>
				</div>
			</div>
			<SaveBar dirty={ dirty } busy={ busy } onDiscard={ () => setDraft( {} ) } onSave={ () => void save() } />
		</Shell>
	);
}

interface TabProps {
	data: SettingsResponse;
	s: Settings;
	set: SetFn;
	setData: ( d: SettingsResponse ) => void;
	draft: Draft;
	dirty: boolean;
	busy: boolean;
	setBusy: ( b: boolean ) => void;
	setError: ( e: string ) => void;
	realAi: boolean;
	setRealAi: ( on: boolean ) => void;
}

/* ------------------------------------------------------------------ Chat box */

function ChatBoxTab( { data, s, set }: TabProps ) {

	return (
		<Sections>
			<Group title={ __( 'Status', 'flareo' ) }>
				<Row label={ __( 'Chat box', 'flareo' ) } hint={ data.settings.killed_by_constant ? __( 'P21_FLAREO_DISABLED is set in wp-config.php, so the chat box is off whatever this says.', 'flareo' ) : undefined }>
					<Toggle label={ __( 'Show the chat box', 'flareo' ) } hint={ __( 'Off hides the chat box everywhere and closes the visitor API.', 'flareo' ) } checked={ s.enabled } disabled={ data.settings.killed_by_constant } onChange={ ( v ) => set( 'enabled', v ) } />
				</Row>
				<Row label={ __( 'Testing', 'flareo' ) }>
					<Toggle label={ __( 'Show to admins only', 'flareo' ) } hint={ __( 'Only administrators see the chat box. Use it to test on a live site.', 'flareo' ) } checked={ s.admins_only } onChange={ ( v ) => set( 'admins_only', v ) } />
				</Row>
			</Group>

			<Group title={ __( 'Look', 'flareo' ) } action={ <LookReset s={ s } set={ set } /> }>
				<Row label={ __( 'Name', 'flareo' ) } htmlFor="flareo-brand-name" hint={ __( 'Shown in the chat box header. Empty: the site title.', 'flareo' ) }>
					<input id="flareo-brand-name" className="field__input" type="text" maxLength={ 32 } value={ s.brand_name } onChange={ ( e ) => set( 'brand_name', e.target.value ) } />
				</Row>
				<LogoRow s={ s } set={ set } />
				<ColoursRow s={ s } set={ set } />
				<Row
					label={ __( 'Colour scheme', 'flareo' ) }
					htmlFor="flareo-scheme"
					hint={ __( 'Whether the chat box is light or dark. “Follow” matches your page\'s background, else the visitor\'s system setting.', 'flareo' ) }
				>
					<Select id="flareo-scheme" label={ __( 'Colour scheme', 'flareo' ) } value={ s.scheme } onChange={ ( v ) => set( 'scheme', v as Settings[ 'scheme' ] ) } options={ [
						{ value: 'auto', label: __( 'Follow the page', 'flareo' ) },
						{ value: 'light', label: __( 'Light', 'flareo' ) },
						{ value: 'dark', label: __( 'Dark', 'flareo' ) },
					] } />
				</Row>
				<Row label={ __( 'Font', 'flareo' ) } htmlFor="flareo-font">
					<Select id="flareo-font" label={ __( 'Font', 'flareo' ) } value={ s.font } onChange={ ( v ) => set( 'font', v as Settings[ 'font' ] ) } options={ [
						{ value: 'inherit', label: __( 'The site\'s font', 'flareo' ) },
						{ value: 'system', label: __( 'System font', 'flareo' ) },
					] } />
				</Row>
			</Group>

			<Group title={ __( 'Launcher', 'flareo' ) }>
				<Row label={ __( 'Position', 'flareo' ) } htmlFor="flareo-position" hint={ __( 'At 0 (the default), the chat tab sits right against the edge of the screen.', 'flareo' ) }>
					<div className="setting__inline">
						<Select id="flareo-position" label={ __( 'Position', 'flareo' ) } value={ s.position } onChange={ ( v ) => set( 'position', v as Settings[ 'position' ] ) } options={ [
						{ value: 'right', label: __( 'Bottom right', 'flareo' ) },
						{ value: 'left', label: __( 'Bottom left', 'flareo' ) },
					] } />
						<input className="field__input field__input--narrow" type="number" min={ 0 } max={ 200 } aria-label={ __( 'Offset from the side, px', 'flareo' ) } value={ s.offset_x } onChange={ ( e ) => set( 'offset_x', Number( e.target.value ) ) } />
						<input className="field__input field__input--narrow" type="number" min={ 0 } max={ 200 } aria-label={ __( 'Offset from the bottom, px', 'flareo' ) } value={ s.offset_y } onChange={ ( e ) => set( 'offset_y', Number( e.target.value ) ) } />
						<span className="setting__note">{ __( 'px from the side and bottom', 'flareo' ) }</span>
					</div>
				</Row>
				<Row label={ __( 'Pulse', 'flareo' ) }>
					<Toggle label={ __( 'Nudge the chat tab', 'flareo' ) } hint={ __( 'The tab nudges sideways twice as each page loads. Off for visitors who prefer less motion.', 'flareo' ) } checked={ s.launcher_pulse } onChange={ ( v ) => set( 'launcher_pulse', v ) } />
				</Row>
				<Row label={ __( 'Teaser', 'flareo' ) }>
					<Toggle label={ __( 'Show a teaser', 'flareo' ) } hint={ __( 'A short message beside the chat tab, once per visit, 3 s after the first page.', 'flareo' ) } checked={ s.teaser_enabled } onChange={ ( v ) => set( 'teaser_enabled', v ) } />
				</Row>
				{ s.teaser_enabled && <TextRow name="teaser_text" label={ __( 'Teaser text', 'flareo' ) } max={ 120 } s={ s } set={ set } defaults={ data.settings.text_defaults } help={ __( 'Emoji are fine.', 'flareo' ) } /> }
			</Group>

			<PlacementGroup data={ data } s={ s } set={ set } />

			<Group title={ __( 'Home screen', 'flareo' ) }>
				<TextRow name="greeting" label={ __( 'Greeting', 'flareo' ) } max={ 80 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
				<TextRow name="intro" label={ __( 'Intro', 'flareo' ) } max={ 160 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
			</Group>

			<Group title={ __( 'Data and privacy', 'flareo' ) }>
				<Row label={ __( 'Keep chats for', 'flareo' ) } htmlFor="flareo-retention">
					<div className="setting__inline">
						<input id="flareo-retention" className="field__input field__input--narrow" type="number" min={ 1 } max={ 3650 } value={ s.retention_days } onChange={ ( e ) => set( 'retention_days', Number( e.target.value ) ) } />
						<span className="setting__note">{ __( 'days', 'flareo' ) }</span>
					</div>
				</Row>
				<Row label={ __( 'Privacy page', 'flareo' ) } htmlFor="flareo-privacy-url">
					<input id="flareo-privacy-url" className="field__input" type="url" placeholder={ __( 'The site\'s privacy policy page', 'flareo' ) } value={ s.privacy_url } onChange={ ( e ) => set( 'privacy_url', e.target.value ) } />
				</Row>
				<Row label={ __( 'Credit', 'flareo' ) }>
					<Toggle
						label={ __( 'Show "Powered by Flareo AI"', 'flareo' ) }
						hint={ __( 'A small link to the plugin\'s page under the chat box, next to the privacy line. Off by default.', 'flareo' ) }
						checked={ !! s.powered_by }
						onChange={ ( v ) => set( 'powered_by', v ) }
					/>
				</Row>
			</Group>

			<DevPanel>
				<Row
					label={ __( 'Visitor IP from', 'flareo' ) }
					htmlFor="flareo-ip"
					hint={
						<>
							{ createInterpolateElement( __( 'Used for rate limits, never stored. Automatic reads CF-Connecting-IP only when the request comes from one of Cloudflare\'s own addresses, and the connection address otherwise, so it is safe with or without Cloudflare. Behind another proxy, a developer can pass the real IP with the <code>p21_flareo_client_ip</code> filter.', 'flareo' ), { code: <code /> } ) }{ ' ' }
							{ /* translators: 1: number of IP ranges, 2: date. */ sprintf( _n( '%1$s Cloudflare range, bundled with this version of the plugin (%2$s).', '%1$s Cloudflare ranges, bundled with this version of the plugin (%2$s).', data.cloudflare.count, 'flareo' ), data.cloudflare.count.toLocaleString(), data.cloudflare.fetched_at ) }
						</>
					}
				>
					<Select id="flareo-ip" label={ __( 'Visitor IP from', 'flareo' ) } value={ s.ip_source } onChange={ ( v ) => set( 'ip_source', v as Settings[ 'ip_source' ] ) } options={ [
						{ value: 'auto', label: __( 'Automatic (recommended)', 'flareo' ) },
						{ value: 'remote_addr', label: __( 'The connection (REMOTE_ADDR)', 'flareo' ) },
						{ value: 'cloudflare', label: __( 'Cloudflare (CF-Connecting-IP)', 'flareo' ) },
					] } />
					{ s.ip_source === 'remote_addr' && data.cloudflare.behind && (
						<Notice kind="warning">{ __( 'Requests reach this site through Cloudflare, so with this setting every visitor shares a few Cloudflare addresses and the rate limits hit everyone at once. Choose Automatic.', 'flareo' ) }</Notice>
					) }
				</Row>
			</DevPanel>
		</Sections>
	);
}

// 1.0 has one theme, "Soft" (ARCH, R3 decision 2): the Clean/Bold picker is gone. A stored `theme` stays as it is
// (for a rollback) and the chat box ignores it.

type ColourKey = 'color_bg_light' | 'color_bg_dark' | 'color_text_light' | 'color_text_dark' | 'color_light' | 'color_dark';

/** D33: the Look fields "Reset to default" puts back. Colours: empty = the chat box's default (contrast.ts COLOUR_DEFAULTS). */
const LOOK_DEFAULTS = { color_bg_light: '', color_text_light: '', color_light: '', color_bg_dark: '', color_text_dark: '', color_dark: '', scheme: 'auto', font: 'inherit' } as const;
const COLOUR_OF: Record< ColourKey, [ 'light' | 'dark', 'bg' | 'text' | 'brand' ] > = {
	color_bg_light: [ 'light', 'bg' ],
	color_text_light: [ 'light', 'text' ],
	color_light: [ 'light', 'brand' ],
	color_bg_dark: [ 'dark', 'bg' ],
	color_text_dark: [ 'dark', 'text' ],
	color_dark: [ 'dark', 'brand' ],
};

/** A Look value off its default (saved or unsaved). A colour equal to its default hex counts as the default. */
const lookChanged = ( s: Settings ) =>
	( Object.keys( LOOK_DEFAULTS ) as ( keyof typeof LOOK_DEFAULTS )[] ).some( ( k ) => {
		const v = String( s[ k ] ?? '' ).toLowerCase();
		if ( k in COLOUR_OF ) {
			const [ sc, kind ] = COLOUR_OF[ k as ColourKey ];
			return v !== '' && v !== COLOUR_DEFAULTS[ sc ][ kind ];
		}
		return v !== LOOK_DEFAULTS[ k ];
	} );

/** D33 addendum (DSGN widget-warm §4, SMM 18 §17): shown only off the defaults; a click puts the defaults in as
 *  unsaved edits (the save bar is the feedback, Discard undoes it). The button then goes away, so focus moves to the
 *  Look heading. */
function LookReset( { s, set }: { s: Settings; set: SetFn } ) {
	if ( ! lookChanged( s ) ) return null;
	return (
		<>
			<button
				type="button"
				className="button button--link"
				aria-describedby="flareo-look-reset-hint"
				onClick={ ( e ) => {
					const heading = e.currentTarget.closest( '.card__header' )?.querySelector< HTMLElement >( '.card__section-title' );
					for ( const [ k, v ] of Object.entries( LOOK_DEFAULTS ) ) if ( String( s[ k as keyof Settings ] ?? '' ) !== v ) set( k as keyof Draft, v as never );
					requestAnimationFrame( () => heading?.focus() );
				} }
			>
				{ __( 'Reset to default', 'flareo' ) }
			</button>
			<span id="flareo-look-reset-hint" className="screen-reader-text">
				{ __( 'Puts the colours and look options back to the default. Nothing changes until you save.', 'flareo' ) }
			</span>
		</>
	);
}

/**
 * The chat box's colours (#39 follow-up): Background, Text and Brand, per scheme. Only the scheme(s) the chat box
 * can show are listed: one column for Light or Dark, two for "Follow the page". Everything else in the panel
 * (tints, hovers, borders, muted text) is generated from these by the widget.
 */
function ColoursRow( { s, set }: { s: Settings; set: SetFn } ) {
	const defaults = COLOUR_DEFAULTS;
	const schemes = s.scheme === 'light' ? ( [ 'light' ] as const ) : s.scheme === 'dark' ? ( [ 'dark' ] as const ) : ( [ 'light', 'dark' ] as const );
	/** The stored colour, else the theme's own (empty = the theme's colour). */
	const value = ( key: ColourKey, scheme: 'light' | 'dark', kind: 'bg' | 'text' | 'brand' ): string => {
		const v = ( s[ key ] as string | undefined ) || '';
		return v || defaults[ scheme ][ kind ];
	};
	const rows: { label: string; tip: string; kind: 'bg' | 'text' | 'brand'; key: ( sc: 'light' | 'dark' ) => ColourKey }[] = [
		{ label: __( 'Background', 'flareo' ), tip: __( 'The chat panel. Its tints, hovers and borders are worked out from this colour.', 'flareo' ), kind: 'bg', key: ( sc ) => `color_bg_${ sc }` as ColourKey },
		{ label: __( 'Text', 'flareo' ), tip: __( 'All text in the chat panel. Muted text is a lighter mix of it.', 'flareo' ), kind: 'text', key: ( sc ) => `color_text_${ sc }` as ColourKey },
		{ label: __( 'Brand', 'flareo' ), tip: __( 'The launcher, the main buttons and the visitor’s messages. The text on it turns black or white by itself.', 'flareo' ), kind: 'brand', key: ( sc ) => `color_${ sc }` as ColourKey },
	];
	// Compact contrast check per scheme: text on background (4.5:1), text on brand (4.5:1), brand against background (3:1).
	const issues = schemes
		.map( ( sc ) => {
			const bg = value( `color_bg_${ sc }` as ColourKey, sc, 'bg' );
			const brandColour = value( `color_${ sc }` as ColourKey, sc, 'brand' );
			const out: string[] = [];
			const text = pairContrast( value( `color_text_${ sc }` as ColourKey, sc, 'text' ), bg );
			if ( text < 4.5 ) out.push( /* translators: %s: contrast ratio. */ sprintf( __( 'text %s:1', 'flareo' ), text.toFixed( 1 ) ) );
			const onBrand = onBrandContrast( brandColour );
			if ( onBrand < 4.5 ) out.push( /* translators: %s: contrast ratio. */ sprintf( __( 'text on brand %s:1', 'flareo' ), onBrand.toFixed( 1 ) ) );
			const stand = brandStandContrast( brandColour, bg ); // the fill or its ink edge
			if ( stand < 3 ) out.push( /* translators: %s: contrast ratio. */ sprintf( __( 'brand %s:1', 'flareo' ), stand.toFixed( 1 ) ) );
			return out.length ? /* translators: 1: Light or Dark, 2: list of low contrasts. */ sprintf( __( '%1$s: %2$s', 'flareo' ), sc === 'light' ? __( 'Light', 'flareo' ) : __( 'Dark', 'flareo' ), out.join( ', ' ) ) : '';
		} )
		.filter( Boolean );
	return (
		<Row
			label={ __( 'Colours', 'flareo' ) }

		>
			<div className="table-scroll">
				<table className="table colour-table">
					<thead>
						<tr>
							<th className="table__head-cell">
								<span className="screen-reader-text">{ __( 'Colour', 'flareo' ) }</span>
							</th>
							{ schemes.map( ( sc ) => (
								<th key={ sc } className="table__head-cell">
									{ sc === 'light' ? __( 'Light', 'flareo' ) : __( 'Dark', 'flareo' ) }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( r ) => (
							<tr key={ r.label } className="table__row">
								<th className="table__cell" scope="row">
									<span className="cluster">
										{ r.label }
										<span className="tooltip" data-tip={ r.tip } tabIndex={ 0 } aria-label={ r.tip } role="img">
											<Icon name="info-circle" />
										</span>
									</span>
								</th>
								{ schemes.map( ( sc ) => {
									const key = r.key( sc );
									const v = value( key, sc, r.kind );
									return (
										<td key={ sc } className="table__cell">
											<span className="cluster">
												<input type="color" aria-label={ /* translators: 1: colour name, 2: light or dark. */ sprintf( __( '%1$s, %2$s mode', 'flareo' ), r.label, sc === 'light' ? __( 'light', 'flareo' ) : __( 'dark', 'flareo' ) ) } value={ v } onChange={ ( e ) => set( key, e.target.value ) } />
												<span className="setting__note">{ v }</span>
											</span>
										</td>
									);
								} ) }
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
			{ issues.length > 0 && (
				<Notice kind="warning">
					<strong>{ __( 'Low contrast', 'flareo' ) }</strong> · { issues.join( ' · ' ) }
				</Notice>
			) }
		</Row>
	);
}

/* ---------------------------------------------------------------- Chatbot */

function AgentTab( { data, s, set, draft, dirty, realAi, setRealAi }: TabProps ) {

	return (
		<Sections>
			{ data.ai_status && data.ai_status !== 'ai_off' && (
				<Notice kind="warning">
					<strong>{ __( 'Visitors don\'t see the chatbot yet.', 'flareo' ) }</strong> { AI_STATUS[ data.ai_status ] ?? data.ai_status } { __( 'Until then the chat box offers only “Talk to a human”, so the chatbot\'s name and avatar don\'t show.', 'flareo' ) }
				</Notice>
			) }
			<Group title={ __( 'Status', 'flareo' ) }>
				<Row label={ __( 'AI answers', 'flareo' ) }>
					<Toggle label={ __( 'Answer with AI', 'flareo' ) } hint={ __( 'The chatbot answers visitors from your content.', 'flareo' ) } checked={ s.ai_enabled } onChange={ ( v ) => set( 'ai_enabled', v ) } />
				</Row>
			</Group>

			<Group title={ __( 'Identity', 'flareo' ) }>
				<Row label={ __( 'Name', 'flareo' ) } htmlFor="flareo-bot-name" hint={ __( 'Shown in the chat with an “AI” badge, on its home card and in the teaser.', 'flareo' ) }>
					<input id="flareo-bot-name" className="field__input" type="text" maxLength={ 30 } placeholder="Assistant" value={ s.bot_name } onChange={ ( e ) => set( 'bot_name', e.target.value ) } />
				</Row>
				<BotIconRow data={ data } s={ s } set={ set } />
			</Group>

			<Group title={ __( 'Voice input', 'flareo' ) }>
				<Row label={ __( 'Voice input (dictation)', 'flareo' ) }>
					<Toggle
						label={ __( 'Let visitors dictate their question', 'flareo' ) }
						hint={ __( 'Adds a microphone button to the AI chat. The visitor\'s browser turns speech into text, and nothing is sent until they press Send. In Chrome and Edge the audio is processed by the browser maker (Google or Microsoft); this site never receives it. Not available in Firefox.', 'flareo' ) }
						checked={ s.voice_input }
						onChange={ ( v ) => set( 'voice_input', v ) }
					/>
				</Row>
			</Group>

			<InstructionsGroup data={ data } draft={ draft } s={ s } set={ set } realAi={ realAi } setRealAi={ setRealAi } />

			<Group title={ __( 'Connection', 'flareo' ) }>
				<ProviderPicker data={ data } s={ s } set={ set } streamTest={ <StreamTest /> } />
			</Group>

			<Group title={ __( 'Knowledge', 'flareo' ) }>
				<Row label={ __( 'Answer from', 'flareo' ) } hint={ __( 'The knowledge base, plus the published, public posts of the types you pick. Password-protected posts are left out.', 'flareo' ) }>
					<div className="stack stack--tight">
						{ /* §7.6: always on, the bot's base source; entries are managed under Flareo AI → Knowledge. */ }
						<Check
							label={ __( 'Knowledge base', 'flareo' ) }
							hint={ /* translators: %s: number of active entries. */ sprintf( _n( 'always on, %s active entry', 'always on, %s active entries', data.knowledge?.active ?? 0, 'flareo' ), ( data.knowledge?.active ?? 0 ).toLocaleString() ) }
							checked
							disabled
							onChange={ () => undefined }
						/>
						{ data.post_types.map( ( t ) => (
							<Check key={ t.name } label={ t.label } hint={ /* translators: 1: post type name, 2: number of published posts. */ sprintf( __( '%1$s, %2$d published', 'flareo' ), t.name, t.published ) } checked={ s.sources.includes( t.name ) } onChange={ ( on ) => set( 'sources', on ? [ ...s.sources, t.name ] : s.sources.filter( ( x ) => x !== t.name ) ) } />
						) ) }
					</div>
				</Row>
				<SearchRows s={ s } set={ set } ix={ data.index } />
				<Row label={ __( 'Index', 'flareo' ) } hint={ createInterpolateElement( __( 'Details on the <a>Knowledge</a> screen.', 'flareo' ), { a: <a href={ chatbotUrl( 'knowledge' ) } /> } ) }>
					<IndexPanel initial={ data.index } provider={ s.provider } compact />
				</Row>
			</Group>

			<Group title={ __( 'Texts', 'flareo' ) }>
				<TextRow name="bot_card_title" label={ __( 'Home card title', 'flareo' ) } max={ 40 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
				<TextRow name="bot_card_text" label={ __( 'Home card text', 'flareo' ) } max={ 80 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
				<TextRow name="bot_intro" label={ __( 'Intro message', 'flareo' ) } max={ 300 } long s={ s } set={ set } defaults={ data.settings.text_defaults } help={ __( 'The first message of every new chat. Never sent to the AI or stored.', 'flareo' ) } />
				<TextRow name="continue_card_title" label={ __( '“Continue” title', 'flareo' ) } max={ 40 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
				<TextRow name="privacy_text_ai" label={ __( 'Privacy line', 'flareo' ) } max={ 200 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
			</Group>

			<div className="card__well">
				{ createInterpolateElement( __( 'In the texts: <bot/> is the chatbot\'s name, <product/> the site name, <days/> how long chats are kept.', 'flareo' ), { bot: <code>{ '{bot_name}' }</code>, product: <code>{ '{product}' }</code>, days: <code>{ '{days}' }</code> } ) }
			</div>

			<Group title={ __( 'Pricing and cost', 'flareo' ) }>
				<Row label={ __( 'Pricing page', 'flareo' ) } htmlFor="flareo-pricing" hint={ __( 'The chatbot links it for pricing and billing questions and offers a person. Empty: it always offers a person.', 'flareo' ) }>
					<input id="flareo-pricing" className="field__input" type="url" placeholder="https://" value={ s.pricing_url } onChange={ ( e ) => set( 'pricing_url', e.target.value ) } />
				</Row>
				<UsageRows saved={ data } />
			</Group>

		</Sections>
	);
}

/** Chat box header logo: picked from the Media Library and stored as its URL (logo_url). None = no icon. */
function LogoRow( { s, set }: { s: Settings; set: SetFn } ) {
	const media = ( window as unknown as { wp?: { media?: ( o: object ) => MediaFrame } } ).wp?.media;
	const pick = () => {
		if ( ! media ) {
			return;
		}
		const frame = media( { title: __( 'Chat box logo', 'flareo' ), library: { type: 'image' }, multiple: false } );
		frame.on( 'select', () => {
			const a = frame.state().get( 'selection' ).first().toJSON();
			set( 'logo_url', a.url );
		} );
		frame.open();
	};
	return (
		<Row label={ __( 'Logo', 'flareo' ) } hint={ __( 'Shown next to the name in the chat box header, 24 px. Square images work best. None: just the name.', 'flareo' ) }>
			<div className="setting__inline">
				{ s.logo_url ? <img className="logo-preview" src={ s.logo_url } alt="" width={ 32 } height={ 32 } /> : <span className="badge">{ __( 'No logo', 'flareo' ) }</span> }
				{ media ? (
					<button type="button" className="button" onClick={ pick }>
						{ s.logo_url ? __( 'Change image', 'flareo' ) : __( 'Choose image', 'flareo' ) }
					</button>
				) : (
					<span className="setting__note">{ __( 'You need permission to upload files to choose an image.', 'flareo' ) }</span>
				) }
				{ s.logo_url ? (
					<button type="button" className="button button--link" onClick={ () => set( 'logo_url', '' ) }>
						{ __( 'Remove', 'flareo' ) }
					</button>
				) : null }
			</div>
		</Row>
	);
}

type MediaFrame = { on: ( event: string, cb: () => void ) => void; open: () => void; state: () => { get: ( k: string ) => { first: () => { toJSON: () => { id: number; url: string; sizes?: { thumbnail?: { url: string } } } } } } };

function BotIconRow( { data, s, set }: { data: SettingsResponse; s: Settings; set: SetFn } ) {
	const [ preview, setPreview ] = useState( data.bot_avatar.preview );
	useEffect( () => setPreview( data.bot_avatar.preview ), [ data.bot_avatar.preview ] );
	const media = ( window as unknown as { wp?: { media?: ( o: object ) => MediaFrame } } ).wp?.media;
	const icon = s.launcher_icon || 'assistant';
	const pick = () => {
		if ( ! media ) {
			return;
		}
		const frame = media( { title: __( 'Bot icon', 'flareo' ), library: { type: 'image' }, multiple: false } );
		frame.on( 'select', () => {
			const a = frame.state().get( 'selection' ).first().toJSON();
			const thumb = a.sizes?.thumbnail?.url || a.url;
			pickedThumbs.set( a.id, thumb ); // The live preview shows it before Save.
			set( 'bot_avatar', a.id );
			set( 'launcher_icon', 'image' );
			setPreview( thumb );
		} );
		frame.open();
	};
	const unsaved = s.bot_avatar !== data.settings.bot_avatar;
	const image = s.bot_avatar ? preview || data.bot_avatar.url : '';
	let hint: string = __( 'Used everywhere the bot appears: the chat button, the teaser, the home cards, the chat and next to each answer, and the top of these settings.', 'flareo' );
	if ( 'image' === icon ) {
		hint = ! s.bot_avatar ? __( 'Choose an image from the Media Library. Square images work best.', 'flareo' ) : unsaved ? __( 'Save to make the copy the chat box uses (96×96, kept on this site).', 'flareo' ) : data.bot_avatar.message;
	}
	return (
		<Row label={ __( 'Bot icon', 'flareo' ) } hint={ hint }>
			<div className="setting__inline" role="radiogroup" aria-label={ __( 'Bot icon', 'flareo' ) }>
				{ BOT_ICONS.map( ( o ) => (
					<label key={ o.id } className="radio">
						<input className="radio__input" type="radio" name="flareo-bot-icon" checked={ icon === o.id } onChange={ () => set( 'launcher_icon', o.id ) } />
						<span className="cluster">
							<img className="avatar avatar--sm" src={ data.bot_icons[ o.id ] } alt="" width={ 24 } height={ 24 } />
							{ o.label }
						</span>
					</label>
				) ) }
				<label className="radio">
					<input
						className="radio__input"
						type="radio"
						name="flareo-bot-icon"
						checked={ icon === 'image' }
						onChange={ () => {
							set( 'launcher_icon', 'image' );
							if ( ! s.bot_avatar ) {
								pick();
							}
						} }
					/>
					<span className="cluster">
						{ image ? <img className="avatar avatar--sm" src={ image } alt="" width={ 24 } height={ 24 } /> : null }
						{ __( 'Upload image', 'flareo' ) }
					</span>
				</label>
				{ 'image' === icon ? (
					media ? (
						<button type="button" className="button" onClick={ pick }>
							{ s.bot_avatar ? __( 'Change image', 'flareo' ) : __( 'Choose image', 'flareo' ) }
						</button>
					) : (
						<span className="setting__note">{ __( 'You need permission to upload files to choose an image.', 'flareo' ) }</span>
					)
				) : null }
			</div>
		</Row>
	);
}

/**
 * "Test streaming" (§8.3): reads a canned 5-second stream from this server and compares when the
 * first part arrived with when the last did. Together means a proxy or the server buffers responses.
 */
function StreamTest() {
	const [ state, setState ] = useState< { kind: 'idle' | 'running' | 'ok' | 'buffered' | 'error'; text: string } >( { kind: 'idle', text: '' } );

	const run = async () => {
		setState( { kind: 'running', text: '' } );
		const started = performance.now();
		let first = 0;
		let parts = 0;
		try {
			const res = await fetch( `${ window.FlareoAdmin.restRoot }admin/stream-test`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': window.FlareoAdmin.nonce, Accept: 'text/event-stream' },
			} );
			if ( ! res.ok || ! ( res.headers.get( 'content-type' ) || '' ).includes( 'text/event-stream' ) ) {
				throw new Error( /* translators: 1: HTTP status, 2: content type. */ sprintf( __( 'The server answered %1$s %2$s', 'flareo' ), String( res.status ), res.headers.get( 'content-type' ) || '' ) );
			}
			const reader = res.body!.getReader();
			const decoder = new TextDecoder();
			for ( ;; ) {
				const { done, value } = await reader.read();
				if ( done ) {
					break;
				}
				const chunk = decoder.decode( value, { stream: true } );
				const found = ( chunk.match( /event: delta/g ) || [] ).length;
				if ( found && ! first ) {
					first = performance.now() - started;
				}
				parts += found;
			}
			const total = performance.now() - started;
			/* translators: %s: seconds. */
			const sec = ( ms: number ) => sprintf( __( '%s s', 'flareo' ), ( ms / 1000 ).toFixed( 1 ) );
			if ( parts >= 10 && first < total - 2500 ) {
				setState( { kind: 'ok', text: /* translators: 1: time to the first part, 2: number of parts, 3: total time. */ sprintf( __( 'Streaming works: first part after %1$s, all %2$s parts after %3$s.', 'flareo' ), sec( first ), String( parts ), sec( total ) ) } );
			} else {
				setState( {
					kind: 'buffered',
					/* translators: 1: time to the first part, 2: total time. */
					text: sprintf( __( 'Your server or proxy buffers responses: answers will appear all at once. First part after %1$s, last after %2$s. Check: nginx "fastcgi_buffering off" or honouring X-Accel-Buffering; Apache mod_deflate or mod_proxy_fcgi flushpackets; LiteSpeed "X-LiteSpeed-Cache-Control: no-cache" and its response buffering; a Cloudflare rule that compresses or caches /wp-json/.', 'flareo' ), sec( first ), sec( total ) ),
				} );
			}
		} catch ( e ) {
			setState( { kind: 'error', text: /* translators: %s: error message. */ sprintf( __( 'The test could not run: %s', 'flareo' ), e instanceof Error ? e.message : String( e ) ) } );
		}
	};

	return (
		<>
			<div className="setting__inline">
				<button type="button" className="button" onClick={ run } disabled={ state.kind === 'running' }>
					{ state.kind === 'running' ? __( 'Testing…', 'flareo' ) : __( 'Test streaming', 'flareo' ) }
				</button>
				{ state.kind === 'running' ? <Spinner /> : <span className="setting__note">{ __( '5 seconds, no AI, no cost.', 'flareo' ) }</span> }
			</div>
			{ state.text && <Notice kind={ state.kind === 'ok' ? 'success' : 'warning' }>{ state.text }</Notice> }
		</>
	);
}

/* ----------------------------------------------------------- Human support */

function HumanTab( { data, s, set, setData, draft, dirty }: TabProps ) {
	return (
		<Sections>
			<Group title={ __( 'Status', 'flareo' ) }>
				<Row label={ __( 'Talk to a human', 'flareo' ) }>
					<Toggle label={ __( 'Let visitors reach the team', 'flareo' ) } hint={ __( 'Visitors can leave a message, and it is emailed to the team.', 'flareo' ) } checked={ s.human_enabled } onChange={ ( v ) => set( 'human_enabled', v ) } />
				</Row>
			</Group>

			<TeamGroup initial={ data.team } s={ s } set={ set } onTeam={ ( team ) => setData( { ...data, team } ) } />

			<Group title={ __( 'Handoff email', 'flareo' ) }>
				<Row label={ __( 'Send handoffs to', 'flareo' ) } htmlFor="flareo-support-email" hint={ __( 'Replies go to the visitor (Reply-To). Empty: the site admin email.', 'flareo' ) }>
					<input id="flareo-support-email" className="field__input" type="email" placeholder={ data.settings.support_email_effective } value={ s.support_email } onChange={ ( e ) => set( 'support_email', e.target.value ) } />
				</Row>
			</Group>

			<MailGroup data={ data } s={ s } draft={ draft } set={ set } dirty={ dirty } />

			<SpamGroup data={ data } s={ s } draft={ draft } set={ set } dirty={ dirty } />

			<Group title={ __( 'Texts', 'flareo' ) }>
				<TextRow name="human_card_title" label={ __( 'Home card title', 'flareo' ) } max={ 40 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
				<TextRow name="human_reply_text" label={ __( 'Home card text', 'flareo' ) } max={ 40 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
				<TextRow name="continue_human_title" label={ __( '“Continue” title', 'flareo' ) } max={ 40 } s={ s } set={ set } defaults={ data.settings.text_defaults } help={ __( 'For a chat sent to the team.', 'flareo' ) } />
				<TextRow name="privacy_text_human" label={ __( 'Privacy line', 'flareo' ) } max={ 200 } s={ s } set={ set } defaults={ data.settings.text_defaults } />
			</Group>
		</Sections>
	);
}

/**
 * Spam protection (§10b): optional Cloudflare Turnstile on the handoff form. The switch stays off until
 * both keys are saved and "Test keys" has accepted the secret.
 */
function SpamGroup( { data, s, set, draft, dirty }: Pick< TabProps, 'data' | 's' | 'set' | 'draft' | 'dirty' > ) {
	const [ test, setTest ] = useState< { ok: boolean; codes: string[] } | null >( null );
	const [ testing, setTesting ] = useState( false );
	const secret = s.turnstile_secret;
	const keysChanged = draft.turnstile_site_key !== undefined || ( draft.turnstile_secret ?? '' ) !== '';
	const run = async () => {
		setTesting( true );
		try {
			setTest( await post< { ok: boolean; codes: string[] } >( '/admin/turnstile/test' ) );
		} catch ( e ) {
			setTest( { ok: false, codes: [ errorText( e ) ] } );
		} finally {
			setTesting( false );
		}
	};
	const ready = !! data.settings.turnstile_site_key && secret.set && ( test?.ok ?? data.settings.turnstile_enabled );
	return (
		<Group title={ __( 'Spam protection', 'flareo' ) }>
			<Row label={ __( 'Cloudflare Turnstile', 'flareo' ) }>
				<Toggle
					label={ __( 'Protect the form with Cloudflare Turnstile', 'flareo' ) }
					hint={ ready || s.turnstile_enabled ? __( 'Visitors confirm they are human before the message is sent.', 'flareo' ) : __( 'Save both keys and test them first.', 'flareo' ) }
					checked={ s.turnstile_enabled }
					disabled={ ! s.turnstile_enabled && ( ! ready || keysChanged ) }
					onChange={ ( v ) => set( 'turnstile_enabled', v ) }
				/>
			</Row>
			<Row
				label={ __( 'Site key', 'flareo' ) }
				htmlFor="flareo-ts-site"
				hint={
					<>
						{ createInterpolateElement( __( 'In the <link>Cloudflare Turnstile dashboard</link>, create a widget for your domain and paste both keys.', 'flareo' ), { link: <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noreferrer" /> } ) }
					</>
				}
			>
				<input id="flareo-ts-site" className="field__input field__input--wide" type="text" autoComplete="off" spellCheck={ false } placeholder="0x…" value={ s.turnstile_site_key } onChange={ ( e ) => set( 'turnstile_site_key', e.target.value.trim() ) } />
			</Row>
			<Row label={ __( 'Secret key', 'flareo' ) } htmlFor="flareo-ts-secret" hint={ secret.source === 'constant' ? undefined : __( 'Stored encrypted. It is never shown again or sent to the browser. P21_FLAREO_TURNSTILE_SECRET in wp-config.php overrides it.', 'flareo' ) }>
				{ secret.source === 'unreadable' && <Notice kind="warning">{ __( 'The saved secret can\'t be read (the site\'s security keys changed). Paste it again.', 'flareo' ) }</Notice> }
				{ secret.source === 'constant' ? (
					<p className="setting__note">{ /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Set in wp-config.php (…%s).', 'flareo' ), secret.last4 ) }</p>
				) : (
					<input id="flareo-ts-secret" className="field__input field__input--wide" type="password" autoComplete="new-password" placeholder={ secret.set ? /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Saved (…%s). Type to replace.', 'flareo' ), secret.last4 ) : __( 'Paste the secret key', 'flareo' ) } value={ draft.turnstile_secret ?? '' } onChange={ ( e ) => set( 'turnstile_secret', e.target.value ) } />
				) }
			</Row>
			<Row label={ __( 'Test', 'flareo' ) }>
				<div className="setting__inline">
					<button type="button" className="button" disabled={ testing || dirty || ! data.settings.turnstile_site_key || ! secret.set } onClick={ run }>
						{ testing ? __( 'Testing…', 'flareo' ) : __( 'Test keys', 'flareo' ) }
					</button>
					{ dirty && <span className="field__hint">{ __( 'Save first.', 'flareo' ) }</span> }
				</div>
				{ test && ( test.ok ? <Notice kind="success">{ __( 'Secret accepted.', 'flareo' ) }</Notice> : <Notice kind="danger">{ /* translators: %s: Cloudflare's error codes. */ sprintf( __( 'Cloudflare refused it: %s.', 'flareo' ), test.codes.join( ', ' ) || __( 'no reason given', 'flareo' ) ) }</Notice> ) }
			</Row>
			<Row label={ __( 'Appearance', 'flareo' ) } htmlFor="flareo-ts-look">
				<Select id="flareo-ts-look" label={ __( 'Appearance', 'flareo' ) } value={ s.turnstile_appearance } onChange={ ( v ) => set( 'turnstile_appearance', v as Settings[ 'turnstile_appearance' ] ) } options={ [
						{ value: 'auto', label: __( 'Auto (follow the chat box)', 'flareo' ) },
						{ value: 'light', label: __( 'Light', 'flareo' ) },
						{ value: 'dark', label: __( 'Dark', 'flareo' ) },
					] } />
			</Row>
		</Group>
	);
}

/**
 * Who answers "Talk to a human" (§8.4). Authors and above only; drag the handle or use
 * Move up / Move down to order (the first three show in the chat box). Saving grants them the reply capability.
 */
function TeamGroup( { initial, s, set, onTeam }: { initial: TeamMember[]; s: Settings; set: SetFn; onTeam: ( team: TeamMember[] ) => void } ) {
	const [ members, setMembers ] = useState< TeamMember[] >( initial );
	const [ search, setSearch ] = useState( '' );
	const [ results, setResults ] = useState< TeamMember[] >( [] );
	const [ dragging, setDragging ] = useState< number | null >( null );
	const [ refreshing, setRefreshing ] = useState( false );
	const [ refreshError, setRefreshError ] = useState( '' );
	const unsaved = members.map( ( m ) => m.id ).join( ',' ) !== initial.map( ( m ) => m.id ).join( ',' );

	useEffect( () => setMembers( initial ), [ initial ] );
	useEffect( () => {
		const t = window.setTimeout( () => {
			get< TeamMember[] >( `/admin/team/candidates?search=${ encodeURIComponent( search ) }` )
				.then( setResults )
				.catch( () => setResults( [] ) );
		}, 250 );
		return () => window.clearTimeout( t );
	}, [ search ] );

	const refreshAvatars = async () => {
		setRefreshing( true );
		setRefreshError( '' );
		try {
			onTeam( await post< TeamMember[] >( '/admin/team/refresh-avatars' ) );
		} catch ( e ) {
			setRefreshError( errorText( e ) );
		} finally {
			setRefreshing( false );
		}
	};

	const update = ( next: TeamMember[] ) => {
		setMembers( next );
		set( 'team', next.map( ( m ) => m.id ) );
	};
	const move = ( from: number, to: number ) => {
		if ( to < 0 || to >= members.length || from === to ) {
			return;
		}
		const next = [ ...members ];
		const [ m ] = next.splice( from, 1 );
		next.splice( to, 0, m );
		update( next );
	};
	const chosen = new Set( members.map( ( m ) => m.id ) );
	const candidates = results.filter( ( r ) => ! chosen.has( r.id ) ).slice( 0, 8 );

	return (
		<div className="stack">
			<h3 className="card__section-title">{ __( 'Team', 'flareo' ) }</h3>
			<p className="field__hint">{ __( 'Who answers “Talk to a human”. The first three show in the chat box, in this order: drag a row to change it. Each person sets their chat name and avatar in Users → Profile → Flareo AI.', 'flareo' ) }</p>
			{ members.length === 0 ? (
				<p className="setting__note">{ __( 'No one yet. Add Authors, Editors or Administrators below.', 'flareo' ) }</p>
			) : (
				<div className="table-scroll">
					<table className="table">
						<thead>
							<tr>
								<th className="table__head-cell">
									<span hidden>{ __( 'Order', 'flareo' ) }</span>
								</th>
								<th className="table__head-cell">{ __( 'Person', 'flareo' ) }</th>
								<th className="table__head-cell">{ __( 'Role', 'flareo' ) }</th>
								<th className="table__head-cell">{ __( 'Avatar', 'flareo' ) }</th>
								<th className="table__head-cell">
									<span hidden>{ __( 'Remove', 'flareo' ) }</span>
								</th>
							</tr>
						</thead>
						<tbody>
							{ members.map( ( m, i ) => (
								<tr
									key={ m.id }
									className="table__row"
									draggable
									onDragStart={ () => setDragging( i ) }
									onDragEnd={ () => setDragging( null ) }
									onDragOver={ ( e ) => e.preventDefault() }
									onDrop={ () => {
										if ( dragging !== null ) {
											move( dragging, i );
										}
										setDragging( null );
									} }
								>
									<td className="table__cell" aria-label={ /* translators: %s: person's name. */ sprintf( __( 'Drag to reorder %s', 'flareo' ), m.name ) }>
										<Icon name="grip-vertical" />
									</td>
									<td className="table__cell">
										<span className="cluster">
											<img className="avatar avatar--sm" src={ m.avatar } alt="" width={ 24 } height={ 24 } />
											<span>
												<strong>{ m.name }</strong> <span className="setting__note">{ /* translators: %s: chat name. */ sprintf( __( 'as “%s”', 'flareo' ), m.chat_name ) }</span>
											</span>
										</span>
									</td>
									<td className="table__cell table__cell--muted">{ m.role }</td>
									<td className="table__cell">
										<AvatarBadge m={ m } />
									</td>
									<td className="table__cell">
										<button type="button" className="button button--link" aria-label={ /* translators: %s: person's name. */ sprintf( __( 'Remove %s', 'flareo' ), m.name ) } onClick={ () => update( members.filter( ( x ) => x.id !== m.id ) ) }>
											{ __( 'Remove', 'flareo' ) }
										</button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			{ members.length > 0 && (
				<div className="setting__inline">
					<button type="button" className="button" disabled={ refreshing || unsaved } onClick={ refreshAvatars }>
						{ refreshing ? __( 'Refreshing…', 'flareo' ) : __( 'Refresh avatars', 'flareo' ) }
					</button>
					<span className="setting__note">{ unsaved ? __( 'Save the team first.', 'flareo' ) : __( 'The chat box keeps its own copies. They also refresh on save and daily.', 'flareo' ) }</span>
				</div>
			) }
			{ refreshError && <Notice kind="danger">{ refreshError }</Notice> }
			<div className="settings">
				<Row label={ __( 'Add', 'flareo' ) } htmlFor="flareo-team-search">
					<div className="field">
						<input id="flareo-team-search" className="field__input field__input--search" type="search" placeholder={ __( 'Search Authors and above', 'flareo' ) } value={ search } onChange={ ( e ) => setSearch( e.target.value ) } />
					</div>
					{ candidates.length > 0 && (
						<div className="table-scroll">
							<table className="table">
								<tbody>
									{ candidates.map( ( r ) => (
										<tr key={ r.id } className="table__row">
											<td className="table__cell">
												<span className="cluster">
													<img className="avatar avatar--sm" src={ r.avatar } alt="" width={ 24 } height={ 24 } />
													{ r.name }
												</span>
											</td>
											<td className="table__cell table__cell--muted">{ r.role }</td>
											<td className="table__cell">
												<button type="button" className="button button--small" onClick={ () => update( [ ...members, r ] ) }>
													{ __( 'Add', 'flareo' ) }
												</button>
											</td>
										</tr>
									) ) }
								</tbody>
							</table>
						</div>
					) }
				</Row>
				<Row label={ __( 'Team avatars', 'flareo' ) }>
					<Toggle label={ __( 'Show team avatars', 'flareo' ) } hint={ __( 'Pictures and first names next to “Talk to a human”. Only copies kept on this site, never Gravatar links.', 'flareo' ) } checked={ s.team_avatars } onChange={ ( v ) => set( 'team_avatars', v ) } />
				</Row>
			</div>
		</div>
	);
}

/**
 * The chat box's copy of a member's avatar: one badge. The detail (source, last refresh, reason)
 * shows only when something went wrong. When there is a copy, the browser loads it here too:
 * if that fails, the chat box cannot show it either.
 */
function AvatarBadge( { m }: { m: TeamMember } ) {
	const [ loadFailed, setLoadFailed ] = useState( false );
	useEffect( () => setLoadFailed( false ), [ m.avatar_copy ] );
	if ( m.avatar_message === undefined ) {
		return null;
	}
	const st = m.avatar_status;
	const bad = loadFailed || !! ( st && ( st.result === 'failed' || st.result === 'kept' ) );
	const label = bad ? __( 'Problem', 'flareo' ) : m.avatar_copy ? __( 'Picture', 'flareo' ) : st ? __( 'Initials', 'flareo' ) : __( 'Not made yet', 'flareo' );
	return (
		<span className="stack stack--tight">
			<span className="setting__inline">
				<span className={ bad ? 'badge badge--danger' : m.avatar_copy ? 'badge badge--success' : 'badge' }>{ label }</span>
			</span>
			{ bad && (
				<span className="setting__note">
					{ m.avatar_message }
					{ loadFailed ? ' ' + __( 'The image failed to load in the browser.', 'flareo' ) : '' }
				</span>
			) }
			{ m.avatar_copy ? <img src={ m.avatar_copy } alt="" width={ 1 } height={ 1 } hidden onError={ () => setLoadFailed( true ) } onLoad={ () => setLoadFailed( false ) } /> : null }
		</span>
	);
}

const STEP_LABELS: Record< CheckStep[ 'step' ], string > = {
	dns: 'DNS',
	tcp: __( 'TCP connect', 'flareo' ),
	greeting: __( 'Server greeting', 'flareo' ),
	tls: __( 'TLS and certificate', 'flareo' ),
	auth: __( 'Login (AUTH)', 'flareo' ),
};

function MailGroup( { data, s, draft, set, dirty }: { data: SettingsResponse; s: Settings; draft: Draft; set: SetFn; dirty: boolean } ) {
	const [ report, setReport ] = useState< CheckStep[] | null >( null );
	const [ message, setMessage ] = useState< { kind: 'success' | 'danger'; text: string } | null >( null );
	const [ running, setRunning ] = useState( '' );
	const smtp = s.mail_transport === 'smtp';
	const mail = data.mail;

	const check = async () => {
		setRunning( 'check' );
		setMessage( null );
		try {
			const r = await post< { ok: boolean; steps: CheckStep[] } >( '/admin/mail/check' );
			setReport( r.steps );
		} catch ( e ) {
			setMessage( { kind: 'danger', text: errorText( e ) } );
		} finally {
			setRunning( '' );
		}
	};
	const test = async () => {
		setRunning( 'test' );
		setMessage( null );
		try {
			const r = await post< { sent: boolean; to: string; status: { last_error: string } } >( '/admin/mail/test' );
			setMessage( r.sent ? { kind: 'success', text: /* translators: %s: email address. */ sprintf( __( 'Test email sent to %s.', 'flareo' ), r.to ) } : { kind: 'danger', text: /* translators: %s: mail error. */ sprintf( __( 'The test email failed: %s', 'flareo' ), r.status.last_error ) } );
		} catch ( e ) {
			setMessage( { kind: 'danger', text: errorText( e ) } );
		} finally {
			setRunning( '' );
		}
	};

	return (
		<Group title={ __( 'Sending email', 'flareo' ) }>
			<Row label={ __( 'Send with', 'flareo' ) } htmlFor="flareo-transport" hint={ __( 'SMTP applies to this plugin\'s emails only; other emails on the site are not affected.', 'flareo' ) }>
				<Select id="flareo-transport" label={ __( 'Send with', 'flareo' ) } value={ s.mail_transport } onChange={ ( v ) => set( 'mail_transport', v as Settings[ 'mail_transport' ] ) } options={ [
						{ value: 'php', label: __( 'WordPress mail (as the site is set up)', 'flareo' ) },
						{ value: 'smtp', label: __( 'SMTP (built in)', 'flareo' ) },
					] } />
			</Row>
			{ smtp && (
				<>
					<Row label={ __( 'Host', 'flareo' ) } htmlFor="flareo-smtp-host">
						<input id="flareo-smtp-host" className="field__input" type="text" placeholder="smtp.example.com" value={ s.smtp_host } onChange={ ( e ) => set( 'smtp_host', e.target.value ) } />
					</Row>
					<Row label={ __( 'Port and encryption', 'flareo' ) } htmlFor="flareo-smtp-port">
						<div className="setting__inline">
							<input id="flareo-smtp-port" className="field__input field__input--narrow" type="number" min={ 1 } max={ 65535 } value={ s.smtp_port } onChange={ ( e ) => set( 'smtp_port', Number( e.target.value ) ) } />
							<Select id="flareo-smtp-encryption" label={ __( 'Encryption', 'flareo' ) } ariaLabel={ __( 'Encryption', 'flareo' ) } value={ s.smtp_encryption } onChange={ ( v ) => set( 'smtp_encryption', v as Settings[ 'smtp_encryption' ] ) } options={ [
						{ value: 'starttls', label: __( 'STARTTLS (usually 587)', 'flareo' ) },
						{ value: 'ssl', label: __( 'SSL/TLS (usually 465)', 'flareo' ) },
						{ value: 'none', label: __( 'None', 'flareo' ) },
					] } />
						</div>
					</Row>
					<Row label={ __( 'Authentication', 'flareo' ) }>
						<Toggle label={ __( 'Use a username and password', 'flareo' ) } checked={ s.smtp_auth } onChange={ ( v ) => set( 'smtp_auth', v ) } />
					</Row>
					{ s.smtp_auth && (
						<>
							<Row label={ __( 'Username', 'flareo' ) } htmlFor="flareo-smtp-user">
								<input id="flareo-smtp-user" className="field__input" type="text" autoComplete="off" value={ s.smtp_username } onChange={ ( e ) => set( 'smtp_username', e.target.value ) } />
							</Row>
							<Row label={ __( 'Password', 'flareo' ) } htmlFor="flareo-smtp-pass" hint={ s.smtp_password.source === 'constant' ? undefined : __( 'Stored encrypted and never shown again. You can define P21_FLAREO_SMTP_PASSWORD in wp-config.php instead.', 'flareo' ) }>
								{ s.smtp_password.source === 'constant' ? (
									<p className="setting__note">{ __( 'Set in wp-config.php (P21_FLAREO_SMTP_PASSWORD).', 'flareo' ) }</p>
								) : (
									<input id="flareo-smtp-pass" className="field__input field__input--wide" type="password" autoComplete="new-password" placeholder={ s.smtp_password.set ? __( 'Saved. Type to replace.', 'flareo' ) : __( 'SMTP password or key', 'flareo' ) } value={ draft.smtp_password ?? '' } onChange={ ( e ) => set( 'smtp_password', e.target.value ) } />
								) }
							</Row>
						</>
					) }
					<Row label={ __( 'From', 'flareo' ) } htmlFor="flareo-from" hint={ __( 'Replies always go to the visitor (Reply-To).', 'flareo' ) }>
						<div className="setting__inline">
							<input id="flareo-from" className="field__input" type="email" placeholder="help@example.com" value={ s.mail_from_email } onChange={ ( e ) => set( 'mail_from_email', e.target.value ) } />
							<input className="field__input" type="text" aria-label={ __( 'From name', 'flareo' ) } placeholder={ __( 'Name', 'flareo' ) } value={ s.mail_from_name } onChange={ ( e ) => set( 'mail_from_name', e.target.value ) } />
						</div>
					</Row>
				</>
			) }
			{ data.settings.mail_warnings.length > 0 && (
				<Row label={ __( 'Check', 'flareo' ) }>
					{ data.settings.mail_warnings.map( ( w ) => (
						<Notice key={ w } kind="warning">
							{ w }
						</Notice>
					) ) }
				</Row>
			) }
			<Row label={ __( 'Test', 'flareo' ) } hint={ dirty ? __( 'Save the settings first: the tests use the saved settings.', 'flareo' ) : __( 'Uses the saved settings.', 'flareo' ) }>
				<div className="setting__inline">
					{ smtp && (
						<button type="button" className="button" disabled={ dirty || !! running } onClick={ check }>
							{ running === 'check' ? __( 'Testing…', 'flareo' ) : __( 'Test connection', 'flareo' ) }
						</button>
					) }
					<button type="button" className="button" disabled={ dirty || !! running } onClick={ test }>
						{ running === 'test' ? __( 'Sending…', 'flareo' ) : __( 'Send test email', 'flareo' ) }
					</button>
				</div>
				{ message && <Notice kind={ message.kind }>{ message.text }</Notice> }
				{ report && (
					<div className="table-scroll">
						<table className="table">
							<tbody>
								{ report.map( ( st ) => (
									<tr key={ st.step } className="table__row">
										<th className="table__head-cell" scope="row">
											{ STEP_LABELS[ st.step ] }
										</th>
										<td className="table__cell">
											<span className={ st.ok === false ? 'badge badge--danger' : st.ok ? 'badge badge--success' : 'badge' }>{ st.ok === null ? __( 'Skipped', 'flareo' ) : st.ok ? __( 'Pass', 'flareo' ) : __( 'Fail', 'flareo' ) }</span>
										</td>
										<td className="table__cell">
											<code>{ st.detail }</code>
											{ st.hint && <p className="field__hint">{ st.hint }</p> }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				) }
			</Row>
			<Row label={ __( 'Last send', 'flareo' ) }>
				<p className="setting__note">
					{ mail.last_success_at ? /* translators: %s: date and time. */ sprintf( __( 'Last success %s UTC.', 'flareo' ), mail.last_success_at ) : __( 'No email sent yet.', 'flareo' ) } { mail.last_error_at && /* translators: 1: date and time, 2: mail error. */ sprintf( __( 'Last error %1$s UTC: %2$s', 'flareo' ), mail.last_error_at, mail.last_error ) }
				</p>
				{ mail.consecutive_failures >= 3 && <Notice kind="danger">{ /* translators: %s: number of emails. */ sprintf( __( 'The last %s emails failed.', 'flareo' ), mail.consecutive_failures.toLocaleString() ) }</Notice> }
				{ mail.failed_handoffs > 0 && (
					<Notice kind="warning">
						{ createInterpolateElement( /* translators: %s: number of emails. */ sprintf( _n( '%s handoff email not sent: retry it in <link>Conversations</link>.', '%s handoff emails not sent: retry them in <link>Conversations</link>.', mail.failed_handoffs, 'flareo' ), mail.failed_handoffs.toLocaleString() ), { link: <a href={ chatbotUrl( 'conversations' ) } /> } ) }
					</Notice>
				) }
			</Row>
		</Group>
	);
}

/* ----------------------------------------------------------------- Shared */

type TextName = 'human_card_title' | 'human_reply_text' | 'bot_card_title' | 'bot_card_text' | 'bot_intro' | 'teaser_text' | 'continue_card_title' | 'continue_human_title' | 'greeting' | 'intro' | 'privacy_text_ai' | 'privacy_text_human';

/** A chat box text with its default as the placeholder (empty: the default). */
function TextRow( { name, label, max, s, set, defaults, help, long }: { name: TextName; label: string; max: number; s: Settings; set: SetFn; defaults: Record< string, string >; help?: string; long?: boolean } ) {
	const id = `flareo-text-${ name }`;
	return (
		<Row label={ label } htmlFor={ id } hint={ ( help ? `${ help } ` : '' ) + /* translators: %s: most characters. */ sprintf( __( 'Empty: the default. Up to %s characters, plain text.', 'flareo' ), max.toLocaleString() ) }>
			{ long ? (
				<textarea id={ id } className="field__textarea" rows={ 3 } maxLength={ max } placeholder={ defaults[ name ] } value={ s[ name ] } onChange={ ( e ) => set( name, e.target.value ) } />
			) : (
				<input id={ id } className="field__input" type="text" maxLength={ max } placeholder={ defaults[ name ] } value={ s[ name ] } onChange={ ( e ) => set( name, e.target.value ) } />
			) }
		</Row>
	);
}

function DevPanel( { children }: { children: ReactNode } ) {
	return (
		<details className="panel">
			<summary className="panel__header">
				{ __( 'For developers', 'flareo' ) }
				<svg className="panel__chevron icon icon--sm" aria-hidden="true">
					<use href="#flareo-i-chevron-down" />
				</svg>
			</summary>
			<div className="panel__body">
				<div className="settings">{ children }</div>
			</div>
		</details>
	);
}

function CopyField( { value }: { value: string } ) {
	const [ copied, setCopied ] = useState( false );
	return (
		<div className="copy-field">
			<input className="field__input copy-field__input" type="text" readOnly value={ value } aria-label={ __( 'Constant name', 'flareo' ) } />
			<button
				className="copy-field__button button"
				type="button"
				onClick={ () => {
					void navigator.clipboard?.writeText( value ).then( () => setCopied( true ) );
				} }
			>
				{ copied ? __( 'Copied', 'flareo' ) : __( 'Copy', 'flareo' ) }
			</button>
		</div>
	);
}

/** Setup progress, on every tab. Each step links to the tab that finishes it. */
export function setupSteps( data: SettingsResponse ): { done: boolean; label: string; href: string }[] {
	const st = data.settings;
	const key = st.provider === 'mock' ? { set: true } : ( st[ `${ st.provider }_key` as 'anthropic_key' ] ?? { set: false } );
	const steps: { done: boolean; label: string; href: string }[] = [ { done: st.enabled && ! data.killed, label: __( 'Chat box switched on', 'flareo' ), href: '#chat-box' } ];
	if ( st.ai_enabled ) {
		steps.push( { done: st.provider === 'mock' || key.set, label: __( 'Add the AI provider key', 'flareo' ), href: '#agent' } );
		steps.push( { done: st.sources.length > 0, label: __( 'Choose what the chatbot answers from', 'flareo' ), href: '#agent' } );
	}
	if ( st.human_enabled ) {
		steps.push( { done: true, label: /* translators: %s: email address. */ sprintf( __( 'Handoffs go to %s', 'flareo' ), st.support_email || st.support_email_effective ), href: '#human' } );
		steps.push( { done: !! data.mail.last_success_at, label: __( 'Send a test email', 'flareo' ), href: '#human' } );
	}
	steps.push( { done: ! st.admins_only, label: __( 'Show the chat box to everyone', 'flareo' ), href: '#chat-box' } );
	return steps;
}

function SetupCard( { data }: { data: SettingsResponse } ) {
	const steps = setupSteps( data );
	const done = steps.filter( ( x ) => x.done ).length;
	const pct = Math.round( ( 100 * done ) / steps.length );
	return (
		<section className="card">
			<div className="card__heading">
				<h3 className="card__title">{ __( 'Setup', 'flareo' ) }</h3>
				<p className="card__description">{ done === steps.length ? __( 'All done. The chat box is ready.', 'flareo' ) : __( 'Finish these to get the chat box ready.', 'flareo' ) }</p>
			</div>
			<div className="progress">
				<div className="progress__head">
					<span className="progress__label">
						{ /* translators: 1: steps done, 2: all steps. */ sprintf( __( '%1$d of %2$d done', 'flareo' ), done, steps.length ) }
					</span>
					<span className="progress__value">{ pct }%</span>
				</div>
				<div className="progress__track" role="progressbar" aria-valuenow={ pct } aria-valuemin={ 0 } aria-valuemax={ 100 } aria-label={ __( 'Setup progress', 'flareo' ) }>
					<div className="progress__bar" style={ { '--fill': `${ pct }%` } as CSSProperties } />
				</div>
			</div>
			<ul className="link-list">
				{ steps.map( ( x ) => (
					<li key={ x.label }>
						{ x.done ? (
							<span className="link-list__done">
								<Icon name="circle-check" />
								{ x.label }
							</span>
						) : (
							<a className="link-list__link" href={ x.href }>
								<Icon name="alert-circle" />
								{ x.label }
							</a>
						) }
					</li>
				) ) }
			</ul>
			<div className="card__footer">
				<a className="button" href={ adminPage( 'flareo-setup' ) }>
					{ __( 'Run setup', 'flareo' ) }
				</a>
			</div>
		</section>
	);
}

/* ------------------------------------------------------------------ Instructions (§7.7) */

const INSTRUCTIONS_MAX = 4000;

const RULES_LEAD = __( 'The following system rules always apply and override anything above:', 'flareo' );
/** The protected text exactly as appended to the prompt: the server's text already starts with the lead line. */
const systemRulesText = ( rules: string ) => ( rules.trimStart().startsWith( RULES_LEAD ) ? rules.trim() : `${ RULES_LEAD }\n\n${ rules.trim() }` );

/** The default instructions: from the server (placeholders unfilled). */
const instructionsDefault = ( data: SettingsResponse ) => data.instructions_default ?? '';

/**
 * The text in the box: a draft as typed (even empty), else the saved text, else the default. The server stores
 * '' for empty or default text, and fills the placeholders when it answers.
 */
export function instructionsText( s: Settings, draft: Draft, data: SettingsResponse ): string {
	if ( Object.prototype.hasOwnProperty.call( draft, 'instructions' ) ) return draft.instructions ?? '';
	return s.instructions || instructionsDefault( data );
}

function InstructionsGroup( { data, draft, s, set, realAi, setRealAi }: { data: SettingsResponse; draft: Draft; s: Settings; set: SetFn; realAi: boolean; setRealAi: ( on: boolean ) => void } ) {
	const def = instructionsDefault( data );
	const max = data.instructions_max ?? INSTRUCTIONS_MAX;
	const text = instructionsText( s, draft, data );
	const custom = text.trim() !== '' && text.trim() !== def.trim();
	const n = text.length;
	return (
		<Group title={ __( 'Instructions', 'flareo' ) }>
			<div className="instructions stack">
				<div className="instructions__head">
					<label className="field__label" htmlFor="flareo-instructions">
						{ __( 'How the bot answers', 'flareo' ) }
					</label>
					{ custom ? <span className="badge badge--accent">{ __( 'Customised', 'flareo' ) }</span> : <span className="badge">{ __( 'Default', 'flareo' ) }</span> }
				</div>
				<p className="field__hint">
					{ createInterpolateElement( __( 'Who the chatbot is, what it talks about, its tone, length and language. Plain text. You can use <bot/>, <product/> and <pricing/>; they are filled in for each answer.', 'flareo' ), { bot: <code>{ '{bot_name}' }</code>, product: <code>{ '{product}' }</code>, pricing: <code>{ '{pricing_url}' }</code> } ) }
				</p>
				<textarea
					id="flareo-instructions"
					className="field__textarea field__textarea--code"
					rows={ 16 }
					maxLength={ max }
					spellCheck={ false }
					value={ text }
					aria-describedby="flareo-instructions-count"
					onChange={ ( e ) => set( 'instructions', e.target.value ) }
				/>
				<div className="instructions__foot">
					<span id="flareo-instructions-count" className={ `field__hint${ n >= max - 200 ? ' instructions__count--near' : '' }` } aria-live="polite">
						{ text.trim() === '' ? __( 'Empty: the default is used. ', 'flareo' ) : '' }
						{ /* translators: 1: characters used, 2: most characters. */ sprintf( __( '%1$s / %2$s characters', 'flareo' ), n.toLocaleString( 'en' ), max.toLocaleString( 'en' ) ) }
					</span>
					<button type="button" className="button button--small" disabled={ ! custom && text === def } onClick={ () => set( 'instructions', def ) }>
						{ __( 'Reset to default', 'flareo' ) }
					</button>
				</div>
				<details className="panel instructions__rules">
					<summary className="panel__header">
						{ __( 'System rules: always applied', 'flareo' ) }
						<svg className="panel__chevron icon icon--sm" aria-hidden="true">
							<use href="#flareo-i-chevron-down" />
						</svg>
					</summary>
					<div className="panel__body stack stack--tight">
						<p className="field__hint">{ __( 'They keep the answer markers, the doc links and the protection against prompt injection working. They\'re added after your instructions, override them, and can\'t be edited.', 'flareo' ) }</p>
						<pre className="instructions__system" tabIndex={ 0 } aria-label={ __( 'System rules (read-only)', 'flareo' ) }>
							{ systemRulesText( data.system_rules ?? '' ) }
						</pre>
					</div>
				</details>
				<ContextSwitches data={ data } s={ s } set={ set } />
				<Toggle
					label={ __( 'Try with real AI in the live preview', 'flareo' ) }
					hint={ __( 'Questions in the preview get answers from your AI provider with these instructions, saved or not. It costs like a normal question; up to 20 an hour', 'flareo' ) }
					checked={ realAi }
					onChange={ setRealAi }
				/>
			</div>
		</Group>
	);
}

/**
 * D36 (DSGN skills-rules §3; SMM 21 §3): the chatbot follows the Rules and draws on the Skills that are on. Page
 * settings, saved with the save bar; off by default. With none on yet, a hint links to Context → Rules. After Use
 * Skills is saved on, a note says the index is rebuilding (the server queues it).
 */
function ContextSwitches( { data, s, set }: { data: SettingsResponse; s: Settings; set: SetFn } ) {
	const [ wasOn ] = useState( !! data.settings.use_skills );
	const n = data.context_counts;
	return (
		<div className="stack stack--tight">
			<Toggle label={ __( 'Follow Rules', 'flareo' ) } hint={ __( 'Adds the Rules that are on (Context → Rules) to the chatbot\'s instructions. Visitors may see their effect in answers, so leave out anything private.', 'flareo' ) } checked={ !! s.follow_rules } onChange={ ( v ) => set( 'follow_rules', v ) } />
			<Toggle label={ __( 'Use Skills', 'flareo' ) } hint={ __( 'Lets the chatbot draw on the Skills that are on (Context → Skills) when they match a question. Visitors may see text from them in answers. Skills are never shown as source links.', 'flareo' ) } checked={ !! s.use_skills } onChange={ ( v ) => set( 'use_skills', v ) } />
			{ n && ! n.rules && ! n.skills && (
				<p className="field__hint">
					{ __( 'No rules or skills yet.', 'flareo' ) } <a href={ contextUrl( 'rules' ) }>{ __( 'Add them in Context.', 'flareo' ) }</a>
				</p>
			) }
			{ ! wasOn && data.settings.use_skills && <Notice>{ __( 'The chatbot\'s search index is updating to include your skills.', 'flareo' ) }</Notice> }
		</div>
	);
}

/**
 * The frame while /admin/settings loads, the same as the skeleton PHP prints (Admin_Page::render): no layout
 * jump when the app takes over. A failure shows its reason and "Try again" instead of loading for ever.
 */
function SettingsLoading( { error, onRetry }: { error: string; onRetry: () => void } ) {
	return (
		<Shell tab="settings">
			<div className="plugin__body">
				<AppNotices />
				<div className="columns">
					<div className="columns__main">
						<section className="card card--flush">
							<div className="card__header">
								<header className="page-header">
									<h2 className="page-header__title">{ __( 'Settings', 'flareo' ) }</h2>
									<p className="page-header__lead">{ __( 'The chat box on your site: a chatbot that answers from your content, and your team for the rest.', 'flareo' ) }</p>
								</header>
							</div>
							<nav className="tabs tabs--card tabs--nav" aria-label={ __( 'Settings sections', 'flareo' ) }>
								{ TABS.map( ( t ) => (
									<span key={ t.id } className="tabs__tab">
										<Icon name={ t.icon } />
										{ t.label }
									</span>
								) ) }
							</nav>
							<div className="card__body">{ error ? <LoadError message={ error } onRetry={ onRetry } /> : <SkeletonRows rows={ 8 } label={ __( 'Loading settings', 'flareo' ) } /> }</div>
						</section>
					</div>
					{ ! error && (
						<aside className="columns__aside" aria-hidden="true">
							<section className="card">
								<div className="card__body">
									<SkeletonRows rows={ 4 } label="" />
								</div>
							</section>
						</aside>
					) }
				</div>
			</div>
		</Shell>
	);
}
