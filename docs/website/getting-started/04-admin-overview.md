# Admin Overview

The BuddyNext admin hub is the single place you manage your whole community from. Instead of scattering settings across dozens of unrelated screens, BuddyNext groups every control into labeled sections that follow how you actually run a community: set it up, manage your platform, look after members and spaces, drive engagement, handle notifications, and moderate. This page is your map - find any setting by the job it does.

![The Insights screen with member, post, space and engagement counts and a new-members chart](../images/admin-insights.webp)

![The Settings → General tab - community name, identity and baseline options](../images/admin-general.webp)

![The Settings → Navigation tab for the front-end community menu](../images/admin-navigation.webp)

## What it is

Every BuddyNext screen lives under one top-level **BuddyNext** menu in wp-admin, organized into groups along a bar at the top: Home, People, Community, Moderation, Messaging, Monetization, Connect and Settings. Each group holds a small, focused set of tabs. The goal is that a new owner can guess where a setting is from its job, and find it on the first try.

## Why it is organized this way

A community platform has a lot of settings. Listing them flat would be unusable. Grouping them by purpose means you spend less time hunting: branding and pages sit under Settings, anything about people sits under People, spaces and the feed sit under Community, and so on. Pro features slot into the same sections rather than into a separate menu, so the structure stays the same as your community grows.


## Navigation map

Tabs marked **(Pro)** require BuddyNext Pro. Everything else is in the free plugin.

| Group | Tabs | What you configure |
|-------|------|--------------------|
| **Home** | Home | Find your way around a new install and work through setup. |
| **People** | Members directory; Labels **(Pro)**; Registration & Login; Roles & Capabilities; Privacy & Data | Manage the member directory (with its Pending, Profile Fields, Avatar & cover, Member Types and Invites sub-tabs), apply member labels, set how people register, sign in and verify, define roles and capabilities, and set privacy defaults and personal-data tools. |
| **Community** | Spaces directory; Space settings; Activity; Insights; Announcements; Social; Reactions **(Pro)** | Manage the spaces directory (with its Categories sub-tab) and set how new spaces start (who can create them is under People > Roles & Capabilities), manage posts, view engagement insights, post site-wide announcements, set activity feed defaults and connection behavior, and (Pro) choose a custom set of reactions. |
| **Moderation** | Pending; Reports; Suspensions; Appeals; Moderation Log; Controls; Rules **(Pro)**; Bulk Moderation **(Pro)** | Review pending content, work the report queue, manage suspensions, handle member appeals, read the log of who moderated what, and set moderation policy. Pro adds automatic rules, AI-assisted moderation and bulk actions. |
| **Messaging** | Notifications; Email; Email Templates; Email Log; Push **(Pro)**; Push prefs **(Pro)**; Broadcasts **(Pro)**; Drip Sequences **(Pro)**; Scheduled Posts **(Pro)** | Set notification defaults and channels, configure the sending email identity, edit the email templates members receive, review a log of every message sent, and (Pro) configure push delivery, send broadcast emails, build drip sequences, schedule posts and set up AI feed ranking. |
| **Monetization (Pro)** | Plans; Subscriptions; Payment Gateways; Coupons; Paywall | Define paid membership plans, manage subscriptions, issue discount coupons, configure the paywall prompt, and connect payment gateways (Stripe, PayPal, points). |
| **Connect** | Integration Settings; Add-ons; Webhooks; Realtime **(Pro)** | Control how each companion plugin surfaces inside BuddyNext, install and connect companion plugins, send outbound webhooks to other systems, and (Pro) configure real-time updates. |
| **Settings** | General; Appearance; Navigation; Pages & URLs; White-label **(Pro)**; AI **(Pro)**; Features; Tools; Plugin isolation; License **(Pro)** | Community name and identity, theme appearance and brand color, the front-end navigation menu, the URL for each community hub, the on/off switch for every feature, maintenance tools, which other plugins load on community pages, and your Pro license key so the plugin receives automatic updates. |

> **Note:** Items marked (Pro) appear only when BuddyNext Pro is active. With the free plugin alone you see Home, People, Community, Moderation, Messaging, Connect and Settings, with the Pro-only tabs inside them hidden. A group opens on its first tab, and the other tabs of the group sit in a row beneath the group bar. Free also shows an **Upgrade** link with a **Free vs Pro** comparison, which is an upsell rather than a place to configure anything.

> **Tip:** Every text area in BuddyNext's admin screens has a resize handle at its bottom corner. Drag it to make a long field, such as a notice or an email footer, taller while you edit.

## Turning features on and off: Settings > Features

Every capability has exactly one on/off switch, and it lives in **BuddyNext > Settings > Features**. There is no second switch hidden in a settings tab.

| Kind | What it means | Examples |
|------|---------------|----------|
| Core | Always on, shown locked. | Activity feed, Member profiles, Spaces, Follows, connections, blocks, Notifications, Login + registration, Search index, Moderation |
| On by default | You can switch it off. | Hashtags, Reactions, Comments, Sidebar widgets, Member onboarding flow, Email verification, Site announcements, Saved posts, Polls, Re-shares, Installable app (PWA), Scheduled posts |
| Off by default | You switch it on when you need it. | Outbound webhooks (Free); Realtime, Push notifications, AI suite and AI moderation (Pro) |

Two entries behave differently. **Direct messages** shows the state of the switch in MediaVerse (Settings, Messages) and links you there, because MediaVerse runs messaging. **Scheduled posts** is a Free entry: switching it off hides the schedule button in the composer, while posts already scheduled still publish. With BuddyNext Pro active, the Pro capabilities (such as White-label branding, Member labels, Email broadcasts, Drip sequences, Moderation rules, Bulk moderation, Custom reactions and Analytics) appear in the same list.

## Refined in 1.0.4

The admin had a full quality pass in 1.0.4, so screenshots from earlier versions may look slightly different:

- Every settings screen uses the same full-width card style, with inputs capped at a comfortable reading width.
- The left navigation shows real hierarchy - section labels with their screens nested beneath - and keeps its sidebar layout on iPad.
- Logo and image fields open the WordPress media library with a preview and a Remove button.
- **License** moved out of Monetization and onto its own tab, so activating updates no longer means hunting through the billing screens. As of 1.1.5 it sits under **Get Started**.

![The License screen, now one click from the admin menu](../images/admin-license.webp)

## Admin screens in 1.2.8

- **The menu folds on phones.** Below 783px wide, the BuddyNext admin menu folds behind one button that names where you are, such as "People > Pending". Tap it to see the full menu. Tablets and desktop keep the side menu.
- **The setup reminder can be hidden.** "BuddyNext setup is not complete" shows only on the Dashboard and BuddyNext screens, not on other plugins' screens. Use **Hide this message** to hide it for your own account.
- **A greyed-out setting keeps its value.** When a control is greyed out because something it depends on is off, saving the screen leaves its stored value alone. For example, saving with Reactions off no longer resets your chosen reactions.
- **Features rows link to their settings.** On **Settings > Features**, a feature that has its own settings screen, such as Push, Realtime or the AI features, shows **Open its settings** while it is on. The link opens the screen inside the BuddyNext admin.
- **Integration Settings shows the next step.** Each companion that is not yet connected shows its real next action: **Activate**, **Install** on its card, or **Needs BuddyNext Pro**. A companion that needs Pro also carries a **Connects with BuddyNext Pro** badge on its Add-ons card, with one button to activate or get Pro. A box is named as active only when its companion plugin is active.
- **Failed installs say why.** If a companion install fails on **Connect > Add-ons**, the error shows under the button on that card.
- **Bulk Delete asks first.** Bulk **Delete** on Spaces and Members asks you to confirm and names how many items it will remove. Afterwards the result says what really happened, including any that failed and the limit on featured spaces.

![A Settings > Features row that is on, with its Open its settings link](../images/admin-features-open-settings.webp)

## Dark mode follows your theme (1.0.7)

The Appearance tab controls your community's brand color, and dark mode rides along with it automatically. BuddyNext does not have its own light/dark switch - it follows the toggle your theme already provides. If your site runs BuddyX or Reign, switching that theme's light/dark toggle switches BuddyNext with it, with no extra setup.

1.0.7 extends dark mode to reach the corners it used to miss: native form controls (inputs, dropdowns, checkboxes), skill chips on profiles, and leaderboard badges all now follow the theme instead of staying light in a dark layout.

## Shaping the menus: Settings > Navigation

**Settings > Navigation** is where you shape every menu BuddyNext puts on the front end. It covers five surfaces, and each one works the same way:

| Surface | What it is |
|---------|------------|
| Main Navigation | The community nav bar. |
| Profile Tabs | Every tab on a member's profile, including tabs added by integrations (Portfolio, Discussions and others). Sub-tabs such as Followers are listed under their parent. |
| Space Tabs | Every tab on a space page, including tabs added by integrations (Discussions, Listings and others). |
| Mobile Bottom Nav | The bar pinned to the bottom of the screen on phones. |
| Account Dropdown | The menu behind the avatar in the header. |

For each item on a surface you can:

- **Hide or show it** with the toggle on its row.
- **Rename it** - type the label your community actually uses.
- **Reorder it** by dragging its handle.
- **Choose who sees it** - all members, logged-in only, admins only, or anyone holding a capability you name.

Profile and space tabs are listed in the order members see them. The badge on each row says where the tab comes from: **Core** for BuddyNext's own tabs, or the integration's name (Jetonomy, Media, WB Listora and so on). Some tabs only appear for some members, such as Scheduled, which a member sees on their own profile. They are still listed, because the setting applies to every member.

If an integration's **Navigation** switch is off in **Settings > Integration Settings**, its tab is not shown on the site whatever its row here says. The row is greyed out with an **Off in Integration Settings** badge and a link to turn it back on.

Custom links can be added to the Main Navigation. The other four surfaces list the items that exist; they are extended in code rather than from this screen.

![Settings > Navigation Profile Tabs, listing integration tabs with their source badges in site order](../images/admin-navigation-profile-tabs.webp)

### The Account Dropdown (1.0.8)

The header avatar menu is new to this screen in 1.0.8. Previously it was the one navigation surface with no admin control at all - hiding Saved, renaming a link, or reordering the menu meant writing code. It is now a scope like any other, so it hides, renames, reorders, and gates by capability from the same panel as everything else.

Links that companion plugins add to the menu (for example Courses, when Learnomy is connected) appear in the manager on their own, so you can hide or rename those too.

> **Note:** **Log Out** is marked *Fixed* and is always shown. An owner who could hide it would strand every member on the site with no way to sign out, so it does not carry a hide toggle.

### Reordering the mobile bottom bar (1.0.8)

The Mobile Bottom Nav is the five-slot bar members see on a phone. Its tabs can now be dragged into the order you want, the same as every other scope - previously it was the only scope whose rows looked reorderable but were not.

Two slots stay pinned and show a fixed handle instead of a draggable one:

- The centre **Create** button, which is only dead-centre while it has the same number of tabs on each side of it.
- **Profile**, the fixed last slot.

Everything else in the bar (Activity, Spaces, Notifications, and any tab a plugin adds) reorders freely around them, and the front-end bar honours the order you save.

### Tab bars and the More menu (1.2.8)

The tab bars on profiles, spaces, space settings, member settings and feed filters no longer scroll sideways. Every tab that fits stays in the bar, and only the tabs that do not fit fold into a **More** menu. The tab a member is on never folds, and a bar with room for every tab shows no More. Tabs added by integrations fold the same way, with nothing to set up.

![A profile tab bar on a phone, with the tabs that do not fit in the open More menu](../images/profile-tabs-more-mobile.webp)

### Mobile menu (1.2.8)

On a phone, the **More** sheet is always there, on any theme. It lists Members, Explore, Messages, Saved and Settings, so they stay reachable even when the bottom bar has no room for them. The sheet is built from the same list as the left rail.

The same bottom bar shows on the pages of every connected plugin: courses, events, listings, jobs, media, blogs, forums and gamification. A page's own action bar, such as the price and **Enroll** button on a course, sits just above it. A full-screen lesson or quiz and your site's front page have no bar. On forum pages Jetonomy's floating Reply button is hidden, because the Reply link on the topic stays, and the bar slides away while a member is typing a reply. Turning off a plugin's navigation integration removes the bar from that plugin's pages.

## Jump to any setting with the command palette

You do not have to remember which section a setting lives in. BuddyNext registers every one of its settings with WordPress core's built-in **Command Palette**.

Press **Cmd + K** (Mac) or **Ctrl + K** (Windows / Linux) anywhere in wp-admin, start typing the name of the setting - for example "brand color", "registration", or "reactions" - and jump straight to it. This is the fastest way to reach a setting when you know what it is called but not where it lives.

> **Note:** The Command Palette is part of WordPress itself, so the keyboard shortcut works on every admin screen, not only inside BuddyNext.

## Where to go next

Each section has its own deep-dive in this documentation:

- New install? Start with the [Admin Setup Wizard](03-admin-setup-wizard.md) - it walks you through the most important Settings, Members, Spaces, and Notifications choices in one flow.
- For who can join and how members are managed, see the [Members documentation](../members/01-member-profiles.md).
- For communities, categories, and membership rules, see the [Spaces documentation](../spaces/01-spaces-overview.md).
- For reactions, notifications, email, and moderation, see the [Activity Feed](../community/01-activity-feed.md), [Notifications](../messaging-notifications/02-notifications.md), and [Moderation Queue](../moderation/02-moderation-queue.md) pages.
- For the Pro groups and tabs (Monetization, Push, Broadcasts, Drip Sequences, Scheduled Posts, Realtime) and the Pro moderation tabs, see the [BuddyNext Pro documentation](../pro/01-membership-plans.md). (Insights is a free feature - see [Community Insights](06-community-insights.md).)

## What changed in 1.3.0

- On every settings tab **Save** stays disabled until a field changes, and the Unsaved changes note appears with the first edit.
- The setup reminder shows on the WordPress dashboard and Settings only. Phone tables keep readable columns and scroll sideways inside their card, with a shadow at the edge that has more.
- Add-ons cards and Profile Fields headers keep their buttons and labels on one line.
- Home, Tools and Add-ons each have one main (filled) button, so the next step on each screen is clear.
- A mistyped address in an email setting (for example the From address or the admin alert email) is refused with a message ("... is not a valid email address, so the setting was not changed.") and the old value is kept. Before, the field was emptied under "Settings saved".
- On a tablet the bulk-action bar no longer covers the table, so **Apply** can be tapped.
