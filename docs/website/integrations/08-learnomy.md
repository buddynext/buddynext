# Learnomy

Learnomy is the companion plugin that adds courses and certificates to your community. Run it alongside BuddyNext Pro and learning becomes social: when a member finishes a course or earns a certificate, the community sees the milestone in the feed, and every course notification gathers into the BuddyNext bell so a learner has one place to follow everything.

Bringing Learnomy into your community needs BuddyNext Pro. The Learnomy plugin works on its own without Pro - you simply will not get the community surfacing described below until Pro is active.

![Learnomy's surfacing controls under BuddyNext > Integration Settings - navigation, feed activity, and the Learning, Certifications and Teaching profile sub-tabs](../images/integration-learnomy.webp)

## Why use it

Learning is more motivating when it is shared. A member who completes a course or earns a credential has done something worth recognizing, and a community is exactly where that recognition belongs.

You add Learnomy when you want to:

- Let members take courses and earn certificates inside the same community they already belong to.
- Celebrate real progress - course completions and credentials - in the feed, so achievements are seen.
- Give members a verifiable certificate they can share, backed by a public verify page.
- Keep learners on top of their course activity through the single BuddyNext notification bell.

The courses, lessons, and certificates live in Learnomy, which owns the learning experience. BuddyNext adds a community layer on top so milestones are visible and notifications are unified.

## How it works (for members)

The learning itself - enrolling, taking lessons, completing a course, earning a certificate - is handled by Learnomy. Members use Learnomy's own screens for those actions. BuddyNext surfaces the meaningful moments in the community:

- **Completing a course posts to the feed.** When a member finishes a course, BuddyNext posts a "completed a course" activity so the community sees the achievement.
- **Earning a certificate posts to the feed.** When a member earns a certificate, BuddyNext posts a "completed the course and earned a certificate" activity that links to the public certificate-verify page, so the credential can be checked and shared. A course that issues a certificate posts once, as the certificate, never as both.
- **Only credentials and milestones post - never enrollment noise.** Starting or simply progressing through a course does not post to the feed. Only the achievements that are worth showing - completions and certificates - become feed activity, so the feed stays meaningful.
- **A renamed course updates its posts.** Renaming a course, or changing its picture or address, updates the posts members already have, in place. Renewing a certificate updates the member's one certificate post instead of adding a second.
- **Cards follow the course and the certificate.** A card exists only while its course is published: unpublishing the course withdraws its cards, republishing restores them, and deleting the course removes them. An expired certificate's card becomes a "completed a course" card, so the achievement stays but the credential is no longer advertised, and a revoked certificate's card is removed. Deleting a course, cohort or Learnomy Space in Learnomy never deletes the linked community: it keeps its posts and members and simply stops being linked. Deleting the community in BuddyNext leaves the course's discussion with Learnomy.
- **A Portfolio tab on the profile.** BuddyNext adds a **Portfolio** tab with up to three Learnomy panels: **Learning** (the courses a member has in progress, each with its completion percentage or "Ready to start", plus a "Go to my courses" button), **Certifications** (completed courses, marked Certified when a certificate was issued, plus a "View your certificates" button) and **Teaching** (the published courses the member teaches, plus a "Manage Courses" button). The Learning panel is private - it shows only when a member is viewing their own profile, never on someone else's. A panel with nothing in it is left out.
- **Course notifications land in one place.** Learnomy's notifications appear in the BuddyNext bell in Learnomy's own words, so a member has a single bell for everything across the community. Members can switch each type in their notification settings under **Courses**. Learnomy sends its own emails; BuddyNext does not.

> **Note:** If Learnomy pauses itself (its database is below its upgrade floor, or an update is still running), BuddyNext shows it as not running and its bridge stands down until Learnomy is back.

> **Note:** Enrolling, taking lessons, and managing courses happen on Learnomy's screens. BuddyNext does not replace those - it surfaces the milestones in the community.

## Setting it up (for owners)

1. Make sure BuddyNext Pro is active. The community surfacing is a Pro integration.
2. Install and activate Learnomy alongside BuddyNext.
3. Set up your courses and certificates in Learnomy as usual - the lessons, completion rules, and certificate options live there.

There is nothing you have to fill in on the BuddyNext side. As soon as both plugins are active, the integration is on and course completions, certificates, and notifications start surfacing in the community.

Where they show is controlled on the **Learnomy** card of **Integration Settings**:

| Setting | What it does | Default |
|---|---|---|
| Navigation | Whether the Portfolio panels appear on member profiles. Learnomy adds three, so each sub-tab (Learning, Certifications, Teaching) can be switched individually. Turning it off only hides the panels; Learnomy notifications still reach the bell. | On |
| Feed | Whether course completions and certificates post a feed activity. | On |

The **Certifications** sub-tab and its panel follow Learnomy's Certificates module. With the module off, BuddyNext does not offer the sub-tab, and Integration Settings shows its switch disabled with **Turn on Certificates**. Selecting it turns the module on through Learnomy; if Learnomy refuses, it opens Learnomy's Modules screen at that module.

There is no search switch: course content is not added to community search. The learning experience - the courses, lessons, and certificate templates - is configured in Learnomy.

## Linking a course or Learnomy Space to a community

Beyond course completions and certificates, a course, a Learnomy Space, or a cohort can be linked directly to a BuddyNext Space, so learners get a community built around what they are studying.

**Setting up the link.** The link is created from Learnomy's own admin screens, not from BuddyNext. On a course's editor or builder, a cohort, or a Learnomy Space, switch on Learnomy's **Community** control. BuddyNext then creates a private BuddyNext Space named after the course, cohort or Learnomy Space, owned by whoever teaches or runs it. Switching the control off only pauses the link: the community and everything in it stay, and switching it on again returns to the same community instead of building a second one. To reuse a community you already run, open the **Linked community** card BuddyNext adds on the course detail page or cohort screen (or the **Community** tab on a Learnomy Space), choose an existing private community and select **Link**. **Unlink** there leaves existing members in the community.

**Membership follows access.** When a member enrolls in a linked course, joins a linked Learnomy Space, or is added to a linked cohort, they are added to the mapped BuddyNext Space automatically - its feed and discussions included. When that access ends - they unenroll, their enrollment expires, or they leave the Learnomy Space or cohort - they are removed from the community the same way. If access is restored later, they are added back.

> **Note:** A cohort simply reaching its scheduled end date is not a departure and never removes anyone - only an explicit removal from the cohort does.

**One email when a purchase joins a community.** When a Learnomy purchase or grant (an enrolment, a store order, a membership plan, a cohort or a Learnomy Space) adds a member to a linked community, the member gets one email: Learnomy's purchase receipt or enrolment email, with a line naming the community they joined and a link to it. BuddyNext does not send its own welcome for that join. The bell still shows Learnomy's notification. A community the member cannot enter (archived, or they are banned from it) is not named, and when Learnomy's email names no community, a new account gets BuddyNext's welcome as usual. A member who signs up on the community themselves still gets BuddyNext's welcome email as before. There is no setting for this; a developer can send the BuddyNext welcome as well with the `buddynext_linked_join_welcome_email` filter.

**Who may link a community.** Linking pulls everyone enrolled in the course into the community, so it is the course owner's decision. Only a site administrator or the course's own author can link a community to a course. For a cohort it is the cohort's instructor, and for a Learnomy Space it is that Space's owner, or anyone who manages Learnomy's settings. Being able to manage the community alone is not enough. The community must be private or secret: an open community cannot be linked, because anyone could read what the learners write. A community owner can always unlink, even if they do not own the course, because removing a link grants nothing.

**Switching the community off.** When the course owner switches the community control off, the link is kept but the community is paused. A paused community is not offered to learners, is not shown on course cards or the learner dashboard, and does not show the "Community for [course]" line on its own page. People who lose access to the course while the community is off are still removed from it. When the control is switched on again, everyone who enrolled in the meantime is added to the community.

**Keeping a community while access remains.** A learner who loses one way into a course keeps the community while another still gives them the course. For example, a member who bought a course on their own and also had it through a membership plan keeps the community when the plan lapses.

**Who sees the link.** An open community shows a "Community for [course]" line with an Open course button to everyone. A private or secret community keeps its public About page, but the line is shown only to its members and site admins, so a stranger does not learn which course it belongs to. The line also never names a course the viewer cannot open: a draft course, or a private course, is not named to someone who is not allowed to see it. A site can change this with the `buddynext_pro_learnomy_space_source_visible` filter. On a phone the "Community for [course]" line stays one block, with the sentence and the course name together.

**A paid Learnomy Space follows its billing.** When a Learnomy Space's subscription expires, Learnomy pauses the Space, and BuddyNext removes its members from the community it created for that Space, in the background. When the subscription is renewed, the members are added back without a new notification. A cancelled subscription keeps access until its paid period ends, and a failed payment changes nothing until the subscription actually expires. A community you linked yourself keeps its members.

**A community BuddyNext creates for you enforces the roster; one you pick does not.** Let BuddyNext create the linked Space for you, and it becomes that course's (or Learnomy Space's) exclusive roster - membership is fully driven by Learnomy enrollment, removal included. Link an existing Space you already run instead, and BuddyNext only ever adds members to it; it never removes someone from a Space you are managing yourself.

**Re-linking re-syncs it.** Running the link again for the same course or Learnomy Space adds anyone who enrolled since the last run - it does not create a second, duplicate community.

> **Note:** There is currently no BuddyNext-side screen to see or manage this link from the Space itself - it is set up and changed from Learnomy's course or Space admin screen only.

## Membership plans that grant Learnomy access

The reverse direction also exists: a BuddyNext membership plan can grant access to specific Learnomy courses, or to a Learnomy Space, the moment a member buys or upgrades to that plan. Changing a plan's courses or Space applies when a member joins, renews or switches plan; members already on the plan keep what they have until then. To give an added course or Space to the members already on the plan, tick **Also give the added courses and Space to current members** when you save; it runs in the background and never removes anything. When a member switches plan, or their plan lapses (a cancelled plan lapses at the end of its paid period), they lose every course and Space a plan gave them that none of their active plans lists, including ones you have removed from the plan since. Anything they got another way, such as a course they bought or a Space they joined themselves, is kept.

This is set up on the plan itself - open the plan in BuddyNext Pro's Membership Plans screen and map the courses and/or the Learnomy Space it should unlock. See Membership Plans for the full plan-editing walkthrough.

A revived or renewed plan gives its linked courses back: a plan that expired and is then reinstated, extended or renewed enrolls the member in its courses again. Saving a plan keeps courses that are already linked but are draft, archived or beyond the first 200 in the list. They appear on the form with their status after the title, for example "Intro to WP (draft)" or "(archived)", so saving does not unlink them. The plan editor mentions a Learnomy Space only when the Space field is shown.

> **Note:** Access granted this way is tracked separately from a member's own direct Learnomy purchases or enrollments, so a plan lapsing never touches a course the member paid for on their own.

## Good to know

- **Only achievements post to the feed.** Course completions and earned certificates each post a feed activity; routine enrollment and progress do not. This keeps the feed focused on real milestones.
- **Certificates link to a public verify page.** A certificate's feed activity points to the public certificate-verify page, so anyone can confirm the credential is genuine.
- **The Learning panel is owner-only.** It is a personal resume shortcut, not a public credential like certifications or teaching - only the profile owner ever sees it, on their own profile.
- **Sub-groups and learning paths cannot be linked yet.** A course, a whole Learnomy Space, or a cohort can be linked to a community Space; a Learnomy Space's individual sub-groups and standalone learning paths cannot be linked on their own yet.
- **Learnomy-Space roles are not carried over.** A member added to the community through the link joins as a plain member, regardless of the role (instructor, moderator, and so on) they hold in the linked Learnomy Space.
- **Notifications are gathered as a Courses source.** Learnomy's notifications collect into the BuddyNext bell under a Courses source, so learners follow course activity alongside everything else in the community. Learnomy decides who may see each one.
- **Learnomy version.** Removing access when a learner unenrolls needs Learnomy 1.9.4 or newer.
- **Inert when Learnomy is not installed.** Without the Learnomy plugin, the integration does nothing - no feed activity and no Courses notifications. BuddyNext checks for Learnomy before wiring anything in, so a site without it sees no errors and no empty surfaces.
- **Learnomy owns the data.** All courses, lessons, and certificates live in Learnomy. BuddyNext reacts to its events and links out to its pages; it does not store or edit the learning content.

## Free vs Pro

The Learnomy community integration is part of BuddyNext Pro. The Learnomy plugin itself is separate and runs on its own, but surfacing its course completions and certificates inside the BuddyNext community - the feed activity, the profile's Portfolio panels, notification gathering, linking a course or Learnomy Space to a community, and granting Learnomy access from a membership plan - requires BuddyNext Pro. Linking a Learnomy Space (rather than a course) additionally needs the Learnomy Pro Spaces extension active.

## Related

- [Integrations Overview](01-overview.md) - how every companion plugin connects.
- [Activity Feed](../community/01-activity-feed.md) - where course completions and certificates appear.
- [Notifications](../messaging-notifications/02-notifications.md) - the bell that gathers course notifications.
- [Member Profiles](../members/01-member-profiles.md) - the profile the Portfolio panels join.
- [Spaces overview](../spaces/01-spaces-overview.md) - what a course or Learnomy Space can be linked to.
- [Membership Plans](../pro/01-membership-plans.md) - where a plan is mapped to the Learnomy courses or Space it grants.
