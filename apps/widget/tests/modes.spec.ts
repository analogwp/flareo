// A2 modes: popup (launcher + panel), inline (in the block/shortcode container) and fullscreen (block attr), on desktop
// and phone widths. The phone profiles run the @mobile tests; the explicit 390/480 px checks run everywhere.
import { expect, test, type Page } from '@playwright/test';

// Geometry is measured after the open animation: reduced motion turns it off (the panel's own reduced-motion rule).
test.use({ contextOptions: { reducedMotion: 'reduce' } });

const near = (a: number[], b: number[]) => expect(a.every((v, i) => Math.abs(v - b[i]) <= 1), `${a} ≈ ${b}`).toBe(true);
const sc = (name: string) => name + test.info().project.name.replace(/[^a-z]/g, '');
const panel = (p: Page) => p.locator('#flareo-panel');
const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const embedHost = (p: Page) => p.locator('.p21-flareo-chat > flareo-chat');
const box = (p: Page) => panel(p).boundingBox();
const vp = (p: Page) => p.viewportSize()!;

async function askInPanel(p: Page, q: string) {
	await p.locator('.flareo-option--bot').click();
	await p.locator('#flareo-q').fill(q);
	await p.locator('#flareo-q').press('Enter');
	await expect(p.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)')).toBeVisible({ timeout: 15000 });
}

test('popup: launcher opens a floating panel; full screen on a phone (≤ 480 px) @mobile', async ({ page }) => {
	await page.goto(`/?s=${sc('modepop')}`);
	await expect(page.locator('flareo-chat')).toHaveAttribute('data-mode', 'popup');
	await launcher(page).click();
	await expect(panel(page)).toBeVisible();
	await expect(panel(page)).toHaveAttribute('role', 'dialog');
	const b = (await box(page))!;
	const { width, height } = vp(page);
	if (width <= 480) {
		near([b.x, b.y, b.width, b.height], [0, 0, width, height]);
		await expect(panel(page)).toHaveAttribute('aria-modal', 'true');
	} else {
		expect(b.width).toBeLessThanOrEqual(400); // 1.0: 400px panel
		await expect(panel(page)).toHaveAttribute('aria-modal', 'false');
	}
	await expect(panel(page).getByRole('button', { name: 'Close chat' })).toBeVisible();
});

for (const width of [390, 480]) {
	test(`popup at ${width} px is full screen`, async ({ page }) => {
		await page.setViewportSize({ width, height: 800 });
		await page.goto(`/?s=${sc('modepopw')}`);
		await launcher(page).click();
		await expect(panel(page)).toBeVisible();
		const b = (await box(page))!;
		near([b.x, b.y, b.width, b.height], [0, 0, width, 800]);
	});
}

test('inline: mounts in the container at its height, open, no launcher, no close, page focus kept @mobile', async ({ page }) => {
	await page.goto(`/?s=${sc('modeinline')}&embed=inline&h=520`);
	await expect(embedHost(page)).toHaveAttribute('data-mode', 'inline');
	await expect(panel(page)).toBeVisible();
	await expect(page.locator('body > flareo-chat')).toHaveCount(0); // one chat per page: no popup
	await expect(launcher(page)).toHaveCount(0);
	await expect(panel(page)).toHaveAttribute('role', 'region');
	await expect(panel(page)).not.toHaveAttribute('aria-modal', /.*/);
	await expect(panel(page).getByRole('button', { name: 'Close chat' })).toHaveCount(0);
	await expect(page.locator('.flareo-header__status')).toBeVisible();
	// In the page's flow: inside its container, full width, at data-height (or the screen height on a short phone).
	const b = (await box(page))!;
	const c = (await page.locator('.p21-flareo-chat').boundingBox())!;
	// (the dev page's hostile CSS gives the container a 1px border)
	expect(Math.abs(b.x - c.x)).toBeLessThanOrEqual(2);
	expect(Math.abs(b.width - c.width)).toBeLessThanOrEqual(4);
	expect(Math.abs(b.height - Math.min(520, vp(page).height - 32))).toBeLessThanOrEqual(1);
	// Quiet open: nothing in the widget took focus, and the page can still scroll.
	expect(await page.evaluate(() => document.querySelector('flareo-chat')!.shadowRoot!.activeElement)).toBeNull();
	expect(await page.evaluate(() => document.documentElement.style.overflow)).toBe('');
	// Escape in the panel doesn't close it.
	await page.locator('.flareo-option--bot').focus();
	await page.keyboard.press('Escape');
	await expect(panel(page)).toBeVisible();
	await askInPanel(page, 'how do I change the header');
});

test('inline: nothing stored as "open", so the next page has no popup opening by itself', async ({ page }) => {
	await page.goto(`/?s=${sc('modeinlinenext')}&embed=inline`);
	await expect(panel(page)).toBeVisible();
	expect(await page.evaluate(() => sessionStorage.getItem('flareo:open'))).toBeNull();
	await page.goto(`/?s=${sc('modeinlinenext')}`);
	await expect(launcher(page)).toBeVisible();
	await page.waitForTimeout(300);
	await expect(panel(page)).toHaveCount(0);
});

test('inline far down the page: the panel chunk loads only when it comes near the viewport', async ({ page }) => {
	const chunks: string[] = [];
	page.on('request', (r) => /panel-[0-9a-f]+\.js/.test(r.url()) && chunks.push(r.url()));
	await page.goto(`/?s=${sc('modefar')}&embed=inline&far=1`);
	await page.waitForTimeout(500);
	expect(chunks).toHaveLength(0);
	await page.locator('.p21-flareo-chat').scrollIntoViewIfNeeded();
	await expect(panel(page)).toBeVisible();
	expect(chunks).toHaveLength(1);
});

test('inline: data-height is clamped to 320–1200 px', async ({ page }) => {
	await page.setViewportSize({ width: 1280, height: 1400 });
	await page.goto(`/?s=${sc('modeclamp')}&embed=inline&h=5000`);
	await expect(panel(page)).toBeVisible();
	expect(Math.round((await box(page))!.height)).toBe(1200);
	await page.goto(`/?s=${sc('modeclamp')}&embed=inline&h=10`);
	await expect(panel(page)).toBeVisible();
	expect(Math.round((await box(page))!.height)).toBe(320);
});

test('fullscreen: covers the viewport below the admin bar, no launcher, no close, page scroll locked @mobile', async ({ page }) => {
	await page.goto(`/?s=${sc('modefull')}&embed=fullscreen`);
	await expect(embedHost(page)).toHaveAttribute('data-mode', 'fullscreen');
	await expect(panel(page)).toBeVisible();
	const { width, height } = vp(page);
	const b = (await box(page))!;
	near([b.x, b.y, b.width, b.height], [0, 0, width, height]);
	await expect(launcher(page)).toHaveCount(0);
	await expect(panel(page).getByRole('button', { name: 'Close chat' })).toHaveCount(0);
	expect(await page.evaluate(() => document.documentElement.style.overflow)).toBe('hidden');
	await askInPanel(page, 'how do I change the header');
	// The reading column stays readable on a wide screen.
	if (width > 900) expect((await page.locator('.flareo-log').boundingBox())!.width).toBeLessThanOrEqual(760);
});

test('fullscreen leaves room for the WordPress admin bar', async ({ page }) => {
	await page.addInitScript(() => document.addEventListener('DOMContentLoaded', () => document.documentElement.style.setProperty('--wp-admin--admin-bar--height', '32px')));
	await page.goto(`/?s=${sc('modebar')}&embed=fullscreen`);
	await expect(panel(page)).toBeVisible();
	expect(Math.round((await box(page))!.y)).toBe(32);
});

test('placement rules: popup off and no embed → no widget at all; popup off with an embed → the embed', async ({ page, request }) => {
	await page.goto(`/?s=${sc('modenopop')}&popup=0`);
	await page.waitForTimeout(300);
	await expect(page.locator('flareo-chat')).toHaveCount(0);
	await page.goto(`/?s=${sc('modenopop')}&popup=0&embed=inline`);
	await expect(panel(page)).toBeVisible();
});

test('embed whose panel chunk fails to load shows a visible retry button', async ({ page }) => {
	let fail = true;
	await page.route(/panel-[0-9a-f]+\.js/, (r) => (fail ? r.abort() : r.continue()));
	await page.goto(`/?s=${sc('modeembedfail')}&embed=inline`);
	const retry = page.locator('flareo-chat .flareo-retry');
	await expect(retry).toBeVisible();
	await expect(retry).toHaveText('Help could not load. Select to try again.');
	fail = false;
	await retry.click();
	await expect(panel(page)).toBeVisible();
	await expect(retry).toHaveCount(0);
});

test('1.0 Soft in every mode; a stored "bold" theme is ignored (R3 decision 2)', async ({ page }) => {
	for (const embed of ['inline', 'fullscreen']) {
		await page.goto(`/?s=${sc('boldmode')}&theme=bold&embed=${embed}`);
		await expect(panel(page)).toBeVisible();
		await expect(page.locator('flareo-chat')).not.toHaveAttribute('data-theme', /.*/);
		await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
		expect(await panel(page).evaluate((el) => getComputedStyle(el).backgroundColor)).toBe('rgb(245, 240, 232)'); // D33 body #F5F0E8
		expect(await page.locator('.flareo-greeting').evaluate((el) => getComputedStyle(el).backgroundColor)).toBe('rgb(30, 28, 24)'); // deep #1E1C18
	}
});
