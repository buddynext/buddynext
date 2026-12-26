# REST: Spaces

Reference for the core Spaces REST routes under `buddynext/v1` - space lifecycle (CRUD), membership and roles, join/leave/cancel, pending requests, invites, bans, ownership transfer, archive, permissions, avatar/cover images, per-space notification preference, the space feed, and the space-category routes. This page is for developers calling or extending the Spaces surface.

![A Space home driven by the Spaces REST routes - lifecycle, membership, feed, and category - documented on this page](../images/space-home.webp)

## Overview / Contract

All routes live under the `buddynext/v1` namespace. They follow the shared response envelope, authentication, and pagination rules described on the REST Contract page - read that first. In short:

- **Auth.** Routes marked `Public` use `__return_true` and need no authentication. Routes marked `Auth` require a logged-in user (cookie + `X-WP-Nonce`, or an application password). Routes marked `Owner/Mod` additionally check space ownership or `manage_options`. Routes marked `manage_options` require a site administrator.
- **Space types drive behaviour.** `open` spaces join immediately (`{"joined": true}`); `private` spaces create a pending request (`{"requested": true}`); `secret` spaces are invite-only and return `403` unless the caller holds a pending invite.
- **Pagination.** List routes accept `page` and `per_page`. `GET /spaces` caps `per_page` at 50 (default 12). The members roster (`GET /spaces/{id}/members`) is keyset-paginated: pass `cursor` + `per_page` and read the next cursor from the `X-BN-Next-Cursor` header (`X-WP-Total` is still sent; there is no `X-WP-TotalPages` for the roster). Pending-request lists remain page-based.
- **Bans are canonical on the plural route.** Space bans are served by the Moderation controller at `/spaces/{id}/bans`. The old singular `/ban` routes were removed.

> The Spaces surface spans two controllers: `SpaceController` (lifecycle, membership, images, preferences) and `ModerationController` (the three ban routes). The space feed is served by `FeedController`.

## Space lifecycle (CRUD)

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces` | Public | List spaces with filters/sort (`per_page` capped at 50, default 12). Filters: `type`, `category_id`, `search` (or `q`), `membership`, `mine`, `include_subspaces`, `roots_only`; sorting: `orderby` and `order`; `paginate` returns the paged envelope, with or without `search`. A `search` composes with the other filters and finds sub-spaces unless `roots_only` is set. |
| POST | `/spaces` | Auth (space-creation role) | Create a space. Caller must hold a role allowed to create spaces. |
| GET | `/spaces/{id}` | Public | Get a single space by ID. Accepts an optional `invite` token so a visitor holding a valid invite link can read a private space. |
| GET | `/spaces/slug/{slug}` | Public | The space a shared link points at, with the same response and `invite` handling as `GET /spaces/{id}`. `{slug}` matches `[a-z0-9-]+`. |
| GET | `/spaces/featured` | Public | The site's featured spaces as members see them (curated order, visibility-scoped, guests included) as directory rows. Query: `limit` (`0` = the site's limit, capped at 24). Not to be confused with the admin route `/settings/featured-spaces`. |
| PUT | `/spaces/{id}` | Auth (owner) | Update name, description, type, and other settings. |
| DELETE | `/spaces/{id}` | Auth (owner) | Delete a space. |

The create route's permission callback is `require_space_creation_role`: the caller must be logged in and hold a role permitted to create spaces (configured on the Roles and Capabilities tab). Update and delete enforce owner/manage checks inside the service layer.

### Plan gating fields (Pro)

When BuddyNext Pro is active, a space payload (`GET /spaces` and `GET /spaces/{id}`) carries which membership plans open it, so a client can render its own paywall without re-deriving the rule:

| Field | Type | Meaning |
|---|---|---|
| `gate_plans` | `string[]` | Slugs of every plan that opens this space (many-to-many). Empty when the space is not plan-gated. A member holding any of these plans - or a plan with the all-access `spaces.gated_access` entitlement - may enter. |
| `is_gated` | `bool` | `true` when the space is gated by at least one plan. |
| `required_ability` | `string` | **Deprecated.** The legacy single-plan gate (`tier:{slug}`), carried for one release as the first of `gate_plans`. Read `gate_plans`/`is_gated` instead; do not write it. |

The gating is authored from the Monetization admin (either the Paywall tab's space gate or a plan's "Spaces this plan unlocks" field) - both write the same relationship. Access itself is always decided server-side, so these fields are for display only; a join is still checked on `POST /spaces/{id}/join`.

## Membership and roles

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces/{id}/members` | Public | List members, keyset-paginated. Query: `cursor`, `per_page` (default 50, max 100), `search`, `role` (`owner`, `moderator`, `member`). |
| GET | `/spaces/{id}/pending-requests` | Auth (owner/mod) | List pending join requests (paginated: `page`, `per_page`, max 100). |
| POST | `/spaces/{id}/members/{user_id}/approve` | Auth (owner/mod) | Approve a pending join request. |
| POST | `/spaces/{id}/members/{user_id}/decline` | Auth (owner/mod) | Decline a pending join request. |
| POST | `/spaces/{id}/members/decide-bulk` | Auth (owner/mod) | Approve or decline several pending requests in one call. Body: `user_ids` (int[], required), `decision` (`approve` or `decline`, required). |
| POST | `/spaces/{id}/approve-request` | Auth (owner/mod) | Legacy approve route (kept for backwards compatibility). |
| PUT | `/spaces/{id}/members/{user_id}/role` | Auth (owner/mod) | Change a member's role within the space. |
| DELETE | `/spaces/{id}/members/{user_id}` | Auth (owner/mod) | Remove a member from the space. |
| POST | `/spaces/{id}/invite` | Auth (owner/mod) | Invite a user to the space. An email address answers `200 {"email_invited": true}` when an invitation goes out, with or without an account behind it. When nothing was sent, an inviter below site level always gets `409 invite_not_sent`, which says nothing about accounts or other spaces, and email invites are limited to 30 email invites an hour (`429 invite_rate_limited`). An @handle or `user_id` answers `200 {"invited": true}` only when a membership row was written. A site administrator or community moderator sees the reason: `409` `already_member` / `already_invited` / `invited_elsewhere` / `existing_member`, `200 {"attached": true}` when an administrator's invite points a pending site invitation at this space, or `502 invite_not_delivered`. A member banned from the space is never invited: an inviter who can read the space's ban list (its owner, a moderator or a site administrator) gets `409 space_banned` for an @handle or `user_id`; anyone else gets `409 invite_not_sent`. |
| POST | `/spaces/{id}/transfer-ownership` | Auth (owner) | Transfer ownership to another member. |
| POST | `/spaces/{id}/transfer` | Auth (owner) | Alias of transfer-ownership (used by the space-home action row). |

> `approve`, `decline`, `role`, `remove`, `invite`, and `transfer` use the `require_auth` permission callback; the owner/moderator check is enforced inside `SpaceMemberService` / `SpaceService` so a non-manager receives a `403` from the service rather than the gate.

## Join, leave, and request management

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/spaces/{id}/join` | Auth | Join (open) or request to join (private); invite-only for secret. Accepts an optional `invite` token (see Invite links). |
| DELETE | `/spaces/{id}/join` | Auth | Leave the space (same handler as the leave route). |
| POST | `/spaces/{id}/leave` | Auth | Leave the space. |
| POST | `/spaces/{id}/join/cancel` | Auth | Withdraw a pending join request. |

Join outcomes by space type:

- **Open** - membership becomes active immediately. Response: `{"joined": true}`.
- **Private** - a pending request is created. Response: `{"requested": true}`.
- **Secret** - `403` unless the caller already has a pending `invited` status, in which case the invite is accepted and the response is `{"joined": true}`.

**Invite token (`invite`).** When the body carries a valid `invite` token for this space, the join takes the direct path regardless of type - membership becomes active immediately (`{"joined": true}`) with no approval and no invite-only check. A valid token does NOT bypass a space ban, the paid-space gate (`buddynext_can_join_space`), or onboarding: a member who still owes onboarding gets `403 onboarding_incomplete`. An invalid, expired, reset, or used-up token returns `403 invite_link_invalid`.

## Invite links

One shareable invite link per space, managed by anyone who may manage the space settings (`buddynext-spaces/manage-settings`: the owner, a moderator, or a site admin). The `who_can_invite` setting governs targeted invites, not this public link. Stored in `bn_space_meta` (no dedicated table). See the user guide, "Invite people with a link".

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces/{id}/invite-link` | Auth (manage settings) | Return the current link, or `{"invite_link": null}` when none exists. |
| POST | `/spaces/{id}/invite-link` | Auth (manage settings) | Create or reset the link (a reset issues a fresh token, killing the old one). Body: `expires` (`1d`\|`7d`\|`30d`\|`never`, default `7d`), `max_uses` (`0`\|`1`\|`10`\|`100`, `0` = unlimited). |
| DELETE | `/spaces/{id}/invite-link` | Auth (manage settings) | Revoke the link. Returns `{"invite_link": null}`. |
| GET | `/spaces/{id}/auto-join/apply` | Site admin | `{ enabled, running, pending }`: whether auto-join is on, whether an add is queued, and how many existing members it would add. |
| POST | `/spaces/{id}/auto-join/apply` | Site admin | Add the existing members who match auto-join: the first page of 500 now, the rest through Action Scheduler (`buddynext_auto_join_backfill_page_size` filter). Returns `{ added, running, pending }`. `409` when auto-join is off or an add is already queued. Each add fires `buddynext_space_member_joined` (so the `space.joined` webhook and bridges run); the owner gets one summary notice. |
| GET | `/spaces/{id}/links` | Auth (manage space) | What the space is linked to by any addon: `{ links: [ { source, type, id, name, url, available, managed } ] }`. `available` is false while the addon is not active; `name` is empty when the object is gone. The single-space item carries the same list as `linked_sources`, empty for a viewer who cannot manage the space. |
| DELETE | `/spaces/{id}/links` | Auth (manage space) | Remove one link. Query: `source`, `type`, `object`. The space and its members stay. Returns the remaining `links`. |

All three routes use the `require_auth` permission callback; the manage-settings check is enforced inside the handler, so a non-manager receives a `403` (and a space the viewer cannot see answers `404`). The link object is:

```json
{
  "invite_link": {
    "url": "https://example.com/spaces/book-club/?invite=…",
    "token": "…32 chars…",
    "expires": "7d",
    "expires_at": "2026-10-01 12:00:00",
    "max_uses": 0,
    "uses": 3,
    "status": "active",
    "created_at": "2026-09-24 12:00:00"
  }
}
```

`status` is `active`, `expired`, or `limit_reached`. Timestamps are GMT; the REST layer also adds ISO-8601 `*_gmt` variants. A visitor joins by opening `url` and calling `POST /spaces/{id}/join` with the `invite` token (above).

## Featured spaces

Owner-curated, ordered spaces shown first in the directory sidebar, the phone strip and onboarding. Managed by a site admin; the same option every member-facing surface resolves from via `SpaceService::featured_spaces()`.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/settings/featured-spaces` | Auth (`manage_options`) | Current featured ids + hydrated rows in owner order + the cap. |
| POST | `/settings/featured-spaces` | Auth (`manage_options`) | Replace with a validated, ordered set. Body: `ids` (ordered int[]); missing/archived ids are dropped, de-duplicated, capped at `buddynext_featured_spaces_limit` (default 6, 1–12). |

Response shape:

```json
{
  "ids": [12, 8],
  "spaces": [
    { "id": 12, "name": "…", "slug": "…", "member_count": 34, "avatar_url": "…", "type": "open" }
  ],
  "limit": 6
}
```

Non-admins receive `403`. The resolver/filters are documented in `29-hooks-spaces.md`.

## Bans

Served by `ModerationController`. The permission callback `require_space_owner_or_admin` requires the caller to be logged in and either a site administrator (`manage_options`) or the space owner/manager.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces/{id}/bans` | Auth (owner/admin) | List banned users for the space (ordered by `created_at`). |
| POST | `/spaces/{id}/bans` | Auth (owner/admin, or a site moderator) | Ban a user from the space. Body: `user_id` (required), `reason` (optional). A site moderator (`buddynext-moderation/suspend-user`) may ban in any space, but never the space owner, themselves, or anyone at or above their own community rank. |
| DELETE | `/spaces/{id}/bans/{user_id}` | Auth (owner/admin, or a site moderator) | Lift a user's ban from the space. Same rank rule as the ban. |

## Archive and settings

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/spaces/{id}/archive` | Auth (owner/admin) | Archive the space. |
| DELETE | `/spaces/{id}/archive` | Auth (owner/admin) | Restore (unarchive) the space. |
| PUT | `/spaces/{id}/permissions` | Auth (owner) | Update permission-only settings (for example `require_join_approval`). |
| GET | `/spaces/{id}/notification-pref` | Auth | Get the current user's per-space notification preference. |
| POST | `/spaces/{id}/notification-pref` | Auth | Set the current user's per-space notification preference (`pref`). |

The owner/admin check for archive lives inside `SpaceService::archive()`; the route only requires authentication to reach it. `update_permissions` re-checks `buddynext-manage-space` for the caller and stores each flag as a `bn_space_{id}_{key}` option.

## Images

Avatar and cover uploads are multipart and routed through the image storage service. They produce per-owner WebP variations on disk (not WordPress attachments); `DELETE` removes the stored files and clears the column.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/spaces/{id}/avatar` | Auth (owner) | Upload the space avatar (icon). |
| DELETE | `/spaces/{id}/avatar` | Auth (owner) | Remove the space avatar. |
| POST | `/spaces/{id}/cover` | Auth (owner) | Upload the space cover image. |
| DELETE | `/spaces/{id}/cover` | Auth (owner) | Remove the space cover image. |
| POST | `/spaces/{id}/cover/position` | Auth (owner or moderator) | Reframe the cover already set (`focal_x`, `focal_y` 0 to 100, `focal_zoom` 1 to 3); 409 when there is no cover, 422 for an invalid position. A cover uploaded without a framing starts centred. |

## Space feed

Served by `FeedController`.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces/{id}/feed` | Public | Return the activity feed for a space. |

Space-scoped media and albums (`GET /spaces/{id}/media`, `GET /spaces/{id}/albums`, `POST /spaces/{id}/media/{media_id}/unlink`, `GET /media/{media_id}/space-context`) are registered here in `SpaceController` but documented on the REST: Media and Albums page, alongside the member-level media routes they mirror.

## Discovery and structure

Served by `SpaceController`. These read routes power the directory's suggested-spaces rail and sub-space navigation.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces/suggestions` | Auth | Ranked suggested spaces for the current viewer. Query: `limit` (default 6, capped at 24). Returns directory-shaped rows (category, membership state, sub-space count, cover tone) - the same card the directory renders. |
| GET | `/spaces/{id}/subspaces` | Public | Visibility-scoped child spaces of a parent. Query: `page` (default 1), `per_page` (default 24, capped at 50). Returns `{ subspaces, total, page, per_page }`. A secret parent returns `404`; a private parent returns `403` to non-members. |
| GET | `/spaces/{id}/eligible-parents` | Auth | Candidate parent spaces for the "move this space" picker - spaces the caller manages (`buddynext-own-space`) that are not archived, not already a sub-space at the max-depth limit, and not the space itself. Query: `q` (search, optional). |

> `/spaces/suggestions` and `/spaces/fields` are registered **before** the `/spaces/{id}` route so their literal path segments are matched unambiguously; because the `{id}` pattern is `[\d]+`, the words `suggestions` and `fields` can never collide with it.

## Custom fields

Served by `SpaceController`. Space custom fields are defined by a site-wide registry (`SpaceFieldRegistry`); the definitions are the form schema the app and web both render from, and values are stored per space.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/spaces/fields` | Public | The registered field definitions (form schema, no values): `key`, `label`, `description`, `type`, `options`, `section`, `sort_order`, `visibility`, `is_required`. Returns `{ fields: [...] }`. |
| POST | `/spaces/{id}/fields` | Auth (owner/mod) | Save field values for a space. Body: `fields` (object of `key => value`); optional `tabs` (array of field keys to promote to space tabs - owner-only, ignored for moderators). |

The `POST` route's gate is `require_auth`; the real authority is per field inside `SpaceFieldRegistry::save_for_space()`. A space **moderator** (`buddynext-moderate-space`) may write the moderation-scoped fields; anything else returns `403`. The whole submit is atomic: a required-field failure rejects it with `422` and a per-field message map, otherwise all values save and the route returns `200`. The `tabs` promotion only applies when the values validated **and** the caller holds `buddynext-manage-space` (owner-level).

## Jetonomy bridge routes (companion-gated)

Registered by `JetonomyBridge` and present **only when the Jetonomy companion is active**. They are still part of the Free plugin's `buddynext/v1` namespace - the space forum is Jetonomy's discussion surface, wired into a BuddyNext space.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/spaces/{id}/forum` | Auth (can view space) | Provision (or fetch) the space's forum and return `{ forum_id, forum_url, can_provision }`. Requires login (`401` otherwise) and a space the caller may see (`404` otherwise). An existing forum is returned to any admitted viewer; only a missing forum requires the provision capability to create, and a viewer without it gets `forum_id: 0` with `can_provision: false` instead of a `403`. Call it only when the member taps to start the forum: to show the Discussions state on view, read `forum_id` and `can_provision` from `GET /spaces/{id}`, which never creates a forum. |
| GET | `/spaces/{id}/discussion` | Auth (space owner) | The space's discussion status: `has_discussion`, `enabled`, `forum_id`, `name`, `url`. |
| POST | `/spaces/{id}/discussion` | Auth (space owner) | Turn the space discussion on or off and return the new status. Body: `enabled` (boolean, required), `link_id` (int, optional, an existing discussion to link). |
| DELETE | `/spaces/{id}/discussion` | Auth (space owner) | Unlink the space discussion and return the new status (`has_discussion: false`). The Jetonomy discussion, its posts and every space member are kept; a later POST with `enabled: true` creates or links one again. Fires `buddynext_space_discussion_unlinked`. |
| GET | `/spaces/{id}/discussion-search` | Auth (space owner) | Typeahead for the "link an existing discussion" picker. Query: `q` (optional). Returns `{ results: [...] }`. Scope is **derived server-side from the caller's role** - a site admin searches all discussions, the space owner only their own; the client cannot widen it. A discussion already linked to another space is left out. |

The four `discussion` verbs share one check, `JetonomyBridge::can_manage_discussion()`, the same rule as the web settings save: the space owner or a site administrator, with Jetonomy active and its site switch on. A space moderator or a member with the community moderator rank gets `403`. A `POST` with a `link_id` another space already holds returns `409` (`bn_discussion_taken`). On `POST /spaces/{id}/forum`, a missing forum is created only after the owner has switched Discussion on (then by the owner or a space moderator). With Jetonomy active (and at or above its supported version), `GET /spaces/{id}` carries the same two facts read-only: `forum_id` (0 when the space has none) and `can_provision`. While the owner has the Jetonomy integration switched off, `forum_id` is `null` and `can_provision` is `false` (and `POST /spaces/{id}/forum` answers `forum_id: 0`). Without Jetonomy both keys are absent; read that as 0 and false.

The member-scoped counterpart, `GET /members/{id}/discussions`, is documented on the REST: Members and Profiles page.

## Space categories

Served by `SpaceCategoryController`. Categories are a site-wide taxonomy for organising the spaces directory.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/space-categories` | Public | List all categories ordered by `sort_order`. |
| POST | `/space-categories` | manage_options | Create a category. Body: `name` (required), `description`, `color`, `text_color`, `icon_svg`, `show_in_dir`, `sort_order`. |
| PUT | `/space-categories/{id}` | manage_options | Edit a category. Same fields as create, all optional. |
| DELETE | `/space-categories/{id}` | manage_options | Delete a category (returns `409` if any space uses it). |

## Examples

### Create a space

```bash
curl -X POST https://example.com/wp-json/buddynext/v1/spaces \
  -H "Content-Type: application/json" \
  -H "X-WP-Nonce: <nonce>" \
  --cookie "<auth cookies>" \
  -d '{
    "name": "Photography Club",
    "slug": "photography-club",
    "type": "open",
    "description": "Share shots, lenses, and edits.",
    "category_id": 3
  }'
```

Accepted body fields: `name` (required, 100 chars max), `slug` (optional - derived from `name` when omitted), `type` (`open` / `private` / `secret`, default `open`), `description` (optional, 160 chars max), `category_id` (optional), `parent_id` (optional - creates a sub-space; the caller must manage the parent).

A successful create returns `201` with the full space object:

```json
{
  "id": 42,
  "name": "Photography Club",
  "slug": "photography-club",
  "type": "open",
  "description": "Share shots, lenses, and edits.",
  "member_count": 1,
  "category_id": 3,
  "parent_id": 0
}
```

Validation failures return `422` with a `params` map, for example:

```json
{
  "code": "rest_invalid_param",
  "message": "Validation failed.",
  "data": {
    "status": 422,
    "params": { "slug": "This slug is already in use." }
  }
}
```

### Join a space

```bash
curl -X POST https://example.com/wp-json/buddynext/v1/spaces/42/join \
  -H "X-WP-Nonce: <nonce>" \
  --cookie "<auth cookies>"
```

Response for an open space:

```json
{ "joined": true }
```

Response for a private space (a pending request is created):

```json
{ "requested": true }
```

For a secret space without a pending invite, the response is `403`.

## Notes and gotchas

- **Two `leave` paths exist.** `DELETE /spaces/{id}/join` and `POST /spaces/{id}/leave` both call the same leave handler; pick whichever fits your client.
- **`transfer` and `transfer-ownership` are equivalent**, as are the `members/{user_id}/approve` route and the legacy `approve-request` route. New clients should prefer the spec-conformant `transfer` and `members/{user_id}/approve` forms.
- **Owner/moderator enforcement for membership writes happens in the service layer**, not the route gate. The gate only checks that the caller is authenticated; a non-manager still receives a `403` from the service.
- **Bans are owned by Moderation.** Do not look for ban routes on `SpaceController` - they live in `ModerationController` under the plural `/bans` path.
- **Pro filters on the directory.** Advanced member/space filtering is layered in by buddynext-pro via REST filter seams; Free ignores Pro-only parameters when Pro is inactive.
