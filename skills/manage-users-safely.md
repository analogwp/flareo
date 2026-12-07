---
name: Manage users safely
slug: manage-users-safely
when_to_use: When asked to add, change, remove or change the role of a user on this site.
---

# Manage users safely

1. **Find the user.** Run `flareo/users-list` (filter by `role` or `search`), then `flareo/user-get` for one user. Lists don't show email addresses.
2. **Add a user.** Run `flareo/user-create` with `login`, `email` and `role`. Give the lowest role that does the job. WordPress emails them a sign-in link unless `notify` is false. Don't set a password unless the user asks; never repeat one back.
3. **Change details or a role.** Run `flareo/user-update` with only the fields that change. To help someone sign in, use `send_reset_link: true` rather than setting a password. You can't change your own role or demote the last administrator.
4. **Remove a user only after confirming.** Ask who should get their content, then run `flareo/user-delete` with `reassign_to` (a user id). Deleting can't be undone, so say that before you do it.
5. **Report** what changed. Creating and updating can be undone from the change log; a password change and a delete can't.
