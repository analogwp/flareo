// 1.1 D19 (DSGN ia-d19-spec; SMM 18 §9): Context (`page=flareo-context`), tabs Abilities · Skills · Rules;
// Skills and Rules are "Coming soon" cards in 1.1 (owner; SMM 18 §10). Abilities:
// every Flareo ability, grouped by area, with what it does (D20–D22: no access or Drafts only column; read abilities
// carry a Read tag); read-only, with
// search. D24: a category nav (chips ≤ 960, a select ≤ 600) with &cat=; the Other plugins' abilities card in the aside.
// With MCP Server off the registry isn't loaded (D11): an off card, and no other-plugins block.
// The abilities are the mock's example data (dev/mock-api.ts), not the real registry.
import { expect, test, type Page } from '@playwright/test';
import { choose, optionsOf } from './helpers/select';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=context${ query }` );
	await expect( p.locator( '.page-header__title' ) ).toBeVisible(); // D25: the tab's own heading
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posted = async ( p: Page, end: string ) => ( await calls( p ) ).filter( ( c ) => c.method !== 'GET' && c.path.split( '?' )[ 0 ].endsWith( end ) );
const table = ( p: Page ) => p.locator( 'table.abilities' );
const head = ( p: Page ) => p.locator( 'h3.ab-head__title' );
const search = ( p: Page ) => p.locator( '.ab-head input[type="search"]' );
const others = ( p: Page ) => p.locator( 'section.other-abilities' );
const nav = ( p: Page ) => p.getByRole( 'navigation', { name: 'Ability categories' } );
const rows = ( p: Page ) => table( p ).locator( 'tbody tr[data-ability]' );

test( 'Abilities: All, grouped by category in SMM\'s order; Read tag on reads; no access or Drafts only column; preloaded @mobile', async ( { page } ) => {
	await open( page );
	await expect( head( page ) ).toHaveText( 'All abilities17 abilities' );
	await expect( table( page ).locator( '.abilities__group' ) ).toHaveText( [ 'Posts & pages', 'Media', 'Menus', 'Users', 'Site info & settings', 'Plugins & themes', 'WooCommerce', 'AI Chatbot', 'Other plugins · Acme Forms', 'Other plugins · Woo Tools' ] );
	const del = table( page ).locator( 'tr[data-ability="flareo/post-delete"]' );
	await expect( del.locator( '.abilities__name' ) ).toHaveText( 'Delete for good' );
	await expect( del.locator( '.abilities__id' ) ).toHaveText( 'flareo/post-delete' );
	// D20/D21: two columns, nothing about access or drafts anywhere.
	await expect( table( page ).locator( 'thead th' ) ).toHaveText( [ 'Ability', 'What it does' ] );
	await expect( page.locator( '.flareo-admin' ) ).not.toContainText( /Drafts only|Access needed|Permanent/ );
	await expect( del.locator( '.badge' ) ).toHaveCount( 0 );
	// D22: a read ability carries a Read tag; screen readers hear "Read ability".
	const list = table( page ).locator( 'tr[data-ability="flareo/posts-list"]' );
	await expect( list.locator( '.abilities__tag' ) ).toHaveText( 'Read' );
	await expect( list.locator( 'th[scope="row"]' ) ).toContainText( 'Read ability' );
	await expect( table( page ).locator( '.abilities__tag' ) ).toHaveCount( 6 ); // the mock's read abilities
	// Read-only: no links or fields in the list (More only opens a long description).
	await expect( table( page ).locator( 'a, input, button:not(.ab-more)' ) ).toHaveCount( 0 );
	// The first paint asked for nothing the page didn't preload.
	expect( ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ) ).toEqual( [] );
} );

test( 'D24 nav: All first, categories with counts (0 hidden), Other plugins with a row per plugin; read out with the count', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page );
	const items = nav( page ).locator( 'a.ab-nav__item' );
	await expect( items.locator( '.ab-nav__name' ) ).toHaveText( [ 'All', 'Posts & pages', 'Media', 'Menus', 'Users', 'Site info & settings', 'Plugins & themes', 'WooCommerce', 'AI Chatbot', 'Other plugins', 'Acme Forms', 'Woo Tools' ] );
	await expect( items.locator( '.ab-nav__count' ) ).toHaveText( [ '17', '6', '1', '1', '1', '1', '1', '1', '2', '3', '2', '1' ] );
	await expect( nav( page ).getByRole( 'link', { name: 'Posts & pages, 6 abilities' } ) ).toBeVisible();
	await expect( nav( page ).getByRole( 'link', { name: 'Media, 1 ability' } ) ).toBeVisible();
	await expect( nav( page ).getByRole( 'link', { name: /^All, 17 abilities$/ } ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( nav( page ).locator( 'li.ab-nav__sub' ) ).toHaveCount( 2 );
	await expect( nav( page ).getByRole( 'link', { name: 'Comments, ' } ) ).toHaveCount( 0 ); // no comment abilities here
	await expect( nav( page ).getByRole( 'link', { name: 'Users, 1 ability' } ) ).toHaveAttribute( 'href', /page=flareo-context&tab=abilities&cat=users$/ );
} );

test( 'D24 choosing a category: the table narrows, focus moves to its heading, &cat= in the URL, Back works, reload keeps it', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page );
	await nav( page ).getByRole( 'link', { name: 'Posts & pages, 6 abilities' } ).click();
	await expect( head( page ) ).toHaveText( 'Posts & pages6 abilities' );
	await expect( head( page ) ).toBeFocused();
	await expect( rows( page ) ).toHaveCount( 6 );
	await expect( table( page ).locator( '.abilities__group' ) ).toHaveCount( 0 );
	await expect( page ).toHaveURL( /cat=posts/ );
	await expect( nav( page ).getByRole( 'link', { name: 'Posts & pages, 6 abilities' } ) ).toHaveAttribute( 'aria-current', 'page' );
	await nav( page ).getByRole( 'link', { name: 'Acme Forms, 2 abilities' } ).click();
	await expect( rows( page ) ).toHaveText( [ /Find form entries/, /Delete an entry/ ] );
	await page.goBack();
	await expect( head( page ) ).toHaveText( 'Posts & pages6 abilities' );
	await page.reload();
	await expect( head( page ) ).toHaveText( 'Posts & pages6 abilities' );
	// Other plugins groups by plugin.
	await nav( page ).getByRole( 'link', { name: 'Other plugins, 3 abilities' } ).click();
	await expect( table( page ).locator( '.abilities__group' ) ).toHaveText( [ 'Acme Forms', 'Woo Tools' ] );
	// An unknown category falls back to All.
	await open( page, '&cat=nope' );
	await expect( head( page ) ).toHaveText( 'All abilities17 abilities' );
	await expect( page ).not.toHaveURL( /cat=/ );
} );

test( 'D24 search: scoped to the category; label, id and description, case and accents ignored; no match offers all', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page );
	await expect( search( page ) ).toHaveAttribute( 'placeholder', 'Search abilities…' );
	await search( page ).fill( 'TRASH' );
	await expect( rows( page ) ).toHaveCount( 1 );
	await expect( page.locator( '.ab-results' ) ).toHaveText( '1 result' );
	await expect( table( page ).locator( '.abilities__group' ) ).toHaveText( [ 'Posts & pages' ] );
	await search( page ).fill( 'woo-products' ); // the id
	await expect( rows( page ) ).toHaveCount( 1 );
	await search( page ).fill( 'navigatión' ); // accents ignored, from the description
	await expect( table( page ).locator( 'tr[data-ability="flareo/menu-items-update"]' ) ).toBeVisible();
	// In a category the search stays inside it.
	await search( page ).fill( 'trash' );
	await nav( page ).getByRole( 'link', { name: 'Users, 1 ability' } ).click();
	await expect( search( page ) ).toHaveAttribute( 'placeholder', 'Search Users…' );
	await expect( search( page ) ).toHaveValue( 'trash' );
	await expect( page.locator( '.ab-empty__title' ) ).toHaveText( 'No matches in Users.' );
	await expect( page.locator( '.ab-results' ) ).toHaveText( 'No matches' );
	await expect( page.locator( '.ab-results' ) ).toHaveAttribute( 'role', 'status' );
	await page.getByRole( 'button', { name: 'Search all abilities' } ).click();
	await expect( head( page ) ).toHaveText( 'All abilities17 abilities' );
	await expect( rows( page ) ).toHaveCount( 1 ); // the query is kept
	await search( page ).fill( 'zzz' );
	await expect( page.locator( '.ab-empty__title' ) ).toHaveText( 'No matches' );
} );

test( 'D24 More / Less: only on a description that is really clamped', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page, '&cat=other-woo-tools' );
	const row = table( page ).locator( 'tr[data-ability="woo-tools/report-get"]' );
	const more = row.getByRole( 'button', { name: 'More' } );
	await expect( more ).toHaveAttribute( 'aria-expanded', 'false' );
	await more.click();
	await expect( row.getByRole( 'button', { name: 'Less' } ) ).toHaveAttribute( 'aria-expanded', 'true' );
	// Every row: a More button exactly when its description is cut off (font-independent: CI's Linux fonts wrap differently).
	await open( page, '&cat=posts' );
	await expect( rows( page ).first() ).toBeVisible();
	const mismatched = await table( page ).locator( 'tbody tr[data-ability]' ).evaluateAll( ( trs ) =>
		trs.filter( ( tr ) => {
			const clamp = tr.querySelector( '.ab-clamp' ) as HTMLElement | null;
			const cut = !! clamp && clamp.scrollHeight > clamp.clientHeight + 1;
			return cut !== !! tr.querySelector( '.ab-more' );
		} ).map( ( tr ) => tr.getAttribute( 'data-ability' ) )
	);
	expect( mismatched ).toEqual( [] );
} );

test( 'D24 a category emptied while open: unticking its plugin keeps it with 0 and says why; Show all abilities', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page, '&cat=other-acme-forms' );
	await expect( rows( page ) ).toHaveCount( 2 );
	await others( page ).getByRole( 'checkbox', { name: /Acme Forms/ } ).uncheck();
	await expect( page.locator( '.ab-empty__title' ) ).toHaveText( 'No abilities in Acme Forms right now.' );
	await expect( page.locator( '.ab-empty' ) ).toContainText( 'Acme Forms isn’t allowed in Other plugins’ abilities any more.' );
	await expect( nav( page ).getByRole( 'link', { name: 'Acme Forms, 0 abilities' } ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( nav( page ).getByRole( 'link', { name: 'All, 15 abilities' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Show all abilities' } ).click();
	await expect( head( page ) ).toHaveText( 'All abilities15 abilities' );
	await expect( nav( page ).locator( '.ab-nav__name', { hasText: 'Acme Forms' } ) ).toHaveCount( 0 );
	// The whole switch off while an Other plugins category is open.
	await open( page, '&cat=other-woo-tools' );
	await others( page ).locator( 'label.toggle' ).filter( { hasText: /^Other plugins’ abilities/ } ).click();
	await expect( page.locator( '.ab-empty' ) ).toContainText( 'Other plugins’ abilities are turned off.' );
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
	await expect( page.locator( '.toast' ).last() ).toContainText( 'Acme Forms’s abilities are hidden from apps.' );
	await expect( list.getByRole( 'checkbox', { name: /Acme Forms/ } ) ).not.toBeChecked();
	expect( ( await posted( page, '/admin/mcp/others' ) ).map( ( c ) => c.data ) ).toEqual( [ { sources: { 'acme-forms': false } } ] );
} );

test( 'Other plugins\' abilities: off hides the list and keeps the choices; empty when none share; hidden for non-admins', async ( { page } ) => {
	await open( page );
	await others( page ).locator( 'label.toggle' ).filter( { hasText: /^Other plugins’ abilities/ } ).click();
	await expect( page.locator( '.toast' ).last() ).toContainText( 'Other plugins’ abilities are off.' );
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

// D24 layout (DSGN ia-d19 reference/context.css): ≥ 1200 nav · table · aside; 961–1199 the aside under the table;
// ≤ 960 the nav is a chip row; ≤ 600 a select.
const main = ( p: Page ) => p.locator( '.ab-main' );
const aside = ( p: Page ) => p.getByRole( 'complementary', { name: 'Other plugins’ abilities' } );
const box = async ( l: ReturnType< Page[ 'locator' ] > ) => ( await l.boundingBox() )!;
const sideways = ( p: Page ) => p.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );

test( 'D24 1440: three columns, nav 200 · table · aside 280, tops aligned', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page );
	await expect( others( page ) ).toBeVisible();
	const n = await box( nav( page ) );
	const m = await box( main( page ) );
	const a = await box( aside( page ) );
	expect( Math.round( n.width ) ).toBe( 200 );
	expect( m.x ).toBeGreaterThan( n.x + n.width );
	expect( a.x ).toBeGreaterThan( m.x + m.width );
	expect( Math.round( a.width ) ).toBe( 280 );
	expect( Math.abs( a.y - m.y ) ).toBeLessThan( 1 );
	expect( Math.abs( n.y - m.y ) ).toBeLessThan( 1 );
	await expect( nav( page ) ).toHaveCSS( 'position', 'sticky' );
	await expect( page.locator( '#flareo-ab-cat' ) ).toBeHidden();
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
} );

test( 'D24 1100: the nav stays left, the aside drops under the table', async ( { page } ) => {
	await page.setViewportSize( { width: 1100, height: 900 } );
	await open( page );
	await expect( others( page ) ).toBeVisible();
	const n = await box( nav( page ) );
	const m = await box( main( page ) );
	const a = await box( aside( page ) );
	expect( Math.round( n.width ) ).toBe( 184 );
	expect( a.y ).toBeGreaterThanOrEqual( m.y + m.height );
	expect( Math.round( a.x ) ).toBe( Math.round( m.x ) );
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
} );

test( 'D24 960: the nav is one scrolling chip row above the table; the page never scrolls sideways', async ( { page } ) => {
	await page.setViewportSize( { width: 960, height: 900 } );
	await open( page );
	await expect( others( page ) ).toBeVisible();
	const items = nav( page ).locator( 'a.ab-nav__item' );
	const first = await box( items.first() );
	const second = await box( items.nth( 1 ) );
	expect( Math.abs( first.y - second.y ) ).toBeLessThan( 1 ); // one row
	const n = await box( nav( page ) );
	const m = await box( main( page ) );
	const a = await box( aside( page ) );
	expect( m.y ).toBeGreaterThan( n.y + n.height - 1 );
	expect( a.y ).toBeGreaterThanOrEqual( m.y + m.height );
	expect( await nav( page ).evaluate( ( el ) => el.scrollWidth > el.clientWidth ) ).toBe( true ); // the row scrolls, not the page
	await expect( nav( page ) ).toHaveCSS( 'position', 'relative' );
	expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
} );

test( 'D24 375: the Category select replaces the chips; choosing one narrows the table and keeps &cat= @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 375, height: 812 } );
	await open( page );
	await expect( nav( page ) ).toBeHidden();
	const select = page.locator( '#flareo-ab-cat' ); // the D16 Select
	await expect( select ).toBeVisible();
	await expect( select ).toHaveAccessibleName( 'Category All (17)' ); // the label and the value, as a native select
	await expect( select ).toHaveAttribute( 'data-value', 'all' );
	const labels = await optionsOf( select );
	expect( labels ).toHaveLength( 12 );
	expect( labels[ 0 ] ).toBe( 'All (17)' );
	// Each plugin is an indented sub-row under Other plugins.
	await select.click();
	const subs = page.locator( '[role="listbox"] .select__option--sub' );
	await expect( subs ).not.toHaveCount( 0 );
	expect( await subs.evaluateAll( ( els ) => els.every( ( el ) => el.previousElementSibling?.matches( '.select__option--sub, [data-value="other"]' ) ) ) ).toBe( true );
	await page.keyboard.press( 'Escape' );
	await choose( select, 'users' );
	await expect( head( page ) ).toHaveText( 'Users1 ability' );
	await expect( page ).toHaveURL( /cat=users/ );
	for ( const w of [ 375, 320 ] ) {
		await page.setViewportSize( { width: w, height: 812 } );
		expect( await sideways( page ) ).toBeLessThanOrEqual( 0 );
	}
} );

test( 'D24: MCP off is the off card, full width, no nav or aside; an editor gets the nav and table but no aside', async ( { page } ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );
	await open( page );
	await expect( others( page ) ).toBeVisible();
	const withAside = await box( main( page ) );
	await open( page, '&mcp=off' );
	await expect( page.locator( '.ab-layout' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'complementary' ) ).toHaveCount( 0 );
	await open( page, '&role=editor' );
	await expect( table( page ) ).toBeVisible();
	await expect( nav( page ) ).toBeVisible();
	await expect( page.getByRole( 'complementary' ) ).toHaveCount( 0 );
	const m = await box( main( page ) );
	expect( m.width ).toBeGreaterThan( withAside.width + 250 ); // the table takes the aside's room
} );
