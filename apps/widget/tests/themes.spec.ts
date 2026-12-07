// 1.0: one theme, DSGN21000x's "Soft", in light and dark; D33 (1.1): in Warm ink colours (design/widget-warm). Clean and
// Bold are gone; a stored theme value is ignored (ARCH, R3 decision 2). The contrast check measures the colours the
// widget really renders (each token resolved through a probe inside the shadow root), for every pair in
// design/widget-warm/contrast.md, so a token edit that breaks AA fails here.
import { expect, test, type Page } from '@playwright/test';

const sc = (name: string) => name + test.info().project.name.replace(/[^a-z]/g, '');
const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const panel = (p: Page) => p.locator('#flareo-panel');

/** Open the panel on a page whose own theme switch says light or dark (the widget follows it). */
async function open(p: Page, scenario: string, pageScheme: 'light' | 'dark', theme = '') {
	await p.goto(`/?s=${scenario}${theme ? '&theme=' + theme : ''}`);
	await p.evaluate((s) => document.documentElement.setAttribute('data-theme', s), pageScheme); // the widget follows it live
	await launcher(p).click();
	await expect(p.locator('.flareo-header__status')).toBeVisible();
}

/** Every token as the browser resolves it (rgb), read inside the open panel. */
async function tokens(p: Page, names: string[]): Promise<Record<string, number[]>> {
	return p.evaluate((list) => {
		const root = document.querySelector('flareo-chat')!.shadowRoot!;
		const probe = document.createElement('i');
		root.querySelector('.flareo-panel')!.appendChild(probe);
		const out: Record<string, number[]> = {};
		for (const n of list) {
			probe.style.color = `var(--flareo-${n})`;
			const c = getComputedStyle(probe).color; // color-mix() resolves to color(srgb r g b) with 0–1 channels
			const v = (c.match(/[\d.]+/g) || []).slice(0, 3).map(Number);
			out[n] = c.startsWith('color(') ? v.map((x) => Math.round(x * 255)) : v;
		}
		probe.remove();
		return out;
	}, names);
}

const lum = ([r, g, b]: number[]) => {
	const f = (v: number) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
	return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
};
const ratio = (a: number[], b: number[]) => {
	const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m);
	return (x + 0.05) / (y + 0.05);
};

// design/widget-warm/contrast.md: [foreground, background, minimum]. Text 4.5:1, UI parts 3:1.
const TEXT = 4.5;
const UI = 3;
const PAIRS: [string, string, number][] = [
	...(['surface', 'surface-body', 'surface-sunken', 'surface-hover', 'chip', 'danger-bg', 'warning-bg'] as const).map((bg) => ['ink', bg, TEXT] as [string, string, number]),
	...(['surface', 'surface-body', 'surface-sunken', 'surface-hover'] as const).map((bg) => ['ink-muted', bg, TEXT] as [string, string, number]),
	...(['surface', 'surface-sunken', 'surface-body'] as const).map((bg) => ['link', bg, TEXT] as [string, string, number]),
	['on-brand', 'brand', TEXT],
	['on-brand', 'brand-hover', TEXT],
	['on-deep', 'deep', TEXT],
	['on-deep-muted', 'deep', TEXT],
	['danger', 'danger-bg', TEXT],
	['on-danger', 'danger', TEXT],
	['danger', 'surface', TEXT],
	['warning', 'warning-bg', TEXT],
	['success', 'success-bg', TEXT],
	['success', 'surface', TEXT],
	['border-control', 'surface', UI],
	['border-control', 'surface-body', UI],
	['focus', 'surface', UI],
	['dot', 'ring', UI],
	['online', 'surface-body', UI],
];
// Brand fills (send, cite, primary button, the tab): the fill or its 1.5px ink edge must reach 3:1 (WCAG 1.4.11).
const FILLS = ['surface', 'surface-body'];

const CASES = [
	{ name: 'light', page: 'light' as const, ink: [0x1e, 0x1c, 0x18], body: [0xf5, 0xf0, 0xe8] },
	{ name: 'dark', page: 'dark' as const, ink: [0xf4, 0xf1, 0xe8], body: [0x14, 0x13, 0x11] },
];

for (const c of CASES) {
	test(`contrast: Warm ink ${c.name}, every pair in design/widget-warm/contrast.md passes`, async ({ page }) => {
		await open(page, sc('themesoft'), c.page);
		await expect(page.locator('flareo-chat')).toHaveAttribute('data-scheme', c.name);
		const names = [...new Set(PAIRS.flatMap(([a, b]) => [a, b]).concat(['brand', 'edge']))];
		const t = await tokens(page, names);
		// The design's own colours arrive (no owner colour set).
		expect(t.ink).toEqual(c.ink);
		expect(t['surface-body']).toEqual(c.body);
		expect(t.brand).toEqual([0xff, 0xc5, 0x31]);
		const failures: string[] = [];
		for (const [fg, bg, min] of PAIRS) {
			const r = ratio(t[fg], t[bg]);
			if (r < min) failures.push(`${fg} on ${bg}: ${r.toFixed(2)} < ${min}`);
		}
		for (const bg of FILLS) {
			const r = Math.max(ratio(t.brand, t[bg]), ratio(t.edge, t[bg]));
			if (r < UI) failures.push(`brand fill on ${bg}: ${r.toFixed(2)} < ${UI}`);
		}
		expect(failures).toEqual([]);
	});
}

// D33 (DSGN widget-warm §1–3): one rule draws the defaults and every owner's look.
const ALL = ['surface', 'surface-body', 'surface-sunken', 'surface-hover', 'border', 'border-control', 'ink', 'ink-muted', 'focus', 'link', 'danger-bg', 'warning-bg', 'chip', 'deep', 'on-deep', 'on-deep-muted', 'mark', 'brand', 'on-brand', 'edge'];
const hexOf = (c: number[]) => '#' + c.map((v) => v.toString(16).padStart(2, '0')).join('').toUpperCase();
for (const scheme of ['light', 'dark'] as const) {
	test(`D33 ${scheme}: saving the Look table's defaults draws exactly like an untouched site`, async ({ page, browser }) => {
		await open(page, sc('themesoft'), scheme);
		const untouched = await tokens(page, ALL);
		const ctx = await browser.newContext({ baseURL: test.info().project.use.baseURL });
		const saved = await ctx.newPage();
		await open(saved, sc('themedefs'), scheme);
		expect(await tokens(saved, ALL)).toEqual(untouched);
		await ctx.close();
		// …and those are DSGN's tokens-widget-warm.css values, within 1 step of rounding: muted text, control borders and
		// on-deep-muted round toward the text here (never under their contrast target), so a few channels differ by 1.
		const want = scheme === 'light'
			? { surface: '#FBF9F6', 'surface-body': '#F5F0E8', 'surface-sunken': '#F5F0E8', 'surface-hover': '#EEECE9', border: '#DCDAD7', 'border-control': '#8C8A87', 'ink-muted': '#605E5A', chip: '#E5E3E0', 'danger-bg': '#F4E4E0', 'warning-bg': '#EEE8DD', deep: '#1E1C18', 'on-deep-muted': '#CECECD', 'on-brand': '#1E1C18', edge: '#1E1C18' }
			: { surface: '#1F1D1A', 'surface-body': '#141311', 'surface-sunken': '#141311', 'surface-hover': '#2C2A26', border: '#3D3B37', 'border-control': '#7F7D77', 'ink-muted': '#B5B2AB', chip: '#34322F', 'danger-bg': '#352824', 'warning-bg': '#342E21', deep: '#302D28', 'on-deep-muted': '#D2D1D0', 'on-brand': '#1E1C18', edge: '#1E1C18' };
		expect(Object.fromEntries(Object.keys(want).map((k) => [k, hexOf(untouched[k])]))).toEqual(want);
	});

	test(`D33 ${scheme}: an owner's saved colours are kept, and deep follows them`, async ({ page }) => {
		await open(page, sc('themeowner'), scheme);
		const t = await tokens(page, ALL);
		const [bg, text] = scheme === 'light' ? ['#FFFFFF', '#0B3D2E'] : ['#10241D', '#E6F2EC'];
		expect([hexOf(t.surface), hexOf(t.ink)]).toEqual([bg, text]);
		// Light: deep is the text colour. Dark: the background, 6 points lighter. White reads on both.
		if (scheme === 'light') expect(hexOf(t.deep)).toBe(text);
		else expect(lum(t.deep)).toBeGreaterThan(lum(t.surface));
		expect(ratio(t['on-deep'], t.deep)).toBeGreaterThanOrEqual(TEXT);
		expect(ratio(t['on-deep-muted'], t.deep)).toBeGreaterThanOrEqual(TEXT);
		// Muted text and control borders reach their targets on the card and the body.
		for (const b of ['surface', 'surface-body']) {
			expect(ratio(t['ink-muted'], t[b])).toBeGreaterThanOrEqual(TEXT);
			expect(ratio(t['border-control'], t[b])).toBeGreaterThanOrEqual(UI);
		}
		expect(t['surface-sunken']).toEqual(t['surface-body']);
	});

	test(`D33 ${scheme}: a deep that can't carry white text falls back to the Warm ink deep`, async ({ page }) => {
		await open(page, sc('themeguard'), scheme);
		const t = await tokens(page, ['deep', 'on-deep', 'on-deep-muted']);
		expect(hexOf(t.deep)).toBe(scheme === 'light' ? '#1E1C18' : '#302D28');
		expect(ratio(t['on-deep-muted'], t.deep)).toBeGreaterThanOrEqual(TEXT);
	});
}

test('the tab: 62 × 56, flare yellow with the 1.5px ink edge, docked with no edge on the screen side', async ({ page }) => {
	await page.goto(`/?s=${sc('tablook')}`);
	await expect(launcher(page)).toBeVisible();
	await page.mouse.move(0, 0);
	await expect(launcher(page)).toHaveCSS('width', '62px');
	await launcher(page).evaluate((el) => Promise.all(el.getAnimations().map((a) => a.finished))); // the arrival slide
	const look = await launcher(page).evaluate((el) => {
		const cs = getComputedStyle(el);
		const r = el.getBoundingClientRect();
		// 1.5px: engines snap borders to device pixels (1px at DPR 1), so check it against the spec's 1.5 in CSS terms.
		const w = (v: string) => (parseFloat(v) >= 1 ? 'edge' : v);
		return { bg: cs.backgroundColor, edge: [cs.borderTopColor, w(cs.borderTopWidth), w(cs.borderLeftWidth), cs.borderRightWidth], radius: [cs.borderTopLeftRadius, cs.borderTopRightRadius], h: r.height, right: Math.round(innerWidth - r.right) };
	});
	expect(look).toEqual({ bg: 'rgb(255, 197, 49)', edge: ['rgb(30, 28, 24)', 'edge', 'edge', '0px'], radius: ['28px', '0px'], h: 56, right: 0 });
});

test('a stored theme is ignored: no data-theme, the Soft tab inline and after /config, no REST call before use', async ({ page, request }) => {
	for (const theme of ['bold', 'clean']) {
		const s = sc('stored' + theme);
		await page.goto(`/?s=${s}&theme=${theme}`);
		await expect(launcher(page)).toBeVisible();
		await expect(page.locator('flareo-chat')).not.toHaveAttribute('data-theme', /.*/);
		expect(await launcher(page).evaluate((el) => getComputedStyle(el).backgroundColor)).toBe('rgb(255, 197, 49)');
		expect((await (await request.get('/__log')).json()).filter((r: { scenario: string }) => r.scenario === s)).toHaveLength(0);
		await launcher(page).click();
		await expect(page.locator('.flareo-header__status')).toBeVisible();
		await expect(page.locator('flareo-chat')).not.toHaveAttribute('data-theme', /.*/);
		await page.evaluate(() => sessionStorage.clear());
	}
});

test('an owner brand colour still applies, with a readable label and hover', async ({ page }) => {
	await open(page, 'brand', 'light');
	const t = await tokens(page, ['brand', 'on-brand', 'brand-hover']);
	expect(t.brand).toEqual([0xb4, 0x48, 0x2a]);
	expect(ratio(t['on-brand'], t.brand)).toBeGreaterThanOrEqual(TEXT);
	expect(ratio(t['on-brand'], t['brand-hover'])).toBeGreaterThanOrEqual(ratio(t['on-brand'], t.brand));
});

// J2 (JS audit): only #rrggbb is a brand colour, as the server stores; var(), currentColor, color-mix(), rgb() and
// short hex are ignored, so the defaults stay.
test('brand colours other than #rrggbb are ignored: no brand or palette property is set', async ({ page }) => {
	await open(page, 'brandsyntax', 'light');
	const set = await page.locator('flareo-chat').evaluate((host) =>
		[...(host as HTMLElement).style].filter((k) => /^--flareo-(brand|on-brand|brand-hover|surface|ink)/.test(k)),
	);
	expect(set).toEqual([]);
});

test('no web fonts: the system stack only', async ({ page }) => {
	const fonts: string[] = [];
	page.on('request', (r) => r.resourceType() === 'font' && fonts.push(r.url()));
	await page.goto(`/?s=${sc('sysfont')}`);
	await launcher(page).click();
	await expect(panel(page)).toBeVisible();
	const family = await page.evaluate(() => getComputedStyle(document.querySelector('flareo-chat')!.shadowRoot!.querySelector('.flareo-panel')!).getPropertyValue('--flareo-font'));
	expect(family).not.toMatch(/Funnel|Space Mono/);
	expect(fonts).toEqual([]);
});
