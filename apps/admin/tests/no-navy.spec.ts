// D29 (owner; ARCH PLAN-MCP D29): palette v3 "Warm ink". No navy is left in the admin app, the PHP or the plugin's
// assets, and links (now ink, like body text) are underlined. The chat widget keeps its 1.0 colours in 1.1 (it would
// alter existing sites), so apps/widget is out of scope, and so is contrast.ts, which mirrors the widget's colours.
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join( dirname( fileURLToPath( import.meta.url ) ), '../../..' );
// The retired palette: the 1.0/1.1 navy family (band, inks, links, fills, borders) and its rgb() forms.
const NAVY = /#(0D1230|121939|141B3C|182046|1D2652|1F2A5C|222B5A|232C5E|29315C|2A3470|343F80|3949AB|565C78|7983B8|7C8199|AEB4D3|B7C0FF|C9CDE6|DFDBF2|ECE9F7|EEF0FA)\b|rgba?\(\s*(20,?\s*27,?\s*60|13,?\s*18,?\s*48)\b/i;
const ALLOWED = [ 'apps/admin/src/contrast.ts' ];
// A line may name a retired colour only to match old saved data (D33 clears the 1.0 widget defaults).
const ALLOW_LINE = /no-navy-ok:/;
const walk = ( dir: string ): string[] =>
	readdirSync( dir ).flatMap( ( f ) => {
		const p = join( dir, f );
		if ( /^(_orig|node_modules|vendor)$/.test( f ) ) return [];
		return statSync( p ).isDirectory() ? walk( p ) : /\.(tsx?|css|php|svg|html)$/.test( f ) ? [ p ] : [];
	} );

test( 'D29: no navy in apps/admin/src, includes or assets', () => {
	const hits = [ 'apps/admin/src', 'includes', 'assets' ]
		.flatMap( ( d ) => walk( join( ROOT, d ) ) )
		.map( ( f ) => relative( ROOT, f ) )
		.filter( ( f ) => ! ALLOWED.includes( f ) )
		.flatMap( ( f ) =>
			readFileSync( join( ROOT, f ), 'utf8' )
				.split( '\n' )
				.map( ( line, i ) => ( NAVY.test( line ) && ! ALLOW_LINE.test( line ) ? `${ f }:${ i + 1 }: ${ line.trim().slice( 0, 90 ) }` : '' ) )
				.filter( Boolean )
		);
	expect( hits ).toEqual( [] );
} );

for ( const look of [ 'light', 'dark' ] as const ) {
	test( `D29 ${ look }: links in text are underlined; axe colour contrast is clean on the main screens`, async ( { page } ) => {
		await page.addInitScript( ( l ) => window.localStorage.setItem( 'flareo-admin-theme', l ), look );
		for ( const url of [ '/?screen=mcp&tab=mcp', '/?screen=mcp&tab=providers&keys=anthropic&tested=ok&provider=anthropic', '/?screen=settings#agent', '/?screen=context' ] ) {
			await page.goto( url );
			await expect( page.locator( '.plugin__body' ) ).toBeVisible();
			await expect( page.locator( '.skeleton' ) ).toHaveCount( 0 );
			const plain = await page.locator( '.plugin__body p a:not([class]), .plugin__body li a:not([class])' ).evaluateAll( ( as ) => as.filter( ( a ) => a.getBoundingClientRect().width > 0 ).map( ( a ) => getComputedStyle( a ).textDecorationLine ) );
			expect( plain.every( ( d ) => d.includes( 'underline' ) ), url ).toBe( true );
			const r = await new AxeBuilder( { page } ).include( '.flareo-admin' ).withRules( [ 'color-contrast', 'link-in-text-block' ] ).analyze();
			expect( r.violations.map( ( v ) => `${ v.id }: ${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) }` ), url ).toEqual( [] );
		}
	} );
}
