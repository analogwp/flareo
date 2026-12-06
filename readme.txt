=== Flareo AI – MCP Server & AI Chatbot for WordPress, with Claude, ChatGPT & other AI Agents ===
Contributors: analogwp, lushkant
Tags: mcp, mcp-server, chatbot, ai-chatbot, knowledge-base
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

MCP server for WordPress: connect Claude, ChatGPT or other AI apps you approve, with undo. Plus an AI chatbot. Free forever; you pay your AI provider.

== Description ==

MCP server for WordPress: connect Claude, ChatGPT and other AI apps straight to your site.

Tell your AI app what to change, and it does it on your site: write and publish posts, update products, manage users, change settings. It can do anything you can do on your site. Every change is logged, and most can be undone. It runs on the AI subscription you already have. There's no Flareo cloud, no relay, no account with us and no daily limit from us.

Flareo AI also includes an AI chatbot for your visitors. It answers from your own pages and links its sources.

= Connect Claude, ChatGPT, Grok Build and other AI apps over MCP =

MCP (Model Context Protocol) is the open standard AI apps use to work with other tools. Flareo AI turns your site into an MCP server, so the AI app you already pay for can work on it.

* **Works with:** Claude (Claude.ai, Claude Desktop, Claude Code), ChatGPT, Grok Build (formerly Cursor), Devin Desktop (formerly Windsurf), VS Code and other MCP clients.
* **Straight to your site:** your AI app connects to your own site's address. Nothing passes through AnalogWP.
* **One-click approve:** paste your site's address into your AI app, then approve it on your own WordPress screen. No password is typed into the AI app. Desktop apps can also use an Application Password.
* **Local and dev sites:** use the WP-CLI command (`wp mcp-adapter serve --server=flareo`) when your site isn't on public HTTPS.
* **ChatGPT plans:** in ChatGPT, only Business, Enterprise and Edu plans can make changes through MCP. On Pro, it can only read your site.

MCP Server uses the free MCP Adapter plugin from WordPress.org (installed with one click). Flareo AI turns off the adapter's own open server, so apps connect through Flareo AI's server, with its change log and undo.

= What your AI app can do =

Flareo AI gives your AI app 4 tools that reach every Flareo ability (and other plugins' abilities you allow): one to get started, one to find abilities, one to read how an ability works, and one to run it. Your AI app can use every ability its access allows (Read, Edit or both) and the WordPress user who connected it is allowed to use, and every run goes through the same checks: that user's permissions, the change log, masking and rate limits. The abilities in 1.1:

* **Posts, pages and custom post types:** create and publish, schedule for later, unpublish or make private, edit by replacing exact text, keep revisions, read and change custom fields (post meta), and move to the trash. A new post is saved as a draft unless your app asks to publish it. Publishing can be undone from the change log.
* **WooCommerce products:** read, create, publish and edit products, prices, stock and descriptions. Bulk edits show a dry run first and can be undone.
* **Media:** upload files or add an image from a web address. SVG files are cleaned first.
* **Categories, tags, menus and comments.**
* **Site settings:** read and change a safe list of WordPress settings, with secrets hidden.
* **Plugins and themes:** list, install from WordPress.org, activate and update.
* **Users:** list, create, edit and delete users, change roles and send password reset links, with the same rules as the Users screen: no one can delete themselves or change their own role, and the last administrator is protected. Passwords are never shown or logged. Deleting a user can't be undone.
* **Site info and health.**
* **The chatbot's knowledge:** knowledge entries, reindex, chatbot settings and conversations, when AI Chatbot is on.
* **Other plugins' abilities:** abilities that other plugins, such as SEO plugins, register with the WordPress Abilities API. An administrator chooses which plugins to allow in Flareo AI → Context → Abilities, which also lists every Flareo ability. Flareo AI can't undo other plugins' changes.

Big jobs are split up so they don't time out on shared hosting: bulk WooCommerce changes take up to 50 products per call, and lists return 20 items by default and 50 at most.

= You stay in control =

* **Every app needs your approval to connect.** No AI app can do anything on your site until you approve it on your WordPress screen.
* **Read, Edit or both, per app.** When you approve an app, tick Read (it can look at your site), Edit (it can change anything you can change on this site), or both. Both are ticked by default. Change an app's access any time without reconnecting. WordPress roles still apply: an app connected by an Editor can only do what an Editor can. Passwords and keys always stay hidden.
* **Change log with undo:** every change your AI app makes is logged with what it looked like before and after, and most changes can be undone from the change log. Permanent deletes and plugin or theme installs and updates can't be undone there. The log keeps 90 days by default (administrators can choose 30, 90 or 365 days in Flareo AI → Connections → MCP Server), up to the newest 10,000 changes.
* **Your permissions, never more:** each app acts as the WordPress user who approved it, and can't do anything that user can't do in wp-admin.
* **Secrets stay hidden:** passwords, API keys, tokens, salts and similar values are masked when an AI app reads them, and a masked value can never be written back.
* **Short-lived sign-ins:** an app's access token lasts 1 hour and its refresh token 30 days.
* **Revoke any time:** see every connected app in Flareo AI → Connections → MCP Server or in your user profile, and revoke it with one click.
* **Connection check:** a built-in check, also in Site Health, tells you if your host blocks the connection and how to fix it.

= An AI chatbot for your visitors =

A visitor asks a question in the chat. Flareo AI looks through the content you chose, writes a short answer, and links the pages it used, so the visitor can check it. When the bot can't help, the visitor can email your team from the chat.

* **Choose what it reads:** pages, posts, products or any other public post type, plus knowledge entries for answers that aren't on a page. Edit a page and the chatbot's knowledge updates.
* **No training step:** for each question it finds the matching parts of your content and gives them to the model (retrieval-augmented generation, or RAG). Keyword search works with every provider; with OpenAI or Google, meaning-based search is added.
* **Answers with sources:** each answer links the pages it came from, and a note under the chat says that AI answers can be wrong.
* **Hands hard questions to your team:** the visitor can send their question by email from the chat. Read every conversation in your dashboard.
* **Fits your site:** popup, inline or fullscreen, with the Flareo Chat block or the `[p21_flareo_chat]` shortcode. Light, dark or automatic, in your brand colour, with your team's names and pictures. Voice input in browsers that support it.
* **Keeps costs and spam in check:** per-visitor limits, a site-wide hourly cap, a monthly spending cap, daily usage with an estimated cost, and optional Cloudflare Turnstile.
* **Try it first:** the chat shows to administrators only until you choose to show it to everyone.

The chatbot runs on an API key from OpenAI, Anthropic (Claude), Google (Gemini), OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, any other OpenAI-compatible service, or a model on your own server with Ollama or LM Studio. Add as many as you need: each one has its own key and test, and each feature picks one.

= One place for your AI provider keys =

Add your AI provider and API key once in Flareo AI → Connections → API Providers, and test it there. Features pick a provider and model from that list, so a key is never entered twice. Keys are stored encrypted, and the site-wide monthly spending cap lives on the same page. MCP Server doesn't need a key: it uses your own AI app.

Keys from Flareo AI 1.0 move over on their own. On WordPress 7.0 and later, a key saved in Settings → Connectors works too.

= Turn on only what you use =

MCP Server and AI Chatbot are on when you install; AI Admin Assistant is off. Turn features on or off in one list in Flareo AI → Settings. A feature that's off runs no code on your site, and its settings are kept for when you turn it back on.

= Coming in 1.2: AI Admin Assistant =

Ask for changes to your site in plain words, right in wp-admin and the editor, on your own AI provider key. It will use the same change log and undo as MCP Server. It's not in 1.1.

= Free forever =

Flareo AI is free forever. Every feature is in this plugin, and there will never be a paid or Pro version, a locked feature, or an account with us. MCP Server runs on the AI app you already use. The chatbot runs on your own key, and you pay your AI provider for usage. With a local model, there's no provider bill at all.

= Private by default =

* Nothing goes to AnalogWP. Flareo AI has no server of its own.
* MCP Server is on, but no AI app can do anything until an administrator approves it on this site. What your AI app reads or changes goes to the company behind that app, under your own account with it.
* The site itself contacts no outside service until you connect an AI provider, turn on a feature that uses one, or ask it to install something. Each one is listed under External services.
* API keys are stored encrypted. The change log stays on your site, with secrets masked.
* Conversations stay in your WordPress database, and old ones are deleted automatically. Visitor IP addresses are never stored; rate limits keep only a hash that changes every day.
* Works with the WordPress personal data export and erase tools.

= Light on your pages =

Pages without the chat load nothing from Flareo AI. Where the chat is on, a small loader comes first, and the chat window loads only when a visitor opens it. Features you turn off load nothing at all.

= Requirements =

* WordPress 6.9 or later
* PHP 8.2 or later with the sodium extension (included in most PHP 8 builds)
* For MCP Server: the free MCP Adapter plugin from WordPress.org (Flareo AI installs it with one click when you ask), and public HTTPS for web apps such as Claude.ai and ChatGPT. The chatbot doesn't need MCP Adapter.
* For the chatbot: an API key from a supported AI provider, or a local model with Ollama or LM Studio

Flareo AI is developed independently by AnalogWP and isn't affiliated with or endorsed by OpenAI, Anthropic, Google or the makers of the other AI apps and plugins named here.

= Source code =

The full source, including the TypeScript of the admin screens, the chat window and the block that build into the `build/` folder, is at https://github.com/analogwp/flareo. Run `npm install && npm run build` to rebuild them; see CONTRIBUTING.md in the repository. Bundled libraries and their licences are listed in THIRD-PARTY-NOTICES.txt.

= Security =

Please report security issues privately to hello@analogwp.com, not in the support forum or a public GitHub issue. See https://github.com/analogwp/flareo/blob/main/SECURITY.md

== Installation ==

1. In wp-admin, go to Plugins → Add New Plugin, search for "Flareo AI", then Install and Activate. Or upload the plugin zip under Plugins → Add New Plugin → Upload Plugin.
2. The setup wizard opens after activation (run it again any time from the "Run setup again" link at the top of any Flareo AI page). Choose the features you want. For MCP Server, install MCP Adapter when the wizard asks (one click), then connect your AI app. For the chatbot, add an AI provider key.
3. A new install shows the chat to administrators only, so you can try it first. Switch "Show to admins only" off in Flareo AI → AI Chatbot → Settings → Chat box when you're ready.

== Frequently Asked Questions ==

= What is MCP? =

MCP (Model Context Protocol) is an open standard that lets AI apps such as Claude, ChatGPT and Grok Build use tools outside the app. With Flareo AI, your WordPress site becomes one of those tools, so you can ask your AI app to work on your site.

= Does it work with ChatGPT? =

Yes, two ways. With MCP Server, add your site as a custom MCP server in ChatGPT. Only ChatGPT Business, Enterprise and Edu plans can make changes through MCP; on Pro, it can only read your site. For the chatbot, ChatGPT's maker OpenAI works through its API: add an OpenAI API key in Flareo AI → Connections → API Providers, then pick the model in Flareo AI → AI Chatbot. A ChatGPT Plus or Pro subscription is not an API key.

= Does it work with Claude, Claude Code, Grok Build (Cursor) or Devin Desktop (Windsurf)? =

Yes. Claude.ai and Claude Desktop connect with your site's address and a one-click approval. Claude Code, Grok Build (formerly Cursor), Devin Desktop (formerly Windsurf) and VS Code use the same address, or an Application Password. Flareo AI shows copy-paste setup for each app.

= Do I need another plugin for MCP? =

Only for MCP. MCP Server runs on MCP Adapter, a free plugin made by WordPress.org. Flareo AI never installs it on its own: you click Install in Flareo AI → Connections → MCP Server or in the setup wizard. The chatbot doesn't need it, so sites that only use the chatbot never get it. If you delete Flareo AI, MCP Adapter stays, because other plugins may use it. Its own default server then turns back on for logged-in users, so deactivate MCP Adapter too if nothing else uses it.

= Do I need an API key? =

Not for MCP Server: it uses your own AI app. For the chatbot, yes, unless you run a local model with Ollama or LM Studio. Make an API key with Anthropic, OpenAI, Google or an OpenAI-compatible service, and add it in Flareo AI → Connections → API Providers. On WordPress 7.0 and later, a key saved in Settings → Connectors works too.

= Is there a daily limit? =

Not from us. There are no credits, no daily call limit and nothing to upgrade. Your AI app's own plan limits still apply. To protect your server, each app connected through the sign-in and approve screen can make up to 60 calls a minute by default, and an administrator can set this from 1 to 600. Application Passwords and WP-CLI aren't rate-limited.

= Can the AI break my site? =

With Read and Edit access, an app can do anything the WordPress user who connected it can do, so yes, it can make big changes. If you only want answers about your site, give the app Read access only. Your safety net: every change is logged and most can be undone, secrets are masked, and you can revoke an app with one click. Some changes can't be undone, such as deleting for good or updating a plugin, so ask your AI app to check with you first, and keep backups. You can also connect an app as a user with a lower role.

= Can my AI app work on SEO? =

Yes, through your SEO plugin. SEO plugins such as Yoast SEO, Rank Math and All in One SEO add their own abilities in recent versions, and your AI app can use them when Other plugins' abilities is on in Flareo AI → Context → Abilities. What each one can do depends on that plugin. For anything else, your app can read and change custom fields (post meta).

= Can I undo a change? =

Most changes, yes. Open Flareo AI → Connections → Change log and undo the change. Some can't be undone there: permanent deletes (including deleting a user), password changes, custom fields whose key looks secret (they're masked in the log), plugin or theme installs and updates (deactivate or roll those back yourself), other plugins' changes, and rebuilding the chatbot's knowledge. Keep backups for those. The log keeps 90 days by default, up to the newest 10,000 changes.

= Does anything pass through your servers? =

No. Your AI app connects straight to your site. AnalogWP has no server in between and never sees your prompts, content or keys.

= Does it work on localhost? =

Web apps such as Claude.ai and ChatGPT need your site on public HTTPS. For local and dev sites, use the WP-CLI command with Claude Code, Grok Build or another desktop app.

= Can I connect with an Application Password? =

Yes. Desktop apps can connect with a WordPress Application Password instead of the sign-in and approve screen, for example when your site is installed in a subfolder and the sign-in flow isn't available. An app connected this way gets Read and Edit access and acts as the user whose Application Password it uses, with that user's permissions.

= Can I use only the chatbot, or only MCP? =

Yes. Turn off the feature you don't want in Flareo AI → Settings. Its code stops running, and its settings stay.

= Is Flareo AI really free? =

Yes, and it will stay free. Every feature is in this plugin, nothing is locked, and there will never be a paid or Pro version or an account with us. MCP Server runs on the AI app you already pay for. For the chatbot, the only cost is what your AI provider charges for the questions your visitors ask; with a local model, there's no provider charge.

= Can I use a free or local AI model for the chatbot? =

Yes. Run a model on your own server with Ollama or LM Studio and add it as a provider in Flareo AI → Connections → API Providers. No API key is needed, and when the model runs on the same server as your site, visitors' questions never leave it.

= How much will the AI provider charge me for the chatbot? =

That depends on the provider, the model and how many questions you get. Smaller models usually cost a fraction of a cent per answer. Flareo AI shows your daily usage and an estimated cost, and you can set a monthly spending cap and limits per visitor so costs can't run away.

= Can I train the chatbot on my website content? =

You don't need to train anything. Choose the post types the chatbot reads under "Answer from" in Flareo AI → AI Chatbot → Settings → Chatbot, and add knowledge entries in AI Chatbot → Knowledge for answers that have no page. When you edit a page, its knowledge updates.

= Does the chatbot work with WooCommerce? =

Yes. Tick Products in Knowledge and the chatbot answers from each product's title and description, next to your shipping and returns pages. It doesn't read prices, stock, attributes such as sizes, or the short description, so put facts like sizes in the description or in a knowledge entry. It doesn't look up orders or customer accounts.

= Can I add my own FAQs to the chatbot's knowledge base? =

Yes. Add knowledge entries in Flareo AI → AI Chatbot → Knowledge. Active entries go to your AI provider with every question, and the bot can share anything in them with any visitor, so don't put passwords or anything private there.

= Can the chatbot make things up? =

Any AI model can be wrong. Flareo AI tells the model to answer from your pages and to link the ones it used, so visitors can check. A note under the chat says that AI answers can be wrong.

= What happens when the chatbot can't answer? =

The visitor can send their question to your team by email from the chat window. You choose the address in Flareo AI → AI Chatbot → Settings → Human support.

= Is Flareo AI GDPR compliant? =

Compliance depends on how you run your site, but Flareo AI gives you the tools: conversations stay in your own database, visitor IP addresses are never stored, old chats are deleted after the retention period you set, and the WordPress export and erase tools include Flareo AI's chats. Visitors' questions go to the AI provider you choose, and conversations your AI app reads over MCP go to that app's company, so name them in your privacy policy.

= Will it slow down my site? =

Pages without the chat load nothing from Flareo AI, and features you turn off load nothing at all. Where the chat is on, a small loader comes first, and the rest loads only when a visitor opens the chat.

= Where can I get help? =

Ask in the Flareo AI support forum here on WordPress.org: https://wordpress.org/support/plugin/flareo/. Report security issues privately to hello@analogwp.com instead, never in the forum.

= Does Flareo AI collect usage data? =

Only if you agree. After activation, a screen asks whether you want to share basic usage data with AnalogWP through Freemius. You can skip it, and nothing is sent unless you opt in. Nothing about your MCP use is ever sent. If you opt in, AnalogWP may also email you about Flareo AI updates, tips and offers. See "External services".

== External services ==

Flareo AI sends nothing to AnalogWP. The site contacts an outside service only when you connect an AI provider (or one is set in Settings → Connectors), add team members without a picture, turn on Spam protection or SMTP, opt in to usage data, click Install MCP Adapter, or let a connected AI app install a plugin or add an image from a web address. It never sends a visitor's name or email address to these services; only hand-off emails, through your own mail server, carry them. Full details: https://github.com/analogwp/flareo/blob/main/docs/external-services.md

A chat request contains the visitor's question and the recent turns of that chat, the bot's instructions, the matching parts of your chosen content (or all of it on a small site), your Active knowledge entries, your site's name and address, the page the visitor is on, and today's date. "Test connection" and "Refresh models" in API Providers send one request each, only when you click them.

= Your AI app (MCP Server) =

What an AI app you approved reads or changes on your site goes to that app's company (for example Anthropic or OpenAI), under your account and its terms.

= WordPress.org =

Only when you click Install MCP Adapter, WordPress's own installer downloads that plugin from wordpress.org.
When a connected AI app installs or updates a plugin or theme, WordPress downloads it from wordpress.org.
Terms and privacy: https://wordpress.org/about/privacy/

= Web addresses your AI app names =

Only when a connected AI app adds an image from a web address: your site downloads that file from it (private and local addresses are blocked).

= Anthropic (Claude) =

When Anthropic is your AI provider: each chat request goes to https://api.anthropic.com. When your content is close to the size limit, it is also sent to Anthropic's token-counting endpoint to measure it.
Terms: https://www.anthropic.com/legal/commercial-terms
Privacy: https://www.anthropic.com/legal/privacy

= OpenAI =

When OpenAI is your AI provider: each chat request goes to https://api.openai.com. When OpenAI is used for embeddings: each section of your chosen content once (and again when it changes), and each question. Choose "None" under Embeddings to turn this off.
Terms: https://openai.com/policies/business-terms
Privacy: https://openai.com/policies/privacy-policy

= Google Gemini API =

When Google is your AI provider: each chat request goes to https://generativelanguage.googleapis.com. When Google is used for embeddings: the sections of your content and each question, as for OpenAI.
Terms: https://developers.google.com/terms and https://ai.google.dev/gemini-api/terms
Privacy: https://policies.google.com/privacy

= OpenAI-compatible services =

When one of these is your AI provider, chat requests go only to that service's address, and so do embeddings when you choose it for the search index (xAI, Perplexity and Azure OpenAI aren't offered for the search index in 1.1). A Custom (OpenAI-compatible) provider sends them only to the address you enter.
* OpenRouter (https://openrouter.ai/api/v1): terms https://openrouter.ai/terms, privacy https://openrouter.ai/privacy
* Mistral (https://api.mistral.ai/v1): terms https://legal.mistral.ai/terms, privacy https://legal.mistral.ai/terms/privacy-policy
* xAI (https://api.x.ai/v1): terms https://spacexsi.com/legal/terms-of-service-enterprise, privacy https://spacexsi.com/legal/data-processing-addendum
* Perplexity (https://api.perplexity.ai): terms https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service, privacy https://www.perplexity.ai/hub/legal/privacy-policy
* Azure OpenAI uses your own Azure resource (privacy https://www.microsoft.com/en-us/privacy/privacystatement).
* Ollama and LM Studio run on your own server, so nothing leaves it.

= Cloudflare Turnstile =

Only when Spam protection is on (off by default). The visitor's browser loads Turnstile from challenges.cloudflare.com, and the site sends the resulting token, your Turnstile secret key and the visitor's IP address to Cloudflare to check it. "Test keys" sends your secret key with a test token.
Terms: https://www.cloudflare.com/website-terms/
Privacy: https://www.cloudflare.com/privacypolicy/ and https://www.cloudflare.com/turnstile-privacy-policy/

= Freemius =

Only if an admin opts in on the screen shown after activation; it can be skipped. Freemius receives the site's address and title, the WordPress, PHP and plugin versions, the site language, the admin's name and email address, activation, deactivation and uninstall events (with a reason, if given) and, unless unticked, the list of installed plugins and themes. Nothing about MCP use is sent. AnalogWP may email admins who opted in about Flareo AI updates, tips and offers. Opt out any time from the Plugins screen.
Terms: https://freemius.com/terms/
Privacy: https://freemius.com/privacy/

= Gravatar =

Only for team members in the chat box who have no picture: the site asks Gravatar for their avatar (sending a hash of their email address) and keeps a local copy. Visitors' browsers never contact Gravatar. Turn off "Show team avatars" in Flareo AI → AI Chatbot → Settings → Human support to skip it.
Terms: https://automattic.com/tos/
Privacy: https://automattic.com/privacy/

= Speech recognition (the visitor's browser) =

Only when Voice input is on (on by default) and a visitor taps the microphone. The visitor's browser turns speech into text, on the device or through the browser maker's speech service (Google for Chrome, Microsoft for Edge, Apple for Safari). Your site never receives the audio; only the text the visitor sends reaches your AI provider.
Privacy: https://www.google.com/chrome/privacy/, https://www.microsoft.com/en-us/privacy/privacystatement and https://www.apple.com/legal/privacy/

= Your mail server (SMTP) =

Only when you choose "SMTP (built in)" under Human support → Sending email (off by default). Hand-off emails, with the visitor's name, email address and question, go to the mail server you enter, and nowhere else. "Test connection" there connects to it once, only when you click it.

== Privacy ==

Flareo AI stores chats in your database (its own tables, `{prefix}p21_flareo_*`) and deletes them after the period you set in "Keep chats for" in Flareo AI → AI Chatbot → Settings → Chat box (90 days by default). It records the visitor's name and email only when they send a message to your team. Visitor IP addresses are never stored: rate limits use a hash with a salt that changes every day. The WordPress privacy tools (Tools → Export and Erase Personal Data) include Flareo AI's chats.

MCP Server keeps its connected apps and change log on your site. When an administrator's AI app reads chatbot conversations over MCP, the visitor's messages in them go to that AI app's provider. Lists of conversations mask email addresses, and each full conversation read is logged in the change log. Tokens are stored hashed, and masked values are never logged. When an AI app creates or updates a user, the change log keeps that user's earlier details, including their email address, so the change can be undone. It's kept for the change-log period (90 days by default; 30, 90 or 365, and at most the newest 10,000 changes). The WordPress export and erase tools include it, and erasing anonymises it.

Uninstalling always removes the saved API keys, the connected AI apps with their access and tokens, the capabilities and the scheduled jobs. Everything else, for every feature, is removed too when "Delete all Flareo AI data when the plugin is deleted" is on in Flareo AI → Settings (Plugin data). Uninstalling never removes MCP Adapter.

== Screenshots ==

1. Connect your AI app: copy-paste setup for Claude, ChatGPT, Grok Build and more.
2. Approve an AI app on your own WordPress screen.
3. Connected apps: see each app's access and revoke it.
4. The change log: undo a change in one click.
5. The AI chatbot answers a visitor and links the pages the answer came from.
6. Connections → API Providers: add your provider and API key once, and test it.
7. AI Chatbot → Knowledge: your knowledge entries and the search index.
8. The chat widget in light and dark, in your brand colour.

== Changelog ==

= 1.1.0 =
* New: MCP Server. Connect Claude, ChatGPT, Grok Build (formerly Cursor), Devin Desktop (formerly Windsurf) and other AI apps straight to your site, with no Flareo cloud. Works with the free MCP Adapter plugin from WordPress.org, installed with one click when you ask.
* New: 4 MCP tools that reach every Flareo ability (and other plugins' abilities you allow): posts and pages, custom fields, WooCommerce products, media, categories, tags, menus, comments, users, settings, plugins and themes, plus other plugins' abilities.
* New: you approve every AI app before it connects and choose its access: Read, Edit or both. It acts as the WordPress user who connected it, every change is logged and most can be undone, and secrets are masked.
* New: a connection check in Connections → MCP Server and in Site Health.
* New: the WP-CLI command for local and dev sites.
* New: API Providers (in Connections), one place for your AI keys. OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, Ollama and LM Studio are now separate providers, so you can use several at once, and you can add more than one custom OpenAI-compatible service. Your 1.0 keys move over on their own.
* New: turn each feature on or off in Flareo AI → Settings. A feature that's off runs no code.
* New: a setup wizard after activation.
* Changed: a new Flareo AI menu (Connections, Context, AI Chatbot, Settings). Connections holds MCP Server, API Providers and the change log; Context lists every ability and which other plugins' abilities are allowed. Chatbot options moved to AI Chatbot, keys to Connections → API Providers, and Settings now holds only plugin-wide options (features on/off, plugin data, usage data). Knowledge and Conversations are now tabs in AI Chatbot. Old links keep working.

= 1.0.1 =
* Changed: after activation you see Freemius's standard opt-in screen again. You can skip it, and nothing is sent unless you opt in.
* Changed: under answers that already link to your pages, a short "Still need help? Email the team" link replaces the hand-off card. The card still shows when no page is linked or when a visitor asks for a person.
* Fixed: *italic* text in answers shows in italics instead of with asterisks.
* Fixed: the "Send to the team" button in the email form now lines up with the form instead of running edge to edge.
* Fixed: no more "table already exists" lines in the error log after an update.
* Improved: the Freemius opt-in is sturdier. The confirming email must match, and a failed opt-in clears only Flareo AI's own Freemius data.
* Changed: the xAI links point to xAI's API terms and data processing addendum.
* New plugin directory name and a rewritten readme.

= 1.0.0 =
* Flareo is now Flareo AI: an AI chatbot that answers visitors from your site's pages and links its sources.
* Removed: the confetti and celebration effects from 0.5.x. They are no longer part of this plugin.
* New: chat in popup, inline or fullscreen, with the Flareo Chat block and the [p21_flareo_chat] shortcode.
* New: knowledge from your post types and knowledge entries, with keyword search and, where your provider supports it, embeddings.
* New: works with Anthropic, OpenAI, Google and OpenAI-compatible providers, using your own key.
* New: email hand-off, visitor limits, a monthly spending cap, conversation history and a usage dashboard.
* Now requires WordPress 6.9 and PHP 8.2.

= 0.5.0 =
* Patch release

= 0.4.0 =
* Prepare for first release at wp.org

= 0.3.0 =
* Fix wp.org reported issues

= 0.2.0 =
* Fix wp.org reported issues

= 0.1.0 =
* Initial release

== Upgrade Notice ==

= 1.1.0 =
Adds MCP Server: connect Claude, ChatGPT, Grok Build and other AI apps to your site, with a change log and undo. It's on, but no app can do anything until you approve it. Your chatbot keeps working, and your keys move to Connections → API Providers.

= 1.0.1 =
Fixes and polish: Freemius's standard opt-in screen, italics in answers, a tidier email hand-off form and a quieter error log.
