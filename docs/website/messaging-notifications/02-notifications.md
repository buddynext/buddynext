# Notifications

Notifications are the in-app activity feed that tells a member when someone interacts with them or with content they care about: new followers, connection requests, reactions, comments, mentions, space activity, and more. They appear behind the bell icon in the header and on the full Notifications page, with a live unread count.

![BuddyNext notifications page - grouped, filterable list of follows, connections, reactions, comments, mentions and space activity, each row with the actor and a dismiss control.](../images/notifications.webp)

## Why use it

A community only grows when people come back, and people come back when something is waiting for them. A follow, a comment, a mention, an approved space request - each of these is a reason to return, but only if the member finds out about it. Notifications close that loop. The moment someone acts, the recipient sees a count on the bell and can jump straight to what happened.

For the member, notifications are the pulse of their presence in the community: who noticed their post, who wants to connect, what is happening in their spaces. For the owner, timely notifications are the single biggest driver of re-engagement - they turn a one-time visitor into a returning member without any extra effort on the owner's part. The system is on by default for every sensible event, so a member is kept in the loop from day one, and they stay in control of what reaches them (see Notification Preferences).

## How it works (for members)

### What gets a member notified

BuddyNext creates a notification when another member does something that involves you. The current events are:

| Event | When it fires |
|---|---|
| New follower | Someone starts following you |
| Follow request | Someone requests to follow your private account. Opening it takes you to your own Followers tab, where you accept or decline. |
| Connection request | Someone sends you a connection request |
| Connection accepted | Someone accepts your connection request |
| Reaction on your post | Someone reacts to a post you authored |
| Reaction on your comment | Someone reacts to a comment you authored |
| Comment on your post | Someone comments on a post you authored |
| Reply to your comment | Someone replies to one of your comments |
| Share of your post | Someone shares a post you authored |
| Comment on your media | Someone comments on a photo or video you posted |
| Mention | Someone mentions you in a post or comment |
| New member in your space | Someone joins a space you own |
| Space join request | Someone asks to join a space you moderate |
| Space request approved | Your request to join a space is approved |
| Space request declined | Your request to join a space is declined |
| Space invite | You are invited to join a space |
| New post in your space | Someone posts in a space you belong to |
| Space role change | Your role in a space changes |
| Direct message | Someone sends you a direct message |
| Moderation events | Warnings, strikes, suspension or reinstatement, post approved or not approved, and updates on appeals or reports you submitted |
| Growth events | Badges earned, level-ups, onboarding reminders, and daily or weekly digests |

A member never gets notified about their own actions, and notifications are suppressed between members who have blocked each other. Muting or restricting a member silences the notifications you would have received from them, one direction only.

> **Note:** Some events depend on the feature being active. Direct-message notifications only appear when messaging is enabled on the site, and discussion-reply, media, badge, and level-up notifications require the matching companion plugin.

### Viewing notifications

The bell icon sits in the site header. When you have new notifications, a small badge shows the count (it caps at "99+"). On a computer or tablet, clicking the bell opens a preview of your latest eight notifications right under it, with **Mark all as read** and **See all notifications**; opening it clears the badge without marking anything read, the same as opening the page. Escape or a click elsewhere closes it. On a phone, the bell goes straight to the full Notifications page, which lists everything addressed to you, newest first, grouped into Today, Yesterday, and Older. Each row shows who acted, what they did, and a relative time, and links to the post, profile, or space it refers to.


### Marking as read and mark-all-read

- Clicking a notification row marks that single notification as read and takes you to the related content.
- The page has a mark-all-read action that clears every unread notification at once.

The unread count and the bell badge update immediately, without a page reload.

### Deleting a notification

Each row has a dismiss action that removes that notification permanently. Dismissing is different from marking read: a read notification stays in your list, a dismissed one is gone.

Since 1.2.5 you can also select several notifications and delete them together, instead of dismissing them one at a time. The bell count follows what you delete.

### Filtering

The Notifications page has filter tabs: **All**, **Unread**, **Mentions**, **Comments**, **Reactions**, **Spaces**, **Follows** and **Messages** (the Messages tab is left out while messages are switched off), plus **Jobs** and **Achievements** while WP Career Board and WB Gamification are active. On a wide screen every tab stays visible; on a phone the row scrolls sideways. Switching tabs updates the list in place, without reloading the page.

### Grouped notifications

When the same kind of event happens repeatedly on the same object, BuddyNext merges them into one row instead of flooding your list. If ten people react to the same post, you see a single "reactions on your post" notification with a count, not ten separate entries. Merging applies to unread notifications within a 24-hour window; after that, or once you have read the row, a new event starts a fresh entry. This keeps a busy post from burying everything else.

### Near-real-time updates

You do not need to refresh the page to see new activity. The bell badge checks for new notifications in the background and keeps itself current - roughly every 30 seconds while you are idle, and every 5 seconds for the first minute after you take an action, so a reply or new arrival shows up almost at once. An optional sound can play when a new notification arrives (off by default; see Notification Preferences).

## Setting it up (for owners)

Notifications are on out of the box - there is nothing a member must enable to start receiving them. As the owner, what you control is the default state for the most common notification types, so new members start with sensible settings they can later adjust. Those defaults live under **BuddyNext > Notifications > Notifications** and are covered in Notification Preferences.

The bell ships as part of the user menu, which you place in your header with the `[buddynext_user_menu]` shortcut (BuddyNext-aware themes already include it). It shows the bell icon with the live unread badge for the logged-in member and links to the full Notifications page. Logged-out visitors see nothing. The standalone Notification Bell block is no longer offered in the block inserter.

## Good to know

- An empty Notifications page is normal for a brand-new member. The list fills as other members interact with them.
- Marking read and dismissing are independent: read keeps the row, dismiss removes it.
- The bell badge counts unread notifications only; reading or dismissing them brings the count down.
- Grouped rows count as one notification toward the unread badge, no matter how many events they represent.
- Notifications between blocked members are never created, so neither side can use them to reach the other, and older ones disappear once a block is in place. The same goes for a hidden member (a suspension that hides their posts, or a shadow ban): their actions notify nobody. Moderation notices, such as a warning or a suspension, always arrive. Comment and reaction totals on a post still count every stored comment and reaction.
- **Declining a connection request is silent.** A member is told when their request is accepted, and told nothing when it is not. There is no "your request was declined" notification, by design: turning someone down should not cost them a notification, and it should not put the person who declined on the spot. The request simply goes away.
- **Notifications from a companion plugin are display-only.** Badges and level-ups (from WB Gamification), reactions on media (from MediaVerse), and forum replies, mentions, and accepted answers (from Jetonomy) all show up in your notification center so everything lands in one place - but BuddyNext does not email you about them, immediately or in a digest. The partner plugin that generated the event owns its own email, and mirroring it into an email here would mean two emails for the same thing. These types show an on-site toggle in your preferences but no email-frequency selector, because there is no email to schedule. The one exception is a mention in a media comment from MediaVerse: it has an email-frequency selector (Immediate by default).

## Free vs Pro

In-app notifications, the bell, the full Notifications page, grouping, filtering, and automatic background refresh are all part of the free plugin. The free build keeps the bell current by checking for new activity on a short interval, which is enough to feel live for most communities. Pro adds instant web push so a member is alerted even when the tab is not open - see Push Notifications.

## What changed in 1.3.1

- **Counts match the list.** The All and Read totals and the tab numbers leave out notifications that the list hides, such as ones from people you cannot see.
- **No bells for posts that were removed.** An announcement or Space post that was deleted or held for review before its notices went out notifies nobody. Marking all read reports what it cleared.

## What changed in 1.3.0

- **Mark all read** now updates the page in place: the unread marks and the per-row Mark as read buttons go, and the week tile counts everything as read, without a reload.
- On a phone each row is compact: the text, then the time and the buttons on one line.

## Related

- [Notification Preferences](03-notification-preferences.md) - choosing which events notify you and how
- [Push Notifications](../pro/17-push-notifications.md) - the Pro web-push channel beyond the bell
- [Near-Real-Time Updates](../engagement/03-realtime-updates.md) - how the bell count keeps itself current
