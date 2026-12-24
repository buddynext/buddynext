# New-Member Onboarding Wizard

BuddyNext greets every new member with a short welcome wizard the moment they finish signing up. In a few clicks the member fills out their profile, joins a space, follows a few people, and picks how they want to be notified. By the time they reach the feed they already have something to read and people to talk to.

![Members - Registration & Login admin tab where the new-member onboarding wizard is configured](../images/admin-registration.webp)

## What it is

The onboarding wizard is a guided first-session flow that opens right after a new member registers (or right after they verify their email, if email verification is turned on). It has up to six steps - profile, interests, spaces, follows, notifications, and an optional membership offer - the Interests step appears only when your community has space categories set up, and the Spaces and Follows steps appear only when there are open spaces or members to suggest, so a new community never shows an empty step. For the member-facing walkthrough of every screen, see [The Member Journey, Screen by Screen](../members/00-member-journey.md):

1. **Profile** - set a display name, write a short bio, claim a username/handle, and upload an avatar.
2. **Interests** - pick topics from your community's space categories (only categories shown in the directory and not limited to subspaces are offered); these personalize the member's suggestions and feed (see [Member Interests](../members/11-interests.md)).
3. **Spaces** - join suggested spaces with one click.
4. **Follows** - follow suggested members.
5. **Notifications** - choose how to be notified (email, in-app, push).
6. **Membership** - an optional upgrade offer, shown only when the site has paid plans.

The member can move forward and back through the steps, or skip the wizard entirely at any point. Until then, BuddyNext's own pages open the wizard first. Pages of your other plugins, such as a shop checkout, a job or a listing, stay open and show a small **Finish setting up your profile** card instead; the card stays away from a cart, a checkout and long forms. When they finish, BuddyNext lands them on the activity feed, which already shows the spaces and people they just picked. A member who came in through a space invite link lands in that space, and you can choose a different page under **People > Registration & Login > After onboarding**.

## Why it matters

A new member who lands on an empty feed with no connections usually leaves and does not come back. The wizard exists to prevent exactly that. A member who completes a profile, joins at least one space, and follows a few people is far more likely to return, post, and stay engaged. Those three actions turn a blank account into a live, connected member in under a minute.

The whole flow works out of the box with no setup on your side. You do not configure anything for each new person - the wizard runs on its own, and members who do not finish get a gentle reminder later (see Reminder emails below).

## For members: how to complete onboarding

You will see the wizard automatically after you join. Here is what each step does.

### Step 1 - Profile

| Field | What it does |
|-------|--------------|
| Display name | The name shown across the community. Asked only when sign-up did not already collect a real name. |
| Bio | A short line about you, shown on your profile. |
| Username / handle | Your unique profile address. Asked only when sign-up chose it for you; if you picked it on the sign-up form, it is not asked again. A live check tells you instantly whether the handle is available, reserved or taken before you continue. Continue saves the handle you typed; a reserved or taken one keeps you on this step with the reason, so you never finish onboarding under a different handle. |
| Avatar | Upload a profile photo. |

A live preview updates as you type so you can see how your profile will look.

### Step 2 - Interests

Your community's topics appear as tappable chips - pick the ones you care about, or skip. Your picks shape who and what BuddyNext suggests to you from your very first session, and you can change them any time on your profile.

### Step 3 - Spaces

You will see a set of suggested spaces. Tap **Join** on any that interest you - each one joins instantly, right there in the wizard. You can join as many or as few as you like. The wizard only suggests open spaces here; private spaces use a request-to-join flow from the spaces directory instead.

### Step 4 - Follows

Suggested members are listed here. Tap **Follow** to start following anyone. Following someone means their posts show up in your feed, so picking a few here gives you a feed worth reading from your very first visit.

### Step 5 - Notifications

Choose how the community reaches you. Toggle each delivery channel on or off:

| Channel | What it controls |
|---------|------------------|
| In-app | Notifications inside the community (the bell icon). |
| Email | Notifications sent to your inbox. |
| Push | Browser or device push notifications. Shown only when push notifications are available on the site (BuddyNext Pro). |
| Sound | A short sound when a new notification arrives. |

### Step 6 - Membership

The final step is an optional upgrade offer: the Pro plan, its benefits, and its price, next to a clear **Maybe later - continue free** button. It appears only when the site has membership plans configured, and nobody is forced to pay to finish onboarding - a member can continue on the free path with one click and upgrade later from their settings. For the member-facing walkthrough of this and every other screen, see [The Member Journey, Screen by Screen](../members/00-member-journey.md).

### Skipping

You are never forced through the wizard. Every step has a way past it: **Skip for now** on the profile, interests, spaces, people and notifications steps, and **Maybe later - continue free** on the membership step. Skipping a step moves to the next one without saving it; skipping the notifications step keeps the channels you already had. Skipping the last step finishes onboarding with what you already chose, so the wizard does not reappear.

Some pages let you in before you finish (a plugin can opt a page out of the wizard). There a small **Finish setting up your profile** card shows at the bottom of the screen instead: **Continue** opens the wizard and brings you back to that page at the end, **Not now** hides the card for a day.

### Finishing

When you reach the end and finish, BuddyNext saves everything you entered, joins the spaces and follows the people you picked, applies your notification choices, and sends you to the activity feed (or to the page you set under **After onboarding**, or to a space you were invited to). Onboarding is now marked complete and the wizard will not show again.

> **Note:** You can change anything you set here later. Nothing in the wizard is permanent - edit your profile, leave a space, unfollow someone, or adjust notification channels at any time from your account.

## For owners: setup

The wizard is on by default and needs no configuration to work. The settings below let you turn it on or off and understand the supporting pieces.

### Turning the wizard on or off

The wizard is controlled by the **Member onboarding flow** feature.

1. Go to **BuddyNext > Settings > Features**.
2. Find **Member onboarding flow** and toggle it on or off.

When the feature is on, any logged-in member who has not yet finished (or skipped) the wizard is sent to it the next time they open a BuddyNext page. When it is off, no member is ever redirected to onboarding.

> **Note:** The wizard only applies to *new* members. When you switch the feature on, BuddyNext records that moment and only redirects people who registered at or after it. Your existing community is never pulled back into a welcome flow they have already moved past.

### Default notification channels

Step 5 starts every member with sensible defaults: in-app and email notifications on, push and sound off. Members change these in the wizard, and can adjust them later from their notification preferences. The wizard only writes the channels a member actually changes, so any other per-event preferences they set elsewhere are preserved.

### Reminder emails

Some members start onboarding and do not finish. BuddyNext automatically follows up with two friendly reminder emails:

| Timing | What it does |
|--------|--------------|
| +24 hours after registration | First reminder to finish setting up their profile. |
| +72 hours after registration | Second reminder. |

Both emails are scheduled the moment a member registers. As soon as the member completes onboarding, both pending reminders are cancelled, so anyone who finishes never receives them. If a reminder does come due, BuddyNext re-checks first and skips the send for any member who has already finished. This re-engages the people who drifted off without pestering the ones who completed the flow.

> **Note:** The reminder email is titled "Finish setting up your {site name} profile" and links the member straight back into the wizard. You can edit its subject, preview text, and body from your email template settings, where it is listed as the Onboarding Nudge template.

## Good to know

- **When it appears.** Self-registration sends a new member into the wizard right away. When email verification is on, the member is sent into the wizard after they verify their address. Members created another way (for example by an admin) are routed to it on their next visit while the feature is on.
- **Already done.** Once a member finishes or skips, the wizard never shows again. Re-opening the page just sends them on to the activity feed. A member can run it again from **Settings > Account > Profile setup** (**Run setup again**).
- **Guests cannot access it.** Onboarding is for signed-in members only. Logged-out visitors are not shown the wizard.
- **It is reliable.** Finishing saves every step together, so a member's choices are kept even if their connection drops during the redirect.

## What changed in 1.3.1

- **Members return to where they were going.** A member who logs in or signs up from a link, then has to finish onboarding first, is taken back to that page when they finish or skip, once. A generic return (the home page or a main hub) goes to your **After onboarding** setting instead. Finishing, skipping, and the no-JavaScript Skip button all follow the same rule.
- **Space invites survive onboarding.** A person invited to a Space by link who signs up and goes through onboarding still ends up in that Space, and the invite code is not left in the address bar.

## What changed in 1.3.0

- With JavaScript turned off the wizard shows a plain **Skip setup** button that completes onboarding and opens the activity feed, so a member is never stuck on the page.
- A suspended member is not sent to onboarding. They reach the account status page instead, where they can read the reason and appeal.
- The wizard shows only its first step while its script is still loading, instead of every step stacked down the page.

## Related

- [Member Interests](../members/11-interests.md) - the interests picked in the wizard's Interests step
- [Notification Preferences](../messaging-notifications/03-notification-preferences.md) - the channels the Notifications step sets
- [Email Verification](04-email-verification.md) - the gate that can run before onboarding starts
- [Membership Plans](../pro/01-membership-plans.md) - the optional upgrade offer in the final step
