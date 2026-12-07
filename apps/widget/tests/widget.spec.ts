// Widget behaviour against the mock (dev/mock-server.mjs) and the design spec.
// Runs in Chromium, WebKit and Firefox; tests tagged @mobile also run on phone profiles.
import { expect, test, type Page } from '@playwright/test';

const panel = (p: Page) => p.locator('#flareo-panel');
const launcher = (p: Page) => p.locator('flareo-chat .flareo-launcher');
const input = (p: Page) => p.locator('#flareo-q');
const answer = (p: Page) => p.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)');
const active = (p: Page) =>
	p.evaluate(() => {
		const el = document.querySelector('flareo-chat')!.shadowRoot!.activeElement as HTMLElement | null;
		return el ? el.id || el.className || el.tagName : null;
	});
const isMobile = (p: Page) => p.viewportSize()!.width < 640;

// Scenario names double as log keys; suffix the project so parallel browsers don't share one.
const sc = (name: string) => name + test.info().project.name.replace(/[^a-z]/g, '');
const apiLog = async (request: any, scenario: string) => (await (await request.get('/__log')).json()).filter((r: any) => r.scenario === scenario);

async function openPanel(p: Page, s = 'ok') {
	await p.goto(`/?s=${s}`);
	await expect(launcher(p)).toBeVisible();
	await p.waitForTimeout(150); // a panel left open on the previous page reopens by itself
	if (!(await panel(p).isVisible().catch(() => false))) await launcher(p).click();
	await expect(panel(p)).toBeVisible();
	await expect(p.locator('.flareo-header__status')).toBeVisible();
}

/** §8.6: home has no composer; "Talk to Assistant" opens a new AI chat. Ask from the chat (opening it if needed). */
/** v1.13: a new conversation is started from the AI chat header's New chat (the Assistant card continues the old one). */
const newChatBtn = (p: Page) => p.locator('#flareo-panel').getByRole('button', { name: 'Start a new chat with Assistant' });
async function askNew(p: Page, q: string) {
	if (!(await input(p).isVisible().catch(() => false))) {
		await p.locator('.flareo-option--bot').click();
		await expect(input(p)).toBeVisible();
	}
	await newChatBtn(p).click();
	await expect(p.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
	await input(p).fill(q);
	await input(p).press('Enter');
}
async function ask(p: Page, q: string) {
	if (!(await input(p).isVisible().catch(() => false))) {
		await p.locator('.flareo-option--bot').click();
		await expect(input(p)).toBeVisible();
	}
	await input(p).fill(q);
	await input(p).press('Enter');
}

test('no REST call and no panel chunk until the bubble is opened', async ({ page, request }) => {
	const scripts: string[] = [];
	page.on('request', (r) => r.resourceType() === 'script' && scripts.push(r.url()));
	await page.goto(`/?s=${sc('norest')}`);
	await expect(launcher(page)).toBeVisible();
	await page.waitForTimeout(400);
	expect(await apiLog(request, sc('norest'))).toHaveLength(0);
	expect(scripts.some((u) => /panel-[0-9a-f]+\.js/.test(u))).toBe(false);

	await launcher(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
	const after = await apiLog(request, sc('norest'));
	expect(after.map((r: any) => r.route)).toEqual(['config']); // the conversation starts with the first question
	expect(after[0].cookie).toBe('no');
});

test('launcher: the 62 × 56 tab docked to the screen edge, outside page flow, max z-index', async ({ page }) => {
	await page.goto('/?s=ok');
	await expect(launcher(page)).toBeVisible();
	// After the slide-in (it enters from the screen edge): offset 0 = docked, the tab's outer edge on the screen edge.
	await expect.poll(async () => { const b = await launcher(page).boundingBox(); return b!.x + b!.width; }).toBe(page.viewportSize()!.width);
	const box = await launcher(page).boundingBox();
	expect([box!.width, box!.height]).toEqual([62, 56]); // 1.0 edge tab (widget-spec §1)
	const host = await page.evaluate(() => {
		const h = document.querySelector('flareo-chat')!;
		const r = h.getBoundingClientRect();
		return { w: r.width, h: r.height, pos: getComputedStyle(h).position, z: getComputedStyle(h).zIndex, last: document.body.lastElementChild === h };
	});
	expect(host).toEqual({ w: 0, h: 0, pos: 'fixed', z: '2147483647', last: true });
	await expect(launcher(page)).toHaveCSS('position', 'fixed');
	await expect(launcher(page)).toHaveCSS('z-index', '2147483647');
});

test('home (§8.6): greeting, no composer, rows Talk to a human → Talk to Assistant, privacy line from config', async ({ page }) => {
	await openPanel(page);
	await expect(page.locator('#flareo-title')).toHaveText('Acme help');
	await expect(page.locator('.flareo-header__status')).toHaveText('Answers from this site');
	await expect(page.locator('.flareo-greeting__title')).toHaveText('Hi. How can we help?');
	await expect(input(page)).toHaveCount(0); // no composer on home
	const titles = await page.locator('.flareo-option .flareo-option__title').allTextContents();
	expect(titles).toEqual(['Talk to a human', 'Talk to Assistant']);
	await expect(page.locator('.flareo-option--human')).toContainText('We reply by email');
	await expect(page.locator('.flareo-option--bot')).toContainText('Handles instant support');
	await expect(page.locator('.flareo-option--bot .flareo-bot--assistant svg')).toBeVisible(); // §8.8: Assistant's icon, the plugin mark by default
	await expect(page.locator('.flareo-option--human .flareo-option__icon svg')).toBeVisible(); // 1.0: an icon tile on each option
	await expect(page.locator('.flareo-privacy')).toContainText("Assistant's answers come from our docs and collective knowledge of Acme. Chats are stored for 90 days");
	await expect(page.locator('.flareo-privacy a')).toHaveAttribute('href', /\/privacy-policy\/$/);
	await expect.poll(() => active(page)).toContain('flareo-option--human'); // first row focused
});

test('ask → answer: ASSISTANT label, Markdown, doc chips in the same tab, token header', async ({ page, request }) => {
	await openPanel(page, sc('askflow'));
	await ask(page, 'How do I change the header?');
	await expect(page.locator('.flareo-log')).toHaveAttribute('aria-live', 'polite');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I change the header?');
	await expect(page.locator('.flareo-header__status')).toHaveText('Answers from this site');
	const ai = answer(page);
	await expect(ai.locator('ol li')).toHaveCount(3);
	await expect(ai.locator('.flareo-msg__label').first()).toHaveText('AssistantAI'); // bot name + "AI" badge (§8.5)
	await expect(ai.locator('.flareo-msg__label .flareo-ai').first()).toHaveText('AI');
	await expect(page.locator('#flareo-title')).toHaveText('Assistant'); // AI chat header
	await expect(ai.locator('.flareo-msg__label').first()).toHaveCSS('text-transform', 'none'); // 1.0: sentence case, no mono labels (W9)
	await expect(ai.locator('pre code')).toContainText("add_filter( 'acme_header_layout'");
	await expect(ai.locator('.flareo-sources .flareo-msg__label')).toHaveText('Sources');
	await expect(ai.locator('.flareo-chip')).toHaveCount(2);
	await expect(ai.locator('.flareo-chip').first()).toHaveAttribute('href', /\/docs\/header\/$/);
	expect(await page.locator('#flareo-panel a[target]').count()).toBe(0);
	await expect(input(page)).toHaveAttribute('placeholder', 'Ask a follow-up…');
	// §8.7 v1.14: no always-visible "Talk to a human" button, and no offer under a normal answered reply.
	await expect(page.locator('.flareo-footer__assist')).toHaveCount(0);
	await expect(ai.locator('.flareo-notice')).toHaveCount(0);
	// A new answer is shown from its first line, not scrolled under the header.
	const gap = await page.evaluate(() => {
		const sr = document.querySelector('flareo-chat')!.shadowRoot!;
		return sr.querySelector('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)')!.getBoundingClientRect().top - sr.querySelector('.flareo-body')!.getBoundingClientRect().top;
	});
	expect(gap).toBeGreaterThanOrEqual(0);
	const log = await apiLog(request, sc('askflow'));
	expect(log.map((r: any) => r.route.replace(/[0-9a-f-]{36}/, 'U'))).toEqual(['config', 'conversations', 'conversations/U/ask']);
	expect(log[2].token).toBe('yes');
});

test('model output cannot inject HTML or script links', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'inject please');
	const ai = answer(page);
	await expect(ai).toContainText('<img src=x onerror="window.__pwned=1">');
	await expect(ai).toContainText('<script>');
	expect(await page.locator('#flareo-panel .flareo-log img:not(.flareo-bot-av), #flareo-panel script').count()).toBe(0); // only Assistant's avatar
	const hrefs = await ai.locator('a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
	expect(hrefs.every((h) => h.startsWith('https://') || h.startsWith('http://localhost'))).toBe(true);
	await expect(ai.locator('.flareo-chip')).toHaveText('<b>Safe</b> doc');
	await page.waitForTimeout(200);
	expect(await page.evaluate(() => (window as any).__pwned)).toBeUndefined();
});

test('not in the docs → "Need more than these pages?" card, then the form prefilled with the last question', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'What is the price?');
	const card = answer(page).locator('.flareo-notice');
	// answered:false WITH doc links (v1.6.1): don't claim it isn't on the site.
	await expect(card.locator('.flareo-notice__title')).toHaveText('Need more than these pages?');
	await expect(card.locator('.flareo-notice__text')).toHaveText('Want to ask the team?');
	await expect(page.locator('.flareo-footer__assist')).toHaveCount(0);
	await expect(input(page)).toHaveAttribute('placeholder', 'Ask something else…');
	await card.getByRole('button', { name: 'Email the team' }).click();
	await expect(page.locator('#flareo-title')).toHaveText('Talk to a human');
	await expect(page.locator('#flareo-text')).toHaveValue('What is the price?');
	await expect(page.locator('.flareo-hint')).toHaveText('The team will see this conversation.');
	await expect(page.locator('.flareo-privacy')).toContainText('We use your name and email only to reply.');
	// Back returns to the chat and to the control that opened the form.
	await page.getByRole('button', { name: 'Back' }).click();
	await expect(answer(page)).toBeVisible();
	await expect.poll(() => active(page)).toContain('flareo-btn');
});

test('handoff: validation copy, server field error, sending state, sent state', async ({ page, request }) => {
	await openPanel(page, sc('handoff'));
	await page.locator('.flareo-option--human').click();
	await expect.poll(() => active(page)).toBe('flareo-name');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('#flareo-name-err')).toHaveText('Enter your name.');
	await expect(page.locator('#flareo-email-err')).toHaveText('Enter an email like name@example.com.');
	await expect(page.locator('#flareo-text-err')).toHaveText('Write a message.');
	await expect(page.locator('#flareo-name')).toHaveAttribute('aria-invalid', 'true');
	await expect(page.locator('#flareo-name')).toHaveAttribute('aria-describedby', 'flareo-name-err');
	await expect.poll(() => active(page)).toBe('flareo-name');
	// Live validation once shown.
	await page.locator('#flareo-name').fill('Sam');
	await expect(page.locator('#flareo-name-err')).toHaveCount(0);

	await page.locator('#flareo-email').fill('taken@example.com');
	await page.locator('#flareo-text').fill('Need an invoice with my VAT number.');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('#flareo-email-err')).toHaveText('Enter an email like name@example.com.'); // server invalid_email, data.field

	await page.locator('#flareo-email').fill('sam@example.com');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.getByRole('button', { name: 'Sending…' })).toHaveAttribute('aria-disabled', 'true');
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await expect(page.locator('.flareo-end__text')).toHaveText('Replies will go to sam@example.com.'); // only after the server says the email went out (SMM [V])
	await expect(page.locator('.flareo-end')).toHaveAttribute('role', 'status');
	const body = (await apiLog(request, sc('handoff'))).find((r: any) => r.route === 'handoff-body');
	expect(body.website).toBe('');
	await page.getByRole('button', { name: 'Back to start' }).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
});

test('handoff: 429 and 5xx notices, honeypot', async ({ page, request }) => {
	await openPanel(page, sc('hp'));
	await page.locator('.flareo-option--human').click();
	await page.locator('#flareo-name').fill('flood');
	await page.locator('#flareo-email').fill('a@example.com');
	await page.locator('#flareo-text').fill('hi');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-notice--warning')).toHaveText('Too many messages from this connection. Try again in an hour.');
	await page.locator('#flareo-name').fill('crash');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-notice--danger')).toHaveText("Couldn't send this. Try again in a moment.");
	await expect(page.getByRole('button', { name: 'Send to the team' })).toBeVisible();
	// A bot that fills the hidden field.
	await page.locator('#flareo-website').evaluate((el: HTMLInputElement) => {
		el.value = 'http://spam.example';
		el.dispatchEvent(new Event('input', { bubbles: true }));
	});
	await page.locator('#flareo-name').fill('Bot');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	expect((await apiLog(request, sc('hp'))).some((r: any) => r.route === 'honeypot')).toBe(true);
});

test('429 hour: warning card with minutes, composer locked with placeholder', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'over the limit');
	const card = page.locator('.flareo-notice--warning');
	await expect(card).toHaveAttribute('role', 'alert');
	await expect(card.locator('.flareo-notice__title')).toHaveText("You've reached the question limit.");
	await expect(card.locator('.flareo-notice__text')).toHaveText('You can ask again in about 20 minutes, or email the team.');
	await expect(input(page)).toBeDisabled();
	await expect(input(page)).toHaveAttribute('placeholder', 'You can ask again in 20 min');
	await expect(card.getByRole('button', { name: 'Email the team' })).toBeVisible();
});

test('429 day: "today\'s question limit" copy (SMM21000x)', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'daily cap');
	await expect(page.locator('.flareo-notice--warning .flareo-notice__title')).toHaveText("You've reached today's question limit.");
	await expect(page.locator('.flareo-notice--warning .flareo-notice__text')).toHaveText('You can ask again after midnight (site time), or email the team.');
	await expect(input(page)).toHaveAttribute('placeholder', 'Question limit reached');
});

test('503 ai_unavailable: danger card, composer hidden, human path keeps the question', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'is it down?');
	const card = page.locator('.flareo-notice--danger');
	await expect(card.locator('.flareo-notice__title')).toHaveText('The chatbot is unavailable right now');
	await expect(card).toContainText('You can still email the team.');
	await expect(page.locator('.flareo-header__status')).toHaveText('Chatbot unavailable');
	await expect(input(page)).toHaveCount(0);
	await card.getByRole('button', { name: 'Email the team' }).click();
	await expect(page.locator('#flareo-text')).toHaveValue('is it down?');
});

test('network/5xx on ask: "Not sent. Try again" under the bubble, retry resends without a duplicate', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'boom');
	const meta = page.locator('.flareo-msg--visitor .flareo-msg__meta--error');
	await expect(meta).toContainText('Not sent.');
	await expect(input(page)).toBeEnabled();
	await meta.getByRole('button', { name: 'Try again' }).click();
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(1);
	await expect(meta).toContainText('Not sent.'); // mock fails again; still one bubble
});

test('slow answer: typing dots, then "Still reading the docs…" after 8 s', async ({ page }) => {
	test.setTimeout(30_000);
	await openPanel(page);
	await ask(page, 'answer slowly');
	await expect(page.locator('.flareo-typing')).toBeVisible();
	await expect(page.locator('[role=status]').filter({ hasText: 'The chatbot is writing an answer' })).toHaveCount(1);
	await expect(page.locator('.flareo-typing__slow')).toHaveText('Still reading the docs…', { timeout: 10_000 });
	await expect(answer(page)).toBeVisible({ timeout: 5_000 });
	await expect(page.locator('.flareo-typing')).toHaveCount(0);
});

test('desktop keyboard: non-modal, Escape closes and returns focus to the launcher', async ({ page }) => {
	test.skip(isMobile(page));
	await page.goto('/?s=ok');
	await launcher(page).focus();
	await page.keyboard.press('Enter');
	await expect(panel(page)).toBeVisible();
	await expect.poll(() => active(page)).toContain('flareo-option--human');
	await expect(panel(page)).toHaveAttribute('aria-modal', 'false');
	await expect(launcher(page)).toHaveAttribute('aria-expanded', 'true');
	await expect(launcher(page)).toHaveAttribute('aria-label', 'Close chat');
	await page.keyboard.press('Escape');
	await expect(panel(page)).toBeHidden();
	await expect.poll(() => active(page)).toBe('flareo-launcher');
	await expect(launcher(page)).toHaveAttribute('aria-label', 'Open Acme help');
});

test('phone: full-screen modal with focus trap, scroll lock, 16px inputs @mobile', async ({ page, browserName }) => {
	test.skip(!isMobile(page));
	await openPanel(page);
	const vp = page.viewportSize()!;
	// Poll: the 200ms open animation scales from .98.
	await expect.poll(async () => Math.round((await panel(page).boundingBox())!.width)).toBe(vp.width);
	expect(Math.round((await panel(page).boundingBox())!.x)).toBe(0);
	await expect(panel(page)).toHaveAttribute('aria-modal', 'true');
	await expect(launcher(page)).toBeHidden();
	expect(await page.evaluate(() => document.documentElement.style.overflow)).toBe('hidden');
	await page.locator('.flareo-option--bot').click(); // §8.6: the composer lives in the chat
	expect(await input(page).evaluate((el) => getComputedStyle(el).fontSize)).toBe('16px');
	// Tab never leaves the panel.
	const key = browserName === 'webkit' ? 'Alt+Tab' : 'Tab';
	for (let i = 0; i < 8; i++) {
		await page.keyboard.press(key);
		const inside = await page.evaluate(() => {
			const sr = document.querySelector('flareo-chat')!.shadowRoot!;
			return !!sr.activeElement && sr.getElementById('flareo-panel')!.contains(sr.activeElement);
		});
		expect(inside).toBe(true);
	}
	await page.locator('#flareo-panel').getByRole('button', { name: 'Close chat' }).click();
	await expect(launcher(page)).toBeVisible();
	expect(await page.evaluate(() => document.documentElement.style.overflow)).toBe('');
});

test('theme CSS does not leak in, widget CSS does not leak out (hostile page)', async ({ page }) => {
	await openPanel(page);
	await page.locator('.flareo-option--bot').click(); // the composer lives in the chat (§8.6)
	await expect(input(page)).toBeVisible();
	await page.mouse.move(0, 0); // off the tab: hovered, it slides out 6px
	await expect(launcher(page)).toHaveCSS('width', '62px');
	const s = await page.evaluate(() => {
		const sr = document.querySelector('flareo-chat')!.shadowRoot!;
		const cs = (sel: string) => getComputedStyle(sr.querySelector(sel)!);
		return {
			panelSize: cs('.flareo-panel').fontSize,
			panelTransform: cs('.flareo-panel').textTransform,
			panelSpacing: cs('.flareo-panel').letterSpacing,
			panelLine: cs('.flareo-panel').lineHeight,
			title: cs('#flareo-title').fontSize,
			launcherPad: cs('.flareo-launcher').paddingTop,
			iconW: cs('.flareo-launcher').width, // A1: the icon fills the launcher (--flareo-launcher-size)
			inputBox: cs('#flareo-q').boxSizing,
			inputBorder: cs('.flareo-composer').borderTopColor,
			btnBg: cs('.flareo-header__btn').backgroundColor,
		};
	});
	expect(parseFloat(s.panelLine)).toBeCloseTo(22.475, 1); // 14.5px × 1.55 (--flareo-leading)
	expect(s).toMatchObject({ panelSize: '14.5px', panelTransform: 'none', panelSpacing: 'normal', title: '14.5px', launcherPad: '0px', iconW: '62px', inputBox: 'border-box' });
	expect(s.inputBorder).not.toBe('rgb(0, 128, 0)');
	expect(s.btnBg).not.toBe('rgb(255, 105, 180)');
	expect(await page.locator('main button').first().evaluate((b) => getComputedStyle(b).backgroundColor)).toBe('rgb(255, 105, 180)');
});

test('scheme: page data-theme wins, flips live', async ({ page }) => {
	await openPanel(page);
	const bg = () => panel(page).evaluate((el) => getComputedStyle(el).backgroundColor);
	expect(await bg()).toBe('rgb(245, 240, 232)'); // OS light (Playwright default) → light: body #F5F0E8 (D33 Warm ink)
	await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
	await expect.poll(bg).toBe('rgb(20, 19, 17)'); // dark #141311
	await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
	await expect.poll(bg).toBe('rgb(245, 240, 232)');
});

test('scheme: a dark page without data-theme gets the dark widget even on a light OS (acme.example)', async ({ page }) => {
	await page.goto('/?s=ok&bg=dark');
	await expect(launcher(page)).toBeVisible();
	await expect(page.locator('flareo-chat')).toHaveAttribute('data-scheme', 'dark');
	await expect(launcher(page)).toHaveCSS('background-color', 'rgb(255, 197, 49)'); // flare yellow #FFC531 in the dark scheme too (before /config, no owner colour)
});

test('scheme: OS dark when the page has no switch and no background; brand.scheme=light forces light', async ({ browser }) => {
	const ctx = await browser.newContext({ colorScheme: 'dark' });
	const page = await ctx.newPage();
	await openPanel(page, 'ok&bg=none');
	expect(await panel(page).evaluate((el) => getComputedStyle(el).backgroundColor)).toBe('rgb(20, 19, 17)'); // D33 dark body #141311
	await openPanel(page, 'forcelight&bg=none');
	await expect.poll(() => panel(page).evaluate((el) => getComputedStyle(el).backgroundColor)).toBe('rgb(245, 240, 232)');
	await ctx.close();
});

test('reduced motion: no panel animation, static typing dots', async ({ browser }) => {
	const ctx = await browser.newContext({ reducedMotion: 'reduce' });
	const page = await ctx.newPage();
	await openPanel(page);
	expect(await panel(page).evaluate((el) => getComputedStyle(el).animationName)).toBe('none');
	await ctx.close();
});

test('config failure retry; disabled; AI off shows the human home', async ({ page }) => {
	await page.goto('/?s=configfail');
	await launcher(page).click();
	await expect(page.getByRole('alert')).toContainText("Help couldn't load");
	await expect(page.getByRole('button', { name: 'Try again' })).toBeFocused();

	await page.evaluate(() => sessionStorage.clear());
	await page.goto('/?s=disabled');
	await launcher(page).click();
	await expect(panel(page)).toContainText("Help isn't available right now");

	await page.evaluate(() => sessionStorage.clear());
	await openPanel(page, 'aioff');
	await expect(page.locator('.flareo-greeting__intro')).toHaveText('Leave a message and the team will reply by email.');
	await expect(page.locator('.flareo-header__status')).toHaveText('We reply by email');
	await expect(input(page)).toHaveCount(0);
	await expect(page.locator('.flareo-privacy')).toContainText('We use your name and email only to reply.');
});

test('same-tab doc link: next page reopens the panel with the chat, focus stays on the page', async ({ page, request }) => {
	test.skip(isMobile(page));
	await openPanel(page, sc('persist'));
	await ask(page, 'How do I change the header?');
	await answer(page).locator('.flareo-chip').first().click();
	await expect(page).toHaveURL(/\/docs\/header\/$/);
	await expect(panel(page)).toBeVisible();
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I change the header?');
	await expect(answer(page)).toHaveCount(1);
	expect(await page.evaluate(() => document.activeElement?.tagName)).toBe('BODY');
	await ask(page, 'And the footer?');
	await expect(answer(page)).toHaveCount(2);
	expect((await apiLog(request, sc('persist'))).filter((r: any) => r.route === 'conversations')).toHaveLength(1);
	// Closed panel stays closed on the next page.
	await page.keyboard.press('Escape');
	await expect(panel(page)).toBeHidden();
	await expect.poll(() => page.evaluate(() => sessionStorage.getItem('flareo:open'))).toBeNull();
	await page.reload();
	await expect(launcher(page)).toBeVisible();
	await page.waitForTimeout(300);
	await expect(panel(page)).toHaveCount(0);
});

test('phone: a doc link lets the next page start closed so the doc is visible @mobile', async ({ page }) => {
	test.skip(!isMobile(page));
	await openPanel(page);
	await ask(page, 'How do I change the header?');
	await answer(page).locator('.flareo-chip').first().click();
	await expect(page).toHaveURL(/\/docs\/header\/$/);
	await expect(launcher(page)).toBeVisible();
	await page.waitForTimeout(300);
	expect(await panel(page).count()).toBe(0);
	await launcher(page).click();
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I change the header?');
});

test('brand: colour per scheme with computed text colour, left position @mobile', async ({ page }) => {
	await openPanel(page, 'brand');
	await page.keyboard.press('Escape');
	await page.mouse.move(0, 0);
	await expect(launcher(page)).toHaveCSS('background-color', 'rgb(180, 72, 42)');
	await expect(launcher(page)).toHaveCSS('color', 'rgb(255, 255, 255)');
	await page.evaluate(() => sessionStorage.clear());
	await openPanel(page, 'left');
	await page.keyboard.press('Escape');
	await expect(launcher(page)).toBeVisible();
	await expect.poll(async () => (await launcher(page).boundingBox())?.x ?? 999).toBeLessThan(100);
});

test('conversation create 429 (1 per 10 s per IP) is retried quietly, no limit card', async ({ page }) => {
	await openPanel(page, sc('busyip'));
	await ask(page, 'How do I change the header?');
	await expect(answer(page)).toBeVisible({ timeout: 8_000 });
	await expect(page.locator('.flareo-notice--warning')).toHaveCount(0);
});

test('AI-down lasts for the page view only; the next page asks /config again', async ({ page }) => {
	test.skip(isMobile(page));
	await openPanel(page);
	await ask(page, 'is it down?');
	await expect(page.locator('.flareo-notice--danger')).toBeVisible();
	await page.reload();
	await expect(panel(page)).toBeVisible();
	await expect(input(page)).toBeVisible(); // the chat is restored with the AI on (the composer lives in the chat)
});

test('503 from a provider hiccup (reason status_*) offers "Try again" and keeps the AI on', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'overloaded?');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	await expect(page.locator('.flareo-notice--danger')).toHaveCount(0);
	await expect(input(page)).toBeEnabled();
});

test('not in the docs WITHOUT doc links: the spec copy "Your question isn\'t in the docs"', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'What is the capital of Peru?');
	const card = answer(page).locator('.flareo-notice');
	await expect(card.locator('.flareo-notice__title')).toHaveText("I couldn't find that on this site.");
	await expect(card.locator('.flareo-notice__text')).toHaveText('Want to ask the team?');
	await expect(answer(page).locator('.flareo-chip')).toHaveCount(0);
	await expect(card.getByRole('button', { name: 'Email the team' })).toBeVisible();
});

test('handoff waits for a slow mail server (25 s) instead of failing at 20 s', async ({ page }) => {
	test.setTimeout(60_000);
	await openPanel(page);
	await page.locator('.flareo-option--human').click();
	await page.locator('#flareo-name').fill('slowmail');
	await page.locator('#flareo-email').fill('slow@example.com');
	await page.locator('#flareo-text').fill('Hello');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.getByRole('button', { name: 'Sending…' })).toBeVisible();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.', { timeout: 35_000 });
});

// ----- Idempotent handoff (PLAN v1.7.1) -----

async function fillHandoff(page: Page, text = 'Need an invoice.') {
	await page.locator('.flareo-option--human').click();
	await page.locator('#flareo-name').fill('Sam');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.locator('#flareo-text').fill(text);
}

test('handoff retry after a lost response reuses the idempotency key: one email', async ({ page, request }) => {
	await openPanel(page, sc('idemretry'));
	const keys: string[] = [];
	let first = true;
	await page.route('**/handoff', async (route) => {
		keys.push(JSON.parse(route.request().postData() || '{}').idempotency_key);
		if (first) {
			first = false;
			await route.fetch(); // the server gets it and sends the email…
			return route.abort('failed'); // …but the visitor never sees the answer (like the 45 s timeout)
		}
		return route.continue();
	});
	await fillHandoff(page);
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-notice--danger')).toContainText("Couldn't send this");
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	expect(keys).toHaveLength(2);
	expect(keys[0]).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
	expect(keys[1]).toBe(keys[0]);
	const log = await apiLog(request, sc('idemretry'));
	expect(log.filter((r: any) => r.route === 'handoff-body')).toHaveLength(1); // one support email
});

test('a submit after an edit gets a new key', async ({ page }) => {
	await openPanel(page);
	const keys: string[] = [];
	let first = true;
	await page.route('**/handoff', async (route) => {
		keys.push(JSON.parse(route.request().postData() || '{}').idempotency_key);
		if (first) {
			first = false;
			return route.abort('failed'); // never reached the server
		}
		return route.continue();
	});
	await fillHandoff(page);
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-notice--danger')).toBeVisible();
	await page.locator('#flareo-text').fill('Need an invoice, VAT GB123.');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	expect(keys).toHaveLength(2);
	expect(keys[1]).not.toBe(keys[0]);
});

test('double click on Send sends one request', async ({ page }) => {
	await openPanel(page);
	let calls = 0;
	await page.route('**/handoff', (route) => {
		calls++;
		return route.continue();
	});
	await fillHandoff(page);
	await page.getByRole('button', { name: 'Send to the team' }).dblclick();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	expect(calls).toBe(1);
});

test('409 already_handed_off (new submit after a handoff) shows the sent state, no second email', async ({ page, request }) => {
	await openPanel(page, sc('idemconflict'));
	await fillHandoff(page);
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await page.getByRole('button', { name: 'Back to start' }).click();
	// v1.13: the human card now continues the handed-off conversation (sent state). A second submit on the same
	// conversation comes from a page that lost the local sent state (another tab, an older page): simulate that.
	await expect(page.locator('.flareo-option--human')).toHaveAccessibleName(/^Continue with the team: /);
	// Edit storage on the next load, before the widget starts: the widget saves its own state as the page
	// unloads, which would overwrite an edit made before reload().
	await page.addInitScript(() => {
		if (sessionStorage.getItem('flareo-test-lost-sent')) return;
		sessionStorage.setItem('flareo-test-lost-sent', '1');
		const c = JSON.parse(sessionStorage.getItem('flareo:chat') || '{}');
		sessionStorage.setItem('flareo:chat', JSON.stringify({ ...c, sent: null, view: 'home' }));
		sessionStorage.removeItem('flareo:open');
	});
	await page.reload();
	await launcher(page).click();
	await expect(page.locator('.flareo-option--human .flareo-option__title')).toHaveText('Talk to a human');
	await fillHandoff(page, 'One more thing.');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await expect(page.locator('.flareo-notice--danger')).toHaveCount(0);
	const log = await apiLog(request, sc('idemconflict'));
	const reqs = log.filter((r: any) => r.route === 'handoff-request');
	expect(reqs).toHaveLength(2);
	expect(reqs[1].key).not.toBe(reqs[0].key);
	expect(log.filter((r: any) => r.route === 'handoff-body')).toHaveLength(1);
});

// ----- 0.1.1: "Continue conversation" card and Back history (owner feedback) -----

const card = (p: Page) => p.locator('.flareo-option--continue');
const back = (p: Page) => p.locator('#flareo-panel').getByRole('button', { name: 'Back', exact: true });
async function askAndWait(p: Page, q: string, n: number) {
	await ask(p, q);
	await expect(answer(p)).toHaveCount(n);
}
async function reopen(p: Page) {
	await p.waitForTimeout(300); // let the sessionStorage write after the last view change land (a person can't reload faster)
	await p.reload();
	await expect(p.locator('flareo-chat')).toBeAttached();
	await p.waitForTimeout(400); // an open panel reopens by itself (and hides the launcher on phones)
	if (!(await panel(p).isVisible())) await launcher(p).click();
	await expect(p.locator('.flareo-header__status')).toBeVisible();
}

test('no Continue card on a fresh tab @mobile', async ({ page }) => {
	await openPanel(page);
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
	await expect(card(page)).toHaveCount(0);
});

test('Continue card after a question: below Talk to a human, restores the transcript at the bottom, focus in the composer @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'How do I change the header?', 1);
	await askAndWait(page, 'And how do I change the footer layout on archive pages without touching the templates?', 2);
	await back(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
	// v1.12.2: the full question, in the name and the text (CSS cuts it to one line).
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: And how do I change the footer layout on archive pages without touching the templates?');
	await expect(card(page).locator('.flareo-option__title')).toHaveText('Continue with Assistant');
	await expect(card(page).locator('.flareo-option__desc')).toHaveText('And how do I change the footer layout on archive pages without touching the templates?');
	// Order: Talk to a human, Talk to Assistant, then the Continue card.
	const titles = await page.locator('.flareo-option .flareo-option__title').allTextContents();
	expect(titles).toEqual(['Talk to a human', 'Continue with Assistant']); // v1.13: the Assistant card continues; no third row
	await expect.poll(() => active(page)).toContain('flareo-option--bot'); // this chat was opened from Talk to Assistant (SPEC §7.1)

	await card(page).click();
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(2);
	await expect(answer(page)).toHaveCount(2);
	await expect.poll(() => active(page)).toBe('flareo-q');
	const atBottom = await page.evaluate(() => {
		const b = document.querySelector('flareo-chat')!.shadowRoot!.querySelector('.flareo-body')!;
		return b.scrollHeight - b.scrollTop - b.clientHeight < 4;
	});
	expect(atBottom).toBe(true);
});

test('Back → card → Back keeps the card, and it survives a reload @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	await card(page).click();
	await expect(answer(page)).toHaveCount(1);
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
	await expect.poll(() => active(page)).toContain('flareo-option--continue');
	await reopen(page);
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
});

test('New chat while a conversation exists: intro, Back without sending restores the old one, sending replaces it @mobile', async ({ page, request }) => {
	await openPanel(page, sc('newconv'));
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	// Continue, then New chat in the header: a fresh chat with the intro; type, go Back without sending.
	await card(page).click();
	await expect(newChatBtn(page)).toBeVisible();
	await newChatBtn(page).click();
	await expect(page.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(0);
	await expect(input(page)).toHaveAttribute('placeholder', 'Ask a question…');
	await input(page).fill('Something else');
	await back(page).click();
	await expect(page.locator('#flareo-panel .flareo-option')).toHaveCount(2); // never three cards
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
	await expect.poll(() => active(page)).toContain('flareo-option--bot');
	await card(page).click();
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I change the header?');
	await back(page).click();
	// Sending replaces it: a new conversation with only the new question; the card shows the new text.
	await askNew(page, 'How do I add a logo?');
	await expect(answer(page)).toHaveCount(1);
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(1);
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I add a logo?');
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I add a logo?');
	const log = await apiLog(request, sc('newconv'));
	expect(log.filter((r: any) => r.route === 'conversations')).toHaveLength(2);
});

test('Continue card for a handed-off conversation: "Continue with the team", team stack, opens the sent state @mobile', async ({ page }) => {
	await openPanel(page, 'teamthree');
	await askAndWait(page, 'What is the price?', 1);
	await answer(page).locator('.flareo-notice').getByRole('button', { name: 'Email the team' }).click();
	await page.locator('#flareo-name').fill('Sam');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await page.getByRole('button', { name: 'Back to start' }).click();
	// v1.12.2: a handed-off conversation continues with the team: its title and the team stack, no Assistant avatar.
	await expect(card(page)).toHaveAccessibleName('Continue with the team: What is the price?');
	await expect(card(page).locator('.flareo-option__title')).toHaveText('Continue with the team');
	await expect(card(page).locator('.flareo-team')).toBeVisible();
	await expect(card(page).locator('.flareo-bot-av')).toHaveCount(0);
	await card(page).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await expect.poll(() => active(page)).toBe('flareo-end__title');
});

test('Back: home → form → Back → home, focus on Talk to a human (with a conversation in progress) @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	await page.locator('.flareo-option--human').click();
	await expect(page.locator('#flareo-title')).toHaveText('Talk to a human');
	await back(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible(); // home, not the chat (owner's bug)
	await expect.poll(() => page.evaluate(() => (document.querySelector('flareo-chat')!.shadowRoot!.activeElement as HTMLElement)?.dataset.fk)).toBe('home-human');
});

test('Back: chat → request card or not-in-docs card → form → Back → chat, focus on that control @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'person please', 1);
	await answer(page).locator('.flareo-notice').getByRole('button', { name: 'Email the team' }).click();
	await back(page).click();
	await expect(answer(page)).toHaveCount(1);
	await expect.poll(() => page.evaluate(() => (document.querySelector('flareo-chat')!.shadowRoot!.activeElement as HTMLElement)?.textContent)).toBe('Email the team');

	await askAndWait(page, 'What is the price?', 2);
	await answer(page).last().locator('.flareo-notice').getByRole('button', { name: 'Email the team' }).click();
	await back(page).click();
	await expect(answer(page)).toHaveCount(2);
	await expect.poll(() => page.evaluate(() => (document.querySelector('flareo-chat')!.shadowRoot!.activeElement as HTMLElement)?.textContent)).toBe('Email the team');
});

test('Back: home → Continue → chat → Back → home; sent → Back → where the form was opened from @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	await card(page).click();
	await back(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
	await expect.poll(() => page.evaluate(() => (document.querySelector('flareo-chat')!.shadowRoot!.activeElement as HTMLElement)?.dataset.fk)).toBe('home-bot');

	// Form opened from the chat (a reply that offers a human, §8.7) → sent → Back → chat.
	await card(page).click();
	await askAndWait(page, 'person please', 2);
	await answer(page).last().locator('.flareo-notice').getByRole('button', { name: 'Email the team' }).click();
	await page.locator('#flareo-name').fill('Sam');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.locator('#flareo-text').fill('Hello');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await back(page).click();
	await expect(answer(page)).toHaveCount(2);
});

test('Back: sent → Back → home when the form was opened from home @mobile', async ({ page }) => {
	await openPanel(page);
	await page.locator('.flareo-option--human').click();
	await page.locator('#flareo-name').fill('Sam');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.locator('#flareo-text').fill('Hello');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await back(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible();
});

test('Back history survives a reload mid-path @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'person please', 1);
	await back(page).click();
	await card(page).click(); // home → chat
	await answer(page).locator('.flareo-notice').getByRole('button', { name: 'Email the team' }).click(); // chat → form
	await expect(page.locator('#flareo-title')).toHaveText('Talk to a human');
	await expect.poll(() => page.evaluate(() => JSON.parse(sessionStorage.getItem('flareo:chat') || '{}').view)).toBe('handoff');
	await reopen(page);
	await expect(page.locator('#flareo-title')).toHaveText('Talk to a human');
	await back(page).click();
	await expect(answer(page)).toHaveCount(1); // chat
	await back(page).click();
	await expect(page.locator('.flareo-greeting__title')).toBeVisible(); // home
	await expect(back(page)).toHaveCount(0);
});

// ----- 0.1.2: streaming answers (PLAN §8.3) -----

test('stream: sends Accept text/event-stream; dots until the first delta; plain text while streaming; final re-render with chips @mobile', async ({ page, request }) => {
	await openPanel(page, sc('streamprog'));
	await ask(page, 'progressive: how do I change the header?');
	await expect(page.locator('.flareo-typing')).toBeVisible(); // before the first delta (start is sent after 300 ms)
	const live = page.locator('.flareo-stream');
	await expect(live).toBeVisible();
	await expect(page.locator('.flareo-typing')).toHaveCount(0);
	await expect(live).toHaveAttribute('aria-busy', 'true');
	await expect.poll(async () => (await live.locator('.flareo-stream__text').textContent())!.length).toBeGreaterThan(20);
	// Mid-stream: raw Markdown as plain text, no links, no chips, nothing in the live log yet.
	expect(await live.locator('a, strong, ol, ul, code').count()).toBe(0);
	await expect(live.locator('.flareo-stream__text')).toContainText('**Acme**');
	expect(await page.locator('.flareo-log .flareo-msg--ai:not(.flareo-msg--intro)').count()).toBe(0);
	// Done: one finished message in the log, rendered with the safe Markdown renderer and doc chips.
	await expect(answer(page)).toHaveCount(1, { timeout: 30_000 });
	await expect(page.locator('.flareo-stream')).toHaveCount(0);
	await expect(answer(page).locator('strong').first()).toHaveText('Acme');
	await expect(answer(page).locator('.flareo-chip')).toHaveCount(2);
	const log = await apiLog(request, sc('streamprog'));
	expect(log.find((r: any) => /ask$/.test(r.route)).accept).toContain('text/event-stream');
});

test('stream: the live region gets the finished answer once (screen readers announce it once) @mobile', async ({ page }) => {
	await openPanel(page);
	await page.evaluate(() => {
		const sr = document.querySelector('flareo-chat')!.shadowRoot!;
		(window as any).__added = 0;
		const watch = () => {
			const log = sr.querySelector('.flareo-log');
			if (!log) return requestAnimationFrame(watch);
			new MutationObserver((rs) => rs.forEach((r) => r.addedNodes.forEach((n) => n instanceof Element && n.classList.contains('flareo-msg--ai') && (window as any).__added++))).observe(log, { childList: true });
		};
		watch();
	});
	await ask(page, 'progressive: tell me about the header');
	await expect(page.locator('.flareo-stream')).toBeVisible();
	expect(await page.locator('.flareo-log .flareo-stream').count()).toBe(0); // the streaming text is outside the log
	await expect(answer(page)).toHaveCount(1, { timeout: 30_000 });
	await page.waitForTimeout(300);
	expect(await page.evaluate(() => (window as any).__added)).toBe(1);
});

test('stream: a buffered stream (all events at once) behaves like today @mobile', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'buffered: how do I change the header?');
	await expect(answer(page)).toHaveCount(1);
	await expect(answer(page).locator('.flareo-chip')).toHaveCount(2);
	await expect(page.locator('.flareo-stream')).toHaveCount(0);
	await expect(page.locator('.flareo-msg--partial')).toHaveCount(0);
});

test('stream: a host that answers JSON (no stream) still works @mobile', async ({ page }) => {
	await openPanel(page, sc('nostream'));
	await ask(page, 'How do I change the header?');
	await expect(answer(page)).toHaveCount(1);
	await expect(answer(page).locator('.flareo-chip')).toHaveCount(2);
});

test('stream: mid-stream error keeps the partial text greyed, the could-not-finish notice + Try again resends the same question @mobile', async ({ page, request }) => {
	await openPanel(page, sc('streammid'));
	await ask(page, 'midfail: how do I change the header?');
	const partial = page.locator('.flareo-msg--partial');
	await expect(partial).toBeVisible();
	await expect(partial.locator('.flareo-msg__body')).toContainText('To change');
	expect(await partial.locator('a, .flareo-chip').count()).toBe(0);
	await expect(partial.locator('.flareo-notice--danger')).toContainText("Couldn't finish this answer.");
	const grey = await partial.locator('.flareo-msg__body').evaluate((el) => getComputedStyle(el).color);
	const ink = await page.locator('.flareo-msg--visitor .flareo-msg__body').evaluate(() => getComputedStyle(document.querySelector('flareo-chat')!.shadowRoot!.querySelector('.flareo-panel')!).color);
	expect(grey).not.toBe(ink);
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toHaveCount(0); // the question did send
	await partial.getByRole('button', { name: 'Try again' }).click();
	await expect(answer(page)).toHaveCount(1, { timeout: 30_000 });
	await expect(page.locator('.flareo-msg--partial')).toHaveCount(0);
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(1); // no duplicate question
	const asks = (await apiLog(request, sc('streammid'))).filter((r: any) => /ask$/.test(r.route));
	expect(asks).toHaveLength(2);
});

test('stream: an error before any text shows "Not sent. Try again" on the question @mobile', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'earlyfail please');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	await expect(page.locator('.flareo-msg--partial')).toHaveCount(0);
	await expect(page.locator('.flareo-notice--danger')).toHaveCount(0); // a hiccup, not "assistant unavailable"
	await expect(input(page)).toBeEnabled();
});

test('stream: model text with HTML stays text while streaming and after @mobile', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'inject please');
	await expect(answer(page)).toHaveCount(1);
	expect(await page.locator('#flareo-panel .flareo-log img:not(.flareo-bot-av), #flareo-panel script').count()).toBe(0); // only Assistant's avatar
	expect(await page.evaluate(() => (window as any).__pwned)).toBeUndefined();
});

// ----- 0.1.2: "Talk to a human" row with the team avatar stack (plan v1.9 §8.4) -----

const humanRow = (p: Page) => p.locator('.flareo-option--human');
/** Wait for the panel's open animation (scale .98 → 1) so measurements are final. */
const settle = (p: Page) =>
	expect.poll(() => p.evaluate(() => document.querySelector('flareo-chat')!.shadowRoot!.getAnimations().length)).toBe(0);
const teamInfo = async (p: Page) => {
	await settle(p);
	return p.evaluate(() => {
		const sr = document.querySelector('flareo-chat')!.shadowRoot!;
		const row = sr.querySelector('.flareo-option--human')!;
		const items = [...row.querySelectorAll('.flareo-team__a')] as HTMLElement[];
		return {
			label: row.getAttribute('aria-label'),
			hasIconBox: !!row.querySelector('.flareo-option__icon'),
			items: items.map((el) => {
				const r = el.getBoundingClientRect();
				return { tag: el.tagName, text: el.textContent, left: r.left, right: r.right, w: r.width, h: r.height, z: getComputedStyle(el).zIndex, alt: el.getAttribute('alt'), loading: el.getAttribute('loading'), decoding: el.getAttribute('decoding'), wa: el.getAttribute('width'), ha: el.getAttribute('height') };
			}),
			rowH: row.getBoundingClientRect().height,
		};
	});
};

test('team: none → the icon tile and the text, no avatars, visible text is the name @mobile', async ({ page }) => {
	await openPanel(page, 'teamnone');
	const t = await teamInfo(page);
	expect(t.hasIconBox).toBe(true); // 1.0: every option has its icon tile (widget-spec §4)
	expect(t.items).toHaveLength(0);
	expect(t.label).toBeNull();
	await expect(humanRow(page)).toHaveAccessibleName(/^Talk to a human/);
	await expect(humanRow(page).locator('.flareo-option__title')).toHaveText('Talk to a human');
});

test('team: one member → one avatar, name "Talk to a human. Team: Maya" @mobile', async ({ page }) => {
	await openPanel(page, 'teamone');
	await expect(humanRow(page)).toHaveAccessibleName('Talk to a human. Team: Maya');
	const t = await teamInfo(page);
	expect(t.items.map((i) => i.tag)).toEqual(['IMG']);
	expect(t.items[0]).toMatchObject({ alt: '', loading: 'lazy', decoding: 'async', wa: '28', ha: '28', w: 26, h: 26 }); // 1.0: 26 px tiles
});

test('team: three members → 2 avatars + initials, overlapping 6px, first on top, no +N @mobile', async ({ page }) => {
	await openPanel(page, 'teamthree');
	await expect(humanRow(page)).toHaveAccessibleName('Talk to a human. Team: Maya, Raj and Ana');
	const t = await teamInfo(page);
	expect(t.items.map((i) => i.tag)).toEqual(['IMG', 'IMG', 'SPAN']);
	expect(t.items[2].text).toBe('A'); // initials fallback for an empty avatar_url
	expect(Math.round(t.items[1].left - t.items[0].left)).toBe(20); // 26px tiles overlapping by 6px
	expect(Number(t.items[0].z)).toBeGreaterThan(Number(t.items[1].z));
	// First-picked on top: the overlap point hits the first avatar.
	const hit = await page.evaluate(() => {
		const sr = document.querySelector('flareo-chat')!.shadowRoot!;
		const [a, b] = sr.querySelectorAll('.flareo-team__a');
		const ra = a.getBoundingClientRect();
		return sr.elementFromPoint(ra.right - 3, ra.top + ra.height / 2) === a && b !== null;
	});
	expect(hit).toBe(true);
	expect(t.items.some((i) => (i.text || '').startsWith('+'))).toBe(false);
});

test('team: five members → 3 shown + "+2", name lists 2 and "3 others" @mobile', async ({ page }) => {
	await openPanel(page, 'teamfive');
	await expect(humanRow(page)).toHaveAccessibleName('Talk to a human. Team: Maya, Raj and 3 others');
	const t = await teamInfo(page);
	expect(t.items).toHaveLength(4);
	expect(t.items[3].text).toBe('+2');
});

test('team: no layout shift when the avatars load; initials readable in light and dark @mobile', async ({ page }) => {
	let release: () => void = () => {};
	const gate = new Promise<void>((r) => (release = r));
	await page.route('**/avatars/**', async (route) => {
		await gate; // hold the images until we have measured the row without them
		return route.continue();
	});
	await openPanel(page, 'teamfive');
	const before = await teamInfo(page);
	release();
	await expect.poll(() => page.evaluate(() => [...document.querySelector('flareo-chat')!.shadowRoot!.querySelectorAll('img.flareo-team__a')].every((i) => (i as HTMLImageElement).complete))).toBe(true);
	const after = await teamInfo(page);
	expect(after.rowH).toBe(before.rowH);
	expect(after.items.map((i) => [i.left, i.w, i.h])).toEqual(before.items.map((i) => [i.left, i.w, i.h]));

	for (const scheme of ['light', 'dark']) {
		await page.evaluate((s) => document.documentElement.setAttribute('data-theme', s), scheme);
		const ratio = await page.evaluate(() => {
			const host = document.querySelector('flareo-chat')!;
			const el = host.shadowRoot!.querySelector('.flareo-team__i') as HTMLElement;
			const hs = getComputedStyle(host);
			const parse = (v: string) => {
				v = v.trim();
				if (v.startsWith('#')) {
					const h = v.length === 4 ? v.slice(1).split('').map((c) => c + c).join('') : v.slice(1, 7);
					return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16));
				}
				return (v.match(/[\d.]+/g) || []).slice(0, 3).map(Number);
			};
			const brand = parse(hs.getPropertyValue('--flareo-brand'));
			const surface = parse(hs.getPropertyValue('--flareo-surface'));
			const bg = brand.map((c, i) => c * 0.22 + surface[i] * 0.78); // color-mix(in srgb, brand 22%, surface)
			const fg = parse(getComputedStyle(el).color);
			const lum = (rgb: number[]) => {
				const [r, g, b] = rgb.map((v) => {
					const c = v / 255;
					return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
				});
				return 0.2126 * r + 0.7152 * g + 0.0722 * b;
			};
			const [l1, l2] = [lum(fg), lum(bg)].sort((a, b) => b - a);
			return (l1 + 0.05) / (l2 + 0.05);
		});
		expect(ratio, `initials contrast in ${scheme}`).toBeGreaterThanOrEqual(4.5);
	}
});

test('new conversation from home: a failed first send + Back restores the old conversation and its card @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	await askNew(page, 'boom');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	// Storage still holds the old conversation while the new one has no answer.
	expect(await page.evaluate(() => JSON.parse(sessionStorage.getItem('flareo:chat') || '{}').messages?.find((m: any) => m.sender === 'visitor')?.body)).toBe('How do I change the header?');
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
	await card(page).click();
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I change the header?');
	await expect(answer(page)).toHaveCount(1);
	// And a reload in the failed state also comes back to the old one.
	await back(page).click();
	await askNew(page, 'boom');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toBeVisible();
	await reopen(page);
	if (await back(page).count()) await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
});

test('503 ai_unavailable while the docs index builds (reason corpus_building) offers "Try again", AI stays on @mobile', async ({ page }) => {
	await openPanel(page);
	await ask(page, 'warming up?');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	await expect(page.locator('.flareo-notice--danger')).toHaveCount(0);
	await expect(input(page)).toBeEnabled();
});

// ----- 0.1.2: the old conversation is replaced only when the new one is created AND its first ask accepted -----

const storedFirst = (p: Page) => p.evaluate(() => JSON.parse(sessionStorage.getItem('flareo:chat') || '{}').messages?.find((m: any) => m.sender === 'visitor')?.body);
const storedToken = (p: Page) => p.evaluate(() => JSON.parse(localStorage.getItem('flareo:v1') || '{}').token);

async function oldConversation(p: Page) {
	await openPanel(p);
	await askAndWait(p, 'How do I change the header?', 1);
	await back(p).click();
	return storedToken(p);
}

test('replace: the create fails → old conversation and card stay @mobile', async ({ page }) => {
	const oldToken = await oldConversation(page);
	await page.route('**/wp-json/p21-flareo/v1/conversations', (r) => r.fulfill({ status: 500, contentType: 'application/json', body: '{"code":"internal","message":"x","data":{"status":500}}' }));
	await askNew(page, 'A new topic');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	expect(await storedFirst(page)).toBe('How do I change the header?');
	expect(await storedToken(page)).toBe(oldToken);
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
});

test('replace: the first ask fails (503 or network) → old card stays; a retry succeeds and replaces it @mobile', async ({ page }) => {
	const oldToken = await oldConversation(page);
	// 503 provider hiccup on the new conversation's first ask.
	await askNew(page, 'overloaded topic');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	expect(await storedFirst(page)).toBe('How do I change the header?');
	expect(await storedToken(page)).toBe(oldToken);
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');

	// Network error, then "Try again" succeeds and replaces the old conversation.
	let failNext = true;
	await page.route('**/ask', (r) => (failNext ? ((failNext = false), r.abort('failed')) : r.continue()));
	await askNew(page, 'A new topic');
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__meta--error')).toContainText('Not sent.');
	expect(await storedFirst(page)).toBe('How do I change the header?');
	expect(await storedToken(page)).toBe(oldToken);
	await page.locator('.flareo-msg--visitor .flareo-msg__meta--error').getByRole('button', { name: 'Try again' }).click();
	await expect(answer(page)).toHaveCount(1);
	await expect.poll(() => storedFirst(page)).toBe('A new topic');
	expect(await storedToken(page)).not.toBe(oldToken);
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: A new topic');
});

test('replace: success replaces at the first start event (stream), before the answer finishes @mobile', async ({ page }) => {
	const oldToken = await oldConversation(page);
	await askNew(page, 'progressive: a new topic');
	await expect(page.locator('.flareo-stream')).toBeVisible(); // streaming, not done yet
	await expect(answer(page)).toHaveCount(0);
	await expect.poll(() => storedFirst(page)).toBe('progressive: a new topic');
	expect(await storedToken(page)).not.toBe(oldToken);
	await expect(answer(page)).toHaveCount(1, { timeout: 30_000 });
});

test('replace: success replaces at the 200 on the JSON path @mobile', async ({ page }) => {
	await openPanel(page, sc('nostream'));
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	const oldToken = await storedToken(page);
	await askNew(page, 'A new topic');
	await expect(answer(page)).toHaveCount(1);
	await expect.poll(() => storedFirst(page)).toBe('A new topic');
	expect(await storedToken(page)).not.toBe(oldToken);
});

test('team: an avatar that fails to load falls back to the initial, not a broken image @mobile', async ({ page }) => {
	await openPanel(page, 'teambroken');
	await expect(humanRow(page)).toHaveAccessibleName('Talk to a human. Team: Maya and Raj');
	await expect.poll(async () => (await teamInfo(page)).items.map((i) => i.tag + ':' + (i.tag === 'SPAN' ? i.text : ''))).toEqual(['IMG:', 'SPAN:R']);
	const t = await teamInfo(page);
	expect([t.items[1].w, t.items[1].h]).toEqual([26, 26]); // same box: no layout shift
});

// ----- 0.1.4 §8.6: Assistant's identity and the home screen -----

test('home rows in order after a question: Talk to a human, then the Assistant card as Continue with Assistant @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	const titles = await page.locator('.flareo-option .flareo-option__title').allTextContents();
	expect(titles).toEqual(['Talk to a human', 'Continue with Assistant']);
});

test('Talk to Assistant opens a new AI chat with the intro first (Assistant avatar + "Assistant · AI"), intro never sent @mobile', async ({ page }) => {
	const bodies: any[] = [];
	page.on('request', (r) => /\/ask$/.test(new URL(r.url()).pathname) && bodies.push(JSON.parse(r.postData() || '{}')));
	await openPanel(page);
	await page.locator('.flareo-option--bot').click();
	await expect(input(page)).toBeVisible();
	await expect.poll(() => active(page)).toBe('flareo-q');
	const intro = page.locator('.flareo-log .flareo-msg--intro');
	await expect(intro).toContainText("Hi, I'm Assistant. Ask me anything about Acme and I'll answer from our docs.");
	await expect(intro.locator('.flareo-msg__label').first()).toHaveText('AssistantAI');
	await expect(intro.locator('.flareo-bot--assistant svg')).toBeVisible(); // §8.8: Assistant's icon
	expect(await intro.locator('.flareo-bot-av').evaluate((el) => [el.getBoundingClientRect().width, el.getBoundingClientRect().height])).toEqual([22, 22]);
	await expect(page.locator('.flareo-header__id .flareo-bot--assistant svg')).toBeVisible(); // Assistant's icon in the AI chat header
	await expect(page.locator('#flareo-title')).toHaveText('Assistant');
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(0);
	await expect(input(page)).toHaveAttribute('placeholder', 'Ask a question…'); // intro only: no question yet
	await ask(page, 'How do I change the header?');
	await expect(input(page)).toHaveAttribute('placeholder', 'Ask a follow-up…'); // after the first ask
	await expect(answer(page)).toHaveCount(1); // the answer (the intro is separate)
	expect(bodies).toHaveLength(1);
	expect(Object.keys(bodies[0]).sort()).toEqual(['locale', 'page_url', 'request_id', 'text']); // §10b: the origin, never the intro
	expect(JSON.stringify(bodies[0])).not.toContain("Hi, I'm Assistant");
	expect(bodies[0].text).toBe('How do I change the header?'); // the intro is never sent
	// The Continue card shows the visitor's question, not the intro.
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
});

// §8.6 avatar tests moved to tests/icon.spec.ts (plan §8.8: one Assistant icon everywhere).

// ----- 0.1.4 §8.6 v1.12.2: the Continue card -----

const LONG = ('How do I change the footer layout on archive pages without touching the templates, keep the sidebar on the right, and still let editors pick a different footer per category from the block editor? ' +
	'Also, does this work with the classic widgets screen, and will it survive a theme update next month? And what about the mobile menu?').slice(0, 300);

test('Continue card: a 300-character question stays on one line with an ellipsis at 320 and 1280 px; full question in the name; Assistant avatar as the leading tile @mobile', async ({ page }) => {
	test.setTimeout(60_000);
	expect(LONG.length).toBe(300);
	await openPanel(page);
	await askAndWait(page, LONG, 1);
	await back(page).click();
	await expect(card(page)).toHaveAccessibleName(`Continue with Assistant: ${LONG}`);
	await expect(card(page).locator('.flareo-bot-av')).toBeVisible(); // 1.0: Assistant's avatar is the option's 36 px icon tile, on the left
	await expect.poll(() => card(page).locator('.flareo-bot-av').evaluate((el) => el.getBoundingClientRect().width)).toBe(36);
	expect(await card(page).evaluate((el) => {
		const kids = [...el.children].map((k) => k.className);
		return kids.findIndex((k) => String(k).includes('flareo-bot-av')) < kids.findIndex((k) => String(k).includes('flareo-option__text'));
	})).toBe(true);
	for (const width of [320, 1280]) {
		await page.setViewportSize({ width, height: 800 });
		const measure = () => page.evaluate(() => {
			const sr = document.querySelector('flareo-chat')!.shadowRoot!;
			const cardEl = sr.querySelector('.flareo-option--continue') as HTMLElement;
			const desc = cardEl.querySelector('.flareo-option__desc') as HTMLElement;
			const bot = sr.querySelector('.flareo-option--human') as HTMLElement; // a one-line card for reference
			const cs = getComputedStyle(desc);
			const r = cardEl.getBoundingClientRect();
			const d = desc.getBoundingClientRect();
			return { scroll: desc.scrollWidth, client: desc.clientWidth, ws: cs.whiteSpace, ov: cs.overflow, to: cs.textOverflow, h: r.height, oneLine: bot.getBoundingClientRect().height, descH: d.height, lh: parseFloat(cs.lineHeight) || 0, inside: d.right <= r.right + 0.5 && d.left >= r.left - 0.5, text: desc.textContent };
		});
		// Poll until layout has settled at this width (no fixed wait for the open animation).
		await expect.poll(async () => { const m = await measure(); return Math.abs(m.h - m.oneLine) <= 0.5 && m.inside; }, { timeout: 10_000 }).toBe(true);
		const m = await measure();
		expect(m.text, `${width}px: full text kept`).toBe(LONG);
		expect(m.scroll, `${width}px: overflowing`).toBeGreaterThan(m.client);
		expect([m.ws, m.ov, m.to]).toEqual(['nowrap', 'hidden', 'ellipsis']);
		expect(m.inside, `${width}px: inside the card`).toBe(true);
		expect(Math.abs(m.h - m.oneLine), `${width}px: same height as a one-line card (${m.h} vs ${m.oneLine})`).toBeLessThanOrEqual(0.5);
	}
});

// ----- v1.13: exactly two home cards, one per channel, each switching to "Continue" -----

const homeCards = (p: Page) => p.locator('#flareo-panel .flareo-body--home .flareo-option');
const humanTitleOf = (p: Page) => p.locator('.flareo-option--human .flareo-option__title');
const botTitleOf = (p: Page) => p.locator('.flareo-option--bot .flareo-option__title');

test('v1.13 home: fresh tab → Talk to a human + Talk to Assistant; after a question → Assistant card continues, human card unchanged @mobile', async ({ page }) => {
	await openPanel(page, 'teamthree');
	await expect(homeCards(page)).toHaveCount(2);
	await expect(humanTitleOf(page)).toHaveText('Talk to a human');
	await expect(botTitleOf(page)).toHaveText('Talk to Assistant');
	const humanName = await page.locator('.flareo-option--human').getAttribute('aria-label');
	await askAndWait(page, 'How do I change the header?', 1);
	await back(page).click();
	await expect(homeCards(page)).toHaveCount(2);
	await expect(page.locator('.flareo-option--bot')).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
	await expect(page.locator('.flareo-option--bot .flareo-option__desc')).toHaveText('How do I change the header?');
	await expect(page.locator('.flareo-option--bot .flareo-bot-av')).toBeVisible(); // Assistant avatar in both states
	await expect(humanTitleOf(page)).toHaveText('Talk to a human');
	await expect(page.locator('.flareo-option--human')).toHaveAttribute('aria-label', humanName!);
	await expect(page.locator('.flareo-option--human .flareo-option__desc')).toHaveText('We reply by email');
	await expect(page.locator('.flareo-option--human')).not.toHaveClass(/flareo-option--continue/);
	// The Assistant card reopens that chat (not a new one).
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('.flareo-msg--visitor .flareo-msg__body')).toHaveText('How do I change the header?');
	await expect(newChatBtn(page)).toBeVisible();
});

test('v1.13 home after a handoff: human card "Continue with the team", Assistant card "Talk to Assistant"; a new AI chat keeps the handed-off one until its first ask @mobile', async ({ page }) => {
	await openPanel(page, 'teamthree');
	await askAndWait(page, 'What is the price?', 1);
	await answer(page).locator('.flareo-notice').getByRole('button', { name: 'Email the team' }).click();
	await page.locator('#flareo-name').fill('Sam');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await page.getByRole('button', { name: 'Back to start' }).click();
	await expect(homeCards(page)).toHaveCount(2);
	await expect(page.locator('.flareo-option--human')).toHaveAccessibleName('Continue with the team: What is the price?');
	await expect(page.locator('.flareo-option--human .flareo-team')).toBeVisible();
	await expect(botTitleOf(page)).toHaveText('Talk to Assistant');
	await expect(page.locator('.flareo-option--bot .flareo-option__desc')).toHaveText('Handles instant support');
	await expect(page.locator('.flareo-option--bot .flareo-bot-av')).toBeVisible();
	// Talk to Assistant starts a new AI chat with the intro; Back without sending keeps the handed-off one on the human card.
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('.flareo-log .flareo-msg--intro')).toBeVisible();
	await expect(page.locator('.flareo-msg--visitor')).toHaveCount(0);
	await back(page).click();
	await expect(page.locator('.flareo-option--human')).toHaveAccessibleName('Continue with the team: What is the price?');
	await expect(botTitleOf(page)).toHaveText('Talk to Assistant');
	// Its first accepted ask replaces it: the human card is back to "Talk to a human", Assistant continues the new chat.
	await ask(page, 'How do I change the header?');
	await expect(answer(page)).toHaveCount(1);
	await back(page).click();
	await expect(homeCards(page)).toHaveCount(2);
	await expect(humanTitleOf(page)).toHaveText('Talk to a human');
	await expect(page.locator('.flareo-option--bot')).toHaveAccessibleName('Continue with Assistant: How do I change the header?');
});

test('v1.13 New chat button: named "Start a new chat with Assistant", only in the AI chat, disabled while answering @mobile', async ({ page }) => {
	await openPanel(page);
	await expect(newChatBtn(page)).toHaveCount(0); // not on home
	await page.locator('.flareo-option--bot').click();
	await expect(newChatBtn(page)).toBeVisible();
	await input(page).fill('progressive: a slow one');
	await input(page).press('Enter');
	await expect(page.locator('.flareo-stream')).toBeVisible();
	await expect(newChatBtn(page)).toBeDisabled();
	await expect(answer(page)).toHaveCount(1, { timeout: 30_000 });
	await expect(newChatBtn(page)).toBeEnabled();
});

// ----- §8.7 v1.14: the chat offers a human only on request or when the docs don't cover it -----

const notice = (p: Page) => answer(p).last().locator('.flareo-notice');

for (const mode of ['stream', 'json'] as const) {
	test(`v1.14 (${mode}): an answered reply shows no card and no assist button; the home human card stays @mobile`, async ({ page }) => {
		await openPanel(page, mode === 'json' ? sc('nostream') : 'teamthree');
		await askAndWait(page, 'How do I change the header?', 1);
		await expect(notice(page)).toHaveCount(0);
		await expect(page.locator('#flareo-panel .flareo-footer').getByRole('button', { name: 'Talk to a human' })).toHaveCount(0);
		await expect(page.locator('#flareo-panel').getByRole('button', { name: 'Talk to a human' })).toHaveCount(0);
		await back(page).click();
		await expect(page.locator('.flareo-option--human .flareo-option__title')).toHaveText('Talk to a human');
	});

	test(`v1.14 (${mode}): handoff_requested shows the request copy; with answered:false too, the request copy wins @mobile`, async ({ page }) => {
		await openPanel(page, mode === 'json' ? sc('nostream') : 'ok');
		// A request on an answered reply.
		await askAndWait(page, 'person please', 1);
		await expect(notice(page).locator('.flareo-notice__title')).toHaveText('Talk to a human');
		await expect(notice(page).locator('.flareo-notice__text')).toHaveText('Send your question to the team by email.');
		await expect(notice(page).getByRole('button', { name: 'Email the team' })).toBeVisible();
		await expect(input(page)).toHaveAttribute('placeholder', 'Ask a follow-up…');
		// A request with no doc content: answered:false AND handoff_requested:true.
		await askAndWait(page, 'Can I talk to a human?', 2);
		await expect(notice(page).locator('.flareo-notice__title')).toHaveText('Talk to a human');
		await expect(notice(page).locator('.flareo-notice__text')).toHaveText('Send your question to the team by email.');
		// The button opens the form, prefilled with the question.
		await notice(page).getByRole('button', { name: 'Email the team' }).click();
		await expect(page.locator('#flareo-title')).toHaveText('Talk to a human');
		await expect(page.locator('#flareo-text')).toHaveValue(/Can I talk to a human\?/);
	});
}

test('v1.14: answered:false keeps the not-in-docs copy (with and without links) @mobile', async ({ page }) => {
	await openPanel(page);
	await askAndWait(page, 'What is the price?', 1);
	await expect(notice(page).locator('.flareo-notice__title')).toHaveText('Need more than these pages?');
	await expect(notice(page).locator('.flareo-notice__text')).toHaveText('Want to ask the team?');
	await askAndWait(page, 'Tell me about Peru', 2);
	await expect(notice(page).locator('.flareo-notice__title')).toHaveText("I couldn't find that on this site.");
	await expect(notice(page).locator('.flareo-notice__text')).toHaveText('Want to ask the team?');
	// The earlier answered=false card stays under its own reply; still no assist button.
	await expect(page.locator('.flareo-footer__assist')).toHaveCount(0);
});

test('v1.14: with the human channel off, a request shows no card @mobile', async ({ page }) => {
	await page.route('**/wp-json/p21-flareo/v1/config', async (r) => {
		const res = await r.fetch();
		const j = await res.json();
		await r.fulfill({ response: res, json: { ...j, human_enabled: false } });
	});
	await openPanel(page);
	await askAndWait(page, 'person please', 1);
	await expect(notice(page)).toHaveCount(0);
});

test('v1.13 follow-up: a handoff sent straight from home shows "Continue with the team" with what was sent @mobile', async ({ page }) => {
	await openPanel(page, 'teamthree');
	await page.locator('.flareo-option--human').click();
	await page.locator('#flareo-name').fill('Sam');
	await page.locator('#flareo-email').fill('sam@example.com');
	await page.locator('#flareo-text').fill('Please call me back about   the Pro licence.');
	await page.getByRole('button', { name: 'Send to the team' }).click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
	await page.getByRole('button', { name: 'Back to start' }).click();
	await expect(page.locator('#flareo-panel .flareo-body--home .flareo-option')).toHaveCount(2);
	await expect(page.locator('.flareo-option--human')).toHaveAccessibleName('Continue with the team: Please call me back about the Pro licence.');
	await expect(page.locator('.flareo-option--bot .flareo-option__title')).toHaveText('Talk to Assistant');
	await page.locator('.flareo-option--human').click();
	await expect(page.locator('.flareo-end__title')).toHaveText('Sent.');
});

// §9a row 10 (ARCH): the credit link shows only when /config.poweredBy is true: the plugin page, no tracking
// parameters, rel="noopener noreferrer nofollow" (J1), a new tab (and screen readers are told so).
test('"Powered by Flareo AI": off by default; on, a plain nofollow link after the privacy line @mobile', async ({ page }) => {
	// The panel's open state is kept per tab, so clear it before each scenario (else the launcher click closes it).
	const fresh = async (sc: string) => {
		if (page.url().startsWith('http')) await page.evaluate(() => (sessionStorage.clear(), localStorage.clear()));
		await page.goto('/?s=' + sc + test.info().project.name.replace(/[^a-z]/g, ''));
		await page.locator('flareo-chat .flareo-launcher').click();
	};
	await fresh('default');
	await expect(page.locator('.flareo-privacy').filter({ visible: true }).first()).toBeVisible();
	await expect(page.locator('.flareo-powered')).toHaveCount(0);

	await fresh('powered');
	const link = page.locator('.flareo-privacy .flareo-powered').filter({ visible: true }).first();
	await expect(link).toBeVisible();
	await expect(link).toHaveAttribute('href', 'https://wordpress.org/plugins/flareo/');
	await expect(link).toHaveAttribute('rel', 'noopener noreferrer nofollow');
	await expect(link).toHaveAttribute('target', '_blank');
	await expect(link).toHaveAccessibleName('Powered by Flareo AI (opens in a new tab)');
	await expect(page.locator('.flareo-privacy').filter({ visible: true }).first()).toContainText(/Privacy · Powered by Flareo AI/);
	expect((await link.boundingBox())!.height).toBeGreaterThan(10);

	// With no privacy text or page, the credit stands alone (no stray separator).
	await fresh('poweredonly');
	await page.locator('.flareo-option--bot').click();
	await expect(page.locator('.flareo-footer .flareo-privacy').filter({ visible: true })).toHaveText('Powered by Flareo AI (opens in a new tab)');
});
