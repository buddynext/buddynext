# What's New in 1.3.2

This release adds MediaVerse's chat bubble alongside Messages, lets members use their own photos as a profile picture or cover, and gives site owners password tools on the member edit screen. It also fixes how community pages work with Yoast SEO and Rank Math, and smooths group chats, Pages & URLs and phone layouts. Every new string is translated in all 10 languages.

> **Note:** BuddyNext free and BuddyNext Pro are released together. Update both at the same time and test them together.

## Headline features

- **Chat bubble on every page.** MediaVerse's chat bubble shows for signed-in members, with the same conversations and unread count as Messages. Show, hide or move it under **MediaVerse > Settings > Messages**. It needs WPMediaVerse 2.8.0 or newer. See [WPMediaVerse](../integrations/02-wpmediaverse.md).
- **Your own photo as profile picture or cover.** Open one of your photos and choose **Use as profile photo** or **Use as cover photo**. The same crop and reposition windows open, and nothing is uploaded again. See [Profile Media and Albums](../members/10-profile-media-and-albums.md#using-a-photo-as-your-profile-photo-or-cover).
- **Password help for members.** **BuddyNext > People > Members directory > Edit** can email a member a password reset link or set a new password for them. See [Editing a Member from the Admin](../members/14-admin-editing-a-member.md#helping-a-member-with-their-password).

## Better for site owners

- **Yoast SEO and Rank Math.** Profile, space, post and hashtag pages give your SEO plugin their own title, description, image and canonical link. Pages BuddyNext keeps out of search engines tell the SEO plugin noindex, and missing pages read **Page not found**. See [SEO Plugins](../integrations/11-seo-plugins.md).
- **Account & settings from a member's Edit Profile.** When an administrator edits another member's profile on the site, **Account & settings** opens that member's edit screen in wp-admin, not the administrator's own settings. Moderators without wp-admin access do not see it.
- **Pages & URLs.** The slug check names the slug the save will store and refuses a slug with no letters or numbers. A hub page swap keeps the hub's slug, and a slug conflict names the page or post that holds it.
- **Plugin isolation** says when a skipped plugin still loads on BuddyNext pages because a kept plugin requires it. See [Plugin Isolation](../getting-started/08a-plugin-isolation.md).
- **Updates from the Dashboard** run the once-per-version upgrade steps even when no database change ships.
- **License and Add-ons** highlight their own admin menu entry, and a licence activation failure shows in BuddyNext's row on the Plugins screen.

## Better for members

- **Group chats.** Adding someone shows a centred note such as "Sam added Alex" that notifies no one in the chat, and the member who was added is told once. **New group** appears only for members whose plan allows group chats. See [Direct Messaging](../messaging-notifications/01-direct-messaging.md).
- **Cover tools.** **Reposition** sits next to **Edit cover** on your profile and on a space's page, and **Edit cover** frames a new picture before it uploads.
- **Scheduled posts.** An author is told when their scheduled post is returned to drafts.
- **Sign-up** shows each missing or wrong entry under its own field, so on a phone the message is never hidden under a sticky theme header.
- **Phone photos** are stored upright as an avatar or cover, for members and spaces.
- **Pending requests.** A hidden Connections or Followers tab still opens its owner's pending requests, and answering the last one no longer reloads into a 404.
- **Linked forums.** Linking an existing forum to a space brings its older topics into community search.

## Polish in this release

- **Buttons** share one corner radius and follow BuddyX's button radius. The dark primary button follows your accent colour, and cover buttons stay readable in dark mode.
- **Sticky sidebars** pin below a sticky theme header, and BuddyX's header offset is read from the variable BuddyX sets.
- **On a phone,** sign-in fits the screen, the tab bar and Share panel paint a solid surface, the Messages header sits under the admin bar, and small avatars and names get a full tap area.
- **Header.** Tapping the header avatar opens your profile, the name chip opens the menu, and the Messages count stays on its icon on Reign.
- **Profile fields block.** Values line up under their labels, and a multi-choice field shows its labels instead of "Array".
- **Member directory** sorts the same way on the page, in the URL and through the REST API.
- **Screen readers** hear the name of each detail in the profile header.

## For developers

- Store actions that cancel an event are wrapped in `withSyncEvent()`, so forms, menus and links keep working when WordPress runs store actions asynchronously.
- New `buddynext_member_link_meta_keys` filter keeps an add-on's own link_meta keys on member posts. Any other key is dropped, and that is now reported as a doing-it-wrong notice.
- `wp buddynext reconcile-memberships` (BuddyNext Pro) takes `--member=<id>` to reconcile one member. See [WP-CLI](../developer-guide/38-wp-cli.md).

## Related

- [Editing a Member from the Admin](../members/14-admin-editing-a-member.md)
- [SEO Plugins](../integrations/11-seo-plugins.md)
- [WPMediaVerse](../integrations/02-wpmediaverse.md)
