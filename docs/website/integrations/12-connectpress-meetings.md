---
title: "ConnectPress Meetings"
category: integrations
order: 12
tier: free-and-pro
description: "ConnectPress adds video meetings and appointments. With BuddyNext Pro, every space can have a Meetings tab where members see, sign up for and join the space's meetings, and each member gets a Calendar tab on their profile."
---

# ConnectPress Meetings

> **PRO** - Requires BuddyNext Pro 1.3.3 and ConnectPress 1.3.2 or newer.

ConnectPress adds video meetings and appointments. With BuddyNext Pro, every space can have a **Meetings** tab where members see, sign up for and join the space's meetings, and each member gets a **Calendar** tab on their own profile. Meetings are not Events: Events (Eventonomy) keep their own tab, icon and words.

ConnectPress owns every meeting screen, rule and email. BuddyNext only tells it who is in the space and what each person may do, so a space's meetings follow the space's own membership and privacy.

## Why use it

Use it when a community needs live sessions: a weekly office hour in a space, a workshop for members, a coaching call, a study group's regular call. Members stay in the space instead of looking for a link in another tool, and the people who run the space do not have to maintain a second member list.

It is the right choice when the meeting belongs to a group. For a one-off public gathering with tickets or a headcount, use [Eventonomy](10-eventonomy.md); for live sessions that belong to a course, schedule them on the course (see **Course communities** below).

## What you need

| You need | For |
|---|---|
| BuddyNext Pro 1.3.3 | The Meetings tab, the Calendar tab and the space settings. |
| ConnectPress 1.3.2 or newer | The meetings themselves: scheduling, sign-up, joining, reminders, emails and recordings. ConnectPress is a separate plugin, sold separately. |
| BuddyNext Free 1.3.3 | The per-space **Meetings** settings section. |

Without ConnectPress the integration does nothing: there is no tab, no settings section and no error.

## Set it up

1. Install and activate ConnectPress 1.3.2 or newer and BuddyNext Pro.
2. Open **BuddyNext > Connect > Add-ons**, find **Meetings** and switch **Navigation** on. Switching it off hides the tab; it does not silence meeting notifications.
3. Open a space, then **Settings > Integrations**. The **Meetings** section is there for the space owner:

| Setting | What it does |
|---|---|
| **Meetings tab** | Shows the Meetings tab in this space. On by default. |
| **Meeting style** | A ConnectPress preset that fills in who schedules, who can join, how many places there are and who can watch recordings. **Site default** uses ConnectPress's own default. The settings below still win over the style. |
| **Who can schedule meetings in this space** | **As the meeting style sets**, **Owner and moderators**, or **Any member**. |
| **Email members about new meetings** | Emails members when a meeting is scheduled in this space. On by default. |

Only the space owner can change these, and only while the Meetings integration is on for the site.

## Scheduling a meeting

Whoever may schedule sees the scheduling form on the space's **Meetings** tab. The form is ConnectPress's own, so a meeting has a title, a date and time, a number of places and a platform. ConnectPress meets on Zoom, Google Meet, Microsoft Teams or a link you paste, and a meeting can repeat weekly or every two weeks.

Owners and moderators of the space manage the meetings in it.

## What members see

- The **Meetings** tab lists the space's upcoming meetings, with the count, and past meetings once there are any. Members who cannot see meetings do not see the tab unless they may schedule one.
- Whoever may schedule sees the scheduling form there. Everyone else signs up and joins from the list.
- A meeting card shows the host, the date and time and how many places are taken. A member signs up with one button. Where the meeting needs the host's approval the card says so until the host accepts them, and a full meeting says it is full. A member who cannot attend withdraws from the same card and the place goes back to the others.
- **Join meeting** appears shortly before the start and stays until after the end, so nobody hunts for a link.
- When the host records the meeting, the recording is available to the people ConnectPress's rules allow.
- A member's own profile has a **Calendar** tab with their appointments (as host or customer) and the meetings they take part in.

## Who can see and join

A space's meetings follow the space. The people who can see a space can see its Meetings tab, and a private or secret space's meetings stay inside it. Space membership decides who counts as a member, and ConnectPress is told when a member leaves, is removed or is banned from the space. When a space is deleted, ConnectPress is told so its meetings are cancelled.

## Notifications and email

Meeting notices respect each member's own settings for the space:

- A member who set the space's notifications to **None** gets no meeting notices from it.
- A member who set **Mentions only** is not sent notices about newly scheduled meetings, but still gets reminders.
- A member who turned Email off in BuddyNext gets no meeting emails, and the in-app notice still arrives.
- The space owner's **Email members about new meetings** switch turns the scheduling email off for the whole space.

## Course communities

A Learnomy course that has its own community (see [Learnomy](08-learnomy.md)) lists the course's live sessions in that community's **Meetings** tab, under the course's access rules. Nobody schedules a space meeting there, because it would never be listed: sessions are scheduled on the course. The community's members get the same sign-up, join and calendar behaviour as any other space.

## Good to know

- **Meetings are not Events.** Eventonomy keeps its own tab for dated, public events with RSVPs and headcounts. A space can run both.
- **ConnectPress owns the data.** Meetings, recordings and reminders live in ConnectPress. BuddyNext answers who is in the space and what they may do, and links to ConnectPress's screens; it does not store or edit meetings.
- **Course sessions are not space meetings.** In a course community the tab shows the course's sessions only.

## Free vs Pro

The per-space **Meetings** settings section ships in BuddyNext Free 1.3.3. The Meetings tab and the Calendar tab need BuddyNext Pro 1.3.3. ConnectPress is a separate plugin and is needed for any of it to appear.

## Related

- [Integrations Overview](01-overview.md)
- [Learnomy](08-learnomy.md)
- [Eventonomy](10-eventonomy.md)
- [Spaces overview](../spaces/01-spaces-overview.md)
