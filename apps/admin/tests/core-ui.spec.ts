// 1.1 PR 4c: core-ui.js on wp-admin's own screens (core look, no React). The fixture is the markup the PHP prints
// (contract in the PR), with wp.apiFetch stubbed and logged.
import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const script = () => readFileSync( join( dirname( fileURLToPath( import.meta.url ) ), '../../../build/admin-core/core-ui.js' ), 'utf8' );
const stub = ( fail = '' ) => `
	window.__calls = [];
	window.wp = { i18n: { __: ( s ) => s, sprintf: ( f, ...a ) => { let i = 0; return f.replace( /%(\\d\\$)?s/g, ( m, n ) => a[ n ? Number( n[ 0 ] ) - 1 : i++ ] ); } },
		apiFetch: ( o ) => { window.__calls.push( o ); return ${ fail ? `Promise.reject( { message: '${ fail }' } )` : 'Promise.resolve( {} )' }; } };`;
const notice = `<div class="notice notice-warning is-dismissible" data-flareo-pending="42"><p><strong>Flareo AI:</strong> 2 requests from AI apps are waiting for your approval. <a href="/wp-admin/admin.php?page=flareo&tab=approvals">Review them</a></p><button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss this notice.</span></button></div>`;
const profile = `<h2>Flareo AI: connected apps</h2><table class="form-table" data-flareo-apps><tbody><tr><th>Apps</th><td>
	<table class="widefat striped"><thead><tr><th>App</th><th>Access</th><th>Connected</th><th>Last used</th><th></th></tr></thead><tbody>
	<tr data-app="a1"><td>Claude</td><td>View, Edit</td><td>Nov 24</td><td>5 min ago</td><td><a class="button" href="/wp-admin/admin-post.php?action=flareo_mcp_revoke&id=a1" data-flareo-revoke="a1" data-user="7" data-name="Claude">Revoke</a></td></tr>
	<tr data-app="b2"><td>Cursor</td><td>View</td><td>Dec 3</td><td>Never</td><td><a class="button" href="/wp-admin/admin-post.php?action=flareo_mcp_revoke&id=b2" data-flareo-revoke="b2" data-user="7" data-name="Cursor">Revoke</a></td></tr>
	</tbody></table><p data-flareo-apps-status role="status" aria-live="polite" tabindex="-1"></p></td></tr></tbody></table>`;

const load = async ( page: Page, html: string, fail = '' ) => {
	await page.setContent( `<!doctype html><html><body>${ html }<script>${ stub( fail ) }</script><script>${ script() }</script></body></html>` );
};
const calls = ( page: Page ) => page.evaluate( () => ( window as any ).__calls );

test( 'the notice: dismissing tells the server the newest request it hid', async ( { page } ) => {
	await load( page, notice );
	await page.getByRole( 'button', { name: 'Dismiss this notice.' } ).click();
	expect( await calls( page ) ).toEqual( [ { path: '/p21-flareo/v1/admin/mcp/notice/dismiss', method: 'POST', data: { id: 42 } } ] );
} );

test( 'the notice: a click elsewhere in it sends nothing', async ( { page } ) => {
	await load( page, notice );
	await page.locator( '.notice p' ).click( { position: { x: 2, y: 2 } } );
	expect( await calls( page ) ).toEqual( [] );
} );

test( 'profile: Revoke asks, revokes over REST, removes the row and says so; Cancel does nothing', async ( { page } ) => {
	await load( page, profile );
	page.once( 'dialog', ( d ) => d.dismiss() );
	await page.getByRole( 'link', { name: 'Revoke' } ).first().click();
	expect( await calls( page ) ).toEqual( [] );
	await expect( page.locator( 'tr[data-app]' ) ).toHaveCount( 2 );

	page.once( 'dialog', ( d ) => {
		expect( d.message() ).toContain( 'Revoke Claude?' );
		void d.accept();
	} );
	await page.getByRole( 'link', { name: 'Revoke' } ).first().click();
	await expect( page.locator( 'tr[data-app]' ) ).toHaveCount( 1 );
	await expect( page.getByRole( 'status' ) ).toHaveText( 'Claude is disconnected.' );
	expect( await calls( page ) ).toEqual( [ { path: '/p21-flareo/v1/admin/mcp/apps/7/a1', method: 'DELETE' } ] );
	await expect( page.getByRole( 'link', { name: 'Revoke' } ) ).toBeFocused();

	page.once( 'dialog', ( d ) => void d.accept() );
	await page.getByRole( 'link', { name: 'Revoke' } ).click();
	await expect( page.getByText( 'No apps connected.' ) ).toBeVisible();
	await expect( page.getByText( 'No apps connected.' ) ).toHaveAttribute( 'colspan', '5' );
} );

test( 'profile: a failed revoke keeps the row and gives the reason', async ( { page } ) => {
	await load( page, profile, 'Sorry, you are not allowed to do that.' );
	page.once( 'dialog', ( d ) => void d.accept() );
	await page.getByRole( 'link', { name: 'Revoke' } ).first().click();
	await expect( page.getByRole( 'status' ) ).toHaveText( 'Couldn\'t revoke Claude: Sorry, you are not allowed to do that.' );
	await expect( page.locator( 'tr[data-app]' ) ).toHaveCount( 2 );
	await expect( page.getByRole( 'link', { name: 'Revoke' } ).first() ).not.toHaveAttribute( 'aria-disabled', 'true' );
} );
