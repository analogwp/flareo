// D33 addendum (ARCH PLAN-MCP; DSGN widget-warm §4; SMM 18 §17): "Reset to default" in the Look header. Shown only
// when a Look value (colours, colour scheme, font; saved or unsaved) is off its default, removed (not disabled) at the
// defaults. A click puts the defaults in as unsaved edits: the save bar turns dirty, Save applies them, Discard undoes
// them. No toast, no dialog. Focus moves to the Look heading when the button goes away.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

const reset = ( p: Page ) => p.getByRole( 'button', { name: 'Reset to default' } );
const look = ( p: Page ) => p.getByRole( 'heading', { name: 'Look', level: 3 } );
const bar = ( p: Page ) => p.locator( '.save-bar' );
const posts = ( p: Page ) => p.evaluate( () => ( ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] ).filter( ( c ) => c.method === 'POST' && c.path.split( '?' )[ 0 ].endsWith( '/admin/settings' ) ).map( ( c ) => c.data ) );
const colour = ( p: Page, label: RegExp ) => p.getByLabel( label );

test( 'hidden at the defaults; shows after a change; hidden again after reset, with focus on the Look heading @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&look=default#chat-box' );
	await expect( look( page ) ).toBeVisible();
	await expect( reset( page ) ).toHaveCount( 0 );
	// A colour picked equal to its default still counts as the default.
	await colour( page, /^Background, light mode/ ).fill( '#fbf9f6' );
	await expect( reset( page ) ).toHaveCount( 0 );
	// Any Look value off its default shows it: a colour, the scheme or the font.
	await colour( page, /^Background, light mode/ ).fill( '#ffffff' );
	await expect( reset( page ) ).toBeVisible();
	await expect( reset( page ) ).toHaveAccessibleDescription( 'Puts the colours and look options back to the default. Nothing changes until you save.' );
	// One line with the heading, at the end.
	const [ h, b ] = [ await look( page ).boundingBox(), await reset( page ).boundingBox() ];
	expect( Math.abs( h!.y + h!.height / 2 - ( b!.y + b!.height / 2 ) ) ).toBeLessThan( 8 );
	expect( b!.x ).toBeGreaterThan( h!.x + h!.width );
	await reset( page ).focus();
	await page.keyboard.press( 'Enter' );
	await expect( reset( page ) ).toHaveCount( 0 );
	await expect( look( page ) ).toBeFocused();
	// The edit was back to the saved value, so nothing is unsaved and no toast shows.
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
} );

test( 'reset → the defaults as unsaved edits; Save sends them; the preview draws the default look', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' ); // the fixture saves its own brand colours
	await expect( reset( page ) ).toBeVisible();
	await page.locator( '#flareo-font' ).click();
	await page.getByRole( 'option', { name: 'System font' } ).click();
	await reset( page ).click();
	await expect( bar( page ) ).toHaveClass( /save-bar--dirty/ );
	await expect( page.locator( '.colour-table tr', { hasText: 'Brand' } ) ).toContainText( '#ffc531' );
	await expect( page.locator( '#flareo-font' ) ).toContainText( 'The site\'s font' );
	await bar( page ).getByRole( 'button', { name: /^Sav/ } ).click();
	await expect( page.locator( '.save-bar__message' ) ).toHaveText( 'All changes saved' );
	expect( ( await posts( page ) ).at( -1 ) ).toEqual( { color_light: '', color_dark: '', font: 'inherit' } ); // font: picked, then reset
	await expect( reset( page ) ).toHaveCount( 0 );
	// The live preview (wide screens) now draws the Warm ink defaults with no owner colours on its host.
	if ( ( page.viewportSize()?.width ?? 0 ) >= 1200 ) {
		const host = page.locator( 'body > flareo-chat' );
		await expect.poll( () => host.evaluate( ( el ) => [ ...( el as HTMLElement ).style ].filter( ( k ) => /^--flareo-(brand|surface|ink|deep)-/.test( k ) ) ) ).toEqual( [] );
	}
} );

test( 'Discard after a reset puts the previous values back', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await page.locator( '#flareo-scheme' ).click();
	await page.getByRole( 'option', { name: 'Dark' } ).click();
	await reset( page ).click();
	await expect( page.locator( '#flareo-scheme' ) ).toContainText( 'Follow the page' );
	await bar( page ).getByRole( 'button', { name: 'Discard' } ).click();
	await expect( page.locator( '#flareo-scheme' ) ).toContainText( 'Follow the page' ); // Discard drops every unsaved edit
	await expect( page.locator( '.colour-table tr', { hasText: 'Brand' } ) ).toContainText( '#26292a' );
	await expect( reset( page ) ).toBeVisible();
	await expect( bar( page ) ).toHaveClass( /save-bar--clean/ );
	expect( await posts( page ) ).toEqual( [] );
	const axe = await new AxeBuilder( { page } ).include( '.flareo-admin' ).analyze();
	expect( axe.violations ).toEqual( [] );
} );
