# Direct Messaging

Direct messaging lets two members hold a private 1:1 conversation away from the public feed. BuddyNext provides the inbox, the conversation view, and the privacy controls; the messages themselves run on the MediaVerse companion plugin, which is the messaging engine.

![BuddyNext direct messaging inbox listing private conversations](../images/direct-messaging.webp)

![A BuddyNext direct message conversation thread between two members](../images/dm-thread.webp)

![BuddyNext admin Platform Features tab where direct messaging is toggled on](../images/admin-features.webp)

## Why use it

Public feeds and comments are for the whole community. Some conversations are not. A member who wants to ask a private question, follow up on a shared interest, or talk to someone one-on-one needs a private channel, and a community without one pushes that traffic off to email or another app.

Direct messaging keeps those conversations inside your community. For members it is the difference between "I had to track down their email" and "I just messaged them." For owners it raises the value of belonging: people stay because the relationships they build are usable, not just visible. It also stays under your community's rules, because the same blocking and privacy controls that govern the rest of the site govern who can reach whom in a private message.

> **Note:** Direct messaging needs the MediaVerse companion plugin to work. BuddyNext renders the inbox and the privacy controls, but MediaVerse stores and delivers the messages. See the How it works and Good to know sections below.

## How it works (for members)

### Start a conversation

A member can open a new conversation from several places:

- The Messages inbox, using the "new message" control to pick a recipient.
- A member's profile, using the "Message" button.
- A member card in the Members directory, using the "Message" action.

Selecting a member opens (or creates) the private conversation with that person, ready to type.

### Send a message

Inside a conversation, the member types in the composer and sends. The message appears in the thread and is delivered to the recipient. The recipient's notification bell increments so they know a new message arrived, and they can reply in the same thread.

### Mark a conversation as read

Opening a conversation marks its messages as read for that member, which clears the unread state on that thread. The inbox reflects which conversations still have unread messages so a member can see at a glance what they have not yet looked at.

### Share a photo or file in a message

Choose **Attach a file** in the composer. Pick a photo you already uploaded, or **Choose from your device**. The line under the button names the file types and the largest size.

Photos, video and audio work with MediaVerse. Documents (PDF, Word, Excel, PowerPoint, text, CSV and similar) need **MediaVerse Pro** with Documents turned on. A document shows its name, type and size. A PDF opens in the browser and other files download. Only the people in the conversation can open it, and it does not appear in your Files.


### Edit a message or remove it for yourself

These need **MediaVerse Pro** (2.8.3 or later) and also work in a Space's chat.

- **Edit** your own message for 15 minutes after sending it. The words go back into the message box; change them and press Send, or press Escape to stop. Everyone sees the new words with the note **Edited**.
- **Remove for me** takes any message out of your view. Everyone else still sees it, and it cannot be brought back.

## Setting it up (for owners)

The messaging controls live in **MediaVerse > Settings > Messages** (the Social tab), because MediaVerse runs messaging. BuddyNext shows them and links there: **BuddyNext > Settings > Features** shows whether Messages is on, and **BuddyNext > Settings > General > Direct Messaging** ("Who can message members") shows the site's level with a **Change in MediaVerse** button.

| Setting | What it does | Default |
|---|---|---|
| Messages ("Turn on private messages", in MediaVerse) | Turns private messaging on or off for the whole community, on the web, in the app and over the API. When off, every messaging entry point (the inbox, the profile, directory and space "Message" buttons, the header icon, the Messages nav item and the Messages notification filter) is hidden, and "sent you a message" notifications are left out of the bell until it is on again. Conversations are kept. Visiting the Messages page shows members "Messages are turned off on this community", and shows administrators a link to the switch. | On |
| Who can send messages (in MediaVerse) | The most open level any member can have: Everyone, Followers only (others go to Requests), People the member follows back, or Nobody. Members see these as Everyone, People who follow you, People you follow back and No one. Each member picks this level or a stricter one under **Settings > Privacy > Who can message me**, which saves straight to MediaVerse. | Everyone |
| Minimum Account Age in days (in MediaVerse) | Accounts younger than this cannot send messages. 0 turns it off. | 0 |

> **Tip:** the site level is a ceiling. If you set it to "People you follow back", members can choose that or "No one", and nobody can open their inbox wider than you allow.

## Good to know

- **Live typing indicator.** Since 1.0.4 a conversation shows "typing..." while the other person writes, and it clears the moment they stop or send.

- **Load older history and in-thread search.** Since 1.0.5 a conversation can pull in older messages on demand as you scroll back, and search within the thread to find a past message.

- **Per-conversation mute.** Since 1.0.5 a member can mute a single conversation from its info panel, silencing its unread pings without leaving the thread; unmuting restores them.
- **Pin a conversation.** Since 1.3.4 a member can pin a conversation from its info panel (or the group panel) to keep it at the top of the list under Pinned. A pin is personal: the other people in the conversation do not see it. There is a small limit on pins; when it is reached, unpin one first. A message request cannot be pinned until it is accepted.

- **Unread message badge.** Since 1.0.7 the header Messages icon carries its own unread count, right beside the notification bell, so a member sees at a glance whether they have new direct messages without opening the inbox.

- Messaging needs the MediaVerse companion plugin. BuddyNext is the interface and the privacy layer; MediaVerse is the engine that stores and delivers the messages. If MediaVerse is not active, the messaging settings are unavailable and members will not see messaging entry points. For how to install and connect it, see the MediaVerse integration page.
- **Messages go through the same content safeguards as posts.** A message containing a site-wide banned word or a blocked link domain is rejected outright, the same as a post - the sender sees why. (Because a message is not posted into a space, a space's own banned-word list is not checked.) See Content Safeguards.
- Blocking prevents messaging in both directions. If either member has blocked the other, neither can send a message - the block is checked on every send. The sender is told why the send was refused, so a block, a "No one" choice and a "People you follow back" choice each produce an accurate notice rather than a generic error.
- "Who can message me" is enforced on send by MediaVerse, using the same follows members see in BuddyNext. A member set to "No one" cannot be reached by direct message at all.
- **Old photos still show as photos.** A photo sent as a plain attachment in an older conversation shows as a photo tile and opens full size in a new tab. Other files keep the file chip.
- **Adding someone to a group chat.** The chat shows a centred note such as "Sam added Alex". The note notifies no one in the chat, and the member who was added is told once. **New group** appears only for members whose plan allows group chats.
- **Leaving a group can be refused.** If leaving a group chat fails, you stay in the conversation and a message says why.
- The empty state is normal. A brand-new account with no conversations sees an empty inbox until someone messages them or they start a conversation.

## Free vs Pro

1:1 direct messaging is free, as long as the MediaVerse companion plugin is installed and active. That covers starting a conversation, sending messages, marking conversations read, seeing when your message was read, and sharing media in a message.

The read mark appears under your newest message once the other member has opened the conversation. It is for one-to-one conversations. A member who turned off **Show when I'm online** shares no read mark and sees none.

Group messages (more than two people in one conversation) and instant live delivery are not part of the free plan. Group messages come with MediaVerse Pro, live delivery with BuddyNext Pro. On the free engine, new messages surface through the notification bell, which refreshes on a short interval, rather than arriving the very instant they are sent.

## Related

- [MediaVerse](../integrations/02-wpmediaverse.md) - the companion plugin that stores and delivers messages
- [Blocking and Muting](../members/08-blocking-and-muting.md) - how a block prevents messaging
- [Notifications](02-notifications.md) - the bell alert a new message triggers
- [Content Safeguards](../moderation/05-content-safeguards.md) - the banned-word and blocked-link checks messages also run through
