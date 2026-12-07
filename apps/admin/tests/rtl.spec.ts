// RTL (R4): wp-admin sets <html dir="rtl"> for RTL locales. The pills, notice bars, toggles, selects and the band
// mirror through logical properties; nothing widens the page. FLAREO_SHOTS=<dir> saves the settings screen.
import { expect, test, type Page } from '@playwright/test';
import { choose } from './helpers/select';

const shots = process.env.FLAREO_SHOTS;

async function rtl( page: Page, path: string ) {
	await page.addInitScript( () => document.addEventListener( 'DOMContentLoaded', () => document.documentElement.setAttribute( 'dir', 'rtl' ) ) );
	await page.goto( path );
	await expect( page.locator( '.plugin__body' ).first() ).toBeVisible();
	await expect( page.locator( '.flareo-admin' ).first() ).toHaveCSS( 'direction', 'rtl' );
}

test( 'RTL: the pill row runs right to left; the current pill keeps its look @mobile', async ( { page } ) => {
	await rtl( page, '/?screen=settings#chat-box' );
	const row = page.getByRole( 'navigation', { name: 'Settings sections' } );
	const boxes = await row.locator( '.tabs__tab' ).evaluateAll( ( els ) => els.map( ( e ) => e.getBoundingClientRect() ).map( ( r ) => ( { x: r.left, y: r.top, right: r.right } ) ) );
	expect( boxes.length ).toBeGreaterThan( 1 );
	// Same row: each next tab sits to the left of the one before.
	for ( let i = 1; i < boxes.length; i++ ) if ( Math.abs( boxes[ i ].y - boxes[ i - 1 ].y ) < 2 ) expect( boxes[ i ].right ).toBeLessThanOrEqual( boxes[ i - 1 ].x + 1 );
	const cur = row.locator( '.tabs__tab--current' );
	await expect( cur ).toHaveCSS( 'background-color', 'rgb(255, 197, 49)' );
	await expect( cur ).toHaveCSS( 'border-top-left-radius', '9999px' );
	const [ sw, w ] = await page.evaluate( () => [ document.documentElement.scrollWidth, window.innerWidth ] );
	expect( sw ).toBeLessThanOrEqual( w );
	if ( shots ) await page.screenshot( { path: `${ shots }/rtl-settings-${ test.info().project.name }.png`, fullPage: true } );
} );

test( 'RTL: a toggle thumb starts on the right and moves left when on; a Select chevron sits on the left', async ( { page } ) => {
	await rtl( page, '/?screen=settings#chat-box' );
	const track = page.locator( '.toggle__track' ).first();
	await track.scrollIntoViewIfNeeded();
	const thumb = () => track.evaluate( ( t ) => {
		const r = t.getBoundingClientRect();
		const cs = getComputedStyle( t, '::after' );
		const m = new DOMMatrix( cs.transform === 'none' ? undefined : cs.transform );
		const right = parseFloat( cs.right );
		// Thumb centre relative to the track's centre: > 0 is the right half.
		return r.width - right - parseFloat( cs.width ) / 2 + m.m41 - r.width / 2;
	} );
	const checked = await page.locator( '.toggle__input' ).first().isChecked();
	const before = await thumb();
	expect( before > 0, 'off = right half, on = left half' ).toBe( ! checked );
	await track.click();
	await expect.poll( async () => ( await thumb() ) > 0 ).toBe( checked );
	// D16: our Select's chevron follows the text direction: left of the value in RTL.
	const sel = page.locator( '.select__trigger' ).first();
	await sel.scrollIntoViewIfNeeded();
	const chevron = ( await sel.locator( '.select__chevron' ).boundingBox() )!;
	const value = ( await sel.locator( '.select__value' ).boundingBox() )!;
	expect( chevron.x + chevron.width ).toBeLessThanOrEqual( value.x + 1 );
} );

test( 'RTL: a notice keeps its bar on the right', async ( { page } ) => {
	await rtl( page, '/?screen=knowledge' );
	const n = page.locator( '.notice' ).first();
	test.skip( ( await n.count() ) === 0, 'no notice on this screen in the mock' );
	const r = await n.evaluate( ( el ) => {
		const b = el.getBoundingClientRect();
		const cs = getComputedStyle( el, '::before' );
		return { right: parseFloat( cs.right ), w: b.width, padR: parseFloat( getComputedStyle( el ).paddingRight ) };
	} );
	expect( r.right ).toBe( 16 );
	expect( r.padR ).toBe( 32 );
} );
