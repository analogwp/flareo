// 1.1 D15 (DSGN onboarding-spec §3b): Flareo AI → Settings (flareo-settings, Core). Features (the same /features route
// and confirms as the feature pages; a reload with a toast after each switch), Setup, Usage data (the Freemius SDK's
// own state and action) and Plugin data (moved here from AI API Provider; saves at once).
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=plugin-settings${ query }` );
	await expect( p.getByRole( 'heading', { name: 'Settings', level: 2 } ) ).toBeVisible();
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posts = async ( p: Page, end: string ) => ( await calls( p ) ).filter( ( c ) => c.method === 'POST' && c.path.split( '?' )[ 0 ].endsWith( end ) ).map( ( c ) => c.data );
/** The switch reloads the page: keep the call log across it (same origin, so sessionStorage survives). */
const keepCalls = ( p: Page ) => p.evaluate( () => addEventListener( 'pagehide', () => sessionStorage.setItem( 'calls', JSON.stringify( ( window as any ).__kbCalls ) ) ) );
const keptPosts = async ( p: Page, end: string ) =>
	( JSON.parse( ( await p.evaluate( () => sessionStorage.getItem( 'calls' ) ) ) || '[]' ) as { method: string; path: string; data?: any }[] ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( end ) ).map( ( c ) => c.data );
const row = ( p: Page, id: string ) => p.locator( `[data-row="${ id }"]` );

test( 'four cards in order; each feature row says how it is, its switch named by the feature; preloaded @mobile', async ( { page } ) => {
	await open( page );
	await expect( page.locator( '.plugin-settings__cards > .card .card__title' ) ).toHaveText( [ 'Features', 'Setup', 'Usage data', 'Plugin data' ] );
	await expect( row( page, 'mcp' ) ).toContainText( 'On · 2 apps connected · 2 requests waiting' );
	await expect( row( page, 'chatbot' ) ).toContainText( /On for (everyone|admins only)|On · hidden until you add a provider/ );
	await expect( page.getByRole( 'checkbox', { name: 'MCP Server', exact: true } ) ).toBeChecked();
	await expect( page.getByRole( 'checkbox', { name: 'AI Chatbot', exact: true } ) ).toBeChecked();
	// 1.1: no AI Admin Assistant row yet.
	await expect( row( page, 'assistant' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'link', { name: 'Run setup again' } ).last() ).toHaveAttribute( 'href', /page=flareo-setup$/ );
	// The first paint asked only for the status lines, not the preloaded data.
	const gets = ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ).map( ( c ) => c.path );
	expect( gets.some( ( g ) => g.endsWith( '/features' ) || g.endsWith( '/admin/plugin' ) ) ).toBe( false );
} );

test( 'turning MCP Server off asks first with the waiting requests, then reloads with "MCP Server is off."', async ( { page } ) => {
	await open( page );
	await keepCalls( page );
	await row( page, 'mcp' ).locator( 'label.toggle' ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Turn off MCP Server?' } );
	await expect( dialog ).toContainText( 'Every connected app loses access right away' );
	await expect( dialog ).toContainText( '2 requests waiting for approval will be declined.' );
	await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
	await dialog.getByRole( 'button', { name: 'Turn off' } ).click();
	await expect( page.locator( '.toast' ) ).toContainText( 'MCP Server is off.' );
	expect( await keptPosts( page, '/features' ) ).toEqual( [ { module: 'mcp', on: false } ] );
} );

test( 'Cancel keeps the feature on; turning on needs no confirm', async ( { page } ) => {
	await open( page, '&modules=mcp' );
	await row( page, 'mcp' ).locator( 'label.toggle' ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( page.getByRole( 'checkbox', { name: 'MCP Server', exact: true } ) ).toBeChecked();
	expect( await posts( page, '/features' ) ).toEqual( [] );

	await expect( row( page, 'chatbot' ) ).toContainText( 'Off · settings, knowledge and conversations are kept' );
	await keepCalls( page );
	await row( page, 'chatbot' ).locator( 'label.toggle' ).click();
	await expect( page.locator( '.toast' ) ).toContainText( 'AI Chatbot is on.' );
	expect( await keptPosts( page, '/features' ) ).toEqual( [ { module: 'chatbot', on: true } ] );
} );

test( 'a switch that fails says so and goes back', async ( { page } ) => {
	await open( page, '&features=fail' );
	await row( page, 'chatbot' ).locator( 'label.toggle' ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Turn off' } ).click();
	await expect( page.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t turn off AI Chatbot. It\'s still on. Try again.' } ) ).toBeVisible();
	await expect( page.getByRole( 'checkbox', { name: 'AI Chatbot', exact: true } ) ).toBeChecked();
	await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
} );

test( 'Usage data: the SDK state and its own action; nothing when the SDK is missing', async ( { page } ) => {
	await open( page );
	const card = page.locator( '.card', { has: page.getByRole( 'heading', { name: 'Usage data' } ) } );
	await expect( card.locator( '.badge' ) ).toHaveText( 'Opted in' );
	await expect( card.getByRole( 'link', { name: 'Opt out' } ) ).toHaveAttribute( 'href', '/wp-admin/plugins.php' );
	await open( page, '&usage_data=off' );
	await expect( card.getByRole( 'link', { name: 'Opt in' } ) ).toBeVisible();
	await open( page, '&usage_data=pending' );
	await expect( card.getByRole( 'link' ) ).toHaveCount( 0 );
	await open( page, '&usage_data=unavailable' );
	await expect( card ).toHaveCount( 0 );
} );

test( 'Plugin data: the switch saves at once, with the warning while it is on @mobile', async ( { page } ) => {
	await open( page );
	const data = page.getByRole( 'checkbox', { name: /Delete all Flareo AI data/ } );
	await expect( data ).not.toBeChecked();
	await page.locator( '.card', { has: page.getByRole( 'heading', { name: 'Plugin data' } ) } ).locator( 'label.toggle' ).click();
	await expect( page.locator( '.toast' ) ).toContainText( 'Saved.' );
	await expect( data ).toBeChecked();
	await expect( page.locator( '.notice--warning' ) ).toContainText( 'Deleting Flareo AI will erase all its data for good,' );
	expect( await posts( page, '/admin/plugin' ) ).toEqual( [ { delete_on_uninstall: true } ] );
} );

test( 'no sideways scroll at 375 px @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 375, height: 812 } );
	await open( page );
	await expect( row( page, 'mcp' ) ).toContainText( 'apps connected' );
	const over = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
	expect( over ).toBeLessThanOrEqual( 0 );
} );
