// 1.1 (D8, D10, PR 3; D19: Connections → API Providers): the provider keys (Core) holds every key and connection: the key by source (wp-config.php,
// saved here, Connectors), the OpenAI-compatible connection, "Used by", Test and Load models. Removing a key in use is
// blocked (409 provider_in_use) or confirmed (confirm_clear). Below: the monthly budget (/admin/plugin); Plugin data moved to Settings (D15).
// Keys never go to /admin/settings. Built admin.js against dev/mock-api.ts.
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=mcp&tab=providers${ query }` );
	await expect( p.getByRole( 'heading', { name: 'API Providers', level: 3 } ) ).toBeVisible();
};
const section = ( p: Page, id: string ) => p.locator( `[data-provider="${ id }"]` );
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posts = async ( p: Page, path: string ) => ( await calls( p ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( path ) );

test( 'one section per provider, each with its status; the page loads with no request (preloaded) @mobile', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	await expect( page.locator( '[data-provider]' ) ).toHaveCount( 4 );
	await expect( page.locator( '[data-provider] h3' ) ).toHaveText( [ 'Anthropic (Claude)', 'OpenAI', 'Google (Gemini)', 'OpenAI-compatible' ] );
	await expect( section( page, 'anthropic' ).locator( '.badge' ).first() ).toHaveText( 'Set up' );
	await expect( section( page, 'openai' ).locator( '.badge' ).first() ).toHaveText( 'Not set up' );
	await page.waitForLoadState( 'networkidle' );
	expect( ( await calls( page ) ).filter( ( c ) => c.path.includes( '/admin/' ) ) ).toEqual( [] );
	// No page tabs here: this is not the AI Chatbot page.
	await expect( page.getByRole( 'navigation', { name: 'AI Chatbot' } ) ).toHaveCount( 0 );
	const [ sw, w ] = await page.evaluate( () => [ document.documentElement.scrollWidth, window.innerWidth ] );
	expect( sw ).toBeLessThanOrEqual( w );
} );

test( 'Google: a key saves to /admin/providers/google only, is never shown again, then Test connection', async ( { page } ) => {
	await open( page );
	const g = section( page, 'google' );
	const save = g.getByRole( 'button', { name: 'Save' } );
	await expect( save ).toBeDisabled();
	await expect( g.getByText( 'Or define P21_FLAREO_GOOGLE_KEY in wp-config.php.' ) ).toBeVisible();
	await page.locator( '#flareo-key-google' ).fill( 'AIzaTEST-1234' );
	await expect( g.getByRole( 'button', { name: 'Test connection' } ) ).toBeDisabled(); // unsaved
	await expect( g.getByText( 'Save your changes first.' ) ).toBeVisible();
	await save.click();
	expect( ( await posts( page, '/admin/providers/google' ) ).pop()?.data ).toEqual( { key: 'AIzaTEST-1234' } );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [] );
	await expect( page.locator( '#flareo-key-google' ) ).toHaveAttribute( 'placeholder', 'Saved (…1234). Type to replace.' );
	await expect( page.locator( '#flareo-key-google' ) ).toHaveValue( '' );
	await expect( g.locator( '.badge' ).first() ).toHaveText( 'Set up' );
	await expect( page.getByText( 'Google (Gemini) saved.' ) ).toBeVisible();
	await g.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( g.getByText( 'Connected. The provider answered in 640 ms.' ) ).toBeVisible();
} );

test( 'Test connection: no key, and a refusal from the provider', async ( { page } ) => {
	await open( page );
	await section( page, 'openai' ).getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( section( page, 'openai' ).getByText( 'There is no API key for this provider yet.' ) ).toBeVisible();
	await open( page, '&keys=connectors&test=fail' );
	await section( page, 'anthropic' ).getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.getByText( 'The provider refused: status_401 Invalid API key.' ) ).toBeVisible();
} );

test( 'a save error is shown in the provider\'s section, and the typed key stays for a retry', async ( { page } ) => {
	await open( page, '&save=fail' );
	await page.locator( '#flareo-key-openai' ).fill( 'nope' );
	await section( page, 'openai' ).getByRole( 'button', { name: 'Save' } ).click();
	await expect( section( page, 'openai' ).getByRole( 'alert' ) ).toHaveText( 'That does not look like an API key.' );
	await expect( page.locator( '#flareo-key-openai' ) ).toHaveValue( 'nope' );
} );

test( 'key from Connectors: shown with its last 4, the field is an optional override @mobile', async ( { page } ) => {
	await open( page, '&keys=connectors' );
	await expect( section( page, 'anthropic' ).locator( '[data-key-source="connectors"]' ) ).toContainText( 'Using the key from WordPress Connectors (…9f3a). Flareo does not store it.' );
	await expect( page.locator( '#flareo-key-anthropic' ) ).toHaveAttribute( 'placeholder', 'Paste a key to use instead' );
	await expect( section( page, 'anthropic' ).getByRole( 'button', { name: 'Remove saved key' } ) ).toHaveCount( 0 );
} );

test( 'key from wp-config.php: no field, the constant is named', async ( { page } ) => {
	await open( page, '&keys=constant' );
	await expect( page.getByText( 'Set by P21_FLAREO_GOOGLE_KEY (…77c1). It wins over any other key.' ) ).toBeVisible();
	await expect( page.locator( '#flareo-key-google' ) ).toHaveCount( 0 );
} );

test( '"Used by" names the chatbot and its model, linked to where it picks its provider', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	const used = section( page, 'anthropic' ).locator( '.used-by__item' );
	await expect( used ).toHaveText( [ 'AI Chatbot · answers · claude-haiku-5-5' ] );
	await expect( used.getByRole( 'link', { name: 'AI Chatbot' } ) ).toHaveAttribute( 'href', /admin\.php\?page=flareo-chatbot#agent$/ );
	await expect( section( page, 'openai' ).getByText( 'Not used by any feature yet.' ) ).toBeVisible();
} );

test( 'removing a key the chatbot (on) uses is blocked, with a link to change it there; nothing is sent', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	await section( page, 'anthropic' ).getByRole( 'button', { name: 'Remove saved key' } ).click();
	const note = section( page, 'anthropic' ).locator( '.notice', { hasText: 'can\'t be removed' } );
	await expect( note ).toBeVisible();
	await expect( note.getByRole( 'link', { name: 'AI Chatbot' } ) ).toHaveAttribute( 'href', /page=flareo-chatbot#agent$/ );
	expect( await posts( page, '/admin/providers/anthropic' ) ).toEqual( [] );
	await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
} );

test( 'removing a key only a turned-off chatbot uses: a dialog names it, then the key goes and its choice is cleared @mobile', async ( { page } ) => {
	await open( page, '&keys=anthropic&chatbot=off' );
	const off = section( page, 'anthropic' ).locator( '.used-by__item--off' );
	await expect( off ).toContainText( 'AI Chatbot' );
	await expect( off.getByRole( 'link' ) ).toHaveCount( 0 );
	await expect( off.locator( '.badge' ) ).toHaveText( 'turned off' );
	await section( page, 'anthropic' ).getByRole( 'button', { name: 'Remove saved key' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Remove the saved Anthropic (Claude) key?' } );
	await expect( dialog ).toContainText( 'Their provider choice will be cleared' );
	await expect( dialog ).toContainText( 'AI Chatbot · answers' );
	await dialog.getByRole( 'button', { name: 'Remove key' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	expect( ( await posts( page, '/admin/providers/anthropic' ) ).pop()?.data ).toEqual( { key: '', confirm: true } );
	await expect( section( page, 'anthropic' ).locator( '.badge' ).first() ).toHaveText( 'Not set up' );
	await expect( section( page, 'anthropic' ).getByText( 'Not used by any feature yet.' ) ).toBeVisible();
} );

test( 'removing an unused key asks first; Cancel sends nothing', async ( { page } ) => {
	await open( page, '&keys=compat-saved&provider=mock' );
	await section( page, 'compatible' ).getByRole( 'button', { name: 'Remove saved key' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).not.toContainText( 'cleared' );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	expect( await posts( page, '/admin/providers/compatible' ) ).toEqual( [] );
	await section( page, 'compatible' ).getByRole( 'button', { name: 'Remove saved key' } ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Remove key' } ).click();
	expect( ( await posts( page, '/admin/providers/compatible' ) ).pop()?.data ).toEqual( { key: '', confirm: false } );
} );

test( 'OpenAI-compatible: a preset fills the base URL; the connection and key save together; Load models', async ( { page } ) => {
	await open( page );
	const c = section( page, 'compatible' );
	const presets = await page.locator( '#flareo-preset option' ).evaluateAll( ( o ) => o.map( ( x ) => ( x as HTMLOptionElement ).value ) );
	expect( presets ).toEqual( [ '', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ] );
	await expect( c.getByRole( 'button', { name: 'Load models' } ) ).toBeDisabled(); // no saved address
	await page.locator( '#flareo-preset' ).selectOption( 'mistral' );
	await expect( page.locator( '#flareo-base-url' ) ).toHaveValue( 'https://api.mistral.ai/v1' );
	await page.locator( '#flareo-key-compatible' ).fill( 'mk-abcd' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	expect( ( await posts( page, '/admin/providers/compatible' ) ).pop()?.data ).toEqual( { key: 'mk-abcd', preset: 'mistral', base_url: 'https://api.mistral.ai/v1', api_version: '', deployment: '' } );
	await expect( c.locator( '.badge' ).first() ).toHaveText( 'Set up' ); // configured: the model is a feature's choice
	await expect( c.getByText( 'Load models to test' ) ).toBeVisible();
	await c.getByRole( 'button', { name: 'Load models' } ).click();
	await expect( c.getByText( '2 models loaded. Each feature picks its own.' ) ).toBeVisible();
} );

test( 'OpenAI-compatible, used by no feature: Test asks for a model, then tests with the one picked (D8)', async ( { page } ) => {
	await open( page );
	const c = section( page, 'compatible' );
	// No base URL yet: only then does Test ask for it.
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.locator( '.provider__result' ) ).toHaveText( 'Fill in the base URL first.' );

	await page.locator( '#flareo-preset' ).selectOption( 'openrouter' );
	await page.locator( '#flareo-key-compatible' ).fill( 'or-test-not-real' );
	await c.getByRole( 'button', { name: 'Save' } ).click();
	await expect( c.getByText( 'Not used by any feature yet' ) ).toBeVisible();
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.locator( '.provider__result' ) ).toHaveText( 'Load models, then pick one to test with.' );
	await expect( c.locator( '.provider__result' ) ).not.toContainText( 'base URL' );

	await c.getByRole( 'button', { name: 'Load models' } ).click();
	const pick = c.getByLabel( 'Model to test with' );
	await expect( pick ).toHaveValue( 'mistral-large-latest' ); // the first listed
	await pick.selectOption( 'mistral-small-latest' );
	await c.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( c.locator( '.notice--success' ) ).toContainText( 'Connected. The provider answered in' );
	expect( ( await posts( page, '/admin/providers/compatible/test' ) ).map( ( x ) => x.data ) ).toEqual( [ undefined, undefined, { model: 'mistral-small-latest' } ] );
} );

test( 'built-in providers test their default model while no feature uses them', async ( { page } ) => {
	await open( page, '&keys=all' );
	for ( const id of [ 'anthropic', 'openai', 'google' ] ) {
		const s = section( page, id );
		await s.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect( s.locator( '.notice--success' ) ).toContainText( 'Connected.' );
		await expect( s.getByLabel( 'Model to test with' ) ).toHaveCount( 0 );
	}
	expect( ( await posts( page, '/test' ) ).map( ( x ) => x.data ) ).toEqual( [ undefined, undefined, undefined ] );
} );

test( 'OpenAI-compatible: Azure asks for the deployment and API version; Ollama needs no key; http only for this machine', async ( { page } ) => {
	await open( page );
	await page.locator( '#flareo-preset' ).selectOption( 'azure' );
	await expect( page.locator( '#flareo-base-url' ) ).toHaveValue( '' );
	await expect( page.locator( '#flareo-deployment' ) ).toBeVisible();
	await expect( page.locator( '#flareo-api-version' ) ).toHaveAttribute( 'placeholder', '2024-10-21' );
	await expect( section( page, 'compatible' ).getByRole( 'button', { name: 'Load models' } ) ).toHaveCount( 0 );
	await page.locator( '#flareo-preset' ).selectOption( 'ollama' );
	await expect( page.getByText( 'This service runs on your own server and needs no key.' ) ).toBeVisible();
	await expect( page.locator( '#flareo-key-compatible' ) ).toBeVisible(); // still possible, optional
	await page.locator( '#flareo-preset' ).selectOption( 'custom' );
	await expect( page.getByText( 'This service runs on your own server and needs no key.' ) ).toHaveCount( 0 );
	await page.locator( '#flareo-base-url' ).fill( 'http://example.com/v1' );
	await section( page, 'compatible' ).getByRole( 'button', { name: 'Save' } ).click();
	await expect( section( page, 'compatible' ).getByText( 'The base URL must be https' ) ).toBeVisible();
	// Discard goes back to what is saved.
	await section( page, 'compatible' ).getByRole( 'button', { name: 'Discard' } ).click();
	await expect( page.locator( '#flareo-preset' ) ).toHaveValue( '' );
	await expect( page.locator( '#flareo-base-url' ) ).toHaveValue( '' );
} );

// D13 (audit M1): the compatible key from wp-config goes to the saved base URL's host. A saved key is cleared when the
// base URL's host changes, so the page says so before Save.
test( 'OpenAI-compatible key from wp-config: unlocked warns with the host; locked names it @mobile', async ( { page } ) => {
	await open( page, '&keys=compat-unpinned' );
	const warn = page.locator( '.notice', { hasText: 'P21_FLAREO_COMPATIBLE_HOST' } );
	await expect( warn ).toHaveText( 'This key goes to api.mistral.ai, the base URL saved here, and would follow it if the address changed. Define P21_FLAREO_COMPATIBLE_HOST in wp-config.php to lock the key to that host.' );
	await expect( warn ).toHaveClass( /notice--warning/ );
	await open( page, '&keys=compat-pinned' );
	await expect( page.locator( '.notice', { hasText: 'P21_FLAREO_COMPATIBLE_HOST' } ) ).toHaveCount( 0 );
	await expect( page.getByText( 'Sent only to api.mistral.ai, as P21_FLAREO_COMPATIBLE_HOST requires.' ) ).toBeVisible();
} );

test( 'OpenAI-compatible saved key: a new host says the key will be removed', async ( { page } ) => {
	await open( page, '&keys=compat-saved' );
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

test( 'the budget saves to /admin/plugin (Core), not /admin/settings; Plugin data is no longer here @mobile', async ( { page } ) => {
	await open( page, '&usage=budget' );
	const meter = page.locator( '#flareo-budget-state' );
	await expect( meter ).toHaveClass( /progress--warning/ );
	await expect( meter.getByRole( 'progressbar' ) ).toHaveAttribute( 'aria-valuenow', '92' );
	await page.locator( '#flareo-budget' ).fill( '20' );
	await expect( meter ).not.toHaveClass( /progress--warning/ );
	await expect( page.getByRole( 'checkbox', { name: /Delete all Flareo AI data/ } ) ).toHaveCount( 0 );
	const save = page.getByRole( 'button', { name: 'Save changes' } );
	await save.scrollIntoViewIfNeeded();
	await save.click();
	expect( ( await posts( page, '/admin/plugin' ) ).pop()?.data ).toEqual( { budget_month_usd: 20 } );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [] );
	await expect( save ).toBeDisabled();
} );

test( 'the budget card that fails to load shows the reason and "Try again"; the providers still work', async ( { page } ) => {
	await open( page, '&plugin=fail&preload=0' );
	await expect( page.locator( '[data-provider]' ) ).toHaveCount( 4 );
	const alert = page.getByRole( 'alert' ).filter( { hasText: 'critical error' } );
	await expect( alert.getByRole( 'button', { name: 'Try again' } ) ).toBeVisible();
} );

test( 'the chatbot\'s settings no longer have the delete-on-uninstall switch', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( page.locator( '.plugin__body' ) ).toBeVisible();
	await expect( page.getByText( 'Delete chats and settings' ) ).toHaveCount( 0 );
} );
