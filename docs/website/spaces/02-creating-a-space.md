# Creating and Managing a Space

A space is a community area inside your site - a place with its own feed, members, and rules. Members create and run spaces from the front end; owners and moderators manage them in place. This page covers creating a space, editing it, archiving and restoring it, deleting it, transferring ownership, and building sub-spaces.

![Spaces directory where members browse spaces and use the Create button to start a new one](../images/spaces-directory.webp)

![The Create a space form - name with an auto-derived slug, type, category and description fields](../images/space-create-form.webp)

![Spaces - Settings admin tab with the new-space defaults](../images/admin-spaces-settings.webp)

## Why use it

A single shared feed works when everyone is interested in everything. As a community grows, that stops being true. Spaces let people gather around a topic, a team, a course cohort, a region, or any other shared interest, so conversation stays focused and members only see what they signed up for.

Letting members create spaces is what makes a community grow. When a member can spin up a space for their book club, their city, or their project in a few seconds, the community fills itself with active corners you never had to plan. Each new space brings its creator's friends and followers in with it. This is how the large social platforms scale - the platform supplies the tools, the members supply the communities.

There are times to restrict creation. If you run a curated or brand-controlled community where every space should be official, or you are fighting low-effort or duplicate spaces, you can limit creation to admins only and cap how many spaces each member may own. Start open to grow, tighten later if you need to. Both controls live in the owner settings below.

## How it works (for members)

### Creating a space

Members create a space from the Spaces directory using the Create button. The create form collects:

- **Name** - the display name, up to 100 characters. Required.
- **Web address** - the last part of the space's link. Leave it blank and it is made from the name. It must be unique; if it is already in use, you are asked for a different one.
- **Description** - a short summary shown on the space card and home, up to 160 characters.
- **Type (visibility)** - how people find and join the space. See the three types below.
- **Category** - the directory category the space is filed under, so people browsing by topic can find it. Optional.
- **Parent space** - only shown when sub-spaces are allowed. Leave it on top level for a normal space, or pick a space you manage to nest this one under it.

After the space is created, the creator becomes its owner and the first member, and can open the space settings to add an avatar and a cover image.

### Space types

The type sets who can see the space and how people join it.

| Type | Who can see it | How people join |
|------|----------------|-----------------|
| Open | Anyone, listed in the directory | Join instantly, or by request if the owner requires approval |
| Private | Anyone, listed in the directory | Request to join, owner or moderator approves |
| Secret | Hidden from the directory and non-members | Invite only |

A member joining an open space becomes active immediately, unless the owner has switched on "Require approval to join" in the space's Permissions settings - a control offered on open spaces only. Joining a private space always creates a pending request the owner or a moderator approves or declines. A secret space does not appear in the directory at all and can only be joined through an invite.

### Avatar and cover

From the space settings, the owner uploads:

- **Avatar** - the square image that represents the space across the directory and feed.
- **Cover** - the wide banner image shown at the top of the space home. Choosing a cover opens a window to drag the picture to the part you want shown and zoom in. The cover is 4 wide to 1 high (for example 1600 x 400 pixels), and the page shows exactly what you framed.

Both replace the previous image when re-uploaded. With a cover already set, **Reposition** opens the same window on the current picture; Apply saves the new framing at once, without uploading the picture again. The owner and the space's moderators can do this.

The cover on the space home carries the same controls for the owner and moderators: **Edit cover** picks a new picture and frames it before it uploads, and **Reposition** (once a cover is set) reframes the current one. In the space settings, Reposition sits next to Upload image and Remove. A replacement cover that arrives without a framing starts centred, not with the old picture's framing.

### Editing a space

The owner (and site admins) edit a space from its own settings screen. Settings are grouped into panels: General, Privacy, Permissions, Members, Moderation, Integrations, Notifications and a Danger zone, plus an Invite link tab and, when other plugins add space fields, a Custom fields tab. From here you can rename the space, change its description, **location** and house rules, set a brand colour, choose which tab the space opens on, change its type, move it to a different category or parent space, swap the avatar or cover, set who can post and who can invite, turn on the [Space chat](../pro/30-space-chat.md) (Pro), add the space's own banned words, switch the Discussion, Media, Files, Leaderboard and Articles tabs on, and reach the ownership transfer and delete actions. Moderators can open the screen too, but they can only change the moderation settings (join approval, banned words and the new-member notification default). The rest is owner-only.

A save bar sits at the bottom of every tab that has a settings form, so **Save** is always within reach, even before you change anything. **Cancel** and **Unsaved changes** appear only after an edit. The Members, Invite link and Danger zone tabs have no form and no save bar. The space icon's **Upload** and **Remove** buttons sit side by side beside the preview.

The space header has one **Manage** button. It opens the space's own page with member, request and report counts, and leads to its members, settings and moderation. Owners, moderators and site administrators see it.

The **Integrations** panel lists the Discussion, Media, Files, album, Events and Listings switches for the plugins you have active. If the site administrator turned an integration off for the whole site (**Integration Settings > Navigation**), its switches show as disabled with "Turned off for the whole site by the site admin." Your choice for the space is kept for when the integration is turned back on. The Media, Files, Leaderboard, Events and Listings tabs are on by default in every space while their plugin is active.

### Archiving and restoring

Archiving freezes a space without destroying it. An archived space stays viewable to its members but is closed to new posts, comments, reactions, poll votes and joins. Its photos take no new comments or reactions either; sharing and saving still work. Its sub-spaces are frozen with it and open again when you restore it; a sub-space you archived yourself stays archived. This is the safe option for a community that has gone quiet but whose history you want to keep. The owner or a site admin can restore an archived space back to active at any time, which reopens it for posting. After you archive or restore a space, BuddyNext shows a short confirmation message so you know the change took effect.

> **Tip:** Archive before you delete. Archiving is reversible and keeps every post and member; deletion is permanent.

### Deleting a space (what cascades)

Deleting a space is permanent and removes everything tied to it. When a space is deleted, BuddyNext removes:

- Every post in the space, and each post's reactions, comments, bookmarks, shares, hashtag links, poll data, and feed entries.
- Every membership record, including the owner.
- The space's reports, moderation log entries, and member bans.
- The space itself.

Content that belongs to a companion plugin is not BuddyNext's to delete, so deleting a space hands it to the plugin that owns it:

- **WPMediaVerse:** the space's albums are deleted through MediaVerse's own delete, with MediaVerse's permission rules, and the files in the space's drive are moved to the MediaVerse trash. Anything MediaVerse refuses stays in MediaVerse, closed off from the deleted space.
- **Jetonomy:** a forum BuddyNext created for the space is removed through Jetonomy's own delete. A forum an owner linked from elsewhere is hidden and locked but kept, and a forum that belongs to a course is left as it is.
- **Eventonomy:** BuddyNext tells Eventonomy, which closes the events homed in the space.
- **Member Blog and Listing plugins:** articles and listings stay where they are, and their feed cards move to the site feed or another open space.

Sub-spaces are **not** deleted. If the space you delete is a parent, each of its sub-spaces is kept and moved up to the top level, becoming an independent space with all of its own members and posts intact - rather than being removed or left pointing at a parent that no longer exists. Each sub-space owner other than you gets one notification (bell and email, following their notification settings) saying their sub-space is now a top-level space, and whether it arrived archived because they are at their limit.

Only the owner or a site admin can delete a space.

> **Warning:** Deletion cannot be undone. There is no trash or restore for a deleted space. Use archive if you might want it back.

### Transferring ownership

A space has exactly one owner. The current owner (or a site admin) can transfer ownership to another member of the space. After the transfer, the new member is the owner and gains the owner's full control over the space; the previous owner stays a member unless they leave. Transfer is the right tool when a founder steps back or hands a space to a new lead.

If an owner's account is deleted or removed from the site (including a GDPR erasure) before they transfer ownership themselves, the space is never left ownerless: it automatically passes to that space's longest-serving active moderator. If the space has no moderator, it falls to a site administrator instead. In the rare case neither is available, the space is flagged internally as needing an owner rather than left pointing at a deleted account; a site administrator can transfer it to a member once one is available, since admins can manage any space regardless of their own role in it.

### Sub-spaces

A space can contain sub-spaces - child spaces nested one level under a parent. This suits a parent community that needs dedicated rooms, for example a "Design" parent with "UI", "Research", and "Branding" sub-spaces under it. Only someone who manages the parent space can add a sub-space to it. Nesting is limited to two levels (a parent and its direct children); a sub-space cannot itself have sub-spaces. The owner settings below control whether sub-spaces are allowed at all and how many a single parent may have.

A sub-space is never more open than its parent. Under a Private parent it can be Private or Secret; under a Secret parent it is Secret. The forms only offer the types that fit. When you make a parent space more private, any sub-space that is more open changes with it, and each change is written to the moderation log. Opening the parent again does not open its sub-spaces: you choose that for each one.

A parent space shows how many sub-spaces it has, but the number only counts the sub-spaces a given viewer is allowed to see. If a parent contains a secret sub-space that someone cannot access, that sub-space is left out of the count for them - so no one learns about a hidden room from the total.

## Setting it up (for owners)

> **Note:** Space creation is a front-end action by design. The admin Spaces page (BuddyNext > Spaces) is for managing and moderating existing spaces and categories - listing, deleting, and category management - not for creating spaces. Members create spaces from the Spaces directory.

These settings live under the plugin's Spaces settings. They set the platform-wide rules and the defaults that every new space starts with.

| Setting | What it does | Default |
|---------|--------------|---------|
| Who can create spaces | Set under **People > Roles & Capabilities** (the **Create spaces** row); this tab links there. Set it to admins to run a curated, official-spaces-only community. | Any member |
| Maximum spaces per member | The cap on how many active top-level spaces one member may start. Archived spaces and sub-spaces do not count toward it: sub-spaces follow Maximum sub-spaces per parent. Moving a sub-space to the top level, restoring an archived space, or receiving one by transfer counts as starting one, and deleting a parent is refused while your own sub-spaces would put you past the limit. Another member's sub-space that would put them past it becomes a top-level space archived, so nothing is lost and they can restore it once under the limit. Untick the box for no limit. | 0 (unlimited) |
| Allow sub-spaces | Whether members may nest a space under a parent space. Turn off to keep every space top-level. | On |
| Maximum sub-spaces per parent | The cap on how many sub-spaces a single parent space may contain. Untick the box for no limit. | 0 (unlimited) |
| Default visibility for new spaces | The type a new space starts with (Open, Private, or Secret). Owners can still change it per space. | Open |
| Default category for new spaces | The category a new space is filed under when the creator does not pick one. | None |
| Space directory columns (desktop) | How many space cards appear per row in the directory on desktop. A fixed value (2, 3, or 4) caps the row and still steps down on tablet and mobile; Auto fits as many as the width allows. This control lives on the General settings tab, not the Spaces tab. | 3 columns |


### Managing spaces in the admin

The admin Spaces page has two sections: a Spaces list and Categories. The Spaces list shows every space with its type, member count, and archived state, and lets you delete spaces (individually or in bulk) and open a space's own settings to manage it. The Categories section is where you build and order the directory categories - see Space Categories.

## Choose which tab a space opens on

By default a space opens on its Feed. You can change the starting tab - the tab bar itself (which tabs, their labels and order) stays the same for every space; only the tab a visitor lands on can differ.

**Site owner (all spaces).** A space opens on the first tab in your **Settings > Navigation > Space Tabs** order that the visitor can see. Move **About** to the top of that list and every space opens on About; the tab bar and the landing tab always agree. There is no separate switch - the Navigation order is the site-wide default.

**Space owner (one space).** In a space's **Settings > General**, the **"Space opens on"** control lets the owner pick a different starting tab for that space alone. The choices are the tabs that space has turned on, including tabs added by add-ons. Leave it on **Site default** to follow the site-wide order. Links to a specific tab or post (for example a shared `/spaces/{slug}/members/` URL or a post permalink) are never affected.

The optional **Location** (for example "Bollington, Cheshire, UK") is plain text, up to 100 characters, shown on the About tab and matched by the Space search, so a member who searches for a place finds the Spaces there. There are no place pages and no distance search; it is a search aid.

A non-member who opens a private space always lands on **About** - its description, rules and the Join button - rather than a locked Feed.

## Good to know

- A space always has at least one owner; the owner is also the first member.
- A member who hits their per-member space cap cannot create another until they delete or archive one (or you raise the cap).
- Slugs must be unique across all spaces. The create form rejects a taken slug and asks for a new one.
- Names are capped at 100 characters and descriptions at 160 characters.
- Secret spaces never appear in the directory and are unreachable except by invite, so a secret space with no invites stays invisible.
- Archiving and deleting are separate actions: archive freezes, delete destroys. Only archive is reversible.

## Free vs Pro

Creating, editing, archiving, restoring, deleting, transferring, sub-spaces, and all the settings above are part of the free plugin. Space membership plans and paid access to a space are part of the membership and monetization features in Pro.

## Related

- [Space Types and Privacy](03-space-types-and-privacy.md) - the type you pick when creating a space
- [Managing Space Members](04-managing-members.md) - running the roster once the space exists
- [Space Categories](08-space-categories.md) - the categories a new space can be filed under
