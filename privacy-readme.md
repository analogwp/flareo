# Flareo AI: privacy, data and external services

This page has the full privacy and data details for Flareo AI 1.1. The plugin's readme on WordPress.org keeps only a short summary and links here. It covers what the plugin stores on your site, how long it keeps it, how keys are protected, what uninstalling removes, and every outside service it can contact.

Flareo AI sends nothing to AnalogWP. It has no server of its own.

## Contents

- [What stays on your site](#what-stays-on-your-site)
- [MCP Server and the change log](#mcp-server-and-the-change-log)
- [Keys and secrets](#keys-and-secrets)
- [Export and erase](#export-and-erase)
- [Uninstalling](#uninstalling)
- [Your privacy policy (GDPR and similar laws)](#your-privacy-policy-gdpr-and-similar-laws)
- [External services in full](#external-services-in-full)

## What stays on your site

- **Chats:** Flareo AI stores chatbot conversations in your WordPress database, in its own tables (`{prefix}p21_flareo_*`). It deletes them after the period you set in "Keep chats for" in Flareo AI → AI Chatbot → Settings → Chat box (90 days by default).
- **Visitor details:** a visitor's name and email are recorded only when they send a message to your team from the chat.
- **IP addresses:** visitor IP addresses are never stored. Rate limits use a hash of the IP address with a salt that changes every day.
- **Knowledge:** knowledge entries and the search index are stored on your site.
- **Skills and rules:** they're stored on your site. Rules that are on, and the names and "when to use" lines of skills that are on, are sent to every connected AI app when it starts; a full skill is sent when the app loads it. They go to the chatbot's AI provider only if you turn on "Follow Rules" or "Use Skills" in the chatbot's settings (both off by default). Deleting a skill or rule in Flareo AI → Context is permanent. When an AI app deletes one, the change log keeps it so an administrator can undo that. Uninstalling removes them only when "Delete all Flareo AI data when the plugin is deleted" is on.

## MCP Server and the change log

- **Connected apps:** the list of connected AI apps and their access (Read, Edit or both) is stored on your site. Tokens are stored hashed. An app's access token lasts 1 hour and its refresh token 30 days. Revoke any app in Flareo AI → Connections → MCP Server or in the user's profile.
- **What an AI app reads:** whatever an AI app you approved reads or changes on your site goes to that app's company (for example Anthropic or OpenAI), under your account and its terms.
- **Chatbot conversations over MCP:** when an administrator's AI app reads chatbot conversations, the visitor's messages in them go to that AI app's provider. Lists of conversations mask email addresses, and each full conversation that's read is logged in the change log.
- **Change log:** every change an AI app makes is logged on your site with what it looked like before and after, so most changes can be undone.
  - Secrets are masked: passwords, API keys, tokens, salts and similar values, and custom fields whose key looks secret. Masked values are never logged.
  - The log is kept for 90 days by default. Administrators can choose 30, 90 or 365 days in Flareo AI → Connections → MCP Server. It also keeps at most the newest 10,000 changes.
- **User accounts in the change log:** when an AI app creates or updates a user, the change log keeps that user's earlier details, including their email address, so the change can be undone. It's kept for the change-log period above.

## Keys and secrets

- **Encryption:** API keys and the SMTP password are stored encrypted (libsodium) and are never sent to the browser or shown again.
- **wp-config.php:** a key defined there wins over a saved one and isn't stored by Flareo AI. The screen shows the constant's name for each provider.
- **WordPress Connectors:** on WordPress 7.0 and later, a key saved in Settings → Connectors is read where WordPress keeps it, each time, and never copied.
- **Host pinning:** each key is sent only to its own provider's address. A Custom provider's key is sent only to the base URL saved with it. Saving a new base URL removes the saved key.

## Export and erase

The WordPress privacy tools (Tools → Export Personal Data and Tools → Erase Personal Data) include:
- Flareo AI's chats;
- user details kept in the MCP change log. Erasing anonymises them.

## Uninstalling

- **Always removed:** the saved API keys, the connected AI apps with their access and tokens, the capabilities and the scheduled jobs.
- **Removed only when you choose:** everything else, for every feature (chats, knowledge, the change log, skills and rules), when "Delete all Flareo AI data when the plugin is deleted" is on in Flareo AI → Settings (Plugin data). Deactivating keeps everything.
- **Never removed:** MCP Adapter, because other plugins may use it. Its own default server turns back on for logged-in users once Flareo AI is gone, so deactivate MCP Adapter too if nothing else uses it.

## Your privacy policy (GDPR and similar laws)

Compliance depends on how you run your site, but Flareo AI gives you the tools:
- conversations stay in your own database;
- visitor IP addresses are never stored;
- old chats are deleted after the period you set;
- the WordPress export and erase tools include Flareo AI's data.

Flareo AI also suggests privacy policy text in Settings → Privacy. Visitors' questions go to the AI provider you choose, and anything your AI app reads over MCP goes to that app's company, so name them in your privacy policy.

## External services in full

Flareo AI connects to the services below only for the features described. It never sends a visitor's name or email address to any of them. The one exception is hand-off emails, which go through the mail server you set (see "Your mail server").

Until you do one of the following, the site sends nothing anywhere:
- connect an AI provider (or have one connected in Settings → Connectors) and choose what the bot answers from;
- add team members without a picture;
- turn on Spam protection or SMTP;
- opt in to usage data;
- click Install MCP Adapter;
- let a connected AI app install a plugin or add an image from a web address.

"Test connection" and "Refresh models" in Flareo AI → Connections → API Providers each send one request to the provider, only when you click them.

**What a chat request contains:**
- the visitor's question and the recent turns of that chat;
- the bot's instructions;
- the matching parts of your chosen content (or all of it, when it's small enough);
- all of your Active knowledge entries;
- your site's name and address;
- the page the visitor is on;
- today's date.

### Your AI app (MCP Server)

What an AI app you approved reads or changes on your site goes to that app's company (for example Anthropic or OpenAI), under your account and its terms. Flareo AI has no server in between.

### WordPress.org

- When you click Install MCP Adapter, WordPress's own installer downloads that plugin from wordpress.org.
- When a connected AI app installs or updates a plugin or theme, WordPress downloads it from wordpress.org.

Terms and privacy: <https://wordpress.org/about/privacy/>

### Web addresses your AI app names

Only when a connected AI app adds an image from a web address: your site downloads that file from it. Private and local addresses are blocked.

### Anthropic

Used when Anthropic is the provider a feature uses.
- **Chat:** with each question, the site sends the chat request above to <https://api.anthropic.com>.
- **Token counting:** when your content is rebuilt and is close to the size limit, the site also sends it to Anthropic's free token-counting endpoint to measure it.
- **Search:** Anthropic has no embeddings service, so with Anthropic alone, search is by keywords.

Terms: <https://www.anthropic.com/legal/commercial-terms>
Privacy: <https://www.anthropic.com/legal/privacy>

### OpenAI

Used when OpenAI is the provider a feature uses.
- **Chat:** the site sends the chat request above to <https://api.openai.com>.
- **Search embeddings:** used when OpenAI is chosen for the search index and your content is larger than the context budget.
  - In the background, the site sends each section of your chosen content (its page title, heading and text) to OpenAI's embeddings endpoint once, and again when that section changes.
  - With every question, it also sends the question (and the visitor's previous question) to turn it into a search vector.
  - To search by keywords only and send nothing for search, choose "None (keyword search)" under "Embeddings" in Flareo AI → AI Chatbot → Settings → Chatbot.

Terms: <https://openai.com/policies/business-terms>
Privacy: <https://openai.com/policies/privacy-policy>

### Google Gemini API

Used when Google is the provider a feature uses.
- **Chat:** with every question, the site sends the chat request above to <https://generativelanguage.googleapis.com>.
- **Search embeddings:** when Google is chosen for the search index, the site sends the sections of your content and each question, as described for OpenAI.
- **Your key:** it's sent in a request header, never in the address.

Terms: <https://developers.google.com/terms> and <https://ai.google.dev/gemini-api/terms>
Privacy: <https://policies.google.com/privacy>

### OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, Ollama, LM Studio and Custom providers

Each of these is its own provider. When a feature uses one, the site sends the chat request above only to that provider's address. Embeddings go there too when you choose that provider for the search index; xAI, Perplexity and Azure OpenAI aren't offered for the search index in 1.1. "Refresh models" asks the provider for its model list, only when you click it.

- **OpenRouter** (https://openrouter.ai/api/v1): terms <https://openrouter.ai/terms>, privacy <https://openrouter.ai/privacy>
- **Mistral** (https://api.mistral.ai/v1): terms <https://legal.mistral.ai/terms>, privacy <https://legal.mistral.ai/terms/privacy-policy>
- **xAI** (https://api.x.ai/v1): terms <https://spacexsi.com/legal/terms-of-service-enterprise>, privacy (data processing addendum) <https://spacexsi.com/legal/data-processing-addendum>
- **Perplexity** (https://api.perplexity.ai): terms <https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service>, privacy <https://www.perplexity.ai/hub/legal/privacy-policy>
- **Azure OpenAI:** your own Azure resource. Privacy: <https://www.microsoft.com/en-us/privacy/privacystatement>
- **Ollama and LM Studio:** a server on the machine that runs your site, so nothing leaves it.
- **Custom (OpenAI-compatible):** only the base URL you enter for that provider.

### WordPress Connectors

Not an outside service. On WordPress 7.0 and later, if you have saved an AI provider's key in Settings → Connectors and haven't entered one in Flareo AI, Flareo AI uses that key when it calls the provider. It reads the key where WordPress keeps it, each time, and never copies it.

### Cloudflare Turnstile

Used only when you turn on Spam protection in Flareo AI → AI Chatbot → Settings → Human support (off by default).
- The visitor's browser loads Cloudflare's Turnstile script from challenges.cloudflare.com when the contact form (or a check) needs it.
- The site sends the resulting token, your Turnstile secret key and the visitor's IP address to Cloudflare's siteverify service to check it.
- "Test keys" sends your secret key with a test token.
- Cloudflare's IP ranges (used to read the visitor's IP behind Cloudflare) ship with the plugin; it never downloads them.

Note for plugin reviewers: Plugin Check reports the siteverify address as offloaded content. It's Cloudflare's server-side token check, called only when Spam protection is on, not a hosted file.

Terms: <https://www.cloudflare.com/website-terms/>
Privacy: <https://www.cloudflare.com/privacypolicy/> and, for Turnstile, <https://www.cloudflare.com/turnstile-privacy-policy/>

### Freemius

Freemius (https://freemius.com) handles the optional usage data. After activation, an opt-in screen asks the admin to share it, and the admin can skip it. Nothing is sent before the opt-in or after you skip it.

Only after the admin opts in, the site sends Freemius:
- the site's address and title;
- the WordPress, PHP and plugin versions;
- the site language;
- the admin's name and email address;
- the plugin's activation, deactivation and uninstall events (with the reason, if the admin gives one);
- unless the admin unticks it on the opt-in screen, the list of installed plugins and themes (names, versions, active or not).

Nothing about MCP use is sent. Freemius also lets AnalogWP email admins who opted in about Flareo AI updates, tips and offers. You can opt out at any time from the Plugins screen.

Terms: <https://freemius.com/terms/>
Privacy: <https://freemius.com/privacy/>

### Gravatar

Used when you add team members to the chat box and a member hasn't chosen a picture. The site asks Gravatar for that member's avatar (WordPress sends a hash of the member's email address) and keeps a local copy, which is what visitors see. Visitors' browsers never contact Gravatar. Turn off "Show team avatars" in Flareo AI → AI Chatbot → Settings → Human support to skip this.

Terms: <https://automattic.com/tos/>
Privacy: <https://automattic.com/privacy/>

### Speech recognition (the visitor's browser)

Used when "Voice input (dictation)" is on in Flareo AI → AI Chatbot → Settings → Chatbot (on by default) and the visitor's browser supports it (Chrome, Edge and Safari, not Firefox).
- When a visitor taps the microphone, the browser itself turns their speech into text with the Web Speech API.
- Depending on the browser, the audio is processed on the device or sent to the browser maker's speech service: Google for Chrome, Microsoft for Edge, Apple for Safari.
- Flareo AI and your site never receive the audio. Only the text the visitor chooses to send reaches your AI provider, like typed text.
- Turn Voice input off to remove the microphone.

Privacy: <https://www.google.com/chrome/privacy/>, <https://www.microsoft.com/en-us/privacy/privacystatement> and <https://www.apple.com/legal/privacy/>

### Your mail server (SMTP)

Used only when you choose "SMTP (built in)" under Flareo AI → AI Chatbot → Settings → Human support → Sending email. The default is "WordPress mail", as your site is set up.
- Hand-off emails, which contain the visitor's name, email address and question, go to the mail server you enter, and nowhere else.
- "Test connection" there connects to that server once (address lookup, connection, encryption and login), only when you click it.
- Your SMTP password is stored encrypted and is never sent anywhere else.
