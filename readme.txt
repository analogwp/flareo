=== Flareo AI – AI Chatbot with Claude, ChatGPT & other AI models ===
Contributors: analogwp, lushkant
Tags: chatbot, ai-chatbot, knowledge-base, customer-support, rag
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI chatbot that answers visitors from your own pages and links its sources. Free forever; you pay your AI provider for usage.

== Description ==

Your visitors keep asking the same questions. The answers are already on your site: on a shipping page, a pricing page or an old blog post. Flareo AI is an AI chatbot that finds them.

A visitor asks a question in the chat. Flareo AI looks through the content you chose, writes a short answer, and links the pages it used, so the visitor can check it. When the bot can't help, the visitor can email your team from the chat.

It works with OpenAI (the company behind ChatGPT), Anthropic's Claude, Google's Gemini, any OpenAI-compatible service, or a model on your own server. Every feature is free, forever. You bring your own AI key and pay your AI provider for what you use.

= An AI chatbot that answers from your own content =

* **Choose what it reads.** Pages, posts, products or any other public post type. Edit a page and the chatbot's knowledge updates.
* **Add answers that aren't on a page.** Write knowledge entries for things like opening hours, policies or common questions. The bot can share anything in an entry with any visitor, so keep secrets out.
* **No training step.** Flareo AI doesn't retrain a model. For each question it finds the matching parts of your content and gives them to the model (retrieval-augmented generation, or RAG).
* **Search that fits your site.** Keyword search works with every provider. With OpenAI or Google, meaning-based search (embeddings) is added. A small site can send all of its content with each question.

= Answers with sources visitors can check =

Each answer links the pages it came from. Visitors see where the answer came from and can read more, and a note under the chat says that AI answers can be wrong. The chatbot is told to answer from your pages, not from the open web.

= Hands the hard questions to your team =

When the chatbot can't answer, or a visitor asks for a person, the visitor can send their question to your team by email from the chat. You choose the address. Read every conversation in your dashboard and see what people ask.

= Works with OpenAI, Claude, Gemini or a local model =

* **OpenAI, Anthropic (Claude) and Google (Gemini):** paste an API key from your account with the provider.
* **OpenAI-compatible services:** OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI or any service with an OpenAI-compatible API.
* **Local models:** run a model on your own server with Ollama or LM Studio. No API key needed.
* **WordPress 7.0 Connectors:** a key you saved in Settings → Connectors works too.

Switch providers any time, and your knowledge stays. Flareo AI is developed independently by AnalogWP and isn't affiliated with or endorsed by OpenAI, Anthropic or Google.

= A chat widget that fits your site =

* Popup, inline or fullscreen. Add it with the Flareo Chat block or the `[p21_flareo_chat]` shortcode.
* Show it on every page, on chosen post types, or leave out specific pages.
* Light, dark or automatic, in your own brand colour. Add your team's names and pictures to the chat box.
* Visitors can ask by voice in browsers that support it.
* A new install shows the chat to administrators only, so you can try it before visitors see it.

= Keeps AI costs and spam in check =

* Per-visitor rate limits, a site-wide hourly cap and an optional monthly spending cap.
* Daily usage and an estimated cost in your dashboard.
* Optional Cloudflare Turnstile keeps bots from using up your AI credits.

= Who it's for =

* **Online shops:** answer questions about shipping, returns and products from your own pages, including your WooCommerce product descriptions.
* **Docs, SaaS and plugin sites:** a support chatbot that answers from your documentation and links the exact page.
* **Service businesses:** answer questions about prices, opening hours and bookings, and pass leads to your inbox.
* **Agencies:** add an AI chatbot to client sites on the client's own AI key, with no extra subscription per site.
* **Blogs and publishers:** help readers find the right article in years of posts.

= Free forever, on your own AI key =

Flareo AI is free forever. Every feature is in this plugin, and there will never be a paid or Pro version, a locked feature, or an account with us. It runs on your own key from the AI provider you pick, and you pay that provider directly for usage. With a local model, there's no provider bill at all.

= Private by default =

* Nothing leaves your site until you connect an AI provider or turn on a feature that uses an outside service. Each one is listed under External services.
* API keys you enter in Flareo AI are stored encrypted in your database.
* Conversations stay in your WordPress database, and old ones are deleted automatically. Visitor IP addresses are never stored; rate limits keep only a hash that changes every day.
* Works with the WordPress personal data export and erase tools.
* A "Powered by Flareo AI" link is off unless you turn it on.

= Light on your pages =

Pages without the chat load nothing from Flareo AI. Where the chat is on, a small loader comes first, and the chat window loads only when a visitor opens it.

= Requirements =

* WordPress 6.9 or later
* PHP 8.2 or later with the sodium extension (included in most PHP 8 builds)
* An API key from a supported AI provider, or a local model with Ollama or LM Studio
* For the MCP Server: the free MCP Adapter plugin from WordPress.org (installed with one click). While the MCP Adapter is deactivated, or older than version 0.7.2, the MCP Server is off and connected AI apps can't reach the site; nothing else in Flareo AI changes.

= Source code =

The full source, including the TypeScript of the admin screens, the chat window and the block that build into the `build/` folder, is at https://github.com/analogwp/flareo. Run `npm install && npm run build` to rebuild them; see CONTRIBUTING.md in the repository. Bundled libraries and their licences are listed in THIRD-PARTY-NOTICES.txt.

= Security =

Please report security issues privately to hello@analogwp.com, not in the support forum or a public GitHub issue. See https://github.com/analogwp/flareo/blob/main/SECURITY.md

== Installation ==

1. In wp-admin, go to Plugins → Add New Plugin, search for "Flareo AI", then Install and Activate. Or upload the plugin zip under Plugins → Add New Plugin → Upload Plugin.
2. Open Flareo AI → Settings and follow the setup: connect your AI provider, choose what the bot answers from, set the support email, then show the chat.
3. A new install shows the chat to administrators only, so you can try it first. Switch "Show to admins only" off when you're ready.

== Frequently Asked Questions ==

= Is Flareo AI really free? =

Yes, and it will stay free. Every feature is in this plugin, nothing is locked, and there will never be a paid or Pro version or an account with us. The only cost is what your AI provider charges for the questions your visitors ask. With a local model, there's no provider charge.

= Does it work with ChatGPT? =

It works with OpenAI, the company behind ChatGPT, through OpenAI's API. You need an OpenAI API key from the OpenAI platform; a ChatGPT Plus or Pro subscription is not an API key and can't be used. Pick a model in Flareo AI → Settings.

= Does it work with Claude or Gemini? =

Yes. Use an API key from Anthropic for Claude or from Google for Gemini. Anthropic has no embeddings service, so with Claude alone the chatbot uses keyword search. Small sites can send all their content with each question instead.

= Can I use a free or local AI model? =

Yes. Run a model on your own server with Ollama or LM Studio and choose "OpenAI-compatible" in Settings. No API key is needed, and when the model runs on the same server as your site, visitors' questions never leave it. Answers are only as good as the model you run.

= Do I need an API key? =

Yes, unless you run a local model with Ollama or LM Studio. Create an account with Anthropic, OpenAI, Google or an OpenAI-compatible service, make an API key, and paste it into Flareo AI → Settings. On WordPress 7.0 and later, a key saved in Settings → Connectors works too. Without a provider, visitors can still email your team from the chat.

= How much will the AI provider charge me? =

That depends on the provider, the model and how many questions you get. Smaller models usually cost a fraction of a cent per answer. Flareo AI shows your daily usage and an estimated cost, and you can set a monthly spending cap and limits per visitor so costs can't run away.

= Can I train the chatbot on my website content? =

You don't need to train anything. Choose the post types the chatbot reads in Knowledge, and add knowledge entries for answers that have no page. Flareo AI finds the matching parts for each question and gives them to the model. When you edit a page, its knowledge updates.

= Which content does the chatbot read? =

Only what you choose: the post types you tick in Knowledge, plus the knowledge entries you write. It doesn't browse the web.

= Does it work with WooCommerce? =

Yes. Tick Products in Knowledge and the chatbot answers from each product's title and description, next to your shipping and returns pages. It doesn't read prices, stock, attributes such as sizes, or the short description, so put facts like sizes in the description or in a knowledge entry. It doesn't look up orders or customer accounts.

= Can I add my own FAQs to the chatbot's knowledge base? =

Yes. Add knowledge entries in Flareo AI → Knowledge for answers that aren't on a page. Active entries go to your AI provider with every question, and the bot can share anything in them with any visitor, so don't put passwords or anything private there.

= Does the chatbot show where its answers come from? =

Yes. Each answer links the pages it used, so visitors can check the answer and read more.

= Can the chatbot make things up? =

Any AI model can be wrong. Flareo AI tells the model to answer from your pages and to link the ones it used, so visitors can check. A note under the chat says that AI answers can be wrong.

= What happens when the chatbot can't answer? =

The visitor can send their question to your team by email from the chat window. You choose the address in the settings.

= Is this a live chat plugin? =

No. Flareo AI answers automatically with AI, any time of day. When a visitor needs a person, the chat sends their question to your team by email, and you reply from your inbox. There's no live agent console.

= Does it use RAG or embeddings? =

Yes, it's retrieval-augmented: for each question it picks the matching parts of your content and gives them to the model. Keyword search always works. When your provider offers embeddings (OpenAI or Google, or an OpenAI-compatible service you choose), Flareo AI adds meaning-based search. Small sites can send all their content with each question instead.

= Is Flareo AI GDPR compliant? =

Compliance depends on how you run your site, but Flareo AI gives you the tools: conversations stay in your own database, visitor IP addresses are never stored, old chats are deleted after the retention period you set, and the WordPress export and erase tools include Flareo AI's chats. Visitors' questions go to the AI provider you choose, so name that provider in your privacy policy. See "Privacy" and "External services" below.

= Where are conversations stored? =

In your own WordPress database. Flareo AI has no server of its own. Only the AI provider you connect sees the questions, to write the answers.

= Can I show the chatbot only on some pages? =

Yes. Show it on every page, only on the post types you choose, or leave out specific pages. You can also place it in one page with the Flareo Chat block or the `[p21_flareo_chat]` shortcode.

= Will it slow down my site? =

Pages without the chat load nothing from Flareo AI. Where the chat is on, a small loader comes first, and the rest loads only when a visitor opens the chat.

= Can I stop bots from using up my AI credits? =

Yes. Set limits per visitor, a site-wide hourly cap and a monthly spending cap, and turn on Cloudflare Turnstile under Spam protection if bots get through.

= Is Flareo AI translated? =

It's ready for translation (text domain `flareo`): the settings screens and the chat follow the site's language once a translation is installed.

= Where can I get help? =

Ask in the Flareo AI support forum here on WordPress.org: https://wordpress.org/support/plugin/flareo/. Report security issues privately to hello@analogwp.com instead, never in the forum.

= Does Flareo AI collect usage data? =

Only if you agree. After activation, a screen asks whether you want to share basic usage data with AnalogWP through Freemius. You can skip it, and nothing is sent unless you opt in. If you opt in, AnalogWP may also email you about Flareo AI updates, tips and offers. See "External services".

= What happened to the confetti effects? =

Flareo used to add confetti and celebration effects. Version 1.0.0 turns Flareo into Flareo AI, a chatbot, and removes the effects. If you need them, stay on version 0.5.0 (Advanced View on this page lists older versions).

== External services ==

Flareo AI sends nothing to any outside service until you connect an AI provider (or one is set in Settings → Connectors), add team members without a picture, turn on Spam protection or SMTP, or opt in to usage data. It never sends a visitor's name or email address to these services; only hand-off emails, through your own mail server, carry them. Full details: https://github.com/analogwp/flareo/blob/main/docs/external-services.md

A chat request contains the visitor's question and the recent turns of that chat, the bot's instructions, the matching parts of your chosen content (or all of it on a small site), your Active knowledge entries, your site's name and address, the page the visitor is on, and today's date. "Test connection" and "Refresh models" in Settings send one request each, only when you click them.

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

When "OpenAI-compatible" is your AI provider (or embeddings service): chat requests and, if chosen, embeddings go only to the address you enter. The presets are:
* OpenRouter (https://openrouter.ai/api/v1): terms https://openrouter.ai/terms, privacy https://openrouter.ai/privacy
* Mistral (https://api.mistral.ai/v1): terms https://legal.mistral.ai/terms, privacy https://legal.mistral.ai/terms/privacy-policy
* xAI (https://api.x.ai/v1): terms https://spacexsi.com/legal/terms-of-service-enterprise, privacy https://spacexsi.com/legal/data-processing-addendum
* Perplexity (https://api.perplexity.ai): terms https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service, privacy https://www.perplexity.ai/hub/legal/privacy-policy
* Azure OpenAI uses your own Azure resource (privacy https://www.microsoft.com/en-us/privacy/privacystatement).
* Ollama and LM Studio run on your own server, so nothing leaves it.

= Cloudflare Turnstile =

Only when Spam protection is on (off by default). The visitor's browser loads Turnstile from challenges.cloudflare.com, and the site sends the resulting token, your Turnstile secret key and the visitor's IP address to Cloudflare to check it. "Test keys" in Settings sends your secret key with a test token.
Terms: https://www.cloudflare.com/website-terms/
Privacy: https://www.cloudflare.com/privacypolicy/ and https://www.cloudflare.com/turnstile-privacy-policy/

= Freemius =

Only if an admin opts in on the screen shown after activation; it can be skipped. Freemius receives the site's address and title, the WordPress, PHP and plugin versions, the site language, the admin's name and email address, activation, deactivation and uninstall events (with a reason, if given) and, unless unticked, the list of installed plugins and themes. AnalogWP may email admins who opted in about Flareo AI updates, tips and offers. Opt out any time from the Plugins screen.
Terms: https://freemius.com/terms/
Privacy: https://freemius.com/privacy/

= Gravatar =

Only for team members in the chat box who have no picture: the site asks Gravatar for their avatar (sending a hash of their email address) and keeps a local copy. Visitors' browsers never contact Gravatar. Turn off team avatars in Settings to skip it.
Terms: https://automattic.com/tos/
Privacy: https://automattic.com/privacy/

= Speech recognition (the visitor's browser) =

Only when Voice input is on (on by default) and a visitor taps the microphone. The visitor's browser turns speech into text, on the device or through the browser maker's speech service (Google for Chrome, Microsoft for Edge, Apple for Safari). Your site never receives the audio; only the text the visitor sends reaches your AI provider.
Privacy: https://www.google.com/chrome/privacy/, https://www.microsoft.com/en-us/privacy/privacystatement and https://www.apple.com/legal/privacy/

= WordPress.org (MCP Adapter) =

Only when an administrator clicks Install MCP Adapter on the MCP Server page: WordPress's own plugin installer downloads that plugin from WordPress.org, as when you install any plugin. The same happens when a connected AI app asks to install or update a plugin or theme and an administrator approves it in wp-admin: WordPress's installer asks WordPress.org (api.wordpress.org, downloads.wordpress.org) for it. The AI apps you connect to the MCP Server (for example Claude or ChatGPT) talk to your site directly; Flareo AI sends them nothing on its own.
Terms and privacy: https://wordpress.org/about/privacy/

= Files a connected AI app asks for =

Only when a connected AI app with Edit access uploads media from a web address: the site downloads that one file from the https address the app gives, like "upload from URL" in other tools. Private, local and cloud-metadata addresses are refused. Nothing about your site is sent along beyond a normal download request.

= Your mail server (SMTP) =

Only when you choose "SMTP (built in)" under Human support → Sending email (off by default). Hand-off emails, with the visitor's name, email address and question, go to the mail server you enter, and nowhere else. "Test connection" there connects to it once, only when you click it.

== Privacy ==

Flareo AI stores chats in your database (its own tables, `{prefix}p21_flareo_*`) and deletes them after the retention period in Settings (90 days by default). It records the visitor's name and email only when they send a message to your team. Visitor IP addresses are never stored: rate limits use a hash with a salt that changes every day. The WordPress privacy tools (Tools → Export and Erase Personal Data) include Flareo AI's chats.

The MCP Server keeps a change log of what connected AI apps did (in `{prefix}p21_flareo_changes`, 90 days by default) and each app's access as user meta, with its tokens stored only as hashes.

Uninstalling always removes the saved API keys, the connected AI apps' access, the capabilities and the scheduled jobs. The chats, knowledge entries, change log and settings are removed too when "Delete data on uninstall" is on in Settings. The MCP Adapter plugin stays installed.

== Screenshots ==

1. The AI chatbot answers a visitor and links the pages the answer came from.
2. Settings: choose your AI provider and model, and paste your API key.
3. Knowledge settings: choose the content the chatbot answers from and how it searches.
4. The chat widget in light and dark, in your brand colour.
5. Conversations, daily usage and estimated cost.

== Changelog ==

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

= 1.0.1 =
Fixes and polish: Freemius's standard opt-in screen, italics in answers, a tidier email hand-off form and a quieter error log.

= 1.0.0 =
Flareo becomes Flareo AI, a chatbot. The confetti effects are removed. Stay on 0.5.0 if you need them. Requires WordPress 6.9 and PHP 8.2.
