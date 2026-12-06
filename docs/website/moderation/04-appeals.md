# Appeals

An appeal is the path a suspended member uses to dispute their suspension and ask a moderator to look again. The member submits a written explanation, and a moderator reviews it and either approves it - which lifts the suspension - or denies it.

![The Moderation > Appeals tab where member appeals are reviewed and resolved](../images/admin-appeals.webp)

Appeals close the loop on user moderation. Every sanction in BuddyNext is a human judgment call, and human judgment is sometimes wrong. The appeal gives the member a fair, structured way to say so, and gives you a clean way to reverse a mistake or confirm the original decision.

## Why use it

A community without an appeals path treats every moderation decision as final and unchallengeable. That is a problem for two reasons. First, moderators make mistakes - they act on incomplete information, misread context, or hit the wrong member. Without an appeal, those mistakes become permanent grievances. Second, even when a sanction is correct, a member who has no way to respond feels powerless, and powerless members vent in public, message you directly, or simply leave.

An appeals path defuses both. It tells members that decisions are reviewable, which signals that your moderation is confident rather than arbitrary. It moves the dispute off your public feed and your inbox and into a private, recorded channel built for it. And it gives moderators a structured second look - the member's own account of what happened, attached to the exact suspension being disputed - instead of a heated back-and-forth in comments.

The result is fewer public disputes, fewer angry direct messages, and a membership that trusts the process even when a particular decision goes against them.

## How it works (for members)

A member submits an appeal against a specific suspension and waits for a moderator's decision.

1. **Open the appeal.** A suspended member opens their account status page (the link in the suspension email and notification) and finds **Appeal this decision**, tied to the suspension they want to dispute. A banner on every community page also links there: "Your account is suspended. You can read the community, but you cannot post or react until it is lifted. See why and appeal."

![The banner a suspended member sees on the community pages, with the See why and appeal link](../images/member-suspended-banner.webp)

![The account status page showing the reason, the dates and the Appeal this decision form](../images/member-account-status-suspended.webp)

![The same account status page on a phone at 390 pixels wide](../images/member-account-status-suspended-mobile.webp)
2. **Explain the case.** The member writes a message making their case - why they believe the suspension was applied in error, or what has changed.
3. **Submit.** The appeal is recorded with a pending status. The member is told it was received, and the site's administrators are notified that a new appeal is waiting. A member can have only one open appeal per suspension.
4. **Wait for the decision.** The member cannot post while suspended, but the appeal itself is unaffected by the suspension. They are notified once a moderator approves or denies it.

> **Note:** An appeal must reference a real suspension that belongs to the member submitting it. A member cannot appeal someone else's suspension or a suspension that does not exist.

## How it works (for moderators)

Site administrators see pending appeals under **BuddyNext > Moderation > Appeals** in wp-admin, or on the **Appeals** tab of **Community Admin > Moderation** on the front end, and resolve each one with a decision.

1. **Review the appeal.** Open the pending appeal to read the member's message and see which suspension it targets.
2. **Decide.** Approve the appeal (**Approve & lift suspension** in Community Admin) or deny it. Both Community Admin and wp-admin let you add a short optional note with the decision. The member sees it next to the outcome on their Account status page.
3. **Approving lifts the suspension.** When you approve an appeal, BuddyNext lifts the exact suspension that was appealed - the member can post again immediately. Denying the appeal leaves the suspension in place.

> **Tip:** Approving an appeal is the clean way to undo a suspension, because it both records the decision and lifts the suspension in one step - you do not have to separately go and unsuspend the member.

## Good to know

- **Approving an appeal lifts the suspension.** Approval is not just a label change - it clears the appealed suspension so the member can post again. Denial leaves everything as it is.
- **The correct suspension is lifted.** Approval clears the specific suspension the appeal was filed against, even if the member has several historical suspensions on record.
- **Decisions are final and recorded.** Every appeal resolution writes the decision, the reviewer, the timestamp, and any note to the record, so there is always a clear history of how each appeal was handled.
- **A resolved appeal cannot be silently re-resolved.** Resolving an appeal that does not exist fails clearly rather than reporting a false success, so a moderator always knows whether their decision took effect.
- **Appeals are private.** The exchange happens between the member and the moderators - it is not posted to the feed or visible to other members.

## Free vs Pro

The appeals workflow described here - submit, review, approve or deny, and lift-on-approval - is part of BuddyNext free. Pro extends moderation with its own rules and tooling, but the member's right to appeal a suspension and a moderator's ability to resolve it are included in the free plugin.

## What changed in 1.3.1

- **Members are pointed to the appeal.** When a suspended member tries to post, comment, react, follow, connect, join a Space or send a message, the refusal says their account is suspended and gives a **Review your account status** link to the page where they can appeal. This holds in the app and on the site, and for direct messages.

## Related

- [Moderating a Member](03-user-moderation.md) - the suspensions an appeal disputes
- [Moderation Queue](02-moderation-queue.md) - where moderators work reported content
- [Community Roles and Moderators](06-community-roles-and-moderators.md) - who can resolve an appeal
