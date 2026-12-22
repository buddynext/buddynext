# WB Listora

WB Listora is the companion plugin that adds directory listings to your community - businesses, services, places, profiles, anything worth cataloguing. Run it alongside BuddyNext Pro and those listings come to life inside the community: a new listing appears in the feed and in community search the moment a member publishes it, so a directory is not a separate silo but a living part of what members already browse.

Bringing WB Listora into your community needs BuddyNext Pro. The WB Listora plugin works on its own without Pro - you simply will not get the community surfacing described below until Pro is active.

![The BuddyNext Add-ons screen showing WB Listora connected alongside the rest of the Wbcom family, with its listings surfaced in the feed and on profiles](../images/integration-listora.webp)

## Why use it

A directory turns a community into a resource. Members do not just talk to each other - they list the things they offer and find the things they need, all in a place they already trust.

You add WB Listora when you want to:

- Let members publish business, service, or place listings other members can discover.
- Give your community a built-in directory instead of pointing people to an outside site.
- Surface new listings where members already are - the feed and community search - rather than behind a separate menu.
- Add a revenue or membership-perk angle, since featured or premium listings are something members will pay for.

The listings live in WB Listora, which owns the directory, its categories, and its forms. BuddyNext adds a community layer on top so a new listing is seen as it happens.

## How it works (for members)

The directory itself - submitting a listing, browsing the directory, editing or removing a listing - is handled by WB Listora. Members use WB Listora's own screens for those actions. BuddyNext surfaces the activity in the community:

- **A new listing appears in the feed.** When a member publishes a directory listing, BuddyNext posts a feed activity announcing it and linking out to the listing's WB Listora page. Members can see new listings as they scroll the feed.
- **Approved reviews appear in the feed.** When a review of a published listing is approved, a "reviewed a listing" card shows the rating and an excerpt and links to the review. Editing the review refreshes the card. Rejecting or deleting the review removes it, and unpublishing the listing hides its review cards until it is republished. It follows the **Feed** switch and needs WB Listora 2.1.1 or later.
- **Listings are searchable in the community.** Each published listing is added to community search, so a member searching for a business, service, or place finds it alongside people and spaces.
- **A member's listings show on their profile.** BuddyNext adds a Listings panel to the member's profile **Portfolio** tab, so anyone viewing the profile sees what that member has listed (title, category or location, a Verified flag and the rating), linking out to each listing's WB Listora page. On their own profile the member also gets a **Manage Business** button that opens the WB Listora dashboard.
- **Listings come down automatically.** When a listing leaves public view (unpublished, set to draft or pending, or trashed), its feed card is hidden and its search entry removed, so the feed and search only show listings that are actually live. Republishing brings back the same card with its comments. A permanently deleted listing loses its card. Nothing is ever deleted from WB Listora.

> **Note:** Submitting, editing, and managing listings happen on WB Listora's screens. BuddyNext does not replace those - it surfaces the results in the community.

## Setting it up (for owners)

1. Make sure BuddyNext Pro is active. The community surfacing is a Pro integration.
2. Install and activate WB Listora alongside BuddyNext.
3. Set up your directory in WB Listora as usual - the listing form, categories, and submission rules live there.

As soon as both plugins are active, the integration is on and published listings start appearing in the feed and community search. There is nothing you have to fill in.

### Display settings

WB Listora gets a card on the **Integration Settings** screen, with the same switches every integration has:

| Setting | What it does | Default |
|---|---|---|
| Navigation | Whether the Listings panel appears on the profile Portfolio tab, and whether spaces can show a Businesses tab. | On |
| Feed | Whether a published listing posts a feed activity. | On |
| Search | Whether published listings are found in community search. Switching it off also removes the listings already in the search index. | On |

The directory's own behavior - who can list, the categories, the listing fields - is configured in WB Listora, not here. These switches only decide where the results show up inside your community.

## Businesses in a space

Beyond surfacing new listings in the feed and search, WB Listora can run a curated business directory inside a space. A space owner turns it on for their space, members submit a listing they own, and the space team approves it before it appears. It is the same idea as the Media, Files and Events tabs: an optional, per-space surface the owner opts into.

**The Businesses tab (space owner).** The **Businesses tab** is on in every space while WB Listora is active. A space owner can switch it off under **Manage space > Integrations**. A second setting, **Only organisers can submit businesses**, restricts who may submit (default: any member). Nothing else is required; there is no separate provisioning step.

**Submitting (member).** A member has to be a member of the space first. On the Businesses tab, **Add your business** lets them pick one of their own published listings and submit it to the space. With many listings, the picker pages through them. It waits for the team's approval and the message after you submit says **Sent for review**. The space team's own listings skip review: with WB Listora 2.1.1 or later they join the showcase at once and the message says **Added to the space**. **Your businesses in this space** shows the member each listing as **Awaiting review** or **Listed here**. With WB Listora 2.1.1 or later it names every one of them, newest first, up to 50 with a count beyond that; with an older WB Listora, a listing approved long ago may be missing from that list. A member with no listing to pick gets **Add your business** as a link to WB Listora's add-listing page. To keep the review queue usable, a member can have only a limited number of submissions awaiting review in one space at a time (five by default), so no one can flood it.

**Approving (space team).** The space owner, a space moderator, or a site admin sees a review queue on the tab and approves or rejects each submission. Nothing appears in the showcase until the team approves it.

**The showcase.** Approved businesses appear as compact cards - name, one category and location line, a verified badge, rating, owner and image - each linking out to the full listing on WB Listora for the complete detail. The showcase never reproduces the whole listing in the space; it is a directory that sends people to the source. The space team can remove a card at any time.

**Visibility follows the space.** The Businesses tab respects the space's own privacy. An open space's directory is visible to anyone who can see the space; a private or secret space's directory is visible only to its members. The site-wide WB Listora **Navigation** switch (Integration Settings) is the master control: with it off, no space shows a Businesses tab.

**Requirements.** Needs BuddyNext Pro and WB Listora 1.8.0 or newer (the release that added the space-listings storage and its REST endpoints). Without them the Businesses tab simply does not appear, and the rest of the WB Listora integration - feed, search, the profile Listings panel - is unaffected. WB Listora still owns the listings themselves; this feature only decides which of them a space showcases.

If a Space is deleted, its listings stay in WB Listora and their feed cards move to another open Space or the site feed.

## Good to know

- **Listings appear and disappear with their public status.** BuddyNext keys off the listing's WordPress publish status: a listing becomes a feed and search entry when it goes public, and its feed card is hidden and its search entry removed when the listing leaves public view. A permanent delete removes the card. There is no separate approval step to wire - public status is the signal.
- **Turning search off clears the index.** Switching **Search** off does not only stop new listings being indexed - it also removes the ones already there. Nothing is deleted from WB Listora itself; only the community search index is cleared. Switch it back on and listings are indexed again as they are published or updated.
- **The published link is reconstructed so removal matches.** When a listing comes down, BuddyNext rebuilds the same published URL it surfaced, so the right feed and search entry is withdrawn cleanly with nothing left behind in BuddyNext. The listing itself stays in WB Listora.
- **Listing notifications arrive in the bell.** A listing approved, a new review, an owner's reply or a claim result appears in the BuddyNext bell in WB Listora's own words. Members switch each kind in their notification settings under **Listings**. This needs WB Listora 2.2.0.
- **Inert when WB Listora is not installed.** Without the WB Listora plugin, the integration does nothing - no feed activity and no search entries. BuddyNext checks for WB Listora before wiring anything in, so a site without it sees no errors and no empty surfaces.
- **WB Listora owns the data.** All listings, categories, and forms live in WB Listora. BuddyNext reacts to status changes and links out to its pages; it does not store or edit the listings.

## Free vs Pro

The WB Listora community integration is part of BuddyNext Pro. The WB Listora plugin itself is separate and runs on its own, but surfacing its listings inside the BuddyNext community - the feed activity, community search, and the in-space Businesses directory described above - requires BuddyNext Pro. The in-space directory additionally needs WB Listora 1.8.0 or newer.

## Related

- [Integrations Overview](01-overview.md) - how every companion plugin connects.
- [Activity Feed](../community/01-activity-feed.md) - where new listings appear.
- [Search](../community/12-search.md) - where published listings become findable.
- [Member Profiles](../members/01-member-profiles.md) - the profile the Listings panel joins.
- [Spaces overview](../spaces/01-spaces-overview.md) - where the Businesses tab lives, alongside Media, Files and Events.
