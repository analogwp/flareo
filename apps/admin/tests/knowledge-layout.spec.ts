// 1.1 D17 (DSGN design/knowledge/knowledge-spec.md): on AI Chatbot → Knowledge the entries come first and the Search
// index is a compact card in a right sidebar (the .columns of MCP Server → Connect); ≤ 960 px it drops below the
// entries. ≤ 600 px the entries table keeps Title and Status, and Source, Length and Updated show under the title.
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, width: number ) => {
	await p.setViewportSize( { width, height: 900 } );
	await p.goto( '/?screen=knowledge' );
	await expect( p.locator( '.list-table__primary' ).first() ).toBeVisible();
	await expect( aside( p ).locator( '.facts' ) ).toBeVisible();
};
const main = ( p: Page ) => p.locator( '.knowledge-columns > .columns__main' );
const aside = ( p: Page ) => p.getByRole( 'complementary', { name: 'Search index' } );
const box = async ( p: Page, l: ReturnType< typeof main > ) => ( await l.boundingBox() )!;
/** Each fact's box (boundingBox per item: evaluateAll crashes Firefox's page here). */
const facts = async ( p: Page ) => Promise.all( ( await aside( p ).locator( '.facts__item' ).all() ).map( async ( l ) => ( await l.boundingBox() )! ) );
const sideways = ( p: Page ) => p.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );

test( '1280: the Search index sits right of the entries, facts stacked, Rebuild full width', async ( { page } ) => {
	await open( page, 1280 );
	const m = await box( page, main( page ) );
	const a = await box( page, aside( page ) );
	expect( a.x ).toBeGreaterThanOrEqual( m.x + m.width );
	expect( a.y ).toBeLessThan( m.y + 1 ); // tops line up
	expect( Math.round( a.width ) ).toBe( 300 );
	// The entries' heading and warning are in main, the index card in the aside; nothing removed.
	await expect( main( page ).getByRole( 'heading', { name: 'Knowledge', level: 2 } ) ).toBeVisible();
	await expect( main( page ).locator( '.notice--warning' ) ).toContainText( 'Active entries go to your AI provider' );
	await expect( aside( page ).getByRole( 'heading', { name: 'Search index' } ) ).toBeVisible();
	await expect( aside( page ).locator( '.facts dt' ) ).toHaveText( [ 'Sections', 'Embeddings', 'Whole site', 'Last built' ] );
	// Stacked: every fact starts at the same x, one under the other.
	const xs = ( await facts( page ) ).map( ( b ) => Math.round( b.x ) );
	expect( new Set( xs ).size ).toBe( 1 );
	const card = await box( page, aside( page ).locator( '.index-status' ) );
	const rebuild = await box( page, aside( page ).getByRole( 'button', { name: 'Rebuild now' } ) );
	expect( Math.round( rebuild.width ) ).toBe( Math.round( card.width ) );
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
} );

test( '960: the Search index drops below the entries, full width, facts side by side', async ( { page } ) => {
	await open( page, 960 );
	const m = await box( page, main( page ) );
	const a = await box( page, aside( page ) );
	expect( a.y ).toBeGreaterThanOrEqual( m.y + m.height );
	expect( Math.round( a.width ) ).toBe( Math.round( m.width ) );
	const ys = ( await facts( page ) ).map( ( b ) => Math.round( b.y ) );
	expect( new Set( ys ).size ).toBeLessThan( ys.length ); // at least two on one line
	// Keyboard and reading order: entries first.
	const order = await page.evaluate( () => {
		const h = [ ...document.querySelectorAll( 'h2' ) ].map( ( e ) => e.textContent );
		return [ h.indexOf( 'Knowledge' ), h.indexOf( 'Search index' ) ];
	} );
	expect( order[ 0 ] ).toBeLessThan( order[ 1 ] );
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
} );

test( '375: Title and Status only; source, length and updated under the title; facts stacked @mobile', async ( { page } ) => {
	await open( page, 375 );
	const head = page.locator( '.knowledge-table-wrap thead th' );
	await expect( head.filter( { visible: true } ) ).toHaveText( [ 'Title', 'Status' ] );
	const first = page.locator( '.knowledge-table-wrap tbody tr' ).first();
	await expect( first.locator( '.knowledge__row-meta' ) ).toBeVisible();
	await expect( first.locator( '.knowledge__row-meta' ) ).toContainText( /words? · / );
	// The title has room: not one word per line.
	const title = await box( page, first.locator( 'td' ).nth( 1 ) );
	expect( title.width ).toBeGreaterThan( 150 );
	const xs = ( await facts( page ) ).map( ( b ) => Math.round( b.x ) );
	expect( new Set( xs ).size ).toBe( 1 );
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
	// Linux CI fonts run wider: the header buttons and the search row still fit at 320.
	await page.setViewportSize( { width: 320, height: 900 } );
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
	// Wider screens show the columns and not the line under the title.
	await page.setViewportSize( { width: 1280, height: 900 } );
	await expect( first.locator( '.knowledge__row-meta' ) ).toBeHidden();
	await expect( head.filter( { visible: true } ) ).toHaveCount( 5 );
} );
