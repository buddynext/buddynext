# What's New in 1.3.6

This release gives members a safe way to delete their account, with a 7-day wait they can cancel. It brings BuddyNext and MediaVerse together on messages, reports and photo privacy, makes sign-in from the mobile app stricter, and adds a live chat for Spaces in Pro.

> **Note:** BuddyNext free and BuddyNext Pro are released together. Update both at the same time. If you use MediaVerse, update it to 2.8.3 as well, and MediaVerse Pro too if you have it.

## Headline features

- **Delete my account, with time to change your mind.** The member confirms with their password or an emailed link. The account is then paused for 7 days, and **Cancel deletion** brings everything back. See [Privacy and Data](../accounts-access/08-privacy-and-data.md).
- **Deletion pending.** **Users > Deletion pending** in the WordPress admin lists everyone who is waiting, with the date and a **Cancel deletion** link.
- **Shadow-ban for site moderators.** Moderators can shadow-ban a member and lift it in **Community Admin > Members**, and a filter lists who is shadow-banned. See [User Moderation](../moderation/03-user-moderation.md).
- **Show menu on the feed.** Members can narrow Home, Explore, a profile or a Space to one kind of partner card, such as events, jobs or discussions. Site owners get a **Show in the main feed** switch for each integration. See [Activity Feed](../community/01-activity-feed.md).
- **Space chat (Pro).** A Space owner can turn on a live chat for all members, or one where only moderators write. Switch it on in **Settings > Features** first. It needs MediaVerse with Messages on. See [Space Chat](../pro/30-space-chat.md).

## Better for members

- **Messages.** Your newest message shows when the other member read it. An unsent or deleted message leaves "This message was deleted" in its place. See [Direct Messaging](../messaging-notifications/01-direct-messaging.md).
- **Edit** a message for 15 minutes, or **Remove for me** to take it out of your own view. Both need MediaVerse Pro 2.8.3.
- **Fewer message emails.** The email about a message waits 15 minutes and is skipped when you have read the chat by then. You get one email per unread chat. See [Notification Preferences](../messaging-notifications/03-notification-preferences.md).
- **Online status works both ways.** Hide yours, and you do not see other members' status or read marks.
- **Album photos** can be moved with buttons, by keyboard and on a phone, not only by dragging.
- **Space covers** show exactly what you framed. See [Creating a Space](../spaces/02-creating-a-space.md).
- **A Space feed** loads older posts as you scroll, instead of stopping after 20.
- **The activity feed as your home page** shows visitors public posts and a way to join, instead of an empty feed.

## Better for site owners and moderators

- **One report closes everywhere.** A message, photo or member reported in MediaVerse also appears in the BuddyNext queue. Closing a report in one plugin closes it in the other. See [Moderation Queue](../moderation/02-moderation-queue.md).
- **Reported messages show their words** to moderators, and nothing else from that conversation.
- **A Space's own moderators** receive reports about photos and files in their Space, and can delete a member's post or comment there.
- **Word rules reach further.** They also cover edited captions, photo comments, names, usernames, and the names of albums, collections, folders, documents and Spaces. See [Content Safeguards](../moderation/05-content-safeguards.md).
- **Uploads checked first.** When MediaVerse Pro holds uploads for approval, a post waits for its photos and files, and the Pending queue shows them.
- **Sub-spaces follow their parent.** A sub-space can no longer be more open than its parent, and archiving a Space makes its sub-spaces read-only too.
- **Showcase and activity blocks.** The title of the Members showcase and Community activity blocks can be hidden, and the member grid takes 1 to 4 columns.
- **Renewals stop at once (Pro).** A member who asks to delete their account is not charged again and keeps access to the end of the paid period.
- **Works in any theme or page builder.** Pictures in blocks and shortcodes keep their shape, and on a block theme community pages show the theme's header and footer as on the rest of your site, including the WooCommerce mini cart.
- **Links open in a new tab.** Ctrl, Cmd or Shift + click works on feed tabs, the notification bell, Back links and photo links.

## Mobile app

- The app shows your theme's logo until you set one under **Appearance**, and follows your Site Title until you set a Community name.
- Administrators, editors and members who use a second factor sign in to the app on your website, so the second step is never skipped.
- Google, Facebook, GitHub and Discord buttons show in the app only when Sign in with Apple is set up, as the App Store asks. See [Social Login](../accounts-access/03-social-login.md).
- After a Pro license expires, the app stays on for 7 days while the store has not answered. A renewed license brings it back within the hour.

## Security and privacy

- Photos and documents follow their post and Space. When a Space changes type, or a post is deleted, who can open the files changes too.
- An app password can no longer be turned into a website login.
- Two-factor sign-in now covers every form that uses WordPress's own login, such as `wp-login.php` and My Account.
- A member waiting for deletion is hidden from other members, author pages, the users sitemap and the WordPress users API.
- Live updates and notifications follow each post's audience.

## For developers

See [Pro and Integration Hooks](../developer-guide/33-hooks-pro-and-integration.md) and the [REST Contract](../developer-guide/14-rest-contract.md) for the message, channel and app sign-in changes.

## After you update

- Existing sub-spaces that are more open than their parent are made to match it, once, in the background. Each change is listed in the moderation log.
- Files of existing posts are brought in line with their post and Space in the background. Large communities may need some time for this.
- Space covers you set earlier take the new shape, 4 wide to 1 high. Use **Reposition** if the part you want is cut off.
