// 1.0.1 item 7 (PLAN-1.0.1.md): *italic* in answers. Only *text* (no _ emphasis), never inside a word, not across
// code, links or URLs, and an unclosed * stays as typed. A4 holds: model text is only ever text nodes.
import { expect, test, type Page } from '@playwright/test';

const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const input = (p: Page) => p.locator('#flareo-q');
const body = (p: Page) => p.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)').last().locator('.flareo-msg__body');

async function askItalics(p: Page) {
	await p.goto('/?s=ok');
	await launcher(p).click();
	await p.locator('.flareo-option--bot').click();
	await input(p).fill('italics please');
	await input(p).press('Enter');
	await expect(body(p).locator('p')).toHaveCount(5, { timeout: 20_000 });
}

test('*text* renders as em; the [n] chip inside the line still works @mobile', async ({ page }) => {
	await askItalics(page);
	const p1 = body(page).locator('p').nth(0);
	await expect(p1.locator('em')).toHaveText(['by hand']);
	await expect(p1.locator('em')).toHaveCSS('font-style', 'italic');
	await expect(p1.locator('.flareo-cite')).toHaveCount(1);
	await expect(p1).toHaveText('Wrap it by hand in the studio 1.');
});

test('stars inside words, maths, spaced stars, _underscores_ and an unclosed * stay as typed', async ({ page }) => {
	await askItalics(page);
	const p2 = body(page).locator('p').nth(1);
	await expect(p2.locator('em, strong')).toHaveCount(0);
	await expect(p2).toHaveText('Stays: a*b*c and 2*3*4 and 5 * 3 * 2 and snake_case_name and _not this_ and *unclosed.');
});

test('stars in code, a Markdown link target and a bare URL are not emphasis', async ({ page }) => {
	await askItalics(page);
	const p3 = body(page).locator('p').nth(2);
	await expect(p3.locator('em')).toHaveCount(0);
	await expect(p3.locator('code')).toHaveText('*code*');
	const hrefs = await p3.locator('a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).getAttribute('href')));
	expect(hrefs).toEqual(['https://acme.example/docs/a*b*/', 'https://acme.example/x*y*z']);
});

test('bold and italics side by side; a link inside italics stays a link', async ({ page }) => {
	await askItalics(page);
	const p4 = body(page).locator('p').nth(3);
	await expect(p4.locator('strong')).toHaveText('bold');
	await expect(p4.locator('em')).toHaveText('with a link');
	await expect(p4.locator('em a')).toHaveAttribute('href', 'https://acme.example/docs/');
	// Known limit: a link whose own address has stars, inside *…*, keeps its stars as text (the emphasis can't span
	// the address's stars); the link itself still renders. Today (before 1.0.1) every * showed, so nothing regresses.
});

test('A4: markup or a script link inside *…* stays text', async ({ page }) => {
	await askItalics(page);
	const p5 = body(page).locator('p').nth(4);
	await expect(p5.locator('img, script, a')).toHaveCount(0);
	await expect(p5.locator('em').first()).toHaveText('<img src=x onerror="window.__pwned=1">');
	await expect(p5.locator('em').nth(1)).toHaveText('x');
	await page.waitForTimeout(200);
	expect(await page.evaluate(() => (window as any).__pwned)).toBeUndefined();
});
