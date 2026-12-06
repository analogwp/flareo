// D34 (ARCH, DSGN design/savebar): the page-level save bar is always shown on AI Chatbot → Settings, fixed to the bottom
// of the viewport from the WP menu's edge (160 px, 36 px folded or auto-folded, 0 at ≤782 px). Clean: "All changes saved",
// Discard and Save aria-disabled. Dirty: both enabled. A failed save keeps it dirty, with a danger toast above it.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

const bar = ( p: Page ) => p.locator( '.save-bar' );
const status = ( p: Page ) => p.locator( '.save-bar__message' );
const saveBtn = ( p: Page ) => bar( p ).getByRole( 'button', { name: /^Sav/ } );
const discard = ( p: Page ) => bar( p ).getByRole( 'button', { name: 'Discard' } );
const posts = async ( p: Page ) => ( await p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string }[] ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/settings' ) ).length;
const edit = ( p: Page ) => p.locator( '#flareo-brand-name' ).fill( 'Acme support' );

/** Closes the live preview's panel (its launcher toggle), so the toast takes the D34 spot above the launcher. */
const closePreview = async ( p: Page ) => {
	const host = p.locator( 'body > flareo-chat' );
	await expect( host ).toBeAttached();
	await p.evaluate( () => {
		const h = document.querySelector( 'body > flareo-chat' ) as HTMLElement;
		if ( h.hasAttribute( 'data-open' ) ) h.shadowRoot!.querySelector< HTMLElement >( '.flareo-launcher' )!.click();
	} );
	await expect( host ).not.toHaveAttribute( 'data-open', /.*/ );
};

test( 'always shown, from the WP menu edge to the viewport end and bottom: 1280, 900 auto-fold, 375; expanded and folded @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( bar( page ) ).toBeVisible();
	for ( const [ w, h, cls, start ] of [
		[ 1280, 800, '', 160 ],
		[ 1280, 800, 'folded', 36 ],
		[ 900, 800, 'auto-fold', 36 ],
		[ 375, 740, 'auto-fold', 0 ],
		[ 375, 740, '', 0 ],
	] as const ) {
		await page.setViewportSize( { width: w, height: h } );
		await page.evaluate( ( c ) => {
			document.body.classList.remove( 'folded', 'auto-fold' );
			if ( c ) document.body.classList.add( c );
		}, cls );
		const b = ( await bar( page ).boundingBox() )!;
		const where = `${ w } px ${ cls || 'expanded' }`;
		expect( Math.round( b.x ), `start at ${ where }` ).toBe( start );
		expect( Math.round( b.x + b.width ), `end at ${ where }` ).toBe( w );
		expect( Math.round( b.y + b.height ), `bottom at ${ where }` ).toBe( h );
		expect( Math.round( b.height ), `height at ${ where }` ).toBe( w <= 600 ? 108 : 64 );
		// Both buttons on screen and not covered (the preview launcher sits above the bar). An open preview panel is
		// full-screen under 640 px, as on the site, so that case is left out.
		if ( await page.locator( 'flareo-chat #flareo-panel' ).isVisible() ) continue;
		for ( const btn of [ discard( page ), saveBtn( page ) ] ) {
			const r = ( await btn.boundingBox() )!;
			const hit = await page.evaluate( ( [ x, y ] ) => document.elementFromPoint( x, y )?.closest( '.save-bar' ) !== null, [ r.x + r.width / 2, r.y + r.height / 2 ] );
			expect( hit, `button uncovered at ${ where }` ).toBe( true );
		}
	}
} );

test( 'clean: "All changes saved", both buttons aria-disabled and a click does nothing; an edit enables them; Save returns to clean with no toast', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( status( page ) ).toHaveText( 'All changes saved' );
	// SMM 18 §16: the live region says nothing on load or while dirty; "All changes saved" only after a save.
	const live = bar( page ).getByRole( 'status' );
	await expect( live ).toHaveText( '' );
	for ( const b of [ discard( page ), saveBtn( page ) ] ) {
		await expect( b ).toHaveAttribute( 'aria-disabled', 'true' );
		await expect( b ).not.toHaveAttribute( 'disabled', /.*/ ); // still in the tab order
	}
	await saveBtn( page ).click( { force: true } ); // Playwright waits on aria-disabled; a real click does nothing
	await discard( page ).click( { force: true } );
	expect( await posts( page ) ).toBe( 0 );

	await edit( page );
	await expect( status( page ) ).toHaveText( 'Unsaved changes' );
	await expect( live ).toHaveText( '' );
	await expect( saveBtn( page ) ).toHaveAttribute( 'aria-disabled', 'false' );
	await expect( discard( page ) ).toHaveAttribute( 'aria-disabled', 'false' );
	await saveBtn( page ).click();
	await expect( status( page ) ).toHaveText( 'All changes saved' );
	await expect( live ).toHaveText( 'All changes saved' );
	expect( await posts( page ) ).toBe( 1 );
	await expect( page.locator( '.toast' ) ).toHaveCount( 0 );

	// Discard drops the draft.
	await page.locator( '#flareo-brand-name' ).fill( 'Other name' );
	await discard( page ).click();
	await expect( status( page ) ).toHaveText( 'All changes saved' );
	await expect( page.locator( '#flareo-brand-name' ) ).toHaveValue( 'Acme support' );
} );

test( 'a failed save stays dirty; the danger toast sits 16 px or more above the bar @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&settings=fail#chat-box' );
	await closePreview( page ); // the open-panel cases are below
	await edit( page );
	await saveBtn( page ).click();
	const t = page.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t save. Your changes are still here, so try again.' } );
	await expect( t ).toBeVisible();
	await expect( t.locator( '.toast__detail' ) ).toHaveCount( 0 ); // a server error: the title only (SMM 18 §16)
	await expect( status( page ) ).toHaveText( 'Unsaved changes' );
	await expect( saveBtn( page ) ).toHaveAttribute( 'aria-disabled', 'false' );
	// Above the bar by 16 px or more, and above the preview launcher (polled: the toast and launcher animate in).
	await expect.poll( async () => {
		const b = ( await bar( page ).boundingBox() )!;
		const r = ( await t.boundingBox() )!;
		const l = await page.locator( 'flareo-chat .flareo-launcher' ).boundingBox();
		return b.y - ( r.y + r.height ) >= 16 && ( ! l || r.y + r.height <= l.y );
	} ).toBe( true );
} );

test( 'never covers the last field or the end of the page: scrolled to the bottom @mobile', async ( { page } ) => {
	for ( const tab of [ 'chat-box', 'agent', 'human' ] ) {
		await page.goto( `/?screen=settings#${ tab }` );
		await expect( bar( page ) ).toBeVisible();
		await page.evaluate( () => window.scrollTo( 0, document.documentElement.scrollHeight ) );
		const last = await page.locator( '.plugin__body' ).evaluate( ( el ) => el.getBoundingClientRect().bottom );
		const b = ( await bar( page ).boundingBox() )!;
		expect( last, `#${ tab }` ).toBeLessThanOrEqual( b.y );
	}
	// A field reached by Tab scrolls clear of the bar.
	expect( await page.evaluate( () => getComputedStyle( document.documentElement ).scrollPaddingBottom ) ).toBe( page.viewportSize()!.width <= 600 ? '124px' : '80px' );
} );

test( 'the preview launcher sits above the bar', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await closePreview( page );
	const launcher = page.locator( 'flareo-chat .flareo-launcher' );
	await expect( launcher ).toBeAttached();
	await expect.poll( async () => {
		const l = await launcher.boundingBox();
		const b = await bar( page ).boundingBox();
		return !! l && !! b && l.y + l.height <= b.y;
	} ).toBe( true );
} );

test( 'leaving with unsaved changes asks first; a clean page does not', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	const asks = () => page.evaluate( () => {
		const e = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( e );
		return e.defaultPrevented;
	} );
	expect( await asks() ).toBe( false );
	await edit( page );
	expect( await asks() ).toBe( true );
} );

test( 'axe: the bar clean and dirty, light and dark', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await expect( bar( page ) ).toBeVisible();
	const axe = async () => ( await new AxeBuilder( { page } ).include( '.save-bar' ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa' ] ).analyze() ).violations;
	expect( await axe() ).toEqual( [] );
	await edit( page );
	expect( await axe() ).toEqual( [] );
	await page.getByRole( 'button', { name: 'Switch to dark look' } ).click();
	expect( await axe() ).toEqual( [] );
} );

test( 'not on per-card-save screens: API Providers, MCP Server, Plugin settings', async ( { page } ) => {
	for ( const q of [ 'screen=mcp&tab=providers', 'screen=mcp', 'screen=plugin-settings' ] ) {
		await page.goto( `/?${ q }` );
		await expect( page.locator( '.flareo-admin' ).first() ).toBeVisible();
		await expect( bar( page ), q ).toHaveCount( 0 );
	}
} );

// D34 addendum (DSGN): the open preview panel sits above everything, so toasts go where it isn't: the other bottom
// corner, past the WP menu, when there is room (≥ 280 px); else a danger toast closes the panel, focus staying put.
// The harness's offset_x is 24, so 800 px leaves 292 px (783 would leave 275 and close the panel).
const panelOpen = async ( p: Page ) => {
	const host = p.locator( 'body > flareo-chat' );
	await expect( host ).toBeAttached();
	if ( ! ( await host.getAttribute( 'data-open' ) === '' ) ) await p.locator( 'flareo-chat .flareo-launcher' ).click();
	await expect( host ).toHaveAttribute( 'data-open', '' );
	await page_wait( p );
};
const page_wait = ( p: Page ) => p.waitForTimeout( 400 ); // the panel's open animation, then the re-measure
const failSave = async ( p: Page ) => {
	await p.locator( '#flareo-brand-name' ).fill( 'Acme support' );
	await saveBtn( p ).click();
	const t = p.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t save.' } );
	await expect( t ).toBeVisible();
	return t;
};

for ( const [ w, cls, start, width ] of [ [ 1280, '', 184, 360 ], [ 800, 'auto-fold', 60, 292 ] ] as const ) {
	test( `panel open at ${ w }: the toast goes to the bottom-start corner, ${ width } px wide, clear of the panel`, async ( { page } ) => {
		await page.setViewportSize( { width: w, height: 800 } );
		await page.goto( '/?screen=settings&settings=fail#chat-box' );
		await page.evaluate( ( c ) => c && document.body.classList.add( c ), cls );
		await panelOpen( page );
		const t = await failSave( page );
		await t.evaluate( ( el ) => Promise.all( el.getAnimations().map( ( a ) => a.finished ) ) );
		// Re-measured after the panel's animation and the toast's: poll the whole placement.
		await expect.poll( async () => {
			const r = ( await t.boundingBox() )!;
			const b = ( await bar( page ).boundingBox() )!;
			const panel = ( await page.locator( 'flareo-chat #flareo-panel' ).boundingBox() )!;
			return { x: Math.round( r.x ), width: Math.round( r.width ), gap: Math.round( b.y - ( r.y + r.height ) ), clear: r.x + r.width <= panel.x - 24 };
		} ).toEqual( { x: start, width, gap: 16, clear: true } );
		await expect( page.locator( 'body > flareo-chat' ) ).toHaveAttribute( 'data-open', '' ); // the panel stays open
	} );
}

test( 'panel open at 700 (no room): a danger toast closes the panel; focus stays where it was', async ( { page } ) => {
	await page.setViewportSize( { width: 700, height: 800 } );
	await page.goto( '/?screen=settings&settings=fail#chat-box' );
	await page.evaluate( () => document.body.classList.add( 'auto-fold' ) );
	await panelOpen( page );
	await page.locator( '#flareo-brand-name' ).fill( 'Acme support' );
	await saveBtn( page ).focus();
	await page.keyboard.press( 'Enter' );
	await expect( page.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t save.' } ) ).toBeVisible();
	await expect( page.locator( 'body > flareo-chat' ) ).not.toHaveAttribute( 'data-open', /.*/ );
	await expect( saveBtn( page ) ).toBeFocused();
} );

// WPD #127: a refusal (4xx) keeps the server's reason under the title, so the owner knows what to fix.
test( 'a refused save (4xx) shows the server\'s reason under the title', async ( { page } ) => {
	await page.goto( '/?screen=settings&settings=refuse#chat-box' );
	await page.locator( '#flareo-brand-name' ).fill( 'Acme support' );
	await saveBtn( page ).click();
	const t = page.getByRole( 'alert' ).filter( { hasText: 'Couldn\'t save.' } );
	await expect( t.locator( '.toast__title' ) ).toHaveText( 'Couldn\'t save. Your changes are still here.' ); // no "so try again"
	await expect( t.locator( '.toast__detail' ) ).toHaveText( 'Add a key for this provider first.' ); // plain text
	await expect( t.locator( '.toast__detail strong' ) ).toHaveCount( 0 );
	await expect( status( page ) ).toHaveText( 'Unsaved changes' );
} );
