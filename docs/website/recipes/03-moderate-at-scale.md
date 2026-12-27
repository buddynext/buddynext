# Recipe: Moderate at Scale

**Goal:** keep a large or fast-growing community healthy without living in the review queue.
**You'll need:** BuddyNext Free for the core queue; BuddyNext Pro for automation and bulk tools.
**Time:** about 30 minutes to set up; ongoing thereafter.

Moderation on BuddyNext is reactive by design - members post freely, and problems are reported, reviewed, and removed. This recipe layers the free queue with Pro automation so the volume stays manageable as you grow.

## Before you start

- Confirm the report button appears on posts, comments, profiles, and spaces.
- Decide who moderates - you alone does not scale past a few hundred active members.

## Steps

1. **Learn the queue.** Every report on a post, comment, message, profile or space lands in one review queue with the context a moderator needs to decide (Community Admin > Moderation on the front end, **BuddyNext > Moderation > Reports** in wp-admin). Reports on photos and videos land there too, and also in **MediaVerse > Moderation**; closing one closes the other. Know how to action, dismiss, and escalate before volume arrives.
   Full guide: [Moderation Queue](../moderation/02-moderation-queue.md) and [Reporting Content](../moderation/01-reporting-content.md).

2. **Recruit moderators.** Give trusted members moderator capability so reviews are shared. Set expectations for what gets removed versus warned.
   Full guide: [Community Roles and Moderators](../moderation/06-community-roles-and-moderators.md). For per-member actions - warn, strike, suspend - see [User Moderation](../moderation/03-user-moderation.md).

3. **Set safeguards.** Turn on the content safeguards that catch the obvious cases automatically, so the queue only holds the judgement calls.
   Full guide: [Content Safeguards](../moderation/05-content-safeguards.md). Members you action can contest a decision - see [Appeals](../moderation/04-appeals.md).

4. **Add auto-moderation rules (Pro).** Write rules that flag or hold content matching patterns you choose, before a human ever sees it.
   Full guide: [Auto-Moderation](../pro/14-auto-moderation.md).

5. **Clear backlogs in bulk (Pro).** When a spam wave hits, action many items at once instead of one at a time.
   Full guide: [Bulk Moderation](../pro/16-bulk-moderation.md). To let AI pre-sort the queue, see [AI Settings](../pro/15-ai-feed-and-moderation.md).

## What your members see

Moderation is quiet by design: members post normally, and only content that breaks the rules is removed or held. Someone who is actioned is told, and can appeal.

## Related

- [Run a Private Client Space](02-private-client-space.md) - tighter access is itself a moderation tool
- [Moderation Queue](../moderation/02-moderation-queue.md) - the day-to-day reference
- [Auto-Moderation](../pro/14-auto-moderation.md) - the Pro rules engine in full
