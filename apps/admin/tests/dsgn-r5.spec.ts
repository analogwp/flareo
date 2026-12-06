// DSGN screenshot review R5 (admin-spec §6–§8): the AI only badge is the accent pill, Emailed to support is success;
// all three usage stats are 26 px; a disabled checked checkbox is the normal checked look at 55 % opacity.
import { expect, test } from '@playwright/test';

test( 'Conversations: "AI only" is the accent badge (lavender), not neutral @mobile', async ( { page } ) => {
	await page.goto( '/?screen=conversations' );
	const badge = page.locator( '.list-table .badge', { hasText: /^AI only$/ } ).first();
	await expect( badge ).toHaveClass( /badge--accent/ );
	await expect( badge ).toHaveCSS( 'background-color', 'rgb(237, 233, 223)' );
} );

test( 'Usage: the three stat values are one size, 26 px', async ( { page } ) => {
	await page.goto( '/?screen=settings#agent' );
	const values = page.locator( '.usage .stat__value' );
	await expect( values ).toHaveCount( 3 );
	expect( await values.evaluateAll( ( els ) => els.map( ( e ) => getComputedStyle( e ).fontSize ) ) ).toEqual( [ '26px', '26px', '26px' ] );
} );

test( 'a disabled checked checkbox (Knowledge base, always on) is the checked look at 55 % opacity', async ( { page } ) => {
	await page.goto( '/?screen=settings#agent' );
	const box = page.locator( 'input.checkbox__input:checked:disabled' ).first();
	await expect( box ).toBeVisible();
	await expect( box ).toHaveCSS( 'background-color', 'rgb(30, 28, 24)' ); // --flareo-a-check, as when enabled
	await expect( box ).toHaveCSS( 'opacity', '0.55' );
} );
