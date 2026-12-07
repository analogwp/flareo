/** A Flareo AI notice (0.2.5): rendered inside the app, never by wp-admin's admin_notices on Flareo AI screens. */
interface AppNoticeData {
	id: string;
	tone: 'info' | 'success' | 'warning' | 'danger';
	title?: string;
	/** Plain text; `backticks` mark code. */
	text: string;
	/** D33: extra lines, each shown muted under the text (the 1.1 upgrade notice: "Chatbot colours updated…"). */
	details?: string[];
	dismissible: boolean;
	action?: { label: string; url: string };
	/**
	 * Choice buttons (the review ask): each one hides the notice and posts { choice: id } to the dismiss route. One with a
	 * url is a link that opens in a new tab (no call from PHP to the outside). One with `same` (the 1.1 MCP notice) is a
	 * plain same-tab link to a wp-admin address; the server records the choice there.
	 */
	choices?: { id: string; label: string; url?: string; same?: boolean }[];
}

declare global {
	type AppNotice = AppNoticeData;
	interface Window {
		FlareoAdmin: { canManage: boolean; adminUrl: string; homeUrl: string; restRoot: string; nonce: string; botIcon?: { kind: 'builtin' | 'image'; url: string }; botName?: string; userLogin?: string; widgetI18n?: Record< string, string >; notices?: AppNoticeData[]; /** D19: which modules are on (Core prints it on every Flareo page). */ modules?: { mcp?: boolean; chatbot?: boolean; assistant?: boolean } };
	}
}
export {};
