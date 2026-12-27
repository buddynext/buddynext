# Moderating a Member

User moderation is the set of actions a moderator or admin takes against a member who breaks the rules: a warning, a strike, a temporary suspension, a silent shadow-ban, or - through accumulated strikes - an automatic suspension or permanent ban. It is the human-judgment layer that sits on top of automatic Content Safeguards and the report queue.

![The Moderation Log with each action, the moderator, the target and any note](../images/admin-mod-log.webp)

![The BuddyNext moderation queue where moderators take action against a member](../images/moderation-queue.webp)

![The Moderation > Suspensions tab listing suspended members and controls](../images/admin-suspensions.webp)

Where reporting deals with a single piece of content, user moderation deals with the person behind it. The actions escalate in severity, so a first-time slip and a repeat offender are handled differently.

## Why use it

Instant bans feel decisive, but on a real community they cost you good members. People make mistakes - they paste a link they did not realize was against the rules, they post in anger, they misread the tone of a space. If the only tool you have is a ban, every mistake ends a membership, and the people you most want to keep are the ones most likely to leave over an overreaction.

Graduated enforcement is fairer and more durable. A warning tells a member they crossed a line and gives them the chance to correct course. A strike is a recorded, counted mark that says "this has happened before." A suspension is a cooling-off period, not a goodbye. Only when someone ignores every step does the system escalate to a suspension or a ban. That ladder - warn, then strike, then suspend - protects the community from genuine bad actors while giving honest members room to recover.

It also protects you, the owner. Every action is recorded, so when a member disputes a sanction you can show exactly what happened and when. Predictable, escalating consequences read as fair to the wider membership, which keeps trust in your moderation high.

## The moderation actions

Each action below is a deliberate step a moderator or admin takes against a member. They are listed from lightest to heaviest.

| Action | What it does |
|---|---|
| Warn | Sends the member a formal warning with a reason. Nothing is restricted - it is a recorded notice that they crossed a line and a chance to correct course. |
| Issue a strike | Records a counted strike against the member with a reason. Strikes accumulate, and reaching a threshold automatically escalates to a warning, a suspension, or a ban. |
| Reverse a strike | Cancels a previously issued strike. Use this when a strike was applied in error or after a successful appeal. A reversed strike no longer counts toward any threshold. |
| Suspend (temporary) | Stops the member acting (posting, commenting, reacting, following) for a set number of days, or indefinitely (indefinite is an administrator power by default; moderators pick a length). A plain suspension hides nothing: their profile, posts and listings stay visible, and only the leaderboard leaves them off. Tick **Hide their posts** to also hide their posts, comments, reactions, notifications and profile from everyone but the member and staff. The suspension lifts automatically when the duration expires. |
| Shadow-ban | For site moderators and administrators: **Shadow-ban** on the member's row in **Community Admin > Members** or the wp-admin Members screen, or `POST /wp-json/buddynext/v1/users/{id}/shadow-ban`. Silently hides the member's posts, comments, reactions, notifications and profile from everyone else except moderators and administrators. The member still sees their own posts as normal and gets no error - they simply stop reaching anyone. Useful for persistent low-grade spammers who would just make a new account if openly banned. |

> **Note:** Warning, strike, and suspension each take a reason. Write it for the record - it is what you will rely on if the member appeals.

A suspension always needs a reason. Every suspend screen (the moderation queue in Community Admin and in wp-admin, Members, and bulk suspend) asks you to pick one - Spam or scams, Harassment or abuse, Hate speech, Impersonation, Off-topic or disruptive, or Other - and add an optional note (required for Other, up to 300 characters). The same dialog sets the length (Indefinite, 1 day, 7 days, 30 days or 90 days) and whether their posts are hidden. The member sees the reason and the end date on their account status page and in the suspension email, and can appeal from there. Developers can change the list with the `buddynext_suspension_reasons` filter.

To see who is suspended, open **Community Admin > Members** and choose **Suspended** in the filter next to the search box. Each suspended member's row has an **Unsuspend** button, shown only to moderators who may lift that suspension: a moderator cannot lift a suspension issued (or made longer) by someone above them. Lifting is logged, and a suspension someone else already lifted reports that instead of a false success.

To see who is shadow-banned, choose **Shadow-banned** in the same filter, or the **Shadow-banned** tab on the wp-admin Members screen. **Lift shadow ban** on the row undoes it. The same people who can suspend a member can shadow-ban them, and nobody can shadow-ban someone who outranks them. A moderator cannot lift their own shadow ban, or one set by someone above them.

Nobody can suspend the site owner's account (the user whose email is the **Administration Email Address** under **Settings > General**), and the owner cannot be given strikes, so strike thresholds and automated rules never suspend them either. Administrators can still suspend other administrators, and nobody can suspend themselves.

## How strike thresholds escalate

Strikes are the engine that turns repeat offenses into automatic consequences. Each time you issue a strike, BuddyNext counts the member's active (non-reversed) strikes and applies the strongest threshold that has been reached:

1. **Warning threshold** (default: 2 strikes) - the member is sent a warning email noting how many strikes they now have.
2. **Suspension threshold** (default: 5 strikes) - the member is automatically suspended. The suspension is indefinite, and their content stays visible.
3. **Permanent-ban threshold** (default: off) - the member is permanently banned. This is a permanent suspension with the member's content hidden. It is opt-in: leave it at 0 and no strike count ever triggers an automatic permanent ban.

Escalation always applies the strongest plan reached, strongest first. The thresholds are yours to set in the admin settings (see "Setting it up" below), so you can make your community as forgiving or as strict as it needs to be.

> **Tip:** Reversing a strike lowers the member's active strike count, so a member who appeals successfully can drop back below a threshold.

## Setting it up (for owners)

Strike thresholds and the report auto-hide limit live under **BuddyNext > Moderation > Controls**. The defaults below are what a new install starts with and what **Restore defaults** returns to. A site set up before 1.2.4 may still hold the earlier starting values (suspension at 4 strikes, permanent ban at 6); the Controls tab shows the values your site uses. Tighten or loosen them to suit your community.

| Setting | What it does | Default |
|---|---|---|
| Strikes before warning | A warning email is sent to the member once they reach this many active strikes. | 2 |
| Strikes before suspension | The member is automatically suspended once they reach this many active strikes. | 5 |
| Strikes before permanent ban | The member is permanently banned (a permanent, content-hidden suspension) at this many active strikes (reversed strikes do not count). A member already suspended is moved up to the ban. Untick the box to disable automatic permanent bans. | 0 (off) |
| Auto-hide after N reports | Content is hidden automatically once it reaches this many reports, then waits in the moderation queue for review. Set to 0 to turn automatic hiding off. | 5 |
| Queue alert threshold | Sends a daily email to admins when the moderation queue exceeds this many unreviewed items. Untick the box to disable. | 20 |

## Good to know

- **A suspended member cannot post.** While a suspension is active, the member is blocked from creating posts and comments. Reading the community still works - the block is on contributing, not on access. A plain suspension does not hide the member: they stay in the directory and search and their profile opens. Only a suspension that hides their posts, or a shadow ban, hides them, and community moderators and site administrators still see them.
- **Shadow-banned content is hidden from others, not from the member.** The shadow-banned member sees their own posts exactly as before and receives no warning. To everyone else, their posts, comments, reactions and notifications do not appear, and their profile is not found; moderators and administrators still see all of it. This is what makes it effective against spammers who would otherwise just register again.
- **Suspensions can be temporary or indefinite.** A suspension with a duration in days lifts itself automatically when it expires. A suspension with no duration stays in place until a moderator lifts it (or an appeal is approved).
- **Nobody suspends themselves.** An administrator cannot suspend their own account, from the row action, bulk suspend or the API. The Members list and Edit Member screen do not offer Suspend where it would be refused, and a refused bulk action names the real reason (your own account, a higher role, a network super admin) instead of a generic permission error. On a multisite network a site administrator also cannot suspend a network super admin.
- **Re-suspending is safe.** Suspending an already-suspended member does not stack a second suspension - the existing one is returned unchanged.
- **Reversing a non-existent or already-reversed strike fails clearly** rather than reporting a false success, so you always know whether the reversal actually changed anything.
- **Every action is logged.** Warnings, strikes, suspensions, shadow-bans, and reversals each write a permanent entry to the moderation log, so there is always a record of who did what and why.

## Free vs Pro

The full warn, strike, suspend, shadow-ban, and automatic-threshold system described here is included in BuddyNext free. Pro adds advanced moderation tooling on top - bulk moderation, a moderation rules engine, and member labels - but the per-member actions and the strike ladder are part of the free plugin.

## What changed in 1.3.1

- A plain suspension only stops the member acting. Their profile, directory listing and search results stay visible; the leaderboard still leaves them off.
- A suspension that hides posts, or a shadow ban, now hides the member's profile, comments, reactions and notifications too, and removes them from the directory, search, follower lists and the leaderboard. The member and staff still see everything.

## What changed in 1.3.0

- A suspended member sees one banner on every community page. It says they can read but not post or react, and links to the account status page where they can appeal.
- While suspended, the mobile Create button, the streak card and the Follow buttons on people rows are not shown.
- The suspension email carries no Unsubscribe link, because it is a notice about the member's own account.
- A suspended member who had not finished onboarding is no longer sent to the onboarding wizard, so they reach the account status page to read the reason and appeal.
- A suspended member no longer gets an error message on every page they open.
- While suspended, the member earns no gamification points, badges or levels and is left off the leaderboard (needs WB Gamification 1.7.0 or later). Points earned before stay. See [Gamification](../engagement/01-gamification.md).
- A suspended member's profile Media tab and its count show nothing, as their profile does. Site administrators still see it. (From 1.3.1 the Media tab follows the member visibility rule: it is empty when a block exists either way, when a suspension hides the member's posts, or when the member is shadow-banned. Moderators and administrators still see it, and a plain suspension hides nothing.)

## Related

- [Moderation Queue](02-moderation-queue.md) - where these actions are triggered
- [Appeals](04-appeals.md) - how a suspended member disputes a decision
- [Content Safeguards](05-content-safeguards.md) - the automatic rules that feed strikes
- [Auto-Moderation Rules](../pro/14-auto-moderation.md) - the Pro rules engine on top of safeguards

## What a suspension blocks in direct messages, and its known limits

While a member is suspended they cannot start a direct conversation, reply in one, or send a text message in a group conversation. The send is refused and no notification or email is created. The refusal says the account is suspended and links to **Review your account status**, with the appeal link, on the site, in the app and in direct messages. Messaging someone who is suspended is not blocked. Kudos to a suspended member is refused, worded like a block. The site owner's account is never refused, and a lifted or expired suspension sends again.

When MediaVerse offers the group-create filter and runs the content check for attachment-only sends, a suspended member also cannot create a group conversation or send a group message that is only an attachment. On MediaVerse 2.7.0 those two cases are still open: remove the member from the group conversation or ask the owner of the group to do so.
