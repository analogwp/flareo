/**
 * Settings: a live preview of the real visitor chat box, at the bottom corner of the screen exactly as on the site.
 *
 * Loads the site's own widget.js once, in preview mode (BootData.preview, apps/widget/src/types.ts): it opens
 * its panel, sends nothing and stores nothing. Every change on the screen is
 * sent to it as the window event "flareo:preview" with the /config shape the widget expects, built here
 * from the unsaved settings (placeholders filled in the way the server fills them).
 */
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { post } from './api';
import type { Settings, SettingsResponse } from './types';
import { __ } from '@wordpress/i18n';

type PreviewConfig = Record< string, any >; // eslint-disable-line @typescript-eslint/no-explicit-any -- the widget's /config shape, built here
type Win = Window & { FlareoWidget?: Record< string, unknown >; __daBooted?: 1 };

/**
 * Media Library thumbnails of images picked on this screen and not saved yet, by attachment id. The live
 * preview shows a newly picked the bot image at once with it (admin only; visitors only ever get the saved
 * local copy, §8.8).
 */
export const pickedThumbs = new Map< number, string >();

/** Whether the preview chat box has drawn its launcher. */
function launcherDrawn(): boolean {
	return !! document.querySelector( 'body > flareo-chat' )?.shadowRoot?.querySelector( '.flareo-launcher' );
}

/** The site title, from the admin page title ("… ‹ Site name — WordPress"). */
function siteTitle(): string {
	const m = document.title.match( /‹\s*(.+?)\s*—/ );
	return m ? m[ 1 ] : '';
}

/** The /config the widget would get from the server, from the settings as they are on screen. */
export function previewConfig( s: Settings, data: SettingsResponse ): PreviewConfig {
	const d = data.settings.text_defaults;
	const bot = s.bot_name.trim() || 'Assistant'; // The default name, a name: not translated.
	const product = s.brand_name.trim() || siteTitle();
	const fill = ( value: string, key: string ) =>
		( value.trim() || d[ key ] || '' ).replace( /\{bot_name\}/g, bot ).replace( /\{product\}/g, product ).replace( /\{name\}/g, product ).replace( /\{days\}/g, String( s.retention_days ) );
	const avatarSaved = s.bot_avatar === data.settings.bot_avatar;
	const team = s.team_avatars ? data.team.slice( 0, 4 ).map( ( m ) => ( { name: m.chat_name || m.name, avatar_url: m.avatar_copy || '' } ) ) : data.team.slice( 0, 4 ).map( ( m ) => ( { name: m.chat_name || m.name, avatar_url: '' } ) );
	return {
		enabled: s.enabled,
		ai_enabled: s.ai_enabled,
		human_enabled: s.human_enabled,
		greeting: fill( s.greeting, 'greeting' ),
		intro: fill( s.intro, 'intro' ),
		privacy_url: s.privacy_url,
		poweredBy: !! s.powered_by,
		brand: {
			name: product,
			logo_url: s.logo_url || null,
			color_light: s.color_light,
			color_dark: s.color_dark,
			// Panel palette (#39 follow-up): empty = the default colours, so the widget generates nothing.
			bg_light: s.color_bg_light || '',
			bg_dark: s.color_bg_dark || '',
			text_light: s.color_text_light || '',
			text_dark: s.color_text_dark || '',
			launcher_icon: s.launcher_icon || 'assistant',
			scheme: s.scheme,
			position: s.position,
			offset_x: s.offset_x,
			offset_y: s.offset_y,
			font: s.font,
		},
		human_reply_text: fill( s.human_reply_text, 'human_reply_text' ),
		privacy_text_ai: fill( s.privacy_text_ai, 'privacy_text_ai' ),
		privacy_text_human: fill( s.privacy_text_human, 'privacy_text_human' ),
		confirmation_email: false,
		retention_days: s.retention_days,
		agents_online: 0,
		bot_name: bot,
		voice_input: s.voice_input !== false, // §19.4: on by default
		bot_avatar_url: avatarSaved ? ( data.bot_avatar.default ? '' : data.bot_avatar.url ) : pickedThumbs.get( s.bot_avatar ) || '',
		human_card_title: fill( s.human_card_title, 'human_card_title' ),
		bot_card_title: fill( s.bot_card_title, 'bot_card_title' ),
		bot_card_text: fill( s.bot_card_text, 'bot_card_text' ),
		bot_intro: fill( s.bot_intro, 'bot_intro' ),
		continue_card_title: fill( s.continue_card_title, 'continue_card_title' ),
		continue_human_title: fill( s.continue_human_title, 'continue_human_title' ),
		team,
		team_total: data.team.length,
	};
}

/** widget.js sits next to the admin build: build/admin/admin.js → build/widget/widget.js. */
function widgetUrl(): string {
	const own = document.querySelector< HTMLScriptElement >( 'script[src*="/build/admin/admin.js"]' );
	return own ? own.src.replace( /\/build\/admin\/admin\.js.*$/, '/build/widget/widget.js' ) : '';
}

/** Renders nothing itself: the widget draws the chat box in its own shadow root on the page. */
/** A /admin/preview/ask reply (§7.7): already link-filtered and marker-stripped by the server, like /ask. */
interface PreviewReply {
	body: string;
	links: { url: string; title: string }[];
	answered: boolean;
	handoff_requested: boolean;
	kb?: { id: number; title: string }[];
}

export function LivePreview( { s, data, visible, realAi = false, instructions = '' }: { s: Settings; data: SettingsResponse; visible: boolean; realAi?: boolean; instructions?: string } ) {
	const config: PreviewConfig = { ...previewConfig( s, data ), preview_real_ai: realAi };

	// §7.7 "Try with real AI": the widget's preview api calls this hook with the question. It sends the unsaved
	// instructions ('' = the default) and the last few turns. History restarts when the switch or the text changes.
	const latest = useRef( instructions );
	const history = useRef< { role: 'user' | 'assistant'; content: string }[] >( [] );
	latest.current = instructions;
	useEffect( () => {
		history.current = [];
	}, [ realAi, instructions ] );
	// Installed only while the switch is on, at once: the widget asks the real AI exactly when the hook exists.
	// A layout effect: installed in the same commit as the switch, before the browser handles the next key press.
	useLayoutEffect( () => {
		const w = window as unknown as { FlareoPreviewAsk?: ( q: string ) => Promise< PreviewReply > };
		if ( ! realAi ) {
			delete w.FlareoPreviewAsk;
			return;
		}
		w.FlareoPreviewAsk = async ( question: string ) => {
			const reply = await post< PreviewReply >( '/admin/preview/ask', { question, instructions: latest.current, history: history.current.slice( -6 ) } );
			history.current = [ ...history.current, { role: 'user' as const, content: question }, { role: 'assistant' as const, content: reply.body } ].slice( -6 );
			return reply;
		};
		return () => {
			delete w.FlareoPreviewAsk;
		};
	}, [ realAi ] );
	const json = JSON.stringify( config );

	// The slow part of the screen: the chat box script. The rest of the page is usable meanwhile; a small card in
	// the launcher's corner says the preview is on its way (or that it couldn't load), until the launcher is drawn.
	const [ status, setStatus ] = useState< 'loading' | 'ready' | 'failed' >( () => ( launcherDrawn() ? 'ready' : 'loading' ) );
	useEffect( () => {
		if ( status !== 'loading' ) return;
		const started = Date.now();
		const t = window.setInterval( () => {
			if ( launcherDrawn() ) setStatus( 'ready' );
			else if ( Date.now() - started > 20000 ) setStatus( 'failed' );
		}, 100 );
		return () => window.clearInterval( t );
	}, [ status ] );

	// Load the widget once, in preview mode.
	useEffect( () => {
		const w = window as Win;
		if ( w.__daBooted ) return;
		const src = widgetUrl();
		if ( ! src ) {
			setStatus( 'failed' );
			return;
		}
		w.FlareoWidget = {
			root: window.FlareoAdmin.restRoot,
			bot_name: config.bot_name,
			bot_avatar_url: config.bot_avatar_url,
			brand: config.brand,
			pulse: false,
			teaser: { enabled: false },
			i18n: window.FlareoAdmin.widgetI18n ?? {}, // The chat box's strings in the site's language (§19.3).
			preview: config,
		};
		// The open panel stops below Flareo AI's header (wp-admin bar + top bar), so on a short screen it never covers the
		// header's controls (the light/dark switcher). Set before the widget loads; it inherits into its shadow root.
		const header = document.querySelector( '.plugin__topbar' );
		if ( header ) document.documentElement.style.setProperty( '--flareo-panel-reserve', `${ Math.ceil( header.getBoundingClientRect().bottom + window.scrollY ) }px` );
		const script = document.createElement( 'script' );
		script.src = src;
		script.async = true;
		script.onerror = () => setStatus( 'failed' );
		document.body.appendChild( script );
	}, [] );

	// Every change: update the boot data (for a panel that loads later) and tell the widget.
	useEffect( () => {
		const w = window as Win;
		const t = window.setTimeout( () => {
			if ( w.FlareoWidget ) w.FlareoWidget.preview = config;
			window.dispatchEvent( new CustomEvent( 'flareo:preview', { detail: config } ) );
		}, 120 );
		return () => window.clearTimeout( t );
	}, [ json ] );

	// D34: the launcher sits above the save bar (the widget adds --flareo-reserve-block, set in base.css), and toasts
	// stack above the launcher: --preview-clear-block = its offset + 56 px + 8 px. On phones the widget pins it at 20 px.
	useEffect( () => {
		const wrap = document.querySelector< HTMLElement >( '.flareo-admin' );
		if ( ! wrap ) return;
		const phone = window.matchMedia( '(max-width: 480px)' );
		const apply = () => wrap.style.setProperty( '--preview-clear-block', visible ? `${ ( phone.matches ? 20 : Math.max( 0, s.offset_y ) ) + 64 }px` : '0px' );
		apply();
		phone.addEventListener( 'change', apply );
		return () => phone.removeEventListener( 'change', apply );
	}, [ visible, s.offset_y ] );

	// D34 addendum (DSGN): while the preview panel is open on the bar's side, toasts go to the other bottom corner, past
	// the WP menu, when there is room (≥ 280 px between that start and the panel, less 24 px); else a danger toast
	// closes the panel (its launcher toggle, so focus stays put). Measured from the real rects: covers offset_x, the
	// left/right setting and RTL.
	useEffect( () => {
		const wrap = document.querySelector< HTMLElement >( '.flareo-admin' );
		if ( ! wrap || ! visible ) return;
		const host = () => document.querySelector< HTMLElement >( 'body > flareo-chat' );
		const measure = () => {
			const h = host();
			const panel = h?.hasAttribute( 'data-open' ) ? h.shadowRoot?.querySelector( '#flareo-panel' ) : null;
			const bar = wrap.querySelector( '.save-bar' );
			delete wrap.dataset.toastAway;
			delete wrap.dataset.toastClose;
			if ( ! panel || ! bar ) return;
			const p = panel.getBoundingClientRect();
			const b = bar.getBoundingClientRect();
			const rtl = getComputedStyle( wrap ).direction === 'rtl';
			const vw = window.innerWidth;
			if ( rtl ? p.left > vw / 2 : p.right < vw / 2 ) return; // the panel is on the start side: the end corner is free
			const gutter = vw <= 782 ? 16 : 24;
			const start = rtl ? vw - b.right + gutter : b.left + gutter;
			const room = Math.floor( rtl ? vw - start - p.right - 24 : p.left - start - 24 );
			if ( room >= 280 ) {
				wrap.dataset.toastAway = '';
				wrap.style.setProperty( '--toast-start', `${ start }px` );
				wrap.style.setProperty( '--toast-room', `${ room }px` );
			} else {
				wrap.dataset.toastClose = '';
			}
		};
		const onToast = ( e: Event ) => {
			if ( ( e as CustomEvent< { kind: string } > ).detail?.kind !== 'danger' || ! ( 'toastClose' in wrap.dataset ) ) return;
			host()?.shadowRoot?.querySelector< HTMLElement >( '.flareo-launcher' )?.click();
		};
		let t = 0;
		const soon = () => {
			measure();
			window.clearTimeout( t );
			t = window.setTimeout( measure, 300 ); // after the panel's open animation
		};
		const mo = new MutationObserver( soon );
		const watch = () => {
			const h = host();
			if ( ! h ) return false;
			mo.observe( h, { attributes: true, attributeFilter: [ 'data-open' ] } );
			soon();
			return true;
		};
		let poll = 0;
		let tries = 0; // the chat box loads once; stop looking after 30 s (it failed: the loading card says so)
		if ( ! watch() ) poll = window.setInterval( () => ( watch() || ++tries > 150 ) && window.clearInterval( poll ), 200 );
		mo.observe( document.body, { attributes: true, attributeFilter: [ 'class' ] } ); // the WP menu folded or unfolded
		window.addEventListener( 'resize', soon );
		window.addEventListener( 'flareo-admin:toast', onToast );
		return () => {
			mo.disconnect();
			window.clearInterval( poll );
			window.clearTimeout( t );
			window.removeEventListener( 'resize', soon );
			window.removeEventListener( 'flareo-admin:toast', onToast );
			delete wrap.dataset.toastAway;
			delete wrap.dataset.toastClose;
		};
	}, [ visible, s.position, s.offset_x, s.offset_y ] );

	// Shown on the settings tabs only (not on first-run setup), and hidden while a wp-admin modal is open
	// (the Media Library adds body.modal-open): the chat box sits at the top z-index, as on the site.
	useEffect( () => {
		const apply = () => {
			const host = document.querySelector< HTMLElement >( 'body > flareo-chat' );
			if ( ! host ) return false;
			const show = visible && ! document.body.classList.contains( 'modal-open' );
			host.style.setProperty( 'display', show ? 'block' : 'none', 'important' );

			return true;
		};
		const mo = new MutationObserver( () => apply() );
		mo.observe( document.body, { attributes: true, attributeFilter: [ 'class' ] } );
		let t = 0;
		if ( ! apply() ) t = window.setInterval( () => apply() && window.clearInterval( t ), 200 );
		return () => {
			mo.disconnect();
			window.clearInterval( t );
		};
	}, [ visible ] );

	// The loading card is wider than the launcher, so the save bar's corner clearance doesn't cover it (on phones it sat
	// on Save): while the save bar shows, the card sits above it.
	const [ barH, setBarH ] = useState( 0 );
	const waiting = visible && status !== 'ready';
	useEffect( () => {
		if ( ! waiting ) return;
		const wrap = document.querySelector( '.flareo-admin' );
		if ( ! wrap ) return;
		let bar: Element | null = null;
		const ro = new ResizeObserver( () => setBarH( bar ? Math.ceil( bar.getBoundingClientRect().height ) : 0 ) );
		const find = () => {
			const next = wrap.querySelector( '.save-bar' );
			if ( next === bar ) return;
			if ( bar ) ro.unobserve( bar );
			bar = next;
			if ( bar ) ro.observe( bar );
			setBarH( bar ? Math.ceil( bar.getBoundingClientRect().height ) : 0 );
		};
		const mo = new MutationObserver( find );
		mo.observe( wrap, { childList: true, subtree: true } );
		find();
		return () => {
			mo.disconnect();
			ro.disconnect();
		};
	}, [ waiting ] );

	if ( ! waiting ) return null;
	const side = s.position === 'left' ? 'left' : 'right';
	const bottom = Math.max( 0, s.offset_y ) + ( barH ? barH + 8 : 0 );
	return (
		<div className={ `preview-loading card preview-loading--${ side }` } style={ { [ side ]: `${ Math.max( 0, s.offset_x ) }px`, bottom: `${ bottom }px` } } role="status">
			{ status === 'loading' ? (
				<>
					<span className="spinner spinner--sm" aria-hidden="true" />
					{ __( 'Loading preview…', 'flareo' ) }
				</>
			) : (
				__( 'The chat box preview couldn\'t load. The settings still work; reload the page to try again.', 'flareo' )
			) }
		</div>
	);
}
