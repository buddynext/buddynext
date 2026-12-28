# Moderation Queue

The moderation queue is where moderators review reported content and act on it: dismiss a report, escalate it, resolve it, or take action on the content or the member. It lives in the **Community Admin** panel, under **Moderation > Reports**.

![The Community Admin moderation queue, with a report row's More menu open](../images/moderation-queue.webp)

## Why use it

A community's reports are only useful if someone can act on them quickly and fairly. The queue turns a stream of individual reports into one organized worklist: grouped by item, filterable by type, sortable by how many people reported it.

Reports on the same post are merged into one row, so a moderator acts once per piece of content instead of clicking through five identical reports. Every row carries the reason, the first line of the reported content, and how many members reported it, so a decision is grounded in what was actually said rather than guesswork.

## Who can open it

| Who | Where they moderate |
|---|---|
| Site administrators and community moderators | **Community Admin > Moderation** - every report in the community. |
| Space owners and space moderators | Their space's own **Moderation** tab - reports on that space's content only. See [Space Roles and Moderators](../spaces/05-roles-and-moderators.md). |
| Site administrators only | **BuddyNext > Moderation** in wp-admin - the same reports as a full table (see below). |

Members without moderation permission cannot open the Community Admin panel.

## Reading the queue

Each row is one reported item, with all of its reports merged:

- **Reason** - the reason given, with a coloured dot for how urgent the item is (more reporters, stronger colour).
- **What was reported** - the first line of the post or comment (a shared discussion, event or listing shows its title), the title of a photo or video, or the member's or space's name.
- **Reporters and age** - how many members reported it, and when.

On a reported **profile**, the More menu's member actions read Warn member, Strike member and Suspend member, and act on the reported member.

The list shows 20 items per page, with Previous and Next links underneath. A space's own **Moderation** tab pages the same way for reports, join requests and the log, so nothing past the first 20 is out of reach, and its counters count down from the true total as you work.

### Filtering and sorting

Above the list:

- **Type** - All types, Posts, Comments, Members or Spaces, plus Messages and Media when MediaVerse is active.
- **Sort** - Newest first, or Most reported (the items with the most reporters first).

Choose a type and sort, then select **Filter**. Paging keeps your choice.

> **Note:** Reported photos and videos appear here and in the media plugin's own review queue, under **MediaVerse > Moderation** in the WordPress admin. Closing a report in one closes it in the other, so your moderators can work from either.

## Acting on a report

Two actions sit on every row:

- **Dismiss** - closes the report with no action. Use it when the content is fine and the report does not hold up.
- **Remove** - takes the reported post, comment, or message down and closes the report.

Everything else is in the row's **More** menu:

- **View reported member**, **View reported post**, **View reported comment**, **View reported media** or **View reported space** - the link names what was reported. It opens the post, comment (on its post), photo or video, profile, or space in a new tab. A site moderator can open a reported post or photo even when its audience would not include them, only to read it, and only while someone else's report on it is open. Not offered for direct messages, and not offered once the item has been deleted.
- **Resolve** - closes the report as handled.
- **Escalate** - flags the report for a more senior decision. The row stays in the queue.
- **Content warning** (posts only) - blurs the post behind a label instead of removing it. See Content Warnings.
- **Warn author** - sends the author a warning without a penalty.
- **Strike author** - records a moderation strike against the author.
- **Reverse last strike** - undoes the author's most recent strike. Shown only while the author has an active strike, and only to moderators who may issue strikes.
- **Suspend author** (or **Suspend member** on a profile report) - opens a dialog for the reason the member will see, a note, the length, and whether to hide their posts, then suspends the account. An author who is already suspended shows **Unsuspend author** (or **Unsuspend member**) instead, which lifts the suspension after you confirm. If the suspension was issued by someone above you, you see an "Already suspended" badge, because only they can lift it.

Warning, striking, and suspending act on the person rather than the single item. For how strikes, suspensions, warnings, and appeals work, see Moderating a Member.

On a phone, each row stacks: the report on top, the actions underneath.

Above the list, Community Admin Moderation has tabs for **Reports**, **Appeals** (Approve & lift suspension, or Deny), **Pending joins**, **Recent signups** and **Recent actions**.

### Every action is logged

Every moderation decision - dismiss, remove, warn, strike, reverse, suspend - is written to a permanent moderation log. The log is the audit trail of who did what and when, so a community can answer "why was this removed" and review its moderators' decisions over time.

An appeal decision is logged too: approving or denying an appeal writes **Appeal approved** or **Appeal denied** with the member, the appeal and your note, from wp-admin and the REST API alike, and an approval also logs the lifted suspension.

You can filter the log and export it to CSV. The export treats member names and moderator notes as plain text: a cell that starts with `=`, `+`, `-` or `@` gets a leading single quote, so opening the file in a spreadsheet cannot run it as a formula. The background jobs that maintain moderation report their status - and how long log entries are kept - in the admin hub's tools.

When nothing matches the current filter, the queue says so. An empty queue is the normal, healthy state, not an error.

## The wp-admin mirror (for site administrators)

The same reports also appear in the WordPress admin, under **BuddyNext > Moderation**. It reads and writes the same reports as Community Admin, but it is restricted to whoever can manage the site, and it groups the whole moderation workflow into these tabs:

| Tab | What it shows |
|---|---|
| Controls | The moderation settings: auto-hide, queue alert, strike thresholds and content safeguards. See Content Safeguards. |
| Pending | Posts held for approval before they went live. Empty on almost every site - see Content Safeguards for when this applies. |
| Reports | The same report queue, as a table with type, reason, and sort filters. |
| Suspensions | Every active suspension, with a one-click lift. See Moderating a Member. |
| Appeals | Pending appeals awaiting a decision. See Appeals. |
| Moderation Log | Every moderation action, with filters and an **Export CSV** button. |

With BuddyNext Pro active, **Rules** and **Bulk Moderation** tabs appear here as well.

Site administrators also get a **View all** link from Community Admin to this table. Both surfaces write to the same moderation log.

## Good to know

- **Reports are grouped per item.** Multiple reports on the same post are merged into one row, with the reasons combined and the reporter count shown.
- **Privacy on direct messages.** The queue shows the words of the reported message, also after its sender edited or deleted it, and nothing else from that conversation. A message its sender unsent within 15 minutes keeps no text, and the queue says so. There is no link into the private conversation. A reported Space chat message reaches that Space's moderators too.
- **Reports made in MediaVerse.** A photo, message or member reported in MediaVerse appears here as well, with what the member wrote. Closing it in one plugin closes it in the other. A member can be reported for different things in the two plugins, so a report made in only one of them stays open there. A report on a photo comment stays in MediaVerse.
- **Concurrency.** The queue is shared. An item another moderator already handled may have changed state by the time you reach it. Reload to see the current list.
- **Community moderators do not need wp-admin.** Everything a moderator does, including paging through the whole queue, happens in Community Admin.

## Free vs Pro

The moderation queue, its filters, the report actions, and the moderation log are all part of BuddyNext free. Pro adds higher-volume tooling for teams that process many reports, including acting on multiple items in one pass. See Bulk Moderation in the Pro documentation.

## Related

- [Reporting Content](01-reporting-content.md) - how items arrive in the queue
- [Moderating a Member](03-user-moderation.md) - what warn, strike, and suspend do
- [Community Roles and Moderators](06-community-roles-and-moderators.md) - who may open the queue
- [Content Warnings](08-content-warnings.md) - a lighter-touch action than removal for a single post
- [Bulk Moderation](../pro/16-bulk-moderation.md) - acting on many queued items at once in Pro
