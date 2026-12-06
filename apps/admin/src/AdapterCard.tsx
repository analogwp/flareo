/**
 * 1.1 (D1 amended, PLAN-MCP §19; DSGN onboarding-spec §6): MCP Server runs on the free MCP Adapter plugin from
 * WordPress.org, a soft dependency. Until it's active this card replaces the server URL and the connect steps
 * (MCP Server → Connect, and wizard step 2). Nothing installs until the admin clicks: the click uses WordPress's own
 * installer (core REST `POST /wp/v2/plugins`, behind install_plugins + activate_plugins), never a Flareo route.
 */
import { useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { errorText } from './api';
import { Icon } from './ui';
import type { AdapterState } from './types';

const WPORG = 'https://wordpress.org/plugins/mcp-adapter/';
/** After a reload, the screen shows the success toast once (the endpoint only exists after a new request). */
export const ADAPTER_DONE_KEY = 'flareo-mcp-adapter-done';

/** Whether the card shows: anything but an active, tested-or-newer adapter. */
export const adapterBlocks = ( a: AdapterState ) => a.status !== 'ok' && a.status !== 'newer';

type Phase = 'idle' | 'installing' | 'activating' | 'failed';

/** `heading`: h4 inside a card (MCP Server → Connect), h2 as a wizard step's own block. */
export function AdapterCard( { adapter, onActive, heading: Heading = 'h4' }: { adapter: AdapterState; onActive?: () => void; heading?: 'h2' | 'h3' | 'h4' } ) {
	const [ phase, setPhase ] = useState< Phase >( 'idle' );
	const [ error, setError ] = useState( '' );
	if ( ! adapterBlocks( adapter ) ) return null;

	const slug = adapter.install_slug || 'mcp-adapter';
	const run = async () => {
		setError( '' );
		try {
			if ( adapter.status === 'inactive' ) {
				setPhase( 'activating' );
				await apiFetch( { path: `/wp/v2/plugins/${ slug }/${ slug }`, method: 'POST', data: { status: 'active' } } );
			} else {
				setPhase( 'installing' );
				await apiFetch( { path: '/wp/v2/plugins', method: 'POST', data: { slug, status: 'active' } } );
				setPhase( 'activating' );
			}
			try {
				window.sessionStorage.setItem( ADAPTER_DONE_KEY, '1' );
			} catch {
				// Private mode: no toast after the reload, nothing else changes.
			}
			if ( onActive ) onActive();
			else window.location.reload();
		} catch ( e ) {
			setError( errorText( e ) );
			setPhase( 'failed' );
		}
	};

	const busy = phase === 'installing' || phase === 'activating';
	let title: string;
	let body: string;
	let action: 'install' | 'activate' | 'updates' | null = null;
	let tone = '';
	if ( phase === 'failed' ) {
		title = __( 'MCP Adapter couldn\'t be installed', 'flareo' );
		/* translators: %s: the error WordPress gave. */
		body = sprintf( __( 'WordPress said: %s. Try again, or install it yourself from Plugins → Add New Plugin (search for "MCP Adapter").', 'flareo' ), error.replace( /\.$/, '' ) );
		action = adapter.status === 'inactive' ? 'activate' : 'install';
		tone = ' adapter--err';
	} else if ( adapter.status === 'old' ) {
		title = __( 'Update MCP Adapter', 'flareo' );
		/* translators: 1: installed version, 2: the version Flareo AI was tested with. */
		body = sprintf( __( 'This site has MCP Adapter %1$s. Flareo AI needs %2$s or newer, so AI apps can\'t connect until you update it in Dashboard → Updates. Connected apps are kept.', 'flareo' ), adapter.version, adapter.tested );
		action = 'updates';
		tone = ' adapter--warn';
	} else if ( adapter.status === 'inactive' && adapter.can_activate ) {
		title = __( 'Activate MCP Adapter to finish', 'flareo' );
		body = __( 'MCP Adapter is installed but turned off. AI apps can\'t connect until it\'s active.', 'flareo' );
		action = 'activate';
	} else if ( adapter.file_mods === false ) {
		title = __( 'MCP Server needs MCP Adapter', 'flareo' );
		body = __( 'Plugin installs are turned off on this site. Add MCP Adapter, a free plugin from WordPress.org, the way your site gets plugins, for example through your host or your deploy.', 'flareo' );
	} else if ( adapter.status === 'absent' && adapter.can_install ) {
		title = __( 'Install MCP Adapter to finish', 'flareo' );
		body = __( 'MCP Server runs on MCP Adapter, a free plugin from WordPress.org. AI apps can\'t connect until it\'s active. The chatbot doesn\'t need it.', 'flareo' );
		action = 'install';
	} else {
		title = __( 'MCP Server needs MCP Adapter', 'flareo' );
		body = __( 'Ask an administrator who can install plugins to add MCP Adapter, a free plugin from WordPress.org.', 'flareo' );
	}

	return (
		<div className={ `adapter${ tone }` } data-adapter={ phase === 'failed' ? 'failed' : adapter.status }>
			<div className="gate" role={ phase === 'failed' ? 'alert' : undefined }>
				<span className="gate__tile choice__icon" aria-hidden="true">
					<Icon name="cloud-upload" />
				</span>
				<div>
					<Heading className="gate__title">{ title }</Heading>
					<p className="gate__desc">{ body }</p>
				</div>
				{ action === 'updates' && (
					<a className="button" href={ adapter.update_url }>
						{ __( 'Go to updates', 'flareo' ) }
					</a>
				) }
				{ ( action === 'install' || action === 'activate' ) && (
					<button type="button" className="button button--primary" disabled={ busy } onClick={ () => void run() }>
						{ busy && <span className="spinner spinner--sm" aria-hidden="true" /> }
						{ phase === 'installing'
							? __( 'Installing MCP Adapter…', 'flareo' )
							: phase === 'activating'
							? __( 'Activating…', 'flareo' )
							: phase === 'failed'
							? __( 'Try again', 'flareo' )
							: action === 'activate'
							? __( 'Activate MCP Adapter', 'flareo' )
							: __( 'Install MCP Adapter', 'flareo' ) }
					</button>
				) }
			</div>
			<p className="adapter__meta" role="status" aria-live="polite">
				{ action === 'install' && phase !== 'failed' && <span>{ __( 'Installs from WordPress.org only when you click. Deleting Flareo AI leaves MCP Adapter in place, because other plugins may use it.', 'flareo' ) }</span> }
				{ busy && <span className="screen-reader-text">{ phase === 'installing' ? __( 'Installing MCP Adapter…', 'flareo' ) : __( 'Activating…', 'flareo' ) }</span> }
				<a className="button--link" href={ WPORG } target="_blank" rel="noopener noreferrer">
					{ __( 'About MCP Adapter on WordPress.org', 'flareo' ) }
					<span className="screen-reader-text">{ __( '(opens in a new tab)', 'flareo' ) }</span>
				</a>
			</p>
		</div>
	);
}

/** "Newer than tested": a soft, dismissible note under the Server card (dismissed per version, in this browser). */
export function AdapterNewerNote( { adapter }: { adapter: AdapterState } ) {
	const key = `flareo-mcp-adapter-newer-${ adapter.version }`;
	const [ hidden, setHidden ] = useState( () => {
		try {
			return window.localStorage.getItem( key ) === '1';
		} catch {
			return false;
		}
	} );
	if ( adapter.status !== 'newer' || hidden ) return null;
	return (
		<p className="adapter-note">
			{ /* translators: %s: MCP Adapter version. */ sprintf( __( 'MCP Adapter %s is newer than the version Flareo AI was tested with. MCP Server keeps working. If something breaks, tell us on the WordPress.org support forum.', 'flareo' ), adapter.version ) }{ ' ' }
			<button
				type="button"
				className="button button--link"
				onClick={ () => {
					setHidden( true );
					try {
						window.localStorage.setItem( key, '1' );
					} catch {
						// Private mode: hidden for this page only.
					}
				} }
			>
				{ __( 'Dismiss', 'flareo' ) }
			</button>
		</p>
	);
}
