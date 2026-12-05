# AI Settings

> **PRO** - AI features require BuddyNext Pro. The free plugin keeps a newest-first feed, keyword search and the standard Content Safeguards.

BuddyNext Pro puts every AI control on one screen, **BuddyNext > Settings > AI**. You connect one AI provider, choose which features may use it, and set how much it may be used per day. Nothing is on until you turn it on, and nothing is sent to a provider until you connect one.

![Settings > AI with the AI provider box, the features that use your AI key, the daily limits and the Smart feed](../images/admin-ai-settings.webp)

The screen has three parts, from top to bottom.

## AI provider

The box at the top shows **Connected** or **Not connected**. When it is not connected it says "No AI provider yet. Connect one to use the features below." and offers **Connect a provider**, which opens WordPress's own **Settings > Connectors** page. You add your provider and key there once. BuddyNext never stores an AI key of its own.

When a provider is connected the box shows which one, the model that last answered, and the last failure in the provider's own words, with how long ago it happened. A failing call is recorded and shown, never silent. **Test connection** (administrators only) sends one short text request and one search request and tells you in plain words which worked. If you fix a key, **Test connection** clears the remembered failure so features work again straight away.

AI needs WordPress 7.0 or newer and a connected provider that can generate text. On older WordPress the features stay off.

## Uses your AI key (costs money)

These features send text to your provider, which bills you directly. BuddyNext adds no charge. Until a provider is connected the rows are locked and members see none of them. All of them also need **AI suite** (and, for moderation, **AI moderation**) switched on in **Settings > Features**; the screen links you there when one is off.

| Feature | What it does | Default |
|---|---|---|
| **Suggested replies** | Under a post, a member can ask for three reply ideas shown as chips. They pick one, edit it and post it like any comment. | Off |
| **Help me write** | In the post box, a member gets starter ideas, or can improve, shorten or make friendlier their own draft. It fills the box, offers Undo and never posts for them. | Off |
| **AI search** | Search results are ranked by meaning as well as keywords. Needs an OpenAI key in **Settings > Connectors**. Signed-out visitors always get normal keyword search. | Off |
| **AI moderation** | Checks new content as it is posted and holds what looks harmful for a moderator. Choose which kinds it reads: **Posts**, **Comments**, **Edits**, **Direct messages**, and how sure it must be before it blocks. | Posts on, the rest off |

AI moderation never sends content that the built-in Content Safeguards already held, or anything from staff. Comments, edits and direct messages are off by default, so a provider never reads a private message unless you turn that on. Identical text from the same member is checked once a day, so a repost makes no second call.

### Review reported content with AI

Directly under the AI moderation rows, this section is a different job from the check above. AI moderation checks new content as it is posted. **Review reported content with AI** works through reports members filed, on a schedule. It needs **AI moderation** switched on in **Settings > Features** and a connected provider.

| Control | What it does | Default |
|---|---|---|
| **Let AI review the report queue** | On a schedule, AI reviews open reports in one batch. | Off |
| **How often** | Once a day, twice a day or every hour (the last costs more). Shows when the next review runs. | Once a day |
| **Auto-remove at or above** | When AI is at least this sure and the tone is not safe, it removes the content and resolves the report. Keep it high. | 0.90 |
| **Flag for a human at or above** | Reports scoring between this and the auto-remove value go to a person to review. Below it, the report is dismissed as likely unfounded. | 0.70 |
| **Max reports per run** | Caps how many reports each run reviews; the rest wait for the next run. | 200 |
| **Also monitor all new posts** | Each run also scans new member posts and files spam, abusive, toxic or self-harm content into the queue. | Off |
| **Run AI review now** | Reviews the current backlog at once, up to the cap. Available when the review is on and a provider is connected. Save your changes first. | |

The review counts as background work: it stops for the day when the background half of the site limit is spent, and the reports it did not reach stay pending for you. If the provider is down, reports it cannot judge go to a person instead of being removed or dismissed. The Moderation screen carries one line pointing here: "AI review of reports is under Settings > AI".

### Daily limits and usage

Two tiles show **requests today, of 1,000** and **requests in the last 30 days**. Below them are the two limits you control.

| Setting | What it does | Default |
|---|---|---|
| **Site daily limit** | The most AI requests the whole site makes in a day. Every request counts, including moderation. Background checks (AI moderation as content is posted, search indexing and the report review) use at most half of it; the rest is kept for members. When the half is spent, those checks fall back to the built-in checks or wait until the next day, and members' own requests carry on up to the limit. An administrator's own clicks still work at the limit. | 1,000 |
| **Daily limit per member** | How many Suggested replies, Help me write and AI search requests each member can make a day. The same number, counted separately, is how many of a member's own posts, comments, edits and direct messages AI moderation checks a day, so posting never uses up their writing help. A member over the limit still gets normal keyword search. WordPress administrators are not limited per member. | 50 |

A request that gives a member nothing usable (an error, an empty answer or an answer the plugin cannot read) is not counted against their daily limit. The site daily limit is given back only when the provider never answered, such as a network error or a timeout; if the provider did answer, the request was billed, so it stays counted and repeated unusable answers still reach the cap.

When a member reaches their limit the button says so and shows when it resets, in site time. When fewer than six are left, it shows how many remain.

When a member's content reaches that limit for the day, AI moderation stops checking it and their content gets the site's built-in checks only, exactly as during a provider outage: nothing is published unchecked, and no report is filed because of the limit. Other members' content is still checked, so one member posting a lot cannot use up the site limit for everyone.

## No AI key needed

**Smart feed** orders the home feed by what each member reacts to, comments on, follows and bookmarks. It runs on your own site data and sends nothing to a provider, so it works without a connected provider. When off, the feed is newest first. **Signal decay window (days)** sets how fast older interactions count for less; a signal that old counts about 37% of a fresh one. The default is 14.

A brand-new community has little to rank with, so the feed looks close to newest-first until members start interacting.

## What members see

- **Help me write** appears in the post box once you turn it on. See [Help Me Write](15a-help-me-write.md).
- **Suggested replies** appears as a **Suggest replies** button by the comment box. While it loads it shows **Cancel**; on an error it shows **Try again**.
- **Smart feed** changes the order of the home feed without any visible control.

## What is sent to your provider

| Feature | What is sent |
|---|---|
| Suggested replies | The post, the comment being answered, and the latest comments the member can read. Replies the member cannot see are never included. |
| Help me write | The first 2,000 characters of the draft and the name of an open Space. |
| AI moderation | The text of new content, up to the first 2,000 characters, plus any link in it. |
| AI search | The search words, and the text of public and members-only posts. Only-me, followers-only and connections-only posts, drafts, and posts in private Spaces are never sent. |

A paragraph naming these features is added to **Settings > Privacy > Policy Guide** for your privacy policy.

## Good to know

- **A provider outage never blocks a post.** If the provider is unreachable, suggestions hide and moderation lets content through; the built-in safeguards and your Auto-Moderation rules still apply.
- **AI assists, it does not replace, your moderators.** Treat it as a first filter alongside your appeals process and community guidelines.
- **Upgrading from an earlier 1.3 release:** AI moderation no longer reads comments, edits or direct messages unless you turn them on under **Settings > AI**. Posts are still checked.
- **Plan perk.** If Memberships are on, the **AI features** perk on a plan covers all four member features: Smart feed, AI search, Suggested replies and Help me write. A member whose plan lacks it simply does not see the Suggest replies button or the Help me write tool, with no upgrade message, and the AI requests behind them are refused. With Memberships off everyone has them. When you update from an earlier 1.3 release on a site that had Suggested replies on and Memberships on, every existing plan is given the perk so no member loses anything; you can take it off a plan later. See [Membership Plans](01-membership-plans.md).

## Related

- [Help Me Write](15a-help-me-write.md) - the post-box writing helper.
- [Auto-Moderation Rules](14-auto-moderation.md) - fixed rules that need no AI.
- [Bulk Moderation](16-bulk-moderation.md) - act on many reports at once.
- [Activity Feed](../community/01-activity-feed.md) - the feed Smart feed re-orders.
- [Advanced Search](10-advanced-search.md) - the everyday search filters.
