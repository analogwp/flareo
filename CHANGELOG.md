# Changelog

Flareo AI's history starts here. Flareo 0.5.0 and earlier were a different plugin (confetti effects); their code is in this repository's git history.

## 1.1.1 (2026-12-07)

- Change log times now show correctly in every time zone. The server sent UTC times without a zone (`mysql_to_rfc3339()`), so a browser read them as local time, and "edited again" said "5 hours ago" in IST for a fresh edit. MCP abilities now return post, comment, media and user times as ISO 8601 with `Z`; an unscheduled draft's date is empty (#137).
- The consent screen's checkboxes and links use Warm ink (#137).
- The change log shows a word-level diff with a little context, not the first 280 characters of each side (#137).

## 1.1.0 (2026-12-07)

**Core and modules**
- MCP Server and AI Chatbot are modules that can be turned off in Flareo AI → Settings. A module that's off loads none of its code (D11, #78).
- Its off page uses the plugin's own frame. A failed "Turn on" returns there with a notice instead of a bare error page, and a successful one says "{label} is on." (D37, #132, #133).
- A setup wizard runs after activation (#84).

**Admin**
- A new menu: Connections (MCP Server, API Providers, Change log), Context (Abilities, Skills, Rules), AI Chatbot (Settings, Knowledge, Conversations) and Settings. Old links redirect (D10, D15, D19; #80, #91, #98).
- Each tab owns its heading (D25, #107–#109).
- A shared Select (D16, #102).
- The save bar stays visible (D34, #123, #127).
- Toasts v2 (#117).
- Palette v3 "Warm ink", with no navy left (D29, #113, #115). The chat box uses Warm ink too, and Look gets "Reset to default". Saved 1.0 default colours move to the new ones (D33, #124, #125, #130).

**MCP Server (on the MCP Adapter plugin)**
- Approve each AI app, with Read, Edit or both. Apps act as the connecting user. Every change is logged and most can be undone. Secrets are masked (#82, #85, #97, #99).
- 4 tools reach every Flareo ability:
  - posts and pages;
  - custom fields;
  - users (D31, #122; a site admin can't remove a super admin, #126);
  - media, terms, menus, comments, settings, plugins and themes (#86);
  - WooCommerce products (#93);
  - the chatbot's own abilities (#94).
- Other plugins' abilities, per plugin (#88, #90).
- The SEO abilities and SEO head output are removed (D32, #121).
- One Connect picker with app logos (D26, #112).
- A one-time notice for 1.0.x upgraders (#105).
- A connection check in Site Health and WP-CLI (#85).

**API Providers**
- One provider store for every feature, so 1.0 keys move over (D8, #79, #81, #89).
- Each OpenAI-compatible service is its own provider, and Custom can be added several times (D30, #118, #120).
- Providers are rows with Add provider, keep their last connection test, and show their own marks (D27, D28; #111, #114, #128).

**Skills and Rules (D36, #129, #131)**
- Skills are Markdown how-to guides, with 5 built-in starter skills that turn on or off. Rules are always-on instructions; the rules that are on total up to 6,000 characters.
- Both are listed in MCP get-started and managed through 9 abilities with undo.
- The chatbot can follow the rules and use the skills (both off by default).
- They're removed on uninstall only with "Delete all data".

**Fixes**
- The consent screen reads `REQUEST_METHOD` unslashed and sanitized (#104).
- The Freemius notice no longer covers the top bar (#83).
- The zip ships the Skills and Rules chunk (#134).

**Readme:** the new name "Flareo AI – MCP Server & AI Chatbot with Claude, ChatGPT & other AI Agents", the 1.1 text (D35; #106, #110) and the release-day ChatGPT and Claude lines.

## 1.0.1 (2026-12-06)

- Opt-in: Freemius's standard opt-in screen and text are back; the custom text is removed (owner). The F1 return-link guard, the 7-day pending state, the notices only on Flareo screens and Skip are unchanged. (#74)
- Opt-in hardening: an email-confirmation return must come back for the same email, checked against Freemius with the link's keys (case-insensitive). A failed opt-in clears only Flareo's own Freemius API cache entries. A free product with no plans is handled. Tests use the SDK's real flows. (#71)
- Answers that cite pages end with "Still need help? Email the team" instead of the hand-off card. The card stays for 0 citations and for an explicit request for a person. (#68)
- Answers render `*italic*` as italics; there's still no `innerHTML`. (#69)
- The hand-off form's "Send to the team" button sits in the same side inset as the form card, in popup, inline and fullscreen, mirrored in RTL. CSS only. (#75)
- The table setup runs under a lock (`INSERT IGNORE` into `wp_options`, 60 s TTL), so parallel requests after an update no longer log "table already exists". (#70)
- The xAI links in the readme point to xAI's API terms and data processing addendum. (#72)
- The listing name is now "Flareo AI – AI Chatbot with Claude, ChatGPT & other AI models". The readme is rewritten and External services trimmed, with the full detail in `docs/external-services.md`. The `ai` tag is replaced by `rag`. (#72)

## 1.0.0 (2026-12-05)

**Since 1.0.0-rc.1**
- Freemius opt-in (audit F1): the return link from the opt-in is accepted only with a single-use, 15-minute state that this user's opt-in screen created, plus the SDK's own nonce. A forged or replayed link goes back to the opt-in screen with a notice, and the Freemius SDK never sees it. The guard acts only on requests the SDK installs from.
- Freemius opt-in: a real opt-in now finishes. Its return link kept the opt-in's own address, which the SDK needs since D14.
- Freemius opt-in: if Freemius can't be reached while the opt-in finishes, the admin goes back to the opt-in screen with a notice instead of a PHP fatal error (SDK 2.13.5 issue). No vendor change.
- Knowledge search on large sites (audit N1): above 3,000 sections, short terms match title words (up to 300 rows), merged with the full-text matches. No whole-table scan.
- Team avatars: the image editor is told the image type, so a host whose Imagick can't read JPEG or PNG uses GD instead of failing.
- Wording: "chatbot" is the one product word in admin and visitor copy (was "AI agent", "the agent", "the assistant"). The default bot name "Assistant" stays.
- Tested on PHP 8.2, 8.3 and 8.4 (CI runs unit and integration tests on each).
- Published by AnalogWP: the author, the plugin and author links, the opt-in screen and the security contact (hello@analogwp.com). Code names (`p21_flareo_*`, `P21\Flareo`, `p21-flareo/v1`) are unchanged.
- New look: one chat box theme (light, dark or auto, plus the brand colour) replaces Clean and Bold. The stored theme setting is kept, unused, so a rollback still reads it. New Flareo AI mark for the admin menu, the default bot avatar, the Freemius opt-in and the WordPress.org icon and banners.
- Opt-in screen: it now says that if you opt in, AnalogWP may email you about Flareo AI updates, tips and offers (it said there would be none). The SDK's newsletter switch stays hidden: on a free opt-in, Freemius SDK 2.13.5 doesn't send its value.
- A review ask: after the chatbot's 50th answer, one notice on Flareo AI's own screens, for administrators only, with "Leave a review" (a link to WordPress.org), "Maybe later" (30 days) and "Don't ask again". The choice is saved per user; nothing is sent anywhere.
- readme: Flareo AI is free forever; help is in the WordPress.org support forum.
- The chat tab docks to the screen edge: the side offset default is now 0, and the bottom offset 28 (the design's height). Sites that kept the old default, 24, move to the new one once; other values stay.

## 1.0.0-rc.1 (release candidate, 2026-12-05; never deployed to WordPress.org)

**Flareo becomes Flareo AI**
- The confetti plugin is replaced by an AI chatbot: a chat box that answers visitors from the site's own content and a knowledge base, with links, and hands off to the team by email. The confetti effects, the Flares screen, the `[p21_flareo_flare]` shortcode and the effect settings are removed. Data saved by 0.5.0 stays in the database, unused; uninstalling with "Delete data on uninstall" on removes it too (the flares, their meta and the 0.5.0 options).
- Requires WordPress 6.9 and PHP 8.2 with the sodium extension.

**Names**
- PHP namespace `P21\Flareo`; constants `P21_FLAREO_*` (wp-config constants too, for example `P21_FLAREO_ANTHROPIC_KEY`, `P21_FLAREO_DISABLED`); text domain `flareo`.
- Options, meta, cron hooks, filters and capabilities `p21_flareo_*` (capabilities `p21_flareo_view_logs`, `p21_flareo_reply`); tables `{prefix}p21_flareo_conversations`, `_messages`, `_counters`; knowledge post type `p21_flareo_entry`; schema version option `p21_flareo_schema_version` (0.5.0 used `p21_flareo_db_version` for something else).
- REST namespace `p21-flareo/v1`; admin pages `flareo`, `flareo-knowledge`, `flareo-conversations`; visitor token header `X-Flareo-Token`; widget element `<flareo-chat>`, CSS classes `flareo-*` and custom properties `--flareo-*`.
- The default bot name is "Assistant", so nothing on a visitor's screen names the plugin.

**Removed**
- The Cloudflare IP ranges "Refresh" button: the ranges ship with the plugin and are refreshed for each release; the plugin never downloads them.
- The GitHub updater (WordPress.org guideline 8): Flareo AI updates from WordPress.org only.

**Knowledge index (Stage 1, W1–W3)**
- The docs corpus moves from one option (`p21_flareo_corpus`, loaded whole) to the table `{prefix}p21_flareo_chunks`: one row per section of a source post. The upgrade builds the index in the background and deletes the old corpus options.
- Indexing runs in Action Scheduler (bundled, GPL-3.0): a saved, trashed or (un)published source post is re-indexed on its own; a full rebuild runs 25 posts per step. Nothing is indexed inside a visitor's or an admin's request. WP-CLI: `wp p21-flareo index [--rebuild] [--format=json]`.
- Keyword search uses MySQL FULLTEXT (title ×3, heading ×2, text), replacing BM25 in PHP over the whole corpus; BM25 stays as the fallback on servers without InnoDB FULLTEXT.
- Hybrid search: with an embedding provider (OpenAI, Google, or an OpenAI-compatible profile), sections are embedded at 512 dimensions and searched by meaning as well as keywords, merged with reciprocal rank fusion. Vectors are scanned in batches of 500 with a running top 50, so memory stays flat; above 3,000 sections, the FULLTEXT top 300 is reranked. Anthropic has no embeddings API: Anthropic-only sites use whole-content or keyword search, and the status says so. Settings → Embeddings can be set to None.
- Whole-content mode ("send everything when it fits") now reads from the index.
- Citations: every doc and knowledge entry in the prompt has a number; the model cites with `[n]`. The stream sends a `sources` event (up to 8 found pages) before the text, and `done` lists what was cited.
- Usage is also rolled up per day and model in `{prefix}p21_flareo_usage` (kept when logs are purged).

**Added**
- Freemius (opt-in usage data, skippable; nothing is sent before the admin opts in), listed in readme.txt "External services". The opt-in screen says what is shared, that site content, AI keys and visitors' chats never are, and that there are no offers or marketing email.
- The Flareo AI brand: menu icon, default bot icon and avatar, WordPress.org icon and banners.
- SECURITY.md: report privately to hello@analogwp.com.
