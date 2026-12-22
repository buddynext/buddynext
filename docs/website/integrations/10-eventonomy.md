# Eventonomy

Eventonomy is the companion plugin that adds events, RSVPs, and calendars to your community. Run it alongside BuddyNext Pro and events become social: when a member publishes an event or RSVPs to one, the community sees it in the feed, members find events in community search, and every event notification gathers into the BuddyNext bell.

Bringing Eventonomy into your community needs BuddyNext Pro. The Eventonomy plugin works on its own without Pro - you simply will not get the community surfacing described below until Pro is active.

![Eventonomy's surfacing controls under BuddyNext > Integration Settings - navigation, activity feed, and community search switches](../images/integration-eventonomy.webp)

## Why use it

A community is a reason for people to gather, and events are how gathering actually happens - a webinar, a meetup, an AMA, a launch. When events live inside the community rather than on a separate calendar page, members see what is coming up while they are already reading the feed, and RSVPs become a visible, social signal rather than a private form submission.

You add Eventonomy when you want to:

- Let members create events and others RSVP, inside the community they already belong to.
- Surface what is coming up in the feed, so events are seen instead of buried on a calendar nobody checks.
- Turn attendance into a social signal - members see who else is going.
- Keep members on top of their events through the single BuddyNext notification bell.

The events, calendars, and RSVPs live in Eventonomy, which owns the event experience. BuddyNext adds a community layer on top so events are visible and notifications are unified.

## How it works (for members)

Creating and managing events - the event form, dates, the calendar, and the RSVP itself - is handled by Eventonomy. Members use Eventonomy's own screens for those actions. BuddyNext surfaces the activity in the community:

- **A new event appears in the feed.** When a member publishes an event, BuddyNext posts a premium event card to the feed - with the event's cover image, a date chip, and an RSVP - linking out to the event's Eventonomy page. It is a real event card, not a plain link box.
- **Events made for a Space.** An event made for an open Space also appears in that Space's own feed, and in the main feed according to the Space's "Share activity to the main feed" setting. An event made for a private or secret Space keeps its card in the main feed only, because the event is public, and the Space lists it on its Events tab. An event linked to several Spaces has one card, in the earliest-linked open Space; the others list it on their Events tab.
- **RSVPs are not announced.** A "going" RSVP does not post an "is attending" card to the feed, so nobody is announced to the whole site by accident. The RSVP still shows in the event's attendee list, and the organiser is told. An "is attending" card left from an earlier version is retracted when the member cancels.
- **Events are searchable in the community.** Each published event is added to community search, so a member searching for a topic finds upcoming events alongside people, spaces, and posts.
- **A member's events show on their profile.** BuddyNext adds an Events tab to the member's profile, split into Organizing and Going (both public) plus Maybe, which only the member sees on their own profile (and Interested, with Eventonomy Pro). Logged-in members also get an **Events** link in the left navigation, in the personal group, that opens their own Events tab. An **Upcoming events** card can also appear in the feed's right sidebar.
- **The host's name opens their profile.** On an event with no organizer, the member's name under **Hosted by** opens their BuddyNext profile. An organizer page linked to a member shows **View profile**. A visitor who may not see that profile gets the name without a link. This needs Eventonomy 2.2.0.
- **Event notifications land in one place.** Eventonomy's notifications (an RSVP confirmation, a reminder, an event change) appear in the BuddyNext bell as an Events source, so a member has a single bell for everything across the community. Members can switch each type in their notification settings under **Events**.
- **Cancelled events come down automatically.** When an event is cancelled, its feed card is hidden and its search entry removed, and reinstating the event brings the card back. When an event is deleted, its card is removed too. Deleting a Space does not delete its events: BuddyNext tells Eventonomy, which closes the events homed in that Space. If a member leaves, is removed from or is banned from a Space, Eventonomy cancels their registrations to that Space's members-only events.

> **Note:** Creating events, managing the calendar, and RSVPing happen on Eventonomy's screens. BuddyNext does not replace those - it surfaces the results in the community.

## Setting it up (for owners)

1. Make sure BuddyNext Pro is active. The community surfacing is a Pro integration.
2. Install and activate Eventonomy alongside BuddyNext.
3. Set up your events and calendar in Eventonomy as usual - the event form, RSVP rules, and calendar options live there.

As soon as both plugins are active, the integration is on and published events, RSVPs, and notifications start surfacing in the community. There is nothing you have to fill in.

### Display settings

Eventonomy gets a card named **Events** on the **Integration Settings** screen, with the same switches every integration has:

| Setting | What it does | Default |
|---|---|---|
| Navigation | Whether the Events link, the profile Events tab and the space Events tab appear. Turning it off only hides these; Eventonomy notifications still reach the bell. | On |
| Feed | Whether a published event posts a feed activity. | On |
| Search | Whether published events are found in community search. Switching it off also removes the events already in the search index. | On |

The event experience itself - who can create events, RSVP rules, calendar display - is configured in Eventonomy, not here. These switches only decide where the results show up inside your community.

## What changed in 1.3.1

- **Event teasers with one action.** On Explore, an event for people outside its Space shows its title, date, time of day and one action instead of a refusal. A member of an open Space sees **Join**; for an open Space that asks owners to approve joins it reads **Request to join**; for an open Space that needs a paid plan, a signed-in member without the plan sees **See plans**.
- **A paid Space's own page lists its upcoming events.** The page of an open Space that needs a paid plan shows one card naming the plan, and below it the Space's upcoming event teasers, to guests and non-members alike.
- **Who's going (Pro).** With BuddyNext Pro, an event card shows who is going, with the people you follow first.
- **Events in search.** An event open to every signed-in member is found in search by active members and shown in the feed only to them. An event for a Space's members is found only by the people who may open it. Guests, held and suspended members never see either.
- **The feed card.** An event card is the same grey box as every other attached item, with an **Event** label, one picture or a date tile, state chips on the date line, and **Going** and **Maybe** on the right. See [Feed Cards](../community/15-feed-cards.md).
- **Faster Space lists.** A member's list of Spaces for their events loads in a few queries however many Spaces they belong to, and a deleted Space no longer counts.

## Events in a space

Beyond the profile Events tab and community-wide surfacing, a space can run its own events board on an **Events** tab.

**The Events tab (space owner).** The **Events tab** is on in every space while Eventonomy is active, and appears even before any event exists, so members always have somewhere to create the first one. A space owner can switch it off under **Manage space > Integrations**.

**Who can add an event.** A second per-space setting, **Only organisers can add events**, decides whether any active member can create an event for the space or only space organisers (default: any member). Editing an event's own content, once it exists, always stays with the event's author - the space setting only controls who may add a new one.

**Creating from the space.** The tab's **Create event** button opens Eventonomy's own event editor with the space pre-selected, so a member creates an event without hunting for a space picker - the new event is bound to the space automatically.

**List or Calendar.** The tab offers two views: a **List** of upcoming events styled like the rest of the community hub (the default), and a **Calendar** month view powered by Eventonomy's own calendar. A toggle at the top of the tab switches between them.

**Linking an existing event into a space.** An event can belong to more than one space. On the tab, **Link event** lets an authorized member paste the URL of an existing, published, public event to add it to the space - the original event is untouched and still belongs to wherever it was created.

**Removing an event from a space (unlink, not delete).** A space owner, moderator, or site admin can remove any event from their space's List view. This only detaches the event from that space - it is never deleted and stays fully intact everywhere else it appears: its own Eventonomy page, the organizer's profile, and any other space it is linked to.

**Visibility.** The Events tab itself follows the space's own privacy - a private or secret space's Events tab is visible only to its members. Individual events default to Eventonomy's own "public" visibility when created, though, so an event created in a private space is still publicly visible unless its creator changes that - the space's privacy does not automatically narrow an event's own visibility setting.

**Who can open an event (Eventonomy 2.0.0 and later).** An event has a level, and BuddyNext answers who counts as a member for two of them.
- **Members only.** Any active community member can open it. Someone whose account is held for approval, who is suspended, or whom the host blocked sees the preview instead. The Space the event sits in plays no part. "Public, members register" and a member ticket price use the same answer.
- **Space members.** Only members of the event's Space. That is the Space's owner and site administrators, its active members and moderators, and, for a Space gated by a plan, whoever holds that plan now: a holder who has not joined counts, a member whose plan has lapsed does not, the same live rule as the Space's own posts. If the Space has been deleted or the event unlinked from it, the event closes to everyone except its host and administrators. The level is offered in the event editor once the event has a Space.

**What a blocked visitor sees on a Space members event.** Instead of "not found", the event shows a preview (title, date, city and cover) headed "This event is for {Space} members", with one button that fits the visitor:
- **A guest** gets **Join {Space}**, which opens sign-up, and **Log in**. Both return to the event.
- **A signed-in member, open Space** gets **Join {Space}**, which opens the Space and returns to the event after joining.
- **A signed-in member, private Space** gets **Request to join {Space}**. After asking, the preview reads "Your request is waiting for approval" with a disabled **Request sent** button and a **Cancel request** link.
- **A secret Space** shows no preview. The event stays "not found".
- **A Space gated by a plan** uses the plan's own wording and price from BuddyNext Pro.

**Held and suspended members cannot register.** A member the community holds out (an unverified email, a pending approval or plan hold, or a suspension) cannot register for an event or buy a ticket. Eventonomy shows them the reason instead. Site administrators are never held. An organiser can still add an attendee.

**A private community keeps events private.** While **Require login to view the community** is on (**People > Privacy & Data**), a guest who opens an event page, the calendar, a place page, an event list or a calendar download is sent to the community login and returns to the event after signing in.

Space owners and moderators can edit and manage the attendees of their Space's events; orders, refunds and deleting stay with the event's host and site administrators. This part works with BuddyNext Free alone. An Eventonomy older than 2.0.0 does not ask these questions, so nothing changes there.

**Requirements.** Needs BuddyNext Pro. Linking an event into more than one space additionally needs Eventonomy 1.7.0 or newer (the release that added it); the Events tab itself, the List/Calendar toggle, and single-space creation work with earlier Eventonomy releases.

## Good to know

- **Notifications are shown, not re-sent.** BuddyNext shows Eventonomy's notifications in the bell but does not re-send them by email. Eventonomy owns its own emails, so members are not notified twice.
- **Inert when Eventonomy is not installed.** Without the Eventonomy plugin, the integration does nothing - no feed cards, no search entries, no profile tab. BuddyNext checks for Eventonomy before wiring anything in, so a site without it sees no errors and no empty surfaces.
- **Eventonomy owns the data.** All events, calendars, and RSVPs live in Eventonomy. BuddyNext reacts to its events and links out to its pages; it does not store or edit them.

## Free vs Pro

The Eventonomy community integration is part of BuddyNext Pro. The Eventonomy plugin itself is separate and runs on its own, but surfacing its events and RSVPs inside the BuddyNext community - the feed cards, community search, profile Events tab, the per-space Events tab, and notification gathering described above - requires BuddyNext Pro.

## Related

- [Integrations Overview](01-overview.md) - how every companion plugin connects.
- [Activity Feed](../community/01-activity-feed.md) - where new events and RSVPs appear.
- [Search](../community/12-search.md) - where published events become findable.
- [Notifications](../messaging-notifications/02-notifications.md) - the bell that gathers event notifications.
- [Spaces overview](../spaces/01-spaces-overview.md) - where the Events tab lives, alongside Media, Files and Businesses.
