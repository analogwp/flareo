// Settings tabs, 1.0 (DSGN21000x admin-spec §2): pills. Current = flare yellow with the 1.5px midnight edge and midnight
// text; rest = muted text, no fill; hover = the soft fill; keyboard focus = a 2px ring outside a 2px canvas gap. No
// underline and no divider. The same in dark mode and under any wp-admin colour scheme (the band and pills ignore it).
// FLAREO_SHOTS=<dir> saves the tab row.
import { expect, test, type Page } from '@playwright/test';

const shots = process.env.FLAREO_SHOTS;
const tabNamed = ( page: Page, name: string ) => page.locator( '.tabs__tab', { hasText: name } );

const look = ( page: Page, name: string ) =>
	tabNamed( page, name ).evaluate( ( t ) => {
		const cs = getComputedStyle( t );
		return { bg: cs.backgroundColor, color: cs.color, radius: cs.borderTopLeftRadius, height: Math.round( t.getBoundingClientRect().height ), shadow: cs.boxShadow, underline: cs.borderBottomStyle, divider: getComputedStyle( t.parentElement! ).boxShadow };
	} );

async function current( page: Page, name: string, label: string ) {
	const t = tabNamed( page, name );
	await expect( t ).toHaveClass( /tabs__tab--current/ );
	await expect.poll( async () => ( await look( page, name ) ).bg ).toBe( 'rgb(255, 197, 49)' ); // after the colour fade
	const l = await look( page, name );
	// D29 warm ink: --flareo-a-on-brand and --flareo-a-edge (#1E1C18; #141311 in dark).
	const ink = label === 'dark' ? 'rgb(20, 19, 17)' : 'rgb(30, 28, 24)';
	expect( l.color, label ).toBe( ink );
	expect( l.shadow, `${ label }: the inset ink edge` ).toContain( ink );
	expect( l.shadow, `${ label }: the inset ink edge` ).toContain( 'inset' );
	expect( l.radius, label ).toBe( '9999px' );
	expect( l.height, label ).toBe( 36 );
	expect( l.underline, `${ label }: no underline` ).toBe( 'none' );
	expect( l.divider, `${ label }: no divider under the row` ).toBe( 'none' );
	if ( shots ) await page.getByRole( 'navigation', { name: 'Settings sections' } ).screenshot( { path: `${ shots }/tabs-${ label }-${ test.info().project.name }.png` } );
}

test( 'the current tab is the yellow pill with the edge; the others are plain muted text @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	await current( page, 'Chat box', 'light' );
	const other = await look( page, 'Chatbot' );
	expect( other.bg ).toBe( 'rgba(0, 0, 0, 0)' );
	expect( other.color ).toBe( 'rgb(94, 88, 78)' ); // --flareo-a-ink-muted
	await tabNamed( page, 'Human support' ).click();
	await current( page, 'Human support', 'light-human' );
} );

test( 'the same in dark mode @mobile', async ( { page } ) => {
	await page.addInitScript( () => localStorage.setItem( 'flareo-admin-theme', 'dark' ) );
	await page.goto( '/?screen=settings#agent' );
	await expect( page.locator( '.flareo-admin[data-theme="dark"]' ) ).toBeVisible();
	await current( page, 'Chatbot', 'dark' );
	expect( ( await look( page, 'Chat box' ) ).color ).toBe( 'rgb(179, 172, 159)' ); // dark --flareo-a-ink-muted
} );

test( 'another wp-admin colour scheme (Sunrise) changes nothing in the plugin band or the pills', async ( { page } ) => {
	await page.addInitScript( () => document.addEventListener( 'DOMContentLoaded', () => document.documentElement.style.setProperty( '--wp-admin-theme-color', '#dd823b' ) ) );
	await page.goto( '/?screen=settings#chat-box' );
	await current( page, 'Chat box', 'sunrise' );
	expect( await page.locator( '.plugin__topbar' ).evaluate( ( el ) => getComputedStyle( el ).backgroundColor ) ).toBe( 'rgb(30, 28, 24)' );
} );

test( 'after every switch, through the hash and React state, one pill is current @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	for ( const name of [ 'Chatbot', 'Human support', 'Chat box', 'Human support', 'Chatbot' ] ) {
		await tabNamed( page, name ).click();
		await current( page, name, `after-${ name.replace( ' ', '-' ).toLowerCase() }` );
		// One current pill among the Settings sections (the AI Chatbot page's own tabs are a separate row, D10).
		await expect( page.getByRole( 'navigation', { name: 'Settings sections' } ).locator( '.tabs__tab--current' ) ).toHaveCount( 1 );
	}
} );

test( 'hover: the soft fill and ink text, still a pill', async ( { page, isMobile } ) => {
	test.skip( isMobile, 'no hover on touch screens' );
	await page.goto( '/?screen=settings#chat-box' );
	await tabNamed( page, 'Human support' ).hover();
	await expect.poll( async () => ( await look( page, 'Human support' ) ).bg ).toBe( 'rgb(237, 233, 223)' ); // --flareo-a-soft
	const h = await look( page, 'Human support' );
	expect( [ h.color, h.radius ] ).toEqual( [ 'rgb(30, 28, 24)', '9999px' ] );
	await tabNamed( page, 'Chat box' ).hover();
	await current( page, 'Chat box', 'hover-current' ); // the current pill is unchanged by hover
} );

test( 'keyboard: focus moves with Tab, Enter switches; the ring is the focus colour outside a canvas gap @mobile', async ( { page, browserName } ) => {
	await page.goto( '/?screen=settings#chat-box' );
	const agent = tabNamed( page, 'Chatbot' );
	await tabNamed( page, 'Chat box' ).focus();
	// WebKit, like Safari by default, doesn't move Tab focus to links: focus the next tab directly there.
	if ( browserName === 'webkit' ) await agent.focus();
	else await page.keyboard.press( 'Tab' );
	await expect( agent ).toBeFocused();
	if ( browserName !== 'webkit' ) {
		const ring = ( await look( page, 'Chatbot' ) ).shadow;
		expect( ring ).toContain( 'rgb(244, 241, 232)' ); // the canvas gap
		expect( ring ).toContain( 'rgb(30, 28, 24)' ); // --flareo-a-focus
	}
	await page.keyboard.press( 'Enter' );
	await current( page, 'Chatbot', 'focus-current' );
	if ( browserName !== 'webkit' ) expect( ( await look( page, 'Chatbot' ) ).shadow ).toContain( 'rgb(30, 28, 24)' ); // edge + ring together
} );
