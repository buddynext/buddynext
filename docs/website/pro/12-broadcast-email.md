# Broadcast Email

Broadcast email is a Pro feature that lets you send a one-off email campaign to your members. You write a campaign once - name, subject, and body - pick which members should receive it, send yourself a test, then dispatch it to everyone in the segment. Members can unsubscribe from your broadcasts at any time and manage their email preferences.

![The Messaging > Broadcasts admin tab where you compose a broadcast email campaign and segment](../images/admin-broadcasts.webp)

## Why use it

In-app notifications only reach members who are already on your site. Broadcast email reaches them in their inbox, where you can announce a launch, share an update, welcome a wave of new joiners, or bring lapsed members back. It is the difference between hoping people notice something on the feed and putting it directly in front of them.

Common reasons owners send a broadcast:

- Announce a new space, feature, or event to the whole community.
- Welcome everyone who joined in the last week.
- Re-engage members who haven't been active recently.
- Send a targeted message to one space, or to members carrying a particular label.

Because you choose the segment, you can keep messages relevant instead of emailing the entire membership every time. That keeps your unsubscribe rate low and your sends welcome.

## How it works (for members)

From a member's side, a broadcast is an email they receive, plus the ability to stop receiving them.

### Unsubscribing from a broadcast

Every broadcast carries a one-click unsubscribe link unique to that member (campaign footer text: "Unsubscribe from this campaign"). The footer is written in each member's own site language. Clicking it records their choice and stops future broadcasts from reaching them - no login or form required.

### Managing email preferences

Members can also stop **every** broadcast at once, rather than unsubscribing campaign by campaign. There are two ways to the same switch:

- **From any broadcast email.** The footer carries two links: unsubscribe from this campaign, and unsubscribe from all broadcast email. Neither needs a login.
- **From their account.** **Settings > Notifications**, in the Channels card, has a **Newsletters and announcements** switch. Turning it off stops all broadcast email. The same choice also appears as **Unsubscribe from all broadcast emails (newsletters, announcements)** on the member's WordPress profile screen.

When a member has opted out, they are skipped when a campaign is dispatched, so they are never emailed against their preference. This also applies to drip sequences - a member who has opted out of all broadcast email stops receiving drip steps too.

> **Tip:** Give members the all-broadcasts option and take it seriously. A per-campaign unsubscribe that keeps sending the next newsletter is the fastest way to get marked as spam, which damages delivery for every email your site sends, including password resets.

> **Note:** The unsubscribe link in a sent email is signed with a secure token tied to that member and campaign. The link only works with its token attached - that is what proves the request is genuinely from the recipient and lets the unsubscribe happen without a login.

## Setting it up (for owners)

Broadcasts live in the BuddyNext admin under **Messaging > Broadcasts** (Drip Sequences and Scheduled Posts sit beside it). Broadcast email also has its own switch in the Features catalogue, **Email broadcasts**, which is on by default. All campaign actions require administrator access (manage options).


### Creating a campaign

Open **Messaging > Broadcasts**. The page lists your campaigns (Name, Subject, Status, Created, Actions) and has a **New campaign** form below:

1. **Campaign name** - an internal name so you can find the campaign in your list. Members never see it.
2. **Compose** - the subject line and the message body. The composer accepts HTML for headings, links, and formatting. Merge tags you can use are `{{first_name}}`, `{{user_name}}`, `{{user_email}}`, `{{site_name}}`, `{{site_url}}`, `{{login_url}}`, `{{unsubscribe_url}}` and `{{current_year}}`.
   A live preview of the email sits beside the editor. It runs in a sandboxed frame, so a script in the body does not run in your admin session.
3. **Segment** - who should receive it (see the segment table below).
4. **Schedule** (optional) - a date and time to send automatically, interpreted in your site's timezone. Leave it blank to keep the campaign as a draft you send manually. A time in the past is refused with a message. The campaign list shows the send time in your site's timezone under **Scheduled for**.
5. Use **Create campaign** to save it. With no schedule the campaign starts as a draft; with a schedule set it is queued to send at that time. If something is missing or refused, the form comes back with what you typed.

### Choosing a recipient segment

A segment decides which members a campaign goes to. Pick one of these:

| Segment | Who it reaches |
|---|---|
| All members | Every registered member. |
| By space membership | Members of one or more spaces you pick (anyone who belongs to any of them). Search by name to find any space on the site. |
| By activity level | Members active within a number of days you set. |
| By join date | Members who registered in a date range (Joined after, Joined before; either bound is optional). |
| By member label | Members carrying any of the Pro member labels you pick (for example, Verified or Staff). |

Whatever segment you pick, members whose accounts are awaiting approval and members who are currently suspended never receive a broadcast. The check reads only the members in the broadcast's audience, in pages, so a site with many pending sign-ups still sends without loading them all. Developers can change this list with the `buddynextpro_segment_excluded_user_ids` filter.

### Sending a test

Before dispatching, use **Send test** on the campaign. It emails a copy to your own admin address, with the subject prefixed so you can tell it apart, so you can confirm the formatting and links look right before any member receives it.

### Dispatching

When the campaign is ready, use **Send now**. This queues a recipient for every member in the segment and begins sending in batches in the background, so a large send does not block your admin screen or time out. The campaign moves to a sending state and then to sent as the batches complete. You can also set a send time when creating the campaign; a background task promotes scheduled campaigns and dispatches them once their time arrives.

### Editing or rescheduling

Drafts and scheduled campaigns have an **Edit** button and a **Schedule** or **Reschedule** button, both of which open the campaign in the form. Change anything and use **Save changes**. Set a new time to reschedule, or clear the time to turn the campaign back into a draft. A campaign that is sending or has been sent can no longer be edited.

### Cancelling or deleting

A scheduled or sending campaign has a **Cancel** button. It stops the send at every stage and resets the campaign to a draft. People who already received the email are kept on record and skipped if you send the campaign again. **Delete** removes a campaign and its recipient records for good, after a confirmation.

### Viewing recipients

Each campaign has a **Recipients** view that breaks delivery down by status (Queued, Sent, Unsubscribed, Bounced) so you can confirm a send went through and see how many opted out. It shows per-status counts rather than a per-member list.

### Settings

| Setting | What it controls | Default |
|---|---|---|
| Campaign Name | Internal label for the campaign. | Empty (you set it per campaign) |
| Email Subject | Subject line members see. | Empty (you set it per campaign) |
| Email Body | The HTML message body. | Empty (you set it per campaign) |
| Segment | Which members receive the campaign. | All members |
| Member all-broadcasts opt-out | Set by each member; excludes them from all broadcasts. | Off (member receives broadcasts) |

## Good to know

- **Include the unsubscribe link.** The per-member unsubscribe link is what makes the unsubscribe work and is expected on every bulk email. Make sure your campaign body includes the unsubscribe placeholder so each member gets their own working link; a delivered system footer also carries it when the body does not.
- **Open and click tracking is not available yet.** The current scope delivers your campaign and tracks per-recipient delivery status (queued, sent, unsubscribed). It does not yet report email opens or link clicks. This is current scope, not a fault - plan your measurement around delivery and unsubscribes for now.
- **Dispatch is one-way per campaign.** Once a campaign is sending or sent, sending it again is refused so members are not emailed twice from the same campaign. Create a new campaign to send again.
- **Empty segments send nothing.** If a segment resolves to zero members (for example, a space with no members), no emails go out - the send is refused with a notice that the audience resolved to zero recipients, and the campaign is not marked sent, so you can fix the segment and try again. You must also pick an explicit segment: a campaign with no segment is refused rather than sent to everyone by accident.
- **Unsubscribing is idempotent.** Clicking an unsubscribe link more than once is safe - the member stays unsubscribed and nothing breaks on the repeat click.
- **Sending happens in the background.** Large sends are processed in batches by a recurring background task rather than all at once, which is what keeps big campaigns reliable.

## Free vs Pro

Broadcast email is a Pro feature. BuddyNext Free sends transactional and notification email tied to community activity (for example, a notification that someone followed you). The ability to compose a standalone campaign, target it to a segment, send a test, dispatch it in batches, and give members per-campaign and all-broadcasts unsubscribe controls is part of Pro.

## Related

- [Drip Sequences](13-drip-sequences.md) - an automated timed series rather than a one-off send.
- [Notification Preferences](../messaging-notifications/03-notification-preferences.md) - where members manage the broadcast opt-out.
- [Grow with Email](../recipes/05-grow-with-email.md) - use broadcasts and drips together.
