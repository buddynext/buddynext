# Hooks: Moderation, Trust, and Authentication

The action and filter seams for content moderation (reports, removals, strikes, suspensions, shadow bans, appeals), the automated content-safeguard pipeline, and the authentication surface (two-factor, registration spam control, email verification, social login). This page is for developers building moderation tooling, anti-spam integrations, trust-and-safety dashboards, or custom sign-in providers. Every hook below is fired or applied by BuddyNext Free, so it is available without Pro - the same seams are where BuddyNext Pro's Moderation Rules engine plugs in.

![The moderation queue whose report, strike, suspension, and content-safeguard hooks are documented on this page](../images/moderation-queue.webp)

## Overview / Contract

- **Actions fire after the state change commits.** A removal, strike, or suspension action runs after the database write succeeds. Listeners that need the full row should re-fetch by ID through the relevant service (for example `buddynext_service( 'moderation' )`), not reconstruct it from the passed scalars.
- **The safeguard pipeline is a single filter.** Every automated content rule - banned words, blocked links, rate limits, duplicate holds, the new-member gate, and Pro's keyword/ML blocklists - resolves through one filter, `buddynext_safeguard_check`. It runs on create and on edit. Return a `WP_Error` to block, or pass the value through to allow.
- **Registration filters are gates or scores.** `buddynext_spam_protection_enabled` and `buddynext_registration_challenge_enabled` return booleans; `buddynext_registration_spam_score` returns an integer score; the domain-list filters return arrays. BuddyNext never blocks a sign-up by calling addon code directly - it reads these values.
- **Two-factor is advisory, never a hard block.** `buddynext_2fa_required_roles` surfaces a UI hint for the listed roles; BuddyNext does not refuse sign-in for a member who has not enabled 2FA.
- **The code is the contract.** Free ships no `docs/specs/HOOKS.md`; an earlier revision of this page cited one as a "locked" source of truth, and it does not exist. Where a signature below differs from the live `do_action()` / `apply_filters()` call site, the live code wins.

## The safeguard pipeline: `buddynext_safeguard_check`

This is the single most important seam on this page. Every post (and every edit) runs through `SafeguardService`, which executes the built-in automated checks in order and then applies `buddynext_safeguard_check` as the final gate. This is the extension point BuddyNext Pro's Moderation Rules engine hooks to add keyword blocklists and ML scoring, and the same seam your own anti-spam logic plugs into.

The built-in checks that run before the filter, in order (`SafeguardService::check()`):

1. Blocked IP (option `buddynext_blocked_ips`)
2. Banned words, site-wide (option `buddynext_banned_words`) and per-space (the space's own `banned_words` field, read through `buddynext_get_space_field()`)
3. Blocked link domains (option `buddynext_blocked_domains`)
4. Post rate limit per user (option `buddynext_post_rate_limit`)
5. Banned hashtags (resolved through `HashtagService::first_banned_in_text()`)

The filter runs here. Two gates run *after* it, and both return a hold-for-review verdict rather than a rejection:

6. Duplicate-content hold (option `buddynext_duplicate_post_window`)
7. New-member review gate (option `buddynext_new_member_post_threshold`)

The filter is deliberately placed before 6 and 7: a hold must never outrank a hard block, so a Pro severity=block rule wins over a new-member hold.

On a create, all of the above run. On an edit, `SafeguardService::check_content()` re-runs only the content-based checks (banned words, blocked domains, banned hashtags), because the rate-limit, duplicate, and new-member gates are create-time concerns. Either way, `buddynext_safeguard_check` runs, so your filter applies to both create and edit.

Because it runs on both, the filter is passed a final `$context` argument - `'create'` or `'edit'` - so your callback can draw the same line the built-ins do. **If your rule is a "how many/how often" rule, check it.** Anything counting an author's recent activity (rate limits, flood control, cooldowns) must skip `'edit'`: an edit is not a new post, and re-asking the question there means an author who has hit your cap can no longer edit the posts they already published. Content rules (banned words, links, ML scoring) should keep running on edits, or editing becomes a way to smuggle content past you.

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_automatic_sanction_failed` | action | An automatic sanction (strike, suspension, shadow-ban) could not be applied. Fires so a site can alert a human rather than let the moderation rule fail silently - the report stays open and nothing was applied. | `int $user_id, string $sanction, string $reason` |
| `buddynext_safeguard_check` | filter | A post is about to be saved (create or edit), after the built-in automated checks pass | `true\|WP_Error $result, int $user_id, string $content, string $link_url, string $context, string $object_label, bool $held` (seventh argument `$held` since 1.3.1: `true` when the duplicate-post or new-member gate will hold the post anyway, so a paid check such as AI moderation can skip; only the create pass for a post supplies it; sixth argument since 1.3.0, the English key of what is being written: `'post'`, `'comment'`, `'caption'`, `'album name'`, `'album description'`, `'space name'`, `'space description'`, `'space field'`, `'profile field'`, `'poll option'`, `'direct message'`; a post create always passes `'post'`) |
| `buddynext_client_ip` | filter | The one client-address resolver (`SafeguardService::client_ip()`) runs. Every IP reader uses it: the IP blocklist, the sign-up limit, the login / lost-password / reset / change-email limits and the social sign-in limit. Default is `REMOTE_ADDR`; forwarded headers are never trusted on their own, so map them here only when your proxy sets them. A value that is not a valid IP resolves to `''` and the limits fail open. Example: `add_filter( 'buddynext_client_ip', fn( $ip ) => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip );` (Cloudflare only). | `string $ip` |
| `buddynext_report_reasons` | filter | The report reason list is built (default: `spam, harassment, misinformation, inappropriate, fake, impersonation, other`) | `string[] $reasons` |
| `buddynext_moderation_auto_actions` | filter | A report has just been inserted, deciding which automated actions to apply (Free returns empty; Pro stacks actions here) | `array $actions, array $report` |
| `buddynext_suspension_reasons` | filter | Building the reason list moderators pick from when suspending a member. Keep `other`: it is the free-text fallback and requires a note. Since 1.2.4. | `array $reasons` (code => member-facing label) |
| `buddynext_can_resolve_appeals` | filter | Deciding who may read and decide appeals (wp-admin, Community Admin and REST). Default is the `buddynext-moderation/resolve-appeals` ability (site administrators and the community `admin` role, remappable on the Roles tab); return `true` for a dedicated trust team. Since 1.2.5. | `bool $allowed, int $user_id` |

> **Note:** `$result` is `true` when every built-in check passed. To block content, return a `WP_Error`. To allow it, return `$result` unchanged. Returning a non-`WP_Error`, non-`true` value is treated as allow. The `pending_review` error code is intentionally non-fatal upstream - callers save the post with a pending status rather than discarding it - so reserve `WP_Error` returns from your filter for content you genuinely want rejected.

### Auto-action shapes for `buddynext_moderation_auto_actions`

Each entry in the returned array is an associative array with at least an `action` key. The supported shapes:

```php
array( 'action' => 'remove',  'reason' => 'string' );
array( 'action' => 'warn',    'user_id' => 123, 'reason' => 'string' );
array( 'action' => 'suspend', 'user_id' => 123, 'reason' => 'string', 'duration_days' => 7 );
```

## Pre-moderation (1.1.6)

Pre-moderation holds a post for review before it appears. It is **developer-only by design**: there is no owner setting, and the retired `buddynext_premod_mode` *option* is deliberately not read. Honouring a stale stored value would leave a site silently holding posts with no UI to turn it off or to find them, so the mode comes from a filter or not at all.

| Hook | Type | Default | Parameters |
|---|---|---|---|
| `buddynext_premod_mode` | filter | `'off'` | `string $mode` - one of `off`, `new_members`, `links`, `all` |
| `buddynext_premod_new_member_count` | filter | `1` | `int $limit` - how many of a new member's first posts to hold |

Hold the first three posts from every new member:

```php
add_filter( 'buddynext_premod_mode', fn() => 'new_members' );
add_filter( 'buddynext_premod_new_member_count', fn() => 3 );
```

Held posts surface in the moderation queue's Pending tab. Turning the mode back to `off` releases nothing on its own - anything already held still needs a decision there, which is the reason this is not a setting an owner can toggle blind.

## Moderation event actions

These fire after a moderator (or an auto-action) acts on content or a member. Trust-and-safety integrations and gamification penalties hook these.

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_report_created` | action | A member submits a report | `int $report_id, string $object_type, int $object_id, int $reporter_id` |
| `buddynext_content_removed` | action | Reported content is removed (by a moderator or an auto-action) | `string $object_type, int $object_id, int $actor_id` |
| `buddynext_post_auto_hidden` | action | A post reaches the report threshold and is put "Under review" (reversible; not a takedown) | `int $post_id` |
| `buddynext_login_reportable_gate_codes` | filter | A sign-in was refused by a gate on `wp_authenticate_user` or `authenticate`. A member who proved their password reads the message of a listed code; everything else gets the generic failure. Add your account-state gate here, never a network or anti-automation refusal. Default `bn_pending_approval` | `string[] $codes` |
| `buddynext_auto_hide_min_account_age_days` | filter | Counting reports toward the auto-hide threshold, and the default for Pro's report-threshold rules. Reports from accounts younger than this many days do not count, so a batch of new accounts cannot hide a post with no moderator involved. Default `7`; the system reporter (id `0`) always counts (1.2.0) | `int $days` |
| `buddynext_post_restored` | action | An auto-hidden post is restored when its reports are cleared | `int $post_id, int $actor_id` |
| `buddynext_comment_hidden` | action | A comment reaches the report threshold and is put "Under review" (the comment mirror of `buddynext_post_auto_hidden`) | `int $comment_id, int $actor_id` (actor `0` = the automatic threshold) |
| `buddynext_reports_actioned` | action | Every open report on one object is resolved or dismissed; an integration closes its own copy | `string $object_type, int $object_id, string $status, int $actor_id` |
| `buddynext_comment_restored` | action | An auto-hidden comment is restored when its reports are cleared | `int $comment_id, int $actor_id` |
| `buddynext_user_warned` | action | A member is issued a warning | `int $user_id, int $actor_id, string $reason` |
| `buddynext_strike_issued` | action | A strike is recorded against a member | `int $strike_id, int $user_id, int $actor_id` |
| `buddynext_user_suspended` | action | A member is suspended | `int $user_id, int $actor_id, string $reason, ?string $expires_at` |
| `buddynext_user_unsuspended` | action | A suspension is lifted | `int $user_id` |
| `buddynext_member_suspended` | action | Member-domain mirror of a suspension | `int $user_id, int $by_user_id` |
| `buddynext_member_unsuspended` | action | Member-domain mirror of an unsuspension | `int $user_id, int $by_user_id` from every call site, including the wp-admin Members screen. That screen used to fire `$user_id` alone, which killed a typed two-parameter listener with an `ArgumentCountError`; it now passes `get_current_user_id()` as the actor. No default is needed. |
| `buddynext_user_shadow_banned` | action | A member is shadow-banned (their content stays visible only to themselves) | `int $user_id, int $actor_id, string $reason` |
| `buddynext_user_shadow_ban_removed` | action | A shadow ban is lifted | `int $user_id, int $actor_id` |
| `buddynext_appeal_submitted` | action | A member appeals a moderation decision | `int $user_id, int $appeal_id, string $type, int $suspension_id` |
| `buddynext_appeal_resolved` | action | An appeal is decided | `int $appeal_id, int $user_id, string $decision` |
| `buddynext_space_user_banned` | action | A member is banned from a space | `int $space_id, int $user_id, int $banned_by` |
| `buddynext_space_user_unbanned` | action | A space ban is lifted | `int $space_id, int $user_id` |

> **Note:** Some events have two flavours. The `buddynext_user_*` suspension events are the moderation-domain canonical events; the `buddynext_member_*` variants are the member-domain mirrors fired from the admin Members screens. Hook whichever matches where you need to react; do not assume both fire on every code path.

## Reporter-side visibility (1.1.6)

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_reporter_hidden_statuses` | filter | Building a member's feed, resolving which report statuses keep the reported content hidden from the member who reported it | `string[] $statuses, int $viewer_id` |

Reporting something removes it from the reporter's own feed, and by default it stays gone for **every** report status - including `dismissed` and `resolved`.

That default is deliberate. Reporting is a statement about what the member wants in their own feed, and a moderator disagreeing about the content does not change what that member asked for. Dismissing a report therefore does not put the post back in front of the person who reported it. This matches Facebook, X and Instagram, and it matches the promise the UI already makes when it removes the card on report.

An owner who reads a dismissal as "we checked, it is fine, show it again" can drop `dismissed` (and/or `resolved`) from the list:

```php
add_filter( 'buddynext_reporter_hidden_statuses', function ( array $statuses, int $viewer_id ): array {
    // Treat a dismissed report as "no longer hidden" on this site.
    return array_values( array_diff( $statuses, array( 'dismissed' ) ) );
}, 10, 2 );
```

This filter only affects the reporter's own view. It never reveals content moderation has actually removed, and it never hides content from anyone else.

## Moderation-queue render seams

The Community Admin moderation queue and the member-facing report modal expose theming seams so you can add row actions or panel content without forking the templates.

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_mod_queue_row_actions` | action | A Community Admin report row's action cell renders, before the built-in actions | `array $report` (hydrated `ModerationService::get_queue()` item) |
| `buddynext_moderation_queue_before` | action | Before the Community Admin report list renders | - |

`buddynext_mod_queue_columns` was removed in 1.2.2 along with the standalone `/moderation/` page whose table it filtered; the report list in Community Admin is not a table.
| `buddynext_part_space_settings_panel_moderation_before` / `_after` | action | Around the space moderation settings panel | `array $args` |

> **Tip:** The `_part_*` modal and panel seams follow the same four-hook contract as every other BuddyNext template part (`_before`, `_after`, `_args`, `_classes`). For the full convention, see Hooks: Template Parts.

## Authentication: two-factor

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_2fa_enabled` | action | A member turns on two-factor authentication | `int $user_id` |
| `buddynext_2fa_disabled` | action | A member turns off two-factor authentication | `int $user_id` |
| `buddynext_2fa_required_roles` | filter | Deciding whether 2FA is advised for a user (default: empty = advised for nobody) | `array $roles` |
| `buddynext_2fa_issuer` | filter | Building the `otpauth://` provisioning URI; sets the label shown in the authenticator app (default: site name) | `string $issuer` |

## Authentication: registration and spam control

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_spam_protection_enabled` | filter | Deciding whether registration spam protection runs | `bool $enabled` |
| `buddynext_register_rate_limit` | filter | Resolving the max registrations per window (default from option `buddynext_reg_rate_limit`) | `int $max` |
| `buddynext_registration_spam_score` | filter | Scoring a registration attempt; higher is spammier | `int $score, array $ctx` |
| `buddynext_registration_blocked` | action | A registration is rejected as spam | `array $ctx, int $score` |
| `buddynext_registration_honeypot_field` | filter | The honeypot field name on the sign-up form (default `bn_website`) | `string $field` |
| `buddynext_public_signup_open` | filter | Deciding whether guests are offered a way to sign up (header Register link, guest cards, hashtag buttons, the login page link, partner plugins' sign-up links). Default true for the open and approval modes, false for invite-only and closed. Since 1.3.4. | `bool $open, string $mode` |
| `buddynext_password_min_strength` | filter | The password strength a member must reach on sign-up, reset and password change, as a zxcvbn score (0 very weak to 4 strong; WooCommerce's `woocommerce_min_password_strength` works the same way). Default 3 (medium). 0 keeps only the 8-character minimum. Since 1.3.4. | `int $strength` |
| `buddynext_password_error` | filter | The reason a password is refused on the server, or `''` to accept it. Return a message to add your own rule. Since 1.3.4. | `string $error, string $password, array $user_inputs` |
| `buddynext_registration_allowed_domains` | filter | The email-domain allowlist for sign-up | `array $allowed, string $email` |
| `buddynext_disposable_domains` | filter | The disposable-email-domain blocklist | `array $domains` |
| `buddynext_registration_challenge_enabled` | filter | Whether a registration challenge (captcha-style) is shown | `bool $on` |
| `buddynext_registration_pending` | action | A new account is created but awaits verification or approval | `int $user_id, string $email` |
| `buddynext_registration_fields_saved` | action | Custom registration field values are stored | `int $user_id, array $values, array $fields` |
| `buddynext_member_approved` | action | A pending registration is approved | `int $user_id` |

## Authentication: email verification and social login

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_send_verification_email` | action | A verification email is about to be sent | `int $user_id, string $token_url` |
| `buddynext_user_verified` | action | A member completes verification | `int $user_id` |
| `buddynext_email_verified` | action | A member's email address is confirmed via the verify link | `int $user_id` |
| `buddynext_email_change_requested` | action | A member requests an email-address change (pending confirmation) | `int $user_id, string $new_email` |
| `buddynext_email_changed` | action | An email-address change is confirmed | `int $user_id, string $new_email` |
| `buddynext_oauth_providers` | filter | The OAuth provider definitions are assembled | `array $providers` |
| `buddynext_auth_social_providers` | filter | The social provider buttons rendered on login / signup / connected-accounts | `array $providers` |
| `buddynext_social_icon` | filter | A social-LOGIN provider's button icon is resolved (login / signup / connected accounts). It does NOT affect the profile hero's social-link chips - those icons are a hardcoded map with no filter | `string $icon, string $provider_id` |
| `buddynext_social_user_created` | action | A new account is created from a social login | `int $user_id, string $provider_id, array $profile` |

## Authentication: private community access (1.0.7)

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_private_community_can_access` | filter | Deciding whether the current visitor may access the community, while Private Community mode is on (Settings → Privacy & Data → Private Community) - gates both the hub-page redirect and the REST answer (401 for a guest, 403 for a signed-in member you refuse) | `bool $can_access` (default: `is_user_logged_in()`) |
| `buddynext_private_community_public_hub` | filter | On a private community, deciding whether guests may open a hub. Default: only the auth hub, so a guest can sign in. An add-on's sales page (Pro's membership pricing) opts in here. Since 1.2.4. | `bool $public, string $hub` |

`PrivateCommunity::can_access()` is the single access seam for membership plugins. By default it grants access to any logged-in visitor. A membership plugin (Paid Memberships Pro, WP Fusion, MemberPress) filters this to decide on its own terms - for example, requiring an active plan or a required tag, not just a login. Return `false` to send a visitor to the login (or upgrade) page like a guest; return `true` to grant access. The filter only runs when Private Community mode is enabled - it has no effect while the community is public.

```php
// Require an active "pro" membership tag, not just a login, once Private
// Community mode is on.
add_filter(
	'buddynext_private_community_can_access',
	function ( bool $can_access ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		return (bool) wpf_has_tag( get_current_user_id(), 'pro-member' );
	}
);
```

## Authentication: login and logout redirects (1.0.7)

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_redirect_url` | filter | Resolving the login / logout / onboarding redirect URL, after the owner's Settings > Registration & Login value (or the built-in default) has already been applied - runs last, so it has the final say | `string $url, string $context, string $fallback` |
| `buddynext_redirect_logged_in_from_auth` | filter | A signed-in member opens the login/signup hub. Default `true` (send them to the activity feed), `false` once a redirect loop is detected. Return `false` to keep signed-in members there, for example when a membership gate shows an upgrade prompt on that page (1.2.1) | `bool $redirect, int $user_id` |
| `buddynext_content_removal_handled` | filter | Moderation asks whether reported content was actually taken down. Core answers for `post`, `comment` and `message`; return `true` for an object type you own | `bool $handled, string $object_type, int $object_id, int $actor_id` |
| `buddynext_removable_object_types` | filter | A report queue decides whether to offer Remove content. The object types a takedown handles (default `post`, `comment`, `message`; the WPMediaVerse bridge adds `media` and the Jetonomy bridge adds `jetonomy_topic` and `jetonomy_reply`). Add a type here when you claim it on `buddynext_content_removal_handled` | `string[] $types` |
| `buddynext_private_community_exempt_routes` | filter | The private-community gate resolves which route prefixes are exempt, for callers that are legitimately never logged in | `string[] $exempt, WP_REST_Request $request` |
| `buddynext_terms_consent_recorded` | action | A member's terms consent is recorded. Hook it if you owe a stricter compliance duty, such as a written audit log or an external consent store | `int $user_id, int $terms_page, string $source` |

`RedirectSettings::resolve()` is the one place every login, logout, and onboarding redirect passes through - the BuddyNext auth hub, `wp-login.php`, a theme login form, and programmatic sign-in all resolve through it. `$context` is one of `'login'`, `'logout'`, or `'onboarding'`; `$fallback` is the built-in default for that context (for example, the activity feed for login). Send a member to a custom dashboard or an external portal without touching the settings UI:

```php
add_filter(
	'buddynext_redirect_url',
	function ( string $url, string $context, string $fallback ): string {
		if ( 'login' === $context ) {
			return home_url( '/dashboard/' );
		}
		return $url;
	},
	10,
	3
);
```

> **Note:** WordPress's own `wp_safe_redirect()` at the apply point is the safety net - an off-site target still needs `allowed_redirect_hosts` or it falls back to `$fallback`.

## More moderation, auth, and onboarding seams

Narrower hooks around report handling, the sign-up and login screens, and onboarding. Same table shape as above.

### Moderation and safeguards

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_premod_is_trusted` | filter | A post is about to be held by pre-moderation. Return `true` to exempt a trusted author. | `bool $trusted, int $user_id, array $data` |
| `buddynext_rate_limit_exempt` | filter | The post rate limit is checked. Default: site admins and moderators are exempt. One filter lifts every post throttle, for example during an import replay. | `bool $exempt, int $user_id` |
| `SafeguardService::bulk_import( callable $work )` | function | Wrap an import, seeder or migration in it and the post, comment and Pro anti-flood rate limits stand down for that work (WP-CLI runs count automatically). Banned words, blocked links and domains still apply. Code only: nothing in a request can turn it on. `SafeguardService::is_bulk_import()` reads it. | `callable $work` |
| `buddynext_report_reason_labels` | filter | Report reason labels are resolved. Pair with `buddynext_report_reasons`, which decides which reasons exist. | `array $labels` (slug => label) |
| `buddynext_reportable_object_types` | filter | A report is filed. The closed list of object types that may be reported (default `post`, `comment`, `user`, `space`, `message`, `media`). A `space` report goes to the site queue only, never to that space's own moderators. Forum types (`jetonomy_topic`, `jetonomy_reply`) are accepted only while the Jetonomy bridge copies a forum flag in, never from the member report route. | `string[] $types` |
| `buddynext_object_exists` | filter | A report, reaction or comment names an object BuddyNext does not own, or search meets a row of a partner type. The plugin that owns the type answers whether the id exists, so a write aimed at nothing is refused with 404 and a search row whose item is gone is dropped and removed from the index. Return null when the type is not yours. The media bridge answers for `message` and `media`; the Jetonomy, Career Board, Listora and Eventonomy bridges answer for `discussion`, `job`, `listing` and `event`. | `bool\|null $exists, string $object_type, int $object_id` |
| `buddynext_report_target_hidden` | filter | A member reports something BuddyNext does not own. The plugin that owns the type answers whether the member can see it; true refuses the report with the same 404 as content that is gone. Default true for `message` and `media`, false for any other type. The media bridge answers for both: a photo the member can open, or a message in a conversation they are in. Since 1.3.6. | `bool $hidden, string $object_type, int $object_id, int $reporter_id` |
| `buddynext_object_exists_prime` | action | A page of partner objects is about to be checked (search results, a notification or report page). Read every id in one query so the per-id `buddynext_object_exists` answers that follow cost nothing. `\BuddyNext\Core\ObjectLabels::answer_for( $type, $lookup )` registers both halves from one lookup that returns the existing ids, or null when it cannot tell. | `string $object_type, int[] $ids` |
| `buddynext_report_space` | filter | A report is filed on something an integration owns. Return the space whose moderators should handle it; 0 leaves it to the site's moderators. | `int $space_id, string $object_type, int $object_id` |
| `buddynext_removed_content_author` | filter | A takedown notice needs the author of removed content. An extension that claimed its own object type resolves the author here. | `int $author_id, string $object_type, int $object_id` |
| `buddynext_object_label` | filter | A moderation object gets its label in reports and the log. Name your own object type here, or moderators see a bare "Thing #12". | `string $label, string $object_type, int $object_id` |
| `buddynext_engagement_object_types` | filter | Reactions and comments check which object types they accept (default `post`, `comment`). | `string[] $types` |
| `buddynext_run_moderation_jobs` | action | An admin clicks "Run scheduled moderation jobs now" on the moderation log, or runs it through the REST API or an AI tool. Background jobs such as the Pro AI sweep listen and run on demand. | none |
| `buddynext_account_status_appeal` | action | Inside the suspension banner, after the appeal form or note, so an add-on can extend the appeal experience. | `array $suspension, bool $has_pending_appeal, int $user_id` |

### Sign-up, login, and verification

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_auth_rate_limit` | filter | A credential endpoint reads its attempt cap per 15 minutes (default `10`; `0` disables it). | `int $max, string $action` (`login`, `login_ip`, `lost`, or `reset`; the two `login` actions count failed sign-ins only) |
| `buddynext_gate_unverified` | filter | An unverified member is about to be held on the verify screen (also applied to REST requests). Return `false` to let them through. | `bool $gate, int $user_id` |
| `buddynext_pending_member_page` | filter | A member who waits for approval is signing in (since 1.3.5). Return a page of your own plugin to let them sign in to it, or `''` (default) to refuse. Not used on a network. Not asked when another plugin's REST or AJAX sign-in box names no destination: that sign-in is refused. | `string $page, int $user_id, string $requested` |
| `buddynext_pending_member_request` | filter | A member who waits for approval opened a page or REST route (since 1.3.5). Return `true` only when your plugin itself answers it; they are signed in for that request and count as signed out everywhere else. | `bool $own, int $user_id` |
| `buddynext_enforce_2fa_enrolment` | filter | A member whose role requires 2FA is about to be held on the setup screen. Return `false` to skip the hold. | `bool $enforce, int $user_id` |
| `buddynext_social_email_verified` | filter | A social login decides whether the provider vouches for the email address. Revoke trust for a provider you do not want to rely on. | `bool $verified, string $provider_id, array $claims` |
| `buddynext_default_login_redirect` | filter | A login without `?redirect_to=` picks where to send the visitor. Return `''` to always use the owner's After login setting. | `string $destination, string $referer` |
| `buddynext_post_register_redirect` | filter | A freshly registered member is sent on. Pro uses it to resume a checkout started before sign-up. | `string $url, int $user_id, array $params` |
| `buddynext_signup_form_fields` | action | At the top of the sign-up form, inside the `<form>`. Any input tagged `data-bn-signup-extra` is forwarded into the `POST /auth/register` body; validate it server-side. | none |
| `buddynext_signup_subtitle` | filter | The sign-up screen's sub-heading is resolved. | `string $subtitle` |
| `buddynext_invite_request_url` | filter | The "Request an invitation" button on the invite-only sign-up screen is built (default a `mailto:` to the admin email; `''` hides the button). | `string $url, string $invite_token` |
| `buddynext_invite_space_join_failed` | action | A member registered through an invite that names a space, but joining that space failed. | `int $user_id, int $space_id, WP_Error $error` |
| `buddynext_invite_csv_max_rows` | filter | An invite CSV is uploaded. Caps the rows processed per upload (default `500`). | `int $max` |
| `buddynext_legal_page_url` | filter | A terms or privacy page URL is resolved for the sign-up and social sign-up consent line, the app config legal links and the cookie banner policy link. Answer for terms hosted off-site. Applied on every path, including unreadable pages. | `string $url, int $page_id` |
| `buddynext_unverified_purge_days` | filter | The cron purge reads how many days a never-verified account is kept (default `7`; `0` disables the purge). | `int $days` |
| `buddynext_owns_core_auth_links` | filter | Core's `login_url`, `register_url` or `lostpassword_url` is being answered on the front end. BuddyNext returns its own login, signup and reset pages (with the page the visitor is on carried as `redirect_to`). Return `false` to leave core's addresses alone. Since 1.2.5. | `bool $takes_over` |
| `buddynext_unverified_account_keep` | filter | The cron purge is about to delete a never-verified account past the grace period. It only ever sees accounts made through BuddyNext's own sign-up, so another plugin's accounts need nothing here. Return `true` to keep it. Default keeps an account that has posted; BuddyNext Pro keeps paying members. Since 1.2.5. | `bool $keep, int $user_id` |
| `buddynext_auth_show_form_logo` | filter | The auth card decides whether to repeat the logo above the form (default `false`; the theme header already shows it). | `bool $show` |
| `buddynext_login_url` | filter | Every BuddyNext Log in link, guest gate and email sign-in link is built. Return another login page; `redirect_to` is added afterwards. Since 1.2.6. See [Use Your Own Login, Sign-up or Reset Page](57-your-own-login-page.md). | `string $url, string $destination` |
| `buddynext_signup_url` / `buddynext_reset_url` / `buddynext_verify_url` | filter | The sign-up, Forgot password, and email-verification screen URLs are resolved. Defaults are `{auth}/signup/`, `{auth}/reset/`, and `{auth}/verify/`. The link inside the reset email always opens the BuddyNext reset screen. | `string $url` |

### Onboarding

| Hook | Type | Fired when | Parameters |
|---|---|---|---|
| `buddynext_onboarding_should_redirect` | filter | A request is about to be redirected to the onboarding wizard. `true` by default only on BuddyNext's own pages (since 1.3.5), so another plugin's checkout, listing or job page stays open. Return `false` to let a route opt out without disabling onboarding; the member then gets a non-blocking "Finish setting up your profile" card (Continue / Not now, hidden for a day) instead of the redirect. | `bool $should_redirect, int $user_id, string $hub` |
| `buddynext_onboarding_show_prompt` | filter | The "Finish setting up your profile" card is about to show on an opted-out page. Return `false` to hold it on this page (a lesson player, a checkout step); it shows on the member's next page. `false` by default on a cart, a checkout and a page with a listing, job, resume, event or credits form (since 1.3.5). Learnomy holds it on its lesson and quiz pages. Since 1.3.4. | `bool $show, int $user_id` |
| `buddynext_onboarding_render_extra_steps` | action | The onboarding page renders sections for steps added through `buddynext_onboarding_steps`. Each add-on prints its own `bn-ob-step` section at its position. | `array $steps, array $step_pos, int $user_id` |

## Examples

> **Runnable snippet:** a site that keeps its own or a third-party login and sign-up pages (`buddynext_owns_core_auth_links`, `buddynext_signup_url`) is in [`buddynext/buddynext-snippets`](https://github.com/buddynext/buddynext-snippets) at `auth/use-your-own-login-and-signup-pages.php`. Its header says what to change and how it was checked.

> **Runnable snippet:** keeping the spaces directory listing open to guests on a private community, and only that (`buddynext_private_community_public_hub`) is in [`buddynext/buddynext-snippets`](https://github.com/buddynext/buddynext-snippets) at `private-community/open-a-page-to-guests.php`. Its header says what to change and how it was checked.

### Add a custom safeguard via `buddynext_safeguard_check`

The example below blocks any post that contains more than two links, on top of BuddyNext's built-in checks. Because the filter runs on both create and edit, this rule applies to edited posts too.

```php
add_filter(
	'buddynext_safeguard_check',
	function ( $result, $user_id, $content, $link_url ) {
		// Respect any earlier rejection (built-in check or another plugin).
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Trusted roles bypass the rule.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return $result;
		}

		// Reject posts with more than two URLs - a common spam pattern.
		if ( preg_match_all( '#https?://#i', $content ) > 2 ) {
			return new WP_Error(
				'too_many_links',
				__( 'Posts can include at most two links. Please remove some and try again.', 'my-ext' )
			);
		}

		return $result;
	},
	10,
	4
);
```

> **Warning:** Always return `$result` unchanged when you do not want to block, and short-circuit on an existing `WP_Error` so you do not mask a rejection from a higher-priority rule (including BuddyNext Pro's Moderation Rules). Returning `true` unconditionally would silently override every other safeguard.

### Penalise the recipient on a strike (gamification)

```php
add_action(
	'buddynext_strike_issued',
	function ( $strike_id, $user_id, $actor_id ) {
		// Deduct trust points from the struck member.
		my_gamification_adjust_points( $user_id, -50, 'moderation_strike' );
	},
	10,
	3
);
```

### Reject sign-ups from a disposable-email domain you maintain

```php
add_filter(
	'buddynext_disposable_domains',
	function ( $domains ) {
		$domains[] = 'throwaway.example';
		return $domains;
	}
);
```

## Notes and gotchas

- **The safeguard filter does not see the post ID** - the post has not been saved yet on create. If you need post context, key your logic off `$user_id` and `$content`.
- **`buddynext_moderation_auto_actions` is empty in Free.** Returning actions from it is how Pro (or you) drive automatic remove/warn/suspend off a report. Each action you add executes immediately after the report row is written, so guard against double-acting on the same report.
- **Suspension and member events come in pairs.** Listen on the event that matches your trigger surface (moderation queue vs admin Members screen); do not register the same handler on both expecting one fire.
- **2FA is never a hard gate.** If your integration must enforce 2FA, enforce it in your own login flow - BuddyNext only surfaces it as advisory via `buddynext_2fa_required_roles`.
- **Free vs Pro.** Every hook on this page is Free. BuddyNext Pro adds no new safeguard seam - it extends the same `buddynext_safeguard_check` and `buddynext_moderation_auto_actions` filters, which is exactly why your custom rules and Pro's rules engine coexist on one pipeline. For the search and admin seams, see Hooks: Search, Hashtags, Sidebar, and Admin.

## Holding a sign-up back (for plugins with their own verification)

BuddyNext is open by default: an account from any registration path (a shop customer, `wp_insert_user`, an import) is listed and welcomed as normal. Nothing is held unless a plugin opts in.

A plugin that keeps its own "not verified yet" state opts in with one filter and follows one contract:

1. **Register the key.** Add the plugin's own user meta key to `buddynext_member_hold_meta_keys`. A member whose meta holds any non-empty value other than `0` is held: not welcomed, and left out of Members, search and suggestions. The directory reads the key list in one query, not per member.
2. **Set the flag before `user_register` finishes.** BuddyNext reads it on `user_register` (priority 20). Put the flag on the new user with core's `insert_user_meta` filter, or `meta_input` in the `wp_insert_user` data, so it exists when the welcome is decided.
3. **Release with one action.** When the member verifies, delete the flag first, then fire `do_action( 'buddynext_user_verified', $user_id )`. BuddyNext sends the welcome and lists the member on that action. If the opened link proves the address the account has now, call `buddynext_service( 'verification' )->mark_verified( $user_id )` instead of firing the action yourself: it fires the same action and also records the address as confirmed, so a site that runs BuddyNext's own verification does not ask the member a second time.

```php
add_filter( 'buddynext_member_hold_meta_keys', static function ( array $keys ): array {
	$keys[] = '_acme_email_unverified';
	return $keys;
} );

// At sign-up: mark the user before user_register completes.
add_filter( 'insert_user_meta', static function ( array $meta, $user, bool $update ): array {
	if ( ! $update ) {
		$meta['_acme_email_unverified'] = '1';
	}
	return $meta;
}, 10, 3 );

// When the member confirms their email.
function acme_mark_verified( int $user_id ): void {
	delete_user_meta( $user_id, '_acme_email_unverified' );
	do_action( 'buddynext_user_verified', $user_id );
}
```

`ApprovalGuard::is_held( $user_id )` answers the same question for a single member, for code that needs to check.
