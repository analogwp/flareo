---
name: Write and publish a post
slug: write-and-publish-a-post
when_to_use: When asked to write, draft, schedule or publish a blog post or page on this site.
---

# Write and publish a post

1. **Check for an existing post first.** Run `flareo/posts-list` with `search` set to the topic. If a close match exists, ask whether to update it instead of creating a new one.
2. **Follow this site's rules.** Use the Rules from get-started (voice, words to avoid, formatting). If a rule conflicts with the request, ask.
3. **Create it as a draft.** Run `flareo/post-create` with `title`, `content` (HTML or block markup) and no `status`, so it's saved as a draft. Use `type: "page"` for a page.
4. **Add categories and tags.** Run `flareo/terms-list` to see what exists, then `flareo/post-terms-set` with `id` and `terms`. Prefer existing terms; don't invent near-duplicates.
5. **Show the user the draft link** from the result, and ask before publishing.
6. **Publish or schedule only when asked.** Run `flareo/post-update` with `id` and `status: "publish"`, or `status: "future"` with `date` to schedule.

Everything here can be undone from the change log. Never publish without the user's go-ahead.
