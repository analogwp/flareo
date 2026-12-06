// 1.0.1 (owner report, ARCH 2026-12-06): on the "Talk to a human" form, "Send to the team" ran edge to edge of the
// panel. It now sits in the same side inset as the form card above it (logical margins, so RTL mirrors), full width
// inside that inset, in every mode and state where the form's footer shows.
import { expect, test, type Page } from '@playwright/test';

const sc = (name: string) => name + test.info().project.name.replace(/[^a-z]/g, '');
const panel = (p: Page) => p.locator('#flareo-panel');
const send = (p: Page) => p.getByRole('button', { name: 'Send to the team' });

async function openForm(p: Page, query: string) {
	await p.goto(`/?${query}`);
	if (!query.includes('embed=')) {
		await expect(p.locator('flareo-chat .flareo-launcher')).toBeVisible();
		await p.waitForTimeout(150);
		if (!(await panel(p).isVisible().catch(() => false))) await p.locator('flareo-chat .flareo-launcher').click();
	}
	await expect(panel(p)).toBeVisible();
	await p.locator('.flareo-option--human').click();
	await expect(send(p)).toBeVisible();
}

/** The button inside the panel's padding box, at least the form card's inset from each side, and as wide as the card. */
async function expectInset(p: Page) {
	const [pb, bb, fb] = await Promise.all([panel(p).boundingBox(), send(p).boundingBox(), p.locator('#flareo-form').boundingBox()]);
	const border = await panel(p).evaluate((el) => {
		const s = getComputedStyle(el);
		return { l: parseFloat(s.borderLeftWidth) || 0, r: parseFloat(s.borderRightWidth) || 0 };
	});
	const pad = { left: pb!.x + border.l, right: pb!.x + pb!.width - border.r };
	// Inside the padding box, with a real inset (not touching either edge).
	expect(bb!.x).toBeGreaterThanOrEqual(pad.left + 8);
	expect(bb!.x + bb!.width).toBeLessThanOrEqual(pad.right - 8);
	// Lined up with the form card: the same inset as the card and the composer row.
	expect(Math.abs(bb!.x - fb!.x)).toBeLessThanOrEqual(1);
	expect(Math.abs(bb!.x + bb!.width - (fb!.x + fb!.width))).toBeLessThanOrEqual(1);
}

for (const [label, query] of [
	['popup', 's=%s'],
	['popup, right-to-left', 's=%s&dir=rtl'],
	['popup, the brand colour', 's=brand'],
	['popup, dark page', 's=%s&bg=dark'],
	['inline', 's=%s&embed=inline&h=640'],
	['fullscreen', 's=%s&embed=fullscreen'],
] as const) {
	test(`"Send to the team" sits inside the panel's side inset, lined up with the form card: ${label} @mobile`, async ({ page }) => {
		await openForm(page, query.replace('%s', sc('inset')));
		await expectInset(page);
	});
}

test('the inset holds with an error notice in the form and in forced colours', async ({ page }) => {
	await page.emulateMedia({ forcedColors: 'active' });
	await openForm(page, `s=${sc('insetcrash')}`);
	await page.locator('#flareo-name').fill('crash');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.locator('#flareo-text').fill('Do you ship to Canada?');
	await send(page).click();
	await expect(page.locator('#flareo-form .flareo-notice')).toBeVisible();
	await expectInset(page);
});
