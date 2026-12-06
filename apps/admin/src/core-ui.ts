/**
 * 1.1 PR 4c (DSGN mcp-spec §1 "User profile", §3 "Admin notice"; ARCH §15 #5): the two MCP pieces that live on
 * wp-admin's own screens, in core's look. No React and no Flareo CSS: this enhances markup PHP prints, and both
 * pieces work without it (the notice's link, the profile's Revoke link with a nonce).
 *
 * 1. The waiting-requests notice (`.notice[data-flareo-pending]`, core `is-dismissible`): dismissing it tells the
 *    server the newest request id it hid, so it comes back only for a newer request. The menu count stays.
 * 2. Connected apps on the profile (`[data-flareo-apps]`): Revoke asks first, revokes over REST, removes the row
 *    and says so in the table's live region. Without JS the link goes through admin-post.php (nonce) instead.
 *
 * Globals from WordPress: wp.apiFetch (nonce and root set by core) and wp.i18n.
 */
type ApiFetch = ( o: { path: string; method?: string; data?: unknown } ) => Promise< unknown >;
type I18n = { __: ( s: string, d: string ) => string; sprintf: ( f: string, ...a: unknown[] ) => string };

const w = window as unknown as { wp?: { apiFetch?: ApiFetch; i18n: I18n } } as { wp: { apiFetch: ApiFetch; i18n: I18n } };
const NS = '/p21-flareo/v1';

export function initPendingNotice( doc: Document = document ) {
	const notice = doc.querySelector< HTMLElement >( '.notice[data-flareo-pending]' );
	if ( ! notice ) return;
	const id = Number( notice.dataset.flareoPending );
	// Core's common.js adds the × button after load; the click bubbles here, whenever it was added.
	notice.addEventListener( 'click', ( e ) => {
		if ( ! ( e.target as Element ).closest( '.notice-dismiss' ) || ! id ) return;
		// Best effort: if this fails the notice is just back on the next page, as before.
		w.wp.apiFetch( { path: `${ NS }/admin/mcp/notice/dismiss`, method: 'POST', data: { id } } ).catch( () => undefined );
	} );
}

export function initProfileApps( doc: Document = document ) {
	const table = doc.querySelector< HTMLElement >( '[data-flareo-apps]' );
	if ( ! table ) return;
	const { __, sprintf } = w.wp.i18n;
	const status = table.querySelector< HTMLElement >( '[data-flareo-apps-status]' );
	const say = ( text: string ) => {
		if ( status ) status.textContent = text;
	};
	table.addEventListener( 'click', ( e ) => {
		const link = ( e.target as Element ).closest< HTMLAnchorElement >( 'a[data-flareo-revoke]' );
		if ( ! link || link.getAttribute( 'aria-disabled' ) === 'true' ) return;
		e.preventDefault();
		const name = link.dataset.name || __( 'this app', 'flareo' );
		/* translators: %s: app name. */
		if ( ! window.confirm( sprintf( __( 'Revoke %s? It loses access to this site right away. Its past changes stay in the change log.', 'flareo' ), name ) ) ) return;
		const row = link.closest( 'tr' );
		link.setAttribute( 'aria-disabled', 'true' );
		link.textContent = __( 'Revoking…', 'flareo' );
		w.wp.apiFetch( { path: `${ NS }/admin/mcp/apps/${ link.dataset.user }/${ link.dataset.flareoRevoke }`, method: 'DELETE' } ).then(
			() => {
				const body = row?.parentElement;
				// The empty row spans the table's own columns (PHP prints 5).
				const cols = row?.closest( 'table' )?.querySelectorAll( 'thead th' ).length || 5;
				row?.remove();
				if ( body && ! body.querySelector( 'tr[data-app]' ) ) {
					const empty = doc.createElement( 'tr' );
					const cell = doc.createElement( 'td' );
					cell.colSpan = cols;
					cell.textContent = __( 'No apps connected.', 'flareo' );
					empty.appendChild( cell );
					body.appendChild( empty );
				}
				/* translators: %s: app name. */
				say( sprintf( __( '%s is disconnected.', 'flareo' ), name ) );
				// Focus stays in the table, not lost on <body>.
				( table.querySelector< HTMLElement >( 'a[data-flareo-revoke]' ) ?? status )?.focus();
			},
			( err: { message?: string } ) => {
				link.removeAttribute( 'aria-disabled' );
				link.textContent = __( 'Revoke', 'flareo' );
				/* translators: 1: app name, 2: reason. */
				say( sprintf( __( 'Couldn\'t revoke %1$s: %2$s', 'flareo' ), name, err?.message || __( 'Something went wrong.', 'flareo' ) ) );
			}
		);
	} );
}

if ( typeof document !== 'undefined' && ( window as unknown as { wp?: { apiFetch?: unknown } } ).wp?.apiFetch ) {
	const run = () => {
		initPendingNotice();
		initProfileApps();
	};
	if ( document.readyState === 'loading' ) document.addEventListener( 'DOMContentLoaded', run );
	else run();
}
