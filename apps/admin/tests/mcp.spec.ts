// 1.1 (PR 4a; DSGN mcp-spec, onboarding-spec §6; D19 ia-d19-spec): Connections. Three page tabs in the band (real
// links): MCP Server · API Providers · Change log (D18 dropped Approvals; API Providers has its own spec). Connect: the Server card (URL + copy, "Check the server", turn off), the MCP Adapter card
// until the adapter is active, the steps per app type, connected apps with Revoke, and the Safety card.
// Change log: views, filters in the URL, undo with the conflict modal.
import { expect, test, type Page } from '@playwright/test';
import { choose } from './helpers/select';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=mcp${ query }` );
	await expect( p.locator( '.page-header__title' ) ).toBeVisible(); // D25: the tab's own heading
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posted = async ( p: Page, end: string ) => ( await calls( p ) ).filter( ( c ) => c.method !== 'GET' && c.path.split( '?' )[ 0 ].endsWith( end ) );

test( 'the band nav: MCP Server · API Providers · Change log, as real links; no Approvals tab or count (D18, D19) @mobile', async ( { page } ) => {
	await open( page );
	const nav = page.getByRole( 'navigation', { name: 'Connections' } );
	await expect( nav.getByRole( 'link' ) ).toHaveText( [ 'MCP Server', 'API Providers', 'Change log' ] );
	await expect( nav.getByRole( 'link', { name: 'MCP Server' } ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( nav.getByRole( 'link', { name: 'MCP Server' } ) ).toHaveAttribute( 'href', /page=flareo&tab=mcp$/ );
	await expect( nav.getByRole( 'link', { name: 'API Providers' } ) ).toHaveAttribute( 'href', /page=flareo&tab=providers$/ );
	await expect( nav.getByRole( 'link', { name: 'Change log' } ) ).toHaveAttribute( 'href', /page=flareo&tab=changes$/ );
	await expect( nav.locator( '.tabs__count' ) ).toHaveCount( 0 );
	// The first paint asks for nothing the page didn't preload.
	expect( ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ) ).toEqual( [] );
	// An old &tab=approvals link opens MCP Server.
	await open( page, '&tab=approvals' );
	await expect( nav.getByRole( 'link', { name: 'MCP Server' } ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( page.locator( '#flareo-mcp-url' ) ).toBeVisible();
	await expect( page.locator( '.flareo-admin' ) ).not.toContainText( /approval/i );
} );

test( 'Connect: the URL copies, the steps follow the app type, the CLI command names Flareo\'s server', async ( { page, context, browserName } ) => {
	test.skip( browserName !== 'chromium', 'clipboard permissions are Chromium-only in Playwright' );
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await open( page );
	await expect( page.locator( '#flareo-mcp-url' ) ).toHaveValue( 'https://example.com/wp-json/flareo/mcp' );
	await page.locator( '.copy-field' ).getByRole( 'button', { name: 'Copy' } ).click();
	await expect( page.locator( '.copy-field' ).getByRole( 'button', { name: 'Copied' } ) ).toBeVisible();
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe( 'https://example.com/wp-json/flareo/mcp' );

	await expect( page.locator( 'section.card', { has: page.locator( '#flareo-mcp-connect' ) } ) ).toContainText( 'Your app will list 4 tools. They reach every Flareo ability, and other plugins’ abilities you allow.' );
	// D26: the setup wizard's picker (ConnectPicker), 8 apps.
	const group = page.getByRole( 'group', { name: 'Pick your app' } );
	await expect( group.getByRole( 'radio' ) ).toHaveCount( 8 );
	await expect( page.locator( '.steps__item' ) ).toHaveCount( 3 );
	await group.getByRole( 'radio', { name: 'Grok Build' } ).check();
	await expect( page.locator( '.code-block code' ) ).toContainText( '"url": "https://example.com/wp-json/flareo/mcp"' );
	await group.getByRole( 'radio', { name: 'WP-CLI' } ).check();
	await expect( page.locator( '.code-block code' ) ).toHaveText( /^wp mcp-adapter serve --server=flareo --user=/ );
	// Remembered in this browser.
	await page.reload();
	await expect( group.getByRole( 'radio', { name: 'WP-CLI' } ) ).toBeChecked();
} );

test( 'Check the server: good, then a fixable fallback', async ( { page } ) => {
	await open( page );
	await page.getByRole( 'button', { name: 'Check the server' } ).click();
	await expect( page.locator( '.notice--success' ) ).toContainText( 'The server answers, and sign-in works.' );
	await open( page, '&selftest=fallback' );
	await page.getByRole( 'button', { name: 'Check the server' } ).click();
	await expect( page.locator( '.notice--warning' ) ).toContainText( 'Your host removes the Authorization header.' );
	await page.getByRole( 'button', { name: 'Add the .htaccess line' } ).click();
	await expect( page.locator( '.notice--success' ) ).toBeVisible();
	expect( await posted( page, '/admin/mcp/self-test/fix' ) ).toHaveLength( 1 );
} );

test( 'turning MCP Server off asks first', async ( { page } ) => {
	await open( page );
	await page.getByText( 'MCP Server is on' ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Turn off MCP Server?' } );
	await expect( dialog ).toHaveText( /Every connected app loses access right away\. Connections and the change log are kept\./ );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	expect( await posted( page, '/features' ) ).toEqual( [] );
} );

test( 'connected apps: who each acts as, Read / Edit access, Change access, Revoke asks first @mobile', async ( { page } ) => {
	await open( page );
	const table = page.locator( 'section.card', { has: page.locator( '#flareo-mcp-apps' ) } ).locator( 'table' );
	await expect( table.locator( 'tbody tr' ) ).toHaveCount( 2 );
	await expect( table.locator( 'tbody tr' ).first() ).toContainText( 'Rio Admin' );
	await expect( table.locator( 'tbody tr' ).first() ).toContainText( 'claude.ai' );
	// D22: Read, Edit or both, one badge.
	await expect( table.locator( 'tbody tr' ).first().locator( '.badge' ) ).toHaveText( 'Read + Edit' );
	await expect( table.locator( 'tbody tr' ).nth( 1 ).locator( '.badge' ) ).toHaveText( 'Read' );
	// Change access: the approve screen's two checkboxes; none ticked can't be saved.
	// By keyboard, so focus starts on the button in every engine (WebKit doesn't focus a clicked button).
	await page.getByRole( 'button', { name: 'Change access: Claude' } ).focus();
	await page.keyboard.press( 'Enter' );
	const change = page.getByRole( 'dialog', { name: 'Change access: Claude' } );
	const read = change.getByRole( 'checkbox', { name: /^Read:/ } );
	const edit = change.getByRole( 'checkbox', { name: /^Edit:/ } );
	await expect( change.getByRole( 'group', { name: 'What can this app do?' } ) ).toBeVisible();
	await expect( read ).toBeChecked();
	await expect( edit ).toBeChecked();
	await expect( change ).toContainText( 'This app can do anything you can do on this site.' );
	await read.uncheck();
	await edit.uncheck();
	await expect( change.getByRole( 'alert' ) ).toHaveText( 'Tick Read, Edit or both.' );
	await expect( change.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
	await edit.check();
	await change.getByRole( 'button', { name: 'Save' } ).click();
	await expect( change ).toBeHidden();
	await expect( page.locator( '.toast' ).last() ).toContainText( 'Claude’s access is now Edit.' );
	await expect( table.locator( 'tbody tr' ).first().locator( '.badge' ) ).toHaveText( 'Edit' );
	await expect( page.getByRole( 'button', { name: 'Change access: Claude' } ) ).toBeFocused();
	expect( ( await posted( page, '/admin/mcp/apps/1/a1b2c3d4e5f60718' ) )[ 0 ].data ).toEqual( { scope: [ 'edit' ] } );
	await page.getByRole( 'button', { name: 'Revoke Cursor' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Revoke Cursor?' } );
	await expect( dialog ).toContainText( 'loses access' );
	await dialog.getByRole( 'button', { name: 'Revoke' } ).click();
	await expect( table.locator( 'tbody tr' ) ).toHaveCount( 1 );
	await expect( page.locator( '.toast' ).last() ).toContainText( 'Cursor is disconnected.' );
	expect( ( await posted( page, '/admin/mcp/apps/2/0f1e2d3c4b5a6978' ) )[ 0 ].method ).toBe( 'DELETE' );
} );

test( 'no apps yet: the empty state', async ( { page } ) => {
	await open( page, '&apps=0' );
	await expect( page.getByRole( 'heading', { name: 'No apps connected yet' } ) ).toBeVisible();
} );

test( 'Safety: no Bypass approvals (D18); retention and rate save together', async ( { page } ) => {
	await open( page );
	const safety = page.getByRole( 'complementary', { name: 'Safety' } );
	await expect( safety.getByRole( 'checkbox', { name: /Bypass/ } ) ).toHaveCount( 0 );

	await choose( safety.locator( '#flareo-mcp-retention' ), '365' );
	await safety.locator( '#flareo-mcp-rate' ).fill( '120' );
	await safety.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect.poll( async () => ( await posted( page, '/admin/mcp/settings' ) ).map( ( c ) => c.data ) ).toEqual( [ { retention_days: 365, rate_per_minute: 120 } ] );
	await expect( safety.getByRole( 'button', { name: 'Save changes' } ) ).toHaveCount( 0 );

	await safety.getByText( 'Also allow MCP Adapter\'s default server' ).click();
	await expect( safety.locator( '.notice--warning' ) ).toContainText( 'The default server is on. Apps that use it skip Flareo AI\'s change log and undo.' );
} );

test( 'http:// and a subfolder install each say what works instead', async ( { page } ) => {
	await open( page, '&http=1&subfolder=1' );
	await expect( page.locator( 'section.card', { has: page.locator( '#flareo-mcp-server' ) } ) ).toContainText( 'Claude.ai and ChatGPT need HTTPS.' );
	await expect( page.getByText( 'This site lives in a subfolder' ) ).toBeVisible();
} );

/* ------------------------------------------------------------------ D14: other plugins' changes in the log */

test( 'Safety has no other-plugins switch, and no pointer to Context (D19; owner removed the pointer)', async ( { page } ) => {
	await open( page );
	const safety = page.getByRole( 'complementary', { name: 'Safety' } );
	await expect( safety.getByRole( 'checkbox', { name: /Other plugins’ abilities/ } ) ).toHaveCount( 0 );
	await expect( safety ).not.toContainText( 'Other plugins’ abilities are now in Context' );
	await expect( safety.getByRole( 'link', { name: 'Go to Abilities' } ) ).toHaveCount( 0 );
} );

test( 'Change log: another plugin\'s change has no Undo', async ( { page } ) => {
	await open( page, '&tab=changes&others=rows' );
	const row = page.locator( '.list-table tbody tr' ).first();
	await expect( row ).toContainText( 'Run “Update form”' );
	await expect( row ).toContainText( 'Another plugin’s change: can’t undo here' );
	await expect( row.getByRole( 'button', { name: /Undo/ } ) ).toHaveCount( 0 );
} );

/* ------------------------------------------------------------------ MCP Adapter card (onboarding-spec §6) */

test( 'adapter absent: Install replaces the URL and steps, and uses WordPress\'s own installer @mobile', async ( { page } ) => {
	await open( page, '&adapter=absent' );
	await expect( page.getByRole( 'heading', { name: 'Install MCP Adapter to finish' } ) ).toBeVisible();
	await expect( page.locator( '#flareo-mcp-url' ) ).toHaveCount( 0 );
	await expect( page.locator( '.steps' ) ).toHaveCount( 0 );
	await page.getByRole( 'button', { name: 'Install MCP Adapter' } ).click();
	// The page reloads (the endpoint only exists on a new request) and says so once.
	await expect( page.locator( '.toast' ).last() ).toContainText( 'MCP Adapter is active.' );
} );

test( 'adapter install fails: the error from WordPress, and Try again', async ( { page } ) => {
	await open( page, '&adapter=absent&install=fail' );
	await page.getByRole( 'button', { name: 'Install MCP Adapter' } ).click();
	const card = page.locator( '[data-adapter="failed"]' );
	await expect( card.getByRole( 'alert' ) ).toContainText( 'WordPress said: Destination folder already exists.' );
	await expect( card.getByRole( 'button', { name: 'Try again' } ) ).toBeEnabled();
	expect( ( await posted( page, '/wp/v2/plugins' ) )[ 0 ].data ).toEqual( { slug: 'mcp-adapter', status: 'active' } );
} );

test( 'adapter states: inactive, old, no installs, no permission, newer', async ( { page } ) => {
	await open( page, '&adapter=inactive&install=fail' );
	await page.getByRole( 'button', { name: 'Activate MCP Adapter' } ).click();
	expect( await posted( page, '/wp/v2/plugins/mcp-adapter/mcp-adapter' ) ).toHaveLength( 1 );

	await open( page, '&adapter=old' );
	await expect( page.locator( '.adapter--warn' ) ).toContainText( 'This site has MCP Adapter 0.6.1. Flareo AI needs 0.7.2 or newer' );
	await expect( page.getByRole( 'link', { name: 'Go to updates' } ) ).toHaveAttribute( 'href', '/wp-admin/update-core.php' );

	await open( page, '&adapter=nofilemods' );
	await expect( page.getByText( 'Plugin installs are turned off on this site.' ) ).toBeVisible();
	await expect( page.locator( '.adapter button' ) ).toHaveCount( 0 );

	await open( page, '&adapter=noperm' );
	await expect( page.getByText( 'Ask an administrator who can install plugins' ) ).toBeVisible();

	await open( page, '&adapter=newer' );
	await expect( page.locator( '#flareo-mcp-url' ) ).toBeVisible();
	await expect( page.locator( '.adapter-note' ) ).toContainText( 'MCP Adapter 0.8.0 is newer' );
	await page.locator( '.adapter-note' ).getByRole( 'button', { name: 'Dismiss' } ).click();
	await page.reload();
	await expect( page.locator( '#flareo-mcp-url' ) ).toBeVisible();
	await expect( page.locator( '.adapter-note' ) ).toHaveCount( 0 );
} );

/* ------------------------------------------------------------------ Change log */

test( 'Change log: views with counts, filters in the URL, undo only where it can @mobile', async ( { page } ) => {
	await open( page, '&tab=changes' );
	const views = page.getByRole( 'list', { name: 'Filter by status' } );
	await expect( views.getByRole( 'link' ) ).toHaveText( [ 'All (4)', 'Applied (3)', 'Undone (1)' ] );
	const rows = page.locator( '.list-table tbody tr' );
	await expect( rows ).toHaveCount( 4 );
	await expect( rows.nth( 2 ) ).toContainText( 'Undone' );
	await expect( rows.nth( 3 ) ).toContainText( 'Can\'t be undone' ); // D21: from the server's undoable, no access class
	await expect( page.locator( '.list-table thead' ) ).not.toContainText( 'Type' );
	await expect( page.locator( '.list-table' ) ).not.toContainText( /Permanent|\bView\b/ );

	await views.getByRole( 'link', { name: /Applied/ } ).click();
	await expect( rows ).toHaveCount( 3 );
	await expect( page ).toHaveURL( /status=applied/ );
	await page.locator( '#flareo-log-search' ).fill( 'hello' );
	await page.getByRole( 'button', { name: 'Search', exact: true } ).click();
	await expect( rows ).toHaveCount( 1 );
	await expect( page ).toHaveURL( /search=hello/ );
	// A bookmarked view opens as it was left.
	await page.reload();
	await expect( page.locator( '#flareo-log-search' ) ).toHaveValue( 'hello' );
	await expect( rows ).toHaveCount( 1 );
} );

test( 'Change log: the details drawer shows the diff; undo, and the conflict modal', async ( { page } ) => {
	await open( page, '&tab=changes&undo=conflict' );
	await page.getByRole( 'link', { name: 'Updated the post "Spring sale"' } ).click();
	const drawer = page.getByRole( 'dialog', { name: 'Updated the post "Spring sale"' } );
	// 1.1.1: only the changed word is marked; the rest of the text is context.
	await expect( drawer.locator( '.diff del' ) ).toHaveText( 'Old' );
	await expect( drawer.locator( '.diff ins' ) ).toHaveText( 'New' );
	await expect( drawer.locator( '.diff dd' ).filter( { has: page.locator( 'del' ) } ) ).toHaveText( 'Old New text.' );
	// D14: the app reaches abilities through 4 MCP tools; the log names the ability.
	await expect( drawer.locator( '.kv' ) ).toContainText( 'Abilityflareo/post-update' );
	await drawer.getByRole( 'button', { name: 'Undo this change' } ).click();
	const modal = page.getByRole( 'dialog', { name: 'Undo Claude\'s change?' } );
	await expect( modal ).toContainText( 'by Sam Editor 10 minutes ago' );
	await modal.getByRole( 'button', { name: 'Undo anyway' } ).click();
	await expect( page.locator( '.toast' ).last() ).toContainText( 'Change undone.' );
	const undos = await posted( page, '/admin/mcp/changes/1/undo' );
	expect( undos.map( ( c ) => c.data ) ).toEqual( [ {}, { force: true } ] );
	await expect( page.locator( '.list-table tbody tr' ).first() ).toContainText( 'Undone' );
} );

test.describe( '1.1.1: in a browser east of UTC', () => {
	test.use( { timezoneId: 'Asia/Kolkata' } );
	for ( const mode of [ 'conflict', 'conflict-legacy' ] ) {
		test( `the conflict modal gives the edit's real age (${ mode })`, async ( { page } ) => {
			await open( page, `&tab=changes&undo=${ mode }` );
			await page.getByRole( 'link', { name: 'Updated the post "Spring sale"' } ).click();
			await page.getByRole( 'dialog', { name: 'Updated the post "Spring sale"' } ).getByRole( 'button', { name: 'Undo this change' } ).click();
			await expect( page.getByRole( 'dialog', { name: 'Undo Claude\'s change?' } ) ).toContainText( 'by Sam Editor 10 minutes ago' );
		} );
	}
} );

test( 'Change log: nothing yet', async ( { page } ) => {
	await open( page, '&tab=changes&changes=0' );
	await expect( page.getByRole( 'heading', { name: 'No changes yet' } ) ).toBeVisible();
} );

test( 'no sideways scroll at 390 px on each tab @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	for ( const tab of [ '', '&tab=providers', '&tab=changes', '&adapter=absent', '&mcp=off' ] ) {
		await open( page, tab );
		await page.waitForLoadState( 'networkidle' );
		const over = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
		expect( over, tab || 'connect' ).toBeLessThanOrEqual( 0 );
	}
} );

/* ------------------------------------------------------------------ D19: MCP Server off */

test( 'MCP off: opens on API Providers; MCP Server and Change log say Off and show the off card, loading nothing of the module @mobile', async ( { page } ) => {
	await open( page, '&mcp=off' );
	const nav = page.getByRole( 'navigation', { name: 'Connections' } );
	await expect( nav.getByRole( 'link', { name: 'API Providers' } ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( nav.getByRole( 'link', { name: 'MCP Server Off' } ) ).toBeVisible();
	await expect( nav.getByRole( 'link', { name: 'Change log Off' } ) ).toBeVisible();
	await expect( page.getByRole( 'heading', { name: 'API Providers', level: 2 } ) ).toBeVisible();
	for ( const tab of [ 'mcp', 'changes' ] ) {
		await open( page, `&mcp=off&tab=${ tab }` );
		await expect( page.getByRole( 'heading', { name: 'MCP Server is turned off' } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Turn on MCP Server' } ) ).toBeVisible();
		expect( ( await calls( page ) ).filter( ( c ) => c.path.includes( '/admin/mcp' ) ) ).toEqual( [] );
	}
	await open( page, '&mcp=off&tab=mcp&role=editor' );
	await expect( page.getByText( 'Ask an administrator to turn it on.' ) ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Turn on MCP Server' } ) ).toHaveCount( 0 );
} );

test( 'MCP off: Turn on MCP Server posts the feature switch and reloads', async ( { page } ) => {
	await open( page, '&mcp=off&tab=mcp' );
	await page.evaluate( () => addEventListener( 'pagehide', () => sessionStorage.setItem( 'calls', JSON.stringify( ( window as any ).__kbCalls ) ) ) );
	await page.getByRole( 'button', { name: 'Turn on MCP Server' } ).click();
	// The reload can land mid-evaluate: read again on the next poll.
	const saved = () => page.evaluate( () => sessionStorage.getItem( 'calls' ) ).catch( () => null );
	await expect.poll( async () => ( JSON.parse( ( await saved() ) || '[]' ) as { method: string; path: string; data?: any }[] ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/features' ) ).map( ( c ) => c.data ) ).toEqual( [ { module: 'mcp', on: true } ] );
} );

// Owner bug: the Server card's long description squeezed the header switch. D25 (owner): the switch moved into the body,
// the first control above "MCP server URL", flush with it; the header keeps the title and the description only.
for ( const w of [ 1280, 375 ] ) {
	test( `${ w }: the Server card's switch is the first body control, above the URL, its label on one line @mobile`, async ( { page } ) => {
		await page.setViewportSize( { width: w, height: 900 } );
		await open( page );
		const card = page.locator( '#flareo-mcp-server' ).locator( 'xpath=ancestor::section[1]' );
		await expect( card.locator( '.card__header .toggle' ) ).toHaveCount( 0 );
		const toggle = card.locator( '.toggle' ).first();
		await expect( toggle ).toContainText( 'MCP Server is on' );
		const track = ( await toggle.locator( '.toggle__track' ).boundingBox() )!;
		const label = ( await toggle.locator( '> span:not(.toggle__track)' ).boundingBox() )!;
		const line = await toggle.evaluate( ( el ) => parseFloat( getComputedStyle( el ).lineHeight ) || 20 );
		expect( label.height ).toBeLessThan( line * 1.5 ); // one line
		expect( label.x ).toBeGreaterThan( track.x + track.width - 1 ); // beside the switch, not under it
		expect( Math.abs( label.y + label.height / 2 - ( track.y + track.height / 2 ) ) ).toBeLessThan( 8 );
		const url = ( await card.getByText( 'MCP server URL', { exact: true } ).boundingBox() )!;
		const desc = ( await card.locator( '.card__header' ).boundingBox() )!;
		expect( track.y ).toBeGreaterThan( desc.y + desc.height - 1 ); // under the header
		expect( track.y + track.height ).toBeLessThan( url.y ); // above the URL label
		expect( Math.abs( track.x - url.x ) ).toBeLessThanOrEqual( 1 ); // the same left edge
		await expect( card ).not.toContainText( 'Permanent' );
	} );
}
