export interface KeyStatus {
	set: boolean;
	/** unreadable: stored but can't be decrypted (the site's keys changed); never counts as set (§10b).
	 *  connectors (W5): read at request time from WordPress Connectors (env → constant → option), not stored by Flareo. */
	source: 'constant' | 'settings' | 'none' | 'unreadable' | 'connectors';
	last4: string;
	/** D13 (audit M1), D30: a wp-config key on a provider whose base URL is the owner's (azure, custom): the host the
	 *  key goes to, and whether the host constant locks it there. */
	host?: string;
	host_pinned?: boolean;
}

export interface Settings {
	enabled: boolean;
	admins_only: boolean;
	ai_enabled: boolean;
	human_enabled: boolean;
	provider: ProviderId | 'mock';
	anthropic_model: string;
	openai_model: string;
	/** W4. Optional until the server sends them. */
	google_model?: string;
	compatible?: CompatibleProfile;
	google_key?: KeyStatus;
	compatible_key?: KeyStatus;
	/** W3: '' = the chat provider when it can embed, else none; 'none' = keyword/whole only. */
	embed_provider?: '' | 'none' | ProviderId;
	/** D30: the model each non-native provider answers with (natives keep {id}_model). Sent as a partial map. */
	provider_models?: Record< string, string >;
	/** D30: the embedding model per non-native provider. */
	embed_models?: Record< string, string >;
	retrieval?: 'auto' | 'keyword' | 'whole';
	/** W12: site-wide monthly cap on the estimated cost, USD; 0 = no cap. */
	budget_month_usd?: number;
	prices?: Record< string, { in: number; out: number } >;
	/** W8: the site default mode (/config.mode) and where the popup shows. Embeds always render. */
	mode_default?: 'popup' | 'inline' | 'fullscreen';
	placement?: Placement;
	/** §9a row 10: "Powered by Flareo AI" link, off by default. */
	powered_by?: boolean;
	sources: string[];
	context_budget: number;
	support_email: string;
	support_email_effective: string;
	brand_name: string;
	logo_url: string;
	color_light: string;
	color_dark: string;
	/** Panel palette (#39 follow-up). Optional until the server stores them: empty or missing = the default colours. */
	color_bg_light?: string;
	color_bg_dark?: string;
	color_text_light?: string;
	color_text_dark?: string;
	/** The bot's icon (§8.8, 0.1.8): launcher, teaser, cards, chat, menu. `image` = the uploaded bot_avatar. */
	launcher_icon?: 'assistant' | 'face' | 'chat' | 'sparkles' | 'help' | 'image';
	scheme: 'auto' | 'light' | 'dark';
	/** A1: the chat box theme. Optional until the server stores it: missing = Clean. */
	theme?: 'clean' | 'bold';
	position: 'right' | 'left';
	offset_x: number;
	offset_y: number;
	font: 'inherit' | 'system';
	greeting: string;
	intro: string;
	human_reply_text: string;
	privacy_text_ai: string;
	privacy_text_human: string;
	pricing_url: string;
	privacy_url: string;
	retention_days: number;
	ip_source: 'auto' | 'remote_addr' | 'cloudflare';
	team: number[];
	team_avatars: boolean;
	bot_name: string;
	/** §7.7: the editable instructions; '' = the default. */
	instructions: string;
	/** D36: the chatbot follows the Rules that are on / draws on the Skills that are on. Off by default. */
	follow_rules?: boolean;
	use_skills?: boolean;
	bot_avatar: number;
	human_card_title: string;
	bot_card_title: string;
	bot_card_text: string;
	bot_intro: string;
	continue_card_title: string;
	continue_human_title: string;
	teaser_text: string;
	teaser_enabled: boolean;
	launcher_pulse: boolean;
	voice_input: boolean;
	mail_transport: 'php' | 'smtp';
	smtp_host: string;
	smtp_port: number;
	smtp_encryption: 'none' | 'ssl' | 'starttls';
	smtp_auth: boolean;
	smtp_username: string;
	smtp_password: { set: boolean; source: 'constant' | 'settings' | 'none' | 'unreadable' };
	/** Optional Cloudflare Turnstile on the handoff form (§10b). */
	turnstile_enabled: boolean;
	turnstile_site_key: string;
	turnstile_appearance: 'auto' | 'light' | 'dark';
	turnstile_secret: KeyStatus;
	mail_from_email: string;
	mail_from_name: string;
	mail_warnings: string[];
	delete_on_uninstall: boolean;
	anthropic_key: KeyStatus;
	openai_key: KeyStatus;
	killed_by_constant: boolean;
	mock_allowed: boolean;
	text_defaults: Record< string, string >;
	/** Models offered per provider, newest first, one marked default (plan v1.17). */
	models: Partial< Record< ProviderId, ModelOption[] > > & Record< 'anthropic' | 'openai', ModelOption[] >;
}

/** D30: natives, the 7 presets, and custom-<n> (one per Custom entry the owner adds). */
export type NativeId = 'anthropic' | 'openai' | 'google';
export type PresetId = 'openrouter' | 'mistral' | 'xai' | 'perplexity' | 'azure' | 'ollama' | 'lmstudio';
export type ProviderId = NativeId | PresetId | `custom-${ number }`;

/** W4: the 1.0 OpenAI-compatible profile. D30: read-only legacy in settings (kept for a rollback); don't use it. */
export interface CompatibleProfile {
	preset: string;
	base_url: string;
	model: string;
	embed_model?: string;
	api_version?: string;
	deployment?: string;
	/** 1.1 (D8 fix): the model Test sends, apart from the features' choices. */
	test_model?: string;
}

export interface Placement {
	where: 'all' | 'post_types';
	exclude_ids: number[];
	post_types: string[];
}

/** GET /admin/providers (rest-v1 §3.4). */
export interface ProviderInfo {
	id: ProviderId;
	/** D30: native drivers, a fixed service (preset), or one of the owner's Custom entries. */
	kind?: 'native' | 'preset' | 'custom';
	/** custom: the owner's name for it. */
	label: string;
	can: { stream: boolean; embed: boolean };
	key?: KeyStatus;
	models?: ProviderModel[];
	/** D30: false for Ollama, LM Studio and Custom (a key is optional or not used). */
	needs_key?: boolean;
	ready?: boolean;
	/** 1.1 (D8 §7): the features that point at this provider; an off module's choice is listed with on: false. */
	used_by?: ProviderUse[];
	/** 1.1: what a ProviderPicker offers. Compatible: the connection is complete without a model (the model is the
	 *  feature's choice). Older servers omit it; the picker then falls back on ready / a key. */
	configured?: boolean;
	/** D27: the last connection test as set up now (null: never, or the key or address changed since). at: ISO 8601, UTC. */
	test?: { ok: boolean; at: string; code: string } | null;
	/** Presets and custom (D30): the saved connection, never the key. */
	connection?: ProviderConnection;
}
export interface ProviderConnection {
	base_url: string;
	/** false: the service's fixed address (OpenRouter, Mistral, xAI, Perplexity). */
	base_url_editable?: boolean;
	api_version?: string;
	deployment?: string;
	test_model?: string;
	/** custom only. */
	name?: string;
}
export interface ProviderUse {
	feature: 'chatbot' | 'assistant' | string;
	use: 'answers' | 'search' | string;
	model: string;
	on: boolean;
}
/** 1.1, GET/POST /admin/plugin (Core): the site-wide settings on the AI API Provider page. */
export interface PluginData {
	delete_on_uninstall: boolean;
	budget_month_usd: number;
	/** This month's estimated spend, USD; null when the server can't say. */
	spent_month_usd: number | null;
	modules?: Partial< Record< 'chatbot' | 'mcp', boolean > >;
	/** D15 (WPD #91): the Freemius SDK's opt-in state and where its own opt in / opt out is. */
	usage_data?: { status: 'on' | 'off' | 'pending' | 'unavailable'; action: 'opt_in' | 'opt_out' | ''; url: string };
}
export interface ProviderModel {
	id: string;
	label: string;
	context?: number;
	price: { in: number; out: number } | null;
	price_source: 'registry' | 'settings' | 'unknown';
}
export interface ProviderTest {
	ok: boolean;
	code: string;
	message: string;
	latency_ms: number;
}

/** GET /admin/index/status (rest-v1 §3.1 and §12). */
export interface IndexStatus {
	mode: 'whole' | 'hybrid' | 'keyword' | 'empty';
	reason: 'fits_context' | 'embeddings_ready' | 'no_embed_provider' | 'embedding_in_progress' | 'forced_keyword' | 'forced_whole' | 'no_sources' | string;
	chunks: number;
	embedded: number;
	docs?: number;
	sources: { post_types: string[]; knowledge_entries: number };
	queue: { pending: number; running: boolean; rebuilt?: number | null };
	last_built: string | null;
	embed_model: string;
	dims: number;
	whole_corpus_tokens: number;
	context_budget: number;
	embed_error?: string;
	fulltext?: boolean;
	tokens_exact?: boolean;
	/** D6 (WPD #30): the largest corpus whole mode may send, and whether the content fits under it. */
	whole_max_tokens?: number;
	whole_allowed?: boolean;
	/** D11 (WPD #31): Active entries left out of the prompt (over half the context budget; the newest go first). */
	kb_left_out?: { id: number; title: string }[];
	kb_tokens?: number;
	kb_budget?: number;
}

/** GET /admin/usage (rest-v1 §3.3). */
export interface UsageDay {
	day: string;
	calls: number;
	tokens_in: number;
	tokens_out: number;
	cost_est: number;
}
export interface UsageReport {
	from: string;
	to: string;
	days: UsageDay[];
	by_model: ( Omit< UsageDay, 'day' > & { model: string } )[];
	total: Omit< UsageDay, 'day' >;
	budget_month_usd: number;
	month_cost_est: number;
}

export interface Corpus {
	built: boolean;
	sources: string[];
	tokens: number;
	context_budget: number;
	over_budget?: boolean;
	mode?: 'whole' | 'retrieval';
	prefix_tokens_exact?: number | null;
	tokens_exact?: number | null;
	tokens_model?: string;
	tokens_error?: string;
	budget_tokens?: number;
	rebuild_pending?: boolean;
	built_at?: string;
	hash?: string;
	docs: { id: number; type: string; url: string; title: string; updated: string; chars: number }[];
}

export interface SettingsResponse {
	settings: Settings;
	post_types: { name: string; label: string; published: number }[];
	usage: { this: UsageMonth; last: UsageMonth };
	mail: MailStatus;
	team: TeamMember[];
	bot_avatar: BotAvatar;
	/** Each built-in the bot icon on the brand disc (data URIs from the shared icon files). */
	bot_icons: Record< 'assistant' | 'face' | 'chat' | 'sparkles' | 'help', string >;
	/** §7.6: the knowledge base (always a source). */
	knowledge?: { active: number; draft: number; active_words: number };
	/** §7.7: the default instructions (placeholders unfilled), the protected system rules (filled, read-only), the cap. */
	instructions_default?: string;
	system_rules?: string;
	instructions_max?: number;
	corpus: Corpus;
	/** rest-v1 §12: the index status next to the old corpus key (WPD's W1–W3). */
	index?: IndexStatus;
	/** D36: how many Rules and Skills are on (the chatbot switches' empty hint). */
	context_counts?: { rules: number; skills: number };
	cloudflare: { count: number; fetched_at: string; behind: boolean };
	ai_status: string;
	killed: boolean;
}

export interface BotAvatar {
	/** What the widget shows: the copy, or the default SVG. */
	url: string;
	default: boolean;
	default_url: string;
	/** The chosen Media Library image (thumbnail), or ''. */
	preview: string;
	status: AvatarStatus | null;
	message: string;
}

export interface TeamMember {
	id: number;
	name: string;
	chat_name: string;
	role: string;
	/** The copy when there is one, else the WordPress avatar (admin screen only). */
	avatar: string;
	/** The copy the widget gets; '' means initials. */
	avatar_copy?: string;
	avatar_source?: 'chat' | 'gravatar';
	/** The last refresh; null when never refreshed. */
	avatar_status?: AvatarStatus | null;
	avatar_message?: string;
}

export interface AvatarStatus {
	source: 'chat' | 'gravatar' | 'media';
	result: 'ok' | 'unchanged' | 'no_picture' | 'kept' | 'failed';
	reason: string;
	detail: string;
	/** Unix time. */
	at: number;
}

export interface UsageMonth {
	month: string;
	calls: number;
	cost: number;
}

export interface MailStatus {
	last_success_at: string;
	last_error: string;
	last_error_at: string;
	consecutive_failures: number;
	failed_handoffs: number;
}

export interface CheckStep {
	step: 'dns' | 'tcp' | 'greeting' | 'tls' | 'auth';
	ok: boolean | null;
	detail: string;
	hint: string;
}

export interface Conversation {
	id: number;
	uuid: string;
	mode: string;
	status: string;
	visitor_name: string | null;
	visitor_email: string | null;
	page_url: string;
	locale: string;
	created_at: string;
	updated_at: string;
	handoff_at: string | null;
	emailed_at: string | null;
	email_status?: 'sent' | 'failed' | null;
	message_count?: number;
	first_question?: string | null;
}

export interface Message {
	id: number;
	sender: 'visitor' | 'ai' | 'agent' | 'system';
	body: string;
	/** cited: the server's n for each source the answer cited (D5: internal IDs; shown as 1, 2, 3… by first use). */
	meta: { model?: string; cost?: number; links?: string[]; answered?: boolean; usage?: Record< string, number >; kb?: { id: number; title: string }[]; cited?: number[] };
	created_at: string;
}

export interface ModelOption {
	id: string;
	label: string;
	default: boolean;
}

/** A Knowledge entry (plan §7.6). List items carry no `content`. Times are UTC 'Y-m-d H:i:s'. */
export interface KnowledgeEntry {
	id: number;
	title: string;
	content?: string;
	status: 'active' | 'draft';
	/** The original file name, or '' for "Written here". */
	source: string;
	imported_at: string | null;
	updated_at: string;
	words: number;
	bytes?: number;
}

export interface KnowledgeCounts {
	all: number;
	active: number;
	draft: number;
}

export interface KnowledgeList {
	items: KnowledgeEntry[];
	total: number;
	pages: number;
	counts: KnowledgeCounts;
	active_words: number;
}

export interface KnowledgeImportResult {
	name: string;
	result: 'created' | 'replaced' | 'refused';
	id?: number;
	reason?: 'extension' | 'size' | 'encoding' | 'empty' | string;
}

/* 1.1 (PR 4a): MCP Server, from WPD's /admin/mcp routes. */

/** Mcp_Adapter::state(): the MCP Adapter plugin from WordPress.org that MCP Server runs on. */
export interface AdapterState {
	/** absent (not installed) · inactive · old (endpoint off until updated) · ok · newer (works; a soft note). */
	status: 'absent' | 'inactive' | 'old' | 'ok' | 'newer';
	version: string;
	tested: string;
	can_install: boolean;
	can_activate: boolean;
	/** False when DISALLOW_FILE_MODS (or a filter) turns plugin installs off on this site. */
	file_mods?: boolean;
	update_url: string;
	/** The wp.org slug; 'mcp-adapter' when not sent. */
	install_slug?: string;
}

export interface McpSettings {
	default_server: boolean;
	retention_days: number;
	rate_per_minute: number;
}

export interface McpState {
	url: string;
	adapter: AdapterState;
	https: boolean;
	/** False in a subfolder install: web apps can't sign in (OAuth discovery lives at the domain root). */
	oauth: boolean;
	settings?: McpSettings;
	/** manage: p21_flareo_mcp_manage (MCP settings, the module switch, Check the server); D18 renamed it from approve. */
	can: { manage: boolean; connect: boolean };
	/** D14: ability name → view | edit | permanent (`tools` until the server renames it). */
	abilities?: Record< string, 'view' | 'edit' | 'permanent' >;
	tools?: Record< string, 'view' | 'edit' | 'permanent' >;
}

export interface McpApp {
	id: string;
	user_id: number;
	user: string;
	client_name: string;
	/** The redirect host the app proved, shown in plain text under its name. */
	verified?: string;
	scope: string[];
	created: number;
	last_used: number;
	expires?: number;
}

export interface McpChange {
	id: number;
	user_id: number;
	user: string;
	client_id: string;
	client_name: string;
	ability: string;
	object_type: string;
	object_id: number;
	object_title: string;
	object_url: string;
	summary: string;
	args?: unknown;
	before_data?: unknown;
	after_data?: unknown;
	/** D18: only these two exist (the PHP drops every other status). */
	status: 'applied' | 'undone';
	/** D21: the change can be undone from Flareo (an applied change of an ability with an undo, not another plugin's). */
	undoable?: boolean;
	note?: string;
	created_at: string;
	updated_at?: string;
}

export interface McpChanges {
	items: McpChange[];
	total: number;
	counts?: Record< string, number >;
}

export interface SelfTest {
	status: 'good' | 'fallback' | 'blocked' | 'unreachable' | 'off';
	checks?: Record< string, unknown >;
	fix?: string;
	htaccess_fixable?: boolean;
}

/** D14 (4b-2): GET/POST /admin/mcp/others, other plugins' abilities by namespace. */
/** D19: one row of Context → Abilities (GET /admin/context/abilities, WPD). */
export interface ContextAbility {
	/** The ability id, e.g. flareo/post-update. */
	name: string;
	label: string;
	description: string;
	/** posts · woo · media · terms · settings · plugins · users · site · chatbot. */
	area: string;
	/** D22: a read ability (a Read connection can run it). */
	readonly?: boolean;
	/** D24: another plugin's allowed ability (area `other`): which plugin. */
	plugin?: { id: string; label: string };
}

export interface OthersState {
	enabled: boolean;
	sources: {
		id: string;
		label: string;
		on: boolean;
		counts: { read: number; write: number; destructive: number };
		abilities?: { name: string; label: string; description?: string; kind: 'read' | 'write' | 'destructive' }[];
	}[];
}
