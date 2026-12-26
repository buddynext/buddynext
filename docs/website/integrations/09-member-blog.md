# WB Member Blog

[WB Member Blog](https://wbcomdesigns.com/downloads/buddypress-member-blog/) lets your members write and manage WordPress posts from the front end, without ever seeing wp-admin. When it is active, BuddyNext adds an **Articles** tab to every member profile listing what that member has published, and gives the member a route back to the dashboard where they write.

![The Articles tab on a member's profile, listing the posts that member has published from the front end](../images/integration-member-blog.webp)

## Why use it

A community where members only comment is a community with one publisher. Letting members write long-form gives them somewhere to put the thing that does not fit in a post - a tutorial, a trip report, a case study - and gives everyone else a reason to look at their profile.

BuddyNext already carries a published post into the community feed as an article card. What it could not do before was show a member's body of work in one place. The Articles tab is that place: a member's writing, on their profile, next to their discussions and their media.

## What BuddyNext adds

BuddyNext's side of this integration is deliberately small, and deliberately generic.

- **An Articles tab** on each member profile, listing that member's published posts - title, date, excerpt and featured image - each linking out to the post itself. The list is paged, ten posts to a page, and the tab shows a count.
- **The tab shows only where it helps.** The Articles tab appears for members Member Blog lets write, and on any profile that has published articles. A member who can no longer write keeps their published articles on the tab, without the **Write**, **Edit** and **Manage articles** links.
- **An owner route back to writing.** When you are looking at your own Articles tab, you also get **Write a new article** and **Manage articles**, plus an Edit link on each row. **Write a new article** and **Edit** open Member Blog's writing page (Edit opens that post); **Manage articles** opens Member Blog's dashboard.
- **Published posts only.** The tab lists published posts, for the owner as well as for visitors. Drafts, pending and scheduled posts are not listed there; the member finds them in Member Blog.
- **An Article tab in the What's New composer.** Members Member Blog lets write get Post / Article tabs in the main composer; the Article tab opens Member Blog's editor with the typed title filled in. See [Post Composer](../community/02-post-composer.md#writing-an-article).
- **The Articles list follows profile visibility.** A member's articles are shown only to people who may see that member's profile: the profile's visibility setting (everyone, followers or connections) and blocks apply, on the profile tab and through the REST API alike. Someone who may not see the profile gets an empty list, not an error.

The writing page inside the community is called **Write an article**, its tabs are **New article** and **My articles**, and the left rail's You group links to it with the same name.

Everything else stays where it belongs. BuddyNext does not render an editor, does not own a posting form, and does not duplicate Member Blog's dashboard. All writing, editing and submission happens in Member Blog.

### What BuddyNext already did without this

The feed side needs no integration at all. BuddyNext's site tracking publishes an article card whenever a member publishes a post, so member writing has always reached the community feed. That is generic too - it does not know or care whether the post was written through Member Blog, through wp-admin, or through anything else.

The card follows the post. If the post is unpublished, trashed, made private or given a password, its card leaves the feed; publishing it again brings back the same card, with its reactions and comments. Deleting the post permanently removes the card.

A card is created only when a post becomes public. Editing a post that was already public never posts it to the feed as new, even if it never had a card, or an administrator deleted its card. When a member verifies their email address, the 20 most recent articles they wrote while unverified get their cards, with the newest on top.

### Comments stay one conversation

A comment on an article and the same comment on its feed card are kept in step both ways:

- **Moderation on the article reaches the card.** Marking a comment as spam, trashing it, or holding it for approval hides its copy on the card. Approving it again brings the copy back. Deleting it permanently removes the copy.
- **Edits and deletes on the card reach the article.** Editing a comment on the card rewrites the article's comment. Deleting it on the card (as its author, an administrator or a moderator) moves the article's copy to the trash, so the text is no longer public and can still be restored.
- **Replies keep their thread** on both sides.
- **Blocks and suspensions apply.** When an article has a feed card, a comment from a member the author blocked (or who blocked the author) or from a suspended member is refused, as it is on the card. Recent Comments widgets and lists outside BuddyNext are not filtered.

## Setting it up

1. Install and activate **WB Member Blog**.
2. In Member Blog's settings (the Pages tab), map its **Post Page** - the front-end page where members write. BuddyNext reads this first to build the "Write a new article" link, and falls back to the Dashboard Page when no Post Page is set.
3. That is all. The Articles tab appears on member profiles automatically.

The **Articles** card on **BuddyNext > Connect > Integration Settings** has two switches, plus **Articles in Spaces** (see below):

| Setting | What it does | Default |
|---|---|---|
| Navigation | Shows the Articles tab on member profiles and the Article tab in the What's New composer. Turning it off also decides whether author links open the member's profile (they only do while the profile can list the author's posts); see [Member Profiles](../members/01-member-profiles.md). | On |
| Feed | Whether a published post posts an article card in the feed. This works with or without Member Blog. | On |

There is no search switch for this integration.

> **Note:** The tab appears only when Member Blog is active. Without it, members have no front-end way to write, so the tab would be empty for everyone except administrators - and the "Write a new article" link would have nowhere to point.

## What appears on the tab

The tab lists the member's posts in the standard WordPress `post` type, newest first, paginated. If your site teaches BuddyNext about additional post types through the `buddynext_site_tracking_post_types` filter, those appear on the tab and in the feed together - one change, both surfaces.

Everyone, the owner included, sees published posts only. With no posts yet, your own tab says "You have not published an article yet." with a **Write your first article** button.

## Articles in Spaces

Members can write an article for an open Space: the Space gets an **Articles** tab listing its articles, and a **Write for this Space** button for members who may post there. If you want articles on member profiles and in the feed only, turn this off.

Go to **Integration Settings**, open the **Articles** card and switch **Articles in Spaces** off, then save.

- The **Articles** tab in Spaces and every **Write for this Space** button are hidden, and the write form ignores a Space link. A bookmarked `/spaces/your-space/blog/` address simply opens the Space.
- Nothing is deleted. Articles written for an open Space show in the site feed instead; they were already public. Articles written for a private or secret Space stay members-only in that Space.
- Turning it back on restores the Space for every article. The cards are moved in the background in small batches, so a large site is not slowed down.
- The switch shows disabled, with the reason, while WB Member Blog is not active or Navigation is off for the row. The **Articles in Spaces** switch follows the **Navigation** switch on the same card as you click: turn Navigation off and it switches off and disables at once, turn Navigation back on and it returns to the choice you had saved. **Settings > Navigation** shows the Space **Articles** tab as off in Integration Settings.

If a Space is deleted, its articles are not deleted: they stay published and their cards move to the site feed.

This switch is site-wide. Each open Space owner can also switch articles off for their own Space.

### Per Space

Open **Manage space > Integrations** and use the **Articles tab** switch (it appears while WB Member Blog is active). It is on by default for every Space.

- Off means the same as the site-wide switch, for that Space only: no **Articles** tab, no **Write for this Space** button, and the write form ignores that Space. Other Spaces are not affected.
- Nothing is deleted. Articles already written for the Space show in the site feed, and turning the switch back on restores them. They move in the background and no notifications are sent.
- Only the Space owner can change it. The switch is disabled with the reason when the site admin has articles in Spaces off, and for private and secret Spaces, which do not have an Articles tab. The choice you saved is kept if the Space's type changes, or if the plugin is switched off for a while.
- A Space with no articles shows one **Write for this Space** button, not two. An article started from **Write for this Space** keeps its Space when the member reopens its autosaved draft later.

## Held accounts

A suspended member, or a member whose sign-up is still awaiting approval, cannot delete articles, and cannot upload images or add categories through Member Blog. Their existing articles stay as they are.

## Pro

Neither BuddyNext Pro nor WB Member Blog Pro is required. The Articles tab works with BuddyNext free and Member Blog free. Both Pro plugins add their own features on their own surfaces; none of them are involved in this tab.

## Related

- [Integrations Overview](01-overview.md)
- [Activity Feed](../community/01-activity-feed.md) - where article cards appear
- [Member Profiles](../members/01-member-profiles.md) - the profile tabs this joins
