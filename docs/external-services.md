# Flareo AI: external services in full

This page has the full detail behind the short "External services" section of the plugin's readme on WordPress.org. Flareo AI connects to the services below only for the features described. It never sends a visitor's name or email address to any of them, except that hand-off emails go through the mail server you set (see "Your mail server").

Until you connect an AI provider (or one is already connected in Settings → Connectors) and choose what the bot answers from, add team members without a picture, turn on Spam protection or SMTP, or opt in to usage data, it sends nothing anywhere. "Test connection" and "Refresh models" in Settings each send one request to the provider, only when you click them.

## Anthropic

Used when Anthropic is the AI provider chosen in Settings. When a visitor asks a question, the site sends to <https://api.anthropic.com:> the question and the recent turns of that chat, the instructions, the matching excerpts of your chosen content (or all of it, when it is small enough), all of your Active knowledge entries (with every question), your site's name and address, the page the visitor is on, and today's date. When your content is rebuilt and is close to the size limit, the site also sends it to Anthropic's free token-counting endpoint to measure it. Your API key authenticates the requests. Anthropic has no embeddings service, so with Anthropic alone search is by keywords.
Terms: <https://www.anthropic.com/legal/commercial-terms>
Privacy: <https://www.anthropic.com/legal/privacy>

## OpenAI

Used when OpenAI is the AI provider chosen in Settings. When a visitor asks a question, the site sends the same information as above to <https://api.openai.com>.
Search embeddings: when OpenAI is the chat provider (or chosen under "Embeddings" in Settings) and your content is larger than the context budget, the site sends each section of your chosen content (its page title, heading and text) to OpenAI's embeddings endpoint once, and again when that section changes, in the background; with every question it also sends the question (and the visitor's previous question) to turn it into a search vector. Choose "None" under Embeddings to search by keywords only and send nothing for search.
Terms: <https://openai.com/policies/business-terms>
Privacy: <https://openai.com/policies/privacy-policy>

## Google Gemini API

Used when Google is the AI provider chosen in Settings: with every question, the site sends the same information as above to <https://generativelanguage.googleapis.com>. Also used for search embeddings when Google is the chat provider or is chosen under "Embeddings": the sections of your chosen content and, with every question, the question, as described for OpenAI above. Your Google API key authenticates the requests; it is sent in a request header, never in the address.
Terms: <https://developers.google.com/terms> and <https://ai.google.dev/gemini-api/terms>
Privacy: <https://policies.google.com/privacy>

## OpenAI-compatible services

Used when "OpenAI-compatible" is the AI provider chosen in Settings. The site sends the same information as above to the address you enter there, and nowhere else. The presets fill in these addresses: OpenRouter (https://openrouter.ai/api/v1, terms <https://openrouter.ai/terms>, privacy <https://openrouter.ai/privacy>), Mistral (https://api.mistral.ai/v1, terms <https://legal.mistral.ai/terms>, privacy <https://legal.mistral.ai/terms/privacy-policy>), xAI (https://api.x.ai/v1, terms <https://spacexsi.com/legal/terms-of-service-enterprise>, privacy (data processing addendum) <https://spacexsi.com/legal/data-processing-addendum>) and Perplexity (https://api.perplexity.ai, terms <https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service>, privacy <https://www.perplexity.ai/hub/legal/privacy-policy>). For Azure OpenAI, it is your own Azure resource (privacy: <https://www.microsoft.com/en-us/privacy/privacystatement>). For Ollama and LM Studio, it is a server on the machine that runs your site, so nothing leaves it. If you also choose this service under "Embeddings", the sections of your content and the questions go to the same address for search. "Refresh models" in Settings asks the service for its model list, only when you click it.

## WordPress Connectors

Not an outside service. On WordPress 7.0 and later, if you have saved an AI provider's key in Settings → Connectors and have not entered one in Flareo AI, Flareo AI uses that key when it calls the provider. It reads the key where WordPress keeps it, each time, and never copies it.

## Cloudflare Turnstile

Turnstile is used only when you turn on Spam protection (off by default): the visitor's browser loads Cloudflare's Turnstile script from challenges.cloudflare.com when the contact form (or a check) needs it, and the site sends the resulting token, your Turnstile secret key and the visitor's IP address to Cloudflare's siteverify service to check it. "Test keys" in Settings sends your secret key with a dummy token. Note for plugin reviewers: Plugin Check reports the siteverify address as offloaded content; it is Cloudflare's server-side token check, called only when Spam protection is on, not a hosted file. Cloudflare's IP ranges (used to read the visitor's IP behind Cloudflare) ship with the plugin; it never downloads them.
Terms: <https://www.cloudflare.com/website-terms/>
Privacy: <https://www.cloudflare.com/privacypolicy/> and, for Turnstile, <https://www.cloudflare.com/turnstile-privacy-policy/>

## Freemius

Freemius (https://freemius.com) handles the optional usage data. After activation, an opt-in screen asks the admin to share it; the admin can skip it. Only after the admin opts in, the site sends to Freemius: the site's address and title, WordPress, PHP and plugin versions, the site language, the admin's name and email address, the plugin's activation, deactivation and uninstall events (with the reason, if the admin gives one) and, unless the admin unticks it on the opt-in screen, the list of installed plugins and themes (names, versions, active or not). Freemius also lets AnalogWP email admins who opted in about Flareo AI updates, tips and offers. Nothing is sent before the opt-in or after you skip it. You can opt out at any time from the Plugins screen.
Terms: <https://freemius.com/terms/>
Privacy: <https://freemius.com/privacy/>

## Gravatar

When you add team members to the chat box and a member has not chosen a picture, the site asks Gravatar for that member's avatar (WordPress sends a hash of the member's email address) and keeps a local copy, which is what visitors see. Visitors' browsers never contact Gravatar. Turn off team avatars in Settings to skip this.
Terms: <https://automattic.com/tos/>
Privacy: <https://automattic.com/privacy/>

## Speech recognition (the visitor's browser)

Used when Voice input is on (Settings → Chatbot → Voice input; on by default) and the visitor's browser supports it (Chrome, Edge and Safari, not Firefox). When a visitor taps the microphone in the AI chat, the browser itself turns their speech into text with the Web Speech API. Depending on the browser, the audio is processed on the device or sent to the browser maker's speech service (Google for Chrome, Microsoft for Edge, Apple for Safari). Flareo AI and your site never receive the audio; only the text the visitor chooses to send reaches your AI provider, like typed text. Turn Voice input off to remove the microphone.
Privacy: <https://www.google.com/chrome/privacy/>, <https://www.microsoft.com/en-us/privacy/privacystatement> and <https://www.apple.com/legal/privacy/>

## Your mail server (SMTP)

Used only when you choose "SMTP (built in)" under Settings → Human support → Sending email (the default is "WordPress mail", as your site is set up). Hand-off emails, which contain the visitor's name, email address and question, then go to the mail server you enter, and nowhere else. "Test connection" there connects to that server once (address lookup, connection, encryption and login), only when you click it. Your SMTP password is stored encrypted and is never sent anywhere else.
