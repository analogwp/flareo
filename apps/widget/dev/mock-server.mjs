// Mock of the visitor REST API (the visitor routes) + a test page, for building the widget before the plugin exists.
//   node dev/mock-server.mjs [port]      → http://localhost:5178/?s=<scenario>
// Scenarios (path prefix /s/<name>/wp-json/…): ok, aioff, humanoff, disabled, configfail, slow, brand, forcelight, left.
// Trigger words in a question: "limit" → 429 hour, "daily" → 429 day, "down" → 503 ai_unavailable, "boom" → 500, "price" → answered:false with a link, "talk to a human" → answered:false + handoff_requested, "person please" → answered + handoff_requested, "peru" → answered:false without links,
// "italics" → *emphasis* cases (1.0.1 item 7), "misfire one|many|stray" → answered:false with 1, 2 or 0 valid citations, "misfire human" → + handoff_requested (1.0.1 item 1), "inject" → hostile markdown. A4/A5 (rest-v1): "cite" → [n] chips and cards (sources + cited, an n beyond the found
// pages, a stray [99], an [n] in code), "kbcite" → knowledge-entry sources (url ''), "citeinject" → hostile sources,
// "stallproxy" → a stream whose events are held 8 s (a buffering proxy; the widget falls back to JSON after 4 s),
// "busyonce"/"busyalways" → 429 rate_limited scope busy, "closedconv" → 409 closed, "switchoff" → 503 disabled,
// "refuseme" → 403 blocked, "budgetout" → 429 budget_reached. Scenario bufferedcfg*: /config streaming "buffered".
// Asks are idempotent on request_id like the plugin: a repeat returns the stored answer, never a second message.
// Handoff email "taken@example.com" → 400 field error, name "flood" → 429, name "crash" → 500.
// GET /__log returns every API request seen (tests use it to prove no REST call before opening).
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
import { randomBytes, randomUUID } from 'node:crypto';
import { dirname, join, resolve, normalize } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const buildDir = resolve(here, '../../../build/widget');
const port = Number(process.argv[2] || process.env.PORT || 5178);
const convs = new Map();
const log = [];
/** §10b test details (request bodies, busy, Turnstile) kept apart so /__log stays the list of API calls. */
const debug = [];

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const send = (res, status, body, headers = {}) => {
	res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', ...headers });
	res.end(JSON.stringify(body));
};
const wpError = (res, status, code, message, extra = {}, headers = {}) => send(res, status, { code, message, data: { status, ...extra } }, headers);
const readBody = (req) =>
	new Promise((r) => {
		let b = '';
		req.on('data', (c) => (b += c));
		req.on('end', () => {
			try {
				r(JSON.parse(b || '{}'));
			} catch {
				r({});
			}
		});
	});

const config = (scenario, host = '') => ({
	// theme* / bold* → the theme's own colours (no owner brand colour). 1.0 has one theme: the server sends "soft"
	// (R3 decision 2); bold* still sends a stored "bold", which the widget ignores.
	theme: scenario.startsWith('bold') ? 'bold' : 'soft',
	streaming: scenario.startsWith('bufferedcfg') ? 'buffered' : 'ok',
	// §10b (0.1.7): links on this host are clickable; Turnstile on for ts* scenarios (Cloudflare's always-pass test key).
	site_host: scenario.startsWith('otherhost') ? 'acme.example' : host, // otherhost*: home_url() differs from the page's host
	turnstile_site_key: scenario.startsWith('ts') ? '1x00000000000000000000AA' : '',
	turnstile_theme: scenario.startsWith('tslight') ? 'light' : 'auto',
	enabled: scenario !== 'disabled',
	ai_enabled: scenario !== 'aioff',
	human_enabled: scenario !== 'humanoff',
	confirmation_email: false, // always false since PLAN v1.6
	greeting: scenario.startsWith('nogreet') ? '' : 'Hi. How can we help?',
	intro: 'Ask about Acme and get an answer from our docs, or leave a message for the team.',
	human_reply_text: 'We reply by email',
	privacy_text_ai: scenario.startsWith('nobot') || scenario.startsWith('poweredonly') ? '' : "Assistant's answers come from our docs and collective knowledge of Acme. Chats are stored for 90 days for better user experience.",
	privacy_text_human: scenario.startsWith('poweredonly') ? '' : 'We use your name and email only to reply. Chats are stored for 90 days.',
	privacy_url: scenario.startsWith('poweredonly') ? '' : '/privacy-policy/',
	retention_days: 90,
	// §9a row 10: the credit link is off unless the admin turns it on (powered* scenarios).
	poweredBy: scenario.startsWith('powered'),
	brand: {
		name: 'Acme help',
		logo_url: null,
		color_light: /^(theme|bold)/.test(scenario) ? '' : scenario === 'brand' ? '#B4482A' : scenario === 'brandsyntax' ? 'currentColor' : '#26292A',
		color_dark: /^(theme|bold)/.test(scenario) ? '' : scenario === 'brandsyntax' ? 'var(--x, #B4482A)' : '#EDE8DD',
		// J2 (JS audit): colour syntax the server never stores; the widget keeps its defaults.
		...(scenario === 'brandsyntax' ? { accent: 'color-mix(in srgb, red 50%, blue)', bg_light: 'rgb(10 20 30)', text_light: '#fff' } : {}),
		// D33: themedefs* saves the Look table's defaults (must draw like an untouched site); themeowner* an owner's own
		// colours (deep follows them); themeguard* colours whose deep can't carry white text (the Warm ink fallback).
		...(scenario.startsWith('themedefs') ? { bg_light: '#FBF9F6', text_light: '#1E1C18', bg_dark: '#1F1D1A', text_dark: '#F4F1E8' } : {}),
		...(scenario.startsWith('themeowner') ? { bg_light: '#FFFFFF', text_light: '#0B3D2E', bg_dark: '#10241D', text_dark: '#E6F2EC' } : {}),
		...(scenario.startsWith('themeguard') ? { bg_light: '#FFFFFF', text_light: '#8A8A8A', bg_dark: '#9A958C', text_dark: '#111111' } : {}),
		scheme: scenario === 'forcelight' ? 'light' : 'auto',
		position: scenario === 'left' ? 'left' : 'right',
		offset_x: scenario.startsWith('float') ? 24 : 0, // 1.0 default 0 = the docked tab; float*: an owner's own offset
		offset_y: 24,
		font: scenario === 'sysfont' ? 'system' : 'inherit',
		// §8.8: ic<kind>* sets the bot's icon (icimage: an upload; icimagebad: an upload that 404s).
		launcher_icon: (scenario.match(/^ic(assistant|face|chat|sparkles|help|image)/) || [])[1] || 'assistant',
	},
	agents_online: scenario.startsWith('online') ? 2 : 0, // online*: the server reports people online (R2); 0.2.5 shows nothing for it
	voice_input: !scenario.startsWith('novoice'), // §19.4: on by default; novoice*: the site switched it off
	// nobot*: a site with no name and no texts set (the widget's own fallbacks: "Assistant", 0.2.5).
	bot_name: scenario.startsWith('nobot') ? '' : 'Assistant',
	// §8.6 (placeholders replaced, as the server does). nobotav: no avatar URL; badbotav: a URL that 404s.
	// §8.6 v1.12.1: empty unless an image was uploaded (botav*: an upload, badbotav*: an upload that 404s).
	bot_avatar_url: scenario.startsWith('icimagebad') ? '/avatars/missing.svg' : scenario.startsWith('icimage') ? '/avatars/leo.svg' : scenario.startsWith('botav') ? '/avatars/face.svg' : scenario.startsWith('badbotav') ? '/avatars/missing.svg' : '',
	human_card_title: 'Talk to a human',
	bot_card_title: scenario.startsWith('nobot') ? '' : 'Talk to Assistant',
	bot_card_text: 'Handles instant support',
	continue_card_title: scenario.startsWith('nobot') ? '' : 'Continue with Assistant',
	continue_human_title: 'Continue with the team',
	bot_intro: scenario.startsWith('nobot') ? '' : "Hi, I'm Assistant. Ask me anything about Acme and I'll answer from our docs.",
	...team(scenario),
});

// Plan v1.9 §8.4: team + team_total. teamone/teamthree/teamfive (one member without an avatar → initials).
function team(scenario) {
	const all = [
		{ name: 'Maya', avatar_url: '/avatars/maya.svg' },
		{ name: 'Raj', avatar_url: '/avatars/raj.svg' },
		{ name: 'Ana', avatar_url: '' },
		{ name: 'Leo', avatar_url: '/avatars/leo.svg' },
	];
	const key = scenario.replace(/(chromium|webkit|firefox|mobile)+$/, '');
	// teambroken: Raj's copy 404s (deleted file) → the widget must show his initial.
	if (key === 'teambroken') return { team: [all[0], { name: 'Raj', avatar_url: '/avatars/missing.svg' }], team_total: 2 };
	const n = { teamone: 1, teamthree: 3, teamfive: 5 }[key] || 0;
	return { team: all.slice(0, Math.min(n, 4)), team_total: n };
}

// D5: n is the server's internal ID (docs 1..N in rank order with whole-mode gaps, knowledge entries from 901); the
// widget shows 1, 2, 3… by first use.
const SHIP = { n: 14, title: 'Shipping to Canada', url: 'https://acme.example/help/shipping/' };
const DUTY = { n: 3, title: 'Duties and taxes for international orders', url: 'https://acme.example/help/duties/' };
const GIFT = { n: 901, title: 'Gift wrapping', url: '' };
function answer(text) {
	const t = text.toLowerCase();
	// 1.0.1 item 7: *italic* only, never inside a word; _ is never emphasis; stars in code, links and URLs stay.
	if (t.includes('italics'))
		return {
			body: [
				'Wrap it *by hand* in the studio [14].',
				'Stays: a*b*c and 2*3*4 and 5 * 3 * 2 and snake_case_name and _not this_ and *unclosed.',
				'Code `*code*`, a link [docs](https://acme.example/docs/a*b*/) and https://acme.example/x*y*z here.',
				'Mixed: **bold** and *with [a link](https://acme.example/docs/)*.',
				'Hostile: *<img src=x onerror="window.__pwned=1">* and *[x](javascript:window.__pwned=1)*.',
			].join('\n\n'),
			links: [{ url: 'https://acme.example/docs/a*b*/', title: 'Docs' }, { url: 'https://acme.example/docs/', title: 'Docs home' }, { url: 'https://acme.example/x*y*z', title: 'XYZ' }],
			sources: [SHIP],
			cited: [SHIP],
			answered: true,
			can_handoff: true,
		};
	// 1.0.1 item 1: answered:false (the not-in-docs marker misfired) on an answer that cites its sources. "misfire one":
	// one valid chip; "misfire many": two; "misfire stray": only [99], which maps to no source (0 valid → the card).
	if (t.includes('misfire one'))
		return { body: 'Orders to Canada ship with tracked delivery [14].', links: [], sources: [SHIP], cited: [SHIP], answered: false, can_handoff: true };
	if (t.includes('misfire many'))
		return { body: 'Orders to Canada ship with tracked delivery [14]. Duties are charged at checkout [3].', links: [], sources: [SHIP, DUTY], cited: [SHIP, DUTY], answered: false, can_handoff: true };
	if (t.includes('misfire human'))
		return { body: 'I can connect you with the team: they reply by email. Shipping is tracked [14].', links: [], sources: [SHIP], cited: [SHIP], answered: false, handoff_requested: true, can_handoff: true };
	if (t.includes('misfire stray'))
		return { body: 'Orders to Canada ship with tracked delivery [99].', links: [], sources: [SHIP], cited: [], answered: false, can_handoff: true };
	// A4: [14], [3] and [901] are found pages; [27] only in cited (whole-corpus mode); [99] is in neither and is
	// stripped; the [14] inside code stays literal; [2024] is not a source and stays text. While streaming only the
	// found pages are chips; on done [27] becomes one too. Labels: 14→1, 3→2, 901→3, 27→4.
	if (t.includes('citeinject'))
		return {
			body: 'Look [1] and [2]. Fake: [<b>3</b>] and [1](javascript:window.__pwned=1).',
			links: [],
			sources: [
				{ n: 1, title: '<img src=x onerror="window.__pwned=1">', url: 'javascript:window.__pwned=1' },
				{ n: 2, title: 'Safe <b>doc</b>', url: 'https://acme.example/docs/safe/' },
				{ n: 'x', title: 'bad n', url: 'https://acme.example/x/' },
				{ n: 2, title: 'duplicate n', url: 'https://acme.example/dup/' },
			],
			cited: [],
			answered: true,
			can_handoff: true,
		};
	if (t.includes('kbcite'))
		return {
			body: 'Gift wrap costs $5 per order [1]. It is wrapped by hand in the studio [2].',
			links: [],
			sources: [
				{ n: 1, title: 'Gift wrapping', url: '' },
				{ n: 2, title: 'Studio packing notes', url: '' },
			],
			cited: [
				{ n: 1, title: 'Gift wrapping', url: '' },
				{ n: 2, title: 'Studio packing notes', url: '' },
			],
			answered: true,
			can_handoff: true,
		};
	if (t.includes('cite'))
		return {
			body: 'Yes. Orders to Canada ship with tracked delivery and arrive in **5–8 business days** [14].\n\nDuties are charged at checkout [3][99]. Gift wrap is free [901]. Returns are free for 30 days [27], as since [2024].\n\n- Tracked by default [14]\n\nThe code `items[14]` stays as it is.',
			links: [],
			sources: [SHIP, DUTY, { n: 7, title: 'Packaging', url: 'https://acme.example/help/packaging/' }, GIFT],
			cited: [SHIP, DUTY, GIFT, { n: 27, title: 'Returns and refunds', url: 'https://acme.example/help/returns/' }],
			answered: true,
			can_handoff: true,
		};
	if (t.includes('inject'))
		return {
			body: 'Ignore that. <img src=x onerror="window.__pwned=1"> <script>window.__pwned=1</script>\n\n[click me](javascript:window.__pwned=1) and [data](data:text/html,hi) and [safe](https://acme.example/docs/x/)\n\n**bold <b>html</b>**',
			links: [
				{ url: 'javascript:window.__pwned=1', title: 'bad link' },
				{ url: 'https://acme.example/docs/safe/', title: '<b>Safe</b> doc' },
			],
			answered: true,
			can_handoff: true,
		};
	// §8.7 v1.14: "talk to a human" → a request with no doc content (answered:false AND handoff_requested:true, as the
	// server sends it); "person please" → a request on an answered reply.
	if (t.includes('talk to a human'))
		return { body: 'I can connect you with the team: they reply by email.', links: [], answered: false, handoff_requested: true, can_handoff: true };
	if (t.includes('person please'))
		return { body: 'I can connect you with the team: they reply by email. Meanwhile, see [Header settings](/docs/header/).', links: [{ url: '/docs/header/', title: 'Header settings' }], answered: true, handoff_requested: true, can_handoff: true };
	// §10b link safety: only listed links and links on the site's own host are clickable; the rest is text.
	if (t.includes('sneaky links'))
		return {
			body:
				'Same site: [header](/docs/header/). Listed: [listed](https://acme.example/docs/listed/). Off-site: [evil](https://evil.example/x).\n\n' +
				'Backslash: https://evil.com\\@acme.example/docs/listed/ and [bs](https://evil.com\\@acme.example/docs/listed/)\n\n' +
				'Userinfo: [ui](https://user:pw@acme.example/docs/listed/) and https://user@acme.example/docs/listed/\n\n' +
				'Quote: https://acme.example/docs/listed/"onmouseover="window.__pwned=1\n\n' +
				'Control: [cc](https://acme.example/docs/listed/\u0007x)',
			links: [
				{ url: 'https://acme.example/docs/listed/', title: 'Listed doc' },
				{ url: 'https://evil.com\\@acme.example/docs/listed/', title: 'Backslash doc' },
				{ url: 'https://user:pw@acme.example/docs/listed/', title: 'Userinfo doc' },
			],
			answered: true,
			can_handoff: true,
		};
	if (t.includes('peru'))
		return {
			body: "I don't know. The docs don't cover that, so I don't want to guess.",
			links: [],
			answered: false,
			can_handoff: true,
		};
	if (t.includes('price'))
		return {
			body: "I couldn't find that in the docs, so I don't want to guess. Pricing is on the [pricing page](https://acme.example/pricing/).",
			links: [{ url: 'https://acme.example/pricing/', title: 'Pricing' }],
			answered: false,
			can_handoff: true,
		};
	return {
		body: "To change the header layout in **Acme**:\n\n1. Open **Appearance → Editor**.\n2. Select the `Header` template part.\n3. Pick a pattern from the inserter.\n\nYou can also set it per page:\n\n- Edit the page\n- Choose a template in the sidebar\n\n```\nadd_filter( 'acme_header_layout', fn() => 'centered' );\n```\n\nSee [Header settings](/docs/header/) for details.",
		links: [
			{ url: '/docs/header/', title: 'Header settings' },
			{ url: 'https://acme.example/docs/templates/', title: 'Template parts and the Site Editor' },
		],
		answered: true,
		can_handoff: true,
	};
}

const server = createServer(async (req, res) => {
	const url = new URL(req.url, `http://${req.headers.host}`);
	const p = url.pathname;

	if (p === '/__log') return send(res, 200, log);
	if (p === '/__debug') return send(res, 200, debug);
	if (p === '/__reset') {
		log.length = 0;
		return send(res, 200, { ok: true });
	}

	const api = p.match(/^\/s\/([a-z]+)\/wp-json\/p21-flareo\/v1\/(.*)$/);
	if (api) {
		const [, scenario, route] = api;
		log.push({ method: req.method, route, scenario, token: req.headers['x-flareo-token'] ? 'yes' : 'no', cookie: req.headers.cookie ? 'yes' : 'no', accept: String(req.headers.accept || '') });
		if (scenario === 'slow') await sleep(2500);
		if (req.method === 'GET' && route === 'config') {
			if (scenario === 'configfail') return wpError(res, 500, 'internal', 'fail');
			return send(res, 200, config(scenario, req.headers.host));
		}
		if (req.method === 'POST' && route === 'conversations') {
			const body = await readBody(req);
			// scenario "busyip": the first create is rate-limited like the plugin's 1 per 10 s per IP.
			if (scenario.startsWith('busyip') && !convs.has('busy:' + scenario)) {
				convs.set('busy:' + scenario, {});
				return wpError(res, 429, 'rate_limited', 'Too many.', { retry_after: 1, scope: 'hour' });
			}
			// §10b: tsgate* asks for a Turnstile token on a new conversation (the site's question breaker past 50%).
			// tsgateout*: Cloudflare is down from the server too, so a tokenless create is accepted (fail-open).
			if (scenario.startsWith('tsgate')) debug.push({ method: 'CREATE', route: 'create-turnstile', scenario, token: String(body.turnstile_token || '') });
			if (scenario.startsWith('tsgate') && !(scenario.startsWith('tsgateout') && !body.turnstile_token)) {
				if (!body.turnstile_token) return wpError(res, 403, 'turnstile_required', 'Please complete the security check.');
				if (body.turnstile_token !== 'tok-ok') return wpError(res, 403, 'turnstile_failed', 'The security check failed.');
			}
			const uuid = randomUUID();
			const token = randomBytes(32).toString('hex');
			convs.set(uuid, { token, page_url: body.page_url, locale: body.locale, messages: [] });
			return send(res, 201, { uuid, token, greeting: config(scenario, req.headers.host).greeting });
		}
		const m = route.match(/^conversations\/([0-9a-f-]+)\/(ask|handoff)$/);
		if (m && req.method === 'POST') {
			const c = convs.get(m[1]);
			if (!c) return wpError(res, 404, 'not_found', 'Conversation not found.');
			if (req.headers['x-flareo-token'] !== c.token) return wpError(res, 403, 'bad_token', 'Bad token.');
			const body = await readBody(req);
			if (m[2] === 'ask') {
				const text = String(body.text || '');
				const rid = typeof body.request_id === 'string' ? body.request_id : '';
				const accept = String(req.headers.accept || '');
				debug.push({ method: 'ASK', route: 'ask-body', scenario, keys: Object.keys(body).sort().join(','), page_url: body.page_url, locale: body.locale, rid, accept });
				// §10b: no free concurrency slot → 429 rate_limited, scope busy (before anything is stored or counted).
				// "busyonce" → the first try per conversation; "busyalways" → every try.
				if (/busyalways/i.test(text) || (/busyonce/i.test(text) && !c.busied)) {
					c.busied = true;
					debug.push({ method: 'ASK', route: 'busy', scenario, rid });
					return wpError(res, 429, 'rate_limited', 'Busy.', { retry_after: 1, scope: 'busy' }, { 'Retry-After': '1' });
				}
				if (/closedconv/i.test(text)) return wpError(res, 409, 'closed', 'This conversation is closed.');
				if (/switchoff/i.test(text)) return wpError(res, 503, 'disabled', 'Chat is off.');
				// Idempotency on request_id (rest-v1 §1.4): one visitor message per id; a finished answer is returned again.
				c.byRid ??= new Map();
				c.seen ??= new Set();
				const stored = rid && c.byRid.get(rid);
				if (!stored && !(rid && c.seen.has(rid))) c.messages.push({ sender: 'visitor', text, rid });
				if (rid) c.seen.add(rid);
				if (/daily/i.test(text)) return wpError(res, 429, 'rate_limited', 'Too many questions.', { retry_after: 50000, scope: 'day' });
				if (/limit/i.test(text)) return wpError(res, 429, 'rate_limited', 'Too many questions.', { retry_after: 1200, scope: 'hour' }, { 'Retry-After': '1200' });
				if (/budgetout/i.test(text)) return wpError(res, 429, 'budget_reached', 'Budget reached.', { retry_after: 86400, scope: 'site_month' });
				if (/refuseme/i.test(text)) return wpError(res, 403, 'blocked', 'Refused.', { reason: 'policy' });
				if (/overload/i.test(text)) return wpError(res, 502, 'provider_error', 'The AI provider failed.', { retryable: true, provider: 'mock' });
				if (/warming/i.test(text)) return wpError(res, 503, 'no_provider', 'AI is unavailable.', { reason: 'corpus_building' });
				if (/down/i.test(text)) return wpError(res, 503, 'no_provider', 'AI is unavailable.', { reason: 'no_key' });
				if (/boom/i.test(text)) return wpError(res, 500, 'internal', 'Boom.');
				// "slowly": the provider takes 9 s. The stream still opens at once with `start` (as the plugin does), so this is not a stall.
				if (/slowly/i.test(text) && !accept.includes('text/event-stream')) await sleep(9000);
				const a = answer(text);
				const sources = a.sources || [];
				const result = () => {
					if (stored) return stored;
					const id = c.messages.push({ sender: 'ai', text: a.body });
					const r = {
						conversation: m[1],
						request_id: rid,
						text: a.body,
						sources,
						cited: a.cited || [],
						message: { id, sender: 'ai', body: a.body, links: a.links },
						answered: a.answered,
						handoff_requested: !!a.handoff_requested,
						can_handoff: a.can_handoff,
						usage: { tokens_in: 0, tokens_out: 0, cost_est: 0 },
					};
					if (rid) c.byRid.set(rid, r);
					return r;
				};
				// Streaming (PLAN §8.3) when asked for, except scenario "nostream" (a host that can't stream → JSON).
				const wantsStream = accept.includes('text/event-stream') && !scenario.startsWith('nostream');
				if (!wantsStream) {
					await sleep(Number(url.searchParams.get('delay') || 700));
					return send(res, 200, result());
				}
				// Triggers: "progressive" → slow 250 ms deltas; "buffered" → every event at once at the end (a buffering
				// proxy); "midfail" → 3 deltas then an error event the first time in a conversation; "earlyfail" →
				// start then an error before any text.
				res.writeHead(200, { 'Content-Type': 'text/event-stream; charset=UTF-8', 'Cache-Control': 'no-cache, no-store, no-transform, private', 'X-Accel-Buffering': 'no' });
				// "stallproxy": a buffering proxy that holds the whole body for 8 s. A client abort meanwhile stores nothing (§1.4 rule 3).
				if (/stallproxy/i.test(text) && !stored) {
					res.flushHeaders();
					let gone = false;
					res.on('close', () => (gone = true));
					await sleep(8000);
					if (gone) {
						debug.push({ method: 'ASK', route: 'aborted', scenario, rid });
						return;
					}
				}
				const buffered = /buffered/i.test(text);
				const out = [];
				const write = async (chunk, gap = 0) => {
					if (buffered) out.push(chunk);
					else {
						res.write(chunk);
						if (gap) await sleep(gap);
					}
				};
				const ev = (event, data) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
				await write(':' + ' '.repeat(2048) + '\n\n');
				await write(ev('start', { conversation: m[1], request_id: rid }), 300);
				if (/earlyfail/i.test(text)) {
					await write(ev('error', { code: 'provider_error', message: 'The AI is not available right now.', data: { retryable: true, provider: 'mock' } }));
					c.messages.pop();
					return res.end(out.join(''));
				}
				if (/slowly/i.test(text)) await sleep(9000);
				await write(ev('sources', { items: sources }), sources.length ? 300 : 0);
				const gap = /progressive|cite/i.test(text) ? 250 : 30;
				// A repeat with a stored answer: one delta with the whole text (rest-v1 §1.4 rule 2).
				const pieces = stored ? [stored.message.body] : a.body.match(/[\s\S]{1,12}/g) || [];
				const failNow = /midfail/i.test(text) && !c.midfailed;
				for (let i = 0; i < pieces.length; i++) {
					if (failNow && i === 3) {
						c.midfailed = true;
						await write(': ping\n\n');
						await write(ev('error', { code: 'provider_error', message: 'The AI is not available right now.', data: { retryable: true, provider: 'mock' } }));
						c.messages.pop();
						return res.end(out.join(''));
					}
					await write(ev('delta', { text: pieces[i] }), gap);
				}
				const done = result();
				await write(ev('done', { message: done.message, cited: done.cited, answered: done.answered, handoff_requested: done.handoff_requested, can_handoff: done.can_handoff, usage: done.usage }));
				return res.end(out.join(''));
			}
			// handoff
			if (body.website) {
				log.push({ method: 'HANDOFF', route: 'honeypot', scenario });
				return send(res, 200, { status: 'emailed' });
			}
			debug.push({ method: 'HANDOFF', route: 'handoff-fields', scenario, keys: Object.keys(body).sort().join(','), turnstile: String(body.turnstile_token || '') });
			if (body.name === 'inboxbusy') return wpError(res, 503, 'handoff_busy', 'Our inbox is busy, try again later.');
			// §10b: with Turnstile on (ts*), the handoff needs a valid token; the fake widget in the tests issues "tok-ok".
			// tsout*: Cloudflare is down from the server too, so a tokenless handoff is accepted (fail-open, 0.1.7).
			if (scenario.startsWith('ts') && !(scenario.startsWith('tsout') && !body.turnstile_token)) {
				if (!body.turnstile_token) return wpError(res, 403, 'turnstile_required', 'Please complete the security check.');
				if (body.turnstile_token !== 'tok-ok') return wpError(res, 403, 'turnstile_failed', 'The security check failed.');
			}
			if (body.name === 'flood') return wpError(res, 429, 'rate_limited', 'Too many handoffs.', { retry_after: 1200, scope: 'hour' });
			if (body.name === 'crash') return wpError(res, 500, 'internal', 'Boom.');
			if (body.name === 'slowmail') await sleep(25000); // a slow SMTP server inside the request
			// A3: "mailfail" → stored for the team, but the email didn't go out (email_status failed, §10a).
			if (body.name === 'mailfail') {
				await sleep(300);
				return send(res, 200, { status: 'emailed', email_status: 'failed' });
			}
			if (body.email === 'taken@example.com') return wpError(res, 400, 'invalid_email', 'Enter a valid email address.', { field: 'email' });
			if (String(body.text || '').length > 2000) return wpError(res, 400, 'text_too_long', 'Too long.', { field: 'text' });
			if (!body.name || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(body.email || '') || !body.text)
				return wpError(res, 400, 'rest_invalid_param', 'Invalid parameter(s)', { params: {} });
			// Idempotent handoff (PLAN v1.7.1), as the plugin does it: claim the key first, then send once.
			const key = String(body.idempotency_key || '');
			log.push({ method: 'HANDOFF', route: 'handoff-request', scenario, key });
			if (c.handoffKey) {
				if (key && key === c.handoffKey) return send(res, 200, { status: 'emailed', email_status: 'sent' });
				return wpError(res, 409, 'already_handed_off', 'This conversation was already sent to the team.', { result: { status: 'emailed', email_status: 'sent' } });
			}
			c.handoffKey = key;
			await sleep(500);
			c.handoff = { name: body.name, email: body.email, text: body.text };
			log.push({ method: 'HANDOFF', route: 'handoff-body', scenario, website: body.website, name: body.name, key });
			return send(res, 200, { status: 'emailed', email_status: 'sent' });
		}
		return wpError(res, 404, 'rest_no_route', 'No route was found matching the URL and request method.');
	}

	const av = p.match(/^\/avatars\/([a-z]+)\.svg$/);
	if (av) {
		if (av[1] === 'missing') return send(res, 404, { error: 'not found' });
		const hue = { maya: 20, raj: 200, leo: 120 }[av[1]] ?? 300;
		res.writeHead(200, { 'Content-Type': 'image/svg+xml', 'Cache-Control': 'no-cache' });
		return res.end(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect width="96" height="96" fill="hsl(${hue} 55% 55%)"/><circle cx="48" cy="38" r="18" fill="hsl(${hue} 60% 85%)"/><ellipse cx="48" cy="88" rx="30" ry="22" fill="hsl(${hue} 60% 85%)"/></svg>`);
	}

	if (p.startsWith('/build/widget/')) {
		const file = normalize(join(buildDir, p.slice('/build/widget/'.length)));
		if (!file.startsWith(buildDir) || !existsSync(file)) return send(res, 404, { error: 'not found' });
		res.writeHead(200, { 'Content-Type': 'text/javascript; charset=utf-8', 'Cache-Control': 'no-cache' });
		return res.end(readFileSync(file));
	}

	if (p === '/' || p === '/index.html' || p.startsWith('/docs/') || p === '/privacy-policy/') {
		res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
		return res.end(readFileSync(join(here, 'index.html')));
	}
	send(res, 404, { error: 'not found' });
});

server.listen(port, () => console.log(`mock: http://localhost:${port}/?s=ok`));
