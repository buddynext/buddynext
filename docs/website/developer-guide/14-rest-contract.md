# REST Contract

The contract every BuddyNext REST route obeys: one versioned namespace, nonce-header authentication, a uniform success/error envelope, a mandatory permission callback, and cursor-based pagination with hard ceilings. Read this page before reading any other REST page - they all assume these rules.

![The admin dashboard whose surfaces are driven by the REST contract every route on this page obeys](../images/admin-overview.webp)

## Overview / Contract

The BuddyNext frontend is 100% REST. Every data interaction from templates, frontend JavaScript, admin JavaScript, and block view-scripts goes through the WP REST API under `wp-json/buddynext/v1/*`. There is no `admin-ajax.php` surface: `wp_ajax_*`, `admin_url( 'admin-ajax.php' )`, the global `ajaxurl`, `check_ajax_referer()`, and `wp_send_json_*()` are not used by the frontend. A CI gate (`bin/check-rest-boundary.sh`) enforces this.

| Rule | Value |
|---|---|
| Namespace (Free) | `buddynext/v1` |
| Namespace (Pro) | `buddynext-pro/v1` |
| Auth | `X-WP-Nonce` request header, nonce from `wp_create_nonce( 'wp_rest' )` |
| Transport | REST only - no admin-ajax |
| Success body | The controller's data array/object, with the HTTP status on the response (200/201) |
| Error body | `{ "code": "...", "message": "...", "data": { "status": N } }` |
| Permission | Every route declares a `permission_callback` - never omitted |
| Pagination | Cursor-based (`next_cursor`) for timelines/directories; page-numbered for bounded admin/search lists |
| `per_page` max | 50 on most collection reads; 100 on the routes listed under Ceilings below |

Routes registered as editable accept `POST`, `PUT` and `PATCH` on the same path (the WordPress `EDITABLE` method set); the route pages list `PUT` for these. Creatable-only routes accept `POST` alone.

The Free surface registers its routes under `buddynext/v1`; Pro registers its own under `buddynext-pro/v1`. Pro never registers into the Free namespace, so a future `buddynext/v2` can ship without breaking integrations. The route pages that follow are the reference; to enumerate the live surface on a given install, read `/wp-json/buddynext/v1` rather than trusting a count in prose.

## Authentication: the X-WP-Nonce header

BuddyNext uses cookie authentication plus a REST nonce, the standard WordPress logged-in REST pattern. The client sends the `wp_rest` nonce in the `X-WP-Nonce` header on every request. There are no per-action nonce names and the nonce never goes in the query string.

PHP localizes the REST base URL and the nonce:

```php
wp_localize_script(
    'my-handle',
    'myCfg',
    array(
        'restUrl'   => esc_url_raw( rest_url( 'buddynext/v1/' ) ),
        'restNonce' => wp_create_nonce( 'wp_rest' ),
    )
);
```

JavaScript sends the nonce as a header:

```javascript
fetch( cfg.restUrl + 'feed', {
    method: 'GET',
    credentials: 'same-origin',
    headers: {
        'X-WP-Nonce': cfg.restNonce,
        Accept: 'application/json',
    },
} );
```

External integrations that are not running inside a logged-in browser session authenticate with WordPress Application Passwords over HTTP Basic auth, which WordPress accepts on REST routes in place of the cookie + nonce pair.

## Response envelope

A successful response returns the controller's payload directly with the appropriate HTTP status. Reads return 200; a create returns 201. There is no outer `success`/`data` wrapper added by BuddyNext - the payload is the resource (or a collection of resources), and metadata such as the next cursor travels as fields in that payload.

Example success response (200) for a feed read:

```json
{
  "items": [
    {
      "id": 4821,
      "type": "status",
      "author": { "id": 12, "name": "Ada Lovelace" },
      "content": "First post of the day.",
      "reaction_count": 3,
      "comment_count": 1,
      "created_at": "2026-06-20T09:14:00+00:00"
    }
  ],
  "next_cursor": "eyJjcmVhdGVkX2F0IjoiMjAyNi0wNi0yMFQwOToxNDowMFoiLCJpZCI6NDgyMX0"
}
```

## Error envelope

Errors are returned as a `WP_Error` carrying a `code`, a human-readable `message`, and `data.status` (the HTTP status). WordPress serializes this to the standard REST error envelope and sets the response status code to match `data.status`. Every BuddyNext controller follows this shape, so clients can branch on `code` and `data.status` uniformly across the whole surface.

```json
{
  "code": "rest_forbidden",
  "message": "You do not have permission to manage webhooks.",
  "data": { "status": 403 }
}
```

Common status codes in use: 400 (bad payload), 401 (not authenticated / bad nonce or signature), 403 (authenticated but lacks capability), 404 (object not found), 422 (validation failure, for example an invalid URL), 502/503 (an upstream/integration failure). A permission failure resolves to `rest_forbidden` with status 401 or 403 regardless of whether the callback returned `false` or a `WP_Error`, because WordPress normalizes both to the same envelope.

### Error code conventions

This describes how codes behave today. The surface grew over several releases, so the codes are consistent in shape but not in prefix.

- **A code is a lowercase snake_case string.** Branch on `code` together with `data.status`, never on `message`: messages are translated and their wording can change between releases.
- **Most codes are plain and descriptive**: `not_found`, `forbidden`, `space_not_found`, `post_not_found`, `user_not_found`, `invalid_user`, `empty_content`. A newer or cross-feature code carries a `bn_` prefix (for example `bn_discussion_taken`, `bn_album_not_found`, `bn_feature_disabled`). WordPress's own codes, such as `rest_forbidden` and `rest_not_logged_in`, appear where a permission check fails. Do not assume every code has a prefix, and do not assume a fixed list: read the code a route returns.
- **Status maps to the kind of failure.** `400` bad request, `401` not signed in or a bad nonce, `403` signed in but not allowed (also a feature that is turned off, below), `404` the object does not exist or the viewer may not know it exists, `409` the request conflicts with current state (a handle or a discussion already taken, for example), `422` a field failed validation, `429` a rate limit (comment flooding, for example), `502`/`503` an upstream or integration problem.
- **A field problem names the field.** Validation refusals use a code that says what is wrong, for example `handle_too_short`, `handle_too_long`, `handle_unusable_characters` (all `422`) and `handle_taken` (`409`), and the message is written for the member to read.
- **A feature that is turned off is refused, not removed.** Free keeps the route registered and returns `{feature}_disabled` (for example `comments_disabled`, `polls_disabled`) or `feature_disabled`, status `403` (some routes use `404`), with `data.feature` set to the feature slug, so a client can tell "turned off" from "not allowed". See [the feature-off refusal helper](05-feature-groups-and-tiers.md#the-feature-off-refusal-helper).
- **A suspended member is refused with `403 forbidden` plus an appeal link.** On any write (post, comment, react, follow, connect, join, send a message, and the partner routes behind BuddyNext's gate), a suspended member gets `403`, code `forbidden`, and `data.appeal_url` (their account status page) with `data.appeal_label` (translated link text, "Review your account status"). A client should render `appeal_url` as a link instead of a retry button. Reads are never refused for a suspension, and a partner plugin's own "please log in" wording is replaced by this refusal.
- **A held member gets the same refusal everywhere.** While a membership hold applies, a held member is refused on `buddynext/v1` and on the Jetonomy routes with the same code, message and `hold_url`.

## Permission callbacks

Every `register_rest_route` call declares a `permission_callback`. This is a hard requirement - a route without one is a contract violation. The callback runs before the route's callback and returns `true`, `false`, or a `WP_Error`.

| Access level | Callback pattern |
|---|---|
| Genuinely public read | `'__return_true'` (only for public data, for example explore feed counts and the signed inbound webhook below) |
| Logged-in only | A method calling `is_user_logged_in()` |
| Capability-gated | A method calling `current_user_can( 'manage_options' )` (admin), `'edit_posts'` (authors), or a plugin capability |
| Object-scoped | A method that resolves the object from the request and checks ownership/membership |

A public `permission_callback` does not mean an unauthenticated write is unguarded. The inbound access webhook (see REST: Webhooks) uses `'__return_true'` but verifies an HMAC-SHA256 signature inside the handler, so authentication happens at the body-signature layer instead of the cookie/nonce layer.

## Pagination

Two pagination models are used, chosen by the shape of the read:

### Cursor pagination (timelines and directories)

Infinite-scroll reads - the home feed, the member directory, member search - return an opaque `next_cursor`. The client passes it back as a query parameter to fetch the next page. Cursors encode the sort position (`WHERE created_at < ? AND id < ?`) so each page costs O(per_page) regardless of how deep the client has scrolled. `OFFSET` is never used for these reads because at deep pages it scans and discards every preceding row.

When `next_cursor` is absent or null, there are no more results.

### Page-numbered pagination (bounded lists)

Bounded admin and search listings - global search, the webhook delivery log, Pro analytics - use `page` plus `per_page`. These lists are capacity-capped rather than infinitely scrolled.

### Ceilings

- `per_page` maximum is 50 on most collection reads, enforced per route (the route's `per_page` argument declares `maximum`, so `GET /wp-json/buddynext/v1` shows the real value). These routes allow up to 100:

  | Route | Default |
  |---|---|
  | `GET /users/{id}/mutual-connections` | 20 |
  | `GET /me/scheduled-posts` | 20 |
  | `GET /me/pending-posts` | 20 |
  | `GET /me/shares` | 20 |
  | `GET /reports/queue` | 20 |
  | `GET /moderation/pending` | 20 |
  | `GET /moderation/log` | 20 |
  | `GET /spaces/{id}/media` | 24 |
  | `GET /me/blocked`, `GET /me/muted`, `GET /me/restricted` | 50 |
  | `GET /spaces/{id}/members` | 50 |
  | `GET /spaces/{id}/pending-requests` | none (all) |
  | `GET /webhooks/{id}/log` | 20 |

  `GET /reactions/list` takes `limit` (up to 100, default 100) instead of `per_page`. The media and album routes clamp to 60 (see the media page).
- Sidebar widgets cap at 5-10 rows.
- Search results cap at 100 per page with a hard ceiling of 1000 rows across all pages.
- Counts shown in the UI (post count, follower count, member count, unread count) come from cached/denormalized columns, never a live `SELECT COUNT(*)` in a page render.

## Examples

Authenticated read with a REST nonce, from a logged-in browser session (the cookie travels automatically, the nonce proves intent):

```bash
curl 'https://example.com/wp-json/buddynext/v1/feed?per_page=20' \
  -H 'X-WP-Nonce: 5f3a9c2b1d' \
  -H 'Accept: application/json' \
  --cookie 'wordpress_logged_in_...=...'
```

Authenticated request from an external integration using an Application Password:

```bash
curl 'https://example.com/wp-json/buddynext/v1/webhooks' \
  -u 'admin:xxxx xxxx xxxx xxxx xxxx xxxx' \
  -H 'Accept: application/json'
```

A forbidden request (authenticated user without the required capability) returns:

```json
{
  "code": "rest_forbidden",
  "message": "You do not have permission to manage webhooks.",
  "data": { "status": 403 }
}
```

## Notes / gotchas

- Send the nonce in the `X-WP-Nonce` header only. A nonce in the query string is not accepted, and there are no custom per-action nonce names.
- A `WP_Error` with `data.status` and a bare `false` from a permission callback both produce the same `rest_forbidden` envelope on the wire - clients should not depend on a specific message string, only on `code` and `data.status`.
- Counts are denormalized. Do not expect a route to compute `COUNT(*)` on demand; counts come from cached columns and are eventually consistent within the cache TTL.
- The feature surface is split Free/Pro by namespace. A route documented as Pro lives under `buddynext-pro/v1` and is only present when BuddyNext Pro is active.

## Timestamp contract: *_gmt siblings

Every BuddyNext REST timestamp is stored as a bare `Y-m-d H:i:s` MySQL string with no timezone marker, which is ambiguous for a native client. Rather than each controller emitting a `_gmt` field by hand - partial, drift-prone, and forgotten on every new endpoint - one dispatch seam (`BuddyNext\Core\Dates`) adds a `<key>_gmt` UTC ISO-8601 sibling (for example `created_at_gmt` => `2026-07-20T12:08:45Z`) next to every whitelisted timestamp key it finds in the response. Web and app therefore share one contract, and future endpoints - including integration-bridge rows served under the namespace - inherit it for free.

The seam runs on the `rest_request_after_callbacks` filter, not `rest_post_dispatch`. The former fires inside `WP_REST_Server::dispatch()`, so it covers both real HTTP requests and internal `rest_do_request()` calls; the latter only fires in `serve_request()` and would silently miss every internally-dispatched route. The transform is idempotent (a key that already has a `_gmt` sibling is left alone) and only touches strings shaped like a MySQL datetime - ints, nulls, and already-ISO values pass through untouched.

Two filters control what gets normalized:

| Filter | Purpose | Default |
|---|---|---|
| `buddynext_rest_timestamp_namespaces` | Route prefixes whose responses receive `<key>_gmt` siblings | `array( '/buddynext/v1/' )` |
| `buddynext_rest_timestamp_keys` | Response keys known to hold a UTC datetime, each of which gets an ISO-8601 `<key>_gmt` sibling | `created_at`, `updated_at`, `edited_at`, `scheduled_at`, `expires_at`, `registered_at`, `joined_at`, `archived_at`, `last_activity_at`, `last_active_at`, `last_message_at`, `sent_at`, `reacted_at` |

Pro and add-ons that register their own namespace opt every one of their endpoints in with a one-liner instead of shipping a second copy of the seam:

```php
add_filter(
    'buddynext_rest_timestamp_namespaces',
    function ( array $namespaces ): array {
        $namespaces[] = '/buddynext-pro/v1/';
        return $namespaces;
    }
);
```

Never add a key to `buddynext_rest_timestamp_keys` that can carry site-local time - every listed key is written with `current_time( 'mysql', true )` / `gmdate()` or read from a UTC column, so the `_gmt` sibling is always a true UTC instant.

## App bootstrap: GET /app/config

`GET /buddynext/v1/app/config` is the single handshake the native app calls first, before it does anything else - and before it authenticates. It answers three questions in one round trip: whether the app may run on this site, how to theme its pre-auth screens, and which features exist. It is public on purpose (`permission_callback` is `'__return_true'`): the app has to theme the connect and sign-in screens in the site's colours, and it has to be able to say "this site does not have the app" without asking for credentials first. There is nothing here a logged-out visitor cannot already read off the page.

Answering `200` with `app_enabled: false` is deliberate. A Pro-only route would 404 on a free-only site, indistinguishable from a wrong URL, a firewall, or a site that is not BuddyNext at all. Serving the handshake from Free lets the app tell "this community does not have the app" apart from "something is broken", so it never has to infer a capability from a probe.

On a private community (Members-only access) both `/app/config` and `/app/strings` stay reachable for a signed-out app, alongside `/auth` and `/pwa`. Since 1.3.0. Every other route still needs a session. Sites can change the exempt list with the `buddynext_private_community_exempt_routes` filter.

| Property | Value |
|---|---|
| Method | `GET` |
| Path | `/wp-json/buddynext/v1/app/config` |
| Auth | Public - `permission_callback` is `'__return_true'`; read before login |
| Extension | `apply_filters( 'buddynext_app_config', $data, $request )` - Pro adds its blocks and may override `branding`. `app_enabled` and `disabled` are not set here: they follow `apply_filters( 'buddynext_app_enabled', false )` (since 1.3.5), which Pro answers `true` while it is active and its licence is valid. |
| App access | `AppConfigController::app_enabled()` is the one answer. Every route that mints an app credential reads it and refuses with `403` and the same code as `disabled.code` (`app_disabled_no_license`) while it is false: `POST /auth/login` with `issue_app_password`, `POST /auth/app-password`, `POST /auth/app-connect`. Web sign-in (`POST /auth/login` without `issue_app_password`) never reads it. Since 1.3.5. |
| Caching | Sends an `ETag` and `Cache-Control: private, no-cache`; a request with a matching `If-None-Match` gets `304` with no body. `time.server_utc` is left out of the tag. The same applies to `GET /users/{id}/profile`, `/spaces`, `/spaces/{id}`, `/spaces/{id}/members`, `/users/{id}/spaces` and `/members`: the tag is a hash of the response body, so nothing is stored and any change to what the viewer sees gives a new tag. A route opts in with `BuddyNext\REST\ConditionalGet::FLAG => true` in its endpoint array. Since 1.3.5. |

Top-level response keys:

| Key | Type | Meaning |
|---|---|---|
| `contract_version` | int | Payload shape version. Bumped only when a field's meaning changes, never for additive fields; the app refuses a contract it does not understand. |
| `app_enabled` | bool | Whether the app may run here. Fails closed - unlocks on `=== true` and nothing else. True while BuddyNext Pro is active and its licence is valid, read from the stored licence state. A licence past its saved date stays on for 7 days while the store has not answered; expired, disabled or invalid turns it off at once. Plugin features never check the licence; this is app access only. |
| `disabled` | object\|null | Why the app is refused, as `{ code, message }` the app shows as-is (`app_disabled_no_license`, "This community has not turned on the app."); `null` when `app_enabled` is true. Since 1.3.5. |
| `pro_active` | bool | Whether BuddyNext Pro is active on the site. |
| `min_app_version` | string | Lowest app version this site will serve, `1.0.0` by default; raise it with the `buddynext_min_app_version` filter. Fails open - empty or unparseable means "no floor". |
| `branding` | object | Pre-auth theming: `app_name` (the owner's Community name, empty when none is set or it equals the Site Title; since 1.3.6), `site_name` (the WordPress Site Title, the app's fallback; since 1.3.6), `accent_color`, `logo_url`, `login_bg_url`, `color_scheme_default` (`auto`/`light`/`dark`), and the site's own marks for the app header and sign-in, the same three fields every Wbcom app reads: `site_icon_url` (the Site Icon at 512 px), `logo_light_url` (the community's own logo from **Appearance** when set, else the theme's Custom Logo at full size) and `logo_dark_url` (empty when the community's own logo is used, so dark mode shows the same logo; otherwise the active theme's dark-mode logo from Reign, BuddyX or BuddyX Pro, and another theme supplies its own through `buddynext_app_dark_logo_url`). Since 1.3.6. The site's "Follow the visitor's device" choice (`system`) is sent as `auto`, since an app has no host theme to match. Empty values mean "use your own default". |
| `features` | object | Feature flags keyed by slug, resolved through `FeatureRegistry` so the app sees the same answer the site does (mandatory tiers, unmet dependencies, and absent partner plugins already folded in). Always `map<string, bool>` - integrations live in their own key precisely so this shape stays flat. |
| `integrations` | object | Installed integrations keyed by integration key, each `{ enabled: bool, version: string\|null }`. See below. |
| `limits` | object | Server-side limits the app enforces locally: `connect_note_max_length`, `connect_note_ask` (the owner's *Ask for a note when connecting* switch; the note stays optional), `username_min_length`, `username_max_length`, `max_connections`, `max_following`, `viewer_state_max_ids`, `face_stack_size` (how many faces each feed item's `top_reactors` carries). |
| `time` | object | The site's time contract: `site_timezone` (WP `timezone_string`), `gmt_offset` (hours, float), `server_utc` (UTC ISO-8601 with `Z`). The app renders in the site owner's WordPress timezone. |
| `legal` | object | Links required for App Store review: `privacy_url`, `terms_url`, `eula_url`, `guidelines_url`, `abuse_contact`. `terms_url` and `eula_url` are the Terms page members accept at signup; `abuse_contact` is MediaVerse's Abuse Contact Email when it is filled in, otherwise the email reply-to address (Settings - Emails); `guidelines_url` is MediaVerse's Community Guidelines URL. The `buddynext_app_legal` filter has the last word. Emitted empty rather than invented when the site has not set one, or when the page is a draft, private or password-protected. |
| `account` | object | `deletion_allowed` and `data_export_allowed` (the Privacy settings, read by the same helpers the routes use), `deletion_mode: wait`, `deletion_path` (`/buddynext/v1/account/delete`) and `deletion_notice` (the site's own words for the wait), since 1.3.6; `deletion_request_path` stays for apps built for 1.3.5. |
| `links` | object | Website pages the app may open, by name: `home`, `login`, `lost_password`, `register` (absent when sign-up is closed), `privacy_policy`, `terms`. A key is present only when the site has that page. Since 1.3.5. |
| `locale` | object | `default`, `languages`, and `strings_version` (cache-bust integer for the translated-strings fetch; filter `buddynext_app_strings_version`). |
| `auth` | object | How the app signs a member in here: `social_providers`, `twofactor`, `register` (any sign-up accepted, invite links included), `register_mode` (open, approval, invite or closed; show Sign up only for open and approval), `app_passwords_available`, `connect_url`, `connect_schemes`. An absent key means "use the legacy authorize flow". |
| `posting` | object | What the web composer reads: `default_privacy`, `edit_window_minutes`, `link_preview`, `emoji_picker`, `media_max_mb`, `media_max_count` (files per post), `can_schedule`, `can_members_only` (for the main feed; in a space its owner and moderators may too), `report_reasons`. `media_max_count`, `can_schedule` and `can_members_only` since 1.3.5. |
| `spaces` | object | What the create-space form needs: `can_create`, `create_blocked_reason` (plain sentence saying why not, the create route's own refusal text, no link; `null` when the viewer can create), `types` (each `key`, `label`, `join`), `default_type`, `default_category`, `sub_spaces`. |
| `settings_tabs` | array | The Settings hub sections as `{ slug, label, url }`, add-on sections included. |

```bash
curl 'https://example.com/wp-json/buddynext/v1/app/config' \
  -H 'Accept: application/json'
```

The `time.server_utc` field pairs with the timestamp contract above: the seam gives every row an absolute UTC instant, and `time` tells the app which timezone to format it in.

### Gating a module: `integrations`

`features` answers "is this BuddyNext feature on", and it cannot answer for a partner: Messages, Discussions, Jobs, Courses, Events and Listings are not BuddyNext features and have no key there. `integrations` answers for those, one entry per registered integration:

```json
"integrations": {
  "media":        { "enabled": true, "version": "2.0.0" },
  "jetonomy":     { "enabled": true, "version": "1.8.0" },
  "gamification": { "enabled": true, "version": "1.6.4" },
  "careerboard":  { "enabled": true, "version": "1.6.0" },
  "learnomy":     { "enabled": true, "version": "1.7.0" },
  "eventonomy":   { "enabled": true, "version": "1.1.0" },
  "listora":      { "enabled": true, "version": "1.2.2" }
}
```

| Field | Meaning |
|---|---|
| `enabled` | The owner's **nav** toggle for that integration (BuddyNext - Integrations). The nav aspect only: an owner who stops a partner posting activity cards (the `feed` toggle) keeps its tab. |
| `version` | The partner plugin's own version, declared by the integration. `null` means the integration did not declare one - an honest "unknown", never a guess. Treat `null` as "cannot version-gate" rather than "too old". |
| `live` | Whether the partner is open to members right now. WB Gamification 1.7.2+ reports `false` until the owner launches it (its member routes answer 403 `wb_gam_not_live` meanwhile); a partner with no launch step is always `true`. |

Two rules the client must follow:

**An absent key means not installed.** Only registered integrations appear, and an integration registers itself only while its plugin is active. The registry is an open filter - any third-party plugin can add an entry - so BuddyNext cannot emit a fixed key list without hardcoding one, which would both rot and shut out the third parties the filter exists to welcome. Deactivating a partner therefore *removes* its key rather than flipping `enabled` to `false`. Read absent and `enabled: false` identically: stay silent. They mean the same thing to a tab, so this needs no extra branch.

**Do not hardcode the key list.** `media` is the key for MediaVerse (not `mediaverse`). Iterate what you receive.

Adding a key here does not bump `contract_version` - it is additive, and a client that predates it simply sees no `integrations` object. Treat a missing block as "no integration information", not as "no integrations".

## App translations: POST /app/strings

`POST /buddynext/v1/app/strings` is public for the same reason as `/app/config`: the app may need to localise its pre-auth sign-in screen, before it has a session. The plugin is already 100% translation-ready (text domain `buddynext`, full `.po`/`.mo` for the supported locales), but `wp_set_script_translations()` only serves enqueued browser scripts - it cannot translate strings baked into a native app binary. This route exposes the same catalogue to the app instead of shipping a second translation pipeline: the app POSTs its bundled English source strings, the server resolves each through the existing `buddynext` text domain for the requested locale, and returns the translated map. A string with no matching `msgid` comes back unchanged (English), which the app already carries as its own fallback.

| Property | Value |
|---|---|
| Method | `POST` |
| Path | `/wp-json/buddynext/v1/app/strings` |
| Auth | Public - `permission_callback` is `'__return_true'` |
| Body | `locale` (string, required), `strings` (object, required) - `{ key: "English source" }` |
| Response | `{ key: "translated" }`, same keys as the request |

A site owner localises or overrides the result the normal way: through the `buddynext` text domain (Loco/.po) or the `buddynext_app_strings` filter.
