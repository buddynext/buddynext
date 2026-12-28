# REST: Members and Profiles

This page documents the largest REST surface in BuddyNext: the self-service `/me/*` routes, the per-user `/users/{id}/*` routes, profile-field and profile-group administration, member types, profile-slug checks, and the member directory. The `/me/*` and `/users/{id}/*` groups together account for roughly 63 routes under `buddynext/v1`. This page covers everything except the social-graph relationship routes (follow, connect, block, mute) that happen to live on the same `/me/*` and `/users/{id}/*` paths - those are documented on the REST: Social Graph page. Read the REST Contract page first; everything here assumes its namespace, nonce auth, envelope, and pagination rules.

![A member profile driven by the /me/* and /users/{id}/* profile REST routes documented here](../images/member-profile.webp)

![The member directory served by the directory REST route on this page](../images/member-directory.webp)

## Overview / Contract

All routes register under `buddynext/v1`. Authentication, the success/error envelope, and cursor pagination follow the REST Contract page without exception:

| Rule | Value |
|---|---|
| Namespace | `buddynext/v1` |
| Auth | `X-WP-Nonce` header (cookie session) or Application Password (external) |
| Self routes | `/me/*` - operate on the authenticated caller; require login |
| Target routes | `/users/{id}/*` - act on a specific user; public reads or admin writes |
| Error body | `{ "code": "...", "message": "...", "data": { "status": N } }` |
| `per_page` max | 50 on the member directory and most collection reads; `/me/blocked`, `/me/muted` and `/me/restricted` allow 100 (see [the REST contract](14-rest-contract.md#ceilings)) |

Permission callbacks fall into a few classes used throughout this surface:

| Callback | Meaning |
|---|---|
| `__return_true` | Public read; visibility is still enforced per row by the service layer |
| `require_auth` | Caller must be logged in (own `/me/*` data) |
| `require_admin` | Site admin (`manage_options`) |
| `require_moderator` | Anyone holding a moderation ability: a site admin, a community moderator, or a member granted one (see REST: Moderation and Trust) |
| `require_edit_any_profile` | Resolves `buddynext-profile/edit-any` through the role map |
| `can_set_user_type` | Self-assignable types, or admin for any user |

> **A member's name is never an email address.** `name` and `display_name` on every member payload (profile, directory, search, mentions, feed authors) are a real name or the member's handle, never an email address, and an email address never finds a member in search. New accounts get their first and last name, or their handle, at registration. The 1.3.1 upgrade step replaces address-shaped names already stored; `wp buddynext handles repair --email-shaped --yes` re-runs the handle half for members imported later.

> **Note:** Public-read routes (`__return_true`) do not return everything to everyone. The Profile, Directory, and Member-Type services apply per-viewer privacy gates (profile visibility, directory opt-out, blocked/restricted relationships) before a row is serialized.

## /me/* - the self-service surface

Every route below operates on `get_current_user_id()` and requires a logged-in caller. The user ID is never in the path.

### Profile, avatar, and cover

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/me/profile` | require_auth | Read the caller's own profile (all groups, fields with their `max_length` (0 = no limit), completion score) |
| PUT | `/me/profile` | require_auth | Update the caller's profile fields, display name, privacy, and notification prefs |
| GET | `/me/profile-slug` | require_auth | Read the caller's current profile slug |
| PUT | `/me/profile-slug` | require_auth | Change the caller's profile slug (`slug`, sanitized via `sanitize_title`) |
| POST | `/me/avatar` | require_auth | Upload the caller's avatar |
| DELETE | `/me/avatar` | require_auth | Remove the caller's avatar (revert to default) |
| POST | `/me/cover` | require_auth | Upload the caller's cover image |
| DELETE | `/me/cover` | require_auth | Remove the caller's cover image |
| POST | `/me/cover/position` | require_auth | Reframe the cover already set (`focal_x`, `focal_y` 0 to 100, `focal_zoom` 1 to 3); 409 when there is no cover, 422 for an invalid position. No picture is sent. |
| POST | `/users/{id}/cover/position` | require_edit_any_profile | The same for another member's cover. |

### Drafts, bookmarks, and shares

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/me/drafts` | require_auth | Read the caller's composer draft, one per place, shared by the web composer and the app. `space_id` names the place (0 = their own feed); without it, the draft saved last (`payload` with content, privacy, spaceId, savedAt, linkUrl, pollOptions, contentWarning, contentWarningType; empty object when none) |
| POST | `/me/drafts` | require_auth | Save the caller's composer draft (`{payload}`); replaces the draft for that `spaceId` only. The 50 most recent places are kept. An unknown contentWarningType drops the warning |
| DELETE | `/me/drafts` | require_auth | Clear the caller's composer draft for `space_id` (0 = their own feed); without it, the draft saved last |
| GET | `/me/bookmarks` | require_auth | List the caller's bookmarked posts (gated by the `bookmarks` feature flag, `buddynext_feature_enabled( 'bookmarks' )`) |
| GET | `/me/shares` | require_auth | List posts the caller has shared |

### Blocked, muted, and restricted lists

These are read-only list views of the caller's own social-graph state. The write actions that populate them (`POST /users/{id}/block`, `/mute`, `/restrict`) are on the Social Graph page.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/me/blocked` | require_auth | List users the caller has blocked. Accepts `page`, `per_page` (default 50) and `expand=members` (the default) |
| GET | `/me/muted` | require_auth | List users the caller has muted |
| GET | `/me/restricted` | require_auth | List users the caller has restricted |

### Onboarding and presence

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/me/onboarding` | require_auth | Read the caller's onboarding wizard state: `complete`, `step`, `total`, `steps` (this member's steps in order; Spaces and Follows are left out when there is nothing to suggest) and `profile_fields` (`display_name`, `username`: which step-1 fields to ask, false when sign-up already collected it) |
| POST | `/me/onboarding/step` | require_auth | Persist progress for one onboarding step. On step 1 a non-empty `data.slug` is the member's chosen handle: it is saved with the step, and a reserved or taken handle returns 409 (`handle_reserved` / `handle_taken`) with nothing saved (1.3.0) |
| POST | `/me/onboarding/skip` | require_auth | Skip the onboarding wizard |
| POST | `/me/onboarding/complete` | require_auth | Mark onboarding complete (fires `buddynext_onboarding_completed`). Optional body carries the wizard's answers: `display_name`, `bio`, `slug`, `channels`, `spaces`, `user_ids`, `interests`. |
| GET | `/me/interests` | require_auth | Read the caller's picked interest categories as `{ interests: [ { id, name }, ... ] }` (deleted categories drop out) |
| POST | `/me/interests` | require_auth | Persist the caller's interest categories. Body: `interests` (array of category IDs). Returns `{ saved: true, interests: [...] }` |
| POST | `/me/presence/heartbeat` | require_auth | Record that the caller is active (stored in the indexed `bn_presence` table; written at most once a minute per member). The browser calls it after client-side navigation and when a tab becomes visible, at most once every four minutes per tab. Returns `{ online, written, window }`, where `window` is the online window in seconds (default 600, filter `buddynext_presence_online_window`) |

> **`/me/interests` writes through the profile store, not user meta.** The picks land in the system `interests` profile field (a `category_multiselect`, one `bn_profile_values` row per pick) - `POST /me/interests` is a thin alias over the canonical profile-save path, so a pick made here is the same value `PUT /me/profile` would write.

### Social login providers

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/me/social` | is_user_logged_in | The caller's sign-in accounts as Settings lists them: one row per provider that is linked or ready to connect, each `{ id, label, icon, linked, only_credential, connect_url }`. `only_credential` is true when unlinking would leave no way to sign in, in which case the unlink is refused. |
| DELETE | `/me/social/{provider}` | is_user_logged_in | Unlink a connected social-login provider; `{provider}` matches `[a-z0-9_-]+` |

### Notification and space-notification preferences

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/me/notifications` | require_auth | List the caller's in-app notifications |
| GET | `/me/notifications/unread-count` | require_auth | Unread notification count |
| PUT | `/me/notifications/read-all` | require_auth | Mark every notification read |
| PUT | `/me/notifications/{id}/read` | require_auth | Mark one notification read |
| DELETE | `/me/notifications/{id}` | require_auth | Delete one notification |
| GET | `/me/notification-prefs` | require_auth | Read per-type notification preferences |
| GET | `/me/notification-channels` | require_auth | Read per-channel delivery preferences (in-app, email, push) |
| GET | `/me/space-notification-prefs` | require_auth | Read per-space notification overrides |

> **Note:** The three preference surfaces are read here; the matching writes (`PUT /me/notification-prefs`, `PUT /me/notification-channels`, `POST /me/space-notification-prefs`) and the remaining notification routes (`seen`, `unread`, `this-week`) are documented on the REST: Notifications page. See the Notifications schema page for the underlying `bn_notification_prefs` storage.

### Account: 2FA, password, email, and sessions

Two-factor lives under `/account/2fa/*`; password, email, and session controls live under `/auth/*`. Both groups require a logged-in caller.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/account/2fa` | login | Read the caller's 2FA status |
| POST | `/account/2fa/setup` | login | Begin TOTP setup (returns secret/QR provisioning data) |
| POST | `/account/2fa/confirm` | login | Confirm setup with a verification code |
| POST | `/account/2fa/disable` | login | Disable 2FA on the account |
| POST | `/account/2fa/backup` | login | Regenerate backup codes |
| POST | `/auth/change-password` | require_auth | Change password (`current_password`, `new_password`) |
| POST | `/auth/change-email` | require_auth | Change account email (`email`) |
| POST | `/auth/sign-out-everywhere` | require_auth | Destroy all of the caller's other sessions |

> **Note:** `/auth/2fa` and `/auth/2fa/email-code` (under the auth namespace, permission `__return_true`, gated by `users_can_register`) are part of the login challenge flow, not account management. They are documented on the REST: Auth page.

### Appeals and self-service privacy

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/me/appeals` | require_auth | Submit an appeal against a moderation action (fires `buddynext_appeal_submitted`) |
| GET | `/me/data-export` | require_auth | Download the caller's own data (gated by `buddynext_allow_data_export`, per-user cooldown) |
| POST | `/account/delete` | require_auth | Ask to delete the caller's account. Body `password` (checked after a per-member limit of 5 tries an hour): `200 {status: scheduled}` pauses the account and queues the deletion after the wait (filter `buddynext_account_delete_wait`, default 7 days). Body `method: email`: `200 {status: pending}` and WordPress emails its confirmation link; opening it starts the wait. Errors: `403 buddynext_bad_password`, `429 buddynext_rate_limited`, `403` when deletion is turned off or for administrators. Since 1.3.6. |
| GET | `/account/delete` | require_auth | Where the caller's deletion stands: `status` (`active`, `pending`, `scheduled`), `scheduled_for`, `can_cancel`, `message`. Since 1.3.6. |
| POST | `/account/delete/cancel` | require_auth | Cancel the deletion: the account is unpaused and the member gets an email. Since 1.3.6. |
| DELETE | `/me/account` | require_auth | Deprecated alias of `POST /account/delete` with a password (`400 password_required` without one). It no longer deletes at once. |
| POST | `/me/account/erasure-request` | require_auth | Deprecated alias of `POST /account/delete` with `method: email`. |

## /users/{id}/* - routes that target a specific user

`{id}` matches `[\d]+`. Reads here are public (privacy-gated per row); writes are administrative.

### Profile view and admin media

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/users/{id}/profile` | public | View a user's profile (privacy-gated for the current viewer). `handle` is the member's public handle, the one in `profile_url` |
| PUT | `/users/{id}/profile` | require_edit_any_profile | Admin edit of another user's profile fields |
| POST | `/users/{id}/avatar` | require_edit_any_profile | Admin upload of a user's avatar |
| DELETE | `/users/{id}/avatar` | require_edit_any_profile | Admin removal of a user's avatar |
| POST | `/users/{id}/cover` | require_edit_any_profile | Admin upload of a user's cover image |
| DELETE | `/users/{id}/cover` | require_edit_any_profile | Admin removal of a user's cover image |
| GET | `/users/{id}/spaces` | public | The spaces a member belongs to (the profile "Member of" card), as `{ id, name, slug, type, role, viewer_role, url, parent }` rows. `role` is the listed member's, `viewer_role` your own (null when you are not an active member). Query: `per_page` (default 5, max 50), `status` (`member`, default, `bannable` or `banned`). Secret spaces appear only when the viewer is in them too; `404 user_not_found` when the viewer cannot see the profile. `status=bannable` lists every active, unarchived space the member can be banned from (any visibility, never one they own); `status=banned` lists the space bans the viewer may lift (`role` is `banned`; never a ban placed by someone above the viewer). Both are for site moderators only and ignore profile privacy and blocks: `401` logged out, `403` for anyone who could not ban this member. |
| GET | `/users/{id}/feed` | public | A user's own post timeline (gated by `buddynext_public_explore`) |
| GET | `/users/{id}/likes` | public* | Posts the member reacted to (profile Likes tab), keyset `cursor` paging. See the feed reference. |
| GET | `/users/{id}/replies` | public* | The member's replies with the post each answers (profile Replies tab), keyset `cursor` paging. See the feed reference. |

### Companion-gated member routes

Registered by `JetonomyBridge` and present **only when the Jetonomy companion is active**. Note the `/members/` prefix (not `/users/`) - this route mirrors the SSR profile Discussions tab so the native app renders the same panel.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/members/{id}/portfolio` | public | A member's Portfolio panels, the same data the Portfolio profile tab shows: `{ member_id, is_owner, panels: [ { key, label, icon, count, items, cta, owner_cta }, ... ] }`. Gated by profile visibility (a blocked or non-permitted viewer gets an empty `panels`); `owner_cta` is empty and owner-only panels are left out for anyone but the member. |
| GET | `/members/{id}/discussions` | public | A member's Discussions credential panel: `{ accepted_answers, reputation, trust_level, discussion_count, discussions: [ { id, title, url, reply_count, vote_score, space_name, created_at }, ... ], next_cursor }` (20 per page, newest first). Pass the previous response's `next_cursor` as `after` to read the next page; `next_cursor` is empty on the last page. Returns `404` when the member does not exist. |

The space-scoped Jetonomy bridge routes (`POST /spaces/{id}/forum`, `GET /spaces/{id}/discussion-search`) are documented on the REST: Spaces page.

### Member Blog bridge: articles

Registered by `MemberBlogBridge` / `MemberBlogRestController`, present only when the Member Blog companion is active. Reads the member's published WordPress posts through `WP_Query` (the same posts the profile Articles tab renders) - there are no Member Blog tables or functions involved beyond the one dashboard URL.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/members/{id}/blog` | public, profile visibility applied in handler | A member's published articles, paginated (`page`, `per_page` up to 50, default 10). Honours the member's profile visibility and blocks, the same gate as every other profile panel route: a viewer who may not see the profile gets the empty list, not an error. Only published, non-password posts are listed, for every viewer including the owner - the same rule the Articles tab applies; drafts and pending posts are managed in Member Blog. Co-written posts (Member Blog Pro co-authors) list for every writer; each item names its other writers in `co_writers` (`id`, `name`). `post_id` (1.3.5) is the article's post in the feed, where its reactions and comments are, or `0` when there is none this viewer may open. Images (1.3.0): `cover_image` (16:9 crop) and `thumb_image` (square crop) are `{url, width, height}` or `null` when there is no usable image (none, or under 600px wide for a cover, under 192px for a thumbnail); `width`/`height` are `null` for an external image of unknown size. `cover` stays a string with the cover URL, or `null`. |

### Moderation actions targeting a user

These are administrative moderation routes. The member-facing counterpart is `POST /me/appeals` above.

Every route below except `warn` uses the `require_moderator` permission callback: a site admin, a community moderator, or a member granted the matching moderation ability. The one exception is `POST /users/{id}/warn`, which is authenticated at the route and authorized inside the handler, so a space owner or moderator may warn a member within a space they moderate. See REST: Moderation and Trust for the full authorization model.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/users/{id}/strikes` | moderator | List a user's strikes |
| POST | `/users/{id}/strikes/{sid}/reverse` | moderator | Reverse a specific strike |
| POST | `/users/{id}/suspend` | moderator | Suspend a user. Body: `reason_code` (or free-text `reason`), `note`, `duration_days`, `hide_posts` |
| GET | `/users/{id}/suspension` | moderator | Read a user's active suspension |
| GET | `/users/{id}/suspensions` | moderator | List a user's suspension history |
| POST | `/users/{id}/warn` | auth + space scope | Issue a warning (fires `buddynext_user_warned`). Site admins may warn anyone; a space owner/moderator only within a space they moderate (pass `space_id`). |
| GET | `/users/{id}/warnings` | moderator | List a user's warnings |
| POST | `/users/{id}/strikes` | moderator | Add a strike (`reason`) |
| DELETE | `/users/{id}/suspend` | moderator | Lift a suspension |
| GET | `/users/{id}/shadow-ban` | moderator | Read a user's shadow-ban state |
| POST | `/users/{id}/shadow-ban` | moderator | Shadow-ban a user |
| DELETE | `/users/{id}/shadow-ban` | moderator | Lift a shadow-ban |

> **Note:** The relationship and trust actions that also live on `/users/{id}/*` - `block`, `mute`, `restrict`, `connect` (+ accept/decline), `follow`, `followers`, `following`, `connection/status`, `mutual-connections`, `account-type` - are member-driven social-graph routes, not moderation. They are documented in full on the REST: Social Graph page.

## Profile fields and groups (CRUD + reorder)

Profile groups contain fields. Lists are public; all writes require `require_admin`. Reorder uses a `direction` enum (`up`/`down`) rather than absolute positions, so concurrent reorders stay consistent.

### Groups

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/profile-groups` | public | List all group definitions (metadata only) |
| POST | `/profile-groups` | require_admin | Create a group (`group_key`, `label`, `type`, `visibility`, `sort_order`, `intro`) |
| PUT | `/profile-groups/{id}` | require_admin | Update a group (`label`, `visibility`, `sort_order`, `intro`) |
| DELETE | `/profile-groups/{id}` | require_admin | Delete a group |
| POST | `/profile-groups/{id}/reorder` | require_admin | Move a group up or down (`direction`) |

### Fields

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/profile-fields` | public | List the field definitions members can fill. A site administrator also gets the fields turned off, each with `is_active: false`. |
| POST | `/profile-fields` | require_admin | Create a field (`group_id` or `group_name`, `field_key`, `label`, `type`, `options`, `description`, `placeholder`, `width`, `is_required`, `is_searchable`, `show_on_register`, `show_in_header`, `is_active`, `visibility`, `sort_order`) |
| PUT | `/profile-fields/{id}` | require_admin | Update a field (any of the create fields except `field_key`: `label`, `type`, `options`, `description`, `placeholder`, `width`, `is_required`, `is_searchable`, `show_on_register`, `show_in_header`, `is_active`, `visibility`, `sort_order`, `group_id`) |
| DELETE | `/profile-fields/{id}` | require_admin | Delete a field |
| POST | `/profile-fields/{id}/reorder` | require_admin | Move a field up or down (`direction`) |

`width` is `auto`, `half` or `full` (any other value is refused with `rest_invalid_param`): the field's width on the edit and sign-up forms. Each field in `GET /profile-fields` and in a member's `GET /users/{id}/profile` carries it, so an app can lay out its own edit screen the same way. Groups carry `intro`, optional owner text shown above the group's fields on those forms; `POST /profile-groups` and `PUT /profile-groups/{id}` accept it, and an empty string clears it.

## Member types (CRUD + assignment)

Type definitions are public to read and admin to write. Assignment to a user is admin for any user, or self-assignable types via `can_set_user_type`.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/member-types` | public | List all member-type definitions |
| POST | `/member-types` | require_admin | Create a member type |
| PUT | `/member-types/{slug}` | require_admin | Update a member type; `{slug}` matches `[a-z0-9-]+` |
| DELETE | `/member-types/{slug}` | require_admin | Delete a member type |
| GET | `/users/{id}/member-type` | public | Read a user's assigned type |
| PUT | `/users/{id}/member-type` | can_set_user_type | Assign a type to a user (`type_slug`; fires `buddynext_member_type_assigned`). The member, or a holder of `buddynext-profile/edit-any` acting for them, may pick a self-select type; only a site admin assigns a type with self-select off |
| DELETE | `/users/{id}/member-type` | require_admin | Remove a user's type (fires `buddynext_member_type_removed`) |

## Profile-slug check and member directory

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/profile-slug/check` | require_auth | Check whether a slug is available (`slug`) |
| GET | `/members` | public | Paginated member directory |
| GET | `/search/members` | public | Member search (see REST: Search page) |

`GET /members` accepts these query parameters:

| Param | Type | Default | Notes |
|---|---|---|---|
| `search` | string | `""` | Free-text name/handle search |
| `sort` | string | `newest` | One of `newest`, `alphabetical`, `most_active`, `online` |
| `relation` | string | `all` | One of `all`, `following`, `connections` (viewer-relative) |
| `member_type` | string | `""` | Filter by member-type slug |
| `location` | string | `""` | Filter by location field. Matches only locations the viewer may see: Public for visitors, Public and Members only for logged-in members. Connections and Private locations never match. |
| `online` | boolean | `false` | Only members currently online |
| `cursor` | string | `""` | Opaque cursor from the previous page's `next_cursor` |
| `per_page` | integer | `20` | Clamped to a hard maximum of 50 |
| `messageable` | boolean | `false` | Recipient-picker mode: only members the viewer may message, by WPMediaVerse's own answer (blocks, suspension, "who can message me"). The answer has `has_more` in place of `total` |
| `for_group` | boolean | `false` | With `messageable`: also leave out members who only take message requests, because they cannot be added to a group chat |
| `exclude_space` | integer | `0` | Invite-picker mode: leave out active members of this space, in SQL so pages stay full, and its banned members when the viewer can read its ban list. Ignored when the viewer cannot see that space roster |

> **Note:** `relation=following` and `relation=connections` are applied inside the directory query (a JOIN on `bn_follows` / connections), so the total count and cursor reflect the filtered set. Do not post-filter directory rows on the client.

## Examples

### Update my profile

`PUT /me/profile` accepts a flat JSON object of `field_key => value`. Core fields (`display_name`), profile fields (`headline`, `bio`, `location`, `website`, `social_*`), privacy gates, and notification toggles can all be sent in one call. Unknown keys are ignored. URL fields are accepted without a protocol (https is prefixed). A clean save returns 200; field-level validation failures return 422 with an `errors` map the client can render inline.

```bash
curl -X PUT 'https://example.com/wp-json/buddynext/v1/me/profile' \
  -H 'X-WP-Nonce: <nonce>' \
  -H 'Content-Type: application/json' \
  --data '{
    "display_name": "Ada Lovelace",
    "headline": "Mathematician and writer",
    "bio": "Working on the Analytical Engine.",
    "location": "London",
    "website": "ada-lovelace.example",
    "social_github": "https://github.com/ada",
    "bn_privacy_profile_visibility": "followers",
    "bn_pref_email_digest": true
  }'
```

Success response (200):

```json
{
  "saved": true,
  "errors": [],
  "profile": {
    "user_id": 12,
    "completion": 80,
    "groups": [],
    "fields": {
      "headline": "Mathematician and writer",
      "bio": "Working on the Analytical Engine.",
      "location": "London",
      "website": "https://ada-lovelace.example"
    }
  }
}
```

Validation-failure response (422):

```json
{
  "saved": false,
  "errors": {
    "website": "Enter a valid URL (https://example.com).",
    "display_name": "Display name is required."
  }
}
```

### Create a profile field

`POST /profile-fields` requires `require_admin`. `field_key` and `label` are required, plus a group via `group_id` or `group_name`; `type`, `is_required`, and `sort_order` default as shown. The create returns 201 with the new field ID.

```bash
curl -X POST 'https://example.com/wp-json/buddynext/v1/profile-fields' \
  -H 'X-WP-Nonce: <nonce>' \
  -H 'Content-Type: application/json' \
  --data '{
    "group_id": 1,
    "field_key": "favorite_language",
    "label": "Favorite programming language",
    "type": "text",
    "is_required": false,
    "sort_order": 5
  }'
```

Success response (201):

```json
{ "id": 42 }
```

## Notes / gotchas

- Social-graph routes live on these same paths. `/me/blocked`, `/me/muted`, `/me/restricted`, `/me/connections`, `/me/connection-requests`, `/me/follow-requests*`, and the `/users/{id}/` actions for `block`, `mute`, `restrict`, `connect`, `follow`, `followers`, `following`, `connection/status`, `mutual-connections`, and `account-type` are detailed on the REST: Social Graph page. They are grouped there because they share the social-graph services and hooks, even though their paths sit under `/me/*` and `/users/{id}/*`.
- Public reads are privacy-gated, not open. A `__return_true` permission callback means the route is reachable without login; it does not mean every row is returned. Profile visibility, directory opt-out, and blocked/restricted relationships are enforced row-by-row in the service layer.
- Reorder is relative. Field and group reorder take a `direction` enum (`up`/`down`), not an absolute index, so two admins reordering at once cannot corrupt the order.
- Profile writes are split by storage. `PUT /me/profile` routes core fields to `wp_update_user`, privacy and notification keys to user meta (through PrivacyService for the gate keys, so `buddynext_privacy_preference_changed` fires), and everything else to profile-value rows - all in one request.
- Free vs Pro. Every route on this page is Free (`buddynext/v1`). Pro adds advanced field renderers and membership-driven profile surfaces under `buddynext-pro/v1`; it reads Free profile data through the Profile service rather than re-registering these routes.
