/**
 * Test harness for the admin app (never shipped): supplies what WordPress gives the built admin.js on a real
 * screen, React as wp.element, ReactJSXRuntime, wp.apiFetch (here the in-memory mock) and FlareoAdmin,
 * then loads build/admin/admin.js exactly as built.
 */
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';
import * as JSXRuntime from 'react/jsx-runtime';
import * as i18n from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import apiFetch from '@wordpress/api-fetch';
import { mockApiFetch } from './mock-api';
import { TEST_LOCALE } from './test-locale';

const w = window as unknown as Record< string, unknown >;
// WordPress's own apiFetch (middlewares included), with the in-memory mock in place of the network.
apiFetch.setFetchHandler( ( options ) => mockApiFetch( options as { path?: string; method?: string; data?: unknown; headers?: Record< string, string > } ) );
w.wp = { element: { ...React, ...ReactDOMClient, createInterpolateElement }, apiFetch, i18n };
// Translations, as WordPress loads them: wp_set_script_translations() prints setLocaleData( <the JSON file>, 'flareo' )
// before admin.js. ?lang=de loads a small test dictionary; ?lang=pseudo brackets every translated string, so text that
// never went through __() stands out.
const lang = new URLSearchParams( location.search ).get( 'lang' );
if ( lang === 'de' ) i18n.setLocaleData( TEST_LOCALE, 'flareo' );
if ( lang === 'pseudo' ) {
	for ( const f of [ 'i18n.gettext_flareo', 'i18n.ngettext_flareo', 'i18n.gettext_with_context_flareo', 'i18n.ngettext_with_context_flareo' ] ) {
		addFilter( f, 'flareo/pseudo', ( t: string ) => `⟦${ t }⟧` );
	}
}
w.ReactJSXRuntime = JSXRuntime;
// adminUrl as WordPress sends it: admin_url( 'admin.php' ).
const q0 = new URLSearchParams( location.search );
w.FlareoAdmin = { modules: { mcp: q0.get( 'mcp' ) !== 'off', chatbot: true, assistant: false }, canManage: q0.get( 'role' ) !== 'editor', adminUrl: `${ location.origin }/wp-admin/admin.php`, homeUrl: location.origin + '/', restRoot: '/wp-json/', nonce: 'test', botName: q0.get( 'bot' ) || 'Assistant', widgetI18n: q0.get( 'lang' ) === 'de' ? { 'Ask a question…': 'Stellen Sie eine Frage' } : {} };

// ?notices=review: the review ask, as Review_Ask::notice() sends it.
if ( q0.get( 'notices' ) === 'review' ) {
	( w.FlareoAdmin as { notices: unknown[] } ).notices = [
		{ id: 'review', tone: 'info', text: 'Your chatbot has answered 63 visitor questions so far; if Flareo AI is useful to you, a short review on WordPress.org helps other site owners find it.', dismissible: false, choices: [ { id: 'review', label: 'Leave a review', url: 'https://wordpress.org/support/plugin/flareo/reviews/#new-post' }, { id: 'later', label: 'Maybe later' }, { id: 'never', label: 'Don\'t ask again' } ] },
	];
}
// ?notices=mcp-intro: the 1.1 upgrade notice, as Mcp_Intro::notices() sends it (example nonce).
if ( q0.get( 'notices' ) === 'mcp-intro' ) {
	( w.FlareoAdmin as { notices: unknown[] } ).notices = [
		{ id: 'mcp-intro', tone: 'info', title: 'New in Flareo AI 1.1: MCP Server', text: 'Let Claude, ChatGPT, Grok Build and other AI apps work on this site, with undo, once you approve them; your chatbot works as before.', dismissible: true, choices: [ { id: 'connect', label: 'Connect your AI app', url: `${ location.origin }/wp-admin/admin-post.php?action=p21_flareo_mcp_intro&choice=connect&_wpnonce=example`, same: true }, { id: 'off', label: 'Turn off MCP', url: `${ location.origin }/wp-admin/admin-post.php?action=p21_flareo_mcp_intro&choice=off&_wpnonce=example`, same: true } ], ...( q0.get( 'colours' ) ? { details: [ 'Chatbot colours updated to the new defaults.' ] } : {} ) }, // &colours=1: D33's line
	];
}
// ?notices=all: one of each notice PHP sends in FlareoAdmin.notices (sample texts for the harness).
if ( q0.get( 'notices' ) === 'all' ) {
	( w.FlareoAdmin as { notices: unknown[] } ).notices = [
		{ id: 'build-stale', tone: 'danger', title: 'The plugin\'s built files are out of date.', text: 'If you installed Flareo AI from git, run `npm run build` in the plugin folder.', dismissible: true },
		{ id: 'turnstile-outage', tone: 'warning', text: 'Cloudflare Turnstile can\'t be reached, so messages to your team go through with stricter limits.', dismissible: true, action: { label: 'Spam protection', url: '/wp-admin/admin.php?page=flareo-chatbot#human' } },
		{ id: 'handoffs-failed', tone: 'warning', text: '2 handoff emails were not sent.', dismissible: true, action: { label: 'Conversations', url: '/wp-admin/admin.php?page=flareo-chatbot&tab=conversations' } },
		{ id: 'mail-failing', tone: 'danger', text: 'The last 3 emails failed.', dismissible: true, action: { label: 'Mail settings', url: '/wp-admin/admin.php?page=flareo-chatbot#human' } },
	];
}

const q = new URLSearchParams( location.search );
const root = document.getElementById( 'flareo-admin' )!;
const screen = q.get( 'screen' ) || 'knowledge';
root.dataset.screen = screen;
// Connections: PHP prints the tab it opens (MCP Server, or API Providers while MCP is off); ?tab= picks one.
const mcpTab = screen === 'mcp' ? ( [ 'mcp', 'providers', 'changes' ].includes( q.get( 'tab' ) || '' ) ? q.get( 'tab' )! : q.get( 'mcp' ) === 'off' ? 'providers' : 'mcp' ) : '';
if ( screen === 'mcp' ) root.dataset.tab = mcpTab;
// D19: Context tabs (Admin_Page prints data-tab from ?tab=, abilities by default).
const contextTab = screen === 'context' ? ( [ 'skills', 'rules' ].includes( q.get( 'tab' ) || '' ) ? q.get( 'tab' )! : 'abilities' ) : '';
if ( screen === 'context' ) root.dataset.tab = contextTab;
if ( screen === 'setup' ) root.dataset.step = q.get( 'step' ) || 'features';

// The screen's first requests, answered from the page as Admin_Page::preload_paths() + rest_preload_api_request do
// (?preload=0: no preload, every request goes to the "server").
// Stage 1 A7 adds /admin/providers and /admin/usage (Settings) and /admin/index/status (Knowledge): the app asks for
// exactly these paths first, and Admin_Page::preload_paths() preloads them since WPD's #34.
const PRELOAD: Record< string, string[] > = {
	settings: [ '/p21-flareo/v1/admin/settings', '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/usage' ],
	knowledge: [ '/p21-flareo/v1/admin/knowledge?page=1&per_page=20&search=&status=all', '/p21-flareo/v1/admin/index/status' ],
	conversations: [ '/p21-flareo/v1/admin/conversations?page=1&per_page=20&search=&status=' ],
	// 1.1 (PR 3): the AI API Provider page, as asked of WPD's Admin_Page::preload_paths( 'providers' ).
	providers: [ '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/plugin' ],
	// 1.1 PR 6: the setup wizard, as asked of WPD's Admin_Page::preload_paths( 'setup' ).
	// D15: Settings, as Admin_Page::preload_paths( 'plugin-settings' ).
	'plugin-settings': [ '/p21-flareo/v1/features', '/p21-flareo/v1/admin/plugin' ],
	setup: [ '/p21-flareo/v1/admin/setup', '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/mcp' ],
	// 1.1 (PR 4a): MCP Server, per tab, as WPD's Admin_Page::preload_paths( 'mcp', $tab ).
	// D19: Connections, per tab (as asked of WPD's Admin_Page::preload_paths( 'mcp', $tab )); with MCP off only API Providers loads.
	mcp:
		mcpTab === 'providers'
			? [ '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/plugin' ]
			: q.get( 'mcp' ) === 'off'
			? []
			: [ '/p21-flareo/v1/admin/mcp', mcpTab === 'changes' ? '/p21-flareo/v1/admin/mcp/changes?page=1&per_page=20&status=' : '/p21-flareo/v1/admin/mcp/apps' ],
	// D19: Context → Abilities, plus the other plugins' list while MCP is on.
	// Skills and Rules ("Coming soon") load nothing.
	context: contextTab !== 'abilities' ? [] : [ '/p21-flareo/v1/admin/context/abilities', ...( q.get( 'mcp' ) === 'off' ? [] : [ '/p21-flareo/v1/admin/mcp/others' ] ) ],
};
( async () => {
	if ( q.get( 'preload' ) !== '0' && PRELOAD[ screen ] ) {
		const cache: Record< string, { body: unknown; headers: Record< string, string > } > = {};
		for ( const path of PRELOAD[ screen ] ) cache[ path ] = { body: await mockApiFetch( { path } ), headers: {} };
		apiFetch.use( apiFetch.createPreloadingMiddleware( cache ) );
		( window as unknown as { __kbCalls: unknown[] } ).__kbCalls.length = 0; // the page's own preload is not a request
	}
	const s = document.createElement( 'script' );
	s.src = '/build/admin/admin.js';
	document.body.appendChild( s );
} )();
