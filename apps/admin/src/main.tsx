import type { ComponentType } from 'react';
import { createRoot } from 'react-dom/client';
import { sprintf, __ } from '@wordpress/i18n';
import { ContextScreen } from './ContextScreen';
import { ConversationsScreen } from './ConversationsScreen';
import { KnowledgeScreen } from './KnowledgeScreen';
import { McpScreen } from './McpScreen';
import { NAMES, PluginSettingsScreen } from './PluginSettingsScreen';
import { SettingsScreen } from './SettingsScreen';
import { showToast } from './ui';
import { WizardScreen } from './WizardScreen';
import './base.css';
import './styles.css';

const el = document.getElementById( 'flareo-admin' );
if ( el ) {
	// The page frame's fallback (Admin_Page::render) checks this: the app is running.
	el.dataset.mounted = '1';
	const screen = el.dataset.screen;
	const screens: Record< string, ComponentType > = { context: ContextScreen, conversations: ConversationsScreen, knowledge: KnowledgeScreen, mcp: McpScreen, 'plugin-settings': PluginSettingsScreen, providers: McpScreen, setup: WizardScreen };
	const Screen = screens[ screen ?? '' ] ?? SettingsScreen;
	createRoot( el ).render( <Screen /> );
	// D37: the off page's "Turn on" (a form post) comes back with &flareo_on={module}: say so once, then drop it
	// from the URL so a reload or a bookmark doesn't say it again.
	const url = new URL( window.location.href );
	const on = url.searchParams.get( 'flareo_on' );
	if ( on !== null ) {
		url.searchParams.delete( 'flareo_on' );
		window.history.replaceState( window.history.state, '', url.toString() );
		if ( Object.prototype.hasOwnProperty.call( NAMES, on ) ) {
			/* translators: %s: a feature name such as "AI Chatbot". */
			showToast( sprintf( __( '%s is on.', 'flareo' ), NAMES[ on as keyof typeof NAMES ] ) );
		}
	}
}
