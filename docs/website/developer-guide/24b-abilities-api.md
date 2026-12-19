# Abilities API

**Free + Pro** - the Free plugin registers the community abilities; BuddyNext Pro adds the Membership, Community email and Analytics ones, plus moderation rules and member labels. Both need WordPress 6.9 or newer, where the Abilities API is part of core. On older WordPress nothing is registered and nothing breaks.

An ability is a named action that an assistant, an automation or another plugin can discover and run: "read my home feed", "approve this join request", "suspend this member". Each one has a label, a plain description, an input schema, an output schema and a permission check, all readable from a REST endpoint. The abilities are grouped into categories, listed below.

This is different from the permission keys on the Roles screen (`buddynext-feed/create-post` and the like). Those say who is allowed to do something and are edited by the site owner; they are not abilities. An ability is something you can run.

## Contract

| Fact | Detail |
|---|---|
| Names | `buddynext-<domain>/<outcome>`, for example `buddynext-spaces/join-space`. |
| Categories | `buddynext-feed`, `buddynext-notifications`, `buddynext-members`, `buddynext-spaces`, `buddynext-moderation`, `buddynext-search`, `buddynext-hashtags`, `buddynext-onboarding` and `buddynext-community` (Free); `buddynext-membership`, `buddynext-email` and `buddynext-analytics` (Pro). Pro also adds abilities to `buddynext-moderation` and `buddynext-members`. |
| Discovery | `GET /wp-json/wp-abilities/v1/abilities` lists them, `GET /wp-json/wp-abilities/v1/abilities/{name}` describes one, `GET /wp-json/wp-abilities/v1/categories` lists the categories. Every BuddyNext ability is exposed to REST (`show_in_rest`). |
| Running | `/wp-json/wp-abilities/v1/abilities/{name}/run`. The HTTP verb follows the ability's annotations: `GET` for read-only abilities, `DELETE` for destructive and idempotent ones, `POST` for the rest. |
| Authentication | The same as the rest of WordPress REST: the browser cookie with an `X-WP-Nonce` header, or an Application Password over HTTP Basic auth. An assistant acts as the member whose credentials it holds. |
| Backed by | The BuddyNext REST route that already does the job (the last column of the tables below). |

## One answer, whichever door

An ability never has its own copy of a rule. Running one dispatches the matching REST route inside WordPress, as the signed-in user, so the route's argument checks, its permission check and every gate that sits in front of the REST API all apply unchanged: the private-community gate, a membership hold, a suspension, a hidden Space, the member-visibility rules that hide blocked, suspended or opted-out members. The consequence is the parity rule:

> An ability gives each viewer exactly the REST answer. For a guest, a member and a blocked member, running the ability and calling the route return the same data or the same refusal, with the same error code and status.

The permission answer follows the same rule. "May this viewer run it?" is asked by the route's own permission check, and that check asks the question the action asks: the post's author or a moderator for an edit, the Space team for a join request, the role an owner raised on Roles & Capabilities, and whether the feature behind it (Comments, Reactions, Bookmarks) is switched on. A viewer who is told "permitted" is not then refused with a 403 for who they are or what is switched off. An ability whose module is off refuses at permission time with the module's own error (`comments_disabled`, `reactions_disabled`, `bookmarks_disabled`). What only the run can know (a full or paid Space, a post that was deleted a moment ago, the member you may not outrank) is still answered when the ability runs.

So an assistant can never read more than the member could read in the app, and never write what the member could not write. A refusal comes back as the route's own error (`code`, `message`, `data.status`), including the suspended-member refusal with its `appeal_url`. The permission check that `wp-abilities/v1` runs before execution uses the route's own permission callback and fails closed: if the route cannot be matched, the ability is refused.

## Call one

Discover what a client may run:

```bash
curl -s -u "ada:APP-PASSWORD-HERE" \
  "https://example.com/wp-json/wp-abilities/v1/abilities?category=buddynext-spaces"
```

Run a read-only ability with `GET`, passing each input property as `input[name]=value` in the query string:

```bash
curl -s -u "ada:APP-PASSWORD-HERE" -G \
  "https://example.com/wp-json/wp-abilities/v1/abilities/buddynext-spaces/list-spaces/run" \
  --data-urlencode 'input[search]=design' --data-urlencode 'input[per_page]=5'
```

Run a write ability with `POST`, passing the input inside an `input` key of the JSON body:

```bash
curl -s -u "ada:APP-PASSWORD-HERE" -X POST \
  "https://example.com/wp-json/wp-abilities/v1/abilities/buddynext-spaces/join-space/run" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"id":12}}'
```

A destructive, idempotent ability such as `buddynext-feed/delete-post` is run with `DELETE` and the input in the `input[name]=value` query parameters. An ability with no required input may be run with no `input` at all.

The input is validated against the ability's schema before anything runs (unknown properties are refused), and a failure answers `400` with the validation message. An ability that the current user may not run answers `403`.

### Lists

A list ability returns `{ "items": [...], "total": N }`, or `{ "items": [...], "next_cursor": "..." }` for cursor-paged lists. Pass `next_cursor` back as `cursor` for the next page. `total` is present when the route reports one.

### Assistants and MCP clients

Any client that can read `/wp-abilities/v1` can list and run these abilities: a script, a WordPress plugin calling `wp_get_ability( 'buddynext-spaces/join-space' )->execute( array( 'id' => 12 ) )` (which runs as the current user), or an assistant bridge that exposes WordPress abilities as tools. BuddyNext does not ship a Model Context Protocol server and does not mark its abilities for one; connecting an MCP client is the job of the bridge you install, which decides which abilities to publish.

## The abilities

`*` marks a required input. The Verb column is the HTTP verb that runs the ability on `/wp-abilities/v1`. "Backing route" is relative to `/wp-json/buddynext/v1` (the Pro ones are written in full).

### Feed (Free)

Category `buddynext-feed`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-feed/get-home-feed` | GET | `filter`, `per_page`, `cursor` | `items`, `next_cursor` | Any signed-in member. | GET `/feed/home` |
| `buddynext-feed/create-post` | POST | `content`*, `space_id`, `privacy`, `members_only` | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | A signed-in member who may post (a Space post needs the Space post permission); posting rules apply. | POST `/posts` |
| `buddynext-feed/update-post` | POST | `id`*, `content`, `privacy`, `members_only` | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | The post author while the edit window is open, the owner or a moderator of the Space the post is in, a site administrator, or a role granted "Edit anyone's post" (administrators by default; a community moderator is not). | PUT `/posts/{id}` |
| `buddynext-feed/delete-post` | DELETE | `id`* | `deleted` | The post author, a site administrator, a community moderator, or a role granted "Delete anyone's post". A Space moderator is refused unless they also hold one of those. | DELETE `/posts/{id}` |
| `buddynext-feed/list-comments` | GET | `object_type`*, `object_id`*, `per_page`, `page` | `items`, `total` | Anyone who may read the post. | GET `/comments` |
| `buddynext-feed/add-comment` | POST | `object_type`*, `object_id`*, `content`*, `parent_id` | `id`, `user_id`, `object_type`, `object_id`, `content`, `author_name`, `created_at` | A signed-in member who may comment. | POST `/comments` |
| `buddynext-feed/delete-comment` | DELETE | `id`* | `deleted` | The comment author, a site administrator, or a community moderator. A Space moderator is refused. | DELETE `/comments/{id}` |
| `buddynext-feed/toggle-reaction` | POST | `object_type`*, `object_id`*, `emoji` | `has_reacted`, `emoji`, `count` | A signed-in member, with Reactions on. | POST `/reactions/toggle` |
| `buddynext-feed/bookmark-post` | POST | `id`* | `bookmarked` | A signed-in member, with Bookmarks on. | POST `/posts/{id}/bookmark` |
| `buddynext-feed/remove-bookmark` | POST | `id`* | `bookmarked` | A signed-in member. | DELETE `/posts/{id}/bookmark` |
| `buddynext-feed/list-bookmarks` | GET | `expand`, `per_page`, `page` | `ids`, `items` | A signed-in member. | GET `/me/bookmarks` |
| `buddynext-feed/schedule-post` | POST | `content`*, `scheduled_at`* (UTC `Y-m-d H:i:s`), `space_id`, `privacy` | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | A signed-in member who may post and holds the schedule-post permission (members by default). Registered only while Scheduled posts is on. | POST `/posts` |
| `buddynext-feed/list-scheduled-posts` | GET | `per_page`, `cursor` | `items`, `next_cursor` | A signed-in member (their own). Registered only while Scheduled posts is on. | GET `/me/scheduled-posts` |
| `buddynext-feed/get-my-draft` | GET | none | `payload` | A signed-in member (their own). | GET `/me/drafts` |
| `buddynext-feed/announce` | POST | `content`*, `announcement_expires_at` (UTC `Y-m-d H:i:s`) | `id`, `user_id`, `type`, `content`, `privacy`, `status`, `comment_count`, `created_at` | A role holding the announce permission (community admins by default). Registered only while Announcements is on. | POST `/posts` with `type=announcement` |
| `buddynext-feed/end-announcement` | POST | `id`* | `ended` | A role holding the announce permission. Registered only while Announcements is on. | POST `/feed/announcements/{id}/end` |

### Notifications (Free)

Category `buddynext-notifications`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-notifications/list-notifications` | GET | `filter`, `per_page`, `cursor` | `items`, `next_cursor` | A signed-in member (their own). | GET `/me/notifications` |
| `buddynext-notifications/get-unread-count` | GET | none | `count`, `by_tab` | A signed-in member (their own). | GET `/me/notifications/unread-count` |
| `buddynext-notifications/mark-notification-read` | POST | `id`* | `read` | A signed-in member (their own). | POST `/me/notifications/{id}/read` |
| `buddynext-notifications/mark-all-notifications-read` | POST | none | `read` | A signed-in member (their own). | POST `/me/notifications/read-all` |

### Members (Free)

Category `buddynext-members`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-members/get-profile` | GET | `id`* | `user_id`, `display_name`, `avatar_url`, `follower_count`, `following_count`, `post_count`, `is_self`, `is_following` | Anyone the profile is visible to. | GET `/users/{id}/profile` |
| `buddynext-members/search-members` | GET | `search`, `sort`, `per_page`, `cursor` | `items`, `next_cursor`, `total` | Anyone who may open the directory. | GET `/members` |
| `buddynext-members/update-my-profile` | POST | `display_name` | `saved`, `errors`, `profile` | A signed-in member (their own profile). | PUT `/me/profile` |
| `buddynext-members/follow-member` | POST | `id`* | `following`, `pending` | A signed-in member. | POST `/users/{id}/follow` |
| `buddynext-members/unfollow-member` | POST | `id`* | `following` | A signed-in member. | DELETE `/users/{id}/follow` |
| `buddynext-members/send-connection-request` | POST | `id`*, `note` | `status` | A signed-in member who may connect. | POST `/users/{id}/connect` |
| `buddynext-members/accept-connection-request` | POST | `id`* | `status` | The member who received the request. | POST `/users/{id}/connect/accept` |
| `buddynext-members/decline-connection-request` | POST | `id`* | `status` | The member who received the request. | POST `/users/{id}/connect/decline` |
| `buddynext-members/list-my-connections` | GET | `per_page`, `cursor` | `ids`, `total`, `next_cursor` | A signed-in member. | GET `/me/connections` |
| `buddynext-members/block-member` | DELETE | `id`* | `blocked` | A signed-in member. | POST `/users/{id}/block` |
| `buddynext-members/mute-member` | POST | `id`* | `muted` | A signed-in member. | POST `/users/{id}/mute` |

### Spaces (Free)

Category `buddynext-spaces`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-spaces/list-spaces` | GET | `search`, `type`, `orderby`, `per_page`, `page` | `items`, `total`, `total_pages`, `page` | Anyone the Spaces directory is open to. | GET `/spaces` |
| `buddynext-spaces/list-my-spaces` | GET | `search`, `type`, `orderby`, `per_page`, `page` | `items`, `total`, `total_pages`, `page` | A signed-in member. A guest request runs and gets an empty list, the same as the REST route. | GET `/spaces` |
| `buddynext-spaces/get-space` | GET | `id`* | `id`, `name`, `slug`, `description`, `type`, `member_count`, `join_method`, `membership_status` | Anyone. A private Space shows its name and type to guests; its content and member list stay members-only. | GET `/spaces/{id}` |
| `buddynext-spaces/join-space` | POST | `id`* | `joined`, `requested`, `message` | A signed-in member who may join. | POST `/spaces/{id}/join` |
| `buddynext-spaces/leave-space` | POST | `id`* | `left` | A member of the Space (not its owner). | POST `/spaces/{id}/leave` |
| `buddynext-spaces/list-space-members` | GET | `id`*, `search`, `role`, `per_page`, `cursor` | `items`, `total` | Members of the Space and site administrators. A guest or non-member is refused for a private Space. | GET `/spaces/{id}/members` |
| `buddynext-spaces/list-join-requests` | GET | `id`*, `per_page`, `page` | `items`, `total` | The Space owner, a Space moderator, or a site administrator. A community moderator without a Space role is refused. | GET `/spaces/{id}/pending-requests` |
| `buddynext-spaces/approve-join-request` | POST | `id`*, `user_id`* | `approved` | The Space owner, a Space moderator, or a site administrator. | POST `/spaces/{id}/members/{user_id}/approve` |
| `buddynext-spaces/decline-join-request` | POST | `id`*, `user_id`* | `declined` | The Space owner, a Space moderator, or a site administrator. | POST `/spaces/{id}/members/{user_id}/decline` |
| `buddynext-spaces/ban-member` | POST | `id`*, `user_id`*, `reason` | `banned`, `space_id`, `user_id` | The Space owner, a Space moderator, or a site moderator. | POST `/spaces/{id}/bans` |
| `buddynext-spaces/unban-member` | POST | `id`*, `user_id`* | `banned`, `space_id`, `user_id` | The Space owner, a Space moderator, or a site moderator. | DELETE `/spaces/{id}/bans/{user_id}` |
| `buddynext-spaces/change-member-role` | POST | `id`*, `user_id`*, `role`* | `role` | The Space owner or a site administrator. A Space moderator is refused. | PUT `/spaces/{id}/members/{user_id}/role` |
| `buddynext-spaces/invite-to-space` | POST | `id`*, `user_id` or `identifier` (@handle, username or email) | `invited` or `email_invited`, `message` | The Space owner, or a Space moderator where the Space lets moderators invite. | POST `/spaces/{id}/invite` |

### Moderation (Free)

Category `buddynext-moderation`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-moderation/list-reports` | GET | `space_id`, `object_type`, `reason`, `per_page`, `page` | `items`, `total` | A community moderator or administrator sees every report. A Space owner or Space moderator sees the reports from their own Spaces. Everyone else is refused. | GET `/reports/queue` |
| `buddynext-moderation/dismiss-report` | POST | `id`* | `dismissed` | A community moderator, a site administrator, or the owner or a moderator of the Space the report came from. A report outside any Space needs a community moderator or administrator. | POST `/reports/{id}/dismiss` |
| `buddynext-moderation/remove-reported-content` | POST | `id`* | `removed` | A community moderator, a site administrator, or the owner or a moderator of the Space the report came from. A report outside any Space needs a community moderator or administrator. | POST `/reports/{id}/remove` |
| `buddynext-moderation/suspend-member` | POST | `id`*, `reason`, `reason_code`, `note`, `duration_days`, `hide_posts` | `suspension_id` | A community moderator, who must set a duration, or a site administrator, who may also suspend with no end date. | POST `/users/{id}/suspend` |
| `buddynext-moderation/lift-suspension` | POST | `id`* | `suspended` | A community moderator or a site administrator. | DELETE `/users/{id}/suspend` |
| `buddynext-moderation/list-appeals` | GET | `per_page`, `page` | `items`, `total` | A site administrator. | GET `/appeals` |
| `buddynext-moderation/approve-appeal` | POST | `id`*, `note` | `appeal_id`, `decision` | A site administrator. | POST `/appeals/{id}/approve` |
| `buddynext-moderation/deny-appeal` | POST | `id`*, `note` | `appeal_id`, `decision` | A site administrator. | POST `/appeals/{id}/deny` |

### Search (Free)

Category `buddynext-search`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-search/search-community` | GET | `q`*, `type`, `space_id`, `per_page`, `page` | Without `type`: `grouped`, `results`. With `type`: `items`, `total` | Anyone the community is open to; results are only what the viewer may see. | GET `/search` |

### Hashtags (Free)

Category `buddynext-hashtags`. Registered only while Hashtags is on.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-hashtags/list-trending-hashtags` | GET | `limit`, `hours` | `items` | Anyone the community is open to. | GET `/hashtags/trending` |
| `buddynext-hashtags/follow-hashtag` | POST | `slug`* | `following`, `follower_count` | A signed-in member. | POST `/hashtags/{slug}/follow` |
| `buddynext-hashtags/unfollow-hashtag` | POST | `slug`* | `following`, `follower_count` | A signed-in member. | DELETE `/hashtags/{slug}/follow` |

### Onboarding (Free)

Category `buddynext-onboarding`. Registered only while Onboarding is on.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-onboarding/get-onboarding-status` | GET | none | `complete`, `step`, `total`, `steps`, `profile_fields` | A signed-in member (their own). | GET `/me/onboarding` |

### Community overview (Free)

Category `buddynext-community`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-community/get-overview` | GET | none | `members_total`, `members_new_today`, `active_spaces`, `posts_today`, `posts_yesterday`, `posts_pct`, `open_reports`, `urgent_reports`, `pending_joins` | A moderator or community admin (the Community Admin panel gate). | GET `/community-admin/overview` |

### Membership (Pro)

Category `buddynext-membership`.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-membership/list-plans` | GET | none | `items`, `total` | Anyone the plans route is open to. | GET `/buddynext-pro/v1/membership/plans` |
| `buddynext-membership/list-my-subscriptions` | GET | none | `items`, `total` | A signed-in member (their own). | GET `/buddynext-pro/v1/me/subscriptions` |
| `buddynext-membership/list-my-invoices` | GET | `per_page`, `cursor` | `items`, `next_cursor`, `total` | A signed-in member (their own). | GET `/buddynext-pro/v1/me/invoices` |
| `buddynext-membership/list-member-subscriptions` | GET | `id`* | `items`, `total` | A site administrator. | GET `/buddynext-pro/v1/users/{id}/subscriptions` |
| `buddynext-membership/grant-plan` | POST | `id`*, `tier_id`*, `expires_at` | `id` | A site administrator. | POST `/buddynext-pro/v1/users/{id}/subscriptions` |
| `buddynext-membership/cancel-member-subscription` | POST | `id`*, `sub_id`* | `cancelled` | A site administrator. | POST `/buddynext-pro/v1/users/{id}/subscriptions/{sub_id}/cancel` |
| `buddynext-membership/get-overview` | GET | none | `plans`, `paying_members`, `mrr`, `received_last_30_days` | A site administrator. | GET `/buddynext-pro/v1/membership/overview` |

### Community email (Pro)

Category `buddynext-email`. The broadcast abilities are registered only while Email broadcasts is on, the drip ones only while Drip sequences is on. All are for the site owner. Backing routes are under `/buddynext-pro/v1`.

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-email/create-broadcast-draft` | POST | `name`*, `subject`*, `body_html`*, `segment_filter` | `id`, `name`, `subject`, `status`, `scheduled_at` | POST `/broadcasts` (saves a draft, sends nothing) |
| `buddynext-email/schedule-broadcast` | POST | `id`*, `scheduled_at`* (ISO 8601, a time with no offset is UTC, must be in the future) | the same fields | PUT `/broadcasts/{id}` |
| `buddynext-email/get-broadcast-stats` | GET | `id`* | `total`, `queued`, `processed`, `by_status` | GET `/broadcasts/{id}/stats` |
| `buddynext-email/list-drip-sequences` | GET | none | `items`, `total` (`id`, `name`, `trigger`, `enabled`, `steps`) | GET `/drip-sequences` |
| `buddynext-email/enroll-in-drip` | POST | `id`*, `user_id`* | `enrolled` | POST `/drip-sequences/{id}/enroll` (a member already enrolled starts again) |

### Analytics (Pro)

Category `buddynext-analytics`. Registered only while Analytics is on.

| Ability | Verb | Input (`*` required) | Returns | Who may run it | Backing route |
|---|---|---|---|---|---|
| `buddynext-analytics/get-overview` | GET | none | `dau`, `wau`, `mau`, `growth` | Site owner. | GET `/buddynext-pro/v1/analytics/overview` |
| `buddynext-analytics/list-top-content` | GET | `object_type`, `limit` (1-50), `from` (Y-m-d) | `items` (`target_id`, `engagement`) | Site owner. | GET `/buddynext-pro/v1/analytics/content/top` |
| `buddynext-analytics/get-space-health` | GET | `space_id`*, `window_days` (1-365) | `joins`, `leaves`, `posts`, `net_members` | The Space's owner and moderators, and the site owner. | GET `/buddynext-pro/v1/analytics/spaces/{space_id}/health` |

### Moderation rules and member labels (Pro)

These join the `buddynext-moderation` and `buddynext-members` categories. Site owner only.

| Ability | Verb | Input (`*` required) | Returns | Backing route |
|---|---|---|---|---|
| `buddynext-moderation/list-rules` | GET | `type` | `items` (`id`, `name`, `rule_type`, `enabled`) | GET `/buddynext-pro/v1/mod-rules`. Registered only while the moderation rules feature is on. |
| `buddynext-moderation/toggle-rule` | POST | `id`*, `enabled`* | `enabled` | POST `/buddynext-pro/v1/mod-rules/{id}/toggle`. Custom rules only. |
| `buddynext-members/list-labels` | GET | none | `items` (`id`, `slug`, `name`, `member_count`) | GET `/buddynext-pro/v1/labels`. Registered only while the member labels feature is on. |
| `buddynext-members/assign-label` | POST | `user_id`*, `slug`* | `assigned`, `label` | POST `/buddynext-pro/v1/users/{user_id}/labels/{slug}`. A label the member has stays as it is. |

## Annotations

Each ability declares three annotations that a client can use to decide whether to ask first: `readonly` (it only reads), `destructive` (it removes or overwrites data) and `idempotent` (repeating it changes nothing more). The destructive abilities are `delete-post`, `delete-comment`, `block-member`, `ban-member`, `remove-reported-content`, `suspend-member` and `cancel-member-subscription`. A client should confirm with the member before running one.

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

The `rest` pair names the route to run. Each `{key}` in the path is filled from the input and the remaining input goes as query (`GET`, `DELETE`) or body parameters. Optional keys: `fixed` (route parameters always sent, for example `mine => 1`), `list` (the route answers a bare list; the ability returns `{ items, total }`), `destructive` and `idempotent`. Back an ability with a route so the parity rule holds for it too.

The old `buddynext_abilities` filter is deprecated since 1.3.1 and no longer read. The 28 permission "adverts" it used to register (abilities that did nothing when run) are gone.

## Notes

- Abilities need an authenticated request to do anything for a member. A guest request can run only what the route itself allows guests to do.
- Membership abilities appear only while BuddyNext Pro is active. The write ones (grant, cancel) and the overview are for site administrators.
- The output schemas describe the fields a client can rely on; a route may return more.
