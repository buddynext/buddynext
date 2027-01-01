# Integration Bridges (Layer 1)

The bridge layer is how BuddyNext connects to optional companion plugins (Jetonomy forums, MediaVerse media + DM, wb-gamification, WP Career Board) and the host theme. Each bridge is an adapter class under `includes/Bridges/` that translates a companion's hooks and data into BuddyNext surfaces - and stays completely inert when the companion is not installed. This page is for developers writing a new bridge, theming a bridged surface, or extending one of the existing integrations.

![A Space home enriched by a companion bridge - the Layer 1 adapter pattern documented on this page](../images/space-home.webp)

![Direct messaging, a bridged MediaVerse surface the integration-bridge layer connects](../images/direct-messaging.webp)

## Overview / Contract

A bridge is a thin, one-directional adapter. The rules every BuddyNext bridge follows:

1. **One class per companion, `Bridge` suffix.** Adapter classes live in `includes/Bridges/` and are named `{Companion}Bridge` (for example `JetonomyBridge`). A companion that also needs to mirror inbound notifications ships a paired `{Companion}BridgeListener` implementing `BuddyNext\Contracts\ListenerInterface`.
2. **Self-guarding at hook time, not load time.** Every bridge's entry method (`init()` for adapters, `register()` for listeners) bails immediately with a `class_exists()` / `function_exists()` check against the companion. Nothing is registered on a site that does not run the companion, so no hooks are wasted and no fatals occur on activation-order differences.
3. **Loaded on a single seam after everyone else has booted.** Bridges are wired on `buddynext_load_bridges`, which BuddyNext fires at `plugins_loaded:25` - after BuddyNext itself (priority 15) and after Pro companions like Jetonomy Pro and MediaVerse Pro (priority 20). Activation order between BuddyNext and a companion therefore never matters.
4. **Gated per aspect, not by a master switch.** Bridges are wired unconditionally. Each surface a bridge adds checks the owner's per-aspect Integration Settings toggle (`buddynext_integration_enabled( '{key}', '{aspect}' )`, aspects such as `nav`, `feed`, `main_feed` and `search`, all default-on). Turning an aspect off in Integration Settings disables that surface even when the companion is active. There is no separate Features-tab switch for bridges.
5. **BuddyNext owns companion table access.** When a bridge needs companion data (for example Jetonomy's `jt_posts` / `jt_replies`), the bridge class is the only place that reads those tables - templates and services never reach into a companion's schema directly.

### How bridges are wired

```php
// includes/Core/Plugin.php - fired at plugins_loaded:25
do_action( 'buddynext_load_bridges' );

add_action( 'buddynext_load_bridges', function (): void {
    // Theme bridge - always wired (it self-guards on the active template).
    ( new BuddyXBridge() )->init();

    // Integration bridges are wired unconditionally; each self-guards on its
    // companion, and its surfaces check buddynext_integration_enabled().
    $wpmediaverse = new WPMediaVerseBridge();
    $wpmediaverse->init_dm_gates();   // DM safety gates, never behind a toggle.
    $wpmediaverse->init();

    ( new GamificationBridge() )->init();
    ( new \BuddyNext\Profile\GamificationAchievements() )->register();
    ( new \BuddyNext\Profile\GamificationPoints() )->register();
    ( new \BuddyNext\Profile\GamificationKudos() )->register();

    ( new JetonomyBridge() )->init();
    ( new MemberBlogBridge() )->init();
} );
```

A third-party bridge attaches the same way - hook `buddynext_load_bridges` and wire your own adapter inside a `class_exists` / `defined` guard.

### Bridge -> companion -> key seams

| Bridge | Companion | Guard (active when) | Integration key | Key seams |
|---|---|---|---|---|
| `JetonomyBridge` | Jetonomy (forums) | `class_exists( 'Jetonomy\Jetonomy' )` | `jetonomy` | `jetonomy_after_create_post`, `jetonomy_after_delete_post`, `jetonomy_post_publish_transition`, `jetonomy_reply_publish_transition` (consume); `buddynext_rail_items`, `buddynext_register_nav`, `buddynext_context_nav`, `buddynext_hashtag_related_discussions` (provide); REST `POST /spaces/{id}/forum` |
| `WPMediaVerseBridge` | MediaVerse (media + DM engine) | `class_exists( 'WPMediaVerse\Core\Plugin' )` | `wpmediaverse` | `mvs_buddynext_active`, `mvs_can_send_message`, `mvs_dm_denial_reason`, `mvs_user_profile_url`, `mvs_message_sent`, `mvs_favorite_toggled`, `mvs_comment_created`, `mvs_user_followed/unfollowed` (consume); fires `buddynext_dm_sent` / `buddynext_dm_received` |
| `GamificationBridge` | wb-gamification | per-surface `function_exists( 'wb_gam_*' )` checks | `gamification` | Consumes `wb_gam_badge_shared` to post a credential-badge feed activity when the member shares the badge (with its artwork and description). Point awards for BuddyNext activity are owned by the wb-gamification plugin's own `integrations/buddynext.php` manifest, not this bridge. |
| `CareerBoardBridge` (registered in Pro) | WP Career Board (`wp-career-board`) | `defined( 'WCB_VERSION' )` guard inside the bridge | `careerboard` | `wcb_job_created`, `wcb_job_expired`, `wcbp_resume_published`, `wcb_notification_created` (consume) -> `bn_search_index` (`object_type='job'`) + `bn_notifications`; pure inbound listener |
| `ListoraBridge` (registered in Pro) | WB Listora (business listings) | `defined( 'WB_LISTORA_VERSION' )` guard inside the bridge | `listora` | `transition_post_status`, `before_delete_post` (consume) -> `bn_search_index` (`object_type='listing'`) + feed `listing` cards via `IntegrationActivity`; no notification mirror yet (WB Listora has no creation hook to mirror from) |
| `MemberBlogBridge` | WB Member Blog (front-end publishing) | `defined( 'BUDDYPRESS_MEMBER_BLOG_VERSION' )`, checked lazily per surface, not at hook time | `blog` (shares the `feed` aspect Free's `BlogPostListener` already registers) | Merges the `nav` aspect onto the shared `blog` registry entry (offered with or without Member Blog; without it the entry declares `has_profile_panel => false` and a `nav_hint`, because the switch then only governs the composer's Article tab); adds an "Articles" profile tab + REST via `MemberBlogRestController`; consumes no companion hook - the feed side is generic site tracking, not this bridge |
| `LearnomyBridge` (registered in Pro) | Learnomy | `defined( 'LEARNOMY_VERSION' )` guard inside the bridge | `learnomy` | `learnomy_certificate_issued`, `learnomy_course_completed`, `learnomy_certificate_expired`, `learnomy_certificate_revoked` (consume) -> outcome feed cards |
| `EventonomyBridge` (registered in Pro) | Eventonomy | `defined( 'EVENTONOMY_VERSION' )` guard inside the bridge | `eventonomy` | `evnm_after_create_event`, `evnm_after_create_rsvp`, `evnm_event_status_changed` (consume) -> space-scoped feed cards + search |
| `BuddyXBridge` | BuddyX theme | `'buddyx'` or `'buddyx-pro'` is the active template | always wired | `buddyx_is_full_width_page` (provide) so plugin pages escape the theme's `.container` wrapper |
| `PwaService` (PWA, not a companion bridge) | none (first-party) | always wired | n/a | Serves the web-app manifest + service worker; opt-out filter `buddynext_pwa_register_sw` |

### Narrowing search rows and Explore cards for the viewer (1.3.1)

A partner item that only some people may open (an Eventonomy event for the members of one Space) is indexed with the visibility BuddyNext understands, `private` plus its `space_id`, so only that Space's members match it. The owner of the type then has the last word per viewer, because a member of the Space can still be held, suspended or off the plan:

```php
add_filter( 'buddynext_search_viewable_ids', function ( $viewable, string $type, array $ids, int $viewer ) {
	if ( 'event' !== $type ) {
		return $viewable; // null = no opinion.
	}
	return my_plugin_ids_the_viewer_may_open( $ids, $viewer ); // One read for the whole page.
}, 10, 4 );
```

`SearchService::search()` calls it once per type per page after the index and post-audience gates. The answer can only narrow: ids that were not on the page are ignored, and every dropped row also leaves `total`, so results, suggestions and counts agree.

Typed cards are judged for the viewer in the same way. The cached Explore deck holds the partner's snapshot, so `buddynext_explore_deck_posts( array $posts, int $viewer )` runs after the cache, once per page, with every typed card keyed by position. A partner replaces `link_meta` with what the viewer may see (Eventonomy returns a teaser: title, date, the Space and its join state, no RSVP or counts) and leaves a key out to drop a card whose item is gone. The REST feed item filter returns the same shape, so the page and the app agree. The join button of a Space is the shared `parts/space-join-action.php`, fed by `SpaceMemberService::join_state()`.

### Typed cards on the feed and on Explore

A bridge that publishes a feed activity (`IntegrationActivity::publish()` with its own `$type`) registers that type once, and the feed card and the Explore card both read it:

```php
add_filter(
	'buddynext_integration_card_types',
	static function ( array $types ): array {
		$types['recipe'] = array(
			'label'       => __( 'Recipe', 'my-plugin' ),
			'icon'        => 'book-open',
			'integration' => 'my-plugin', // Since 1.3.6: your key on buddynext_integrations.
		);
		return $types;
	}
);

add_filter(
	'buddynext_render_post_body_recipe',
	static function ( $html, $args ) {
		return \BuddyNext\Feed\IntegrationActivity::render_bridge_card( (array) $args );
	},
	10,
	2
);
```

Registering the type also puts it in the **Show** menu members use to narrow a feed, in the Community Admin activity filter and in the app's `card_filters`. With `integration` set, the owner gets a **Show in the main feed** switch for it: switched off, the cards leave Home and Explore but stay under their own filter, in Spaces and on profiles. Your bridge has nothing to check. Use the `feed` aspect, as before, to decide whether to publish at all.

- **Since 1.2.6.** `render_bridge_card( $args, $icon = '', $label = '' )` takes the registered label and icon when you leave them out.
- **Explore uses the stored card details.** A registered type gets an Explore card with the type label and icon, cover (`image`), title, description, and for events a date tile (`month`, `day`) and place (`city`). An unregistered type shows the plain text teaser.
- **Details resolved at render time** (per viewer, or for cards stored before a field existed) come from `buddynext_integration_card_preview( array $meta, string $type )`. MediaVerse uses it for the viewer-gated title and cover, WB Gamification for the artwork and description of badges shared before 1.2.6.
- **Check both surfaces when you add a type.** A new bridge activity is not done until its feed card and its Explore card are both reviewed.
- **Older untyped cards are adopted.** Before a bridge passed a type, its cards were stored as `link`. Since 1.3.0, `publish()`, `remove()`, `withdraw()`, `restore()`, `refresh()` and `rewrite()` find such a card by its URL and retype it to the type you pass, so an update or delete reaches it and a re-publish does not duplicate it. A member's own link post is never touched. The signatures are unchanged.

## Version floors and the staleness gate

A bridge is written against a specific version of its partner. Two failure modes follow: the partner can be **older** than a seam the bridge needs (the seam silently no-ops), or **newer** than the version the bridge was built for (the bridge may not use the partner's newest capabilities and can drift toward broken). Both are surfaced instead of left to rot.

Each bridge declares two version fields in its `buddynext_integrations` registry entry, both normalized null-safe by `IntegrationRegistry::all()` (Pro suite bridges declare them via `AbstractSuitePanelProvider::integration_min_version()` / `integration_tested_version()`):

- **`min_version`** - the floor below which the bridge's wired seams no-op. Declared per bridge (there is no central map).
- **`floor_disables`** (optional, `bool`) - set it when below `min_version` the whole bridge is off, not just one seam. Integration Settings then tells the owner that the feature needs `min_version` or newer and that their data is kept (for Jetonomy: "Discussions need Jetonomy %s or newer. Update Jetonomy to turn them on; your forums and posts are kept."); without it the notice is the general "Update to %s or newer to enable every feature this integration offers." `JetonomyBridge` sets both: `MIN_VERSION` is `2.1.0`, `JetonomyBridge::usable()` is true only when Jetonomy is active at or above it, and below it the bridge registers only its registry entry, so no forum is made or linked, there is no tab and nothing is mirrored.
- **`tested_version`** - the partner release the bridge was last built and verified against.
- **`feature_versions`** (optional) - a map of feature label to the partner version that feature needs, for features newer than the floor (Pro suite bridges: `integration_feature_versions()`). The bridge stays on below such a version; the feature must detect the partner API it needs, and Integration Settings and `wp buddynext bridge-status` name each feature the installed partner is too old for (`IntegrationRegistry::features_needing_update()`). Prefer this to raising `min_version`, which switches every seam off.

Bump `tested_version` once per release, after checking every hook and API the bridge uses against the partner's tagged code.

Two surfaces read them:

1. **Integration Settings** (BuddyNext -> Integration Settings) shows one badge per integration: *Active*, *Update needed* (installed `< min_version`), or *Built for X* (the installed partner is a newer minor or major release than `tested_version` - informational; the partner is ahead of the bridge, which still works and is due a refresh). A patch release of the partner (1.8.3 to 1.8.6) shows no notice (`IntegrationRegistry::partner_ahead()`).
2. **CLI gate** `wp buddynext bridge-status` walks the registry and prints installed / floor / tested / state per bridge. It exits non-zero when any bridge is below its floor; `--strict` also fails when a partner is ahead of `tested_version` by any release, patch included. Run it in CI so bridges cannot silently fall behind as partners ship.

Current declared values (update the row when you re-verify a bridge against a new partner release):

| Integration | Partner constant | `min_version` | `tested_version` |
|---|---|---|---|
| `media` | `MVS_VERSION` | 2.6.2 | 2.7.1 |
| `gamification` | `WB_GAM_VERSION` | 1.6.3 | 1.7.1 |
| `careerboard` | `WCB_VERSION` | 1.4.3 | 1.8.6 |
| `learnomy` | `LEARNOMY_VERSION` | 1.9.4 | 2.4.2 |
| `eventonomy` | `EVENTONOMY_VERSION` | 1.6.0 | 2.0.0 |
| `jetonomy` | `JETONOMY_VERSION` | 2.1.0 (the whole bridge is off below it) | 2.1.0 |
| `listora` | `WB_LISTORA_VERSION` | (none) | 2.1.3 |
| `blog` | `BUDDYPRESS_MEMBER_BLOG_VERSION` | (none) | 4.6.0 |

## Product icons

Integration Settings and the Add-ons tab show a square icon beside every product name, decorative (the name sits next to it), drawn by `BuddyNext\Admin\ProductIcon`. It resolves in this order:

1. The active companion's `icon` (see the companion install model), else its mark bundled in BuddyNext at `assets/img/companions/{companion-slug}.svg`. The Wbcom family ships there, so those plugins declare nothing.
2. The integration's own `icon` key on its `buddynext_integrations` entry, for an integration with no companion.
3. The first letter of the name on a tile.

An `icon` is an `https://` or `http://` URL, or a path relative to the plugins folder; anything else is ignored. A third-party add-on gets its icon by declaring it next to its label and version:

```php
add_filter( 'buddynext_integrations', static function ( array $items ): array {
    $items['my_addon'] = array(
        'label'    => 'My Add-on',
        'version'  => MY_ADDON_VERSION,
        'icon'     => 'my-addon/assets/icon.svg', // or plugins_url( 'assets/icon.svg', MY_ADDON_FILE )
        'has_feed' => true,
    );
    return $items;
} );
```

Use a square SVG or PNG with no scripts or external references; it is drawn at 40 by 40 pixels.

## Identity takeover (BuddyNext is master)

Where a partner renders a member's name, @handle, avatar or profile link on a shared surface, BuddyNext owns that identity: one profile link, one name, one mention system across the whole site. A partner exposes filter seams for a host to claim; the bridge fills them so the partner defers to BuddyNext.

- **Jetonomy** fills all five identity seams (`JetonomyBridge`): `jetonomy_profile_url` -> `PageRouter::profile_url`, `jetonomy_user_handle` + `jetonomy_resolve_mention_handles` -> BuddyNext `Handle` (matched emit/resolve pair, incl. custom slug + reserved `user-{id}`), `jetonomy_user_display_name` -> WP `display_name`, and `jetonomy_profile_action_url` -> BuddyNext profile / edit / notification screens, with `digest` on the Forum email card (`/settings/notifications/#forum-email`) and `badges` staying on Jetonomy. Avatars come through WP `pre_get_avatar_data` where BuddyNext's `AvatarService` (priority 50/99) already wins.
- **MediaVerse** fills `mvs_user_profile_url` -> BuddyNext profile and reports `mvs_has_custom_avatar`; its display name defaults to WP `display_name` already, and a single-media page redirects to the source BuddyNext activity by default, so identity there is native BuddyNext.

## JetonomyBridge

Routes Jetonomy forum events into BuddyNext search, the activity feed, the navigation rail, profile and space tabs, and the notification center. Active only when `Jetonomy\Jetonomy` exists.

### Inbound (what it consumes)

| Hook | Type | Fired when | Bridge handler |
|---|---|---|---|
| `jetonomy_post_publish_transition` | action (`$post_id`, `$delta`, `$created_at`) | A discussion enters or leaves `publish`: create, approve, restore, trash, scheduled publish, purge | `sync_discussion` |
| `jetonomy_rest_prepare_post`, `jetonomy_rest_prepare_space` | filter (`$data`, `$row`) | A topic or forum answer is built | `add_space_to_rest` adds `buddynext_space` (`id`, `name`, `slug`), or `null` when the forum has no Space or the viewer may not see it |
| `jetonomy_post_updated` | action (`$post_id`, `$space_id`, `$user_id`) | A discussion is edited | `sync_discussion` |
| `jetonomy_after_create_post` | action (`$post_id`, `$space_id`) | A discussion is created | `on_post_created` (cache refresh + `buddynext_jetonomy_post_indexed`) |
| `jetonomy_after_delete_post` | action (`$post_id`) | A discussion is purged | `on_post_hard_deleted` |
| `jetonomy_reply_publish_transition` | action (`$reply_id`, `$delta`, `$created_at`) | A reply enters or leaves `publish` | `sync_reply_mirror` |
| `jetonomy_reply_updated` | action (`$reply_id`, ...) | A reply is edited | `sync_reply_edit_to_feed` |
| `jetonomy_after_create_flag` | action (`$flag`, `$context`) | A member flags a topic or reply | `queue_forum_flag` |
| `jetonomy_flag_resolved` | action (`$flag_id`, `$status`, `$user_id`) | A forum moderator resolves a flag | `close_bn_report_for_flag` |
| `jetonomy_content_moderated` | action (`$action`, `$type`, `$id`, `$user_id`) | A topic or reply is approved, marked spam or trashed by a moderator | `close_bn_report_for_moderated` |

`sync_discussion()` reads the discussion as it is now, so every path gives the same answer. A published topic is indexed into `bn_search_index` as `object_type = 'discussion'` (visibility `public`, or `private` for a private topic). A published topic in a public forum gets a `discussion` feed card via `Feed\IntegrationActivity`: a withdrawn card is restored with its date, reactions and comments, an existing card is refreshed, and a topic with no card (for example one just approved) gets its first. Anything not published loses its search row and its card is withdrawn (hidden, not deleted), so a restore brings the same card back. A purge removes the card and its comments. The discussion URL is rebuilt from the `jt_posts` / `jt_spaces` slugs as `{base}/s/{space}/t/{post}/`.

A member's flag on a topic or reply is copied into the BuddyNext moderation queue as a `jetonomy_topic` or `jetonomy_reply` report (an automatic flag, or a flag on a member, is not). Remove content trashes the item through Jetonomy's system moderation entry, so a BuddyNext moderator needs no forum capability; removing a reported discussion card or mirrored comment trashes its forum twin too. Closing a report on either side closes the other, and a card and its topic (or a comment and its reply) close together so the same content cannot be struck twice. The queue labels a forum item by kind and forum only, never by its title.

A reply's comment on the card follows the reply the same way: a new or approved reply is copied onto the card (as Jetonomy's plain-text copy, dated when the reply was written), a trashed or unapproved reply's comment is removed, and a restore brings back the same comment. Edits sync both ways.

> **Note:** The privacy gate is strict. A private/secret space or a private topic never produces a public feed activity - only the search index entry, which respects its own visibility.

> **Anonymous topics and replies are not mirrored.** A topic posted with Jetonomy's anonymous option gets no feed card and no search row, an anonymous or private reply is not copied to the card as a comment, and neither is listed on the author's profile or a hashtag page. A topic edited to anonymous has its card withdrawn. The space Discussions tab lists an anonymous topic as Anonymous. A daily check, run for an administrator in the dashboard, withdraws anything mirrored before the flag was set.

> **Profile Discussions tab.** A member's profile lists their published, signed topics in public forums only. Topics in private or hidden forums stay inside the forum.

> **Unverified authors.** A partner card is published even when its author has not verified their email, because the partner plugin has already published the content. Return `true` from `buddynext_partner_card_requires_verification` to hold it instead.

### Feed control

Discussion cards follow the Integrations toggle (`buddynext_integration_enabled( 'jetonomy', 'feed' )`, on by default). When it is off, discussions are still indexed for search but no feed card is published. Per-discussion control is available through the `buddynext_jetonomy_discussion_activity` filter (return `false` to skip a specific post).

A discussion card is checked as it renders, through the `buddynext_discussion_card_url` filter (`string $url, array $link_meta`). The bridge keeps the link only while the discussion exists and is public. Otherwise the card shows "This discussion is no longer available." and is withdrawn from every feed, and it is restored in place if the discussion is republished. This covers deletes and forum visibility changes that fire no hook. Return `''` from the filter to mark a card unavailable yourself.

### When a partner is not active

Card renderers exist only while their plugin runs. With no renderer (or, for discussions, no `buddynext_discussion_card_url` callback), `PostService::is_orphaned_card( $type )` is true: the card shows its stored title and "This is no longer available." with no link, never its system sentence, and offers no Edit. Media and document cards show no title, since only the partner can say who may see it, and discussion cards keep "This discussion is no longer available." REST items carry `card_unavailable: true` with empty `content` and `link_url`. These cards stay off Explore. A type a site adds through `buddynext_feed_allowed_post_types` with no renderer stays a plain text card.

### Profile hand-over

BuddyNext owns the member profile. Opening Jetonomy's own profile directly (`{base}/u/{name}/`) redirects (301) to the BuddyNext profile; its `activity`, `replies` and `votes` pages go to the profile too, `posts` goes to the profile's Discussions tab, and `edit` goes to the BuddyNext profile editor. The owner-only `bookmarks` and `drafts` pages and Jetonomy's `badges` page stay on Jetonomy.

### Outbound (what it provides)

| Hook / surface | Purpose |
|---|---|
| `buddynext_rail_items` (filter) | Adds two rail items: `discussions` (the Jetonomy forum home, shown to guests too) and `my-discussions` (the member's own profile Discussions tab, in the `you` group, active state derived from `REQUEST_URI`). |
| `jetonomy_breadcrumb_html` (filter, consumed) | On a forum linked to a space, prepends a "Back to <space>" link to Jetonomy's breadcrumb when the viewer can see that space. |
| `buddynext_register_nav` (action) | Registers a "Discussions" tab on both the profile surface (with a lazy count badge of the member's published discussions) and the space surface (linking to the linked forum, or the on-demand provision trigger). |
| `buddynext_context_nav` (filter) | Injects Home / Search / Leaderboard sub-nav when the active section is `discussions`. |
| `buddynext_hashtag_related_discussions` (filter) | Returns Jetonomy discussions sharing a hashtag slug, so the hashtag feed can show "Related Discussions". |
| `buddynext_jetonomy_post_indexed` (action) | Fires after a discussion is indexed, for per-space sync extensions. |

### On-demand space forum

A BuddyNext space links to a Jetonomy forum through the option `bn_space_{space_id}_jetonomy_forum_id`. The forum is created the first time a member opens a forumless space's Discussions tab (no empty forums are pre-created):

- **Web:** the tab links to `/spaces/?bn_provision_forum={space_id}`; `maybe_provision_and_redirect()` (on `template_redirect:5`) provisions the forum and redirects to it.
- **App / REST:** `GET /buddynext/v1/spaces/{id}` carries `forum_id` and `can_provision` and never creates a forum; `POST /buddynext/v1/spaces/{id}/forum` is the explicit create (or fetch) and returns `{ forum_id, forum_url, can_provision }`.

Both paths gate provisioning on `buddynext-moderate-space` (space owner/moderator, plus site admins) - an arbitrary logged-in member cannot provision a forum on a space they do not moderate.

```bash
curl -X POST "https://example.com/wp-json/buddynext/v1/spaces/42/forum" \
  -H "X-WP-Nonce: $NONCE" --cookie "$COOKIES"
# -> { "forum_id": 7, "forum_url": "https://example.com/community/s/general/" }
```

### Messaging precedence

When BuddyNext messaging is available, the bridge filters `option_jetonomy_pro_extensions` at read time to drop Jetonomy Pro's `private-messaging` extension, so BuddyNext owns the `/messages/` route. Nothing is persisted (the filter only changes the value front-end at read time) and it reverts automatically if BN messaging is disabled. The setting is left untouched in wp-admin so the Jetonomy extensions screen still reflects and saves the real value.

## Notifications from Jetonomy, MediaVerse, WP Career Board, WB Listora and WB Gamification

These plugins send their notifications through the community notification contract, so BuddyNext has no listener of its own for them. Each plugin passes one payload as the last argument of its own notification hook (`jetonomy_notification_created`, `mvs_notification_created`, `wcb_notification_created`, `wb_listora_notification_created`) and declares its types; `IntegrationNotificationListener` shows the row in the bell with the plugin's words, link and icon, never emails it, and drops it when the member has blocked the actor or the owner has switched the integration off. The full contract (payload, `{prefix}_community_notification_types`, `_visible`, `_removed`, grouped rows, quiet refresh) is in [Hooks: Notifications and Email](30-hooks-notifications-email.md).

Cross-cutting rules:

- **One notification per action.** A member's action notifies once, from the plugin it happened in. A forum reply is Jetonomy's notification; the comment BuddyNext copies onto the discussion card never notifies, and neither do @mentions in a forum topic. BuddyNext mutes its own notifications while a bridge writes a mirrored comment (`buddynext_notification_should_send`).
- **The plugin decides visibility.** Each page of the bell asks the plugin which of its rows the viewer may still see (banned author, trashed content, private media).
- **Deleting cleans up.** A permanently deleted object removes its bell rows through the plugin's `_removed` action.
- **Collect-only.** The plugin sends its own email; BuddyNext never emails these types.
- **Minimum version.** A plugin release without the contract sends nothing to the bell, so the release that adds it is the minimum BuddyNext supports.
- **One bell, not two.** Before a plugin hides its own bell it asks `apply_filters( 'buddynext_inbox_active', false, $source, $user_id )`, where `$source` is its source slug (`career_board`) or its hook prefix (`wcb`). BuddyNext answers `true` only when that plugin has adopted the contract (declared its types), so a release that BuddyNext does not mirror keeps its bell. With BuddyNext inactive nobody answers and the default `false` stands, so no `function_exists` check is needed. It does not say whether a bell is drawn on the page being rendered; that depends on the theme header.

## WPMediaVerseBridge

Connects BuddyNext to the MediaVerse engine for media and direct messaging. Active only when `WPMediaVerse\Core\Plugin` exists. BuddyNext consumes MediaVerse at the REST/API level only and owns 100% of its own UX - MediaVerse JS/CSS is never enqueued on BuddyNext pages, and `/messages/` is a fully native BuddyNext surface (`templates/messages/native.php`) backed by the `mvs/v1` REST engine.

Which plugin owns which shared screen - and which of them are still open - is tracked in [MediaVerse Surface Ownership Map](54-mediaverse-surface-ownership.md). Read it before building a screen MediaVerse also renders.

### Declaring BuddyNext active

```php
add_filter( 'mvs_buddynext_active', '__return_true' );
```

This tells MediaVerse to hand BuddyNext its standalone messages page and duplicate notifications. MediaVerse's floating chat stays on: BuddyNext points its inbox link at BuddyNext Messages (`mvs_messages_url`) and hides it on that page (`mvs_should_render_chat_panel`).

### DM gating

"Who can message you" is MediaVerse's rule: its site ceiling `mvs_dm_access` and the member's `_mvs_dm_access` (`everyone` / `followers` / `mutual` / `nobody`), enforced in `MessagingService::can_message()`, which reports its own reasons (`dms_disabled`, `mutual_follow_required`). BuddyNext keeps no copy of it. The BuddyNext privacy screen offers `ProfileService::dm_access_options()`, shows `effective_dm_access()`, and saves the `dm_access` key through `ProfileService::update_profile()`, so the ceiling always applies.

`check_block()` adds BuddyNext's one rule through `mvs_can_send_message`: a recipient who has blocked the sender (`bn_blocks`, via the `blocks` service `has_blocked()`) denies the send, reported as MediaVerse's default `blocked` reason. Site admins (`manage_options`) pass the block.

### Message + favorite events

| Hook | Type | Result |
|---|---|---|
| `mvs_message_sent` | action (5 args) | Fires `buddynext_dm_sent` (sender perspective, once) and `buddynext_dm_received` (per recipient, sender stripped), then creates `bn.new_message` notifications. Restrict/mute on the recipient side suppresses the bell without blocking the message. A `system` message (the chat's own "X added Y" line, MediaVerse 2.8.0+) does none of this. |
| `mvs_group_conversation_created`, `mvs_participant_added` | action | Each member put in a group chat by someone else gets one `bn.dm_added` notification ("X added you to a group chat"). A Space chat filled from its membership and an import notify no one. |
| `mvs_favorite_toggled` | action (3 args) | On `'added'` only, notifies the media owner with `bn.media_favorited`. |
| `mvs_comment_created` | action | Notifies the media owner with `bn.media_commented` (object `mvs_media`, grouped per media, block-aware, never the commenter), from the comment itself, so it works before the photo has a feed card and for media that never gets one. Then copies the comment onto the newest published post showing the media (found through `bn_post_media`), dated when it was written, and fires `buddynext_comment_created` (canonical 4-arg) with notifications muted, so the copy never notifies twice. Deduped against re-fires. |
| `mvs_user_profile_url` | filter | Repoints MediaVerse author links at the BuddyNext member profile (`PageRouter::profile_url`). |

### One notification per action

For follows, media comments, favorites and direct messages, BuddyNext sends the notification (bell, email, push) and tells MediaVerse to skip its own copy (`mvs_should_send_notification`). Reactions and mentions stay MediaVerse's; BuddyNext only shows them. A media notification opens the post the media is in, or the media's own page when it has no post (`buddynext_media_notification_url`).

A photo's feed card is created by an Action Scheduler job (`buddynext_mvs_media_activity`) two minutes after the upload, so a composer post can claim the photo first. Photos uploaded together as a gallery (a shared `media_group`) are one job per gallery (`buddynext_mvs_group_activity`): one post with every public file in gallery order, and a later upload joins that post. Only the member's public files are included. When that job creates the card it copies the comments already written onto it, inside the job, so the member's request never pays for it.

### Two-way follow mirror

`bn_follows` (BuddyNext) and `mvs_follows` (MediaVerse) are kept in sync in both directions so a member's follow state is identical on either profile. The bridge listens on `mvs_user_followed/unfollowed` and `buddynext_user_followed/unfollowed`; a re-entrancy guard (`$mirroring_follow`) plus an `is_following()` short-circuit prevent the mirror from looping back on itself.

### Media feed-card lifecycle

A non-photo media upload (video / audio) becomes a `'media'` integration feed card keyed on the media permalink, storing only the media id - title and cover resolve at render, per viewer, so they never go stale or leak. The bridge keeps that card honest across the media's whole lifecycle:

| MediaVerse fires | Bridge does |
| --- | --- |
| `mvs_media_deleted` (hard delete) | `on_media_deleted` - withdraw the card (and any composer document card by id) |
| `mvs_media_trashed` (soft delete) | `on_media_trashed` - withdraw the card by permalink (reversible) |
| `mvs_media_restored` | `on_media_restored` - re-publish the card (reference-only, so it reconstructs exactly; idempotent by URL) |
| `mvs_media_privacy_changed` | *not hooked* - privacy is resolved at render instead: `hydrate_media_preview()` gates BOTH title and cover behind `PrivacyService::can_view()`, so a viewer who may not see the media gets the coverless, titleless compact card. Per viewer, for every transition - a blunt privacy-change withdrawal would also hide members-scoped media from members who may still see it. |

**Comments follow the media onto its card.** A comment made in the media lightbox shows on the video or audio card too, and comments made before the card existed are copied onto it when it is created. Cards created before 1.3.0 pick up their earlier comments the next time someone comments. Comments flow one way, from MediaVerse into the feed. A notification about a media comment opens the post it was shared in, or the media page when **Media links** is set to a dedicated media page.

**Photo posts** are native `photo` posts holding media ids, not permalink cards, so `sync_photo_posts()` (called from the three media hooks above) keeps them in step. On trash, a post with no photo left to show goes to `draft` stamped `link_meta.media_withdrawn` (a post that still shows other photos stays; the renderer skips the trashed one). On restore, only stamped drafts come back, in place, so a member's own draft holding the same photo is never published. On permanent delete, the id is dropped from every post and a post left with no media is deleted through the normal cascade. The upload's own photo post is created inside `IntegrationActivity::as_mirror()`, so reward listeners do not pay the upload twice.

A **composer document card** follows its document the same way, keyed on `link_meta.doc_id`: every trash (member or admin) goes through the repository's `trash()`, which fires `mvs_media_trashed`, so `on_media_trashed()` withdraws the card; `on_media_restored()` brings the same card back with its text, reactions and comments; a permanent delete removes it. (Before 1.2.2 a trashed document's card was deleted and never restored; withdrawing keeps the post text, so restore is now safe.)

### Media rail item

`inject_media_nav_item()` adds a "Media" link to the BuddyNext left rail, resolving the engine's mapped Explore page (`mvs_page_explore`) and falling back to `/media/`. This only adds a link on BuddyNext's own pages - it never alters a MediaVerse page.

### Space Files: link a file into more than one space

A document has one home drive (`mvs_media_index.drive_type`/`drive_id`). A member can add an existing file to additional spaces without a copy - the same many-to-many model Eventonomy uses for events. The join table `mvs_media_spaces (media_id, space_id, added_by, added_at)` lives in MediaVerse (Migrator v33); `MediaRepository::drive_documents()` unions a space drive's own rows with the rows linked in, and `SearchService` unions them into that space's search. Cleanup is automatic - the table is in `MediaRepository::MEDIA_CHILD_TABLES`, so deleting the file drops its links too.

Requires MediaVerse + MediaVerse Pro 2.5.1 alongside this BuddyNext release.

Authorization reuses the drive-access seam plus one new filter:

| Filter | Answered by BuddyNext with | Governs |
| --- | --- | --- |
| `mvs_document_drive_access` | owner -> `own`, moderator/member -> `write`, viewer -> `read` (`space_drive_access`) | Who may **link** (needs `write` on the target space) and read the space drive. |
| `mvs_document_readable_via_post` | true when the viewer may read a followers-only, connections-only or private-account post the document is shared on (`document_readable_via_post`) | Who may **open** a file whose post has an audience no document level describes. The file itself stays `private`; view only. Needs MediaVerse Pro 2.6.2. |
| `mvs_document_can_moderate_space` | true for a space owner/moderator or site admin (`space_files_can_moderate`, fail-closed) | Who may **remove another member's** link. A member may always remove their own; the file owner may always remove their file. |

Because both a member and a moderator resolve to drive `write`, moderation cannot be read off the drive level alone - the new filter is what separates them (the same reason Eventonomy added `evnm_user_can_unbind_space`).

Linking grants that space's members **view** access to the file (`PermissionService::permission_from_space_link` returns `view` for anyone who can reach a linked space), exactly as a file uploaded straight into the space is visible - and to nobody outside that space's audience. Home-drive privacy is unchanged everywhere else.

Pro REST (all under `mvs-pro/v1`): `POST /documents/{id}/spaces` and `POST /documents/link` (`{ ref, space_id }`, where `ref` is a URL, slug, or id) attach; `DELETE /documents/{id}/spaces/{space_id}` detaches. The BuddyNext space Files tab renders a "Link a file" control and marks linked rows with a `Linked` badge; a linked row's Remove drops the link (the original file stays put), while a native space file's Remove re-homes it to the owner's drive.

## GamificationBridge

The gamification integration is split into a write-side bridge (BuddyNext events -> engine) and an Achievements profile tab. BuddyNext ships zero gamification logic. It surfaces credential badges in the feed, and renders the engine's public read API for the Achievements tab. Point awards for BuddyNext activity are defined in the wb-gamification plugin's own BuddyNext manifest. The full contract is documented on the **Gamification Engine Seam** page; in summary:

- `GamificationBridge` posts a feed activity (`on_badge_awarded_activity` on `wb_gam_badge_awarded`) when a member earns a credential badge. Point awards for BuddyNext activity (follow, connection accepted, post created, space joined, reaction received, comment created, profile completion, strike issued) are defined in the wb-gamification plugin's `integrations/buddynext.php` manifest, not in this bridge.
- WB Gamification sends its notifications (badges, level-ups, kudos, challenges, rewards, expired credentials, personal records, streaks) through its own notification contract, so BuddyNext has no listener for them; the bridge only points each bell row at the matching profile tab (`buddynext_notification_url`). See [Hooks: Notifications and Email](30-hooks-notifications-email.md).
- `BuddyNext\Profile\GamificationAchievements` registers an "Achievements" profile tab (badge grid + points/level/streak standing strip) read purely from `wb_gam_*` functions. The tab is data-gated - it appears only once the member has a badge or any points.

- **Space leaderboards (1.2.4).** A space can show a **Leaderboard** tab. It is off by default and switched on per space under Manage space -> Integrations, alongside the site-wide Gamification switch. The tab renders the shared `gamification/leaderboard.php` template with `space_id` and reads `WBGam\Engine\LeaderboardEngine::get_leaderboard_page()` with scope type `bn_space` (`GamificationBridge::SPACE_SCOPE`), so it needs wb-gamification 1.6.5+. The bridge answers the engine's `wb_gam_leaderboard_scope_user_ids` filter with the space's active members. Ranking stays on site-wide points; the space only limits who is listed. The filter returns an empty list, which the engine treats as an empty board, when the space has the tab off or the viewer may not see the space's member list (`SpaceVisibility::can_view_roster()`). So the public `/wb-gamification/v1/leaderboard?scope_type=bn_space&scope_id=N` route cannot list a private or secret space's members. Members are passed to the engine as an id list (`IN (...)`), which is fine for spaces in the thousands; 8,000 members resolve in 9 cached queries.

> **Note:** Profile gamification is surfaced through the dedicated `GamificationAchievements` profile tab (registered on `buddynext_register_nav`), not through a `buddynext_profile_extra_data` injection.

## MemberBlogBridge

Surfaces a member's published WordPress posts as an **Articles** profile tab. Unlike every other bridge on this page it consumes no companion hook - its job is knowing which member wrote a post, which needs nothing beyond `WP_Query` over the tracked post types (`buddynext_site_tracking_post_types`, default `post`). WB Member Blog is what gives a member a front-end way to write one; a post published from wp-admin lands on the same tab identically.

- **Guard:** `MemberBlogBridge::available()` checks `defined( 'BUDDYPRESS_MEMBER_BLOG_VERSION' )` - the plugin's own bootstrap constant - evaluated lazily inside each surface (the nav condition, the REST handler), not at `init()`. Hooks attach unconditionally because `plugins_loaded:25` can still run before Member Blog's own late bootstrap on some sites; a presence check at hook time would silently disable the tab where the plugin is in fact present.
- **The feed side is NOT this bridge.** Free's `Feed\BlogPostListener` already publishes an `article` card on `publish` for every tracked post type, independent of Member Blog. This bridge only adds the profile surface and the owner's route back to Member Blog's dashboard.
- **Registry entry:** merges the `nav` aspect onto the SAME `blog` integration key `BlogPostListener` already registers for `feed` (`register_integration()` on `buddynext_integrations`, merge not replace, so neither side can silently turn the other off). Reports `version` / `tested_version` (`4.1.0`) only once Member Blog is actually present; while the plugin is absent, site tracking's own `null` version is left untouched.
- **Surfaces:** an "Articles" profile tab (priority 65, after Discussions) listing the member's published posts with pagination - the same list for every viewer, owner included. Only posts everyone may read are listed: private and password-protected posts never appear (not their title, cover or excerpt), nor do drafts, pending or scheduled posts; the author manages all of those in the Member Blog dashboard. The same rule holds for the tab count, the REST list and the feed card (an article card is withdrawn when its post turns private or gains a password, and any reader that still reaches it gets no title, excerpt or cover). `articles_data()` / `MemberBlogRestController` expose the same list as JSON for the app.
- **Dashboard link:** `dashboard_url()` prefers Member Blog's own `Member_Blog_Compat::get_dashboard_url()` when it happens to be loaded, falls back to the configured dashboard page option, then to wp-admin for a member who can reach it, and returns `''` (no link rendered) rather than a URL that 404s or bounces off a login wall.
- **Write pages in the shell (1.3.0):** Member Blog's Add new post page (`bp_post_page`) and My Blog Dashboard page (`bp_dashboard_page`) render inside the BuddyNext shell through the `blogwrite` hub (no rewrite rule, no backing page). Same pages, same URLs, no redirect; the page content is Member Blog's own form or dashboard. A heading and two tabs (New post, My articles) frame it, and members Member Blog lets write get a "Write a post" rail item in the You group. A member who cannot write sees no tabs and no rail item, and the page shows Member Blog's own notice. A suspended member, or one whose sign-up awaits approval, sees the heading and a BuddyNext notice saying why, with no tabs, no rail item and no form; BuddyNext also answers `false` through Member Blog's own `bpmb_can_create_post` and `bpmb_can_edit_post` filters for them, so Member Blog's form submit, autosave, dashboard actions, `/wp/v2/posts` gate and scheduled publish refuse too (site admins are exempt). An edit link (`?post_id=`) to a post that is missing or not the member's to edit shows "That post could not be found." with a link to My articles instead of the form. The browser tab reads "Write a post" on the post page and "My articles" on the dashboard. A guest is sent to the BuddyNext sign-in and back. Both pages follow the `blog` integration's `nav` switch and the same private-community gate as every other hub (no article-specific rule), and always full-load (never a client-side swap).
- **`buddynext_blog_write_in_shell`** (filter, `bool $in_shell`, `int $page_id`, since 1.3.0): return `false` to keep the theme's own page template for these two pages. Return `false` for guests only (`is_user_logged_in() ? $in_shell : false`) to show Member Blog's own sign-in state instead of the redirect to sign-in.

- **`subtab_options`** (integration registry key, since 1.3.0): a map of declared sub-tab key to a hint. Those sub-tabs render as a full-width option card with the hint instead of a pill. The stored flag is the sub-tab option, so Member Blog's **Articles in Spaces** is `buddynext_integration_blog_subtab_spaces` (default on). `BlogPostListener::spaces_enabled()` reads it. Off: the Space Blog tab, **Write for this Space** and the write form's Space choice are gone, and `space_accepts_article()` refuses a new association; the stored `_bn_space_id` is kept. Cards re-place in batches (`buddynext_resync_article_spaces`, Action Scheduler, 25 per batch, cursor on the postmeta id): an open Space's card goes site-wide while off and returns when on, a private or secret Space's card never moves.
- **Per Space (1.3.0):** `MemberBlogBridge` registers the boolean Space field `articles_tab` (section `integrations`, default on, owner writable) while Member Blog is active, so it is read and written through the Space object's fields like the other tab switches. `BlogPostListener::space_enabled( $space_id )` is the site-wide switch AND this field, and gates the Blog tab, `space_accepts_article()` and the card placement. A real change (the new `$changed` argument of `buddynext_space_fields_saved`) queues `buddynext_resync_article_spaces` for that one Space.
- **`buddynext_integration_subtab_changed`** (action, `string $key`, `string $sub`, `bool $on`, since 1.3.0): fires once when a sub-tab switch is saved with a different value. Re-saving the screen is silent. Changing the option outside the screen (WP-CLI, a direct `update_option()`) does not fire it, so no re-sort is queued: save the screen, or run `BlogPostListener::resync_space_cards( 0 )`. A nav tab may declare `integration_sub` so Settings > Navigation can say the sub-tab switch is off.

### Facts line on a bridge card (1.3.0)

`IntegrationActivity::actions( array $actions, string $title_url = '' )` cleans a card's buttons: a short label, a real address, no more than two. Pass the address the card's title goes to as the optional `$title_url` and a button that goes to the same place is left out before the list is cut to two, so a valid third button such as Download still shows.

A bridge card can carry a short facts line under its title (who is hiring, where, what it costs, how long it is), so a member can judge the card without opening it. The bridge writes it when it publishes: put `'facts' => array( array( 'icon' => 'map-pin', 'text' => 'Remote' ), ... )` in the card's `$meta` (stored in `link_meta`). `icon` is a BuddyNext icon slug (optional), `text` one short line. Empty facts are left out, a text is kept to 80 characters with markup removed, and no more than four are drawn (`IntegrationActivity::facts()`). A bridge that must resolve facts per viewer, as MediaVerse does for a clip's length, sets `facts` in the `link_preview` it hands to `render_bridge_card()` instead. `buddynext_card_facts` (filter, `array $facts, string $type, array $link_meta`, since 1.3.0) lets a site add, remove or reword them. It runs for the drawn card and for the REST card's `link_meta.facts`, and `$link_meta['user_id']` is the card's member in both, so a filter can leave out a fact the member has chosen to hide (WB Gamification's badge card does this with the level). Cards published before the facts line get one in the background: a bridge registers `type => callable( array $card ): array` on `buddynext_card_facts_backfill` (since 1.3.0) and `CardFactsBackfill` fills the cards of that type that have no `facts` key yet, 50 at a time through Action Scheduler, checked at most twice a day from wp-admin; a card is written once, an empty list included. A value that changes after publishing (spots left, solved, open now) is answered live instead: a bridge returns `post id => array( 'facts' => ..., 'actions' => ... )` on `buddynext_card_live` (filter, `array $answers, string $type, array $cards, int $viewer`, since 1.3.0; each entry of `$cards` is the stored link meta plus `user_id`, the member the card is about). BuddyNext asks once per card type for the whole page, on the web feed and on REST alike, so load the ids in one call, never one per card. An old card and a new one are answered the same way, so a card published before a bridge learned a fact shows it on the next page load with no job to run. A bridge whose plugin is off or too old answers nothing and the stored facts stand. A live answer may also carry `'title'`, `'text'` and `'url'` to replace the stored title, the short text under it and the address the title opens (a candidate's headline instead of their name, the course instead of its certificate); an empty value keeps the stored one. A card can also carry up to two buttons, the main one first and an optional secondary: `'actions' => array( array( 'label' => 'View job', 'url' => ... ) )` in the card's meta or in the live answer, and `buddynext_card_actions` (filter, `array $actions, string $type, array $link_meta, int $post_id`, since 1.3.0) lets a site change them. A label is kept to 30 characters and only http and https addresses are drawn. A button that goes to the same address as the card's own title is never drawn, whoever supplies it (the title is already the link), so give a card a button only for something the title cannot do, such as a download. Partner cards show one picture at most, as a square thumbnail at the side at every width (a badge keeps its round emblem plate); a card with no picture, or whose picture fails to load, is text only. The footer (React, Comment, Share, Save) and the three-dot menu are never changed by a card; a REST feed item carries the same list as `card.facts` and `card.actions`; an app reads `card`, because `link_meta.facts` is only the snapshot stored when the card was made and can be out of date. Rating and badge totals are snapshots taken when the card was published or last refreshed: Listora refreshes a listing's rating when a review changes. A badge card shows the member's level and the badge's name as they are now; the level stored when it was shared is only what an app or a bridge whose partner is off falls back to.

### Which Space a partner card goes in (1.3.0)

An event or listing made for a Space puts its card in that Space's own feed only when the Space is open and not gated by a plan; for a private or secret Space the card stays in the site feed (the item is public and stays public) and the Space shows it on its own tab. A bridge passes `IntegrationActivity::card_space( $space_id )` as the card's Space instead of the raw id. `buddynext_partner_card_space` (filter, `int $card_space, int $space_id`, since 1.3.0) lets a site change it, for example to return 0 and keep every card site-wide. A card follows its Space's own "Share activity to the main feed" setting for the site feed, like any Space post. An item tied to several Spaces (an event's own Space plus Spaces it was linked to, or a listing approved into several) has one card: pass `card_space()` the Space ids in order and the first open one wins (the item's own Space, then the earliest-linked). The card does not move when later Spaces are linked; it moves when the Space it sits in is unlinked, becomes private or secret, or is deleted, falling to the next open Space and then to the site feed. The other Spaces still list the item on their own tab. Career Board jobs have no Space link, so their cards stay site-wide.

### Which cards notify a Space (1.3.0)

A new card in a Space notifies the Space's members only when someone wrote it to share with them. A bridge says so when it publishes: put `'notify_space' => false` in the card's `$meta` (stored in `link_meta`, default is to notify). Set it for a card that records something that happened to the member (a course completed, a badge earned) or that the partner already announces to its own audience (a Jetonomy topic, a Listora review, a MediaVerse upload). Cards published before this change keep their old behaviour. `buddynext_notify_space_of_post` (filter, `bool $notify, int $post_id, int $space_id, string $type`, since 1.3.0) has the last word, in either direction.

### Article provider (1.3.0)

Every doorway to "write an article" (the profile Articles tab links, the write hub tabs, the rail entry, and `posting.article_provider` in `GET /buddynext/v1/app/config`) reads one payload, `BuddyNext\Feed\ArticleProvider::for_user( $user_id )`, resolved once per request per member. BuddyNext owns the surfaces; the editor is a provider.

| Key | Type | Meaning |
|---|---|---|
| `key` | string | Provider slug (`member-blog`, `wordpress`, or yours). |
| `label` | string | Label for the Article tab. |
| `icon` | string | BuddyNext icon slug. |
| `can_write` | bool | Whether this member may write. The one answer every doorway uses. |
| `new_url` | string | Where a new article starts. |
| `drafts_url` | string | The member's drafts. |
| `my_articles_url` | string | Where the member manages their articles. |
| `pending_url` | string | The member's articles waiting for review (Member Blog's dashboard `?tab=pending`; the WordPress editor's Pending list for the fallback). |
| `title_arg` | string | Query arg the editor reads to prefill the title (`post_title` for the WordPress editor); `''` when it reads none. |
| `supports_space` | bool | Whether the editor can post into a space (false for both built-in providers). |

Resolution order: the `buddynext_article_provider` filter (default `null`); WB Member Blog registers itself from BuddyNext's side at priority 10 while the Articles tab is available (Member Blog active and the Blog posts "Show in navigation" switch on), and only when nothing earlier claimed the slot. Its `title_arg` is `''` because Member Blog's editor reads no title query arg. With no provider, a member with `edit_posts` gets the WordPress editor (`post-new.php`, `can_write` true unless they are suspended or their sign-up awaits approval); everyone else, and every guest, gets `null`. The "Write a post" rail entry and the write hub tabs appear only for the Member Blog provider; the WordPress fallback has neither.

- **`buddynext_article_provider`** (filter, `array|null $provider`, `int $user_id`, since 1.3.0): return the payload above, or `null` for "nowhere to write". Missing keys are filled with empty defaults.
- **`buddynext_composer_article_tab`** (filter, `bool $show`, `array $context`, since 1.3.0): whether the feed composer offers the Article tab beside Post. `$context` carries `surface` (`feed` for the main What's New composer, `space` in a space, `profile` on a profile's Posts tab), `space_id` (null outside a space), and `user_id`. Default: the member has a provider with `can_write`, the Blog posts "Show in navigation" switch (`buddynext_integration_blog_nav`) is on, and `surface` is `feed`. Read it through `ArticleProvider::show_composer_tab( $user_id, $context )`. The tab is never drawn for a provider with an empty `new_url`, whatever the filter returns.

#### The composer's Article tab

`templates/partials/composer.php` draws the Post / Article tabs (`role="tablist"`, arrow keys, Home and End, roving tabindex) when the filter above says yes; `templates/feed/home.php` marks the main What's New composer with `'article_tab' => true`. The Post panel is the composer as it always was, hidden rather than removed while Article is selected, so a half-written post survives the switch. The Article panel (`templates/partials/composer-article.php`, theme-overridable) is a plain GET form to the provider's `new_url`, so Start writing works without JavaScript:

- The title field is named by the provider's `title_arg`, or `bn_title` when that is `''`. On the Member Blog write hub BuddyNext reads `bn_title` (plain text, tags stripped, 200 characters), renders it as `data-bn-prefill-title` on the hub frame and `assets/js/blog/write-prefill.js` puts it in Member Blog's title field when that field is empty. It never overwrites a title, never runs on an edit link (`post_id`), and never runs for a member the hub does not give tabs (non-writers, suspended or pending members).
- Query args already on `new_url` (a plain-permalink `?page_id=`) travel as hidden fields, because a GET form replaces the action's query string.
- **My drafts** counts the member's `post` posts with status `draft`; **My articles** counts `publish` + `private`: the statuses Member Blog's Drafts and Published lists show. **Pending** counts `pending` only (waiting for review): Member Blog's Pending list shows just those, so the number matches the list it opens; scheduled (`future`) posts join the count once Member Blog lists them. `ArticleProvider::composer_summary( $user_id )` returns `drafts`, `articles` and `pending` from one grouped COUNT on `post_author`, cached per member in the `buddynext` object-cache group (a per-request memo without a persistent cache). The cache is dropped (`ArticleProvider::flush_counts( $user_id )`) when one of the member's posts changes status (`transition_post_status`), moves to another author (`post_updated`, both authors) or is deleted (`deleted_post`). Co-authored posts (Member Blog Pro) are not counted.
- The Article panel is the explainer plus one row (title input and **Start writing**), the same height as the Post panel, so the feed does not jump when the tabs switch. **My drafts** and **My articles** sit beside the tabs (shown with the Article tab; on Post their space is kept, so the tab row is the same height on both tabs) and link to the provider's `drafts_url` and `my_articles_url`; an unfinished draft is reached from My drafts. A third link, **Pending (n)**, to the provider's `pending_url`, is rendered only while the member has a pending or scheduled post.

`posting.article_provider` in `GET /buddynext/v1/app/config` is this payload plus `counts` (`drafts`, `articles`, `pending`, the same `composer_summary()` numbers). It is `null` for a guest and for any member whose provider says `can_write` false (a suspended member, one whose sign-up awaits approval, or a role the provider does not let write), so the app shows no links and no counts.

The write hub also shows writers a **Back to What's New** link to the activity hub on both of its tabs.

Registering another editor as the provider:

```php
add_filter(
	'buddynext_article_provider',
	function ( $provider, int $user_id ) {
		if ( ! user_can( $user_id, 'my_editor_write' ) ) {
			return $provider;
		}
		return array(
			'key'             => 'my-editor',
			'label'           => __( 'Article', 'my-editor' ),
			'icon'            => 'file-text',
			'can_write'       => true,
			'new_url'         => home_url( '/write/' ),
			'drafts_url'      => home_url( '/write/drafts/' ),
			'my_articles_url' => home_url( '/write/mine/' ),
			'title_arg'       => 'title',
			'supports_space'  => false,
		);
	},
	20, // After Member Blog (10), so this one wins.
	2
);

// Offer the Article tab in space composers too.
add_filter(
	'buddynext_composer_article_tab',
	function ( bool $show, array $context ): bool {
		if ( 'space' !== ( $context['surface'] ?? '' ) ) {
			return $show;
		}
		$provider = \BuddyNext\Feed\ArticleProvider::for_user( (int) $context['user_id'] );
		return null !== $provider && $provider['can_write'];
	},
	10,
	2
);
```

## WP Career Board bridge (registered in Pro)

WP Career Board is two Pro files (jobs are an application layer on the social core, so Free registers neither):

- **`CareerBoardBridge`** (event sync) - a pure inbound listener on `buddynext_load_bridges`, gated on its Integration Settings aspects and `defined( 'WCB_VERSION' )`. It consumes `wcb_job_created`, `wcb_job_updated`, `wcb_job_expired`, `wcbp_resume_published`, `wcb_notification_created`, plus WP core `transition_post_status` / `before_delete_post`. Jobs and (Pro) resumes become uniform `job` / `resume` feed cards via `Feed\IntegrationActivity`, are indexed into `bn_search_index`, and `wcb_notification_created` (fired by WCB's email layer in free and the notifications-bell module in Pro) is mirrored into `bn_notifications`. `wcb_job_created` passes a `WP_REST_Request` the bridge ignores - title/description/author are read from the job post (`post_author`).
  - **Job-edit sync:** `on_job_updated` (on `wcb_job_updated`) refreshes a published job's card in place via `IntegrationActivity::refresh` (`transition_post_status` ignores a no-status-change edit and `publish()` is idempotent, so a plain edit would otherwise leave a stale card). Resumes already re-fire `wcbp_resume_published` on update.
- **`CareerBoardSocial`** (`AbstractSuitePanelProvider`) - the member profile Jobs panel (`/wcb/v1/jobs?author=`), with Pro (`WCBP_VERSION`) the Resume panel (`/wcb/v1/resumes?author=`), and the owner-only Applications panel (`/wcb/v1/candidates/{id}/applications`, built only in the member's own request because the route answers for the current user). Owner links deep-link to Career Board's dashboard tabs by hash (`#jobs`, `#resumes`, `#applications`, `#post-job`). A member with `wcb_post_jobs` gets an `owner_primary` "Post a job" action (Career Board's `post_job_page`, else the employer dashboard `#post-job`); with no jobs the panel becomes an owner-only empty state (`owner_empty`). `CareerBoardBridge` refreshes the applicant's cached panels on `wcb_application_submitted`, `_withdrawn`, `_status_updated` and `_deleted`. All render on BuddyNext with BuddyNext identity.

**Identity:** WP Career Board exposes no profile-URL / display-name / avatar filter (only generic `wcb_rest_prepare_*` REST shapers), so there is no seam to fill the way Jetonomy/MediaVerse are filled. Job/resume cards and profile panels are BuddyNext-rendered and already use BuddyNext identity; WCB's own `/jobs/` board and company pages remain WCB's surface.

## WB Listora bridge (registered in Pro)

`ListoraBridge` connects WB Listora's directory listings (the `listora_listing` CPT) to the community - the same "business app lives in Pro" pattern as WP Career Board. Guarded on `defined( 'WB_LISTORA_VERSION' )`.

- **Status-driven, not a dedicated approve hook.** WB Listora has no "listing approved" hook - listings move through post statuses (`pending` / `pending_verification` / `publish`) - so the bridge hooks WP-native `transition_post_status`: a transition INTO `publish` from any other status broadcasts + indexes; a transition OUT of `publish` withdraws the card (reversible - draft/trash, not deleted, so a re-publish restores the exact same card instead of orphaning its comments); `before_delete_post` removes the card permanently, because a hard delete of a published post skips the trash transition entirely.
- **Card content:** rendered through the shared bridge-card seam (`IntegrationActivity::render_bridge_card`, type `store`) with an excerpt - the author's own excerpt, falling back to the opening of the content - and a featured-image thumbnail when set. Added because the card originally shipped as an icon, a label and a title with no description, the least informative shape the feed can carry for a listing.
- **Both search and feed are gated on the owner's Integration Settings switches** (`buddynext_integration_enabled( 'listora', 'search' | 'feed' )`); `on_search_disabled()` purges the whole `listing` search-index type when the owner switches WB Listora's search off, the same behavior every other bridge's search toggle has.
- **No notification mirror yet.** WB Listora owns its own dashboard notification center; the bridge only adds feed activity plus the profile Portfolio panel (`Integrations\Listora\ListoraSocial`), until WB Listora ships a creation hook to mirror from.
- **Listings in Spaces** - the curated per-space listing showcase members submit to and a space team approves - is a separate class, `ListoraSpaceShowcase` under `Integrations\Listora`, not part of `ListoraBridge` itself. See the WB Listora integration page for the member/owner-facing walkthrough.

## Learnomy bridge (registered in Pro)

Learnomy is a custom-table LMS. Its Space (B2B team) and cohort models are Pro (`learnomy-pro`). Multiple files:

- **`LearnomyCommunityLink`** - the richest space link in the suite. A BuddyNext Space is linked to a Learnomy **course**, **Learnomy Space**, or **cohort** (stored by BuddyNext's space-link service as a `_bn_link:learnomy:{type}:{id}` row in `bn_space_meta`; Learnomy is a `SpaceLinkSource`, see [Building an addon](59-building-an-addon.md)). Membership flows in one direction (Learnomy → community): `learnomy_student_enrolled`/`_unenrolled`, `learnomy_pro_space_member_added`/`_removed`/**`_suspended`/`_resumed`**, `learnomy_pro_cohort_member_added`/`_removed` add/revoke the member on the linked Space (managed-only, so independent joiners are untouched, and not while another link on the space still grants access). Setting a link runs the service's Action-Scheduler **backfill** (500 members per run) to enrol existing members; source deletion (`learnomy_course_deleted` / `_pro_space_deleted` / `_pro_cohort_deleted`) releases the link. Reverse lookup: `linked_bn_spaces( $type, $id )` (public). Suspension mirrors as a revoke so a suspended member loses community access.
- **Link rules (1.3.0).** Public methods on `LearnomyCommunityLink`: `can_link_source( int $user_id, string $type, int $id ): bool` is true for the course's managing author or an administrator, the cohort's instructor, or the Learnomy Space's owner (or whoever manages Learnomy's settings), and never for someone who only manages the community. `set_link()` refuses an open community. `is_paused( int $bn_space_id ): bool` is true while the owner has switched the community off (the link is kept); `active_bn_spaces( $type, $id )` is `linked_bn_spaces()` without the paused ones, and everything that adds learners or advertises the community asks it, while removing a member who lost access still uses `linked_bn_spaces()`. Switching the community on again back-fills the roster. `viewer_can_see_source( string $type, int $id, int $viewer_id ): bool` asks Learnomy whether the viewer could open a course, so the community banner never names a draft or private course to someone who cannot.
- **Refreshing every card of a partner id.** `IntegrationActivity::refresh_cards_by_meta( string $type, string $meta_key, int $value, array $meta, array $opts = [], ?int &$next = null ): int` merges the given fields over every card of one partner id (all of an event's or a course's cards) and returns how many it changed. The older `refresh_by_meta( $type, $meta_key, $value, $meta )` is kept with its original four arguments and calls the same method. `$opts`: `user_id` limits it to one member's cards; `published_only` leaves withdrawn cards alone; `link_url` with `link_arg` points every card whose link carries `?link_arg=` at the new address and keeps its marker (a per-member card whose partner address changed); `batch` (with `after_id`) handles at most that many cards. When a batch was full, `$next` is set to the last card id so the caller can queue the next batch from there; otherwise it is `null`. Call it from the partner's update hook so a rename, new picture or new address reaches cards members already have.
- **`LearnomyBridge`** - outcome activity, one post per member per course: `learnomy_certificate_issued` → "completed the course and earned a certificate" card (verify-URL), which upgrades the member's existing "completed a course" card in place when one is there (a certificate issued later, by hand or after an expiry; same post, date, reactions and comments, via `IntegrationActivity::rewrite()`); `learnomy_course_completed` (priority 30, after Learnomy issues the certificate at 20) → "completed a course" card only when no active certificate exists. `learnomy_certificate_expired` rewrites the certificate card in place into the member's "completed a course" card (same post, date, reactions and comments, via `IntegrationActivity::rewrite_by_meta()`), or withdraws it when the course is gone; `learnomy_certificate_revoked` removes it. Both texts pass through `buddynextpro_learnomy_feed_text( $text, $kind, $user_id, $course_id )` (`$kind` is `completed` or `certificate`). Enrolment/progress produce no activity (outcomes only). The card is stamped with `linked_space_id( $course_id )`, so a completion in a linked course shows in **both** the member's profile **and** the linked Space's feed; unlinked courses stay profile/main-feed scoped.
- **Course changes reach existing posts.** Renaming a course, or changing its picture or address, updates the posts members already have in place, in batches of 200 cards. The first batch runs at once and the rest are queued as the Action Scheduler action `buddynext_pro_learnomy_refresh_cards` (args: course id, last card id), group `buddynext`. A certificate issued after a rename upgrades the existing post instead of adding a second, and renewing a certificate updates the member's one certificate post.
- **`LearnomyLinkController`** (REST `/learnomy-link*`), **`LearnomyMembershipGrant`** (a membership plan grants a Space), **`LearnomyAdminBridge`** (Community tab on the Learnomy-Space admin), **`LearnomySocial`** (profile enrolled / certifications / teaching panels), **`LearnomyFrontendBridge`**.

**Known gaps:** Learnomy-Space **sub-groups** (`lrn_pro_space_groups`) and **learning paths** are not yet linkable to a BuddyNext Space; Learnomy-Space **roles** are not mapped to BuddyNext-Space roles (members join as plain members).

## Eventonomy bridge (registered in Pro)

`EventonomyBridge` connects the Eventonomy events engine (custom `evnm_*` tables, not CPTs). The most complete suite bridge - it needs no host takeover because events are **natively space-aware**: `evnm_events.space_id` links an event to a BuddyNext Space, and the bridge simply reads it.

- **Feed activity, space-scoped:** `evnm_after_create_event` → "scheduled an event", `evnm_after_create_rsvp`/`_update_rsvp` (status `going`) notifies the organiser and posts no card (since 1.3.0 a plain RSVP is not announced; a card from before is retracted when the RSVP changes away from going). The event card is `IntegrationActivity::publish(..., (int) $event['space_id'], ...)`, so an event bound to a Space posts to that Space's feed AND the member's profile; unbound events stay profile/main-feed. `evnm_event_status_changed` publishes on → published and removes on cancel; `evnm_after_delete_event` removes.
- **Edit sync:** `on_event_updated` → `publish_event_surfaces`, which re-indexes search and, when `publish()` dedups an existing card (returns 0), calls `IntegrationActivity::refresh()` to update the card in place. Note the refresh payload must include `title` + `description` alongside `event_card_meta()` (image/date/venue) - the card's headline and preview are `link_meta['title']`/`['description']`, which `event_card_meta` does not carry; passing only the meta refreshed the date/venue but left the headline stale (fixed on 1.2.1).
- **Surfaces:** profile **Events** tab (Organizing / Going / Interested / Maybe), space **Events** tab (`render_space_events` - a **List / Calendar** toggle + **Create event** button), left-rail item, an upcoming-events sidebar widget, and notification mirroring via `evnm_notification_dispatch`.
- **Identity:** Eventonomy's `evnm_user_display_names` default is already WP `display_name` (= BuddyNext's), avatars use core `get_avatar()` (BuddyNext's `AvatarService` wins), and event pages are Eventonomy's own surface (linked via `evnm_event_permalink`) - so nothing to take over.
- **No double activity:** Eventonomy Pro ships its own BuddyPress `ActivityRecorder`, but it is guarded on `function_exists( 'bp_activity_add' )` / `bp_is_active()` and is inert on a BuddyNext (non-BuddyPress) site - only this bridge records activity.

### Space Events module (create-in-space)

Eventonomy's own group-events UX (`GroupEventStamp` + `EventsGroupTab`) binds to classic BuddyPress **groups** (`bp_get_current_group_id`, `groups_*`), which never resolve for a BuddyNext **Space**. `SpaceEventStamp` (`includes/Integrations/Eventonomy/SpaceEventStamp.php`) is the Space-equivalent: it feeds the same three Eventonomy seams so a member can create an event from a Space and have it auto-bound, without picking a space. Without it, nothing writes a Space `space_id` through the UI and the space Events tab has no feeder.

- `evnm_event_editor_fields` - on the create URL carrying `?bn_space={id}`, injects `space_id` (NEW events only) so it rides the editor block's context into `POST /events`. Auto-bind, no picker.
- `evnm_user_can_bind_space` - authorises a bind to a **real BN space id only** (returns the prior decision otherwise, never vouching for another layer's ids). Re-checked on create AND update, so a forged `?bn_space` is refused server-side.
- `evnm_available_spaces` - offers the member's own bindable spaces to the editor picker.
- **Create button** links to `evnm_event_create_link` (the dashboard `/manage-events/?evnm_section=create` URL) + `bn_space`, NOT the Submit Event page - that page 302-redirects and drops query args, so `bn_space` would be lost.
- **Authorisation** mirrors `Galleries::can_create_space_album`: admin always; space manager/moderator always; any active member unless the owner set the per-space `event_creators` field to `admins`. Also gated on Eventonomy's own `evnm_user_can_create_events`.

**List / Calendar views** (`render_space_events`, view carried in `?bn_eview`):

- **List** (default) - BuddyNext's own `render_event_grid` + pager over `EventBuckets::resolve_space` (matches the hub's card styling), or an inviting empty state.
- **Calendar** - reuses Eventonomy's own `eventonomy/calendar` block via `render_block( [ 'spaceId' => $space_id ] )`, exactly as Eventonomy Pro's group tab does; the block's `render.php` maps `spaceId` → `space_id` in its range query, so the month grid is scoped to this space. No reimplemented calendar. Verified embedded in the hub: the block's Interactivity region hydrates (month nav works), events link out to their Eventonomy pages, and it is responsive (mobile agenda layout) and dark-mode-cohesive out of the box. The toggle links are ordinary full-load navigations so the block hydrates cleanly; degrades to the list if the block is unregistered.

**Per-space owner controls** (fields registered by the bridge on `buddynext_register_space_fields`, rendered in the space Settings → Integrations panel guarded by `SpaceFieldRegistry::get_field('events_tab')`):

- `events_tab` (boolean, default `0`) - show the Events tab in this space. Mirrors `mvs_media_tab`/`mvs_documents_tab`; the space nav item is gated on it, so the tab is owner-opt-in (shown even when empty, so members can create the first event).
- `event_creators` (select, default `members`; `members`|`admins`) - who may add events. Editing an event's **content** stays **author-only** (Eventonomy's `Capabilities::user_can_manage_event`, unchanged - a space owner gets no edit rights over a member's event). This setting is the "who may add" door.

**Multi-space linking (an event in several spaces).** An event has one **home** space (`evnm_events.space_id`, set at creation) and any number of **additional** spaces via the many-to-many table `evnm_event_spaces` (Eventonomy `1.7.0`; `PRIMARY KEY(event_id, space_id)`, `KEY(space_id)`). Eventonomy's own space filter in `EventRepository` and `OccurrenceRepository` unions the two - `space_id = X OR EXISTS(a link row for X)` - so an event shows in every space it belongs to, in both the **list and the calendar**, with no per-space duplication of the event.

- **API (Eventonomy `EventService`):** `attach_space()` (authorised via `evnm_user_can_bind_space`), `detach_space()`, `spaces_for($id)` (home + links, de-duped). Links are cleaned up on event delete.
- **"Link event" (BN):** a button beside Create in the space toolbar (same door as Create - `can_bind_space`; `event_creators=admins` restricts both). Paste an event URL → `SpaceEventStamp::resolve_event_ref()` resolves it (slug via `find_by_slug`, or numeric id) → must be **published + public** → `attach_space`. Rejects bad links and non-public events with a specific notice. No-JS `<details>` + POST, handled on `template_redirect` (PRG). Creation stays single home space (unchanged).

**Organiser moderation - "Remove from space" (unlink).** The removal half of space control: a space owner/manager/moderator (or site admin) can detach any event that belongs to their space, in the space Events **List** view. It never deletes or edits the event. Multi-space aware: if the space is the event's **home**, it clears `space_id`; if it's an **additional link**, it drops that link (`detach_space`) - either way the event stays in every OTHER space it belongs to. Membership is checked against `spaces_for()` (home **and** links), so a linked event can be removed, not only one created there.

- Authority: `SpaceEventStamp::can_moderate_space_events()` (space `buddynext-manage-space`/`buddynext-moderate-space`, or `manage_options`) - a **space** authority, deliberately separate from event authorship. `unbind_from_space()` also verifies the event is currently bound to *that* space, then calls Eventonomy's public `EventService::update( $id, ['space_id'=>0] )` (no table writes). Eventonomy's own `authorize_space_binding` always permits an unbind (`space_id<=0`); the author-gate is only in its REST controller, so BN authorises the organiser itself.
- Two entry points (portfolio rule): a progressive `<details>` two-step **POST form** on the web (nonce; works without JS; handled on `template_redirect` with a PRG redirect + status notice), and `POST buddynext-pro/v1/spaces/{space_id}/events/{event_id}/unbind` for the app. The control renders only for organisers, only in List view, and never inside the row link.
- The `on_event_updated` hook then re-syncs surfaces - the space feed card follows `space_id` to 0.

**Visibility:** an event created in a space defaults to Eventonomy's `public` visibility (the creator can change it), and `resolve_space` already queries `visibility='public'`, so the space tab and the global calendar both show it - a private space's events are therefore public unless the creator narrows them.

## PWA

`PwaService` (`includes/PWA/PwaService.php`) is a first-party service, not a companion bridge, but it follows the same opt-out pattern. It is always wired (`Plugin::init()`), and on the front end it:

- Outputs the web-app manifest `<link>` in `wp_head`.
- Serves the manifest JSON and the generated service worker through REST routes (the service-worker response sets `Service-Worker-Allowed: /`).
- Enqueues the client bootstrap `assets/js/pwa/sw-register.js` (no inline script).

Two extension seams:

```php
// Customize the manifest array (name, theme_color, icons, ...).
add_filter( 'buddynext_pwa_manifest', function ( array $manifest ): array { /* ... */ return $manifest; } );

// Opt out of service-worker registration entirely (e.g. when another PWA owns the SW).
add_filter( 'buddynext_pwa_register_sw', '__return_false' );
```

The service skips entirely in wp-admin (the manifest only applies to the front end).

## BuddyXBridge

A theme bridge, always wired because it self-guards on the active template being `buddyx` or `buddyx-pro`. Without it, BuddyX wraps every `get_header()` in a `.container` div that constrains plugin layouts. The bridge hooks `buddyx_is_full_width_page -> true` on MediaVerse front-end pages (detected via the `mvs_page_*` option page IDs) so the theme skips its container wrapper for those surfaces. A future seam will map BuddyX Customizer values to `--bn-*` tokens via `buddynext_css_vars`.

## Notes / gotchas

- **Mirrored writes are flagged.** When a bridge copies an action a partner already recorded (a MediaVerse follow or lightbox comment, a Jetonomy reply, or the reverse), it runs the write inside `IntegrationActivity::as_mirror()`. A listener that rewards or counts actions should return early when `\BuddyNext\Feed\IntegrationActivity::is_mirror()` is true, so one member action is never paid twice. Guard the call with `is_callable()` for older BuddyNext versions.

- **Bridges never call companion code directly outside a guard.** Every companion class/function reference is wrapped in a `class_exists` / `function_exists` / `method_exists` check, so a partial or older companion build degrades instead of fataling.
- **Aspect toggle vs companion presence are independent gates.** A bridge surface runs only when the companion is active and the owner's Integration Settings toggle for that aspect (`buddynext_integration_enabled`) is on. Switching the aspect off removes that surface even if the companion is installed.
- **Companion table access is the bridge's job.** Jetonomy `jt_*` reads and the MediaVerse follow-graph access live inside the bridge classes; downstream templates and services consume bridge methods (for example `JetonomyBridge::user_discussions()`), never the companion schema.
- **Free/Pro boundary.** `JetonomyBridge` (+ listener), `WPMediaVerseBridge`, `GamificationBridge` (+ listener), `MemberBlogBridge`, `BuddyXBridge` and `PwaService` all live in Free and run regardless of Pro. `CareerBoardBridge`, `EventonomyBridge`, `LearnomyBridge` and `ListoraBridge` are business-application bridges that live in Pro and register on the same `buddynext_load_bridges` seam; all four are documented above. Pro also registers `WooCommerceBridge` and `PmproBridge` on a separate seam (`GrantBridgeRegistrar`, via `buddynextpro_membership_sources`) - those are membership-**grant** bridges for monetization, a different contract (`AbstractGrantBridge`) than a community-surfacing bridge, and are documented on [Membership Grant Bridges](53-membership-grant-bridges.md), not here.
- **Docblocks may lag code.** `JetonomyBridge`'s own docblock still mentions `jetonomy_show_community_nav`; the live code no longer registers it. When a comment and the source disagree, the source is authoritative.

### Cards and search rows for signed-in members only (1.3.1)

A partner item that any signed-in member may open, and nobody else (an Eventonomy event at its members level), is published with the members flag and indexed with the `members` visibility:

```php
\BuddyNext\Feed\IntegrationActivity::publish_for_members( $author, $verb, $url, $title, 'event', $excerpt, 0, $meta );
\BuddyNext\Feed\IntegrationActivity::set_audience_by_meta( 'event', 'event_id', $event_id, false ); // Level changed back: everyone again.
( new \BuddyNext\Search\SearchService() )->index( 'event', $event_id, $title, $excerpt, $author, 'members' );
```

The card is stored at `bn_posts.privacy = 'members'` and the row at `bn_search_index.visibility = 'members'`. Both are for an active member only: signed in, not held, not suspended (`MemberHold::is_active_member()`). A guest never gets either in a feed, Explore, the app API or the post page, and the post page answers 403. Only a partner publish can store the audience: a member's own post that asks for `members` means the composer's "Members only" chip and stays public.

### Explore keeps a gated Space's event cards only for a teaser (1.3.1)

Explore, For you and the REST explore feed read one predicate, `FeedService::explore_space_where()`. A plan-gated open Space is left out of it, event cards included. A partner that turns an event card into a teaser for a viewer who may not open it, and drops the card when it has none, can ask Free to keep those cards:

```php
add_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' ); // Default false.
```

Return true only beside a `buddynext_explore_deck_posts` callback (and the REST item filter) that replaces the card's `link_meta` with the teaser, so the full card is never shown. Pro registers it in `EventonomyBridge::init()` only when Eventonomy 2.0 (`evnm_get_events`) is active. With it false, a gated Space's event cards stay out like the rest of its posts. A private Space's cards are never kept.

The same flag switches the teasers on the gated Space's own page. The gate card (`partials/space-content-gate.php`) ends with an action a partner uses to add what an outsider may still see:

```php
do_action( 'buddynext_space_content_gate_after', $space_id, $viewer_id ); // Under the lock card; never the Space's posts.
```

Pro answers it with the Space's next upcoming Space members events as teasers (title, date and time, the Space, one join action), only for an open Space and only while the flag is true. The payload carries `when`, the date line in Eventonomy's own words as on every other event card ("Thu, Dec 31 · 6:00 pm UTC", since 1.3.5), beside `date_label` and `time_label`.
