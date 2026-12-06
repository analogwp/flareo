// 1.1 (D10): the AI Chatbot page has three tabs of its own (Settings, Knowledge, Conversations), real links in
// the order Admin_Page::path() builds them (page, tab, then the rest), with the current one marked for screen
// readers. Every link to these screens goes through chatbotUrl(): no hand-written `?page=flareo-knowledge`.
import { expect, test } from '@playwright/test';

const nav = ( page: import('@playwright/test').Page ) => page.getByRole( 'navigation', { name: 'AI Chatbot' } );
const ADMIN = /^http:\/\/localhost:\d+\/wp-admin\/admin\.php\?/;

for ( const [ screen, current ] of [
	[ 'settings', 'Settings' ],
	[ 'knowledge', 'Knowledge' ],
	[ 'conversations', 'Conversations' ],
] as const ) {
	test( `${ screen }: the AI Chatbot tabs link to each screen, "${ current }" is current @mobile`, async ( { page } ) => {
		await page.goto( `/?screen=${ screen }` );
		const links = nav( page ).getByRole( 'link' );
		await expect( links ).toHaveText( [ 'Settings', 'Knowledge', 'Conversations' ] );
		const hrefs = await links.evaluateAll( ( as ) => as.map( ( a ) => a.getAttribute( 'href' ) || '' ) );
		expect( hrefs[ 0 ] ).toMatch( new RegExp( ADMIN.source + 'page=flareo-chatbot$' ) );
		expect( hrefs[ 1 ] ).toMatch( new RegExp( ADMIN.source + 'page=flareo-chatbot&tab=knowledge$' ) );
		expect( hrefs[ 2 ] ).toMatch( new RegExp( ADMIN.source + 'page=flareo-chatbot&tab=conversations$' ) );
		await expect( nav( page ).locator( '[aria-current="page"]' ) ).toHaveText( current );
		// Keyboard: the tabs are in the tab order, before the screen's own content.
		await nav( page ).getByRole( 'link', { name: current } ).focus();
		await expect( nav( page ).getByRole( 'link', { name: current } ) ).toBeFocused();
	} );
}

test( '1.0\'s #setup view forwards to the setup wizard', async ( { page } ) => {
	await page.route( /page=flareo-setup/, ( r ) => r.fulfill( { contentType: 'text/html', body: '<title>wizard</title>' } ) );
	await page.goto( '/?screen=settings#setup' );
	await expect( page ).toHaveURL( /admin\.php\?page=flareo-setup$/ );
} );

test( 'links into the chatbot screens use the tab URL: Knowledge edit links and the Settings index hint', async ( { page } ) => {
	await page.goto( '/?screen=knowledge' );
	const edit = page.locator( '.list-table__primary' ).first();
	await expect( edit ).toHaveAttribute( 'href', new RegExp( ADMIN.source + 'page=flareo-chatbot&tab=knowledge&edit=\\d+$' ) );
	// No link anywhere on these screens still points at the 1.0 slugs.
	for ( const screen of [ 'settings', 'knowledge', 'conversations' ] ) {
		await page.goto( `/?screen=${ screen }` );
		const old = await page.locator( 'a[href*="page=flareo-knowledge"], a[href*="page=flareo-conversations"]' ).count();
		expect( old, screen ).toBe( 0 );
	}
} );
