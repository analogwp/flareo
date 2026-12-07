// 1.0 (ARCH, R3 decision 2): one chat box theme, "Soft". The Clean/Bold picker is gone; a stored theme stays as the
// server has it (for a rollback) and the chat box ignores it. The scheme choice and both colour columns are always there.
import { expect, test, type Page } from '@playwright/test';

const host = ( p: Page ) => p.locator( '#flareo-preview-stage flareo-chat, body > flareo-chat' ).first();
const saveBtn = ( p: Page ) => p.getByRole( 'button', { name: 'Save changes' } );

test( 'no theme picker; the scheme and both colour columns stay; the preview has no data-theme @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( page.locator( '#flareo-scheme' ) ).toBeVisible();
	await expect( page.getByRole( 'radiogroup', { name: 'Theme' } ) ).toHaveCount( 0 );
	await expect( page.locator( '.theme-picker' ) ).toHaveCount( 0 );
	await expect( page.locator( '#flareo-scheme' ) ).toBeEnabled();
	await expect( page.locator( '.colour-table thead th' ) ).toHaveCount( 3 ); // "Follow the page": Light and Dark
	if ( ( page.viewportSize()?.width ?? 0 ) >= 640 ) await expect( host( page ) ).not.toHaveAttribute( 'data-theme', /.*/ );
} );

test( 'a stored theme goes back to the server unchanged on save (kept for a rollback)', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await page.locator( '#flareo-brand-name' ).fill( 'Acme support' );
	await saveBtn( page ).click();
	await expect( page.locator( '.save-bar__message' ) ).toHaveText( 'All changes saved' );
	// The settings screen sends only what changed: the theme isn't part of it, so the server keeps "clean".
	const stored = await page.evaluate( async () => ( await ( window as any ).wp.apiFetch( { path: '/p21-flareo/v1/admin/settings' } ) ).settings.theme );
	expect( stored ).toBe( 'clean' );
} );

test( 'D33 colour defaults are Warm ink: the table shows them after Reset to default', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await page.getByRole( 'button', { name: 'Reset to default' } ).click();
	await expect( page.locator( '.colour-table tr', { hasText: 'Brand' } ) ).toContainText( '#ffc531' );
	await expect( page.locator( '.colour-table tr', { hasText: 'Background' } ) ).toContainText( '#fbf9f6' );
	await expect( page.locator( '.colour-table tr', { hasText: 'Background' } ) ).toContainText( '#1f1d1a' );
	await expect( page.locator( '.colour-table tr', { hasText: 'Text' } ) ).toContainText( '#1e1c18' );
	await expect( page.locator( '.colour-table tr', { hasText: 'Text' } ) ).toContainText( '#f4f1e8' );
	// Yellow on the light card is low, but the chat box always draws the ink edge: no contrast warning for it.
	await expect( page.getByText( /brand \d/ ) ).toHaveCount( 0 );
} );
