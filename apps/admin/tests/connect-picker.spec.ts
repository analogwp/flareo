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
	[ 'Grok Build', 'editor', 'formerly Cursor' ],
	[ 'Devin Desktop', 'editor', 'formerly Windsurf' ],
	[ 'VS Code', 'editor' ],
	[ 'WP-CLI', 'local sites' ],
];
const group = ( p: Page ) => p.getByRole( 'group', { name: 'Pick your app' } );

for ( const [ screen, url ] of Object.entries( SCREENS ) ) {
	test( `D26 ${ screen }: the same 8 tiles, names on one line, nothing from outside the site @mobile`, async ( { page } ) => {
		const outside: string[] = [];
		page.on( 'request', ( r ) => {
			if ( ! r.url().startsWith( 'http://localhost' ) && ! r.url().startsWith( 'data:' ) ) outside.push( r.url() );
		} );
		await page.goto( url );
		await expect( group( page ).getByRole( 'radio' ) ).toHaveCount( 8 );
		await expect( group( page ).locator( '.platform__name' ) ).toHaveText( TILES.map( ( t ) => t[ 0 ] ) );
		await expect( group( page ).locator( '.platform small' ) ).toHaveText( TILES.flatMap( ( t ) => t.slice( 1 ) ) );
		// Every name and subtitle line on one line, uncut; "formerly …" on its own line under the kind.
		const cut = await group( page ).locator( '.platform__name, .platform small' ).evaluateAll( ( els ) => els.filter( ( e ) => e.scrollWidth > e.clientWidth + 1 || e.getBoundingClientRect().height > 24 ).map( ( e ) => e.textContent ) );
		const fs = await group( page ).evaluate( ( f ) => { const c = getComputedStyle( f ); return [ c.borderTopWidth, c.paddingLeft, c.marginLeft ].join( ' ' ); } );
		expect( fs ).toBe( '0px 0px 0px' ); // no default fieldset frame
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

// ARCH: 8 tiles split evenly on both screens, never 3 per row: 4 (stacked, logo on top) at 1280, 2 at 960, 1 at 375.
for ( const [ w, cols ] of [ [ 1280, 4 ], [ 960, 2 ], [ 375, 1 ] ] as const ) {
	test( `D26 ${ w }: ${ cols } per row on both screens, no partial last row, no sideways scroll @mobile`, async ( { page } ) => {
		await page.setViewportSize( { width: w, height: 900 } );
		for ( const url of Object.values( SCREENS ) ) {
			await page.goto( url );
			await expect( group( page ).locator( '.platform' ) ).toHaveCount( 8 );
			const boxes = await group( page ).locator( '.platform' ).evaluateAll( ( els ) =>
				els.map( ( e ) => {
					const logo = e.querySelector( '.platform__logo' )!.getBoundingClientRect();
					const name = e.querySelector( '.platform__name' )!.getBoundingClientRect();
					return { top: Math.round( e.getBoundingClientRect().top ), stacked: logo.bottom <= name.top + 1 };
				} )
			);
			const rows = new Map< number, number >();
			for ( const b of boxes ) rows.set( b.top, ( rows.get( b.top ) ?? 0 ) + 1 );
			expect( [ ...rows.values() ], url ).toEqual( Array( 8 / cols ).fill( cols ) ); // every row full
			expect( boxes.every( ( b ) => b.stacked === ( cols === 4 ) ), url ).toBe( true ); // logo on top only at 4 per row
			expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
		}
	} );
}

// Owner (ARCH 2026-12-06): every logo is one colour, the tile's ink, in both looks and on the chosen tile too;
// forced colours: CanvasText. The real marks: the Claude spark on all 3 Claude tiles.
const LOGO_OF = [ 'claude', 'openai', 'claude', 'claude', 'grok', 'devin', 'vscode', 'wp' ];
for ( const look of [ 'light', 'dark', 'forced' ] as const ) {
	test( `D26 logos, ${ look }: each tile's logo fills with the ink colour`, async ( { page, browserName } ) => {
		test.skip( look === 'forced' && browserName !== 'chromium', 'forced-colors emulation is Chromium only' );
		if ( look === 'dark' ) await page.addInitScript( () => window.localStorage.setItem( 'flareo-admin-theme', 'dark' ) );
		if ( look === 'forced' ) await page.emulateMedia( { forcedColors: 'active' } );
		for ( const url of Object.values( SCREENS ) ) {
			await page.goto( url );
			const logos = group( page ).locator( '.platform__logo' );
			await expect( logos ).toHaveCount( 8 );
			const r = await group( page ).evaluate( ( g ) => {
				const probe = document.createElement( 'span' );
				probe.style.color = 'CanvasText';
				document.body.append( probe );
				const canvasText = getComputedStyle( probe ).color;
				probe.remove();
				const ink = getComputedStyle( g.closest( '.flareo-admin' )! ).getPropertyValue( '--flareo-a-ink' ).trim();
				const tiles = [ ...g.querySelectorAll( '.platform' ) ];
				return {
					canvasText,
					ink,
					// D36: the logo is a CSS mask filled with the tile's colour (a file in assets/brands/).
					fills: tiles.map( ( t ) => getComputedStyle( t.querySelector( '.platform__logo' )! ).backgroundColor ),
					inks: tiles.map( ( t ) => getComputedStyle( t.querySelector( '.platform__name' )! ).color ),
					paths: tiles.map( ( t ) => getComputedStyle( t.querySelector( '.platform__logo' )! ).getPropertyValue( '--logo' ) ),
					hidden: tiles.every( ( t ) => t.querySelector( '.platform__logo' )!.getAttribute( 'aria-hidden' ) === 'true' ),
				};
			} );
			expect( r.fills ).toEqual( r.inks ); // the logo is the name's colour on every tile, the chosen one too
			if ( look === 'forced' ) expect( new Set( r.fills ) ).toEqual( new Set( [ r.canvasText ] ) );
			else {
				const hex = r.ink.replace( '#', '' );
				const rgb = `rgb(${ [ 0, 2, 4 ].map( ( i ) => parseInt( hex.slice( i, i + 2 ), 16 ) ).join( ', ' ) })`;
				expect( new Set( r.fills ) ).toEqual( new Set( [ rgb ] ) );
			}
			// Same mark for the same brand, a different one per brand.
			const byBrand = new Map< string, Set< string > >();
			r.paths.forEach( ( p, i ) => byBrand.set( LOGO_OF[ i ], ( byBrand.get( LOGO_OF[ i ] ) ?? new Set() ).add( p ) ) );
			expect( [ ...byBrand.values() ].every( ( s ) => s.size === 1 ) ).toBe( true );
			expect( new Set( r.paths ).size ).toBe( 6 );
			expect( r.hidden ).toBe( true );
		}
	} );
}

// WPD #112 review: a login with a space or a quote is quoted for the shell, so the copied command works.
test( 'D26 WP-CLI: an unusual login is quoted in the command', async ( { page } ) => {
	await page.goto( `${ SCREENS.setup }&login=${ encodeURIComponent( "rio o'neil" ) }` );
	await group( page ).getByRole( 'radio', { name: 'WP-CLI' } ).check();
	await expect( page.locator( '.code-block__pre' ) ).toHaveText( "wp mcp-adapter serve --server=flareo --user='rio o'\\''neil'" );
	await page.goto( SCREENS.setup );
	await group( page ).getByRole( 'radio', { name: 'WP-CLI' } ).check();
	await expect( page.locator( '.code-block__pre' ) ).toHaveText( 'wp mcp-adapter serve --server=flareo --user=rio' );
} );

// Owner (via SMM): "Pick your app" sat right on the tiles on the MCP tab, and was indented. A legend isn't a flex
// item, so .field's gap skipped it: now 12 px to the tiles and no inset, on both screens.
for ( const [ name, url ] of [ [ 'MCP Server', '/?screen=mcp' ], [ 'setup wizard', '/?screen=setup&step=mcp' ] ] ) {
	test( `${ name }: "Pick your app" sits 12 px above the tiles, flush with the heading @mobile`, async ( { page } ) => {
		await page.goto( url );
		const g = page.getByRole( 'group', { name: 'Pick your app' } ).first();
		await expect( g ).toBeVisible();
		const m = await g.evaluate( ( el ) => {
			const l = el.querySelector( 'legend' )!.getBoundingClientRect();
			const t = el.querySelector( '.platform' )!.getBoundingClientRect();
			return { gap: Math.round( t.top - l.bottom ), indent: Math.round( l.left - el.getBoundingClientRect().left ) };
		} );
		expect( m ).toEqual( { gap: 12, indent: 0 } );
	} );
}
