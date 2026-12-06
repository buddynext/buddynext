# The community leaderboard

The leaderboard ranks your community's members by the points they have earned, so the most active people rise to the top. It shows a ranked list of top members with their points and badges, plus the viewer's own rank, level (and how far to the next), and streak.

![The community leaderboard with each member's rank, points and level](../images/leaderboard.webp)

![The BuddyNext admin Engagement Insights tab showing community engagement and rankings](../images/admin-insights.webp)

The leaderboard is part of BuddyNext's gamification, which is provided by the WB Gamification companion plugin. The board reads its rankings from that plugin, so it appears once WB Gamification is installed and members have started earning points. For how points are earned, see Gamification: points, badges, and levels.

## Why use it

A leaderboard turns participation into friendly competition. When members can see where they stand and who is leading, they have a concrete reason to come back and contribute one more post or reaction. It rewards your most engaged people with public recognition, which is one of the strongest reasons regulars stay loyal to a community.

Owners enable the leaderboard when they want to spotlight active members and give newcomers a goal to climb toward. A member who joins, sees the board, and notices they are close to the next level has a clear nudge to participate again.

### Keeping it healthy

A leaderboard can tip from motivating to toxic if it only ever rewards the same few people or pushes members to game the system. A few habits keep it positive:

- Lean on the rolling time windows (see the scoring window below) so newer members can top the weekly or monthly board even if long-time members own the all-time ranking. A fresh window gives everyone a winnable race.
- Tune point values in WB Gamification so quality actions, like completing a profile or earning reactions on good content, are worth more than easy repeat actions. BuddyNext already excludes self-reactions from scoring, so members cannot inflate their rank by reacting to themselves.
- Treat the board as recognition, not the point of the community. It works best as a quiet nudge alongside real conversation, not the headline of every page.

## How it works (for members)

Members do not set anything up. They open the leaderboard and read it.

1. Open the leaderboard from the "View leaderboard" link on a profile, or from a leaderboard menu item if the owner has added one to the site navigation.
2. See the ranked list of top members, each with their points and earned badges.
3. See your own standing at the top of the page: your rank, points, level with how far you are from the next one, and your current streak.
4. Switch the scoring window with the period tabs to rank members by this week, this month, or all time.


### The scoring window

The leaderboard can rank members over three windows, chosen with the period tabs:

| Window | What it ranks |
|---|---|
| This week | Points earned in the current week |
| This month | Points earned in the current month (the default view) |
| All time | Points earned since the member joined |

The board opens on "This month" by default. The window is part of the link, so a member can share a leaderboard view and the recipient sees the same window. The list shows the top members for the selected window, 10, 25, 50 or 100 at a time (the **Show** menu).

### Browsing the whole board

Signed-in members can page through the entire board, not just the top: under the list, **Next** opens the following page and a status line reads "Showing 11 to 20 of 128 · Page 2 of 13". Ranks continue from page to page. **Top** returns to the first page, and the browser's back button steps back. There is no jump-to-page, by design: on a very large community that keeps every page fast. Changing the period or the page size starts again from the top. If you rank below the page you are viewing, your own row stays pinned under the list as **Your position**. On a Space's leaderboard, **Your position** shows only to that Space's members, with their place among the Space's members; anyone else sees no position there. Visitors who are not signed in see the first page only, so member names and points cannot be read out page by page. Paging needs WB Gamification 1.6.5 or newer; on older versions the board shows the top members with no pager.

## Setting it up (for owners)

The leaderboard is part of gamification, so its setup is the gamification setup: install the WB Gamification companion and set the gamification hub page. Full steps are in Gamification: points, badges, and levels, and the install walkthrough is on the Gamification integration page.

| Setting | What it does | Default |
|---|---|---|
| WB Gamification companion | Provides the points, badges, levels, and the leaderboard rankings. The leaderboard cannot show data until this is active. | Not installed |
| Gamification hub page | The page that hosts the leaderboard. BuddyNext links members to it from their profile. | None set until you choose a page |

> **Tip:** You can add the leaderboard to your site navigation as a menu item so members can reach it without opening a profile first. Add it from your site's Menus screen, where BuddyNext offers the leaderboard as a selectable item.

## Good to know

- **Empty state.** Before any member has earned points, the board has nothing to rank and shows an empty result rather than an error. As members start posting and reacting, the rankings fill in.
- **Without the companion.** If WB Gamification is not installed or active, the leaderboard shows a friendly notice instead of rankings and waits quietly until the companion is in place. Nothing breaks.
- **Built for large communities.** The board shows a fixed set of top members and reads each member's details only for those visible rows, so it stays fast whether your community has fifty members or fifty thousand. It does not load every member to render the page.
- **When Jetonomy runs the board.** If WB Gamification hands the leaderboard to Jetonomy, BuddyNext hides its own leaderboard links and forwards its leaderboard address to the Jetonomy one.
- **Space leaderboards.** A space's **Leaderboard** tab shows the same board limited to that space's members, still ranked by site-wide points. It needs WB Gamification 1.6.5 or newer and the Gamification switch on. The Space's subtitle and its settings hint use your site's own name for points (for example "Karma"), not the word "points".
- **Members who hide their level and points.** A member can turn off **Show my level and points** in WB Gamification's **My preferences**. Their points figure is then left off the leaderboard for everyone else, and administrators and moderators still see it. This needs WB Gamification 1.7.0 or newer.
- **Visitors and sidebar widgets.** The **Your Badges** and **Your Streak** widgets appear only for a signed-in member on the site leaderboard. Visitors do not see them, and a Space's leaderboard does not show them.
- **Where the numbers come from.** Rankings, points, levels, streaks, and badges all come from WB Gamification. BuddyNext displays them; it does not keep its own separate score, so the leaderboard always matches what the gamification engine has recorded.

## Free vs Pro

The leaderboard is available in the free plugin and does not require BuddyNext Pro. It needs the WB Gamification companion to supply the rankings, but not a Pro license.

## What changed in 1.3.1

- **Blocked pairs do not see each other.** A member you blocked, or who blocked you, is left off your leaderboard. Ranks stay real, so you may see a gap where a hidden member would be.

## Related

- [Gamification: points, badges, and levels](01-gamification.md) - how the points behind the board are earned
- [WB Gamification](../integrations/04-gamification-addon.md) - the companion plugin that supplies rankings
- [Per-surface sidebar widgets](../community/14-sidebar-widgets.md) - where the leaderboard spotlight appears
