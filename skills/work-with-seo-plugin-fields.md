---
name: Work with SEO plugin fields
slug: work-with-seo-plugin-fields
when_to_use: When asked to read or change a post's SEO title, meta description or focus keyword.
---

# Work with SEO plugin fields

Flareo AI has no SEO abilities of its own. Use the SEO plugin's.

1. **Find the SEO plugin's abilities.** Run `discover-abilities` with `search: "seo"` (or the plugin's name). Yoast SEO, Rank Math and All in One SEO add their own abilities in recent versions, when Other plugins' abilities is on in Flareo AI → Context → Abilities.
2. **Use them when they exist.** Read each ability's input with `get-ability-info`, then run it with `execute-ability`. Flareo AI can't undo another plugin's changes, so tell the user before you change anything.
3. **If there's no such ability,** read the post's custom fields with `flareo/post-meta-list` to see which SEO fields it stores, then change them with `flareo/post-meta-update`. WordPress decides which keys you may change. If a key is refused, say so; don't look for another way in.
4. **Keep within limits:** a title of about 60 characters and a meta description of about 155, written for people, with the focus keyword used naturally.
