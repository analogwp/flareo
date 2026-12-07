=== Flareo AI – MCP Server & AI Chatbot with Claude, ChatGPT & other AI Agents ===
Contributors: analogwp, lushkant
Tags: mcp, mcp-server, chatbot, ai-chatbot, knowledge-base
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.1.1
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
* **ChatGPT plans:** ChatGPT connects on the web only. Business, Enterprise and Edu plans can make changes through MCP; on Pro, it can only read your site.

MCP Server uses the free MCP Adapter plugin from WordPress.org (installed with one click). Flareo AI turns off the adapter's own open server, so apps connect through Flareo AI's server, with its change log and undo.

= What your AI app can do =

Flareo AI gives your AI app 4 tools that reach every Flareo ability (and other plugins' abilities you allow): one to get started, one to find abilities, one to read how an ability works, and one to run it. Your AI app can use every ability its access allows (Read, Edit or both) and the WordPress user who connected it is allowed to use, and every run goes through the same checks: that user's permissions, the change log, masking and rate limits. The abilities in 1.1:

* **Posts, pages and custom post types:** create and publish, schedule for later, unpublish or make private, edit by replacing exact text, keep revisions, read and change custom fields (post meta), and move to the trash. A new post is saved as a draft unless your app asks to publish it. Publishing can be undone from the change log.
* **WooCommerce products:** read and edit products, prices, stock and descriptions. Bulk edits show a dry run first and can be undone.
* **Media:** upload files or add an image from a web address. SVG files are refused, for safety.
* **Categories, tags, menus and comments.**
* **Site settings:** read and change a safe list of WordPress settings, with secrets hidden.
* **Plugins and themes:** list, install from WordPress.org, activate and update.
* **Users:** list, create, edit and delete users, change roles and send password reset links, with the same rules as the Users screen: no one can delete themselves or change their own role, and the last administrator is protected. Passwords are never shown or logged. Deleting a user can't be undone.
* **Site info and health.**
* **Skills and rules:** write how-to guides (skills) that your AI app loads before a job, and short rules (your voice, what to avoid) that every app follows. Five starter skills are included. Manage them in Flareo AI → Context, or let your app create them for you.
* **The chatbot's knowledge:** knowledge entries, reindex, chatbot settings and conversations, when AI Chatbot is on.
* **Other plugins' abilities:** abilities that other plugins, such as SEO plugins, register with the WordPress Abilities API. An administrator chooses which plugins to allow in Flareo AI → Context → Abilities, which also lists every Flareo ability. Flareo AI can't undo other plugins' changes.

Big jobs are split up so they don't time out on shared hosting: bulk WooCommerce changes take up to 50 products per call, and lists return 20 items by default and 50 at most.

= You stay in control =

* **Every app needs your approval to connect.** No AI app can do anything on your site until you approve it on your WordPress screen.
* **Read, Edit or both, per app.** When you approve an app, tick Read (it can look at your site), Edit (it can change anything you can change on this site), or both. Both are ticked by default. Change an app's access any time without reconnecting. WordPress roles still apply: an app connected by an Editor can only do what an Editor can. Passwords and keys always stay hidden.
* **Change log with undo:** every change your AI app makes is logged with what it looked like before and after, and most changes can be undone from the change log. Permanent deletes and plugin or theme installs and updates can't be undone there.
* **Your permissions, never more:** each app acts as the WordPress user who approved it, and can't do anything that user can't do in wp-admin.
* **Secrets stay hidden:** passwords, API keys, tokens, salts and similar values are masked when an AI app reads them, and a masked value can never be written back.
* **Revoke any time:** see every connected app in Flareo AI → Connections → MCP Server or in your user profile, and revoke it with one click.
* **Connection check:** a built-in check, also in Site Health, tells you if your host blocks the connection and how to fix it.

= An AI chatbot for your visitors =

A visitor asks a question in the chat. Flareo AI looks through the content you chose, writes a short answer, and links the pages it used, so the visitor can check it. When the bot can't help, the visitor can email your team from the chat.

* **Choose what it reads:** pages, posts, products or any other public post type, plus knowledge entries for answers that aren't on a page. Edit a page and the chatbot's knowledge updates.
* **No training step:** for each question it finds the matching parts of your content and gives them to the model (retrieval-augmented generation, or RAG). Keyword search works with every provider. Meaning-based search (embeddings) is added with OpenAI, Google, OpenRouter, Mistral, Ollama, LM Studio or a Custom service, and any chat provider can use one of them for search.
* **Answers with sources:** each answer links the pages it came from, and a note under the chat says that AI answers can be wrong.
* **Hands hard questions to your team:** the visitor can send their question by email from the chat. Read every conversation in your dashboard.
* **Fits your site:** popup, inline or fullscreen, with the Flareo Chat block or the `[p21_flareo_chat]` shortcode. Light, dark or automatic, in your brand colour, with your team's names and pictures. Voice input in browsers that support it.
* **Keeps costs and spam in check:** per-visitor limits, a site-wide hourly cap, a monthly spending cap, daily usage with an estimated cost, and optional Cloudflare Turnstile.
* **Try it first:** the chat shows to administrators only until you choose to show it to everyone.

The chatbot runs on an API key from OpenAI, Anthropic (Claude), Google (Gemini), OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, any other OpenAI-compatible service, or a model on your own server with Ollama or LM Studio. Add as many as you need: each one has its own key and test, and each feature picks one.

= One place for your AI provider keys =

Add your AI provider and API key once in Flareo AI → Connections → API Providers, and test it there. Features pick a provider and model from that list, so a key is never entered twice. The site-wide monthly spending cap lives on the same page. MCP Server doesn't need a key: it uses your own AI app.

Keys from Flareo AI 1.0 move over on their own. On WordPress 7.0 and later, a key saved in Settings → Connectors works too.

= Turn on only what you use =

MCP Server and AI Chatbot are on when you install; AI Admin Assistant is off. Turn features on or off in one list in Flareo AI → Settings. A feature that's off runs no code on your site, and its settings are kept for when you turn it back on.

= Coming in 1.2: AI Admin Assistant =

Ask for changes to your site in plain words, right in wp-admin and the editor, on your own AI provider key. It will use the same change log and undo as MCP Server. It's not in 1.1.

= Free forever =

Flareo AI is free forever. Every feature is in this plugin, and there will never be a paid or Pro version, a locked feature, or an account with us. MCP Server runs on the AI app you already use. The chatbot runs on your own key, and you pay your AI provider for usage. With a local model, there's no provider bill at all.

= Private by default =

* Nothing goes to AnalogWP. Flareo AI has no server of its own.
* No AI app can do anything until an administrator approves it on this site.
* The site contacts no outside service until you connect an AI provider, turn on a feature that uses one, or ask it to install something.
* Chats stay in your WordPress database, and visitor IP addresses are never stored. Details: https://github.com/analogwp/flareo/blob/main/privacy-readme.md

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

Yes, two ways. With MCP Server, add your site as a custom MCP server in ChatGPT on the web. Only ChatGPT Business, Enterprise and Edu plans can make changes through MCP; on Pro, it can only read your site. For the chatbot, ChatGPT's maker OpenAI works through its API: add an OpenAI API key in Flareo AI → Connections → API Providers, then pick the model in Flareo AI → AI Chatbot. A ChatGPT Plus or Pro subscription is not an API key.

= Does it work with Claude, Claude Code, Grok Build (Cursor) or Devin Desktop (Windsurf)? =

Yes. Add your site's address in your Claude app or editor, then approve it on your own WordPress screen. Desktop apps and editors such as Claude Code, Grok Build (formerly Cursor), Devin Desktop (formerly Windsurf) and VS Code can also use an Application Password. Flareo AI shows copy-paste setup for each app.

= Do I need another plugin for MCP? =

Only for MCP. MCP Server runs on MCP Adapter, a free plugin made by WordPress.org. Flareo AI never installs it on its own: you click Install in Flareo AI → Connections → MCP Server or in the setup wizard. The chatbot doesn't need it, so sites that only use the chatbot never get it. If you delete Flareo AI, MCP Adapter stays; deactivate it too if nothing else uses it.

= Do I need an API key? =

Not for MCP Server: it uses your own AI app. For the chatbot, yes, unless you run a local model with Ollama or LM Studio. Make an API key with Anthropic, OpenAI, Google or an OpenAI-compatible service, and add it in Flareo AI → Connections → API Providers. On WordPress 7.0 and later, a key saved in Settings → Connectors works too.

= Is there a daily limit? =

Not from us. There are no credits, no daily call limit and nothing to upgrade. Your AI app's own plan limits still apply. To protect your server, each app connected through the sign-in and approve screen can make up to 60 calls a minute by default, and an administrator can set this from 1 to 600. Application Passwords and WP-CLI aren't rate-limited.

= Can the AI break my site? =

With Read and Edit access, an app can do anything the WordPress user who connected it can do, so yes, it can make big changes. If you only want answers about your site, give the app Read access only. Your safety net: every change is logged and most can be undone, secrets are masked, and you can revoke an app with one click. Some changes can't be undone, such as deleting for good or updating a plugin, so ask your AI app to check with you first, and keep backups. You can also connect an app as a user with a lower role.

= What are Skills and Rules? =

Skills are short how-to guides in Markdown, like "Write and publish a post". Your AI app sees each skill's name and when to use it, and loads the full guide only when a job calls for it. Rules are short instructions that every connected app gets every time, such as "Save new posts as drafts" or your tone of voice. Add them in Flareo AI → Context → Skills and Rules. The chatbot can use them too, if you turn on "Follow Rules" or "Use Skills" in its settings (both off by default). Deleting one in Context is permanent; if an AI app deletes one, you can undo it from the change log.

= Can my AI app work on SEO? =

Yes, through your SEO plugin. SEO plugins such as Yoast SEO, Rank Math and All in One SEO add their own abilities in recent versions, and your AI app can use them when Other plugins' abilities is on in Flareo AI → Context → Abilities. What each one can do depends on that plugin. For anything else, your app can read and change custom fields (post meta).

= Can I undo a change? =

Most changes, yes. Open Flareo AI → Connections → Change log and undo the change. Some can't be undone there: permanent deletes (including deleting a user), password changes, custom fields whose key looks secret (they're masked in the log), plugin or theme installs and updates (deactivate or roll those back yourself), other plugins' changes, and rebuilding the chatbot's knowledge. Keep backups for those.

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

= Will it slow down my site? =

Pages without the chat load nothing from Flareo AI, and features you turn off load nothing at all. Where the chat is on, a small loader comes first, and the rest loads only when a visitor opens the chat.

= Where can I get help? =

Ask in the Flareo AI support forum here on WordPress.org: https://wordpress.org/support/plugin/flareo/. Report security issues privately to hello@analogwp.com instead, never in the forum.

== External services ==

Flareo AI sends nothing to AnalogWP, and never sends a visitor's name or email to these services (only hand-off emails, through your own mail server, carry them). The site contacts each one only in the case named. Full details: https://github.com/analogwp/flareo/blob/main/privacy-readme.md

* **Your AI app (MCP Server):** what an app you approved reads or changes goes to that app's company, under your account and its terms.
* **WordPress.org:** downloads MCP Adapter when you click Install, and plugins or themes a connected AI app installs or updates. Privacy: https://wordpress.org/about/privacy/
* **Web addresses your AI app names:** your site downloads an image when an app adds one from a web address (private and local addresses are blocked).
* **Anthropic:** chat requests (and token counting near the size limit) go to api.anthropic.com when it's your provider. Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy
* **OpenAI:** chat requests, and content sections and questions for search when chosen, go to api.openai.com. Terms: https://openai.com/policies/business-terms Privacy: https://openai.com/policies/privacy-policy
* **Google Gemini API:** chat requests, and content sections and questions for search when chosen, go to generativelanguage.googleapis.com. Terms: https://ai.google.dev/gemini-api/terms Privacy: https://policies.google.com/privacy
* **OpenRouter:** chat requests (and search, when chosen) go to openrouter.ai when it's your provider. Terms: https://openrouter.ai/terms Privacy: https://openrouter.ai/privacy
* **Mistral:** chat requests (and search, when chosen) go to api.mistral.ai when it's your provider. Terms: https://legal.mistral.ai/terms Privacy: https://legal.mistral.ai/terms/privacy-policy
* **xAI:** chat requests go to api.x.ai when it's your provider. Terms: https://spacexsi.com/legal/terms-of-service-enterprise Privacy: https://spacexsi.com/legal/data-processing-addendum
* **Perplexity:** chat requests go to api.perplexity.ai when it's your provider. Terms: https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service Privacy: https://www.perplexity.ai/hub/legal/privacy-policy
* **Azure OpenAI and Custom providers:** chat requests go only to the address you enter. Azure privacy: https://www.microsoft.com/en-us/privacy/privacystatement
* **Ollama and LM Studio:** run on your own server, so nothing leaves it.
* **Cloudflare Turnstile:** only when Spam protection is on; the visitor's browser loads Turnstile, and the site sends the token, your secret key and the visitor's IP address to Cloudflare. Terms: https://www.cloudflare.com/website-terms/ Privacy: https://www.cloudflare.com/turnstile-privacy-policy/
* **Freemius:** only if an admin opts in to usage data after activation (nothing about MCP use). Terms: https://freemius.com/terms/ Privacy: https://freemius.com/privacy/
* **Gravatar:** only for team members in the chat box with no picture; the site sends a hash of their email and keeps a local copy. Terms: https://automattic.com/tos/ Privacy: https://automattic.com/privacy/
* **Speech recognition:** only when a visitor taps the microphone; their own browser may send the audio to its maker's speech service. Your site never receives the audio.
* **Your mail server (SMTP):** only when you choose built-in SMTP; hand-off emails go to the server you enter.

== Privacy ==

Chats, the change log and connected apps stay on your site, old chats and log entries are deleted automatically, and the WordPress export and erase tools include Flareo AI's data. Retention, keys, what uninstalling removes and every service in full: https://github.com/analogwp/flareo/blob/main/privacy-readme.md

== Screenshots ==

1. Connect your AI app: copy-paste setup for Claude, ChatGPT, Grok Build and more.
2. Approve an AI app on your own WordPress screen.
3. Connected apps: see each app's access and revoke it.
4. The change log: undo a change in one click.
5. The AI chatbot answers a visitor and links the pages the answer came from.

== Changelog ==

= 1.1.1 =
* Fixed: change log times, such as "edited again", now show correctly in every time zone.
* Fixed: the consent screen's checkboxes and links use the plugin's colours.
* Changed: the change log shows only the words a find-and-replace changed, not the whole block.

= 1.1.0 =
* New: MCP Server. Connect Claude, ChatGPT, Grok Build (formerly Cursor), Devin Desktop (formerly Windsurf) and other AI apps straight to your site, with no Flareo cloud. Works with the free MCP Adapter plugin from WordPress.org, installed with one click when you ask.
* New: 4 MCP tools that reach every Flareo ability (and other plugins' abilities you allow): posts and pages, custom fields, WooCommerce products, media, categories, tags, menus, comments, users, settings, plugins and themes, plus other plugins' abilities.
* New: you approve every AI app before it connects and choose its access: Read, Edit or both. It acts as the WordPress user who connected it, every change is logged and most can be undone, and secrets are masked.
* New: a connection check in Connections → MCP Server and in Site Health.
* New: the WP-CLI command for local and dev sites.
* New: API Providers (in Connections), one place for your AI keys. OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, Ollama and LM Studio are now separate providers, so you can use several at once, and you can add more than one custom OpenAI-compatible service. Your 1.0 keys move over on their own.
* New: turn each feature on or off in Flareo AI → Settings. A feature that's off runs no code.
* New: a setup wizard after activation.
* New: Skills and Rules. Skills are how-to guides your AI app loads when it needs them, with five starter skills; Rules are always-on instructions for every app. The chatbot can use both (off by default).
* Changed: a new Flareo AI menu (Connections, Context, AI Chatbot, Settings). Connections holds MCP Server, API Providers and the change log; Context holds Abilities (every ability, and which other plugins' abilities are allowed), Skills and Rules. Chatbot options moved to AI Chatbot, keys to Connections → API Providers, and Settings now holds only plugin-wide options (features on/off, plugin data, usage data). Knowledge and Conversations are now tabs in AI Chatbot. Old links keep working.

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

= 1.1.1 =
Fixes: change log times in every time zone, consent screen colours, and a clearer find-and-replace change log.

= 1.1.0 =
Adds MCP Server: connect Claude, ChatGPT, Grok Build and other AI apps to your site, with a change log and undo. It's on, but no app can do anything until you approve it. Your chatbot keeps working, and your keys move to Connections → API Providers.

= 1.0.1 =
Fixes and polish: Freemius's standard opt-in screen, italics in answers, a tidier email hand-off form and a quieter error log.
