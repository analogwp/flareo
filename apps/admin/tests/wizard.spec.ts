// 1.1 PR 6 (D9, D11; DSGN onboarding-spec §2): the setup wizard. Only the steps for the ticked features appear;
// each step has its own &step= URL (Back works); every step can be skipped; the module switches are real.
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=setup${ query }` );
	await expect( p.locator( '.wizard__title' ) ).toBeVisible();
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posts = async ( p: Page, end: string ) => ( await calls( p ) ).filter( ( c ) => c.method === 'POST' && c.path.split( '?' )[ 0 ].endsWith( end ) ).map( ( c ) => c.data );
const stepper = ( p: Page ) => p.getByRole( 'list', { name: 'Setup steps' } );
const title = ( p: Page ) => p.getByRole( 'heading', { level: 2 } );

test( 'Features: MCP Server and AI Chatbot ticked, the assistant disabled; the stepper shows 5 steps @mobile', async ( { page } ) => {
	await open( page );
	await expect( title( page ) ).toHaveText( 'What do you want to use?' );
	await expect( page.getByRole( 'checkbox', { name: 'MCP Server' } ) ).toBeChecked();
	await expect( page.getByRole( 'checkbox', { name: 'AI Chatbot' } ) ).toBeChecked();
	await expect( page.getByRole( 'checkbox', { name: 'AI Admin Assistant' } ) ).toBeDisabled();
	await expect( stepper( page ).getByRole( 'listitem' ) ).toHaveCount( 5 );
	await expect( stepper( page ).locator( '[aria-current="step"]' ) ).toContainText( 'Features' );
	await expect( page.getByText( 'Step 1 of 5' ) ).toBeVisible();
} );

test( 'unticking AI Chatbot turns it off on Continue, and the steps recount', async ( { page } ) => {
	await open( page );
	await page.getByRole( 'checkbox', { name: 'AI Chatbot' } ).uncheck();
	await page.getByRole( 'button', { name: 'Continue' } ).click();
	await expect( title( page ) ).toHaveText( 'Connect your AI app' );
	await expect( title( page ) ).toBeFocused();
	expect( await posts( page, '/features' ) ).toEqual( [ { module: 'chatbot', on: false } ] );
	await expect( page.getByText( 'Step 2 of 3' ) ).toBeVisible();
	await expect( page ).toHaveURL( /step=mcp/ );
	// The browser's Back goes back a step.
	await page.goBack();
	await expect( title( page ) ).toHaveText( 'What do you want to use?' );
} );

test( 'nothing ticked: the hint says so, and Continue still works', async ( { page } ) => {
	await open( page );
	await page.getByRole( 'checkbox', { name: 'MCP Server' } ).uncheck();
	await page.getByRole( 'checkbox', { name: 'AI Chatbot' } ).uncheck();
	await expect( page.getByRole( 'status' ).filter( { hasText: 'Everything will be turned off.' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Continue' } ).click();
	await expect( title( page ) ).toHaveText( 'You\'re set up' );
	await expect( page.locator( '[data-row="mcp"]' ) ).toContainText( 'Off' );
	await expect( page.locator( '[data-row="chatbot"]' ) ).toContainText( 'Off' );
} );

test( 'Skip setup changes nothing and ends on "Nothing set up yet"', async ( { page } ) => {
	await open( page );
	await page.getByRole( 'button', { name: 'Skip setup' } ).click();
	await expect( title( page ) ).toHaveText( 'Nothing set up yet' );
	expect( await posts( page, '/features' ) ).toEqual( [] );
	await expect( page.getByRole( 'link', { name: 'Go to the dashboard' } ) ).toHaveAttribute( 'href', /\/wp-admin\/index\.php$/ );
	expect( ( await posts( page, '/admin/setup' ) ).pop() ).toMatchObject( { done: true } );
} );

test( 'MCP step: URL, app tiles, the steps per app, and the live status turning connected @mobile', async ( { page } ) => {
	await open( page, '&step=mcp&connect=after' );
	await expect( page.locator( '#flareo-setup-mcp-url' ) ).toHaveValue( 'https://example.com/wp-json/flareo/mcp' );
	const tiles = page.getByRole( 'group', { name: 'Pick your app' } );
	await expect( tiles.getByRole( 'radio' ) ).toHaveCount( 8 );
	await tiles.getByRole( 'radio', { name: /^Claude Code/ } ).check();
	await expect( page.locator( '.code-block code' ) ).toHaveText( 'claude mcp add --transport http example https://example.com/wp-json/flareo/mcp' );
	await tiles.getByRole( 'radio', { name: /^VS Code/ } ).check();
	await expect( page.locator( '.steps' ) ).toContainText( 'MCP: Add Server' ); // D26: added from the Command Palette, no file
	await expect( page.locator( '.steps' ) ).toContainText( 'give it the name example.' );
	await expect( page.locator( '.code-block' ) ).toHaveCount( 0 );
	await tiles.getByRole( 'radio', { name: /^WP.CLI/ } ).check();
	await expect( page.locator( '.code-block code' ) ).toHaveText( 'wp mcp-adapter serve --server=flareo --user=rio' );
	await expect( page.getByRole( 'button', { name: 'Continue without connecting' } ) ).toBeVisible();
	// The third poll (6 s in) finds the new app.
	await expect( page.locator( '.live' ) ).toContainText( 'Claude Code is connected.', { timeout: 12000 } );
	await expect( page.locator( '.live' ) ).toContainText( 'It acts as Rio Admin.' );
	await expect( page.getByRole( 'button', { name: 'Continue', exact: true } ) ).toBeVisible();
} );

test( 'MCP step with no adapter: the Install card instead of the URL', async ( { page } ) => {
	await open( page, '&step=mcp&adapter=absent' );
	await expect( page.getByRole( 'heading', { name: 'Install MCP Adapter to finish' } ) ).toBeVisible();
	await expect( page.locator( '#flareo-setup-mcp-url' ) ).toHaveCount( 0 );
} );

test( 'MCP step: "Turn off MCP Server" confirms, turns it off, and moves on with the step skipped', async ( { page } ) => {
	await open( page, '&step=mcp' );
	await page.getByRole( 'button', { name: 'Turn off MCP Server' } ).click();
	await page.getByRole( 'dialog', { name: 'Turn off MCP Server?' } ).getByRole( 'button', { name: 'Turn off' } ).click();
	await expect( title( page ) ).toHaveText( 'Add your AI provider' );
	expect( await posts( page, '/features' ) ).toEqual( [ { module: 'mcp', on: false } ] );
	await expect( stepper( page ).getByRole( 'listitem' ) ).toHaveCount( 4 );
} );

test( 'Provider: Continue waits for a key that tested OK; the key goes to the provider store @mobile', async ( { page } ) => {
	await open( page, '&step=provider&provider=none' );
	const cont = page.getByRole( 'button', { name: 'Continue', exact: true } );
	await expect( cont ).toBeDisabled();
	await page.getByRole( 'radio', { name: /OpenAI GPT models/ } ).check();
	await page.locator( '#flareo-setup-key' ).fill( 'sk-test-not-real' );
	await expect( page.locator( '#flareo-setup-key' ) ).toHaveAttribute( 'type', 'password' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--success' ) ).toContainText( 'Connected. OpenAI answered.' );
	await expect( cont ).toBeEnabled();
	expect( await posts( page, '/admin/providers/openai' ) ).toEqual( [ { key: 'sk-test-not-real' } ] );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [ { provider: 'openai' } ] );
	await expect( page.locator( '#flareo-setup-key' ) ).toHaveValue( '' );
} );

// D30: OpenRouter is the fourth choice (OpenAI-compatible is gone); it needs the model to test with and answer with.
test( 'Provider: OpenRouter takes a key and a model; the chatbot points at it with that model', async ( { page } ) => {
	await open( page, '&step=provider&provider=none' );
	await page.getByRole( 'radio', { name: /OpenRouter Many providers' models with one key/ } ).check();
	await page.locator( '#flareo-setup-key' ).fill( 'or-test-not-real' );
	const test1 = page.getByRole( 'button', { name: 'Test connection' } );
	await expect( test1 ).toBeDisabled(); // no model yet
	await page.locator( '#flareo-setup-model' ).fill( 'openai/gpt-5-mini' );
	await test1.click();
	await expect( page.locator( '.notice--success' ) ).toContainText( 'Connected. OpenRouter answered.' );
	expect( await posts( page, '/admin/providers/openrouter' ) ).toEqual( [ { key: 'or-test-not-real' } ] );
	expect( await posts( page, '/admin/providers/openrouter/test' ) ).toEqual( [ { model: 'openai/gpt-5-mini' } ] );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [ { provider: 'openrouter', provider_models: { openrouter: 'openai/gpt-5-mini' } } ] );
} );

// D30 (owner via SMM): every provider is its own tile, as in API Providers' Add list.
test( 'Provider: one tile per provider (D30); each shows only the fields it needs @mobile', async ( { page } ) => {
	await open( page, '&step=provider&provider=none' );
	const group = page.getByRole( 'group', { name: 'Provider' } );
	await expect( group.getByRole( 'radio' ) ).toHaveCount( 11 );
	await expect( group.locator( '.choice__title' ) ).toHaveText( [ 'Anthropic', 'OpenAI', 'Google', 'OpenRouter', 'Mistral', 'xAI', 'Perplexity', 'Azure OpenAI', 'Ollama (this server)', 'LM Studio (this server)', 'Custom (OpenAI-compatible)' ] );
	await expect( page.getByText( 'OpenAI-compatible', { exact: true } ) ).toHaveCount( 0 );
	await page.getByRole( 'radio', { name: /^Azure OpenAI/ } ).check();
	await expect( page.locator( '#flareo-setup-deployment' ) ).toBeVisible();
	await expect( page.locator( '#flareo-setup-model' ) ).toHaveCount( 0 );
	await page.getByRole( 'radio', { name: /^Ollama/ } ).check();
	await expect( page.locator( '#flareo-setup-base-url' ) ).toHaveValue( 'http://localhost:11434/v1' );
	await expect( page.locator( '#flareo-setup-key' ) ).toHaveCount( 0 );
	await page.locator( '#flareo-setup-model' ).fill( 'llama3.3' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--success' ) ).toContainText( 'Connected. Ollama (this server) answered.' );
	expect( await posts( page, '/admin/providers/ollama' ) ).toEqual( [ { base_url: 'http://localhost:11434/v1' } ] );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [ { provider: 'ollama', provider_models: { ollama: 'llama3.3' } } ] );
} );

test( 'Provider: Custom makes one entry (named after its host when no name), and a retry updates it', async ( { page } ) => {
	await open( page, '&step=provider&provider=none&test=fail' );
	await page.getByRole( 'radio', { name: /^Custom/ } ).check();
	await page.locator( '#flareo-setup-base-url' ).fill( 'https://llm.example.com/v1' );
	await page.locator( '#flareo-setup-model' ).fill( 'my-model' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--danger' ) ).toBeVisible();
	await page.locator( '#flareo-setup-name' ).fill( 'Company server' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--danger' ) ).toContainText( 'Company server' );
	expect( await posts( page, '/admin/providers/custom' ) ).toEqual( [ { name: 'llm.example.com', base_url: 'https://llm.example.com/v1' } ] );
	expect( await posts( page, '/admin/providers/custom-1' ) ).toEqual( [ { base_url: 'https://llm.example.com/v1', name: 'Company server' } ] );
} );

// WPD #118 nit: the host-named fallback can clash with the entry the D30 migration kept (400 duplicate_name).
test( 'Provider: Custom with no name steps around a taken host name; a typed taken name says so', async ( { page } ) => {
	await open( page, '&step=provider&provider=none&custom=llm.example.com' );
	await page.getByRole( 'button', { name: 'Add another' } ).click();
	await page.getByRole( 'radio', { name: /^Custom/ } ).check();
	await page.locator( '#flareo-setup-base-url' ).fill( 'https://llm.example.com/v1' );
	await page.locator( '#flareo-setup-model' ).fill( 'my-model' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect.poll( () => posts( page, '/admin/providers/custom' ) ).toEqual( [ { name: 'llm.example.com', base_url: 'https://llm.example.com/v1' }, { name: 'llm.example.com 2', base_url: 'https://llm.example.com/v1' } ] );
	await open( page, '&step=provider&provider=none&custom=Company server' );
	await page.getByRole( 'button', { name: 'Add another' } ).click();
	await page.getByRole( 'radio', { name: /^Custom/ } ).check();
	await page.locator( '#flareo-setup-name' ).fill( 'company server' );
	await page.locator( '#flareo-setup-base-url' ).fill( 'https://llm.example.com/v1' );
	await page.locator( '#flareo-setup-model' ).fill( 'my-model' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--danger' ) ).toContainText( 'Another provider already has this name.' );
	expect( await posts( page, '/admin/providers/custom' ) ).toHaveLength( 1 );
} );

test( 'Provider: a refused key and an unreachable provider each say what to do', async ( { page } ) => {
	await open( page, '&step=provider&provider=none&test=fail' );
	await page.locator( '#flareo-setup-key' ).fill( 'sk-bad' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--danger' ) ).toContainText( 'Anthropic (Claude) didn\'t accept this key.' );
	await expect( page.locator( '#flareo-setup-key' ) ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( page.getByRole( 'button', { name: 'Continue', exact: true } ) ).toBeDisabled();

	await open( page, '&step=provider&provider=none&test=unreachable' );
	await page.locator( '#flareo-setup-key' ).fill( 'sk-x' );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( page.locator( '.notice--warning' ) ).toContainText( 'Your host can allow api.anthropic.com.' );
} );

test( 'Provider already set up: Use this, no key again', async ( { page } ) => {
	await open( page, '&step=provider&keys=anthropic' );
	await expect( page.locator( '[data-summary="providers"]' ) ).toContainText( 'Anthropic (Claude)' );
	await expect( page.locator( '#flareo-setup-key' ) ).toHaveCount( 0 );
	await page.getByRole( 'button', { name: 'Use this' } ).click();
	await expect( title( page ) ).toHaveText( 'Set up your chatbot' );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [ { provider: 'anthropic' } ] );
} );

test( 'Chatbot: sources, who sees it and the email save on Continue', async ( { page } ) => {
	await open( page, '&step=chatbot' );
	await page.getByRole( 'radio', { name: 'Admins only while you test' } ).check();
	await page.getByRole( 'checkbox', { name: 'Products' } ).check();
	await page.locator( '#flareo-setup-email' ).fill( 'help@example.com' );
	await page.getByRole( 'button', { name: 'Continue', exact: true } ).click();
	await expect( title( page ) ).toHaveText( 'You\'re set up' );
	const saved = ( await posts( page, '/admin/settings' ) )[ 0 ];
	expect( saved.admins_only ).toBe( true );
	expect( saved.support_email ).toBe( 'help@example.com' );
	expect( saved.sources ).toContain( 'product' );
} );

test( 'Enter in a field doesn\'t submit the step', async ( { page } ) => {
	await open( page, '&step=chatbot' );
	await page.locator( '#flareo-setup-email' ).press( 'Enter' );
	await expect( title( page ) ).toHaveText( 'Set up your chatbot' );
	expect( await posts( page, '/admin/settings' ) ).toEqual( [] );
} );

test( 'no sideways scroll at 390 px on any step @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	for ( const step of [ 'features', 'mcp', 'provider', 'chatbot', 'done' ] ) {
		await open( page, `&step=${ step }&provider=none` );
		const over = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
		expect( over, step ).toBeLessThanOrEqual( 0 );
	}
} );

test( 'Exit setup saves the progress before it leaves', async ( { page } ) => {
	await open( page, '&step=chatbot' );
	// Keep the call log across the navigation (same origin: sessionStorage survives).
	await page.evaluate( () => addEventListener( 'pagehide', () => sessionStorage.setItem( 'calls', JSON.stringify( ( window as any ).__kbCalls ) ) ) );
	await page.route( '**/wp-admin/admin.php?page=flareo', ( r ) => r.fulfill( { contentType: 'text/html', body: '<p>left</p>' } ) );
	await page.getByRole( 'link', { name: 'Exit setup' } ).click();
	await expect( page.getByText( 'left' ) ).toBeVisible();
	const log = JSON.parse( ( await page.evaluate( () => sessionStorage.getItem( 'calls' ) ) ) || '[]' ) as { method: string; path: string; data?: any }[];
	expect( log.filter( ( c ) => c.method === 'POST' && c.path.includes( '/admin/setup' ) ).map( ( c ) => c.data ) ).toEqual( [ { progress: { step: 'chatbot', skipped: [] } } ] );
} );
