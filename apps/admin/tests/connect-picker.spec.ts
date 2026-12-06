// 1.1 D26 (owner; ARCH PLAN-MCP D26; SMM 18 §12): one "Pick your app" picker for setup (step 2) and Connections → MCP
// Server → Connect an app. Same 8 tiles, same steps, one remembered choice, nothing loaded from outside the site.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

const SCREENS = { setup: '/?screen=setup&step=mcp', mcp: '/?screen=mcp&tab=mcp' };
const TILES = [
	[ 'Claude.ai', 'web' ],
	[ 'ChatGPT', 'web' ],
	[ 'Claude Desktop', 'app' ],
	[ 'Claude Code', 'terminal' ],
	[ 'Grok Build', 'editor · formerly Cursor' ],
	[ 'Devin Desktop', 'editor · formerly Windsurf' ],
	[ 'VS Code', 'editor' ],
	[ 'WP-CLI', 'local sites' ],
];
const group = ( p: Page ) => p.getByRole( 'radiogroup', { name: 'Pick your app' } );

for ( const [ screen, url ] of Object.entries( SCREENS ) ) {
	test( `D26 ${ screen }: the same 8 tiles, names on one line, nothing from outside the site @mobile`, async ( { page } ) => {
		const outside: string[] = [];
		page.on( 'request', ( r ) => {
			if ( ! r.url().startsWith( 'http://localhost' ) && ! r.url().startsWith( 'data:' ) ) outside.push( r.url() );
		} );
		await page.goto( url );
		await expect( group( page ).getByRole( 'radio' ) ).toHaveCount( 8 );
		await expect( group( page ).locator( '.platform__name' ) ).toHaveText( TILES.map( ( t ) => t[ 0 ] ) );
		await expect( group( page ).locator( '.platform small' ) ).toHaveText( TILES.map( ( t ) => t[ 1 ] ) );
		const cut = await group( page ).locator( '.platform__name' ).evaluateAll( ( els ) => els.filter( ( e ) => e.scrollWidth > e.clientWidth + 1 || e.getBoundingClientRect().height > 24 ).map( ( e ) => e.textContent ) );
		expect( cut ).toEqual( [] );
		expect( outside ).toEqual( [] );
	} );

	test( `D26 ${ screen }: no axe violations in the picker and its steps`, async ( { page } ) => {
		await page.goto( url );
		await expect( group( page ) ).toBeVisible();
		await group( page ).getByRole( 'radio', { name: 'Devin Desktop' } ).check();
		const r = await new AxeBuilder( { page } ).include( '.platforms' ).include( '.steps' ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa' ] ).analyze();
		expect( r.violations ).toEqual( [] );
	} );
}

test( 'D26: the choice is shared: picked on MCP Server, setup opens on it (and the old keys still count)', async ( { page } ) => {
	await page.goto( SCREENS.mcp );
	await group( page ).getByRole( 'radio', { name: 'Devin Desktop' } ).check();
	await page.goto( SCREENS.setup );
	await expect( group( page ).getByRole( 'radio', { name: 'Devin Desktop' } ) ).toBeChecked();
	// Devin Desktop: the documented file and the url + transport fields (SMM 18 §12).
	await expect( page.locator( '.steps' ) ).toContainText( 'Add this to ~/.config/devin/mcp_config.json (on Windows, %APPDATA%\\devin\\mcp_config.json):' );
	await expect( page.locator( '.code-block code' ) ).toContainText( '"transport": "http"' );
	// A browser that only has the MCP tab's 1.1-dev key ("desktop") opens on Claude Desktop.
	await page.evaluate( () => {
		localStorage.removeItem( 'flareo-platform' );
		localStorage.setItem( 'flareo-mcp-client', 'desktop' );
	} );
	await page.goto( SCREENS.mcp );
	await expect( group( page ).getByRole( 'radio', { name: 'Claude Desktop' } ) ).toBeChecked();
} );

test( 'D26: ChatGPT says only Pro is read-only; Claude.ai has the Team/Enterprise owner step', async ( { page } ) => {
	await page.goto( SCREENS.mcp );
	await group( page ).getByRole( 'radio', { name: 'ChatGPT' } ).check();
	await expect( page.locator( '#flareo-admin .notice' ).filter( { hasText: 'ChatGPT can make' } ) ).toHaveText( 'ChatGPT can make changes only on Business, Enterprise and Edu plans. On Pro, it can only read your site.' );
	await group( page ).getByRole( 'radio', { name: 'Claude.ai' } ).check();
	await expect( page.locator( '.steps' ) ).toContainText( 'In Claude.ai, open Customize → Connectors, choose + Add, then Add custom connector.' );
	await expect( page.getByText( 'On a Team or Enterprise plan, an owner adds it first in Organization settings → Connectors. Then you choose Connect.' ) ).toBeVisible();
} );

// 1280: MCP Server 4 per row; the setup panel is narrower (664 px), so 3, which keeps every name whole.
for ( const [ w, cols ] of [ [ 1280, { setup: 3, mcp: 4 } ], [ 960, { setup: 2, mcp: 2 } ], [ 375, { setup: 1, mcp: 1 } ] ] as const ) {
	test( `D26 ${ w }: tiles per row on both screens, no sideways scroll @mobile`, async ( { page } ) => {
		await page.setViewportSize( { width: w, height: 900 } );
		for ( const [ screen, url ] of Object.entries( SCREENS ) as [ keyof typeof SCREENS, string ][] ) {
			await page.goto( url );
			await expect( group( page ).locator( '.platform' ) ).toHaveCount( 8 );
			const tops = await group( page ).locator( '.platform' ).evaluateAll( ( els ) => els.map( ( e ) => Math.round( e.getBoundingClientRect().top ) ) );
			expect( tops.filter( ( t ) => t === tops[ 0 ] ) ).toHaveLength( cols[ screen ] );
			expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
		}
	} );
}
