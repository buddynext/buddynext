# MediaVerse

MediaVerse is the companion plugin that brings private messaging and richer media to your community. Turn it on, and members can message each other one to one and attach photos and other media to their posts and conversations - all without leaving BuddyNext.

![BuddyNext private messaging powered by the MediaVerse companion plugin](../images/direct-messaging.webp)

![BuddyNext admin Platform Add-ons tab showing the MediaVerse companion](../images/admin-integrations.webp)

BuddyNext is the social layer your members already know; MediaVerse is the messaging and media engine working quietly underneath it. Because BuddyNext presents that engine through its own screens, sending a message or sharing a photo feels like a native part of the community, not a second plugin.

## Why use it

A community without private messaging is missing the most basic way for members to talk one to one. Members expect to message someone the way they would on Facebook or LinkedIn, and to share an image as easily as they share text. BuddyNext provides the front end for both, but the actual message store and media library live in MediaVerse.

For a community owner, this means messaging is a one-step add-on rather than a separate build. Install the companion, and a Messages area, a Media link, and media attachments all appear inside the community, wired to BuddyNext's own notifications, blocking, and privacy rules. For members, it means they can start a conversation, share a photo, and get notified about replies without ever touching a second plugin's interface.

The real scenario it solves: someone wants to follow up privately after seeing a post, send a quick question, or share an image with another member. None of that is possible until the messaging engine is present. MediaVerse is what turns BuddyNext from a public feed into a place where people can also talk privately.

## How it works (for members)

Once MediaVerse is active, these become available to members inside BuddyNext:

### Direct messages

Members can open a private conversation with another member and exchange messages. The full member experience - opening a conversation, the inbox, message requests, and unread counts - is covered in Direct Messaging. New messages raise a BuddyNext notification (bell and email, according to each member's preferences), with no duplicate notice from the engine.

### Media in posts and messages

With the companion active, members can attach photos and other media to their activity posts, and media can be shared inside conversations. Media opens in a built-in viewer for reactions and comments, all rendered as part of the BuddyNext feed rather than a separate media interface.

A public upload made directly in MediaVerse also posts a shared-media card to the activity feed. It is deferred by a couple of minutes and de-duplicated, so a photo added through the BuddyNext composer never posts twice. Private uploads never post. The owner can stop these cards with the **Feed** switch on the Media row in Integration Settings.

The **Media** tab of community search lists posts with media and MediaVerse items whose title or description match, including photos that were never posted. Each member sees only the items MediaVerse lets them see: public and members items, their own, and followers-only or friends-only items of people they follow or are friends with.

Feed posts follow their photos. Trash a photo in MediaVerse and a post with nothing left to show leaves the feed; restore it and the same post comes back with its reactions and comments; delete it permanently and the post is removed rather than left empty. A post with several photos keeps the ones that remain.

### Reporting media, and blocking an uploader

The media viewer (the full-screen lightbox a member gets when they click a photo or video) has Favorite, Share, and Download buttons, plus a **More** (three dots) menu. Two safety controls sit in that menu:

- **Report** - sends the media to moderators for review. It only appears while media reporting is on (see below).
- **Block** - blocks the member who uploaded it. This blocks the *person*, not the file, and it is BuddyNext's own block, exactly the same as blocking someone from their profile.

Both are hidden on your own media. The same menu also offers **Edit** where the viewer may edit the item, **Delete** for the person allowed to delete it, and **Remove from space** for a space owner or moderator looking at media on a space drive.

- **Delete moves to the trash.** The viewer's **Delete** and the **Remove** on a media tile do the same thing: the item goes to the trash and can be restored, under one rule and one message. A post whose only media was that item is hidden until you restore it. Nothing is deleted for good from here.
- **Downloads follow the site switch first.** Photos, video and audio can be downloaded only while **Allow Downloads** is on in MediaVerse's **Display** settings. With it off, nothing can be downloaded and the viewer's **Edit** panel has no download box at all. With it on, the **Edit** panel offers **Allow downloads** for that one item, which takes effect as soon as you save, with no page reload, in the viewer and on every tile of that item on the page. Turning it off removes the **Download** button and the player's download option. Audio and video players also lose the right-click menu. The hint under the box says it cannot stop someone who can play or see the file from saving or recording it, so treat it as a deterrent.

This matters more than it looks. The bridge sends the standalone media page back to the post the media came from, which is what keeps a member inside the community rather than bouncing them into a separate media plugin's page. That page happened to be the one carrying MediaVerse's own Report button - so without these controls, a BuddyNext community would have had no way at all for a member to report a photo. The lightbox is the media viewer on a BuddyNext site, so the controls belong there.

### Media link in the sidebar

A **Media** link appears in the BuddyNext left navigation rail for logged-in members, in the personal group with Profile and Bookmarks. It opens the member's own profile Media tab, where they browse their photos, videos and albums (see Profile Media and Albums). Guests do not see it. The owner can hide it with **Navigation** on the Media row in Integration Settings.

### Stories on the home feed

With MediaVerse Pro and its **Stories** setting on, a stories bar sits at the top of the home feed, above the composer. It starts with **Your story**, then one avatar per person the member follows who has a live story. Stories last 24 hours. A member adds one from the **Your story** tile, or ticks **Also add to my story** in the composer when posting a public photo or video from the home feed. A story is not also posted to the feed, and when it expires the post it came from keeps its photo. Guests, spaces and profiles do not show the bar, and with Stories off nothing is added to the page.

### Files in spaces and on profiles

BuddyNext shows the Files screens for spaces and profiles. MediaVerse Pro holds the files and applies the rules. Members can **Upload** a file or **Link** an existing one in a space's Files tab, and space owners and moderators manage the folders. A space owner turns the Files tab on under **Manage space > Integrations**. See Space Media and Albums for the full walkthrough. Files need MediaVerse Pro; without it the Files tab is not offered.

Files are documents, a separate flow from photos, video and audio, with their own download setting: **Allow document downloads** under MediaVerse Pro's **Documents** settings (on by default). Media's **Allow Downloads** switch and the per-item box do not apply to them. Anyone who may open a file can download it while that setting is on; the file's owner and site moderators always can.

## Setting it up (for owners)

### Install the companion (1-click)

MediaVerse installs from inside BuddyNext - no manual upload or plugin search.

1. Go to **BuddyNext > Connect > Add-ons**.
2. Find the **MediaVerse** card. Its description reads "Direct messaging, media galleries, and social feeds."
3. Select **Install free**. BuddyNext pulls the plugin from the Wbcom store and installs it for you. The card then shows **Connected**.

If the plugin is already installed but switched off, the card shows an **Activate** button instead. The status badge tells you which state you are in: Connected, Installed, activate, or Not installed.

> **Note:** The 1-click install needs a site administrator with permission to install and activate plugins. If you do not see the **Install free** button, your account does not have that capability.


### What becomes available once active

The moment MediaVerse is active alongside BuddyNext, the bridge between them attaches automatically. There is nothing further to configure for basic messaging - the engine's standalone messages page and notifications step aside so BuddyNext owns the experience. Members get direct messaging, media in posts, the Media sidebar link, and MediaVerse's chat bubble on every page, which opens the same conversations as BuddyNext Messages.

To show, hide or move the chat bubble, go to **MediaVerse > Settings > Messages**.

Messages are switched on or off in MediaVerse (**MediaVerse > Settings > Social > Messages**, "Turn on private messages"). When they are off, the **Direct messages** row under **Settings > Features** offers a one-click **Turn on** (or **Install MediaVerse** if it is missing), and the setup checklist has a **Turn on messages** step that completes once messaging is on. **Settings > Features** shows whether Direct messages are on and links to that setting, and **Settings > General > Direct Messaging** shows the current "Who can message members" level with a **Change in MediaVerse** button. With Messages off, the Messages page, the Message buttons and message notifications are hidden, and stored conversations are kept for when you turn it back on.

Who can message whom is MediaVerse's own rule: the site-wide level set there, which members can keep or tighten in their BuddyNext privacy settings, plus BuddyNext's blocks (see Direct Messaging and Blocking and Muting).

Under **Integration Settings**, the Media row has two switches: **Navigation** (the Media link and profile Media tab) and **Feed** (cards for public uploads), plus an **Albums** sub-tab switch. Direct messaging does not depend on these switches. The Media **Feed** switch stops only the automatic cards for uploads. Members can still attach documents to posts, and their document posts keep showing.

@handles work in MediaVerse mentions and document shares too: a member's custom profile handle resolves to the right community member (needs MediaVerse 2.6.3 or later).

One BuddyNext setting does apply to media, on **Settings > General**:

**Media links** decides where a link to a photo or video takes the viewer. Members post media as activity updates, so there are two sensible destinations:

| Choice | What happens |
|---|---|
| Open the activity it was posted in (default) | A media item's own `/media/` page redirects to the post it was shared in. Media is never exposed as a separate public URL, and viewers stay in the feed where the comments and reactions are. An item that was never posted opens on its owner's Media tab; with the Media tab switched off it goes to the Explore page instead. |
| Open a dedicated media page | Each item keeps its own standalone page, which suits gallery-style sites where the image is the destination rather than the conversation around it. |

Notifications follow the same choice: a notification about a comment or favourite on a photo, video or audio file opens the post it was shared in (or the item on its owner's Media tab when it was never posted), or the media page when you pick the dedicated page.

The setting is only available while MediaVerse is active - without the companion there is no media page for it to control, so it appears switched off.

**Media reporting is on by default.** Members can report a photo or video from the viewer. MediaVerse owns this setting: to turn it off, untick **Member Reporting** under **MediaVerse > Settings > Moderation**. The Report button then disappears from the viewer rather than failing when a member taps it. Blocking an uploader is unaffected either way, because that is BuddyNext's own feature.

**Where media reports go.** They appear in both places: MediaVerse's own review queue (**MediaVerse > Moderation**) and **BuddyNext > Moderation > Reports**. Closing a report in one closes it in the other, so your moderators can work from either.

## Good to know

- **Deleting a space.** BuddyNext hands the space's media to MediaVerse. Albums are deleted through MediaVerse's own delete, so MediaVerse's permission rules decide, and an album MediaVerse keeps is simply closed on every community page. Photos, videos and audio on the space drive are moved to the MediaVerse trash, where they can be restored until MediaVerse's own trash purge removes them. Deleting a member removes their community data, while their messages and uploads are exported and erased by MediaVerse's own privacy tools.
- **Blocking is honored at the messaging layer.** If a member has blocked someone, that person cannot send them a direct message - the block is checked and the send is refused before any message is stored. This is the single enforcement point for message blocking, so it holds regardless of how the message was started. Site administrators are the one exception, so staff can always reach members. Message text also goes through BuddyNext's banned-word moderation before it is sent.
- **Muting and restricting are respected too.** If a member mutes or restricts another member rather than fully blocking them, an incoming message is still stored but does not interrupt the recipient - no bell notification, no feed signal.
- **No duplicate notifications.** Because BuddyNext owns the notification path, MediaVerse does not raise its own competing notifications for new messages, new followers, media comments or favorites, and sends no activity emails of its own while BuddyNext is active. Members get one clean notification in the BuddyNext bell. Reactions are bell-only: there are no reaction emails or digest.
- **Inert when not installed.** If MediaVerse is not active, BuddyNext simply has no messaging or media features - there is no error, no broken Media link, and no leftover Messages area. Installing the companion is what turns them on.

## Free vs Pro

The free MediaVerse companion gives BuddyNext everything described above except Files and Stories: member-to-member direct messaging, media in posts and conversations, and the Media sidebar link.

MediaVerse Pro extends the messaging engine with:

- **Read receipts** - see when a message has been read.
- **Group messages** - conversations with more than two members.
- **Real-time delivery** - messages arrive live without waiting for a refresh.
- **Files** - the document library behind the Files tabs on spaces and profiles.
- **Stories** - 24-hour stories in a bar at the top of the home feed.

These are engine-level upgrades. Activating MediaVerse Pro lights them up inside the same BuddyNext messaging experience; you do not change anything in BuddyNext itself to use them.

## What changed in 1.3.2

- **Chat bubble on every page.** MediaVerse's chat bubble now shows for signed-in members, with the same conversations and unread count as BuddyNext Messages. To show, hide or move the chat bubble, go to **MediaVerse > Settings > Messages**.

## What changed in 1.3.1

- **Pending review is shown.** A photo, video or file that is held for moderation shows a **Pending review** label to its owner and to moderators, in the feed, on the post page, on profile and Space Media tabs, in the lightbox, on Explore and in direct messages. Everyone else sees nothing until it is approved. A file sent in an open message thread shows the label after a reload.

![A photo held for review on its post page, with the Pending review label on the photo](../images/media-pending-review.webp)

## Related

- [Integrations Overview](01-overview.md) - how every companion plugin connects.
- [Direct Messaging](../messaging-notifications/01-direct-messaging.md) - the member messaging experience this engine powers.
- [Blocking and Muting](../members/08-blocking-and-muting.md) - the rules that decide who can message whom.
- [Profile Media and Albums](../members/10-profile-media-and-albums.md) - where shared media appears on profiles.
- [Space Media and Albums](../spaces/10-space-media-and-albums.md) - the Media and Files tabs inside a space.
