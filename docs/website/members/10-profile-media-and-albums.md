# Profile Media and Albums

Every member profile has a Media tab where members upload their own photos and videos, choose who can see each one, and group them into albums. It turns a profile from a single header image into a personal gallery - a place a member can show their work, their trips, or whatever they want the community to see.

![Media tab on a member profile with the upload area and the member's photos and videos](../images/profile-media.webp)

## Why use it

A profile with a real gallery behind it reads as a real person with a real story. When a member can post a set of photos from an event, a portfolio of their work, or a short video, other members have a reason to visit the profile, follow, and start a conversation. A community where members share media feels alive and personal in a way that text alone never does.

For the member, the Media tab is the one place they fully control what they show and who gets to see it. They can keep some photos open to everyone, share others only with the people they have connected with, and keep a private set just for themselves. Albums let them organize all of that into named sets - "Summer trip," "Portfolio," "Behind the scenes" - instead of one long unsorted wall.

For the site owner, member media is some of the most engaging content a community can have. It gives people a reason to come back, and because every upload carries its own privacy choice, members stay in control and the owner does not have to police a free-for-all.

## How it works (for members)

The Media tab appears on your profile with two views you can switch between at the top: **Media** and **Albums**.

### Uploading photos and videos

Open the **Media** view on your own profile. Use the upload control to pick one or more photos or videos from your device. Each file uploads and appears in your gallery right away, newest first. The grid handles photos and videos together, and videos show a preview frame so the gallery stays tidy.

Your gallery is paginated, so even a member with hundreds of items loads quickly - more media loads as it is needed rather than all at once.

### Choosing who can see each upload

When you upload, you choose the audience for that media:

- **Public** - anyone who can see your profile can see it.
- **Followers** - only the people who follow you.
- **Connections** - only the people you have connected with.
- **Only me** - private, visible to you alone.

To change it later, open the photo or video, choose **More actions**, then **Edit**. The **Privacy** list there offers the same audiences (it reads Everyone, Logged-in Members, Followers Only, Connections Only and Only Me, and with MediaVerse Pro adds Specific People). Choose **Specific People** and a search box appears: type a name, press each member you want to add, then **Save changes**. Only those members can open the photo or video, and only you and the site's moderators see who is on the list. A change that is refused shows a message instead of closing the panel.

If the site owner has turned off **Allow Users to Set Privacy** in MediaVerse's settings, members are not offered a choice: the upload tray, the Edit panel and the album form each say so, and everything takes the site's default privacy. A post with photos or videos follows the same rule: it is never shown to more people than that default, whatever audience was picked for the post. A member can still choose a smaller audience.

The choice is enforced everywhere the media is shown. Anything you mark as private stays out of other people's view of your profile entirely - it does not appear greyed out or hidden behind a lock, it simply is not there for anyone but you. When someone visits your profile, the media count and the grid they see reflect only what they are allowed to see.

### Reporting media, and blocking the member who posted it (1.0.8)

Opening a photo or video shows it full-screen in the lightbox. Its title and description, when set, show in the panel beside it, and an edit appears there as soon as you save. Alongside Save, Share, and Download, the lightbox now carries two safety controls for media that is not yours:

- **Report** - flags the media to your moderators. You pick a reason (spam, harassment or hate speech, nudity or sexual content, violence or graphic content, copyright infringement, or other) and can add a short note. The report lands in the media moderation queue your moderators already work.
- **Block** - blocks the *member* who uploaded it, not the file. This is the same block described in Blocking and Muting: it cuts interaction both ways.

Both controls are hidden on your own media (nobody reports themselves) and for logged-out visitors. Until 1.0.8 there was no way at all for a member to report a piece of media on a BuddyNext site, because BuddyNext's lightbox replaces the media page MediaVerse would otherwise show.

### Removing your own media

You can delete any item you uploaded: open it and choose **More > Delete**, or use the **Remove** button on its tile in your Media tab. Deleting a photo or video takes it off the site's pages for everyone. If the item was also in one of your albums, it is removed from the album view too - you stay in control of every copy. Both move it to the trash, where the file itself is kept until an administrator deletes it, so someone who already has its direct link can still open it. It also leaves the post it was shared in, and a post with no other media is hidden. A site administrator can restore the item from **WPMediaVerse > Media**, and the post comes back with its text and comments. The confirmation says so before you agree.

### Using a photo as your profile photo or cover

Open one of your own photos, choose **More actions**, then **Use as profile photo** or **Use as cover photo**. The profile photo opens the crop window and the cover opens the reposition window, the same ones Edit Profile uses. Apply saves it and the page shows a confirmation. If the photo cannot be opened, a message says so and nothing changes. The choices appear only on photos you uploaded, never on someone else's, whoever can edit them.

### Creating and managing albums

Switch to the **Albums** view to group your media into named sets.

- **Create an album.** Use **New album**, give it a name (a description is optional), and pick who can see it - Public, Members, or Only me. The album appears as a card in your Albums view.
- **Add media to an album.** Open an album and use **Add media** to pick items from your gallery. Tap the photos and videos you want, then confirm, and they are added to the album.
- **Set a cover.** Choose any item in the album as its cover image so the album card shows the picture you want people to see first.
- **Reorder.** Drag the items in an album into the order you want them shown, or use the arrow buttons on an item with a keyboard or on a phone.
- **Rename and edit.** Open an album and use **Edit** to change its name, description, or who can see it at any time.
- **Delete an album.** Removing an album clears the album itself - the photos and videos inside it stay safe in your media gallery, they are just no longer grouped together.

When someone else views your Albums, they only see the albums they are allowed to see. A private album does not appear in the list for anyone but you, and there is no way for someone to stumble onto it by guessing a link.

![Avatar & Cover settings - sizes, defaults, and moderation](../images/admin-avatar-cover.webp)

## Setting it up (for owners)

Profile media and albums need the **MediaVerse** companion plugin active. MediaVerse provides the storage and processing behind the scenes - it handles the actual file uploads, generates the preview images, and stores each item's privacy setting (see MediaVerse). Once it is active, the Media tab appears on member profiles automatically; there is nothing else to switch on.

If MediaVerse is not active, the Media tab simply does not offer uploads, and the rest of the profile keeps working normally - nothing breaks.

The audience choices members see (Public, Followers, Connections, Only me for individual media, and Public, Members, Only me for albums) work out of the box and need no configuration.

Media reporting is on by default, and the site owner can turn it off in MediaVerse's settings. Reports from the lightbox go into MediaVerse's own media report queue, which is where your moderators already review reported media. BuddyNext does not keep a second, separate queue for it.

## Good to know

- **MediaVerse is required.** The Media tab, uploads, and albums all rely on the MediaVerse companion plugin being active. Without it, members will not see the upload option.
- **Privacy is enforced on read, not just on display.** A private photo or a private album is genuinely hidden from everyone but you - it is filtered out before the page is built, both on the website and in any connected app, not just visually removed.
- **Deleting an album keeps your photos.** Removing an album never deletes the media inside it. The items stay in your gallery; only the grouping goes away.
- **You can only manage your own media.** Members upload, organize, and remove only their own photos, videos, and albums. Site administrators can moderate media when they need to, but no ordinary member can touch another member's gallery.
- **Report and Block never appear on your own media.** They show only when you are signed in and looking at someone else's photo or video. If media reporting has been switched off for the site, the Report button is not drawn at all, rather than shown and then refusing to work.
- **Galleries are built for big profiles.** The media grid, the album list and the pictures inside an album load a page at a time, so a profile with a very large gallery stays fast. Every item stays reachable: **Load more** under the grid (then **Older media**), **Load more albums** under the album list, and **Load more photos** inside an open album.
- **Album titles show as typed.** Apostrophes and dashes in an album title show as you typed them, and a long title on a phone no longer makes the album grid scroll sideways.

## Free vs Pro

Everything on this page - uploading photos and videos, per-item privacy, and the full set of album actions (create, add and remove media, set a cover, reorder, rename, change privacy, and delete) - is part of BuddyNext free, as long as the MediaVerse companion plugin is active.

## Related

- [MediaVerse](../integrations/02-wpmediaverse.md) - the companion plugin that stores and processes media
- [Blocking and Muting](08-blocking-and-muting.md) - the block action available in the media lightbox
- [Reporting Content](../moderation/01-reporting-content.md) - where reported media lands for moderators
- [Space Media and Albums](../spaces/10-space-media-and-albums.md) - the same gallery inside a space
