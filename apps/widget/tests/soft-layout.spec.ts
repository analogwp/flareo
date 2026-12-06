// R4 (ARCH, R3 decisions): the 1.0 tab and panel mirror through logical properties (right-to-left sites and the Left
// setting), the floating pill when "Offset from the side" > 0, and Windows forced colours. All 5 projects (@mobile).
import { expect, test, type Page } from '@playwright/test';

const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const panel = (p: Page) => p.locator('#flareo-panel');

/** The tab once its arrival slide has ended, with the pointer away (hovered, it slides out 6px). */
async function tab(p: Page) {
	await expect(launcher(p)).toBeVisible();
	await p.mouse.move(0, 0);
	await expect(launcher(p)).toHaveCSS('width', '62px');
	await launcher(p).evaluate((el) => Promise.all(el.getAnimations().map((a) => a.finished)));
	return launcher(p).evaluate((el) => {
		const cs = getComputedStyle(el);
		const r = el.getBoundingClientRect();
		const on = (v: string) => parseFloat(v) >= 1; // 1.5px snaps to device pixels
		return {
			left: Math.round(r.left),
			right: Math.round(innerWidth - r.right),
			w: Math.round(r.width),
			h: Math.round(r.height),
			edges: [on(cs.borderTopWidth), on(cs.borderRightWidth), on(cs.borderBottomWidth), on(cs.borderLeftWidth)],
			radii: [cs.borderTopLeftRadius, cs.borderTopRightRadius, cs.borderBottomRightRadius, cs.borderBottomLeftRadius],
			out: cs.getPropertyValue('--flareo-out').trim(),
		};
	});
}

// [query, the screen side the tab docks to]
const SIDES = [
	['', 'right'],
	['&dir=rtl', 'left'],
	['&side=left', 'left'],
	['&side=left&dir=rtl', 'right'],
] as const;

for (const [q, side] of SIDES) {
	test(`docked tab ${q || '(ltr, right)'}: flush with the ${side} screen edge, no edge or corners there; the panel and teaser follow @mobile`, async ({ page }) => {
		// Inline brand (side=left) and /config (scenario "left") agree, as on a real site.
		await page.goto(`/?s=${q.includes('side=left') ? 'left' : 'ok'}&teaser=1${q}`);
		const t = await tab(page);
		expect([t.w, t.h]).toEqual([62, 56]);
		const right = side === 'right';
		expect(right ? t.right : t.left).toBe(0);
		expect(t.edges).toEqual(right ? [true, false, true, true] : [true, true, true, false]);
		expect(t.radii).toEqual(right ? ['28px', '0px', '0px', '28px'] : ['0px', '28px', '28px', '0px']);
		expect(t.out).toBe(right ? '1' : '-1'); // the nudge goes inward, the slide comes from the edge
		// Teaser: to the inside of the tab, 14px away.
		await expect(page.locator('flareo-chat .flareo-teaser')).toBeVisible({ timeout: 5000 });
		const g = await page.evaluate(() => {
			const sr = document.querySelector('flareo-chat')!.shadowRoot!;
			const a = sr.querySelector('.flareo-teaser')!.getBoundingClientRect();
			const l = sr.querySelector('.flareo-launcher')!.getBoundingClientRect();
			return { toRight: Math.round(l.left - a.right), toLeft: Math.round(a.left - l.right), dir: getComputedStyle(sr.querySelector('.flareo-teaser__open')!).direction };
		});
		expect(right ? g.toRight : g.toLeft).toBe(14);
		expect(g.dir).toBe(q.includes('rtl') ? 'rtl' : 'ltr'); // the text follows the page's direction
		// Panel: on the same side as the tab.
		await launcher(page).click();
		await expect(panel(page)).toBeVisible();
		await panel(page).evaluate((el) => Promise.all(el.getAnimations().map((a) => a.finished)));
		const b = (await panel(page).boundingBox())!;
		const vw = page.viewportSize()!.width;
		if (vw > 639) {
			expect(Math.round(right ? vw - (b.x + b.width) : b.x)).toBe(16);
		} else expect([Math.round(b.x), Math.round(b.width)]).toEqual([0, vw]); // full screen on phones
	});
}

test('home in rtl: the options mirror (icon tile first on the right, text aligned to the start) @mobile', async ({ page }) => {
	await page.goto('/?s=ok&dir=rtl');
	await launcher(page).click();
	const opt = page.locator('.flareo-option--bot');
	await expect(opt).toBeVisible();
	const r = await opt.evaluate((el) => {
		const icon = el.querySelector('.flareo-bot-av')!.getBoundingClientRect();
		const box = el.getBoundingClientRect();
		return { iconAtRight: Math.round(box.right - icon.right) < Math.round(icon.left - box.left), align: getComputedStyle(el).textAlign };
	});
	expect(r.iconAtRight).toBe(true);
	expect(r.align).toMatch(/^(start|right)$/);
});

test('floating pill (offset from the side > 0): data-float, 24px from the edge, edge on all sides, round @mobile', async ({ page }) => {
	await page.goto('/?s=float&ox=24');
	await expect(page.locator('flareo-chat')).toHaveAttribute('data-float', '');
	const t = await tab(page);
	expect([t.w, t.h, t.right]).toEqual([62, 56, 24]);
	expect(t.edges).toEqual([true, true, true, true]);
	expect(t.radii).toEqual(['28px', '28px', '28px', '28px']);
	// Back to 0 (the admin preview path): docked again.
	await page.evaluate(() => {
		const h = document.querySelector('flareo-chat') as HTMLElement;
		h.style.setProperty('--flareo-launcher-offset-x', '0px');
		h.removeAttribute('data-float');
	});
	const d = await tab(page);
	expect([d.right, d.edges[1]]).toEqual([0, false]);
});

test('/config offset_x 0 docks the tab, more floats it (data-float follows the setting)', async ({ page }) => {
	await page.goto('/?s=ok');
	await launcher(page).click();
	await expect(panel(page)).toBeVisible();
	await expect(page.locator('flareo-chat')).not.toHaveAttribute('data-float', /.*/);
	// A fresh tab (its own sessionStorage): clearing it here raced the open panel's state, which is saved again in
	// an effect, so the next page restored the panel open and the click closed it (a flake on CI).
	const p2 = await page.context().newPage();
	await p2.goto('/?s=floatcfg');
	await launcher(p2).click();
	await expect(panel(p2)).toBeVisible();
	await expect(p2.locator('flareo-chat')).toHaveAttribute('data-float', '');
});

test('Windows forced colours: the tab, teaser, panel and its controls keep visible borders @mobile', async ({ page, browserName }) => {
	await page.emulateMedia({ forcedColors: 'active' });
	await page.goto('/?s=ok&teaser=1');
	await expect(page.locator('flareo-chat .flareo-teaser')).toBeVisible({ timeout: 5000 });
	const border = (sel: string) =>
		page.evaluate((sel) => {
			const el = document.querySelector('flareo-chat')!.shadowRoot!.querySelector(sel);
			if (!el) return 'missing ' + sel;
			const cs = getComputedStyle(el);
			const sides = (['Top', 'Right', 'Bottom', 'Left'] as const).filter((s) => cs[`border${s}Style`] !== 'none' && parseFloat(cs[`border${s}Width`]) >= 1);
			const outline = cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) >= 1;
			return sides.length >= 3 || outline ? 'ok' : `${sel}: ${sides.join(',') || 'no border'}`;
		}, sel);
	expect(await border('.flareo-launcher')).toBe('ok');
	expect(await border('.flareo-teaser__open')).toBe('ok');
	await launcher(page).click();
	await expect(panel(page)).toBeVisible();
	for (const sel of ['.flareo-panel', '.flareo-option--bot', '.flareo-header__btn']) expect(await border(sel)).toBe('ok');
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('#flareo-q')).toBeVisible();
	for (const sel of ['.flareo-composer', '.flareo-composer__send', '.flareo-msg--ai']) expect(await border(sel)).toBe('ok');
	// Focus stays visible: the two-tone ring is box-shadow (dropped in forced colours), so the transparent outline shows.
	await page.locator('#flareo-q').focus();
	await page.keyboard.press(browserName === 'webkit' ? 'Alt+Shift+Tab' : 'Shift+Tab');
	const ring = await page.evaluate(() => {
		const a = document.querySelector('flareo-chat')!.shadowRoot!.activeElement as HTMLElement | null;
		if (!a) return 'no focus';
		const cs = getComputedStyle(a);
		return cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) >= 1;
	});
	expect(ring).toBe(true);
});

test('DSGN R5 1a: no hard line under the header; the chat log fades in its top 10 px, home has no fade @mobile', async ({ page }) => {
	await page.goto('/?s=ok');
	await launcher(page).click();
	await expect(panel(page)).toBeVisible();
	const mask = () => page.evaluate(() => {
		const b = document.querySelector('flareo-chat')!.shadowRoot!.querySelector('.flareo-body') as HTMLElement;
		const cs = getComputedStyle(b);
		return (cs.maskImage || (cs as any).webkitMaskImage || 'none') + ' | pad ' + cs.paddingTop;
	});
	// Polled: the panel opens on the loading view (a centred spinner, .flareo-center, 24 px padding) and can still be
	// there a frame after it shows (a CI flake on #62); the reads wait for the view to settle.
	await expect.poll(mask).toMatch(/^none \| pad 0px$/); // home: the hero reaches the top
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
	await expect.poll(mask).toMatch(/pad 10px$/); // the fade sits in the padding: nothing at rest is faded
	expect(await mask()).toMatch(/linear-gradient\((transparent|rgba\(0, 0, 0, 0\)), .*10px\)/);
});
