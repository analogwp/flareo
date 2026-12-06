// 1.0.1 item 1 (PLAN-1.0.1.md): an answer with answered:false but at least one valid citation chip (the model's
// not-in-docs marker misfired on a cited answer, #65) shows a quiet "Still need help? Email the team" line instead of
// the hand-off card. 0 valid citations keeps the card; a request for a person keeps its card; answered:true shows
// neither. Wording: SMM21000x (Shared/flareo-ai/marketing/11-still-need-help.md).
import { expect, test, type Page } from '@playwright/test';

const panel = (p: Page) => p.locator('#flareo-panel');
const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const input = (p: Page) => p.locator('#flareo-q');
const last = (p: Page) => p.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)').last();
const help = (p: Page) => last(p).locator('.flareo-help');
const card = (p: Page) => last(p).locator('.flareo-notice');

async function openChat(p: Page, s = 'ok', pageScheme?: 'light' | 'dark') {
	await p.goto(`/?s=${s}`);
	// The test page's own theme switch; the widget follows it live (as themes.spec.ts does).
	if (pageScheme) await p.evaluate((v) => document.documentElement.setAttribute('data-theme', v), pageScheme);
	await expect(launcher(p)).toBeVisible();
	await p.waitForTimeout(150);
	if (!(await panel(p).isVisible().catch(() => false))) await launcher(p).click();
	await expect(panel(p)).toBeVisible();
	await p.locator('.flareo-option--bot').click();
	await expect(input(p)).toBeVisible();
}

/** Ask and wait until the answer is done (its sources and its flag are in). */
async function askDone(p: Page, q: string) {
	const before = await p.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)').count();
	await input(p).fill(q);
	await input(p).press('Enter');
	await expect(p.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)')).toHaveCount(before + 1, { timeout: 20_000 });
	await expect(input(p)).toBeEnabled();
	await expect(p.locator('.flareo-log [aria-busy="true"], .flareo-typing')).toHaveCount(0);
}

const cases: { q: string; label: string; chips: number; help: boolean; card: string | null }[] = [
	{ q: 'misfire one', label: 'answered:false, 1 valid citation', chips: 1, help: true, card: null },
	{ q: 'misfire many', label: 'answered:false, 2 valid citations', chips: 2, help: true, card: null },
	{ q: 'misfire stray', label: 'answered:false, 0 valid citations (only a stray [99])', chips: 0, help: false, card: 'Need more than these pages?' },
	{ q: 'What is the capital of Peru?', label: 'answered:false, no sources at all', chips: 0, help: false, card: "I couldn't find that on this site." },
	{ q: 'Do you ship? cite', label: 'answered:true, n citations', chips: 5, help: false, card: null },
	{ q: 'How do I change the header?', label: 'answered:true, 0 citations', chips: 0, help: false, card: null },
];

for (const c of cases) {
	test(`${c.label} → ${c.help ? 'the "Still need help?" line' : c.card ? `the card "${c.card}"` : 'neither'} @mobile`, async ({ page }) => {
		await openChat(page);
		await askDone(page, c.q);
		await expect(last(page).locator('.flareo-msg__body .flareo-cite')).toHaveCount(c.chips);
		await expect(help(page)).toHaveCount(c.help ? 1 : 0);
		await expect(card(page)).toHaveCount(c.card ? 1 : 0);
		if (c.card) await expect(card(page).locator('.flareo-notice__title')).toHaveText(c.card);
		if (c.help) await expect(help(page)).toHaveText('Still need help? Email the team');
	});
}

test('a request for a person keeps its card, even on a cited reply', async ({ page }) => {
	await openChat(page);
	await askDone(page, 'misfire human');
	await expect(last(page).locator('.flareo-msg__body .flareo-cite')).toHaveCount(1);
	await expect(help(page)).toHaveCount(0);
	await expect(card(page).locator('.flareo-notice__title')).toHaveText('Talk to a human');
});

test('the line is a keyboard-reachable button named "Email the team"; it opens the same prefilled form and Back returns to it @mobile', async ({ page, browserName }) => {
	await openChat(page);
	await askDone(page, 'misfire one please');
	const btn = help(page).getByRole('button', { name: 'Email the team' });
	await expect(btn).toBeVisible();
	// From the source card before it, by Tab: a keyboard focus (Firefox shows :focus-visible only for that).
	await last(page).locator('a.flareo-src').last().focus();
	await page.keyboard.press(browserName === 'webkit' ? 'Alt+Tab' : 'Tab'); // WebKit tabs past links without Alt
	await expect(btn).toBeFocused();
	const outline = await btn.evaluate((b) => getComputedStyle(b).outlineStyle);
	expect(outline).not.toBe('none'); // :focus-visible from the keyboard focus
	await page.keyboard.press('Enter');
	await expect(page.locator('#flareo-title')).toHaveText('Talk to a human');
	await expect(page.locator('#flareo-text')).toHaveValue('misfire one please');
	await page.locator('#flareo-panel').getByRole('button', { name: 'Back', exact: true }).click();
	await expect(help(page).getByRole('button', { name: 'Email the team' })).toBeFocused();
	// The composer keeps the not-in-docs placeholder (the flag is unchanged).
	await expect(input(page)).toHaveAttribute('placeholder', 'Ask something else…');
});

test('no hand-off configured: neither the line nor the card', async ({ page }) => {
	await openChat(page, 'humanoff');
	await askDone(page, 'misfire one');
	await expect(help(page)).toHaveCount(0);
	await expect(card(page)).toHaveCount(0);
});

for (const scheme of ['light', 'dark'] as const) {
	test(`the line's text and its button meet 4.5:1 on the answer, ${scheme}`, async ({ page }) => {
		await openChat(page, 'ok', scheme);
		await askDone(page, 'misfire one');
		const ratios = await help(page).evaluate((el) => {
			const rgb = (s: string) => (s.match(/[\d.]+/g) || []).map(Number);
			const lum = ([r, g, b]: number[]) => {
				const f = (v: number) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
				return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
			};
			let bg = el as HTMLElement | null;
			while (bg && (getComputedStyle(bg).backgroundColor === 'rgba(0, 0, 0, 0)' || getComputedStyle(bg).backgroundColor === 'transparent')) bg = bg.parentElement;
			const b = lum(rgb(getComputedStyle(bg!).backgroundColor));
			const ratio = (c: string) => {
				const l = lum(rgb(c));
				return (Math.max(l, b) + 0.05) / (Math.min(l, b) + 0.05);
			};
			return { bg: b, text: ratio(getComputedStyle(el).color), button: ratio(getComputedStyle(el.querySelector('button')!).color) };
		});
		// The scheme really applied: a dark bubble is dark, a light one light.
		if (scheme === 'dark') expect(ratios.bg).toBeLessThan(0.1);
		else expect(ratios.bg).toBeGreaterThan(0.5);
		expect(ratios.text).toBeGreaterThanOrEqual(4.5);
		expect(ratios.button).toBeGreaterThanOrEqual(4.5);
	});
}
