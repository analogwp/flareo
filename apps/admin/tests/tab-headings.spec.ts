// 1.1 D25 (owner; ARCH PLAN-MCP D25; SMM 18 §11): on a tabbed page the active tab owns the heading and lead. No
// "Connections" or "Context" page heading (the WP menu and the tab bar say it); one h2 per tab, named as the tab.
import { expect, test } from '@playwright/test';

const TABS = [
	{ url: '/?screen=mcp&tab=mcp', name: 'MCP Server', lead: 'Approve the AI apps that can work on this site, choose Read, Edit or both, and revoke any time.' },
	{ url: '/?screen=mcp&tab=providers', name: 'API Providers', lead: 'Your AI keys, in one place. Each feature picks one of these providers and its own model; the keys stay on this site, encrypted.' },
	{ url: '/?screen=mcp&tab=changes', name: 'Change log', lead: 'Every change your AI apps made on this site, before and after, with Undo for most of them.' },
	{ url: '/?screen=context&tab=abilities', name: 'Abilities', lead: 'Everything AI apps can do on this site, limited by each app\'s Read and Edit access and its user\'s role.' },
	{ url: '/?screen=context&tab=skills', name: 'Skills', lead: 'How-to guides your AI apps load when a job calls for them. Write one once, and every app does it your way.' },
	{ url: '/?screen=context&tab=rules', name: 'Rules', lead: 'Short instructions every AI app follows on this site: your voice, your conventions, what to avoid.' },
];

for ( const t of TABS ) {
	test( `D25 ${ t.name }: one page heading, the tab's name, with its own lead @mobile`, async ( { page } ) => {
		await page.goto( t.url );
		const h2 = page.locator( '#flareo-admin' ).getByRole( 'heading', { level: 2 } );
		await expect( h2 ).toHaveCount( 1 );
		await expect( h2 ).toHaveText( t.name );
		await expect( page.locator( '.page-header__lead' ) ).toHaveText( t.lead );
		await expect( page.locator( '.page-header' ) ).toHaveCount( 1 );
		for ( const parent of [ 'Connections', 'Context' ] ) {
			await expect( page.getByRole( 'heading', { name: parent, exact: true } ) ).toHaveCount( 0 );
		}
		// A heading the tab bar already shows isn't repeated lower down (cards stay h3, named differently).
		await expect( page.getByRole( 'heading', { name: t.name, exact: true } ) ).toHaveCount( 1 );
	} );
}

test( 'D25 MCP Server off: the tab keeps its own heading over the off card', async ( { page } ) => {
	await page.goto( '/?screen=mcp&tab=mcp&mcp=off' );
	await expect( page.locator( '#flareo-admin' ).getByRole( 'heading', { level: 2 } ) ).toHaveText( [ 'MCP Server' ] );
	await expect( page.getByRole( 'heading', { name: 'Connections', exact: true } ) ).toHaveCount( 0 );
} );

test( 'D25 "nothing passes through AnalogWP" appears once on MCP Server, in the URL help line', async ( { page } ) => {
	await page.goto( '/?screen=mcp&tab=mcp' );
	await expect( page.getByText( /nothing passes through AnalogWP/i ) ).toHaveCount( 1 );
	await expect( page.locator( '.field__hint', { hasText: /nothing passes through AnalogWP/i } ) ).toHaveCount( 1 );
} );

// D25 (owner, Change log): one toolbar row, status pills left, filters right; wrapped filters flush left; ≤ 600 stacked.
const box = async ( p: import( '@playwright/test' ).Page, sel: string ) => ( await p.locator( sel ).first().boundingBox() )!;
test( 'D25 Change log 1280: pills and filters share one row, flush with the heading; the empty state is centred', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.goto( '/?screen=mcp&tab=changes&changes=0' );
	await expect( page.locator( '.empty-state' ) ).toBeVisible();
	const [ title, pills, filter, button, empty, area ] = await Promise.all( [ '.page-header__title', '.views', '.filters .select__trigger', '.filters .button', '.empty-state', '.list-toolbar' ].map( ( s ) => box( page, s ) ) );
	expect( Math.abs( pills.y - filter.y ) ).toBeLessThanOrEqual( 2 );
	expect( Math.abs( pills.height - filter.height ) ).toBeLessThanOrEqual( 1 );
	expect( Math.abs( button.y - filter.y ) ).toBeLessThanOrEqual( 2 );
	expect( Math.abs( title.x - pills.x ) ).toBeLessThanOrEqual( 1 );
	expect( Math.abs( button.x + button.width - ( area.x + area.width ) ) ).toBeLessThanOrEqual( 1 ); // filters end at the right edge
	expect( Math.abs( empty.x + empty.width / 2 - ( area.x + area.width / 2 ) ) ).toBeLessThanOrEqual( 4 );
	await expect( page.locator( '.empty-state__description' ) ).toHaveText( 'When a connected AI app changes something on this site, it shows up here. Most changes can be undone.' );
} );

for ( const w of [ 960, 760 ] ) {
	test( `D25 Change log ${ w }: one row when it fits, otherwise the filters wrap under the pills, flush left`, async ( { page } ) => {
		await page.setViewportSize( { width: w, height: 900 } );
		await page.goto( '/?screen=mcp&tab=changes&changes=0' );
		await expect( page.locator( '.empty-state' ) ).toBeVisible();
		const [ title, pills, filter, area, empty ] = await Promise.all( [ '.page-header__title', '.views', '.filters .select__trigger', '.list-toolbar', '.empty-state' ].map( ( s ) => box( page, s ) ) );
		expect( Math.abs( title.x - pills.x ) ).toBeLessThanOrEqual( 1 );
		if ( Math.abs( pills.y - filter.y ) > 2 ) {
			expect( filter.y ).toBeGreaterThanOrEqual( pills.y + pills.height ); // wrapped under the pills
			expect( Math.abs( filter.x - pills.x ) ).toBeLessThanOrEqual( 1 ); // flush left, no indent
		} else {
			expect( w ).toBe( 960 ); // 960 fits on one row
		}
		expect( Math.abs( empty.x + empty.width / 2 - ( area.x + area.width / 2 ) ) ).toBeLessThanOrEqual( 4 );
	} );
}

test( 'D25 Change log 375: pills, then the filters stacked full width, flush left @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 375, height: 812 } );
	await page.goto( '/?screen=mcp&tab=changes&changes=0' );
	await expect( page.locator( '.empty-state' ) ).toBeVisible();
	const [ title, pills, form, area, empty ] = await Promise.all( [ '.page-header__title', '.views', '.list-toolbar > .filters', '.list-toolbar', '.empty-state' ].map( ( s ) => box( page, s ) ) );
	expect( Math.abs( title.x - pills.x ) ).toBeLessThanOrEqual( 1 );
	expect( form.y ).toBeGreaterThanOrEqual( pills.y + pills.height );
	expect( Math.abs( form.x - area.x ) ).toBeLessThanOrEqual( 1 );
	expect( Math.abs( form.width - area.width ) ).toBeLessThanOrEqual( 1 );
	expect( Math.abs( empty.x + empty.width / 2 - ( area.x + area.width / 2 ) ) ).toBeLessThanOrEqual( 4 );
	expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
} );

// D25 (owner): nothing on MCP Server runs off the right edge, with the WP admin menu open (160 px) or folded (36 px).
for ( const w of [ 1280, 1440, 1920 ] ) {
	for ( const menu of [ 160, 36 ] ) {
		test( `D25 MCP Server ${ w }, admin menu ${ menu } px: no sideways overflow`, async ( { page } ) => {
			await page.setViewportSize( { width: w, height: 900 } );
			await page.goto( '/?screen=mcp&tab=mcp' );
			await page.addStyleTag( { content: `body { margin-left: ${ menu }px !important; }` } ); // #wpcontent's margin
			await expect( page.locator( '.columns__aside' ) ).toBeVisible();
			const o = await page.evaluate( () => {
				const wrap = document.querySelector( '.wrap' )!;
				const aside = document.querySelector( '.columns__aside' )!.getBoundingClientRect();
				return { wrap: wrap.scrollWidth - wrap.clientWidth, doc: document.documentElement.scrollWidth - document.documentElement.clientWidth, aside: aside.right - document.documentElement.clientWidth };
			} );
			expect( o.wrap ).toBeLessThanOrEqual( 0 );
			expect( o.doc ).toBeLessThanOrEqual( 0 );
			expect( o.aside ).toBeLessThanOrEqual( 0 );
		} );
	}
}

// D25 (owner): a code snippet is one box, not a box per line (the inline-code chip stops at <pre>); Copy sits on line 1.
test( 'D25 code blocks: no per-line box; 13 px mono; Copy aligned with the first line and clear of the text', async ( { page } ) => {
	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.goto( '/?screen=mcp&tab=mcp' );
	await page.getByRole( 'group', { name: 'Pick your app' } ).getByRole( 'radio', { name: 'Devin Desktop' } ).check(); // a JSON block: several lines
	const pre = page.locator( '.code-block__pre' ).first();
	await expect( pre ).toBeVisible();
	const code = pre.locator( 'code' );
	await expect( code ).toHaveCSS( 'background-color', 'rgba(0, 0, 0, 0)' );
	await expect( code ).toHaveCSS( 'border-top-width', '0px' );
	await expect( code ).toHaveCSS( 'padding-left', '0px' );
	await expect( pre ).toHaveCSS( 'font-size', '13px' );
	const copy = ( await pre.locator( 'xpath=..' ).locator( '.code-block__copy button' ).first().boundingBox() )!;
	const p = ( await pre.boundingBox() )!;
	const pad = await pre.evaluate( ( el ) => ( { top: parseFloat( getComputedStyle( el ).paddingTop ), right: parseFloat( getComputedStyle( el ).paddingRight ), line: parseFloat( getComputedStyle( el ).lineHeight ) } ) );
	expect( Math.abs( copy.y + copy.height / 2 - ( p.y + pad.top + pad.line / 2 ) ) ).toBeLessThanOrEqual( 2 ); // centred on line 1
	expect( p.x + p.width - pad.right ).toBeLessThanOrEqual( copy.x ); // the text area ends before Copy
} );

test( 'D25 forced colours: buttons keep a visible edge (they have no border of their own)', async ( { page, browserName } ) => {
	test.skip( browserName !== 'chromium', 'forced-colors emulation is Chromium only' );
	await page.emulateMedia( { forcedColors: 'active' } );
	await page.goto( '/?screen=mcp&tab=mcp' );
	const copy = page.locator( '.copy-field button, .code-block__copy button' ).first();
	await expect( copy ).toHaveCSS( 'outline-style', 'solid' );
	await expect( copy ).toHaveCSS( 'outline-width', '1px' );
} );
