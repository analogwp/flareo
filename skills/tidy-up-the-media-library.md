---
name: Tidy up the media library
slug: tidy-up-the-media-library
when_to_use: When asked to fix alt text, titles or captions on images, or to clean up the media library.
---

# Tidy up the media library

1. **List what's there.** Run `flareo/media-list`, filtered by `type` (e.g. `image`) or `search`. It shows each item's title, URL and alt text.
2. **Fix missing alt text.** For each image with empty alt text, run `flareo/media-get` to see where it's attached, then write a short, literal description of the image (not keywords). Save it with `flareo/media-update` (`id`, `alt`). Titles, captions and descriptions use the same ability.
3. **Ask before deleting anything.** `flareo/media-delete` removes the file for good and can't be undone. "Not attached to a post" doesn't mean unused: an image can still appear in content, menus or widgets. Search for its URL with `flareo/posts-list` first, list the candidates for the user, and delete only the ones they confirm.
4. **Report** what you changed. Alt text, title, caption and description changes can be undone from the change log.
