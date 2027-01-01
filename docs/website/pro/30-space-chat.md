# Space Chat

> **PRO** - Space chat requires BuddyNext Pro, and MediaVerse with Messages on. It is off by default.

A Space can have its own live chat: one running conversation for its members, on a **Chat** tab beside the feed. Use the feed for posts people should find again, and the chat for quick talk.

## Turn it on

1. As a site administrator, open **BuddyNext > Settings > Features** and switch on **Space chat**. Nothing changes on your Spaces yet.
2. As the Space owner, open the Space, then **Manage > Permissions**, and choose **Space chat**:

| Choice | Who can write | Who can read |
|---|---|---|
| **Off** (default) | Nobody | Nobody; the tab is hidden |
| **On: all members can write** | Every member | Every member |
| **On: only moderators and the owner can write** | Moderators and the owner | Every member, who can also react |

Turning the chat off keeps its messages. They are back when you turn it on again.

## Who sees it

The chat follows the Space. Only its active members can read it, in an open Space too: a visitor or a non-member sees the tab with a note that it is for members. Someone who leaves, is removed or is banned loses it at once. If the Space needs a membership plan, so does its chat.

Site administrators can open every chat. Site moderators cannot, unless they are a member; they see a message when somebody reports it.

An archived Space keeps its chat to read. Nobody can write or react in it.

## What members can do

- Write, reply to a message, react, and send photos, the same as in Messages.
- Search the chat, and mute it.
- Find every chat they have opened under **Messages > Spaces**. Space chats do not mix with private messages or add to the Messages badge; the unread count is on the Chat tab.
- Report a message. The report goes to the moderators of that Space.

The Space owner and moderators can delete any message in the chat.

## Notifications

A busy chat does not fill the bell. A member is notified only when somebody mentions them with @ or replies to their message, and one row covers one chat. A muted chat never notifies. Space chat sends no email.

## Good to know

- Without a live server, a new message appears within a few seconds. With [Real-time](18-realtime-websocket.md) set up it appears at once.
- A chat is one stream; it has no topics or threads, no "seen by" list and no list of who is online.
- Members who blocked each other do not see each other's messages. The owner and moderators see all of them.
- Deleting a Space deletes its chat.

## Related

- [Creating a Space](../spaces/02-creating-a-space.md)
- [Real-time](18-realtime-websocket.md)
- [Reporting Content](../moderation/01-reporting-content.md)
