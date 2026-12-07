// Toast v2 (ARCH 2026-12-06, DSGN design/toast-v2): one fixed region in the .flareo-admin root, bottom-right with
// logical insets (24 px; 16 px a side at ≤600 px), never over the wp-admin menu. Cards stack (at most 3, newest last);
// success and info leave after 5 s, paused on hover or focus; danger stays until dismissed. Focus never moves to a toast.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Locator, type Page } from '@playwright/test';

test.use( { viewport: { width: 1280, height: 800 } } );

/** wp-admin's menu (common.css): fixed at the start edge, 160 px, 36 px folded, hidden at ≤782 px unless opened. */
const MENU_CSS = `
#adminmenuwrap { position: fixed; top: 32px; bottom: 0; left: 0; width: 160px; background: #1d2327; z-index: 9990; }
.folded #adminmenuwrap { width: 36px; }
.wrap { margin-left: 182px; } .folded .wrap { margin-left: 58px; }
@media (max-width: 782px) { #adminmenuwrap { display: none; top: 46px; } .wp-responsive-open #adminmenuwrap { display: block; width: 190px; } .wrap { margin-left: 12px; } }`;
const withMenu = async ( p: Page ) => {
	await p.addStyleTag( { content: MENU_CSS } );
	await p.evaluate( () => document.body.insertAdjacentHTML( 'afterbegin', '<div id="adminmenuwrap"></div>' ) );
};
const newest = ( p: Page ) => p.locator( '.toast' ).last();
const settled = ( t: Locator ) => t.evaluate( ( el ) => Promise.all( el.getAnimations().map( ( a ) => a.finished ) ) );

type Box = { x: number; y: number; width: number; height: number };
const overlaps = ( a: Box, b: Box ) => a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height;

/** The toast sits in the viewport's end corner and never over the admin menu: 1280 and 375, menu expanded and folded. */
const checkPlace = async ( p: Page ) => {
	const t = newest( p );
	await t.hover(); // pauses its timer while we measure
	for ( const [ width, height ] of [ [ 1280, 800 ], [ 375, 740 ] ] ) {
		await p.setViewportSize( { width, height } );
		const gap = width <= 600 ? 16 : 24;
		for ( const state of [ 'expanded', 'folded' ] ) {
			// At ≤782 px "expanded" is wp-admin's open mobile menu (.wp-responsive-open), "folded" its closed one.
			await p.evaluate( ( [ s, w ] ) => {
				document.body.classList.toggle( 'folded', s === 'folded' && Number( w ) > 782 );
				document.body.classList.toggle( 'wp-responsive-open', s === 'expanded' && Number( w ) <= 782 );
			}, [ state, String( width ) ] );
			await settled( t );
			const where = `${ width } px, menu ${ state }`;
			// D34: on a screen with the save bar, toasts sit 16 px above it (and above the preview launcher, if any).
			// Measured together and polled: the bar and the launcher clearance can still be moving after a resize.
			const measure = async () => {
				const box = ( await t.boundingBox() )!;
				const sb = ( await p.locator( '.save-bar' ).count() ) ? await p.locator( '.save-bar' ).boundingBox() : null;
				const cl = sb ? await p.locator( '.flareo-admin' ).evaluate( ( el ) => parseFloat( getComputedStyle( el ).getPropertyValue( '--preview-clear-block' ) ) || 0 ) : 0;
				return { box, sb, off: Math.abs( height - ( box.y + box.height ) - ( sb ? sb.height + cl + 16 : gap ) ) };
			};
			await expect.poll( async () => ( await measure() ).off, { message: `bottom inset at ${ where }`, timeout: 2000 } ).toBeLessThanOrEqual( 2 );
			const { box: b, sb: bar } = await measure();
			expect( Math.abs( width - ( b.x + b.width ) - gap ), `end inset at ${ where }` ).toBeLessThanOrEqual( 2 );
			if ( bar ) expect( bar.y - ( b.y + b.height ), `above the save bar at ${ where }` ).toBeGreaterThanOrEqual( 16 );
			if ( width <= 600 ) expect( Math.abs( b.x - 16 ), `start inset at ${ where }` ).toBeLessThanOrEqual( 2 );
			const menu = await p.locator( '#adminmenuwrap' ).boundingBox();
			if ( ! menu ) continue; // hidden (closed mobile menu)
			if ( width > 782 ) {
				expect( overlaps( b, menu ), `toast clear of the menu at ${ where }` ).toBe( false );
			} else {
				// wp-admin's open mobile menu covers the page; the toast must stay under it, never over it. (On the
				// Chatbot settings screen the chat box preview may sit on top of both; that's fine too.)
				const x = menu.x + menu.width - 4;
				const y = b.y + b.height / 2;
				expect( await p.evaluate( ( [ px, py ] ) => !! document.elementFromPoint( px, py )?.closest( '.toast' ), [ x, y ] ), `toast under the menu at ${ where }` ).toBe( false );
			}
		}
	}
	await p.evaluate( () => document.body.classList.remove( 'folded', 'wp-responsive-open' ) );
	await p.setViewportSize( { width: 1280, height: 800 } );
};

const SCREENS: { name: string; fire: ( p: Page ) => Promise< void >; text: string }[] = [
	{
		name: 'API Providers (a passing Test, with how fast it answered)',
		text: 'OpenAI is connected.',
		fire: async ( p ) => {
			await p.goto( '/?screen=mcp&tab=providers' );
			await p.getByRole( 'button', { name: 'Add provider' } ).click();
			await p.locator( '#flareo-add-provider' ).click();
			await p.locator( '[role="listbox"] [role="option"][data-value="openai"]' ).click();
			await p.locator( '#flareo-key-openai' ).fill( 'sk-test-1234' );
			await p.locator( '.provider[data-provider="openai"]' ).getByRole( 'button', { name: 'Save' } ).click();
			await p.locator( '.provider[data-provider="openai"]' ).getByRole( 'button', { name: 'Test connection' } ).click();
		},
	},
	{
		name: 'Knowledge',
		text: '“Refund policy” moved to draft.',
		fire: async ( p ) => {
			await p.goto( '/?screen=knowledge' );
			const row = p.locator( '.list-table__table tr', { has: p.getByRole( 'link', { name: 'Refund policy', exact: true } ) } );
			await row.hover();
			await row.getByRole( 'link', { name: 'Move to draft: Refund policy' } ).click();
		},
	},
	{
		name: 'Context',
		text: 'Acme Forms’s abilities are hidden from apps.',
		fire: async ( p ) => {
			await p.goto( '/?screen=context' );
			await p.getByRole( 'group', { name: 'Plugins whose abilities apps can use' } ).getByRole( 'checkbox', { name: /Acme Forms/ } ).uncheck();
		},
	},
	{
		name: 'MCP Server',
		text: 'Cursor is disconnected.',
		fire: async ( p ) => {
			await p.goto( '/?screen=mcp' );
			await p.getByRole( 'button', { name: 'Revoke Cursor' } ).click();
			await p.getByRole( 'dialog', { name: 'Revoke Cursor?' } ).getByRole( 'button', { name: 'Revoke' } ).click();
		},
	},
	{
		name: 'Plugin settings (a failure: danger)',
		text: 'Couldn\'t turn off MCP Server.',
		fire: async ( p ) => {
			await p.goto( '/?screen=plugin-settings&features=fail' );
			await p.locator( '[data-row="mcp"] label.toggle' ).click();
			await p.getByRole( 'dialog', { name: 'Turn off MCP Server?' } ).getByRole( 'button', { name: 'Turn off' } ).click();
		},
	},
	{
		name: 'Chatbot settings (a failed save, above the save bar)',
		text: 'Couldn\'t save. Your changes are still here, so try again.',
		fire: async ( p ) => {
			await p.goto( '/?screen=settings&settings=fail#chat-box' );
			// The D34 spot (above the bar and launcher); savebar.spec covers the open preview panel.
			await expect( p.locator( 'body > flareo-chat' ) ).toBeAttached();
			await p.evaluate( () => {
				const h = document.querySelector( 'body > flareo-chat' ) as HTMLElement;
				if ( h.hasAttribute( 'data-open' ) ) h.shadowRoot!.querySelector< HTMLElement >( '.flareo-launcher' )!.click();
			} );
			await expect( p.locator( 'body > flareo-chat' ) ).not.toHaveAttribute( 'data-open', /.*/ );
			await p.locator( '#flareo-brand-name' ).fill( 'Acme support' );
			await p.getByRole( 'button', { name: 'Save changes' } ).click();
		},
	},
];

for ( const s of SCREENS ) {
	test( `place: ${ s.name } — bottom-right in the viewport, clear of the admin menu, 1280 and 375, menu expanded and folded`, async ( { page } ) => {
		await s.fire( page );
		await expect( newest( page ) ).toContainText( s.text );
		await withMenu( page );
		// One region for the page, inside the app's root (so the app's tokens and dark look apply).
		await expect( page.locator( '.flareo-admin .toast-region' ) ).toHaveCount( 1 );
		// Focus never moves to a toast.
		expect( await page.evaluate( () => !! document.activeElement?.closest( '.toast' ) ) ).toBe( false );
		await checkPlace( page );
	} );
}

test( 'a passing provider Test says how fast it answered; success is a status with a check icon', async ( { page } ) => {
	await SCREENS[ 0 ].fire( page );
	const t = page.locator( '.toast', { hasText: 'OpenAI is connected.' } );
	await expect( t ).toHaveAttribute( 'role', 'status' );
	await expect( t.locator( '.toast__title' ) ).toHaveText( 'OpenAI is connected.' );
	await expect( t.locator( '.toast__detail' ) ).toHaveText( /^Answered in \d+(\.\d)? s\.$/ );
	await expect( t.locator( '.toast__icon use' ) ).toHaveAttribute( 'href', '#flareo-i-circle-check' );
	await expect( t.locator( '.toast__time' ) ).toBeAttached();
} );

test( 'success leaves after 5 s, but not while hovered; the time bar pauses with it', async ( { page } ) => {
	await SCREENS[ 1 ].fire( page );
	const t = newest( page );
	await expect( t ).toContainText( SCREENS[ 1 ].text );
	await t.hover();
	await expect( t ).toHaveClass( /toast--paused/ );
	expect( await t.locator( '.toast__time' ).evaluate( ( el ) => getComputedStyle( el ).animationPlayState ) ).toBe( 'paused' );
	await page.waitForTimeout( 6000 );
	await expect( t ).toBeVisible();
	await page.mouse.move( 640, 200 );
	await expect( page.locator( '.toast' ) ).toHaveCount( 0, { timeout: 6000 } );
} );

test( 'keyboard focus pauses it too, and Dismiss closes it', async ( { page } ) => {
	await SCREENS[ 1 ].fire( page );
	const t = newest( page );
	await t.getByRole( 'button', { name: 'Dismiss' } ).focus();
	await expect( t ).toHaveClass( /toast--paused/ );
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
} );

test( 'danger is an alert and stays until dismissed; no time bar', async ( { page } ) => {
	await SCREENS[ 4 ].fire( page );
	const t = page.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t turn off MCP Server.' } );
	await expect( t ).toHaveClass( /toast--danger/ );
	await expect( t.locator( '.toast__icon use' ) ).toHaveAttribute( 'href', '#flareo-i-alert-circle' );
	await expect( t.locator( '.toast__time' ) ).toHaveCount( 0 );
	await page.mouse.move( 640, 200 );
	await page.waitForTimeout( 6000 );
	await expect( t ).toBeVisible();
	await t.getByRole( 'button', { name: 'Dismiss' } ).click();
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );
} );

test( 'at most 3 stack, newest at the bottom; a 4th drops the oldest; a repeat replaces its twin', async ( { page } ) => {
	await page.goto( '/?screen=knowledge' );
	const fired: string[] = [];
	for ( const title of [ 'Pricing and licences', 'Refund policy', 'Setting up the header', 'WooCommerce support' ] ) {
		const row = page.locator( '.list-table__table tr', { has: page.getByRole( 'link', { name: title, exact: true } ) } );
		await row.hover();
		await row.getByRole( 'link', { name: /^(Move to draft|Make active): / } ).click();
		await expect( newest( page ) ).toContainText( title );
		fired.push( ( await newest( page ).locator( '.toast__title' ).textContent() ) ?? '' );
	}
	await page.mouse.move( 640, 10 );
	const live = page.locator( '.toast:not(.toast--leaving)' );
	await expect( live ).toHaveCount( 3 );
	await expect( live.locator( '.toast__title' ) ).toHaveText( fired.slice( 1 ) );
	// Newest at the bottom.
	const ys = await live.evaluateAll( ( els ) => els.map( ( e ) => e.getBoundingClientRect().top ) );
	expect( [ ...ys ].sort( ( a, b ) => a - b ) ).toEqual( ys );
	// The same message again replaces its twin rather than stacking a copy.
	const woo = page.locator( '.list-table__table tr', { has: page.getByRole( 'link', { name: 'WooCommerce support', exact: true } ) } );
	for ( let i = 0; i < 2; i++ ) {
		await woo.hover();
		await woo.getByRole( 'link', { name: /^(Move to draft|Make active): / } ).click();
	}
	await page.mouse.move( 640, 10 );
	await expect( live.locator( '.toast__title' ) ).toHaveText( [ fired[ 2 ], '“WooCommerce support” moved to draft.', fired[ 3 ] ] );
} );

for ( const theme of [ 'light', 'dark' ] ) {
	test( `axe: success with detail and danger, ${ theme }`, async ( { page } ) => {
		if ( theme === 'dark' ) await page.addInitScript( () => window.localStorage.setItem( 'flareo-admin-theme', 'dark' ) );
		await SCREENS[ 0 ].fire( page );
		await expect( page.locator( '.toast__detail' ) ).toBeVisible();
		await newest( page ).hover();
		await settled( newest( page ) );
		let r = await new AxeBuilder( { page } ).include( '.toast-region' ).analyze();
		expect( r.violations ).toEqual( [] );
		await SCREENS[ 4 ].fire( page );
		await expect( page.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t' } ) ).toBeVisible();
		await settled( newest( page ) );
		r = await new AxeBuilder( { page } ).include( '.toast-region' ).analyze();
		expect( r.violations ).toEqual( [] );
	} );
}

test( 'reduced motion: a fade only, no time bar, still timed (not cut short by the global rule)', async ( { page } ) => {
	await page.emulateMedia( { reducedMotion: 'reduce' } );
	await SCREENS[ 1 ].fire( page );
	const t = newest( page );
	await expect( t ).toBeVisible();
	await expect( t.locator( '.toast__time' ) ).toBeHidden();
	expect( await t.evaluate( ( el ) => getComputedStyle( el ).animationDuration ) ).not.toBe( '1e-05s' );
	await page.mouse.move( 640, 10 );
	await page.waitForTimeout( 3000 );
	await expect( t ).toBeVisible();
	await expect( page.locator( '.toast' ) ).toHaveCount( 0, { timeout: 4000 } );
} );
