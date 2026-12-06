// 1.1 D19 (DSGN ia-d19-spec; SMM 18 §9): Context (`page=flareo-context`), tabs Abilities · Skills · Rules;
// Skills and Rules are "Coming soon" cards in 1.1 (owner; SMM 18 §10). Abilities:
// every Flareo ability, grouped by area, with what it does (D20–D22: no access or Drafts only column; read abilities
// carry a Read tag); read-only, with
// search. Below, the Other plugins' abilities switch and list (moved from MCP Server → Safety), for administrators.
// With MCP Server off the registry isn't loaded (D11): an off card, and no other-plugins block.
// The abilities are the mock's example data (dev/mock-api.ts), not the real registry.
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=context${ query }` );
	await expect( p.getByRole( 'heading', { name: 'Context', level: 2 } ) ).toBeVisible();
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posted = async ( p: Page, end: string ) => ( await calls( p ) ).filter( ( c ) => c.method !== 'GET' && c.path.split( '?' )[ 0 ].endsWith( end ) );
const table = ( p: Page ) => p.locator( 'table.abilities' );
const count = ( p: Page ) => p.locator( '.abilities__count' );
const search = ( p: Page ) => p.getByRole( 'searchbox', { name: 'Search abilities' } );
const others = ( p: Page ) => p.locator( 'section.other-abilities' );

test( 'Abilities: grouped in SMM\'s order, each with what it does; Read tag on reads; no access or Drafts only column; preloaded @mobile', async ( { page } ) => {
	await open( page );
	await expect( count( page ) ).toHaveText( '14 abilities' );
	await expect( table( page ).locator( '.abilities__group' ) ).toHaveText( [ 'Posts and pages', 'SEO', 'WooCommerce products', 'Media', 'Categories, tags, menus and comments', 'Plugins and themes', 'Site info and settings', 'Chatbot' ] );
	const del = table( page ).locator( 'tr[data-ability="flareo/post-delete"]' );
	await expect( del.locator( '.abilities__name' ) ).toHaveText( 'Delete for good' );
	await expect( del.locator( '.abilities__id' ) ).toHaveText( 'flareo/post-delete' );
	// D20/D21: two columns, nothing about access or drafts anywhere.
	await expect( table( page ).locator( 'thead th' ) ).toHaveText( [ 'Ability', 'What it does' ] );
	await expect( page.locator( '.flareo-admin' ) ).not.toContainText( /Drafts only|Access needed|Permanent/ );
	await expect( del.locator( '.badge' ) ).toHaveCount( 0 );
	const create = table( page ).locator( 'tr[data-ability="flareo/post-create"]' );
	await expect( create.locator( '.abilities__desc' ) ).toHaveText( 'Create a post, page or other content type, as a draft or published, scheduled, pending or private.' );
	await expect( create.locator( '.abilities__tag' ) ).toHaveCount( 0 );
	// D22: a read ability carries a Read tag; screen readers hear "Read ability".
	const list = table( page ).locator( 'tr[data-ability="flareo/posts-list"]' );
	await expect( list.locator( '.abilities__tag' ) ).toHaveText( 'Read' );
	await expect( list.locator( 'th[scope="row"]' ) ).toContainText( 'Read ability' );
	await expect( table( page ).locator( '.abilities__tag' ) ).toHaveCount( 4 ); // the mock's four read abilities
	// Read-only: no links or buttons in the list.
	await expect( table( page ).locator( 'a, button, input' ) ).toHaveCount( 0 );
	// The first paint asked for nothing the page didn't preload.
	expect( ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ) ).toEqual( [] );
} );

test( 'Abilities search: label, id and description, case and accents ignored; empty groups hide; No matches', async ( { page } ) => {
	await open( page );
	await search( page ).fill( 'TRASH' );
	await expect( table( page ).locator( 'tbody tr[data-ability]' ) ).toHaveCount( 1 );
	await expect( count( page ) ).toHaveText( '1 ability' );
	await expect( table( page ).locator( '.abilities__group' ) ).toHaveText( [ 'Posts and pages' ] );
	await search( page ).fill( 'woo-products' ); // the id
	await expect( table( page ).locator( 'tbody tr[data-ability]' ) ).toHaveCount( 1 );
	await search( page ).fill( 'navigatión' ); // accents ignored, from the description
	await expect( table( page ).locator( 'tr[data-ability="flareo/menu-items-update"]' ) ).toBeVisible();
	await search( page ).fill( 'zzz' );
	await expect( page.locator( '.abilities-empty' ) ).toHaveText( 'No matches' );
	await expect( count( page ) ).toHaveText( 'No matches' );
	await expect( count( page ) ).toHaveAttribute( 'aria-live', 'polite' );
} );

test( 'Other plugins\' abilities (moved from Safety): sorted, with what each can do; unticking one saves only that plugin @mobile', async ( { page } ) => {
	await open( page );
	await expect( others( page ).getByRole( 'heading', { name: 'Other plugins’ abilities' } ) ).toBeVisible();
	await expect( others( page ).getByRole( 'checkbox', { name: /Other plugins’ abilities/ } ) ).toBeChecked();
	await expect( others( page ) ).toContainText( 'Apps use them under the same Read and Edit access. Flareo AI can’t undo their changes.' );
	const list = others( page ).getByRole( 'group', { name: 'Plugins whose abilities apps can use' } );
	await expect( list.locator( '.plugin-list__name' ) ).toHaveText( [ 'Acme Forms', 'SEO Kit', 'Woo Tools' ] );
	await expect( list.locator( '.plugin-list__meta' ) ).toHaveText( [ '4 abilities · 2 make changes', '1 ability · 1 makes changes', '3 abilities · read-only' ] );
	await list.getByRole( 'checkbox', { name: /Acme Forms/ } ).uncheck();
	await expect( page.locator( '.toast' ) ).toContainText( 'Acme Forms’s abilities are hidden from apps.' );
	await expect( list.getByRole( 'checkbox', { name: /Acme Forms/ } ) ).not.toBeChecked();
	expect( ( await posted( page, '/admin/mcp/others' ) ).map( ( c ) => c.data ) ).toEqual( [ { sources: { 'acme-forms': false } } ] );
} );

test( 'Other plugins\' abilities: off hides the list and keeps the choices; empty when none share; hidden for non-admins', async ( { page } ) => {
	await open( page );
	await others( page ).locator( 'label.toggle' ).filter( { hasText: /^Other plugins’ abilities/ } ).click();
	await expect( page.locator( '.toast' ) ).toContainText( 'Other plugins’ abilities are off.' );
	await expect( others( page ).getByRole( 'group' ) ).toHaveCount( 0 );
	await expect( others( page ) ).toContainText( 'Your plugin choices are kept for when you turn it back on' );
	expect( ( await posted( page, '/admin/mcp/others' ) ).map( ( c ) => c.data ) ).toEqual( [ { enabled: false } ] );

	await open( page, '&others=0' );
	await expect( others( page ).locator( '.plugin-list__empty' ) ).toHaveText( 'No other plugin on this site shares abilities yet.' );

	await open( page, '&role=editor' );
	await expect( table( page ) ).toBeVisible();
	await expect( others( page ) ).toHaveCount( 0 );
} );

test( 'MCP Server off: an off card instead of the list, no other-plugins block, and no module requests @mobile', async ( { page } ) => {
	await open( page, '&mcp=off' );
	await expect( page.getByRole( 'heading', { name: 'MCP Server is turned off' } ) ).toBeVisible();
	await expect( page.getByText( 'Turn on MCP Server to see and use abilities: what your AI apps can do on this site, at the access you give each app.' ) ).toBeVisible();
	await expect( table( page ) ).toHaveCount( 0 );
	await expect( others( page ) ).toHaveCount( 0 );
	expect( ( await calls( page ) ).filter( ( c ) => c.path.includes( '/admin/mcp' ) || c.path.includes( '/context/abilities' ) ) ).toEqual( [] );
} );

test( '375: each ability is a block (name and Read tag, then what it does); no sideways scroll @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 375, height: 812 } );
	await open( page );
	const row = table( page ).locator( 'tr[data-ability="flareo/posts-list"]' );
	const name = ( await row.locator( '.abilities__name' ).boundingBox() )!;
	const tag = ( await row.locator( '.abilities__tag' ).boundingBox() )!;
	const desc = ( await row.locator( '.abilities__desc' ).boundingBox() )!;
	expect( tag.y ).toBeLessThan( name.y + name.height ); // in the name line
	expect( desc.y ).toBeGreaterThan( name.y + name.height - 1 );
	await expect( page.locator( 'table.abilities thead' ) ).toHaveCSS( 'position', 'absolute' ); // kept for screen readers
	for ( const w of [ 375, 320 ] ) {
		await page.setViewportSize( { width: w, height: 812 } );
		expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
	}
} );

test( 'Context tabs: Abilities · Skills · Rules, Abilities by default @mobile', async ( { page } ) => {
	await open( page );
	const nav = page.getByRole( 'navigation', { name: 'Context' } );
	await expect( nav.getByRole( 'link' ) ).toHaveText( [ 'Abilities', 'Skills', 'Rules' ] );
	await expect( nav.getByRole( 'link', { name: 'Abilities' } ) ).toHaveAttribute( 'aria-current', 'page' );
	for ( const t of [ 'abilities', 'skills', 'rules' ] ) {
		await expect( nav.getByRole( 'link', { name: t[ 0 ].toUpperCase() + t.slice( 1 ) } ) ).toHaveAttribute( 'href', new RegExp( `page=flareo-context&tab=${ t }$` ) );
	}
	await expect( table( page ) ).toBeVisible();
	await expect( page.locator( '.coming-soon' ) ).toHaveCount( 0 );
	expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
} );

for ( const [ tab, title, line ] of [
	[ 'skills', 'Skills', 'Skills will be reusable instructions your AI can use for common jobs on this site.' ],
	[ 'rules', 'Rules', 'Rules will be site-wide guidance for the AI on this site, such as your voice and things to avoid.' ],
] ) {
	test( `Context → ${ title }: a Coming soon card, no controls, no requests @mobile`, async ( { page } ) => {
		await open( page, `&tab=${ tab }&preload=0` );
		const nav = page.getByRole( 'navigation', { name: 'Context' } );
		await expect( nav.getByRole( 'link', { name: title } ) ).toHaveAttribute( 'aria-current', 'page' );
		const card = page.getByRole( 'region', { name: title } );
		await expect( card ).toBeVisible();
		await expect( card.locator( '.badge' ) ).toHaveText( 'Coming soon' );
		await expect( card.locator( '.coming-soon__text' ) ).toHaveText( line );
		await expect( card.locator( 'a, button, input, select, textarea' ) ).toHaveCount( 0 );
		await expect( table( page ) ).toHaveCount( 0 );
		await expect( others( page ) ).toHaveCount( 0 );
		expect( ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ) ).toEqual( [] );
		expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
	} );
}

// D23: the other plugins' card sits in a right sidebar (Knowledge's columns); ≤ 960 px it drops below the list.
const main = ( p: Page ) => p.locator( '.context-columns > .columns__main' );
const aside = ( p: Page ) => p.getByRole( 'complementary', { name: 'Other plugins’ abilities' } );
test( 'D23 1280: Other plugins\' abilities in the right sidebar, tops aligned', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await open( page );
	await expect( aside( page ).locator( 'section.other-abilities' ) ).toBeVisible();
	const m = ( await main( page ).boundingBox() )!;
	const a = ( await aside( page ).boundingBox() )!;
	expect( a.x ).toBeGreaterThanOrEqual( m.x + m.width );
	expect( Math.abs( a.y - m.y ) ).toBeLessThan( 1 );
	expect( Math.round( a.width ) ).toBe( 300 );
	await expect( main( page ).locator( 'table.abilities' ) ).toBeVisible();
	expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
} );

test( 'D23 960: the sidebar drops below the list, full width; list first in reading order', async ( { page } ) => {
	await page.setViewportSize( { width: 960, height: 900 } );
	await open( page );
	await expect( aside( page ).locator( 'section.other-abilities' ) ).toBeVisible();
	const m = ( await main( page ).boundingBox() )!;
	const a = ( await aside( page ).boundingBox() )!;
	expect( a.y ).toBeGreaterThanOrEqual( m.y + m.height );
	expect( Math.round( a.width ) ).toBe( Math.round( m.width ) );
	expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
} );

test( 'D23: MCP off is full width with no sidebar; an editor gets no sidebar either', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await open( page, '&mcp=off' );
	await expect( page.locator( '.columns' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'complementary' ) ).toHaveCount( 0 );
	await open( page, '&role=editor' );
	await expect( table( page ) ).toBeVisible();
	await expect( page.locator( '.context-columns' ) ).toHaveCount( 0 );
} );
