// D37: the off page's "Turn on" is a form post (Features::admin_post); on success it redirects back with
// &flareo_on={module}. The app says "{label} is on." once and drops the parameter from the URL.
import { expect, test } from '@playwright/test';

test( 'back from "Turn on AI Chatbot": the toast shows once and the URL loses flareo_on', async ( { page } ) => {
	await page.goto( '/?screen=settings&tab=&flareo_on=chatbot#keep' );
	const t = page.locator( '.toast', { hasText: 'AI Chatbot is on.' } );
	await expect( t ).toBeVisible();
	await expect( t ).toHaveAttribute( 'role', 'status' );
	const u = new URL( page.url() );
	expect( u.searchParams.has( 'flareo_on' ) ).toBe( false );
	expect( u.searchParams.get( 'screen' ) ).toBe( 'settings' );
	expect( u.hash ).toBe( '#keep' );
	// Focus stays where it was (never on the toast).
	expect( await page.evaluate( () => !! document.activeElement?.closest( '.toast' ) ) ).toBe( false );
	await page.reload();
	await expect( page.locator( '.plugin__body' ).first() ).toBeVisible();
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
} );

test( 'each module has its own name; an unknown value shows nothing and is still dropped', async ( { page } ) => {
	await page.goto( '/?screen=mcp&flareo_on=mcp' );
	await expect( page.locator( '.toast', { hasText: 'MCP Server is on.' } ) ).toBeVisible();

	await page.goto( '/?screen=settings&flareo_on=%3Cimg%20src%3Dx%3E' );
	await expect( page.locator( '.plugin__body' ).first() ).toBeVisible();
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
	expect( new URL( page.url() ).searchParams.has( 'flareo_on' ) ).toBe( false );
} );
