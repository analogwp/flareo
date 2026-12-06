import type { ComponentType } from 'react';
import { createRoot } from 'react-dom/client';
import { ConversationsScreen } from './ConversationsScreen';
import { KnowledgeScreen } from './KnowledgeScreen';
import { McpScreen } from './McpScreen';
import { ProvidersScreen } from './ProvidersScreen';
import { SettingsScreen } from './SettingsScreen';
import { WizardScreen } from './WizardScreen';
import './base.css';
import './styles.css';

const el = document.getElementById( 'flareo-admin' );
if ( el ) {
	// The page frame's fallback (Admin_Page::render) checks this: the app is running.
	el.dataset.mounted = '1';
	const screen = el.dataset.screen;
	const screens: Record< string, ComponentType > = { conversations: ConversationsScreen, knowledge: KnowledgeScreen, mcp: McpScreen, providers: ProvidersScreen, setup: WizardScreen };
	const Screen = screens[ screen ?? '' ] ?? SettingsScreen;
	createRoot( el ).render( <Screen /> );
}
