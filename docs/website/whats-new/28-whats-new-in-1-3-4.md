# What's New in 1.3.4

This release adds a way to put existing members into an auto-join space, pinned conversations and more Abilities for assistants and automations. It also hides settings for features you have switched off, so each screen shows only what can happen.

> **Note:** BuddyNext free and BuddyNext Pro are released together. Update both at the same time and test them together.

## Headline features

- **Add existing members to an auto-join space.** In **Space settings**, once auto-join is saved on, a site admin can add the members who joined before it was switched on. The same action runs from REST and WP-CLI. See [Managing Members](../spaces/04-managing-members.md) and [WP-CLI](../developer-guide/38-wp-cli.md).
- **Pin a conversation.** Pin a conversation from its info panel to keep it at the top of your messages. A pin is your own. See [Direct Messaging](../messaging-notifications/01-direct-messaging.md).
- **More Abilities.** Search, hashtags, space invites, scheduled posts and drafts, announcements and onboarding status in Free, and broadcasts, drip sequences, analytics, moderation rules and member labels in Pro. See [Abilities API](../developer-guide/24b-abilities-api.md).

## Better for site owners

- **Blocked email domains** name the refused domain, and blocking a domain also blocks its subdomains. See [Registration](../accounts-access/01-registration.md).
- **Settings show only what applies.** Options that need another switch stay hidden until it is on and keep their saved values. Notification settings, Space settings and the setup wizard follow the same rule.
- **Closed and invite-only sign-up.** Guests are offered Log in, not Sign up, anywhere on the site.
- **A hidden or missing profile** opens one neutral "This profile isn't available" page. See [Member Profiles](../members/01-member-profiles.md).
- **Pro billing.** Billing details show only to members who can be billed, and the Discount line appears only when a coupon took money off. With Monetization off, the plans, subscriptions and billing REST routes are not registered. See [Coupons and Tax](../pro/23-coupons-and-tax.md).

## Better for members

- **Search** shows a clear empty state per tab, and result cards open the post or item.
- **Onboarding** no longer asks again for a name or username you gave at sign-up.
- **A missing photo file** shows your initials instead of a broken image.
- **Contrast.** Amber, blue, green and red text, such as the Pinned label, the top leaderboard ranks and membership status, now meets 4.5:1 in light and dark mode.

## For developers

New filters: `buddynext_onboarding_profile_fields`, `buddynext_avatar_file_exists`, `buddynext_notification_pref_visible`, `buddynext_public_signup_open`, `buddynext_password_min_strength`, `buddynext_password_error`, `buddynext_onboarding_show_prompt`, `buddynext_sub_spaces_enabled`, `buddynext_privacy_rows` and, in Pro, `buddynext_pro_billing_details_applies`. New route: `POST /spaces/{id}/auto-join/apply`. New command: `wp buddynext auto-join-apply`.
