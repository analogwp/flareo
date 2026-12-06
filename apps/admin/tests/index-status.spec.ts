// Stage 1 A7: the knowledge index (rest-v1 §3.1–3.2) on the Knowledge screen and in Settings → Chatbot → Knowledge:
// the retrieval mode (whole site / hybrid / keyword) and why, embedding progress while a rebuild runs (polled), and
// Rebuild now. Built admin.js against dev/mock-api.ts (each status GET moves a running rebuild on by a quarter).
import { expect, test, type Page } from '@playwright/test';
import { choose, valuesOf } from './helpers/select';

/** The save bar is sticky at the bottom: bring it into view first (Chromium on a phone otherwise hits the content under it). */
const save = async ( p: Page ) => {
	const b = p.getByRole( 'button', { name: 'Save changes' } );
	await b.scrollIntoViewIfNeeded();
	await b.click();
};

const card = ( p: Page ) => p.locator( 'section', { has: p.getByRole( 'heading', { name: 'Search index' } ) } );
const knowledge = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=knowledge${ query }` );
	await expect( card( p ) ).toBeVisible();
};

test( 'Knowledge screen: hybrid, why, and the facts @mobile', async ( { page } ) => {
	await knowledge( page );
	const c = card( page );
	await expect( c.locator( '.badge' ).first() ).toHaveText( 'Hybrid search' );
	await expect( c ).toContainText( 'too large for one prompt' );
	await expect( c ).toContainText( 'text-embedding-3-small' );
	await expect( c.locator( '.facts' ) ).toContainText( '1,840' );
	await expect( c.locator( '.facts' ) ).toContainText( 'text-embedding-3-small, 512 dimensions' );
	await expect( c.locator( '.facts' ) ).toContainText( '105,229 of 90,000 tokens' );
	await expect( c.getByRole( 'progressbar' ) ).toHaveCount( 0 ); // nothing running
} );

for ( const [ scenario, badge, why ] of [
	[ 'whole', 'Whole site', 'All your content fits in one prompt (41,000 of 90,000 tokens)' ],
	[ 'keyword', 'Keyword search', 'has no embeddings API, so search is keyword-only' ],
	[ 'empty', 'Nothing indexed', 'Nothing to answer from yet.' ],
] as const ) {
	test( `mode ${ scenario }: "${ badge }" and why`, async ( { page } ) => {
		await knowledge( page, `&index=${ scenario }` );
		await expect( card( page ).locator( '.badge' ).first() ).toHaveText( badge );
		await expect( card( page ) ).toContainText( why );
	} );
}

test( 'a running build shows progress and is polled until hybrid', async ( { page } ) => {
	await knowledge( page, '&index=building' );
	const bar = card( page ).getByRole( 'progressbar' );
	await expect( bar ).toBeVisible();
	await expect( card( page ).getByText( 'Rebuilding' ) ).toBeVisible();
	await expect( card( page ).getByRole( 'button', { name: 'Rebuild now' } ) ).toBeDisabled();
	await expect( bar ).toHaveAttribute( 'aria-valuemax', '1840' );
	// The first GET already moved it on (460 → 920); then every 3 s.
	await expect( card( page ).locator( '.badge' ).first() ).toHaveText( 'Hybrid search', { timeout: 15_000 } );
	await expect( bar ).toHaveCount( 0 );
	await expect( card( page ).getByRole( 'button', { name: 'Rebuild now' } ) ).toBeEnabled();
} );

test( 'Rebuild now starts a build, the screen follows it to the end', async ( { page } ) => {
	await knowledge( page );
	await card( page ).getByRole( 'button', { name: 'Rebuild now' } ).click();
	await expect( card( page ).getByRole( 'progressbar' ) ).toBeVisible();
	await expect( card( page ) ).toContainText( 'Runs in the background. You can leave this page.' );
	await expect( card( page ).getByRole( 'progressbar' ) ).toHaveCount( 0, { timeout: 20_000 } );
	await expect( card( page ).locator( '.badge' ).first() ).toHaveText( 'Hybrid search' );
	const posts = ( await page.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string }[] ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/index/rebuild' ) );
	expect( posts ).toHaveLength( 1 );
} );

test( 'an embedding error is shown, search stays keyword-only, no polling', async ( { page } ) => {
	await knowledge( page, '&index=error' );
	await expect( card( page ) ).toContainText( 'Embedding stopped: OpenAI answered 429' );
	await expect( card( page ).locator( '.progress--danger' ) ).toBeVisible();
	await expect( card( page ).getByRole( 'button', { name: 'Rebuild now' } ) ).toBeEnabled();
} );

test( 'Settings → Chatbot: the short status, Search and Embeddings save', async ( { page } ) => {
	await page.goto( '/?screen=settings&keys=all&provider=anthropic&index=keyword#agent' ); // D30: only set-up providers that embed are offered
	const status = page.locator( '.index-status' );
	await expect( status.locator( '.badge' ).first() ).toHaveText( 'Keyword search' );
	await expect( status ).toContainText( 'Anthropic has no embeddings API' );
	await expect( status.locator( '.facts' ) ).toHaveCount( 0 ); // compact
	await expect( page.locator( '.plugin__body' ).getByRole( 'link', { name: 'Knowledge' } ).first() ).toHaveAttribute( 'href', /admin\.php\?page=flareo-chatbot&tab=knowledge$/ );
	await choose( page.locator( '#flareo-retrieval' ), 'whole' );
	await choose( page.locator( '#flareo-embed' ), 'openai' );
	await save( page );
	const sent = ( await page.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/settings' ) ).pop()?.data;
	expect( sent ).toMatchObject( { retrieval: 'whole', embed_provider: 'openai' } );
} );

// D30: Embeddings lists only set-up providers that can embed, by name (a Custom entry by its name).
test( 'D30: Embeddings offers the set-up providers that embed, by name', async ( { page } ) => {
	await page.goto( '/?screen=settings&keys=compat-saved#agent' );
	expect( await valuesOf( page.locator( '#flareo-embed' ) ) ).toEqual( [ '', 'custom-1', 'none' ] );
	await page.locator( '#flareo-embed' ).click();
	await expect( page.getByRole( 'option', { name: 'Company server' } ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await page.goto( '/?screen=settings&keys=openrouter#agent' ); // OpenRouter embeds (models.json), so it is offered
	expect( await valuesOf( page.locator( '#flareo-embed' ) ) ).toEqual( [ '', 'openrouter', 'none' ] );
} );

// D30 (ARCH): a non-native provider building the index needs an embedding model, saved as embed_models[id]. The
// service's list offers only its embedding models; any other id can be typed. Natives show no such field.
test( 'D30: Embedding model for a non-native index provider @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&keys=compat-saved&models=embed#agent' ); // chat: custom-1, Embeddings: same
	const pick = page.locator( '#flareo-embed-model' );
	await expect( pick ).toBeVisible();
	expect( await valuesOf( pick ) ).toEqual( [ 'mistral-embed' ] );
	await pick.click();
	await page.locator( '.select__search' ).fill( 'my-embed-v2' );
	await page.keyboard.press( 'Enter' );
	await expect( pick ).toHaveAttribute( 'data-value', 'my-embed-v2' );
	await save( page );
	const sent = ( await page.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/settings' ) ).pop()?.data;
	expect( sent ).toMatchObject( { embed_models: { 'custom-1': 'my-embed-v2' } } );
	// "None" and a native provider: no field.
	await choose( page.locator( '#flareo-embed' ), 'none' );
	await expect( pick ).toHaveCount( 0 );
	await page.goto( '/?screen=settings&keys=all&provider=openai#agent' );
	await expect( page.locator( '#flareo-embed' ) ).toBeVisible();
	await expect( pick ).toHaveCount( 0 );
} );

test( 'Knowledge entry title says it is shown to visitors when cited', async ( { page } ) => {
	await page.goto( '/?screen=knowledge' );
	await page.getByRole( 'button', { name: 'Add entry' } ).first().click();
	const title = page.getByRole( 'dialog' ).getByLabel( 'Title' );
	await expect( title ).toHaveAccessibleDescription( /Shown to visitors when cited\./ );
} );

// D6 (ARCH; WPD #30): whole mode can't be forced above auto's tested limit. The option is greyed out and says why
// (SMM 06-stage1-strings.md §2); the Knowledge card gives the same reason for the fallback.
test( 'D6: "Always the whole site" is greyed out over the limit, with the reason @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&index=toolarge#agent' );
	const select = page.locator( '#flareo-retrieval' );
	await expect( select ).toBeVisible();
	await select.click();
	const whole = page.locator( '[role="listbox"] [role="option"][data-value="whole"]' );
	await expect( whole ).toHaveAttribute( 'aria-disabled', 'true' );
	await expect( whole ).toHaveText( 'Always the whole site (too large)' );
	await whole.click( { force: true } ); // can't be chosen: the list stays open
	await expect( whole ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await expect( whole ).toHaveCount( 0 );
	const why = 'Your content is too large to send whole (about 128,400 tokens; the limit is 40,000), so each question gets the best-matching sections.';
	await expect( page.locator( '#flareo-whole-why' ) ).toHaveText( why );
	await expect( select ).toHaveAttribute( 'aria-describedby', 'flareo-whole-why' );
	// Another choice saves; the server would refuse whole (400 invalid_setting on retrieval).
	await choose( select, 'auto' );
	await save( page );
	const sent = ( await page.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/settings' ) ).pop()?.data;
	expect( sent.retrieval ).toBe( 'auto' );

	await knowledge( page, '&index=toolarge' );
	await expect( card( page ).locator( '.index-status__why' ) ).toHaveText( why );
} );

test( 'D6: under the limit (or an older server without whole_allowed) the option is available', async ( { page } ) => {
	await page.goto( '/?screen=settings#agent' );
	await page.locator( '#flareo-retrieval' ).click();
	await expect( page.locator( '[role="listbox"] [role="option"][data-value="whole"]' ) ).not.toHaveAttribute( 'aria-disabled', 'true' );
	await page.keyboard.press( 'Escape' );
	await expect( page.locator( '#flareo-whole-why' ) ).toHaveCount( 0 );
	await expect( page.locator( '#flareo-retrieval' ) ).not.toHaveAttribute( 'aria-describedby', /.+/ );
} );

// D11 (ARCH; WPD #31): Active entries over half the context budget are left out of the prompt. The Knowledge screen
// says how many (singular and plural) and lists them, each opening its edit drawer (SMM 06-stage1-strings.md §3).
test( 'D11: the left-out warning counts the entries and lists them as links to their drawers @mobile', async ( { page } ) => {
	await knowledge( page, '&index=leftout' );
	const warn = page.locator( '.notice', { hasText: 'left out because' } );
	await expect( warn.locator( 'p' ).first() ).toHaveText( "2 entries are left out because your knowledge base is over its size limit, so the bot can't use them. Shorten entries or move some to Draft." );
	const list = warn.getByRole( 'list', { name: 'Left out: over the size limit' } );
	await expect( list.getByRole( 'link' ) ).toHaveText( [ 'Pricing and licences', 'Refund policy' ] );
	await expect( list.getByRole( 'link' ).first() ).toHaveAttribute( 'href', /admin\.php\?page=flareo-chatbot&tab=knowledge&edit=1$/ );
	// Above the general provider warning, inside the Knowledge card.
	expect( await warn.evaluate( ( n ) => !! n.closest( '.card' ) ) ).toBe( true );
	await list.getByRole( 'link', { name: 'Refund policy' } ).click();
	await expect( page.getByRole( 'dialog' ) ).toBeVisible();
	await expect( page.getByRole( 'dialog' ).locator( 'input' ).first() ).toHaveValue( 'Refund policy' );
} );

test( 'D11: one entry uses the singular; none shows no warning', async ( { page } ) => {
	await knowledge( page, '&index=leftone' );
	await expect( page.locator( '.notice', { hasText: 'left out because' } ).locator( 'p' ).first() ).toHaveText( "1 entry is left out because your knowledge base is over its size limit, so the bot can't use it. Shorten entries or move some to Draft." );
	await knowledge( page );
	await expect( page.locator( '.notice', { hasText: 'left out because' } ) ).toHaveCount( 0 );
} );
