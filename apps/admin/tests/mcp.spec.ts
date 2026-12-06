// 1.1 (PR 4a; DSGN mcp-spec, onboarding-spec §6): MCP Server. Three page tabs in the band (real links): Connect ·
// Approvals · Change log. Connect: the Server card (URL + copy, "Check the server", turn off), the MCP Adapter card
// until the adapter is active, the steps per app type, connected apps with Revoke, and the Safety card.
// Approvals: each request names what happens. Change log: views, filters in the URL, undo with the conflict modal.
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=mcp${ query }` );
	await expect( p.getByRole( 'heading', { name: 'MCP Server', level: 2, exact: true } ) ).toBeVisible();
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const posted = async ( p: Page, end: string ) => ( await calls( p ) ).filter( ( c ) => c.method !== 'GET' && c.path.split( '?' )[ 0 ].endsWith( end ) );

test( 'the band nav: Connect · Approvals with its count · Change log, as real links @mobile', async ( { page } ) => {
	await open( page );
	const nav = page.getByRole( 'navigation', { name: 'MCP Server' } );
	await expect( nav.getByRole( 'link' ) ).toHaveText( [ 'Connect', /^Approvals\s*2/, 'Change log' ] );
	await expect( nav.getByRole( 'link', { name: 'Connect' } ) ).toHaveAttribute( 'aria-current', 'page' );
	await expect( nav.getByRole( 'link', { name: /Approvals/ } ) ).toHaveAttribute( 'href', /page=flareo&tab=approvals$/ );
	await expect( nav.getByRole( 'link', { name: 'Change log' } ) ).toHaveAttribute( 'href', /page=flareo&tab=changes$/ );
	await expect( nav.locator( '.tabs__count' ) ).toContainText( '(2 waiting)' );
	// The first paint asks for nothing the page didn't preload.
	expect( ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ) ).toEqual( [] );
} );

test( 'Connect: the URL copies, the steps follow the app type, the CLI command names Flareo\'s server', async ( { page, context, browserName } ) => {
	test.skip( browserName !== 'chromium', 'clipboard permissions are Chromium-only in Playwright' );
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await open( page );
	await expect( page.locator( '#flareo-mcp-url' ) ).toHaveValue( 'https://example.com/wp-json/flareo/mcp' );
	await page.locator( '.copy-field' ).getByRole( 'button', { name: 'Copy' } ).click();
	await expect( page.locator( '.copy-field' ).getByRole( 'button', { name: 'Copied' } ) ).toBeVisible();
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe( 'https://example.com/wp-json/flareo/mcp' );

	await expect( page.locator( 'section.card', { has: page.locator( '#flareo-mcp-connect' ) } ) ).toContainText( 'Your app will list 4 tools. They reach every Flareo ability, and other plugins’ abilities you allow, within the access you approve.' );
	const group = page.getByRole( 'radiogroup', { name: 'Where you use AI' } );
	await expect( page.locator( '.steps__item' ) ).toHaveCount( 3 );
	await group.getByText( 'Claude Desktop or Cursor' ).click();
	await expect( page.locator( '.code-block code' ) ).toContainText( '"url": "https://example.com/wp-json/flareo/mcp"' );
	await group.getByText( 'WP-CLI' ).click();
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

test( 'turning MCP Server off asks first and names the waiting requests', async ( { page } ) => {
	await open( page );
	await page.getByText( 'MCP Server is on' ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Turn off MCP Server?' } );
	await expect( dialog ).toContainText( '2 requests waiting for approval will be declined.' );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( dialog ).toHaveCount( 0 );
	expect( await posted( page, '/features' ) ).toEqual( [] );
} );

test( 'connected apps: who each acts as, access badges, Revoke asks first @mobile', async ( { page } ) => {
	await open( page );
	const table = page.locator( 'section.card', { has: page.locator( '#flareo-mcp-apps' ) } ).locator( 'table' );
	await expect( table.locator( 'tbody tr' ) ).toHaveCount( 2 );
	await expect( table.locator( 'tbody tr' ).first() ).toContainText( 'Rio Admin' );
	await expect( table.locator( 'tbody tr' ).first() ).toContainText( 'claude.ai' );
	await expect( table.locator( 'tbody tr' ).first().locator( '.badge' ) ).toHaveText( [ 'View', 'Edit' ] );
	await page.getByRole( 'button', { name: 'Revoke Cursor' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Revoke Cursor?' } );
	await expect( dialog ).toContainText( 'loses access' );
	await dialog.getByRole( 'button', { name: 'Revoke' } ).click();
	await expect( table.locator( 'tbody tr' ) ).toHaveCount( 1 );
	await expect( page.locator( '.toast' ) ).toContainText( 'Cursor is disconnected.' );
	expect( ( await posted( page, '/admin/mcp/apps/2/0f1e2d3c4b5a6978' ) )[ 0 ].method ).toBe( 'DELETE' );
} );

test( 'no apps yet: the empty state', async ( { page } ) => {
	await open( page, '&apps=0' );
	await expect( page.getByRole( 'heading', { name: 'No apps connected yet' } ) ).toBeVisible();
} );

test( 'Safety: bypass approvals needs a confirm; retention and rate save together', async ( { page } ) => {
	await open( page );
	const safety = page.getByRole( 'complementary', { name: 'Safety' } );
	await safety.getByText( 'Bypass approvals' ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Run permanent changes without asking?' } );
	await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	expect( await posted( page, '/admin/mcp/settings' ) ).toEqual( [] );
	await expect( safety.getByRole( 'checkbox', { name: /Bypass approvals/ } ) ).not.toBeChecked();

	await safety.locator( '#flareo-mcp-retention' ).selectOption( '365' );
	await safety.locator( '#flareo-mcp-rate' ).fill( '120' );
	await safety.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect.poll( async () => ( await posted( page, '/admin/mcp/settings' ) ).map( ( c ) => c.data ) ).toEqual( [ { retention_days: 365, rate_per_minute: 120 } ] );
	await expect( safety.getByRole( 'button', { name: 'Save changes' } ) ).toHaveCount( 0 );

	await safety.getByText( 'Also allow MCP Adapter\'s default server' ).click();
	await expect( safety.locator( '.notice--warning' ) ).toContainText( 'The default server is on.' );
} );

test( 'http:// and a subfolder install each say what works instead', async ( { page } ) => {
	await open( page, '&http=1&subfolder=1' );
	await expect( page.locator( 'section.card', { has: page.locator( '#flareo-mcp-server' ) } ) ).toContainText( 'Claude.ai and ChatGPT need HTTPS.' );
	await expect( page.getByText( 'This site lives in a subfolder' ) ).toBeVisible();
} );

/* ------------------------------------------------------------------ D14 (4b-2): other plugins' abilities */

test( 'Safety: other plugins, sorted, with what each can do; unticking one saves only that plugin @mobile', async ( { page } ) => {
	await open( page );
	const safety = page.getByRole( 'complementary', { name: 'Safety' } );
	await expect( safety.getByRole( 'checkbox', { name: /Other plugins’ abilities/ } ) ).toBeChecked();
	const list = safety.getByRole( 'group', { name: 'Allowed plugins' } );
	await expect( list.locator( '.plugin-list__name' ) ).toHaveText( [ 'Acme Forms', 'SEO Kit', 'Woo Tools' ] );
	await expect( list.locator( '.plugin-list__meta' ) ).toHaveText( [ '4 abilities · 2 make changes', '1 ability · 1 makes changes', '3 abilities · read-only' ] );
	await expect( list.getByRole( 'checkbox', { name: /SEO Kit/ } ) ).not.toBeChecked();
	await list.getByRole( 'checkbox', { name: /Acme Forms/ } ).uncheck();
	await expect( page.locator( '.toast' ) ).toContainText( 'Acme Forms’s abilities are hidden from apps.' );
	await expect( list.getByRole( 'checkbox', { name: /Acme Forms/ } ) ).not.toBeChecked();
	expect( ( await posted( page, '/admin/mcp/others' ) ).map( ( c ) => c.data ) ).toEqual( [ { sources: { 'acme-forms': false } } ] );
	// The first paint asked for nothing the page didn't preload.
	expect( ( await calls( page ) ).filter( ( c ) => c.method === 'GET' ) ).toEqual( [] );
} );

test( 'Safety: turning other plugins off hides the list and keeps the choices; empty when none share', async ( { page } ) => {
	await open( page );
	const safety = page.getByRole( 'complementary', { name: 'Safety' } );
	await safety.locator( 'label.toggle' ).filter( { hasText: /^Other plugins’ abilities/ } ).click();
	await expect( page.locator( '.toast' ) ).toContainText( 'Other plugins’ abilities are off.' );
	await expect( safety.getByRole( 'group', { name: 'Allowed plugins' } ) ).toHaveCount( 0 );
	await expect( safety ).toContainText( 'Your plugin choices are kept for when you turn it back on' );
	expect( ( await posted( page, '/admin/mcp/others' ) ).map( ( c ) => c.data ) ).toEqual( [ { enabled: false } ] );

	await open( page, '&others=off' );
	await expect( safety.getByRole( 'checkbox', { name: /Other plugins’ abilities/ } ) ).not.toBeChecked();

	await open( page, '&others=0' );
	await expect( safety.locator( '.plugin-list__empty' ) ).toHaveText( 'No other plugin on this site shares abilities yet. New ones show up here.' );
} );

test( 'Approvals: another plugin\'s request names the plugin and says it can\'t be undone here', async ( { page } ) => {
	await open( page, '&tab=approvals&others=rows' );
	const card = page.locator( '#request-52' );
	await expect( card.locator( '.approval__head .badge' ) ).toHaveText( 'From Acme Forms' );
	await expect( card.locator( '.kv' ) ).toContainText( 'PluginAcme Forms' );
	await expect( card.locator( '.kv' ) ).toContainText( 'Abilityacme-forms/entry-delete' );
	await expect( card ).toContainText( 'Acme Forms makes this change, not Flareo AI. It’s logged, but it can’t be undone here.' );
	await card.getByRole( 'button', { name: 'Approve and run' } ).click();
	await expect( card.locator( '.notice--success' ) ).toContainText( 'Approved.' );
	expect( ( await posted( page, '/admin/mcp/approvals/52' ) )[ 0 ].data ).toEqual( { decision: 'approve' } );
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
	await expect( page.locator( '.toast' ) ).toContainText( 'MCP Adapter is active.' );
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

/* ------------------------------------------------------------------ Approvals */

test( 'Approvals: the button names the action; approving answers in place and lowers the count @mobile', async ( { page } ) => {
	await open( page, '&tab=approvals' );
	const nav = page.getByRole( 'navigation', { name: 'MCP Server' } );
	await expect( nav.getByRole( 'link', { name: /Approvals/ } ) ).toHaveAttribute( 'aria-current', 'page' );
	const card = page.locator( '#request-50' );
	await expect( card.getByRole( 'heading', { name: 'Delete the post "Winter sale"' } ) ).toBeVisible();
	await expect( card ).toContainText( 'This can\'t be undone.' );
	await card.getByRole( 'button', { name: 'Approve and delete' } ).click();
	await expect( card.locator( '.notice--success' ) ).toContainText( 'Approved. Claude was told.' );
	await expect( card.getByRole( 'button', { name: 'Approve and delete' } ) ).toBeHidden();
	await expect( nav.locator( '.tabs__count' ) ).toContainText( '1' );
	expect( ( await posted( page, '/admin/mcp/approvals/50' ) )[ 0 ].data ).toEqual( { decision: 'approve' } );
} );

test( 'Approvals: decline, an already-answered request, the link from the app, and the empty state', async ( { page } ) => {
	await open( page, '&tab=approvals&approve=gone' );
	await page.locator( '#request-51' ).getByRole( 'button', { name: 'Decline' } ).click();
	await expect( page.locator( '#request-51' ) ).toContainText( 'This request was already answered or expired' );

	await page.goto( '/?screen=mcp&tab=approvals#request-51' );
	await expect( page.locator( '#request-51' ) ).toBeFocused();

	await open( page, '&tab=approvals&approvals=0' );
	await expect( page.getByRole( 'heading', { name: 'Nothing waiting for approval' } ) ).toBeVisible();
	await expect( page.getByRole( 'navigation', { name: 'MCP Server' } ).locator( '.tabs__count' ) ).toHaveCount( 0 );
} );

/* ------------------------------------------------------------------ Change log */

test( 'Change log: views with counts, filters in the URL, undo only where it can @mobile', async ( { page } ) => {
	await open( page, '&tab=changes' );
	const views = page.getByRole( 'list', { name: 'Filter by status' } );
	await expect( views.getByRole( 'link' ) ).toHaveText( [ 'All (4)', 'Applied (2)', 'Undone (1)', 'Declined (1)' ] );
	const rows = page.locator( '.list-table tbody tr' );
	await expect( rows ).toHaveCount( 4 );
	await expect( rows.nth( 2 ) ).toContainText( 'Undone' );
	await expect( rows.nth( 3 ) ).toContainText( 'Permanent: can\'t undo' );

	await views.getByRole( 'link', { name: /Applied/ } ).click();
	await expect( rows ).toHaveCount( 2 );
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
	await expect( drawer.locator( '.diff del' ) ).toHaveText( 'Old text.' );
	await expect( drawer.locator( '.diff ins' ) ).toHaveText( 'New text.' );
	// D14: the app reaches abilities through 4 MCP tools; the log names the ability.
	await expect( drawer.locator( '.kv' ) ).toContainText( 'Abilityflareo/post-update' );
	await drawer.getByRole( 'button', { name: 'Undo this change' } ).click();
	const modal = page.getByRole( 'dialog', { name: 'Undo Claude\'s change?' } );
	await expect( modal ).toContainText( 'by Sam Editor' );
	await modal.getByRole( 'button', { name: 'Undo anyway' } ).click();
	await expect( page.locator( '.toast' ) ).toContainText( 'Change undone.' );
	const undos = await posted( page, '/admin/mcp/changes/1/undo' );
	expect( undos.map( ( c ) => c.data ) ).toEqual( [ {}, { force: true } ] );
	await expect( page.locator( '.list-table tbody tr' ).first() ).toContainText( 'Undone' );
} );

test( 'Change log: nothing yet', async ( { page } ) => {
	await open( page, '&tab=changes&changes=0' );
	await expect( page.getByRole( 'heading', { name: 'No changes yet' } ) ).toBeVisible();
} );

test( 'no sideways scroll at 390 px on each tab @mobile', async ( { page } ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	for ( const tab of [ '', '&tab=approvals', '&tab=changes', '&adapter=absent' ] ) {
		await open( page, tab );
		await page.waitForLoadState( 'networkidle' );
		const over = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
		expect( over, tab || 'connect' ).toBeLessThanOrEqual( 0 );
	}
} );
