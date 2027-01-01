# REST: Feed, Posts, Reactions, and Comments

Reference for the feed, post-lifecycle, poll, share, bookmark, content-warning, reaction, and comment routes under the `buddynext/v1` namespace. These are the surfaces an app or custom client uses to read timelines and create or act on content.

![The activity feed and composer driven by the feed, post, reaction, and comment REST routes documented here](../images/community-activity-feed.webp)

## Contract

All routes in this page live under the `buddynext/v1` namespace and follow the conventions described in the BuddyNext REST Contract page (envelope, authentication, nonce, and cursor pagination). Read that page first; this page documents only the routes and their request/response shapes.

In short:

- Authentication is the standard WordPress REST cookie + `X-WP-Nonce` header for first-party clients, or an application password for external clients.
- Write routes require an authenticated user (`require_auth`); the controller returns a `401 rest_not_logged_in` when the caller is a guest.
- Feed reads use cursor pagination via `?cursor=` and `?per_page=` (max 50). List reads on comments and shares use `?page=` and `?per_page=`.
- Several feed routes are additionally gated by an owner setting (`buddynext_public_explore`): when a guest hits explore while that option is off, the route returns `401 rest_explore_members_only`.
- Reactions and Comments writes are gated by their feature switch (Settings > Features). When the feature is off the toggle/create routes return `403`.
- Since 1.3.0 a feed item for a partner card (a discussion, badge, document, or any type registered on `buddynext_integration_card_types`) carries a `card` object: `facts` (`{ icon, text }`, at most four), `actions` (`{ label, url }`, at most two, the first is the main button), and `title`, `text` and `url` (a live replacement for the stored ones; `''` keeps the stored value). Read `card`, not `link_meta.facts`, which is only the snapshot taken when the card was published. Since 1.3.1, `card.congratulate` says whether the viewer may congratulate, whether they already did, and a greeting to start from (only for types registered with `congratulate`), and a feed item carries `preview_comment`, the one comment worth showing under the post (most reacted, else newest, under the comment list's privacy rules).

> **Note:** The `Auth` column below reflects the route's `permission_callback`. A value of `auth` means an authenticated user is required; `public` means the route is readable by guests; `admin` means `manage_options`; `moderator` is the `require_moderator` gate: any user holding a moderation ability (a WordPress administrator, a community moderator, or a member granted one), not only `manage_options`. Capability checks inside a handler (for example the role-mapped `buddynext-feed/create-post` check on post creation) are noted under the relevant route.

## Feed routes

The feed controller serves the home, explore, profile, and space timelines, plus the lightweight count endpoints the client polls for the "new posts" pill.

**One partner's cards (since 1.3.6).** `/feed/home`, `/feed/home/page`, `/feed/new-count`, `/feed/explore`, `/feed/explore/deck`, `/feed/explore/page`, `/users/{id}/feed` and `/spaces/{id}/feed` accept an optional `?card_type=` (`event`, `job`, `discussion` ...) and then return only that type, with the same visibility rules, paging and response shape. Build the menu from `card_filters` in `GET /app/config` (`[{ type, label, icon }]`, empty when no partner is active). A type the site does not offer gives the mixed feed. Without the parameter nothing changes, except that Home and Explore leave out the types whose **Show in the main feed** switch is off.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/feed/home` | auth | Home timeline for the current user. Accepts `?filter=` (one of the home filters, default `for-you`). `?since=<post id>` (since 1.3.5) returns only the posts newer than that id, newest first, at most 20, the viewer's own new posts included, with `next_cursor: null` and `has_more` (true means more arrived than one batch: reload from the top). |
| GET | `/feed/counts` | auth | Per-tab unread/seen counts for the home feed. |
| GET | `/feed/new-count` | auth | Number of new posts since `?after_id=`, for the "new posts" pill. Accepts `?filter=`. With `?space_id=` (since 1.3.0) it counts that Space's own posts, and answers `count: 0` to a viewer who may not read the Space's content (a non-member of a private Space, a banned member, a secret-Space probe). Response `{ count, newest_id }`. |
| GET | `/feed/viewer-state` | auth | Batch the viewer's reaction/bookmark/vote state for a set of posts. Requires `?post_ids=` (comma-separated IDs; the batch is capped at 100). |
| GET | `/feed/explore` | public* | Community-wide explore deck. Guests allowed only when `buddynext_public_explore` is on. |
| GET | `/feed/explore/deck` | public* | The Explore deck as typed cards for the app. Accepts `?filter=` (`all`, `members`, `spaces`, `posts`, `discussions`, `media`; default `all`), `cursor` and `per_page`. Returns `{ items, next_cursor, filter }`; each item is `{ kind, post }`, `{ kind, member }` or `{ kind, space }`. |
| GET | `/feed/home/page` | auth | Next page of the home feed (cursor pagination). Accepts `?filter=`. |
| GET | `/feed/explore/page` | public* | Next page of the explore feed (cursor pagination). |
| GET | `/users/(?P<id>[\d]+)/feed` | public | A member's profile timeline. Private posts are filtered server-side by the viewer's relationship. |
| GET | `/users/(?P<id>[\d]+)/likes` | public* | Posts the member has reacted to, newest reaction first (the profile Likes tab). `cursor` + `per_page`, returns `{items, next_cursor}`. 404 when the viewer may not see the profile; posts the viewer may not see are left out. |
| GET | `/users/(?P<id>[\d]+)/replies` | public* | The member's replies, newest first, each with `post_id`, `post_excerpt` and `post_url` of the post it answers (the profile Replies tab). `cursor` + `per_page`, returns `{items, next_cursor}`. Same gates as likes. |
| GET | `/spaces/(?P<id>[\d]+)/feed` | public | A space's timeline. Secret spaces are gated to members server-side. |
| GET | `/feed/announcements` | auth | The active announcements the viewer should see: the site-wide announcement plus one per space the viewer belongs to, each respecting the viewer's dismissals and expiry. |
| POST | `/feed/announcements/(?P<id>[\d]+)/dismiss` | auth | Dismiss a pinned announcement for the current user only. |
| POST | `/feed/announcements/(?P<id>[\d]+)/end` | auth | End an announcement for everyone. The handler requires the `buddynext-feed/announce` ability (community admins and site administrators by default). |

`*` The explore routes use the `require_public_explore` gate: logged-in members always pass; guests pass only when `buddynext_public_explore` (default on) is enabled, otherwise they receive `401 rest_explore_members_only`.

## Post routes

Post create/read/update/delete plus pin and the link-preview helper.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/posts` | auth | Create a post. Role-mapped: a feed post needs `buddynext-feed/create-post`; a space post needs `buddynext-spaces/post` (with `space_id` context); scheduling additionally needs `buddynext-feed/schedule-post`. Body fields: `type`, `content`, `privacy`, `members_only`, `space_id`, `media_ids`, `link_url`, `link_meta`, `document_id`, `options` and `poll_end_date` (poll posts), `content_warning`, `content_warning_type`, `scheduled_at`, `announcement_expires_at`. `privacy` is one of `public`, `followers`, `connections`, `space_members`, `private` (`members` saves as `public`, except on a post with photos or videos outside a space, where it means signed-in members only; empty or omitted takes the site default). Where the site owner sets who can see uploads, a post with photos or videos is stored no wider than that default, so read `privacy` from the answer; any other value returns 400 `invalid_privacy`, on create and on update. Partner card types (`article`, `discussion`, `job`, `resume`, `event`, `listing`, `course`, `badge` and any type on `buddynext_integration_card_types` except `media` and `document`) are published by their plugin and return 403 `partner_card_type`. `link_meta` keeps the link preview keys `title`, `description` and `thumbnail`, plus any key an add-on names on `buddynext_member_link_meta_keys`. With a `link_url`, the preview is stored only when `link_meta.sig` is the `sig` that `/link-preview` returned for that URL; otherwise it is dropped and the server fetches the page's own preview shortly after. A document is attached with `document_id`. A file has one audience: one that another Space holds returns 409 `media_in_other_space`, and one that an earlier post still shows to different people returns 409 `media_in_other_post`, so upload it again. Retry-safe (since 1.3.5): send an `Idempotency-Key` header or a `client_request_id` body field (8 to 64 of `A-Z a-z 0-9 _ -`, a UUID in practice); a repeat from the same member within 24 hours returns the first post with `200` and creates nothing, a repeat while the first is still running returns `409 bn_request_in_progress`, and a malformed key returns `400`. |
| GET | `/posts/(?P<id>[\d]+)` | public | Read a single post (visibility enforced server-side). |
| PUT | `/posts/(?P<id>[\d]+)` | auth | Update a post (owner only, enforced in the handler). Body: any of `content`, `privacy`, `content_warning`, `content_warning_type`, `scheduled_at`, `media_ids`. Passing `scheduled_at` is a **reschedule** and additionally requires `buddynext-feed/schedule-post` - see below. `media_ids` is the post's complete new media list (send the kept ids plus new ones; omit an id to detach it). Every id must belong to the post's author (403 `media_forbidden`, 404 `media_not_found`; site admins may attach any existing media), and a file already used elsewhere follows the same 409 rules as create; a text post that gains media becomes `photo`, a `photo` post that loses its last one becomes `text`, and an edit that leaves the post with nothing to show (no text once tags are stripped, so `<p></p>` counts as empty, and no photo, poll, link, document or shared original) is refused (400 `empty_post`), the same rule as create. Errors keep their own status. The response is the updated post plus `content_html` (the text with @mentions and #hashtags linked, line breaks kept as newlines), the same field the feed list sends. |
| DELETE | `/posts/(?P<id>[\d]+)` | auth | Delete a post (owner only, enforced in the handler). |
| POST | `/posts/(?P<id>[\d]+)/pin` | auth | Pin a post (owner action). |
| DELETE | `/posts/(?P<id>[\d]+)/pin` | auth | Unpin a post (owner action). |
| GET | `/me/scheduled-posts` | auth | The current member's scheduled posts, soonest first (the profile Scheduled tab). `cursor` + `per_page` (1-100), returns `{items, next_cursor}` with the same post shape as the feeds. |
| GET | `/me/pending-posts` | auth | The current member's own posts held for approval. Accepts `?per_page=` (1-100). |
| GET | `/link-preview` | auth | Resolve link-preview metadata for a `?url=`: `url`, `title`, `description`, `thumbnail` and `sig`. Send `sig` back inside `link_meta` on `POST /posts` to keep this preview. Gated by the `buddynext_enable_link_preview` setting. |

### Scheduling and rescheduling

`scheduled_at` is accepted on **both** `POST /posts` (schedule at creation) and `PUT /posts/{id}` (reschedule an existing scheduled post). Both require the `buddynext-feed/schedule-post` capability, on top of the normal create/edit gate - otherwise `PUT` would be a back door into scheduling for anyone who can edit.

- **Format: UTC, `Y-m-d H:i:s`.** The column `bn_posts.scheduled_at` is stored in UTC and the API speaks UTC. The **UI** is what speaks site time: the composer and the edit control render a `datetime-local` in the site's timezone (WP's Settings -> General zone), name the zone in their label, and convert to UTC before they call the API. Clients doing their own conversion should use the site offset the feed state exposes rather than the browser's, or an author in IST picks `12:50` and the card answers `7:20 am` - the same instant, two numbers, which reads as a bug.
- A `POST /posts` carrying a future `scheduled_at` is saved with `status = 'scheduled'` (not live), and the response omits the rendered `html` card.
- A **reschedule** only applies to a post whose status is still `scheduled`. `PostService::update()` refuses anything else with `409 not_scheduled`, so the edit form cannot drag an already-published post back out of the feed.
- A past or unparseable time is refused with `400 schedule_in_past` / `400 invalid_schedule`.
- A successful reschedule re-arms the publisher cron (`buddynext_publish_scheduled`). This matters when a post is moved **earlier**: without the re-arm the cron would still be sitting on the old, later time and the post would miss its slot.

The related service seams - `PostService::set_schedule()`, `clear_schedule()`, `publish_scheduled_now()` - own the `status` / `scheduled_at` write so a scheduled-posts UI does not have to touch the table directly. They are PHP-level; Free exposes no separate REST route for them.

### Poll routes

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/posts/(?P<id>[\d]+)/vote` | auth | Cast or change the current user's vote; the same option again takes it back. Answers `voted` and `option_id` as they stand after the call, `vote_final`, and `results`. |
| GET | `/posts/(?P<id>[\d]+)/poll` | public | Poll options and their vote counts. |
| GET | `/posts/(?P<id>[\d]+)/my-vote` | auth | The current user's vote on this poll (`option_id`, or null), and `vote_final`: true once the poll's deadline has passed, so the vote can no longer change or be taken back. Poll posts in any feed carry the same `vote_final`. |

### Share routes

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/posts/(?P<id>[\d]+)/share` | auth | Repost a post, with optional `content` quote text. The text meets the same content rules as a post: a banned word or blocked link is refused (422), a flag rule publishes and files a report, and @mentions notify. |
| DELETE | `/posts/(?P<id>[\d]+)/share` | auth | Remove the current user's repost of a post. |
| GET | `/me/shares` | auth | The current user's share history. Accepts `?page=` and `?per_page=` (1-100). |

### Bookmark routes

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/posts/(?P<id>[\d]+)/bookmark` | auth | Bookmark a post. Gated by the `bookmarks` feature flag (`buddynext_feature_enabled( 'bookmarks' )`); returns `bookmarks_disabled` (403) when off. |
| DELETE | `/posts/(?P<id>[\d]+)/bookmark` | auth | Remove a bookmark. Gated by the same `bookmarks` feature flag. |
| GET | `/me/bookmarks` | auth | The current user's bookmarks. Accepts `?expand=posts` to hydrate full post objects (default returns IDs), plus `?page=` and `?per_page=` (1-50, default 20, only with `expand=posts`). Returns `{ items, total, page, per_page, has_more }` when expanded. While the Bookmarks feature is off, saving (`POST /posts/{id}/bookmark`) returns `403 bookmarks_disabled`. |

### Content-warning routes

The content-warning state is owned by the moderation surface, not the post controller.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/posts/(?P<id>[\d]+)/content-warning` | public | Read a post's content-warning flag and type. |
| PUT | `/posts/(?P<id>[\d]+)/content-warning` | moderator | Set or clear a post's content warning. Body: `content_warning` (bool, required) and `content_warning_type` (one of `nsfw`, `spoilers`, `violence`, `language`; default `nsfw`). |

> **Note:** A member can also set a content warning at creation time via the `content_warning` and `content_warning_type` fields on `POST /posts`. The PUT route above is the moderator override that toggles it after the fact.

## Reaction routes

Reactions attach to any object identified by `object_type` + `object_id` (for example `post` + the post ID, or `comment` + the comment ID).

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/reactions/toggle` | auth | Toggle the current user's reaction on an object. Body: `object_type` (required), `object_id` (required), `emoji` (default `like`). Returns `403 reactions_disabled` when the Reactions feature is off. |
| GET | `/reactions` | public | Reaction count for an object, plus the current user's state when authenticated. Query: `object_type`, `object_id`. |
| GET | `/reactions/list` | public | The list of reactors (user, emoji, hydrated name + avatar). Query: `object_type`, `object_id`, optional `limit` (1-100, default 100). |
| GET | `/reactions/types` | public | The owner-enabled reaction set - each with `label`, emoji char, colour, and icon URL. Returns `{ reactions: [...] }`. Lets a native app render the exact picker the web shows (including Pro custom reactions) instead of hardcoding the six defaults. |

## Comment routes

Comments also attach to an object via `object_type` + `object_id` and support one level of threading via `parent_id`.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/comments` | auth | Create a comment. Body: `object_type` (required), `object_id` (required), `content` (required), `parent_id` (optional, for a reply), `render` (optional, `html` adds the rendered comment as `html`). Returns `403` when the Comments feature is off. Retry-safe like `POST /posts`: `Idempotency-Key` header or `client_request_id` (since 1.3.5). |
| GET | `/comments` | public | List comments for an object. Query: `object_type`, `object_id`, `per_page` (1-50, default 20), `page`, `render` (optional, `html` adds each top-level comment's rendered markup as `html`, replies included; the web client uses it, apps leave it out). |
| GET | `/comments/(?P<id>[\d]+)` | public | One comment, under the same visibility rules as the thread (404 for anything the viewer may not read). Query: `render` (optional, `html`). |
| PUT | `/comments/(?P<id>[\d]+)` | auth | Update a comment (owner or admin, enforced in the handler). Body: `content` (required), `render` (optional, `html`). The response carries `content_html` with @mentions and #hashtags linked. |
| DELETE | `/comments/(?P<id>[\d]+)` | auth | Delete a comment (owner or admin, enforced in the handler). Returns 200 with `deleted` and the post's stored `comment_count`. |
| POST | `/comments/(?P<id>[\d]+)/pin` | auth | Pin a comment under its parent object. Site admins and moderators of the post's space only, enforced in the handler. |
| DELETE | `/comments/(?P<id>[\d]+)/pin` | auth | Unpin a comment. Same admin and space-moderator rule as pinning. |

## Examples

### Create a post

```bash
curl -X POST 'https://example.com/wp-json/buddynext/v1/posts' \
  -H 'X-WP-Nonce: <nonce>' \
  -H 'Content-Type: application/json' \
  --cookie 'wordpress_logged_in_...=<cookie>' \
  -d '{
    "type": "text",
    "content": "Shipping the new release this week.",
    "privacy": "public"
  }'
```

A successful create returns `201 Created` with the hydrated post object. For a live (published) post the response includes a server-rendered `html` card the client can prepend without a reload. Held (pending) and scheduled posts omit `html` (the client shows a status toast instead).

```json
{
  "id": 4821,
  "user_id": 12,
  "type": "text",
  "content": "Shipping the new release this week.",
  "privacy": "public",
  "space_id": 0,
  "status": "published",
  "created_at": "2026-06-20 09:14:02",
  "reaction_count": 0,
  "comment_count": 0,
  "share_count": 0,
  "html": "<article class=\"bn-post-card\" ...>...</article>"
}
```

> **Note:** Every field on `POST /posts` is optional at the schema layer; `PostService::create()` owns the business rules (for example, `content` is required unless the post carries a poll or media). A rule violation returns a `400` (or the safeguard's own status code) with a `WP_Error` body.

### Toggle a reaction

```bash
curl -X POST 'https://example.com/wp-json/buddynext/v1/reactions/toggle' \
  -H 'X-WP-Nonce: <nonce>' \
  -H 'Content-Type: application/json' \
  --cookie 'wordpress_logged_in_...=<cookie>' \
  -d '{
    "object_type": "post",
    "object_id": 4821,
    "emoji": "celebrate"
  }'
```

The response reports the resulting state for that user plus the fresh total count:

```json
{
  "has_reacted": true,
  "emoji": "celebrate",
  "count": 18
}
```

Calling the same route again with the same `emoji` removes the reaction (`has_reacted: false`, `emoji: null`); calling it with a different `emoji` switches the reaction.

## Notes

- Counts (`reaction_count`, `comment_count`, `share_count`) are denormalized columns on `bn_posts` maintained by the services; clients should trust the count returned by the toggle/create response rather than re-fetching the whole feed.
- `object_type` is a free-form key, so reactions and comments extend to any future content type without new routes; the current surfaces are `post` and `comment`.
- The explore and announcement routes are the REST mirror of the public `/explore/` page gate; keep the `buddynext_public_explore` setting in mind when building a guest-facing client.
- Free vs Pro: every route on this page is in the free plugin. Pro adds push delivery on top of the same content events but does not change these routes.
- Post `content` is plain text, for `POST /posts` and for importers writing through `PostService::create()` alike. On display every HTML tag is escaped and shown as text; the only formatting is line breaks, `**bold**`, `_italic_`, `` `code` ``, `[label](https://url)`, bare links, #hashtags and @mentions. An importer converts source HTML to that text before writing. Long-form content with headings, images and layout belongs in a WordPress post, which the feed shows as an article card while the "Blog posts" integration is on.
