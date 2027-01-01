# Integrations overview

Integrations let your community grow into messaging, forums, gamification, jobs, courses, and listings whenever you are ready - no setup work, no code, nothing to wire together by hand. Each one is optional and stays off until you turn it on, so you add features only as your members need them.

![BuddyNext admin Platform Add-ons tab where owners enable optional companion integrations](../images/admin-integrations.webp)

## Why use it

A community rarely needs everything on day one. Most owners start with the social core - profiles, a feed, spaces, follows - and add capabilities as the community grows. Integrations let you do exactly that: keep BuddyNext lean, then switch on direct messaging when members ask for it, or forums when discussions get long, or points and badges when you want to reward activity.

The point is to extend the community without bloating the core. BuddyNext does not bundle a messaging engine, a forum, or a points system into its own code. Instead it recognizes companion plugins when they are present and hands the relevant work to them. If a companion is not installed, BuddyNext simply does not show that capability: its integration checks for the companion, finds it missing and stands down, so none of the companion's features run and nothing slows the site down.

This matters for two kinds of people:

- For the site owner, it means you choose what your community does and pay (in performance and complexity) only for what you actually use.
- For members, it means each capability behaves like a native part of BuddyNext - messages, forum threads, and badges appear inside the same profiles and feed they already know, not in a separate disconnected plugin.

## What BuddyNext integrates with

BuddyNext keeps a catalog of companion plugins it knows how to work with. Each one adds a specific capability to your community.

| Integration | What it adds | What it unlocks inside BuddyNext |
|---|---|---|
| MediaVerse | Direct messaging, media galleries, and social feeds. | Member-to-member direct messaging inside BuddyNext. |
| Jetonomy | Forum-style threaded discussions and Q&A boards. | Forum activity surfaced in the BuddyNext feed. |
| WB Gamification | Points, badges, levels, and leaderboards. | Badges and a leaderboard on member profiles. |
| WP Career Board | Job listings and applicant management. | Job posts as activity cards in the feed. |
| Learnomy | Courses, lessons, and quizzes - a full LMS for your community. | Completed courses and certificates on member profiles. |
| Eventonomy | Events, RSVPs, and calendars - members create and attend events. | Events as activity cards in the feed, plus attending events on member profiles. |
| WB Listora | Directory listings - members publish and manage their own listings. | Member listings surfaced in the feed and on profiles. |
| WB Member Blog | Front-end publishing - members write and manage WordPress posts without wp-admin. | An Articles tab on member profiles, plus article cards in the feed. |
| ConnectPress | Video meetings and appointments. | A Meetings tab in every space and a Calendar tab on member profiles (Pro). |

Each integration has its own setup page in this section - open the page for the one you want for the full walkthrough of its settings and member experience.

> **Note:** Direct messaging in BuddyNext is provided by MediaVerse. BuddyNext renders the messaging interface, but the underlying engine lives in MediaVerse - so messaging only appears once MediaVerse is installed and active and its Messages switch is on (MediaVerse > Settings > Social > Messages; on by default).

### One rule for every integration

The plugin that owns the data owns its rules, wording, links and emails. BuddyNext displays what that plugin gives it and calls it when a member acts. Two things follow:

- **One bell.** Notifications from Jetonomy, WP Career Board, Learnomy, Eventonomy, WB Listora, WB Gamification and MediaVerse arrive in the BuddyNext bell in the partner's own words. Each plugin's notification types get their own switches in members' notification settings (grouped as Forums, Jobs, Courses, Events, Listings, Achievements and Media). While BuddyNext is active, MediaVerse sends no activity emails of its own. Reactions are bell-only, with no reaction emails or digest.
- **Switching an integration's navigation off does not silence its notifications.** The **Navigation** switch (see Integration Settings below) only hides the tab. Bell notifications follow whether the companion plugin is active, plus each member's own notification settings and blocks.

## How it works (for owners)

Every integration is a bridge: BuddyNext checks whether the companion plugin is present and, if it is, connects the two. You never edit code or wire hooks yourself.

### Find the integrations screen

Open BuddyNext and go to **Connect > Add-ons**. Each companion shows as a card with its name, a one-line description of what it adds, and its current state:

- Connected - the companion is installed and running, and the integration is live. Companions that connect through BuddyNext Pro (WP Career Board, WB Listora, Learnomy, Eventonomy) show **Installed** until BuddyNext Pro is active, then **Connected**.
- Installed, activate - the companion is installed but not activated. Select **Activate** to turn the integration on.
- Not installed - the companion is not on your site yet. Select **Install free** to add it in one click.

Every card also has a **Learn more** link to the product page. Below the cards, the screen lists recommended themes (BuddyX, BuddyX Pro and Reign).


### Install a companion in one click

When a companion is not installed, its card offers a one-click **Install free** button. BuddyNext downloads the free version of that plugin directly from wbcomdesigns.com, installs it, and activates it for you. There is no manual upload, no plugin search, and no license key to paste for the free plan - the download is handled for you.

After install, BuddyNext sends you to the right place to finish setup. For most companions that is the Plugins screen; for companions that have their own setup wizard (such as WP Career Board) you land on that companion's settings page so you can configure it straight away.

> **Tip:** One-click install needs the same permission WordPress requires for installing any plugin. If you do not see the install button, your account does not have the capability to install plugins on this site.

### Free site tools: Wbcom Assistant and Wbcom Essential

After the companions, the Add-ons screen lists two free site tools. The **Wbcom Assistant** sets up your theme and the Wbcom products with sample people and content, then removes it all in one click. **Wbcom Essential** adds blocks and widgets for designing your home page and community pages. Neither is an integration, so they do not appear on Integration Settings.

Each row shows **Install free**, **Activate** or **Installed**. **Install free** downloads the plugin from wbcomdesigns.com, installs it and switches it on. If our store cannot be reached, BuddyNext takes the latest release from the plugin's public GitHub repository instead. A tool that is already installed is only switched on, never downloaded again. Your own content is never changed.

The BuddyNext **Home** offers the same install for the Wbcom Assistant while setup is open: **Install and set up a demo**, then **Set up a demo** once it is on. With the installer on and no demo built yet, Home shows two demos for your site (the BuddyNext demo for your theme, marked Recommended, and the BuddyNext community demo), each with **Set up this demo**, plus **See all demos**.

If the install cannot finish, for example because your host blocks outgoing downloads or does not allow installing plugins from the dashboard, the row or card says why and gives three steps to do it by hand:

1. **Download** the latest release zip from GitHub.
2. **Upload** it at **Plugins > Add New > Upload Plugin** and activate it.
3. **Come back** and select **Check again**. The screen picks up the plugin without a full reload.

### Turn an integration on or off

An integration is only active when its companion plugin is active. There is no separate master switch for an integration on the Features tab: its behaviour is controlled by the switches on **Integration Settings** (below).

- To turn a capability on, install and activate its companion.
- To turn it off completely, deactivate the companion. BuddyNext stops showing it and the capability disappears cleanly - your members and feed simply no longer see it.
- To keep the companion but hide parts of it, use the switches on Integration Settings.

Some integrations also have per-space switches that a space owner sets under **Manage space > Integrations** (for example Discussions, Media tab, Files tab, Leaderboard tab, Events tab, Listings tab, Articles tab or Share activity to the main feed). The Media, Files, Leaderboard, Events and Listings tabs are on in every space while their plugin is active, and a space owner can switch any of them off; a discussion is created when the space owner turns on Discussions. Those are covered on the integration's own page.

### Choose where each integration appears (Integration Settings)

Enabling an integration decides *that* it runs; **Integration Settings** (under **Connect**, next to Add-ons) decides *where members see it*. Each connected integration is a card showing its name, installed version and a status (**Connected**, **Hidden** or **Needs attention**). A master switch shows or hides it everywhere. Expand a card for separate **Navigation**, **Feed**, **Show in the main feed** and **Search** switches (only those the integration offers) and its **Tabs inside Navigation**, then select **Save changes**. Use the search box or the All, Needs attention and Hidden from members filters to find one. A card shows **Needs attention** with a note when the partner plugin is older than the integration supports; a note also appears when the partner is newer than the version BuddyNext was last checked against, and the integration keeps working. Settings an integration adds of its own get their own section on the screen. An **Available to connect** list at the bottom shows the next step for each companion that is not connected: **Activate** when it is installed, **Install** (opening its card on the Add-ons screen) when it is not, and **Needs BuddyNext Pro** when it connects only through Pro. Only a companion that is active gets a card, so a card never calls a plugin active when it is off. When WP Career Board, WB Listora, Learnomy or Eventonomy is active without BuddyNext Pro, the screen says what Pro adds and offers one **Activate BuddyNext Pro** (when Pro is installed) or **Get BuddyNext Pro** button.

If a sub-tab needs something the partner cannot provide right now, its switch shows disabled with the reason and the one action that fixes it. Your choice is kept for when the partner can serve it again. For example, Learnomy's **Certifications** sub-tab follows Learnomy's Certificates module: with the module off, the switch shows **Turn on Certificates**.

- **Navigation** - adds (or removes) the integration's tab in member navigation.
- **Feed** - whether that integration's events (new discussions, new listings, new media, and so on) are posted to the community feed. Switching it off stops new posts; the ones already in the feed stay.
- **Show in the main feed** - whether its cards show in Home and Explore. Use it when one plugin's cards crowd out what members write. Switching it off also takes out the older cards; nothing is deleted, and switching it on brings them all back. The choice holds while that plugin is deactivated. The cards still show under their own choice in the **Show** menu, in Spaces and on profiles. The switch names the cards it covers. Photos and documents members post are not partner cards and always stay.
- **Search** - whether members can find that integration's content in community search. Offered by the integrations that have content worth searching (discussions, jobs, listings, events).
- **Option switches** - a few integrations add one more full-width switch under these. WB Member Blog has **Articles in Spaces**, which decides whether articles can be written for and listed in Spaces (see [WB Member Blog](09-member-blog.md)).
- **Navigation sub-tabs** - integrations that add several member tabs (for example WP Career Board's Jobs and Resume, or Learnomy's Learning, Certifications and Teaching) let you switch each sub-tab individually.

In **Settings > Navigation**, the Events and Listings space tabs name their integration (Eventonomy, WB Listora) and show when Integration Settings has them off.

This is the screen to visit when you want a companion's data without its menu clutter - for example, keeping forum posts in the feed while hiding the Discussions tab from navigation. Turning a navigation or feed switch off never deletes anything; it only hides the surface.

> **Note:** **Search** behaves differently from the other two, and the difference matters. Switching it off does not just stop *new* content being indexed - it also removes the content already in the search index. That is the honest behaviour: a search switch that left old results behind would be a switch that does not work. Switch it back on and BuddyNext re-indexes the existing content in the background; new and updated content is indexed as it is saved. Nothing is deleted from the companion plugin itself; only the search index is affected.

![Integration Settings, one row per connected integration with Navigation, Feed and Search switches](../images/admin-integration-display.webp)

## Good to know

- **Partner cards show live facts.** A card from a partner plugin in the feed shows a short facts line and up to two buttons as they are now, not as they were when the card was posted: a discussion's replies, votes, Solved or Closed and up to two tags; a badge's current name and the member's current level; a document's file type and size with a **Download** button; a video or audio clip's length. The first button is the main action. A button that only repeats the card's title link is left out. A card shows one square thumbnail at most, at every screen width, and falls back to text only when its picture fails to load.
- An integration does nothing until its companion is present. BuddyNext loads zero integration code for a companion that is not installed, so unused integrations never affect performance.
- The catalog is extensible. Pro and third-party plugins can add their own entries, so the set of integrations you see can grow beyond the built-in list above.
- Running BuddyPress or BuddyBoss alongside BuddyNext is not supported. Treat them as a migration source only.
- Several Pro capabilities each have one switch in **Settings > Features**. That is separate from the integrations above, which have no Features switch.
- One-click install only ever downloads from wbcomdesigns.com. BuddyNext will not install an arbitrary plugin from an arbitrary source through this screen.
- **Whether the free companion is enough depends on the integration.** For most, installing the free version lights up the community surfacing, and the Pro version of that companion adds more. But WP Career Board, WB Listora, Learnomy and Eventonomy surface into the community through bridges that ship in **BuddyNext Pro** - install the companion on its own and it works as its own plugin, but you will not get the community surfacing described here until BuddyNext Pro is active. Each integration's own page states which applies.
- BuddyNext works fully standalone. If you never install a single companion, the social core - profiles, feed, spaces, follows, connections, notifications - works on its own.

## Outbound webhooks

Beyond these plugin integrations, BuddyNext can also send your community's events to any external system over a webhook - useful for automation tools like Zapier, Make, or n8n, or for syncing members into a CRM. See Outbound Webhooks for how to register an endpoint and subscribe to events.

## Related

- [MediaVerse](02-wpmediaverse.md) - the companion that powers direct messaging and media.
- [Jetonomy](03-jetonomy.md) - forum-style discussion boards for your spaces.
- [Outbound Webhooks](06-outbound-webhooks.md) - send community events to external tools.
- [Activity Feed](../community/01-activity-feed.md) - where most integrations surface their content.
