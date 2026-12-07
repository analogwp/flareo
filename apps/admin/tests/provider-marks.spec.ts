// D26 addendum (DSGN brands/providers-spec.md): every provider has its mark in a 28 px slot, aria-hidden, in the
// wizard Provider tiles, the API Providers rows, a new provider's card and the Add provider list. The marks are files
// in assets/providers/ (no JS cost): one-colour marks are masks in ink, OpenRouter and LM Studio keep their colours on
// a white tile (also in dark). Built admin.js against dev/mock-api.ts.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Locator, type Page } from '@playwright/test';

const ORDER = [ 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio', 'custom' ];

/** The mark file each slot points at, its box and how it draws. */
const marks = ( l: Locator ) =>
	l.evaluateAll( ( els ) =>
		els.map( ( el ) => {
			const s = getComputedStyle( el );
			const r = el.getBoundingClientRect();
			const img = ( s.maskImage && s.maskImage !== 'none' ? s.maskImage : s.backgroundImage ) || '';
			return { file: ( img.match( /assets\/providers\/([a-z]+)\.svg/ ) ?? [] )[ 1 ], w: r.width, h: r.height, hidden: el.getAttribute( 'aria-hidden' ), mask: s.maskImage !== 'none', bg: s.backgroundColor };
		} )
	);

/** Every mark file the page asked for answered 200 as SVG. */
const loaded = async ( p: Page ) => {
	const files = await p.evaluate( () => [ ...new Set( [ ...document.querySelectorAll( '.pmark' ) ].map( ( el ) => getComputedStyle( el ).getPropertyValue( '--pmark' ).match( /url\("(.+)"\)/ )?.[ 1 ] ) ) ] );
	for ( const f of files ) {
		const res = await p.request.get( f! );
		expect( res.status(), f ).toBe( 200 );
		expect( res.headers()[ 'content-type' ] ).toContain( 'image/svg+xml' );
	}
	return files.length;
};

test( 'wizard: each Provider tile has its mark, 28 px and hidden from screen readers @mobile', async ( { page } ) => {
	await page.goto( '/?screen=setup&step=provider&provider=none' );
	const group = page.getByRole( 'group', { name: 'Provider' } );
	await expect( group.getByRole( 'radio' ) ).toHaveCount( 11 );
	const got = await marks( group.locator( '.pmark' ) );
	expect( got.map( ( m ) => m.file ) ).toEqual( ORDER );
	for ( const m of got ) expect( [ m.w, m.h, m.hidden ] ).toEqual( [ 28, 28, 'true' ] );
	// One-colour marks are masks; the two colour marks sit on a white tile.
	expect( got.filter( ( m ) => ! m.mask ).map( ( m ) => m.file ) ).toEqual( [ 'openrouter', 'lmstudio' ] );
	for ( const m of got.filter( ( m ) => ! m.mask ) ) expect( m.bg ).toBe( 'rgb(255, 255, 255)' );
	// The radios keep their names (the mark adds none).
	await expect( page.getByRole( 'radio', { name: /^Anthropic/ } ) ).toBeVisible();
	expect( await loaded( page ) ).toBe( 11 );
} );

test( 'API Providers: rows, a new card and the Add list show marks; custom-* uses the Custom mark @mobile', async ( { page } ) => {
	await page.goto( '/?screen=mcp&tab=providers&keys=all&custom=Company' );
	await expect( page.locator( '.providers__list .skeleton' ) ).toHaveCount( 0 );
	const rows = page.locator( '.prow__btn' );
	await expect( rows.first() ).toBeVisible();
	const got = await marks( rows.locator( '.pmark' ) );
	expect( got.length ).toBe( await rows.count() );
	for ( const m of got ) expect( [ m.w, m.h, m.hidden ] ).toEqual( [ 28, 28, 'true' ] );
	expect( got.map( ( m ) => m.file ) ).toContain( 'custom' );
	// The mark sits left of the name, centred on the row's two lines; the names still line up.
	const lefts = await rows.locator( '.prow__title' ).evaluateAll( ( els ) => els.map( ( el ) => Math.round( el.getBoundingClientRect().left ) ) );
	expect( new Set( lefts ).size ).toBe( 1 );
	// The rows keep their accessible names.
	await expect( page.getByRole( 'button', { name: /^Anthropic \(Claude\)/ } ) ).toBeVisible();

	// Add list: each option has the provider's mark.
	await page.getByRole( 'button', { name: 'Add provider' } ).click();
	await page.locator( '#flareo-add-provider' ).click();
	const options = page.locator( '[role="listbox"] [role="option"]' );
	await expect( options.first() ).toBeVisible();
	const ids = await options.evaluateAll( ( els ) => els.map( ( el ) => el.getAttribute( 'data-value' ) ) );
	const files = ( await marks( options.locator( '.pmark' ) ) ).map( ( m ) => m.file );
	expect( files ).toEqual( ids.map( ( id ) => ( ORDER.includes( id! ) ? id : 'custom' ) ) );
	await options.filter( { has: page.locator( '.pmark--openrouter' ) } ).click();
	// The new provider's card has the mark next to its heading.
	await expect( page.locator( '.provider__head .pmark--openrouter' ) ).toBeVisible();
	expect( await loaded( page ) ).toBeGreaterThan( 1 );
} );

test( 'dark look: one-colour marks follow the ink, the colour tiles stay white; axe is clean', async ( { page } ) => {
	// The wizard has no look switch; the look is kept, so switch it on another screen first.
	await page.goto( '/?screen=knowledge' );
	await page.locator( '.plugin__theme-toggle' ).click();
	await expect( page.locator( '.flareo-admin[data-theme="dark"]' ) ).toBeVisible();
	await page.goto( '/?screen=setup&step=provider&provider=none' );
	await expect( page.locator( '.flareo-admin[data-theme="dark"]' ) ).toBeVisible();
	const group = page.getByRole( 'group', { name: 'Provider' } );
	const ink = await page.locator( '.choice__title' ).first().evaluate( ( el ) => getComputedStyle( el ).color );
	await expect.poll( () => group.locator( '.pmark--anthropic' ).evaluate( ( el ) => getComputedStyle( el ).backgroundColor ) ).toBe( ink );
	expect( await group.locator( '.pmark--lmstudio' ).evaluate( ( el ) => getComputedStyle( el ).backgroundColor ) ).toBe( 'rgb(255, 255, 255)' );
	const axe = await new AxeBuilder( { page } ).include( '.flareo-admin' ).analyze();
	expect( axe.violations ).toEqual( [] );
} );
