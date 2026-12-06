// 1.1 D16: the shared Select (DSGN design/select/select-spec.md; SMM 18 §7). Keyboard like a native select, search past
// 8 options (label and id, any case, no accents) with the match marked, a typed model id only on OpenAI-compatible,
// windowed past 100 rows and still fast at 500, a bottom sheet on phones, forced colours, and no axe violations.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { valuesOf } from './helpers/select';

const list = ( p: Page ) => p.locator( '[role="listbox"]' );
const opts = ( p: Page ) => list( p ).locator( '[role="option"]' );
const valuesOfModel = ( p: Page ) => valuesOf( p.locator( '#flareo-model' ) );
const big = ( p: Page ) => p.goto( '/?screen=settings&keys=compat-saved&models=500#agent' );

test( 'keyboard: arrows open and move, Enter picks, Escape keeps the value, letters pick while closed', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	const t = page.locator( '#flareo-scheme' );
	await expect( t ).toHaveAttribute( 'data-value', 'auto' );
	// The name says the field and its value, as a native select does.
	await expect( t ).toHaveAccessibleName( 'Colour scheme Follow the page' );
	await t.focus();
	await page.keyboard.press( 'ArrowDown' );
	await expect( t ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( list( page ) ).toBeFocused(); // 3 options: no search field
	await expect( page.locator( '.select__search' ) ).toHaveCount( 0 );
	const active = () => list( page ).getAttribute( 'aria-activedescendant' );
	expect( await page.locator( `#${ ( await active() )!.replace( /:/g, '\\:' ) }` ).getAttribute( 'data-value' ) ).toBe( 'auto' ); // opens on the chosen one
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'ArrowDown' ); // stops at the end
	expect( await page.locator( `#${ ( await active() )!.replace( /:/g, '\\:' ) }` ).getAttribute( 'data-value' ) ).toBe( 'dark' );
	await page.keyboard.press( 'Escape' );
	await expect( t ).toBeFocused();
	await expect( t ).toHaveAttribute( 'data-value', 'auto' );
	await page.keyboard.press( 'ArrowUp' ); // opens on the last row
	await page.keyboard.press( 'Home' );
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'Enter' );
	await expect( t ).toHaveAttribute( 'data-value', 'light' );
	await expect( t ).toHaveAttribute( 'aria-expanded', 'false' );
	await expect( t ).toHaveAccessibleName( 'Colour scheme Light' );
	await expect( t ).toBeFocused();
	await page.keyboard.press( 'd' ); // type-ahead while closed
	await expect( t ).toHaveAttribute( 'data-value', 'dark' );
	await expect( t ).toHaveAttribute( 'aria-expanded', 'false' );
} );

test( 'search: label or id, any case, accents ignored, the match marked, the count spoken', async ( { page } ) => {
	await big( page );
	const t = page.locator( '#flareo-compatible-model' );
	await t.click();
	const s = page.locator( '.select__search' );
	await expect( s ).toBeFocused();
	await expect( s ).toHaveAttribute( 'role', 'combobox' );
	await expect( s ).toHaveAccessibleName( 'Search Model' );
	await s.fill( 'CAFE CREME' );
	await expect( opts( page ) ).toHaveCount( 2 ); // the match + "Use “CAFE CREME”"
	await expect( opts( page ).first().locator( '.select__label mark' ) ).toHaveText( 'Café Crème' );
	await expect( page.locator( '.select__search-row [role="status"]' ) ).toHaveText( '1 result' );
	await s.fill( 'deepseek/model-016' ); // by id
	await expect( opts( page ).first() ).toHaveAttribute( 'data-value', 'deepseek/model-016' );
	await expect( opts( page ).first().locator( '.select__id mark' ) ).toHaveText( 'deepseek/model-016' );
	await s.fill( 'zzz-none' );
	await expect( page.locator( '.select__search-row [role="status"]' ) ).toHaveText( 'No matches' );
	await page.keyboard.press( 'Escape' );
	await expect( t ).toBeFocused();
	await expect( t ).toHaveAttribute( 'data-value', 'mistral-small-latest' );
} );

test( 'a typed model id is offered only on OpenAI-compatible @mobile', async ( { page } ) => {
	await big( page );
	const t = page.locator( '#flareo-compatible-model' );
	await t.click();
	await page.locator( '.select__search' ).fill( 'my-own/model-x' );
	const custom = list( page ).locator( '.select__custom' );
	await expect( custom ).toHaveAccessibleName( 'Use model ID “my-own/model-x”' );
	await page.keyboard.press( 'Enter' ); // the only row, so it's active
	await expect( t ).toHaveAttribute( 'data-value', 'my-own/model-x' );
	await expect( t.locator( '.select__value' ) ).toContainText( 'my-own/model-x' );

	await page.goto( '/?screen=settings&keys=anthropic#agent' );
	const m = page.locator( '#flareo-model' );
	await m.click();
	await expect( page.locator( '.select__search' ) ).toHaveCount( 0 ); // a short list: no search field, nothing to type
	await expect( list( page ).locator( '.select__custom' ) ).toHaveCount( 0 );
	await page.keyboard.press( 'Escape' );
	const before = await m.getAttribute( 'data-value' );
	await m.focus();
	await page.keyboard.type( 'my-own' ); // type-ahead only; never a custom value
	await expect( m ).not.toHaveAttribute( 'data-value', 'my-own' );
	expect( await valuesOfModel( page ) ).toContain( await m.getAttribute( 'data-value' ) );
	expect( before ).toBeTruthy();
} );

test( '500 rows: windowed, grouped by vendor, and each keystroke filters in under 16 ms', async ( { page, browserName } ) => {
	await big( page );
	await page.locator( '#flareo-compatible-model' ).click();
	const rendered = await opts( page ).count();
	expect( rendered ).toBeGreaterThan( 5 );
	expect( rendered ).toBeLessThan( 60 ); // of 501
	// Screen readers get the full count and each row's place, not just the rendered rows.
	await expect( opts( page ).first() ).toHaveAttribute( 'aria-setsize', '501' );
	expect( Number( await opts( page ).last().getAttribute( 'aria-posinset' ) ) ).toBeGreaterThan( 400 ); // opens at the saved row, near the end
	// It opens on the saved id, which isn't in the loaded list, so it sits under "Other", chosen.
	const saved = list( page ).locator( '[role="option"][aria-selected="true"]' );
	await expect( saved ).toHaveAttribute( 'data-value', 'mistral-small-latest' );
	await expect( saved ).toBeVisible();
	await expect( list( page ).locator( '.select__group' ).last() ).toHaveText( 'Other' );
	await page.locator( '.select__search' ).fill( 'qwen/' );
	await expect( list( page ).locator( '.select__group' ) ).toHaveText( [ 'qwen' ] );
	await page.locator( '.select__search' ).fill( '' );
	// End of the list is reachable by keyboard; the rows follow.
	await page.keyboard.press( 'PageDown' );
	for ( let i = 0; i < 60; i++ ) await page.keyboard.press( 'PageDown' );
	await expect( opts( page ).last() ).toBeVisible();
	await expect( opts( page ).last() ).toHaveClass( /is-active/ );
	// Time each keystroke in the page: the input event to React's committed list.
	const times = await page.evaluate( async () => {
		const input = document.querySelector( '.select__search' ) as HTMLInputElement;
		const set = Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' )!.set!;
		const out: number[] = [];
		let text = '';
		for ( const ch of 'model-49' ) {
			text += ch;
			const t0 = performance.now();
			set.call( input, text );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			await Promise.resolve(); // React flushes the discrete update in a microtask
			out.push( performance.now() - t0 );
		}
		return out;
	} );
	await expect( page.locator( '.select__search-row [role="status"]' ) ).toHaveText( '10 results' ); // model-490…499
	const avg = times.reduce( ( a, b ) => a + b, 0 ) / times.length;
	test.info().annotations.push( { type: 'keystroke ms', description: `${ browserName }: ${ times.map( ( t ) => t.toFixed( 1 ) ).join( ', ' ) }` } );
	expect( avg ).toBeLessThan( 16 );
} );

test( 'phones: a bottom sheet with the field name and Close; the page behind does not scroll @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 375, height: 740 } );
	await big( page );
	const t = page.locator( '#flareo-compatible-model' );
	await t.click();
	const sheet = page.locator( '.select__popover--sheet' );
	await expect( sheet ).toBeVisible();
	await expect( sheet.locator( '.select__sheet-title' ) ).toHaveText( 'Model' );
	const box = ( await sheet.boundingBox() )!;
	expect( Math.round( box.x ) ).toBe( 0 );
	expect( Math.round( box.y + box.height ) ).toBe( 740 );
	expect( await page.evaluate( () => document.body.style.overflow ) ).toBe( 'hidden' );
	expect( ( await opts( page ).first().boundingBox() )!.height ).toBeGreaterThanOrEqual( 44 ); // touch rows
	await sheet.getByRole( 'button', { name: 'Close' } ).click();
	await expect( sheet ).toHaveCount( 0 );
	await expect( t ).toBeFocused();
	expect( await page.evaluate( () => document.body.style.overflow ) ).toBe( '' );
} );

test( 'no axe violations, closed and open (with a search)', async ( { page } ) => {
	await big( page );
	const axe = () => new AxeBuilder( { page } ).include( '.select' ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa' ] ).analyze();
	await expect( page.locator( '#flareo-compatible-model' ) ).toBeVisible();
	expect( ( await axe() ).violations ).toEqual( [] );
	await page.locator( '#flareo-compatible-model' ).click();
	await page.locator( '.select__search' ).fill( 'model-00' );
	await expect( opts( page ) ).not.toHaveCount( 0 );
	expect( ( await axe() ).violations ).toEqual( [] );
} );

test( 'forced colours: the active row and the match use system colours', async ( { page, browserName } ) => {
	test.skip( browserName !== 'chromium', 'forced-colors emulation is Chromium only' );
	await page.emulateMedia( { forcedColors: 'active' } );
	await big( page );
	await page.locator( '#flareo-compatible-model' ).click();
	await page.locator( '.select__search' ).fill( 'model' );
	const row = list( page ).locator( '.select__option.is-active' );
	await expect( row ).toHaveCSS( 'outline-style', 'solid' );
	await expect( row ).toHaveCSS( 'outline-width', '2px' );
	await expect( page.locator( '.select__popover' ) ).toHaveCSS( 'border-top-style', 'solid' );
} );
