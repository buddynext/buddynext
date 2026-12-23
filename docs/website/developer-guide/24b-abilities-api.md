# Abilities API

**Free + Pro** - the Free plugin registers the community abilities; BuddyNext Pro adds the Membership, Community email and Analytics ones, plus moderation rules and member labels. Both need WordPress 6.9 or newer, where the Abilities API is part of core. On older WordPress nothing is registered and nothing breaks.

An ability is a named action that an assistant, an automation or another plugin can discover and run: "read my home feed", "approve this join request", "suspend this member". Each one has a label, a plain description, an input schema and an output schema, all readable from a REST endpoint. **Only a site administrator (`manage_options`) may run one.**

This is different from the permission keys on the Roles screen (`buddynext-feed/create-post` and the like). Those say who is allowed to do something and are edited by the site owner; they are not abilities. An ability is something you can run.

## Contract

| Fact | Detail |
|---|---|
| Names | `buddynext-<domain>/<outcome>`, for example `buddynext-spaces/join-space`. The owner abilities that every Wbcom product has under its own name are `buddynext/<outcome>`, for example `buddynext/get-settings`. |
| Category | `buddynext`, for all of them, Free and Pro. |
| Discovery | `GET /wp-json/wp-abilities/v1/abilities` lists them, `GET /wp-json/wp-abilities/v1/abilities/{name}` describes one, `GET /wp-json/wp-abilities/v1/categories` lists the categories. Every BuddyNext ability is exposed to REST (`show_in_rest`) and offered to AI tools (`public`). |
| Running | `/wp-json/wp-abilities/v1/abilities/{name}/run`. The HTTP verb follows the ability's annotations: `GET` for read-only abilities, `DELETE` for destructive and idempotent ones, `POST` for the rest. |
| Authentication | The same as the rest of WordPress REST: the browser cookie with an `X-WP-Nonce` header, or an Application Password over HTTP Basic auth. An assistant acts as the administrator whose credentials it holds. |
| Backed by | The BuddyNext REST route that already does the job (the last column of the tables below). |

## One answer, whichever door

An ability never has its own copy of a rule. Running one dispatches the matching REST route inside WordPress, as the signed-in user, so the route's argument checks, its permission check and every gate that sits in front of the REST API all apply unchanged: the private-community gate, a membership hold, a suspension, a hidden Space, the member-visibility rules that hide blocked, suspended or opted-out members. The consequence is the parity rule:

> An ability gives the administrator exactly the REST answer: the same data or the same refusal, with the same error code and status.

Two checks run, in this order. First the ability's own: anyone who is not a site administrator is refused, for every ability, including the reading ones. Then the route's own permission check runs on dispatch. An ability whose feature is switched off answers with the feature's own error (`comments_disabled`, `reactions_disabled`, `bookmarks_disabled`), and a refusal comes back as the route's error (`code`, `message`, `data.status`).

The REST routes themselves have not changed: members, moderators and Space owners keep using them as before, in the app and on the site.

## Call one

Discover what a client may run:

```bash
curl -s -u "admin:APP-PASSWORD-HERE" \
  "https://example.com/wp-json/wp-abilities/v1/abilities?category=buddynext"
```

Run a read-only ability with `GET`, passing each input property as `input[name]=value` in the query string:

```bash
curl -s -u "admin:APP-PASSWORD-HERE" -G \
  "https://example.com/wp-json/wp-abilities/v1/abilities/buddynext-spaces/list-spaces/run" \
  --data-urlencode 'input[search]=design' --data-urlencode 'input[per_page]=5'
```

Run a write ability with `POST`, passing the input inside an `input` key of the JSON body:

```bash
curl -s -u "admin:APP-PASSWORD-HERE" -X POST \
  "https://example.com/wp-json/wp-abilities/v1/abilities/buddynext-spaces/join-space/run" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"id":12}}'
```

A destructive, idempotent ability such as `buddynext-feed/delete-post` is run with `DELETE` and the input in the `input[name]=value` query parameters, with `input[confirm]=true`. An ability with no required input may be run with no `input` at all.

The input is validated against the ability's schema before anything runs (unknown properties are refused), and a failure answers `400` with the validation message. An ability that the current user may not run answers `403`.

### Lists

A list ability returns `{ "items": [...], "total": N }`, or `{ "items": [...], "next_cursor": "..." }` for cursor-paged lists. Pass `next_cursor` back as `cursor` for the next page. `total` is present when the route reports one.

### Assistants and MCP clients

Any client that can read `/wp-abilities/v1` can list and run these abilities: a script, a WordPress plugin calling `wp_get_ability( 'buddynext-spaces/join-space' )->execute( array( 'id' => 12 ) )` (which runs as the current user), or an assistant bridge that exposes WordPress abilities as tools. BuddyNext does not ship a Model Context Protocol server. It marks its abilities `public`, so a bridge such as the WordPress MCP Adapter offers them. To keep one away from AI tools, return false from the filter; the ability stays in the abilities REST API:

```php
add_filter( 'buddynext_ability_public', function ( bool $is_public, string $name ): bool {
	return 'buddynext-moderation/suspend-member' === $name ? false : $is_public;
}, 10, 2 );
```

## The abilities

`*` marks a required input. The Verb column is the HTTP verb that runs the ability on `/wp-abilities/v1`. "Backing route" is relative to `/wp-json/buddynext/v1` (the Pro ones are written in full).

### Owner: settings (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext/get-settings` | GET | `search`, `section`, `per_page`, `page` | `settings` (`id`, `label`, `description`, `section`, `where`, `type`, `value`, `default`, `editable`, `choices`, `min`, `max`), `total`, `pages`, `has_more`, `sections` | GET `/admin/settings` |
| `buddynext/update-settings` | POST | `settings`* (setting id => new value), `dry_run`, `confirm` | `dry_run`, `changed`, `settings` (`id`, `label`, `old`, `new`, `changed`, `confirm`) | POST `/admin/settings` |

The list is the one the admin screens are built from: general, sign-up, Space, moderation, notification, email, privacy and webhook settings, plus features, appearance, roles, integrations, page addresses, plugin isolation, social login, reactions and the words of every email.

- `search` takes plain words ("who can create spaces"); every word must appear in the setting's name, description, section or choices.
- A change is all or nothing. When one value is wrong the answer is `400 buddynext_bad_settings`, `data.errors` says what is wrong with each setting, and nothing is changed.
- `dry_run: true` checks the values and shows old and new without writing.
- `confirm: true` is needed to change a password or key (an empty value removes it), or to let outside services do more: role changes from outside, accounts for new buyers, older webhook signatures. The dry run marks those changes.
- A stored password or key reads as `********`. Sending `********` back keeps it.
- `editable: false` marks a setting another plugin owns, or one only its screen may change (deleting all data on uninstall). The description says which.
- `where` is the admin screen of the setting.
- The order of the navigation menu is not covered; it is arranged on its own screen.

```bash
curl -s -u "admin:APP-PASSWORD-HERE" -X POST \
  "https://example.com/wp-json/wp-abilities/v1/abilities/buddynext/update-settings/run" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"settings":{"buddynext_reg_mode":"invite"},"dry_run":true}}'
```

BuddyNext Pro adds its own settings to the same list: AI, Realtime, Push, White-label, Insights, Plans, Paywall, Subscriptions, Payments, and Tax and invoices. A section appears only while its feature is on. Tax rates per country and paywall texts per space stay on their screens.

An add-on whose settings page implements `ProvidesSettings` is covered once it is on the `buddynext_settings_pages` filter (see the admin hooks page). A `Section` may carry two callbacks for settings kept outside plain options: `save` (writes the changed values) and `check` (returns a `WP_Error` to refuse them).

### Owner: setup (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext/get-setup-state` | GET | none | `complete`, `steps` (`id`, `label`, `required`, `done`, `missing`, `where`) | GET `/admin/setup` |
| `buddynext/run-setup` | POST | `site_name`, `brand_color`, `reg_mode`, `email_verify`, `private_community`, `space_categories`, `front_page`, `pretty_permalinks`, `dry_run` | `dry_run`, `pages`, `saved`, `kept`, `space_categories`, `menu`, `front_page`, `permalinks`, `complete`, `steps` | POST `/admin/setup` |

These are the steps of the setup wizard and the Get Started checklist.

- `complete` is true when every required step is done; the other steps are advice.
- `run-setup` makes the missing community pages and the Community menu, and saves the answers you send. An answer the owner already gave stays, and is listed in `kept`; change it with `update-settings`.
- A wrong value is refused with `400` and nothing is changed.
- `front_page` works only while the home page still shows the latest posts. `pretty_permalinks` works only while the site uses Plain links.
- With BuddyNext Pro and Memberships on, the pricing page is made too, and the steps say whether there is an active plan and a payment method.

### Owner: describe and demo (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext/describe` | GET | none | `name`, `summary`, `version`, `pro_active`, `pro_version`, `license` (`not_needed`, `valid`, `missing`), `does`, `demo_kinds`, `settings_sections`, `needs` | GET `/admin/describe` |
| `buddynext/get-demo-state` | GET | none | `present`, `complete`, `next_step`, `counts`, `build` | GET `/admin/demo` |
| `buddynext/seed-demo` | POST | `kinds`, `profile`, `people`, `start_date`, `dry_run`, `step` | `dry_run`, `created` (ids per kind), `counts`, `next_step`, `notes` | POST `/admin/demo` |
| `buddynext/remove-demo` | DELETE | `confirm`* | `removed`, `counts`, `present` | DELETE `/admin/demo` |

This is the same demo as Settings > Tools > Demo data.

- `seed-demo` works in short steps. Send `next_step` back as `step` until it is `null`. A step that was cut off goes on where it stopped, without doubles.
- `kinds` says how many of each, such as `{"members": 6, "posts": 10}`; `describe` lists the kinds. With BuddyNext Pro and Memberships on, `plans` adds two example plans to the pricing page, with demo members on them and no invoices.
- `people` are user ids of sample members who post, join and comment. Their accounts stay when the demo is removed. Points they earned in a rewards plugin stay too.
- `start_date` is the day of the oldest post. Nothing is dated in the future.
- While it builds, no email, push or webhook is sent, and no real member gets a notification.
- A finished demo is left alone: a second `seed-demo` answers that nothing was added. Two calls at the same moment: the second gets `409 buddynext_demo_busy`.
- `remove-demo` deletes what the demo made, with the comments and reactions others left on it. A demo plan that a real member is on by then stays. Photo files are deleted in the background, a few minutes later.

### Feed (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-feed/get-home-feed` | GET | `filter`, `per_page`, `cursor` | `items`, `next_cursor` | GET `/feed/home` |
| `buddynext-feed/create-post` | POST | `content`*, `space_id`, `privacy`, `members_only` | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | POST `/posts` |
| `buddynext-feed/update-post` | DELETE | `id`*, `content`, `privacy`, `members_only`, `confirm`* | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | PUT `/posts/{id}` |
| `buddynext-feed/delete-post` | DELETE | `id`*, `confirm`* | `deleted` | DELETE `/posts/{id}` |
| `buddynext-feed/list-comments` | GET | `object_type`*, `object_id`*, `per_page`, `page` | `items`, `total` | GET `/comments` |
| `buddynext-feed/add-comment` | POST | `object_type`*, `object_id`*, `content`*, `parent_id` | `id`, `user_id`, `object_type`, `object_id`, `content`, `author_name`, `created_at` | POST `/comments` |
| `buddynext-feed/delete-comment` | DELETE | `id`*, `confirm`* | `deleted` | DELETE `/comments/{id}` |
| `buddynext-feed/toggle-reaction` | POST | `object_type`*, `object_id`*, `emoji` | `has_reacted`, `emoji`, `count` | POST `/reactions/toggle` |
| `buddynext-feed/bookmark-post` | POST | `id`* | `bookmarked` | POST `/posts/{id}/bookmark` |
| `buddynext-feed/remove-bookmark` | DELETE | `id`*, `confirm`* | `bookmarked` | DELETE `/posts/{id}/bookmark` |
| `buddynext-feed/list-bookmarks` | GET | `expand`, `per_page`, `page` | `ids`, `items` | GET `/me/bookmarks` |
| `buddynext-feed/schedule-post` | POST | `content`*, `scheduled_at`* (UTC `Y-m-d H:i:s`), `space_id`, `privacy` | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | POST `/posts`. Registered only while Scheduled posts is on. |
| `buddynext-feed/list-scheduled-posts` | GET | `per_page`, `cursor` | `items`, `next_cursor` | GET `/me/scheduled-posts`. Registered only while Scheduled posts is on. |
| `buddynext-feed/get-my-draft` | GET | none | `payload` | GET `/me/drafts` |
| `buddynext-feed/announce` | POST | `content`*, `announcement_expires_at` (UTC `Y-m-d H:i:s`) | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | POST `/posts` with `type=announcement`. Registered only while Announcements is on. |
| `buddynext-feed/end-announcement` | DELETE | `id`*, `confirm`* | `ended` | POST `/feed/announcements/{id}/end`. Registered only while Announcements is on. |

### Notifications (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-notifications/list-notifications` | GET | `filter`, `per_page`, `cursor` | `items`, `next_cursor` | GET `/me/notifications` |
| `buddynext-notifications/get-unread-count` | GET | none | `count`, `by_tab` | GET `/me/notifications/unread-count` |
| `buddynext-notifications/mark-notification-read` | POST | `id`* | `read` | POST `/me/notifications/{id}/read` |
| `buddynext-notifications/mark-all-notifications-read` | POST | none | `read` | POST `/me/notifications/read-all` |

### Members (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-members/get-profile` | GET | `id`* | `user_id`, `display_name`, `avatar_url`, `follower_count`, `following_count`, `post_count`, `is_self`, `is_following` | GET `/users/{id}/profile` |
| `buddynext-members/search-members` | GET | `search`, `sort`, `per_page`, `cursor` | `items`, `next_cursor`, `total` | GET `/members` |
| `buddynext-members/update-my-profile` | DELETE | `display_name`, `fields` (field key => value), `confirm`* | `saved`, `errors`, `profile` | PUT `/me/profile` |
| `buddynext-members/follow-member` | POST | `id`* | `following`, `pending` | POST `/users/{id}/follow` |
| `buddynext-members/unfollow-member` | DELETE | `id`*, `confirm`* | `following` | DELETE `/users/{id}/follow` |
| `buddynext-members/send-connection-request` | POST | `id`*, `note` | `status` | POST `/users/{id}/connect` |
| `buddynext-members/accept-connection-request` | POST | `id`* | `status` | POST `/users/{id}/connect/accept` |
| `buddynext-members/decline-connection-request` | DELETE | `id`*, `confirm`* | `status` | POST `/users/{id}/connect/decline` |
| `buddynext-members/list-my-connections` | GET | `per_page`, `cursor` | `ids`, `total`, `next_cursor` | GET `/me/connections` |
| `buddynext-members/block-member` | DELETE | `id`*, `confirm`* | `blocked` | POST `/users/{id}/block` |
| `buddynext-members/mute-member` | POST | `id`* | `muted` | POST `/users/{id}/mute` |

### Spaces (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-spaces/list-spaces` | GET | `search`, `type`, `orderby`, `per_page`, `page` | `items`, `total`, `total_pages`, `page` | GET `/spaces` |
| `buddynext-spaces/list-my-spaces` | GET | `search`, `type`, `orderby`, `per_page`, `page` | `items`, `total`, `total_pages`, `page` | GET `/spaces` |
| `buddynext-spaces/get-space` | GET | `id`* | `id`, `name`, `slug`, `description`, `type`, `member_count`, `join_method`, `membership_status` | GET `/spaces/{id}` |
| `buddynext-spaces/join-space` | POST | `id`* | `joined`, `requested`, `message` | POST `/spaces/{id}/join` |
| `buddynext-spaces/leave-space` | DELETE | `id`*, `confirm`* | `left` | POST `/spaces/{id}/leave` |
| `buddynext-spaces/list-space-members` | GET | `id`*, `search`, `role`, `per_page`, `cursor` | `items`, `total` | GET `/spaces/{id}/members` |
| `buddynext-spaces/list-join-requests` | GET | `id`*, `per_page`, `page` | `items`, `total` | GET `/spaces/{id}/pending-requests` |
| `buddynext-spaces/approve-join-request` | POST | `id`*, `user_id`* | `approved` | POST `/spaces/{id}/members/{user_id}/approve` |
| `buddynext-spaces/decline-join-request` | DELETE | `id`*, `user_id`*, `confirm`* | `declined` | POST `/spaces/{id}/members/{user_id}/decline` |
| `buddynext-spaces/ban-member` | POST | `id`*, `user_id`*, `reason`, `confirm`* | `banned`, `space_id`, `user_id` | POST `/spaces/{id}/bans` |
| `buddynext-spaces/unban-member` | DELETE | `id`*, `user_id`*, `confirm`* | `banned`, `space_id`, `user_id` | DELETE `/spaces/{id}/bans/{user_id}` |
| `buddynext-spaces/change-member-role` | DELETE | `id`*, `user_id`*, `role`*, `confirm`* | `role` | PUT `/spaces/{id}/members/{user_id}/role` |
| `buddynext-spaces/invite-to-space` | POST | `id`*, `user_id` or `identifier` (@handle, username or email) | `invited` or `email_invited`, `message` | POST `/spaces/{id}/invite` |

### Moderation (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-moderation/list-reports` | GET | `space_id`, `object_type`, `reason`, `per_page`, `page` | `items`, `total` | GET `/reports/queue` |
| `buddynext-moderation/dismiss-report` | DELETE | `id`*, `confirm`* | `dismissed` | POST `/reports/{id}/dismiss` |
| `buddynext-moderation/remove-reported-content` | POST | `id`*, `confirm`* | `removed` | POST `/reports/{id}/remove` |
| `buddynext-moderation/suspend-member` | POST | `id`*, `reason`, `reason_code`, `note`, `duration_days`, `hide_posts`, `confirm`* | `suspension_id` | POST `/users/{id}/suspend` |
| `buddynext-moderation/lift-suspension` | DELETE | `id`*, `confirm`* | `suspended` | DELETE `/users/{id}/suspend` |
| `buddynext-moderation/list-appeals` | GET | `per_page`, `page` | `items`, `total` | GET `/appeals` |
| `buddynext-moderation/approve-appeal` | POST | `id`*, `note`, `confirm`* | `appeal_id`, `decision` | POST `/appeals/{id}/approve` |
| `buddynext-moderation/deny-appeal` | POST | `id`*, `note`, `confirm`* | `appeal_id`, `decision` | POST `/appeals/{id}/deny` |

### Search (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-search/search-community` | GET | `q`*, `type`, `space_id`, `per_page`, `page` | Without `type`: `grouped`, `results`. With `type`: `items`, `total` | GET `/search` |

### Hashtags (Free)

Registered only while Hashtags is on.

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-hashtags/list-trending-hashtags` | GET | `limit`, `hours` | `items` | GET `/hashtags/trending` |
| `buddynext-hashtags/follow-hashtag` | POST | `slug`* | `following`, `follower_count` | POST `/hashtags/{slug}/follow` |
| `buddynext-hashtags/unfollow-hashtag` | DELETE | `slug`*, `confirm`* | `following`, `follower_count` | DELETE `/hashtags/{slug}/follow` |

### Onboarding (Free)

Registered only while Onboarding is on.

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-onboarding/get-onboarding-status` | GET | none | `complete`, `step`, `total`, `steps`, `profile_fields` | GET `/me/onboarding` |

### Community overview (Free)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-community/get-overview` | GET | none | `members_total`, `members_new_today`, `active_spaces`, `posts_today`, `posts_yesterday`, `posts_pct`, `open_reports`, `urgent_reports`, `pending_joins` | GET `/community-admin/overview` |

### Membership (Pro)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-membership/list-plans` | GET | none | `items`, `total` | GET `/buddynext-pro/v1/membership/plans` |
| `buddynext-membership/list-my-subscriptions` | GET | none | `items`, `total` | GET `/buddynext-pro/v1/me/subscriptions` |
| `buddynext-membership/list-my-invoices` | GET | `per_page`, `cursor` | `items`, `next_cursor`, `total` | GET `/buddynext-pro/v1/me/invoices` |
| `buddynext-membership/list-member-subscriptions` | GET | `id`* | `items`, `total` | GET `/buddynext-pro/v1/users/{id}/subscriptions` |
| `buddynext-membership/grant-plan` | POST | `id`*, `tier_id`*, `expires_at` | `id` | POST `/buddynext-pro/v1/users/{id}/subscriptions` |
| `buddynext-membership/cancel-member-subscription` (stops the charges at the payment provider and ends access; no refund) | POST | `id`*, `sub_id`*, `confirm`* | `cancelled` | POST `/buddynext-pro/v1/users/{id}/subscriptions/{sub_id}/cancel` |
| `buddynext-membership/get-overview` | GET | none | `plans`, `paying_members`, `mrr`, `received_last_30_days` | GET `/buddynext-pro/v1/membership/overview` |

### Community email (Pro)

The broadcast abilities are registered only while Email broadcasts is on, the drip ones only while Drip sequences is on. Backing routes are under `/buddynext-pro/v1`.

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-email/create-broadcast-draft` | POST | `name`*, `subject`*, `body_html`*, `segment_filter` | `id`, `name`, `subject`, `status`, `scheduled_at` | POST `/broadcasts` (saves a draft, sends nothing) |
| `buddynext-email/schedule-broadcast` | DELETE | `id`*, `scheduled_at`* (ISO 8601, a time with no offset is UTC, must be in the future), `confirm`* | the same fields | PUT `/broadcasts/{id}` |
| `buddynext-email/get-broadcast-stats` | GET | `id`* | `total`, `queued`, `processed`, `by_status` | GET `/broadcasts/{id}/stats` |
| `buddynext-email/list-drip-sequences` | GET | none | `items`, `total` (`id`, `name`, `trigger`, `enabled`, `steps`) | GET `/drip-sequences` |
| `buddynext-email/enroll-in-drip` | POST | `id`*, `user_id`* | `enrolled` | POST `/drip-sequences/{id}/enroll` (a member already enrolled starts again) |

### Analytics (Pro)

Registered only while Analytics is on.

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-analytics/get-overview` | GET | none | `dau`, `wau`, `mau`, `growth` | GET `/buddynext-pro/v1/analytics/overview` |
| `buddynext-analytics/list-top-content` | GET | `object_type`, `limit` (1-50), `from` (Y-m-d) | `items` (`target_id`, `engagement`) | GET `/buddynext-pro/v1/analytics/content/top` |
| `buddynext-analytics/get-space-health` | GET | `space_id`*, `window_days` (1-365) | `joins`, `leaves`, `posts`, `net_members` | GET `/buddynext-pro/v1/analytics/spaces/{space_id}/health` |

### Moderation rules and member labels (Pro)

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-moderation/list-rules` | GET | `type` | `items` (`id`, `name`, `rule_type`, `enabled`) | GET `/buddynext-pro/v1/mod-rules`. Registered only while the moderation rules feature is on. |
| `buddynext-moderation/toggle-rule` | POST | `id`*, `enabled`* | `enabled` | POST `/buddynext-pro/v1/mod-rules/{id}/toggle`. Custom rules only. |
| `buddynext-members/list-labels` | GET | none | `items` (`id`, `slug`, `name`, `member_count`) | GET `/buddynext-pro/v1/labels`. Registered only while the member labels feature is on. |
| `buddynext-members/assign-label` | POST | `user_id`*, `slug`* | `assigned`, `label` | POST `/buddynext-pro/v1/users/{user_id}/labels/{slug}`. A label the member has stays as it is. |

## Annotations

Each ability declares four annotations, so a client can decide what to ask first:

- `readonly`: it only reads.
- `destructive`: it removes or overwrites something that was there, or takes away access. These abilities need `confirm: true` in the input and answer 400 without it.
- `idempotent`: repeating it changes nothing more.
- `open_world`: it reaches beyond the site. An email may go out (`invite-to-space`, `send-connection-request`, `suspend-member`, the appeal decisions, `enroll-in-drip`, `schedule-broadcast`) or a payment provider may be asked (`grant-plan`, `cancel-member-subscription`).

## Add your own

Register categories and abilities on the `buddynext_register_abilities` action. The action receives the shared `BuddyNext\Abilities\Registry`; Free and Pro both fill it the same way.

```php
add_action( 'buddynext_register_abilities', function ( \BuddyNext\Abilities\Registry $registry ) {
	$registry->add_category( 'my-addon', __( 'My add-on', 'my-addon' ), __( 'What it does.', 'my-addon' ) );

	$registry->add(
		'my-addon/get-space',
		array(
			'label'         => __( 'Read a Space', 'my-addon' ),
			'description'   => __( 'Returns one Space as the current user may see it.', 'my-addon' ),
			'category'      => 'my-addon',
			'input_schema'  => \BuddyNext\Abilities\Registry::input( array( 'id' => array( 'type' => 'integer' ) ), array( 'id' ) ),
			'output_schema' => \BuddyNext\Abilities\Registry::output( array( 'name' => array( 'type' => 'string' ) ) ),
			'readonly'      => true,
			'rest'          => array( 'GET', '/buddynext/v1/spaces/{id}' ),
		)
	);
} );
```

The `rest` pair names the route to run. Each `{key}` in the path is filled from the input and the remaining input goes as query (`GET`, `DELETE`) or body parameters. Optional keys: `fixed` (route parameters always sent, for example `mine => 1`), `list` (the route answers a bare list; the ability returns `{ items, total }`), `flatten` (an input key holding an object whose entries the route takes at the top level), `destructive`, `idempotent` and `open_world`. Leave `category` out to use `buddynext`. A `destructive` ability asks for `confirm` by itself. Back an ability with a route so the parity rule holds for it too.

The old `buddynext_abilities` filter is deprecated since 1.3.1 and no longer read. The 28 permission "adverts" it used to register (abilities that did nothing when run) are gone.

## Notes

- A guest, a member, a moderator and a Space owner cannot run any ability. They use the REST routes.
- Membership abilities appear only while BuddyNext Pro is active. They exist only while Monetization is on.
- The output schemas describe the fields a client can rely on; a route may return more.
