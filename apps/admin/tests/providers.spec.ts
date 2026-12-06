// 1.1 (D8, D10, PR 3; D19: Connections → API Providers; D27: Add provider + rows; D28: the budget in the aside). Every
// key and connection lives here: the key by source (wp-config.php, saved here, Connectors), the OpenAI-compatible
// connection, "Used by", Test and Load models. Set-up providers are rows (one open at a time) with their last test;
// "Add provider" offers the rest. Removing a key in use is blocked (409 provider_in_use) or confirmed (confirm_clear).
// Keys never go to /admin/settings. Built admin.js against dev/mock-api.ts.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { choose, valuesOf } from './helpers/select';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=mcp&tab=providers${ query }` );
	await expect( p.getByRole( 'heading', { name: 'API Providers', level: 2 } ) ).toBeVisible();
	await expect( p.locator( '.providers__list .skeleton' ) ).toHaveCount( 0 );
};
/** The open card of a provider (a row's region or a new card). */
const section = ( p: Page, id: string ) => p.locator( `.provider[data-provider="${ id }"]` );
const rowBtn = ( p: Page, id: string ) => p.locator( `#flareo-prow-${ id }` );
/** Opens a set-up provider's row, or adds a new one through "Add provider". */
const card = async ( p: Page, id: string ) => {
	if ( await rowBtn( p, id ).count() ) {
		if ( ( await rowBtn( p, id ).getAttribute( 'aria-expanded' ) ) !== 'true' ) await rowBtn( p, id ).click();
	} else {
		if ( ! ( await p.locator( '#flareo-add-provider' ).count() ) ) await p.getByRole( 'button', { name: 'Add provider' } ).click();
		// The picker goes away once a provider is picked, so pick the option directly (choose() reads the value back).
		await p.locator( '#flareo-add-provider' ).click();
		await p.locator( `[role="listbox"] [role="option"][data-value="${ id }"]` ).click();
	}
	await expect( section( p, id ) ).toBeVisible();
	return section( p, id );
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posts = async ( p: Page, path: string ) => ( await calls( p ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( path ) );
const noOverflow = async ( p: Page ) => expect( await p.evaluate( () => document.documentElement.scrollWidth - window.innerWidth ) ).toBeLessThanOrEqual( 0 );

test( 'D27 empty: one line and "Add provider", no cards; the page loads with no request (preloaded) @mobile', async ( { page } ) => {
	await open( page );
	const empty = page.locator( '.providers__list .empty-state' );
	await expect( empty.getByRole( 'heading', { name: 'No AI provider yet' } ) ).toBeVisible();
	await expect( empty ).toContainText( 'Add one for the AI Chatbot. MCP Server doesn\'t need one: it runs on your own AI app.' );
	await expect( page.locator( '.provider, .prow' ) ).toHaveCount( 0 );
	await page.waitForLoadState( 'networkidle' );
	expect( ( await calls( page ) ).filter( ( c ) => c.path.includes( '/admin/' ) ) ).toEqual( [] );
	await empty.getByRole( 'button', { name: 'Add provider' } ).click();
	await expect( page.locator( '#flareo-add-provider' ) ).toBeFocused();
	expect( await valuesOf( page.locator( '#flareo-add-provider' ) ) ).toEqual( [ 'anthropic', 'openai', 'google', 'compatible' ] );
	await noOverflow( page );
} );

test( 'D27: empty → Add → OpenAI card → Save → "Saved · not tested" → Test → a "Connected" row, focus on it', async ( { page } ) => {
	await open( page );
	const c = await card( page, 'openai' );
	await expect( c.getByRole( 'heading', { name: 'OpenAI', level: 3 } ) ).toBeFocused();
	await expect( c.locator( '.provider__head .badge' ) ).toHaveText( 'Not saved yet' );
	await expect( page.getByRole( 'button', { name: 'Add provider' } ) ).toHaveCount( 0 ); // hidden while a new card is open
	await page.locator( '#flareo-key-openai' ).fill( 'sk-test-1234' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	expect( ( await posts( page, '/admin/providers/openai' ) ).pop()?.data ).toEqual( { key: 'sk-test-1234' } );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [] );
	// Now a row, still open, with the next step.
	await expect( rowBtn( page, 'openai' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( rowBtn( page, 'openai' ).locator( '.badge' ) ).toHaveText( 'Saved · not tested' );
	await expect( section( page, 'openai' ) ).toContainText( 'Saved. Test the connection to finish.' );
	await expect( page.locator( '#flareo-key-openai' ) ).toHaveAttribute( 'placeholder', 'Saved (…1234). Type to replace.' );
	await section( page, 'openai' ).getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( rowBtn( page, 'openai' ) ).toHaveAttribute( 'aria-expanded', 'false' );
	await expect( section( page, 'openai' ) ).toHaveCount( 0 );
	await expect( rowBtn( page, 'openai' ) ).toBeFocused();
	await expect( rowBtn( page, 'openai' ) ).toHaveAccessibleName( 'OpenAI Connected · tested just now' );
	await expect( page.getByText( 'OpenAI is connected.' ) ).toBeVisible();
	// The other providers are still in the Add list; OpenAI isn't.
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	expect( await valuesOf( page.locator( '#flareo-add-provider' ) ) ).toEqual( [ 'anthropic', 'google', 'compatible' ] );
} );

test( 'D27 rows: status badges, key source, "Used by" chips; sorted by name @mobile', async ( { page } ) => {
	await open( page, '&keys=anthropic&tested=ok' );
	await expect( page.locator( '.prow' ) ).toHaveCount( 1 );
	await expect( rowBtn( page, 'anthropic' ) ).toHaveAccessibleName( 'Anthropic (Claude) Connected · tested 5 mins ago' );
	await expect( rowBtn( page, 'anthropic' ).locator( '.prow__meta' ) ).toHaveText( 'Used by:AI Chatbot' );
	await expect( rowBtn( page, 'anthropic' ) ).toHaveAttribute( 'aria-expanded', 'false' );
	await open( page, '&keys=constant&tested=ok' );
	await expect( rowBtn( page, 'google' ).locator( '.badge' ) ).toHaveText( 'Connected · tested 2 days ago' );
	await expect( rowBtn( page, 'google' ).locator( '.prow__meta' ) ).toContainText( 'from wp-config.php' );
	await expect( rowBtn( page, 'google' ).locator( '.prow__meta' ) ).toContainText( 'Not used yet' );
	await open( page, '&keys=connectors&tested=fail' );
	await expect( rowBtn( page, 'anthropic' ).locator( '.badge' ) ).toHaveText( 'Test failed' );
	await expect( rowBtn( page, 'anthropic' ).locator( '.badge' ) ).toHaveClass( /badge--danger/ );
	await expect( rowBtn( page, 'anthropic' ).locator( '.prow__meta' ) ).toContainText( 'from Connectors' );
	await open( page, '&keys=all' );
	await expect( page.locator( '.prow__title' ) ).toHaveText( [ /^Anthropic \(Claude\)/, /^Google \(Gemini\)/, /^OpenAI/ ] );
	await expect( page.locator( '.prow .badge' ) ).toHaveText( [ 'Saved · not tested', 'Saved · not tested', 'Saved · not tested' ] );
	await noOverflow( page );
} );

test( 'D27: one open at a time; unsaved edits ask "Discard changes?" first (Keep editing is the default)', async ( { page } ) => {
	await open( page, '&keys=all' );
	await rowBtn( page, 'anthropic' ).click();
	await expect( rowBtn( page, 'anthropic' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( page.getByRole( 'region', { name: /Anthropic/ } ) ).toBeVisible();
	await rowBtn( page, 'google' ).click(); // no edits: it just switches
	await expect( rowBtn( page, 'anthropic' ) ).toHaveAttribute( 'aria-expanded', 'false' );
	await expect( rowBtn( page, 'google' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( page.locator( '.prow__region' ) ).toHaveCount( 1 );
	await page.locator( '#flareo-key-google' ).fill( 'AIza-unsaved' );
	await rowBtn( page, 'openai' ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Discard changes?' } );
	await expect( dialog ).toContainText( 'Your changes to Google (Gemini) aren\'t saved.' );
	await expect( dialog.getByRole( 'button', { name: 'Keep editing' } ) ).toBeFocused();
	await dialog.getByRole( 'button', { name: 'Keep editing' } ).click();
	await expect( page.locator( '#flareo-key-google' ) ).toHaveValue( 'AIza-unsaved' );
	await expect( rowBtn( page, 'openai' ) ).toHaveAttribute( 'aria-expanded', 'false' );
	await rowBtn( page, 'openai' ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Discard' } ).click();
	await expect( rowBtn( page, 'openai' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( section( page, 'google' ) ).toHaveCount( 0 );
	expect( await posts( page, '/admin/providers/google' ) ).toEqual( [] );
	// Closing its own row with edits asks too.
	await page.locator( '#flareo-key-openai' ).fill( 'sk-unsaved' );
	await rowBtn( page, 'openai' ).click();
	await expect( page.getByRole( 'dialog', { name: 'Discard changes?' } ) ).toBeVisible();
} );

test( 'D27 deep links: &provider= opens that row; &add=1 opens the Add picker', async ( { page } ) => {
	await open( page, '&keys=all&provider=google' );
	await expect( rowBtn( page, 'google' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( rowBtn( page, 'anthropic' ) ).toHaveAttribute( 'aria-expanded', 'false' );
	await open( page, '&keys=anthropic&add=1' );
	await expect( page.locator( '#flareo-add-provider' ) ).toBeVisible();
	await expect( page.locator( '.prow__region' ) ).toHaveCount( 0 );
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( page.getByRole( 'button', { name: 'Add provider' } ) ).toBeFocused();
} );

test( 'D27 new card: Cancel with nothing typed goes back to the picker; with a key typed it asks first', async ( { page } ) => {
	await open( page );
	let c = await card( page, 'google' );
	await c.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( section( page, 'google' ) ).toHaveCount( 0 );
	await expect( page.locator( '#flareo-add-provider' ) ).toBeFocused();
	c = await card( page, 'google' );
	await page.locator( '#flareo-key-google' ).fill( 'AIza-typed' );
	await c.getByRole( 'button', { name: 'Cancel' } ).click();
	await page.getByRole( 'dialog', { name: 'Discard changes?' } ).getByRole( 'button', { name: 'Discard' } ).click();
	await expect( section( page, 'google' ) ).toHaveCount( 0 );
	expect( await posts( page, '/admin/providers/google' ) ).toEqual( [] );
} );

test( 'Test connection: no key, and a refusal from the provider (the row stays open, "Test failed")', async ( { page } ) => {
	await open( page );
	const c = await card( page, 'openai' );
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.getByText( 'There is no API key for this provider yet.' ) ).toBeVisible();
	await open( page, '&keys=connectors&test=fail' );
	const a = await card( page, 'anthropic' );
	await a.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( a.getByText( 'The provider refused: status_401 Invalid API key.' ) ).toBeVisible();
	await expect( rowBtn( page, 'anthropic' ) ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( rowBtn( page, 'anthropic' ).locator( '.badge' ) ).toHaveText( 'Test failed' );
} );

test( 'a save error is shown in the provider\'s card, and the typed key stays for a retry', async ( { page } ) => {
	await open( page, '&save=fail' );
	const c = await card( page, 'openai' );
	await page.locator( '#flareo-key-openai' ).fill( 'nope' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	await expect( c.getByRole( 'alert' ) ).toHaveText( 'That does not look like an API key.' );
	await expect( page.locator( '#flareo-key-openai' ) ).toHaveValue( 'nope' );
} );

test( 'key from Connectors: shown with its last 4, the field is an optional override @mobile', async ( { page } ) => {
	await open( page, '&keys=connectors' );
	const a = await card( page, 'anthropic' );
	await expect( a.locator( '[data-key-source="connectors"]' ) ).toContainText( 'Using the key from WordPress Connectors (…9f3a). Flareo does not store it.' );
	await expect( page.locator( '#flareo-key-anthropic' ) ).toHaveAttribute( 'placeholder', 'Paste a key to use instead' );
	await expect( a.getByRole( 'button', { name: 'Remove saved key' } ) ).toHaveCount( 0 );
} );

test( 'D27: a key from wp-config.php is a row; open, it names the constant, with no field and no Remove', async ( { page } ) => {
	await open( page, '&keys=constant' );
	await expect( rowBtn( page, 'google' ) ).toBeVisible();
	const g = await card( page, 'google' );
	await expect( g.getByText( 'Set by P21_FLAREO_GOOGLE_KEY (…77c1). It wins over any other key.' ) ).toBeVisible();
	await expect( page.locator( '#flareo-key-google' ) ).toHaveCount( 0 );
	await expect( g.getByRole( 'button', { name: 'Remove saved key' } ) ).toHaveCount( 0 );
} );

test( '"Used by" in the open card names the chatbot and its model, linked to where it picks its provider', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	const used = ( await card( page, 'anthropic' ) ).locator( '.used-by__item' );
	await expect( used ).toHaveText( [ 'AI Chatbot · answers · claude-haiku-5-5' ] );
	await expect( used.getByRole( 'link', { name: 'AI Chatbot' } ) ).toHaveAttribute( 'href', /admin\.php\?page=flareo-chatbot#agent$/ );
} );

test( 'removing a key the chatbot (on) uses is blocked, with a link to change it there; nothing is sent', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	const a = await card( page, 'anthropic' );
	await a.getByRole( 'button', { name: 'Remove saved key' } ).click();
	const note = a.locator( '.notice', { hasText: 'can\'t be removed' } );
	await expect( note ).toBeVisible();
	await expect( note.getByRole( 'link', { name: 'AI Chatbot' } ) ).toHaveAttribute( 'href', /page=flareo-chatbot#agent$/ );
	expect( await posts( page, '/admin/providers/anthropic' ) ).toEqual( [] );
	await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
} );

test( 'removing a key only a turned-off chatbot uses: a dialog names it; the row goes and it is back in Add @mobile', async ( { page } ) => {
	await open( page, '&keys=anthropic&chatbot=off' );
	const a = await card( page, 'anthropic' );
	const off = a.locator( '.used-by__item--off' );
	await expect( off ).toContainText( 'AI Chatbot' );
	await expect( off.getByRole( 'link' ) ).toHaveCount( 0 );
	await expect( off.locator( '.badge' ) ).toHaveText( 'turned off' );
	await a.getByRole( 'button', { name: 'Remove saved key' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Remove the saved Anthropic (Claude) key?' } );
	await expect( dialog ).toContainText( 'Their provider choice will be cleared' );
	await expect( dialog ).toContainText( 'AI Chatbot · answers' );
	await dialog.getByRole( 'button', { name: 'Remove key' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	expect( ( await posts( page, '/admin/providers/anthropic' ) ).pop()?.data ).toEqual( { key: '', confirm: true } );
	await expect( page.locator( '.prow' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'heading', { name: 'No AI provider yet' } ) ).toBeVisible();
} );

test( 'removing an unused key asks first; Cancel sends nothing', async ( { page } ) => {
	await open( page, '&keys=compat-saved&provider=mock' );
	const c = await card( page, 'compatible' );
	await c.getByRole( 'button', { name: 'Remove saved key' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).not.toContainText( 'cleared' );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	expect( await posts( page, '/admin/providers/compatible' ) ).toEqual( [] );
	await c.getByRole( 'button', { name: 'Remove saved key' } ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Remove key' } ).click();
	expect( ( await posts( page, '/admin/providers/compatible' ) ).pop()?.data ).toEqual( { key: '', confirm: false } );
} );

test( 'OpenAI-compatible: a preset fills the base URL; the connection and key save together; Load models', async ( { page } ) => {
	await open( page );
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await page.locator( '#flareo-add-provider' ).click();
	await expect( page.getByRole( 'option', { name: /OpenAI-compatible/ } ) ).toContainText( 'OpenRouter, Azure, Ollama and others' );
	await page.keyboard.press( 'Escape' );
	const c = await card( page, 'compatible' );
	const presets = await valuesOf( page.locator( '#flareo-preset' ) );
	expect( presets ).toEqual( [ 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ] );
	await expect( c.getByRole( 'button', { name: 'Load models' } ) ).toBeDisabled(); // no saved address
	await choose( page.locator( '#flareo-preset' ), 'mistral' );
	await expect( page.locator( '#flareo-base-url' ) ).toHaveValue( 'https://api.mistral.ai/v1' );
	await page.locator( '#flareo-key-compatible' ).fill( 'mk-abcd' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	expect( ( await posts( page, '/admin/providers/compatible' ) ).pop()?.data ).toEqual( { key: 'mk-abcd', preset: 'mistral', base_url: 'https://api.mistral.ai/v1', api_version: '', deployment: '' } );
	await expect( rowBtn( page, 'compatible' ) ).toHaveAccessibleName( 'OpenAI-compatible · Mistral Saved · not tested' );
	await expect( section( page, 'compatible' ).getByText( 'Load models to test' ) ).toBeVisible();
	await section( page, 'compatible' ).getByRole( 'button', { name: 'Load models' } ).click();
	await expect( section( page, 'compatible' ).getByText( '2 models loaded. Each feature picks its own.' ) ).toBeVisible();
} );

test( 'OpenAI-compatible, used by no feature: Test asks for a model, then tests with the one picked (D8)', async ( { page } ) => {
	await open( page );
	let c = await card( page, 'compatible' );
	// No base URL yet: only then does Test ask for it.
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.locator( '.provider__result' ) ).toHaveText( 'Fill in the base URL first.' );

	await choose( page.locator( '#flareo-preset' ), 'openrouter' );
	await page.locator( '#flareo-key-compatible' ).fill( 'or-test-not-real' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	await expect( rowBtn( page, 'compatible' ).locator( '.prow__meta' ) ).toHaveText( 'Not used yet' );
	c = section( page, 'compatible' );
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.locator( '.provider__result' ) ).toHaveText( 'Load models, then pick one to test with.' );
	await expect( c.locator( '.provider__result' ) ).not.toContainText( 'base URL' );

	await c.getByRole( 'button', { name: 'Load models' } ).click();
	const pick = c.locator( '#flareo-test-model' );
	await expect( pick ).toHaveAttribute( 'data-value', 'mistral-large-latest' ); // the first listed
	await choose( pick, 'mistral-small-latest' );
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.getByText( 'OpenAI-compatible is connected.' ) ).toBeVisible();
	await expect( rowBtn( page, 'compatible' ).locator( '.badge' ) ).toHaveText( 'Connected · tested just now' );
	expect( ( await posts( page, '/admin/providers/compatible/test' ) ).map( ( x ) => x.data ) ).toEqual( [ undefined, undefined, { model: 'mistral-small-latest' } ] );
} );

test( 'built-in providers test their default model while no feature uses them; each closes to "Connected"', async ( { page } ) => {
	await open( page, '&keys=all' );
	for ( const id of [ 'anthropic', 'openai', 'google' ] ) {
		const s = await card( page, id );
		await expect( s.locator( '#flareo-test-model' ) ).toHaveCount( 0 );
		await s.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect( rowBtn( page, id ) ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( rowBtn( page, id ).locator( '.badge' ) ).toHaveText( 'Connected · tested just now' );
	}
	expect( ( await posts( page, '/test' ) ).map( ( x ) => x.data ) ).toEqual( [ undefined, undefined, undefined ] );
} );

test( 'OpenAI-compatible: Azure asks for the deployment and API version; Ollama needs no key; http only for this machine', async ( { page } ) => {
	await open( page );
	const c = await card( page, 'compatible' );
	await choose( page.locator( '#flareo-preset' ), 'azure' );
	await expect( page.locator( '#flareo-base-url' ) ).toHaveValue( '' );
	await expect( page.locator( '#flareo-deployment' ) ).toBeVisible();
	await expect( page.locator( '#flareo-api-version' ) ).toHaveAttribute( 'placeholder', '2024-10-21' );
	await expect( c.getByRole( 'button', { name: 'Load models' } ) ).toHaveCount( 0 );
	await choose( page.locator( '#flareo-preset' ), 'ollama' );
	await expect( page.getByText( 'This service runs on your own server and needs no key.' ) ).toBeVisible();
	await expect( page.locator( '#flareo-key-compatible' ) ).toBeVisible(); // still possible, optional
	await choose( page.locator( '#flareo-preset' ), 'custom' );
	await expect( page.getByText( 'This service runs on your own server and needs no key.' ) ).toHaveCount( 0 );
	await page.locator( '#flareo-base-url' ).fill( 'http://example.com/v1' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	await expect( c.getByText( 'The base URL must be https' ) ).toBeVisible();
} );

test( 'a saved row: Discard goes back to what is saved', async ( { page } ) => {
	await open( page, '&keys=compat-saved' );
	const c = await card( page, 'compatible' );
	await page.locator( '#flareo-base-url' ).fill( 'https://example.com/v1' );
	await c.getByRole( 'button', { name: 'Discard' } ).click();
	await expect( page.locator( '#flareo-base-url' ) ).toHaveValue( 'https://api.mistral.ai/v1' );
} );

// D13 (audit M1): the compatible key from wp-config goes to the saved base URL's host. A saved key is cleared when the
// base URL's host changes, so the page says so before Save.
test( 'OpenAI-compatible key from wp-config: unlocked warns with the host; locked names it @mobile', async ( { page } ) => {
	await open( page, '&keys=compat-unpinned' );
	await card( page, 'compatible' );
	const warn = page.locator( '.notice', { hasText: 'P21_FLAREO_COMPATIBLE_HOST' } );
	await expect( warn ).toHaveText( 'This key goes to api.mistral.ai, the base URL saved here, and would follow it if the address changed. Define P21_FLAREO_COMPATIBLE_HOST in wp-config.php to lock the key to that host.' );
	await expect( warn ).toHaveClass( /notice--warning/ );
	await open( page, '&keys=compat-pinned' );
	await card( page, 'compatible' );
	await expect( page.locator( '.notice', { hasText: 'P21_FLAREO_COMPATIBLE_HOST' } ) ).toHaveCount( 0 );
	await expect( page.getByText( 'Sent only to api.mistral.ai, as P21_FLAREO_COMPATIBLE_HOST requires.' ) ).toBeVisible();
} );

test( 'OpenAI-compatible saved key: a new host says the key will be removed', async ( { page } ) => {
	await open( page, '&keys=compat-saved' );
	await card( page, 'compatible' );
	await expect( page.getByText( /Or define P21_FLAREO_COMPATIBLE_KEY in wp-config\.php, and P21_FLAREO_COMPATIBLE_HOST/ ) ).toBeVisible();
	const note = page.locator( '.notice', { hasText: 'removes the saved key' } );
	await expect( note ).toHaveCount( 0 );
	const url = page.locator( '#flareo-base-url' );
	await url.fill( 'https://api.mistral.ai/v2' ); // same host: the key stays
	await expect( note ).toHaveCount( 0 );
	await url.fill( 'https://openrouter.ai/api/v1' );
	await expect( note ).toBeVisible();
	await page.locator( '#flareo-key-compatible' ).fill( 'sk-or-new' );
	await expect( note ).toHaveCount( 0 );
} );

test( 'D27 axe: empty, rows with one open, and the Add picker', async ( { page } ) => {
	const axe = async () => ( await new AxeBuilder( { page } ).include( '.columns' ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa' ] ).analyze() ).violations;
	await open( page );
	expect( await axe() ).toEqual( [] );
	await open( page, '&keys=all&tested=ok&provider=openai' );
	await expect( page.locator( '.prow__region' ) ).toBeVisible();
	expect( await axe() ).toEqual( [] );
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	expect( await axe() ).toEqual( [] );
} );

// D28 (owner; DSGN design/budget-aside): the monthly budget is a card in the aside with its own Save; no page-level save.
test( 'D28 1280: the budget card is right of the providers, tops aligned; 960: below them; no sideways scroll', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await open( page, '&keys=all' );
	const main = ( await page.locator( '.columns__main' ).boundingBox() )!;
	const budget = page.locator( '.budget' );
	let b = ( await budget.boundingBox() )!;
	expect( b.x ).toBeGreaterThan( main.x + main.width );
	expect( Math.abs( b.y - main.y ) ).toBeLessThanOrEqual( 2 );
	expect( Math.round( b.width ) ).toBe( 300 );
	await noOverflow( page );
	await page.setViewportSize( { width: 960, height: 900 } );
	b = ( await budget.boundingBox() )!;
	const list = ( await page.locator( '.providers__list' ).boundingBox() )!;
	expect( b.y ).toBeGreaterThanOrEqual( list.y + list.height );
	expect( Math.abs( b.width - list.width ) ).toBeLessThanOrEqual( 1 );
	await noOverflow( page );
	// The aside: the budget first, then "Made by AnalogWP".
	await expect( page.locator( '.columns__aside > section h3' ).first() ).toHaveText( 'Monthly budget' );
} );

test( 'D28: the budget saves only itself to /admin/plugin (Core), with its own Save; no page-level "Save changes" @mobile', async ( { page } ) => {
	await open( page, '&usage=budget' );
	const meter = page.locator( '#flareo-budget-state' );
	await expect( meter ).toHaveClass( /progress--warning/ );
	await expect( meter.getByRole( 'progressbar' ) ).toHaveAttribute( 'aria-valuenow', '92' );
	await expect( page.locator( '#flareo-budget' ) ).toHaveAccessibleName( 'Budget' );
	const save = page.locator( '.budget' ).getByRole( 'button', { name: 'Save' } );
	await expect( save ).toBeDisabled();
	await page.locator( '#flareo-budget' ).fill( '20' );
	await expect( meter ).not.toHaveClass( /progress--warning/ );
	await expect( page.getByRole( 'button', { name: 'Save changes' } ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'checkbox', { name: /Delete all Flareo AI data/ } ) ).toHaveCount( 0 );
	await save.scrollIntoViewIfNeeded();
	await save.click();
	expect( ( await posts( page, '/admin/plugin' ) ).pop()?.data ).toEqual( { budget_month_usd: 20 } );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [] );
	await expect( save ).toBeDisabled();
} );

test( 'the budget card that fails to load shows the reason and "Try again"; the providers still work', async ( { page } ) => {
	await open( page, '&plugin=fail&preload=0' );
	await expect( page.getByRole( 'heading', { name: 'No AI provider yet' } ) ).toBeVisible();
	const alert = page.getByRole( 'alert' ).filter( { hasText: 'critical error' } );
	await expect( alert.getByRole( 'button', { name: 'Try again' } ) ).toBeVisible();
} );

test( 'the chatbot\'s settings no longer have the delete-on-uninstall switch', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( page.locator( '.plugin__body' ) ).toBeVisible();
	await expect( page.getByText( 'Delete chats and settings' ) ).toHaveCount( 0 );
} );
