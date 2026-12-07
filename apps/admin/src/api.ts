import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const NS = '/p21-flareo/v1';

/** A REST error as WordPress returns it. */
export interface ApiError {
	code: string;
	message: string;
	data?: { status?: number; field?: string };
}

/** How long a GET may take before the screen says so and offers "Try again". */
export const GET_TIMEOUT = 15000;

/**
 * GET from the plugin's REST API. A screen's first requests are answered from the page itself
 * (rest_preload_api_request in PHP and apiFetch's preloading middleware), so they need no round trip; any
 * other GET rejects after GET_TIMEOUT with a reason the screen shows next to "Try again".
 */
export function get< T >( path: string ): Promise< T > {
	return new Promise< T >( ( resolve, reject ) => {
		const timer = window.setTimeout(
			() => reject( { code: 'timeout', message: __( 'The server did not answer within 15 seconds.', 'flareo' ) } as ApiError ),
			GET_TIMEOUT
		);
		apiFetch< T >( { path: NS + path } ).then(
			( value ) => {
				window.clearTimeout( timer );
				resolve( value );
			},
			( e ) => {
				window.clearTimeout( timer );
				reject( e );
			}
		);
	} );
}

export function post< T >( path: string, data?: unknown ): Promise< T > {
	return apiFetch< T >( { path: NS + path, method: 'POST', data } );
}

export function put< T >( path: string, data?: unknown ): Promise< T > {
	return apiFetch< T >( { path: NS + path, method: 'PUT', data } );
}

export function del< T >( path: string ): Promise< T > {
	return apiFetch< T >( { path: NS + path, method: 'DELETE' } );
}

/** The field a 400 names (data.field), or ''. */
export function errorField( e: unknown ): string {
	const err = e as ApiError;
	return err && err.data && typeof err.data.field === 'string' ? err.data.field : '';
}

export function errorText( e: unknown ): string {
	const err = e as ApiError;
	return err && err.message ? err.message : __( 'Something went wrong.', 'flareo' );
}

/**
 * A wp-admin page URL. `FlareoAdmin.adminUrl` is `admin_url( 'admin.php' )`, so the query goes straight
 * after it; a base that ends in `/` (older builds) gets `admin.php` added.
 */
export function adminPage( page: string, extra: Record< string, string | number > = {} ): string {
	const base = window.FlareoAdmin.adminUrl;
	const php = /admin\.php$/.test( base ) ? base : `${ base.replace( /\/?$/, '/' ) }admin.php`;
	const q = new URLSearchParams( { page, ...Object.fromEntries( Object.entries( extra ).map( ( [ k, v ] ) => [ k, String( v ) ] ) ) } );
	return `${ php }?${ q.toString() }`;
}

/** The AI Chatbot page's screens (D10): Settings (no `tab`), Knowledge and Conversations (`&tab=`). */
export type ChatbotTab = 'settings' | 'knowledge' | 'conversations';

/**
 * An AI Chatbot page URL, in the order Admin_Page::path() builds it (page, tab, then the rest). Every link to
 * the chatbot's screens goes through here or adminPage(): no hand-written `?page=` (D10, CI grep).
 */
export function chatbotUrl( tab: ChatbotTab = 'settings', extra: Record< string, string | number > = {} ): string {
	return adminPage( 'flareo-chatbot', tab === 'settings' ? extra : { tab, ...extra } );
}

/** D19: Connections (`page=flareo`, Core) and its tabs: MCP Server, API Providers, Change log. */
export type ConnectionsTab = 'mcp' | 'providers' | 'changes';
export const connectionsUrl = ( tab: ConnectionsTab = 'mcp', extra: Record< string, string | number > = {} ): string => adminPage( 'flareo', { tab, ...extra } );

/** Connections → API Providers (D19; the old flareo-providers page redirects here): every key and connection. */
export const providersUrl = ( extra: Record< string, string | number > = {} ): string => connectionsUrl( 'providers', extra ); // D27: { add: 1 } opens Add provider, { provider: id } that row

/** D19: Context (`page=flareo-context`, Core): Abilities · Skills · Rules (the last two are "Coming soon" in 1.1). */
export type ContextTab = 'abilities' | 'skills' | 'rules';
export const contextUrl = ( tab: ContextTab = 'abilities' ): string => adminPage( 'flareo-context', { tab } );

/** Whether MCP Server is on (Admin_Page prints FlareoAdmin.modules); an older page without it counts as on. */
export const mcpOn = (): boolean => window.FlareoAdmin.modules?.mcp !== false;
