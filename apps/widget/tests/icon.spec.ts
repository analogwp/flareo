// PLAN v1.18 §8.8 (0.1.8): one Rio icon, set by brand.launcher_icon, drawn the same in every place Rio appears:
// the launcher, the Talk to Rio / Continue card, the AI chat header and each "Rio · AI" label. Since 1.0 the teaser
// has no avatar: it sits beside the tab, which carries the icon.
// All 5 projects (@mobile). FLAREO_SHOTS=<dir> also saves the launcher, teaser, home and chat for `assistant` and `image`.
import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';

const shots = process.env.FLAREO_SHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const KINDS = ['assistant', 'face', 'chat', 'sparkles', 'help', 'image'] as const;
const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const panel = (p: Page) => p.locator('#flareo-panel');

/** Open a page with this icon inline (boot) and in /config; teaser on. */
async function open(p: Page, kind: string, extra = '') {
	await p.goto(`/?s=ic${kind}${extra ? extra : ''}&teaser=1&icon=${kind}${extra === 'bad' ? '&av=bad' : ''}`);
	await expect(launcher(p)).toBeVisible();
}

/** A fingerprint of the icon in each place: the SVG path data (and circle/rect for the Rio face), or the img src. */
const fingerprints = (p: Page) =>
	p.evaluate(() => {
		const sr = document.querySelector('flareo-chat')!.shadowRoot!;
		const fp = (el: Element | null) => {
			if (!el) return 'missing';
			const img = el.querySelector('img');
			if (img) return 'img:' + new URL(img.src).pathname;
			const svg = el.querySelector('svg');
			if (!svg) return 'empty';
			return [...svg.querySelectorAll('path, circle, rect')].map((n) => n.tagName + ':' + (n.getAttribute('d') || n.getAttribute('r') || n.getAttribute('width'))).join('|');
		};
		const kind = (el: Element | null) => [...(el?.classList || [])].find((c) => c.startsWith('flareo-bot--')) || 'none';
		const places = {
			launcher: sr.querySelector('.flareo-launcher .i-chat'),
			card: sr.querySelector('.flareo-option--bot .flareo-bot-av'),
			header: sr.querySelector('.flareo-header__id .flareo-bot-av'),
			label: sr.querySelector('.flareo-log .flareo-msg__head .flareo-bot-av'),
		};
		return Object.fromEntries(Object.entries(places).map(([k, el]) => [k, { kind: kind(el), fp: fp(el) }]));
	});

for (const kind of KINDS) {
	test(`one icon (${kind}): the launcher, Rio card, AI chat header and "Rio · AI" label all match @mobile`, async ({ page }, info) => {
		await open(page, kind);
		await expect(page.locator('flareo-chat .flareo-teaser')).toBeVisible({ timeout: 5000 });
		const before = await fingerprints(page); // the launcher, before the panel loads
		await launcher(page).click();
		await expect(page.locator('.flareo-option--bot')).toBeVisible();
		await page.locator('.flareo-option--bot').click();
		await expect(page.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
		const after = await fingerprints(page);
		const all = { launcher: before.launcher, header: after.header, label: after.label };
		// The card: back on home.
		await page.locator('#flareo-panel').getByRole('button', { name: 'Back', exact: true }).click();
		await expect(page.locator('.flareo-option--bot')).toBeVisible();
		const card = (await fingerprints(page)).card;
		const places = { ...all, card };
		for (const [where, v] of Object.entries(places)) {
			expect(v.kind, `${where} is ${kind}`).toBe('flareo-bot--' + kind);
		}
		const ref = places.launcher.fp;
		expect(ref).not.toMatch(/^(missing|empty)$/);
		if (kind === 'image') expect(ref).toBe('img:/avatars/leo.svg');
		for (const [where, v] of Object.entries(places)) expect(v.fp, `${where} matches the launcher`).toBe(ref);
		if (shots && (kind === 'assistant' || kind === 'image')) {
			for (const scheme of ['dark', 'light']) {
				await page.evaluate((s) => document.documentElement.setAttribute('data-theme', s), scheme);
				await page.waitForTimeout(300);
				await page.screenshot({ path: `${shots}/icon-${kind}-${info.project.name}-home-${scheme}.png` });
			}
		}
	});
}

test('one icon: an image that fails to load becomes `assistant` everywhere, never a broken image @mobile', async ({ page }) => {
	await open(page, 'imagebad', 'bad');
	await expect(page.locator('flareo-chat .flareo-teaser')).toBeVisible({ timeout: 5000 });
	await expect(page.locator('flareo-chat .flareo-launcher .i-chat.flareo-bot--assistant svg')).toBeAttached();
	await launcher(page).click();
	await expect(page.locator('.flareo-option--bot .flareo-bot--assistant svg')).toBeVisible();
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('.flareo-header__id .flareo-bot--assistant svg')).toBeVisible();
	await expect(page.locator('.flareo-log .flareo-msg__head .flareo-bot--assistant svg')).toBeVisible();
	expect(await page.locator('flareo-chat img').count()).toBe(0);
});

test('one icon: `image` with no uploaded copy is `assistant`; an unknown value is `assistant` @mobile', async ({ page }) => {
	await page.goto('/?s=ok&teaser=1&icon=image'); // boot says image, but /config (scenario ok) has no upload
	await page.evaluate(() => {});
	await expect(launcher(page)).toBeVisible();
	await launcher(page).click();
	await expect(page.locator('.flareo-option--bot .flareo-bot--assistant svg')).toBeVisible();
	await page.evaluate(() => sessionStorage.clear());
	await page.goto('/?s=ok&teaser=1&icon=rocket');
	await expect(page.locator('flareo-chat .flareo-launcher .i-chat.flareo-bot--assistant')).toBeAttached();
	await page.evaluate(() => sessionStorage.clear());
	await page.goto('/?s=ok&teaser=1&icon=constructor'); // a prototype key is not an icon
	await expect(page.locator('flareo-chat .flareo-launcher .i-chat.flareo-bot--assistant')).toBeAttached();
});

test('the home header keeps the site logo, not Rio @mobile', async ({ page }) => {
	await open(page, 'chat');
	await launcher(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
	await expect(page.locator('.flareo-header__id .flareo-bot')).toHaveCount(0);
	await expect(page.locator('#flareo-title')).toHaveText('Acme help'); // no logo_url: the name only (§8.8)
	await page.route('**/wp-json/p21-flareo/v1/config', async (r) => {
		const res = await r.fetch();
		const j = await res.json();
		await r.fulfill({ response: res, json: { ...j, brand: { ...j.brand, logo_url: '/avatars/maya.svg' } } });
	});
	await page.evaluate(() => sessionStorage.clear());
	await page.reload();
	await launcher(page).click();
	await expect(page.locator('.flareo-header__id img.flareo-header__logo')).toHaveAttribute('src', /\/avatars\/maya\.svg$/); // the site's logo
	await expect(page.locator('.flareo-header__id .flareo-bot')).toHaveCount(0);
});

test('one icon: no image request unless `image` is chosen @mobile', async ({ page }) => {
	const imgs: string[] = [];
	page.on('request', (r) => r.resourceType() === 'image' && imgs.push(new URL(r.url()).pathname));
	await open(page, 'face');
	await launcher(page).click();
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
	expect(imgs.filter((u) => u === '/' || u.startsWith('/?') || u.startsWith('/avatars/'))).toEqual([]);
});

/** WCAG contrast of the mark against its disc in one place. */
const markContrast = (p: Page, sel: string, markSel = 'svg') =>
	p.evaluate(([sel, markSel]) => {
		const el = document.querySelector('flareo-chat')!.shadowRoot!.querySelector(sel)! as HTMLElement;
		const parse = (c: string) => (c.match(/[\d.]+/g) || []).map(Number).slice(0, 3);
		const lum = ([r, g, b]: number[]) => {
			const f = (v: number) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
			return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
		};
		const cs = getComputedStyle(el);
		const disc = parse(cs.backgroundColor);
		const svg = el.querySelector(markSel)!;
		const mark = parse(getComputedStyle(svg).color);
		const [a, b] = [lum(disc), lum(mark)].sort((x, y) => y - x);
		return Math.round(((a + 0.05) / (b + 0.05)) * 100) / 100;
	}, [sel, markSel] as const);

for (const kind of ['assistant', 'face', 'chat'] as const) {
	test(`one icon (${kind}): the teaser has no avatar; the tab's mark is the on-brand colour @mobile`, async ({ page }) => {
		await open(page, kind);
		await expect(page.locator('flareo-chat .flareo-teaser')).toBeVisible({ timeout: 5000 });
		await expect(page.locator('flareo-chat .flareo-teaser__av')).toHaveCount(0);
		await expect(page.locator('flareo-chat .flareo-teaser svg, flareo-chat .flareo-teaser img')).toHaveCount(0);
		for (const scheme of ['dark', 'light']) {
			await page.evaluate((s) => document.documentElement.setAttribute('data-theme', s), scheme);
			await page.waitForTimeout(200);
			const c = await page.evaluate(() => {
				const l = document.querySelector('flareo-chat')!.shadowRoot!.querySelector('.flareo-launcher')!;
				return { lInk: getComputedStyle(l).color, mark: getComputedStyle(l.querySelector('.i-chat svg')!).color };
			});
			expect(c.lInk, `launcher ink is Warm ink (${scheme})`).toBe('rgb(30, 28, 24)');
			if (kind !== 'face') expect(c.mark, `mark = on-brand (${scheme})`).toBe(c.lInk);
		}
	});
}

for (const kind of ['assistant', 'chat'] as const) {
	test(`one icon (${kind}): mark contrast ≥ 3:1 on its tile in dark and light (launcher, card, label, header) @mobile`, async ({ page }) => {
		await open(page, kind);
		await expect(page.locator('flareo-chat .flareo-teaser')).toBeVisible({ timeout: 5000 });
		for (const scheme of ['dark', 'light']) {
			await page.evaluate((s) => document.documentElement.setAttribute('data-theme', s), scheme);
			await page.waitForTimeout(200);
			expect(await markContrast(page, '.flareo-launcher', '.i-chat svg'), `launcher ${scheme}`).toBeGreaterThanOrEqual(3);
		}
		await launcher(page).click();
		await page.locator('.flareo-option--bot').click();
		await expect(page.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
		for (const scheme of ['dark', 'light']) {
			await page.evaluate((s) => document.documentElement.setAttribute('data-theme', s), scheme);
			await page.waitForTimeout(200);
			expect(await markContrast(page, '.flareo-log .flareo-msg__head .flareo-bot-av'), `label ${scheme}`).toBeGreaterThanOrEqual(3);
			expect(await markContrast(page, '.flareo-header__id .flareo-bot-av'), `header ${scheme}`).toBeGreaterThanOrEqual(3);
		}
		await page.locator('#flareo-panel').getByRole('button', { name: 'Back', exact: true }).click();
		for (const scheme of ['dark', 'light']) {
			await page.evaluate((s) => document.documentElement.setAttribute('data-theme', s), scheme);
			await page.waitForTimeout(200);
			expect(await markContrast(page, '.flareo-option--bot .flareo-bot-av'), `card ${scheme}`).toBeGreaterThanOrEqual(3);
		}
	});
}
