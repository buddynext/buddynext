# What BuddyNext Pro Adds

BuddyNext Free is a complete community platform - feed, spaces, profiles, messaging, moderation, and search - and you can run a busy community on it forever. **BuddyNext Pro is the application layer you add on top when the community becomes a product**: when you want to charge for access, reach people at the right moment, keep order at scale, and make the whole thing unmistakably yours.

This page explains what Pro actually does, grouped by what you get out of it, so you can decide what you need before opening the per-feature guides. Upgrading only adds - nothing you already use in Free changes or goes away, and your license key controls updates only, never which features are on.

## 1. Make money from your community

Turn membership into revenue. Pro gives you the whole money journey - plans, checkout, access control, and renewals - built in, gateway-agnostic, with the member managing their own subscription.

- **Membership plans** - create paid plans with a price and a billing period (monthly or yearly), describe the perks, and decide which Pro features and spaces each plan unlocks. [Membership Plans](01-membership-plans.md)
- **Gated spaces** - require an active plan to enter a space; non-subscribers see an invitation to subscribe instead of the feed. [Gated Spaces](02-gated-spaces.md)
- **Content protection (paywalls)** - lock individual posts or content behind a plan, so you can sell a single piece as well as a whole space. [Content Protection](04-content-protection.md)
- **Payments** - take payment through Stripe (hosted checkout and a customer billing portal) or PayPal, redeem gamification points, or record bank transfers yourself, with refunds, free trials, and a status badge that tells you the gateway is live. [Stripe Payments](03-stripe-payments.md), [Payment Gateways](22-payment-gateways.md)
- **Coupons and tax** - run discounts and apply flat tax at checkout. [Coupons and Tax](23-coupons-and-tax.md)
- **Renewal reminders** - email members before a renewal or when a payment fails, so access does not lapse by surprise. [Renewal Reminders](26-renewal-reminders.md)

For the models themselves - subscriptions vs gated spaces vs paywalled content, and which to pick - see [Ways to Make Money](../getting-started/12-ways-to-make-money.md), and to set one up end to end, follow the recipe [Launch a Paid Community](../recipes/01-launch-a-paid-community.md).

## 2. Reach your members at the right moment

Free notifies members inside the community. Pro lets you reach them proactively - by email, by push, and in real time.

- **Broadcast email** - compose one message and send or schedule it to a group. [Broadcast Email](12-broadcast-email.md)
- **Drip sequences** - a series that sends automatically as members reach a stage: welcome a new member, onboard them over their first week, win back a lapsed one. [Drip Sequences](13-drip-sequences.md)
- **Scheduled posts** - members queue posts ahead so the community never looks empty on a quiet day. Scheduling is part of free BuddyNext; Pro adds the admin queue and the plan perk. [Scheduled Posts](05-scheduled-posts.md)
- **Email me a login link** - members sign in with a one-time link sent to their email; off until you turn it on. [Email Me a Login Link](29-email-login-link.md)
- **Space chat** - a live chat for the members of a Space, switched on by its owner. [Space Chat](30-space-chat.md)
- **Push notifications** - browser and mobile push so members come back without email. [Push Notifications](17-push-notifications.md)
- **Real-time updates** - the feed, notifications, and messages update live over WebSocket, no refresh. [Real-time](18-realtime-websocket.md), [Server Deployment](25-realtime-server-deployment.md)

## 3. Keep order at scale

The free report-and-review queue is enough for a small community. Pro adds the tools that keep a large one manageable.

- **Auto-moderation** - rules that flag or hold content matching patterns you choose, before a human sees it. [Auto-Moderation](14-auto-moderation.md)
- **AI settings** - one Settings > AI screen for your provider, Help me write, suggested replies, AI search, AI moderation, daily limits and the smart feed. [AI Settings](15-ai-feed-and-moderation.md)
- **Bulk moderation** - action many items at once when a spam wave hits. [Bulk Moderation](16-bulk-moderation.md)
- **Analytics** - deeper insight into activity, growth, and engagement than the free at-a-glance numbers. [Analytics](11-analytics.md)

## 4. Make it unmistakably yours

Free lets you set colours and a logo. Pro lets you brand the whole thing and shape how members express themselves.

- **White-label** - replace the BuddyNext name and logo on admin screens and in every BuddyNext email. [White-label](20-white-label.md)
- **Space branding** - give flagship or client spaces their own header and identity. [Space Branding](21-space-branding.md)
- **Custom reactions** - add your own emoji reactions alongside the six built-in ones, up to 20 in total. [Custom Reactions](07-custom-reactions.md)
- **Member labels** - assign titles or badges (Founder, Expert, Verified) that appear next to a member's name. [Member Labels](08-member-labels.md)
- **Advanced profile fields** - richer field types beyond the free set - a map location, an advanced multi-select, an advanced number with units. [Advanced Profile Fields](09-advanced-profile-fields.md)
- **Conditional logic for profile fields** - show a field only when a member picks a certain answer, on the profile and at registration. [Conditional Logic for Profile Fields](27-conditional-profile-fields.md)
- **Advanced search and multi-pin** - stronger member search, and pinning more than one post. [Advanced Search](10-advanced-search.md), [Multi-Pin Posts](06-multi-pin-posts.md)

## 5. Connect the wider business suite

Pro is also the bridge to the rest of the Wbcom suite, so a course, an event, a job board, or a listing directory becomes part of the same community rather than a separate silo. [Suite Portfolio](24-suite-portfolio.md), [Suite Notification Aggregation](28-suite-notifications.md).

## One switch per capability

Each Pro capability that has its own admin screen has one on/off switch in the Features catalogue (BuddyNext > Settings > Features). Turning one off hides its admin screen and stops its feature; nothing else changes. The old per-feature options were folded into these switches, and member push preferences now follow the Push switch. Gated spaces, content protection, and the other membership features sit under the one **Memberships & monetization** switch. Scheduled posts is a free feature that uses the same catalogue.

| Switch | Default |
|---|---|
| Memberships & monetization | Off |
| White-label branding | On |
| Member labels | On |
| Email broadcasts | On |
| Drip sequences | On |
| Moderation rules | On |
| Bulk moderation | On |
| Custom reactions | On |
| Analytics | On |
| Scheduled posts (free) | On |
| Realtime | Off, needs a realtime server |
| Push notifications | Off, needs an FCM project (member push preferences are part of this switch) |
| AI suite | Off, needs WordPress 7.0 and an AI provider connected in Settings > Connectors (semantic search also needs the OpenAI connector) |
| AI moderation | Off, needs WordPress 7.0 and an AI provider connected in Settings > Connectors |

Push notifications, Realtime and the AI suite each have a settings screen that exists only while the feature is on. Once you turn one on and save, its row in the Features catalogue shows **Open its settings**, which opens that screen inside the BuddyNext admin. The older standalone addresses for Realtime, AI Feed, Payments and White-label also forward into the BuddyNext admin, so old bookmarks still work.

## Your license

Open **Settings > License** to activate your Pro key, see its status, and deactivate it. The tab shows the masked key and when it expires. When a key has lapsed, the tab shows the status (Expired, Disabled, Not active on this site, or No activations left), the date it ended and a **Renew license** link. Pro keeps working, and only automatic updates pause until you renew. If **Deactivate license** cannot reach the license server, the tab says so and keeps the key, instead of reporting success. If the server does not confirm the deactivation, the key is removed from this site and a warning tells you to check your account in case an activation is still in use. Pro asks the same update server as BuddyNext Free for licence checks and updates.

If you deactivate BuddyNext Pro while BuddyNext stays active, Pro's own background jobs (analytics retention, membership reconcile and AI moderation checks) are removed so they do not fail without it.

Deleting BuddyNext Pro from the Plugins screen keeps your brand settings, feature flags and Pro data, so a reinstall restores the site as it was. They are removed only when **Delete all BuddyNext data when the plugin is uninstalled** is on (BuddyNext's **Data on uninstall** setting, on its Tools screen). Pro follows the same choice as BuddyNext.

## Keep BuddyNext and Pro on matching versions

BuddyNext Pro needs a BuddyNext (Free) at least as new as itself. If BuddyNext is older, Pro stands down instead of breaking the site: Pro features pause, and administrators who can update plugins see "BuddyNext Pro needs a newer build of BuddyNext than the one installed. Update BuddyNext and Pro features will return." with the installed and needed versions. Update BuddyNext and Pro comes back on its own. Install both updates together.

## What stays the same

Everything in Free keeps working exactly as before. Pro adds features on top and never removes one you already use. Members do not lose access to anything, and your license key is only ever used to keep you on the latest version - it does not switch features on or off.

## Where to go next

- **Deciding what to charge?** [Ways to Make Money](../getting-started/12-ways-to-make-money.md)
- **Deciding what to build?** [What You Can Build](../getting-started/11-what-you-can-build.md)
- **The complete feature list, free and pro** - [Feature Directory](../getting-started/10-feature-directory.md)

## Related

- [Start Here](../getting-started/00-start-here.md) - the whole-product map
- [Launch a Paid Community](../recipes/01-launch-a-paid-community.md) - the setup recipe for the money features
