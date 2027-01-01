=== BuddyNext ===
Contributors: wbcomdesigns
Tags: community, social network, activity feed, groups, members
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Requires MySQL: 5.7.8 (or MariaDB 10.2.7)
Stable tag: 1.3.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The social layer for WordPress - activity feeds, spaces, member profiles, messaging, and moderation in one community platform.

== Description ==

BuddyNext turns WordPress into a modern social community. It gives members a real-time activity feed, profiles, spaces (groups), direct messaging, and the moderation tools a site owner needs to keep the community healthy - without bolting together a dozen plugins.

Everything is REST-first, so the same data powers the web experience and the native app.

= Community features =

* Activity feed with a rich post composer, reactions, comments, hashtags, polls, shares, and bookmarks.
* Spaces (groups) with membership, roles, and per-space content.
* Member profiles, a searchable member directory, and unified search across the community.
* Connections and follows between members.
* Direct messaging and media (powered by MediaVerse).
* Notifications and branded transactional email.
* Member onboarding, invites, and social login.
* Two-factor authentication (in-house TOTP, optional and opt-in).
* Reactive moderation: members post freely; reports go to a review queue for action.

= Built to extend =

BuddyNext is the free community OS. Three core integrations ship as companion plugins - MediaVerse (media and messaging), Jetonomy (discussions), and WB Gamification (badges, points, leaderboards) - and the application layer (memberships, monetization, AI, and business integrations) lives in BuddyNext Pro.

= Integration requirements =

Each integration needs its plugin at or above the version below. On an older version the parts that need the newer release stay off, and BuddyNext > Integration Settings marks the plugin "Update needed".

* MediaVerse 2.6.2 or later - media, files and direct messages.
* WB Gamification 1.6.3 or later - points, badges, kudos and leaderboards.
* WP Career Board 1.4.3 or later - jobs on profiles and in the feed (BuddyNext Pro).
* Learnomy 1.9.4 or later - courses and certificates (BuddyNext Pro).
* Eventonomy 1.6.0 or later - events and attendees (BuddyNext Pro).
* ConnectPress 1.3.2 or later - meetings in Spaces and the member's calendar (BuddyNext Pro).

== Installation ==

1. Upload the `buddynext` folder to `/wp-content/plugins/`, or install the plugin zip through Plugins > Add New.
2. Activate BuddyNext through the Plugins screen.
3. Open the BuddyNext admin to run setup and create the community pages.

No Composer or build step is required - runtime dependencies are bundled.

BuddyNext recommends a PHP `memory_limit` of at least 512 MB. With the full plugin family active (Pro, WPMediaVerse and the integrations) the 128 MB default can be exhausted and a request may fail; Tools > Site Health flags a low limit.

== Frequently Asked Questions ==

= Does BuddyNext require BuddyPress? =

No. BuddyNext is a standalone community platform and does not depend on BuddyPress.

= Is there a Pro version? =

Yes. BuddyNext Pro adds the application layer - memberships and on-site checkout, advanced moderation, email automation, analytics, AI, and more. Free and Pro are released in lockstep.

= Does BuddyNext work on a multisite network? =

Yes. Network Activate it (BuddyNext first, then Pro). One community runs on the network's main site and every other site is left unchanged. Settings and checkout are on the main site, a network user joins the community on their first action, and changing the main site is not supported. Blocks and shortcodes placed in other sites render nothing.

= Does messaging require another plugin? =

Messages, photos and files run on the free MediaVerse plugin, which is optional. The setup wizard offers it as its first step, and you can add it any time from BuddyNext > Add-ons.

== Credits ==

* Reaction emoji: Noto Emoji by Google (https://github.com/googlefonts/noto-emoji), Copyright 2013 Google, Inc., licensed under the Apache License 2.0. The files are unmodified; the licence text and a checksum for each file are in assets/emoji/NOTICE.
* Demo pictures (assets/demo): public domain (CC0) photos; the source of each is in assets/demo/CREDITS.txt.
* Other emoji: Microsoft Fluent Emoji (MIT code, CC BY 4.0 assets). Icons: Lucide (ISC).

== Changelog ==

= 1.3.6 - January 2027 =

The mobile app shows your logo without extra setup.

* New      - Delete my account asks for the account password or an email confirmation, then pauses the account for 7 days with Cancel in the app, on the website and in Users before anything is deleted; other plugins on the site keep working for the member during the wait.
* New      - Users in the admin lists members waiting to be deleted, with the date and a Cancel deletion link.
* New      - Site moderators can shadow-ban a member and lift it in Community Admin, and administrators also from Members in the admin, with a filter that lists who is shadow-banned.
* New      - A Show menu on Home, Explore, profiles and Spaces narrows the feed to one kind of partner card, such as events, jobs or discussions.
* New      - Each integration with feed cards has a Show in the main feed switch: off, its cards, older ones included, leave Home and Explore and stay under Show, in Spaces and on profiles.
* Improve  - A message has one delete choice for everyone, next to Remove for me.
* Improve  - A reported message shows its words to moderators, and nothing else from that conversation.
* Improve  - Your newest message shows when the other member read it. Hiding your online status hides this too, both ways.
* Improve  - One rule decides who sees a member online: the member's own choice and MediaVerse's site setting count everywhere.
* Improve  - A message or member reported in MediaVerse appears in the report queue too, and closing a report in one plugin closes it in the other.
* Improve  - The email about a direct message waits 15 minutes, is skipped when the chat was read, the sender blocked or muted, or the email switched off by then, and is sent once per unread chat.
* Improve  - A post waits for its photos and files when WPMediaVerse Pro checks uploads first, and the Pending queue shows them.
* Improve  - Attach a file in Messages names the types and size it takes, and a file in a message shows its type and size. Documents need WPMediaVerse Pro 2.8.3.
* Improve  - Messages and Space chat offer Edit and Remove for me on a message. Both need WPMediaVerse Pro 2.8.3.
* Improve  - Privacy and Moderation settings show what MediaVerse decides about online status, uploads and photo reports, with a button to change it.
* Improve  - The account deletion switch covers the MediaVerse app too, and the BuddyNext app uses MediaVerse's guidelines link and abuse email.
* Improve  - The mobile app shows your theme's logo until you set one under Appearance.
* Improve  - Report queues can be narrowed to Messages and Media, and a reported photo shows its title and a link to it.
* Improve  - A site moderator can read a reported post while its report is open.
* Improve  - A photo or file reported in one Space reaches that Space's own moderators, older reports included.
* Improve  - Moderation Log lines about a changed file name the file, link to it and say who can open it now.
* Fix      - The mobile app follows your Site Title until you set a Community name of your own; the settings field no longer fills in a copy of the Site Title.
* Fix      - The mobile app's password sign-in no longer skips a second factor from another plugin: administrators, editors and members with a second factor from BuddyNext, Two Factor, Wordfence Login Security, WP 2FA, Solid Security, AIOS or Shield are sent to the website, logins with entities or over 100 characters are refused before the attempt limit is looked up, and the app's sign-in keeps no website session and has its own per-IP limit.
* Fix      - The mobile app shows its password form only when the app is on and the site is on https, and two-factor authentication now applies to every sign-in form that uses WordPress's own login (wp-login.php, My Account, custom forms): the password alone gives no session and the member is sent to the code screen first.
* Security - Signing out everywhere and changing the password with only an app password no longer return a website login cookie; no request authenticated by an app password sends auth cookies.
* Fix      - Sign in to confirm on the delete-my-account email link brings the member back to the link after signing in.
* Fix      - A member waiting for deletion, suspended, waiting for approval or under a sign-up hold joins no space from an invite link until that ends.
* Fix      - Nobody can follow, connect with, mention or send kudos to a member waiting for deletion; they answer as not found until Cancel.
* Fix      - The WordPress author page and author feed of a member waiting for deletion answer as not found to others, and lists of several authors leave them out.
* Fix      - A member waiting for deletion who never finished the welcome steps is no longer held on them, on the website or in the app.
* Fix      - A member whose account waits to be deleted is left out of the users sitemap and the WordPress users API for everyone but site staff.
* Fix      - The leaderboard arrow points the way a member moved, no arrow shows when nothing changed, and screen readers hear the change.
* Fix      - On a phone, a leaderboard row fits its badges and Follow button on one line, and the You badge is not cut off.
* Fix      - Leaderboard names use the free space on a tablet or desktop, and the points line up in every row.
* Fix      - Login, Explore and the activity sidebar line up: Remember me and Forgot password share a row, the right column starts level with the content, and suggested members show their full name.
* Fix      - A post on Explore whose photo cannot be shown is labelled Post, not Photo.
* Fix      - The note on an automatic report names the rule and the word, and page links in admin lists no longer repeat an old message.
* Improve  - Close on an announcement, the reaction count and Clear recent searches are easier to tap.
* Fix      - Saving a profile without changing its text no longer reopens an automatic report that a moderator dismissed.
* Fix      - Running setup again shows the current bio instead of an older one, and says why a bio is refused.
* Fix      - A blocked word or link in a sign-up field is refused on the form, with a message on that field.
* Fix      - Messages has no back arrow while the list is on screen, and the message box is full width on a tablet.
* Fix      - Long names on a Space page shorten with dots and keep the Mod label beside them.
* Fix      - A site admin who is an ordinary member of a Space sees its Moderation tab.
* Fix      - Space settings shows a Space's first letter when it has no icon and no category.
* Fix      - Notifications and account settings line up on tablets and phones.
* Fix      - The password box stays on the login and signup screens when another plugin changes them through `buddynext_template_html`.
* Fix      - On a private community, a photo or album link opens that page after login.
* Fix      - Search has no Media tab on a site without WPMediaVerse.
* Fix      - A message written on several lines keeps its lines after a reload.
* Fix      - A photo in a chat stays inside the chat on small screens.
* Fix      - Opening a chat clears its notification.
* Fix      - "X and N others" in notifications counts people, not how often the same member acted.
* Fix      - Remove on a report another moderator already closed no longer removes the content.
* Fix      - The photo viewer's More menu stays inside the screen when Save and Share are not shown.
* Fix      - A photo that belongs to one Space cannot be attached to a post in another Space through the API, where its members could not open it.
* Fix      - A member made an administrator during the wait keeps the account and everything in it, and with no administrator on the site nothing is erased until there is one.
* Fix      - The email link that cancels an account deletion no longer says it worked when the deletion had already started.
* Fix      - A scheduled or held post does not go live in an archived Space: a scheduled post goes back to drafts and its author is told, and a held post waits until the Space is restored.
* Fix      - A Space cannot be moved under an archived Space.
* Fix      - Editing only who can see a post no longer reopens an automatic report that a moderator dismissed.
* Fix      - A post waiting for a photo's approval goes live when that photo is deleted or trashed and the rest of the post is ready.
* Fix      - Forgot password works on a site whose CAPTCHA plugin protects the WordPress form: the member continues there instead of waiting for an email that never comes.
* Fix      - The Feed switch of an integration says that posts already in the feed stay when it is switched off.
* Fix      - An edit that trips a flagging rule goes back to the reports queue, also when the first report was already closed. Reports on messages, comments and profiles name the rule and word that matched.
* Fix      - Word rules cover edited captions and photo comments, and album, collection, document and folder names. A flagged one, or a flagged Space name, Space field or forum post, now files a report.
* Fix      - Editing a photo comment in the viewer updates its copy in the activity feed.
* Fix      - On a phone, labels in a file list no longer run under the download and remove buttons.
* Fix      - Search results inside a conversation show a space between the member's name and the message.
* Fix      - A feed left open after the login ended opens the login page or the public page on the next scroll, not an empty screen.
* Dev      - New filter `buddynext_space_delete_notes`: an add-on can say in the delete dialog what it deletes with a Space.
* Fix      - A new entry in a repeating profile group starts blank, and its labels lead to its own fields.
* Fix      - On a phone, Messages keeps a conversation unread until you open it, and the count in the bottom bar follows.
* Improve  - A message that arrives while Messages is open shows in its conversation's row and in the unread counts right away.
* Fix      - On a phone, the notification count sits on the bell in every theme, and the Members filters in wp-admin are one line high.
* Fix      - The warning before deleting a Space counts its archived sub-spaces.
* Fix      - Removing a member from a report asks one question, and Space sidebars offer Message only where it works.
* Fix      - The moderation log records a member being removed from a Space.
* Fix      - The Spaces API fills in `viewer_role` for members in every reply, sub-spaces and a member's Spaces included.
* Dev      - `can_edit_space` in the Spaces API is true only for those who may edit, and `buddynext_report_space` names the Space that handles a report.
* Fix      - React, Reply, Save and Share are no longer offered where a block would refuse them.
* Fix      - An archived Space no longer offers an invite form, and says why when an invite or invite link is refused.
* Fix      - The Login page opens in the WordPress editor, and lists of pages load over REST, while you are logged in.
* Improve  - A page that asks a visitor to log in shows a Log in button instead of a plain text link.
* Fix      - When the activity feed is your home page, visitors who are not signed in see Explore with a way to join, instead of an empty member feed.
* Fix      - The activity feed on any other page shows visitors the public posts without the Following, Spaces and Network tabs.
* Fix      - View your community at the end of the setup opens the feed whatever your home page is, and the last step says so when permalinks still need changing.
* Fix      - The parts of WB Gamification, WPMediaVerse and other add-ons that follow the community's color use your theme's color on every page; outside the community pages they were blue.
* Improve  - A birth date shown as an age is labeled Age on the profile.
* Improve  - Members showcase and Community activity blocks: the title can be hidden, and members in the Grid layout can show in 1 to 4 columns.
* Fix      - Community activity block: a photo posted without a caption says Photo and opens the post; the row said only "posted".
* Fix      - Members showcase block, Grid layout: the Follow button sits under the name; it covered long names.
* Improve  - The General, Announcements and Introductions Space categories each have their own icon; all three showed a house.
* Improve  - The setup shows that add-ons are installing on the Continue button, and says when the pages already exist.
* Improve  - Editing a photo that is in an album says the album sets who can see it, with a link to the album.
* Fix      - Suspending or hiding a member, and undoing it, refreshes the cached pages visitors see.
* Fix      - Site moderators open a member's private media when it is reported or held for review.
* Fix      - A sub-space can no longer be more open than its parent space; making a parent more private changes its sub-spaces too. Existing sub-spaces are updated once in the background, with an entry in the moderation log for each.
* Fix      - Photos and documents follow their post and Space: when a Space changes type, a post is deleted or a photo is taken off a post, who can open the files changes too. Files stay in the member's library. Existing files are updated once in the background, with an entry in the moderation log for each.
* Fix      - A file waiting for a draft or scheduled post stays private until the post is published.
* Fix      - The owner and moderators of a Space see every member, post, photo and comment in it, also from a member who blocked them, and can remove or ban that member. Outside the Space the block works as before.
* Fix      - Messages: an unsent message leaves "This message was deleted" in its place, the same as a deleted one, on every open screen.
* Fix      - Space owners and moderators can delete a member's post in their Space; the action was missing.
* Fix      - Reporting a message or a photo that does not exist on the site answers that it is gone, also without WPMediaVerse.
* Fix      - Archiving a Space makes its sub-spaces read-only too, until you restore it. Deleting a Space says which sub-spaces become top-level Spaces.
* Fix      - A waiting join request cannot be approved while the Space is archived; it stays waiting until the Space reopens.
* Fix      - A member who was removed from a Space is told so when they post in it.
* Fix      - An @name that belongs to nobody stays plain text instead of a link to a missing page.
* Fix      - A flagged word added by editing a post or comment, or used in a member's name or username, files a report; a blocked word in a name is refused with a message on that field.
* Fix      - A member who has not joined a Space is told to join it when they try to post there.
* Fix      - Messages: the list shows the message before one that was deleted, and the row stays in its place.
* Fix      - On a tablet, the buttons on a message stay inside the conversation.
* Fix      - A photo waiting for approval follows its Space when the Space changes who can see it or is deleted, and a post says when an added photo is waiting.
* Fix      - The Message button on a profile and in a Space's member list shows only when the message can be sent.
* Fix      - Members showcase block: a grid in a narrow column stays inside it.
* Fix      - The Moderation Log pages no longer repeat an old notice.
* Dev      - New filter `buddynext_profile_field_upgrade_url`: the plan link of a locked profile field; empty leaves the field out.
* Fix      - Without WPMediaVerse, the recommended settings and the Privacy page no longer mention messages, the notes link to its install page, and an old link to Messages offers the way back to the feed.
* Fix      - Notifications, the new posts count and live updates in a Space follow each post's audience, the same as the feed.
* Fix      - Space owners and moderators can delete a member's comment in their Space, and see every reaction there.
* Fix      - A member banned from a Space can no longer comment on or react to its posts.
* Fix      - Join and Invite show only where they work: not to a member the Space owner has blocked, and not in an archived Space.
* Fix      - The "Finish setting up your profile" card stays under open dialogs; on a phone it covered their buttons.
* Fix      - A Space cover shows exactly what you framed: the window, the Space page and the settings use one shape, 4 wide to 1 high. Covers set earlier take this shape too.
* Fix      - The page that connects the mobile app shows only the question, without the site's header and footer, and the link to sign in as someone else looks like a link.
* Fix      - Signing in from a mobile app shows Google, Facebook, GitHub or Discord buttons only when Sign in with Apple is set up, as the App Store asks; the website's own login is unchanged.
* Fix      - Forgot password keeps where you were signing in to, through Back to sign in and the emailed link, so a reset started from a mobile app returns to the app.
* Fix      - Community blocks on one page share the same width and have space above their Browse all button; Space cards stay readable in a narrow column.
* Fix      - Activity feed block: the Follow button on a post shows its label and works.
* Fix      - The installed app's name under its icon ends at a whole word.
* Fix      - The offline page uses your brand color, and is renewed when you change it.
* Improve  - Album photos can be moved with buttons, by keyboard and on a phone, not only by dragging.
* Improve  - Reports in a Space quote what was reported and link to it.
* Improve  - The Members screens of a Space lead to waiting join requests, and settings a Space moderator cannot change show as read-only with the reason.
* Improve  - A shared post says how many more photos the original has.
* Fix      - An archived Space takes no new reactions or poll votes, on its posts and its photos, and only its owner is offered to restore it.
* Fix      - Scheduling a post without a date asks for one; the button did nothing.
* Fix      - The message list shows the latest message and clears the unread mark while a conversation is open.
* Fix      - A new profile photo shows in the header at once.
* Fix      - Deleting a post that shares another quotes your own words in the question, not the other member's.
* Fix      - With white-label on, the admin header shows your brand without the BuddyNext version.
* Fix      - The report that hides a photo for review also reaches the reports queue.
* Fix      - The background check of file audiences works in short steps, so it finishes on large communities.
* Fix      - A photo keeps following its post while the post is under review, in the trash with its photo, or shared in two Spaces.
* Fix      - A photo goes with its post: out of sight while the post is under review, back when it is restored, and only its author's when a moderator removes the post.
* Fix      - A member who can see a photo only to review it, or in a block with its author, can look but not react, comment, save or share.
* Fix      - The preview of the file audience check lists the same files as the check itself.
* Fix      - A moderator who opens a reported photo by its link reaches the photo, not a missing page.
* Fix      - View reported media opens the photo for a Space's own moderators, and when the Media tab is hidden or switched off.
* Fix      - A photo or document can no longer be moved out of an earlier post by posting it again for different people (API).
* Fix      - A Space feed loads older posts as you scroll, instead of stopping after 20.
* Fix      - The new posts button on Activity comes back for each new post, and no longer announces a post already shown.
* Fix      - Profile fields that need BuddyNext Pro are left out of Edit Profile and sign-up while Pro is off, and their saved answers are kept.
* Fix      - After you react or comment, a new post in the feed no longer shows your reaction twice or hides your comment.
* Fix      - On a block theme, header blocks that need scripts, such as the WooCommerce mini cart, open on community pages.
* Fix      - On a block theme, the theme's header and footer keep their layout and text size on community pages.
* Fix      - Pictures in blocks and shortcodes keep their size and shape when a theme or page builder styles every image on the page.
* Fix      - Ctrl, Cmd or Shift + click opens a feed tab, the notification bell, a Back link or a photo link in a new tab or window.
* Dev      - New action `buddynext_post_files_left`: a post was deleted, removed by a moderator, or edited to remove its files.
* Dev      - `POST /me/media` without a `privacy` value stores the file as private.
* Dev      - New filter `buddynext_report_target_hidden`: the plugin that owns a content type says whether a member can see what they report.
* Dev      - New filter `buddynext_types_out_of_main_feed`, an `integration` key on `buddynext_integration_card_types`, and an optional `card_type` on the feed REST routes.
* Compat   - Aligned with WPMediaVerse 2.8.3 and BuddyNext Pro 1.3.6. Install the updates together.

= 1.3.5 - December 2026 =

To add messages and media, forums, or points and badges to a community you already run, open BuddyNext > Home > Add-ons and themes.

* New      - WB Listora notifications (listing approved, new review, owner reply, claim result) appear in the bell, with a switch for each kind. Needs WB Listora 2.2.0.
* New      - Your connections page lists the requests you sent, with a Cancel request action.
* New      - Not now on a People to follow suggestion is remembered on your account, with Reset skipped suggestions under Settings > Privacy > Your data.
* New      - A site administrator can find and change every community setting through the REST API and AI tools: by plain words, checked before anything is saved.
* New      - AI tools and other apps can check what is left to set up and finish the setup, through REST and the Abilities API; your own choices are kept.
* New      - The demo community can be loaded and removed through REST and the Abilities API too, in short steps that go on where they stopped.
* New      - AI tools can do what a site administrator does on the Space, member, invite, menu, moderation, webhook and tools screens: 71 more abilities, for administrators only.
* Improve  - The profile REST payload marks the fields the owner shows in the profile header (show_in_header), so the app shows the same ones.
* Improve  - The demo community has a poll with votes, links with previews and dates spread over three months, and it sends no email and no notification to your real members.
* Improve  - AI tools get short lists: 10 rows at a time with the name, date and link of each, and the address of the page where the site owner finds the rest.
* Improve  - Abilities for AI tools: only a site administrator can run them, removing or overwriting something needs a confirm, and every ability says whether it reads, removes or sends something.
* Improve  - An article opened from a profile in the app has its likes and comments, and names its other writers.
* Improve  - A post draft started on the website continues in the app, and the reverse.
* Improve  - The activity feed and every Space keep their own post draft, so a draft in one place stays when you write or post in another.
* Improve  - Activating Jetonomy on a BuddyNext site no longer opens Jetonomy's own setup wizard.
* Improve  - Career Board, Eventonomy and WB Listora send a member on hold to the page that clears the hold.
* Improve  - Media search results show the photo or video, with the title, description and member on their own lines, and the Media tab has pages.
* Improve  - The question before you block a member also says what Career Board, Eventonomy, WB Listora and Jetonomy will hide.
* Improve  - An email address confirmed through Learnomy's link counts as confirmed here too, so a student does not need a second email. Needs Learnomy 2.5.0.
* Improve  - A member who waits for approval can log in to buy and take a Learnomy course, while the community stays closed to them until you approve. Needs Learnomy 2.5.0.
* Improve  - Demo data: every demo Space has a post, members joined, met and talked over the past three months instead of just now, and moderators, join requests, member types and a Space announcement are included.
* Improve  - Demo data: members, Spaces and albums have real photos, and mentions, replies, pinned posts, followed hashtags, a group chat, a profile album and a reported post are included.
* Improve  - In dark mode, filled buttons and badges use a deeper shade of your brand colour with white text.
* Improve  - Saved has a link to the photos and videos you saved from a member's media.
* Improve  - On a phone, courses, events, listings, jobs, media, blogs, forums and gamification pages all have the same bottom bar as the community; a full-screen lesson has none.
* Improve  - On a phone the photo viewer keeps the member, the time and Close at the top, with one Save button.
* Improve  - "Listings" and "Save" replace "Businesses", "Bookmark" and "Favorite" everywhere in the community.
* Improve  - A Space has one Manage button that leads to its members, settings and moderation; Manage and Settings show the Space's own side blocks.
* Improve  - Only a site administrator can turn on auto-join for a Space or change who it adds; Spaces that already use it keep it.
* Improve  - The Moderation Log finds a moderator, a member and a Space by name.
* Improve  - Appeals show the message and the decision together, so both fit on a phone, and say which suspension they are about: until when, and why.
* Improve  - Creating a Space asks for a "Web address" instead of a "Slug".
* Improve  - The setup wizard starts with WPMediaVerse, Jetonomy and WB Gamification ticked, so one click installs messages, forums and points. Untick any you do not want.
* Improve  - The setup wizard can install the free BuddyX theme from WordPress.org, or keep your own theme.
* Improve  - The brand colour in the setup wizard and under Appearance starts from the BuddyX colour when none is chosen.
* Improve  - The Get Started list reminds you to launch points and badges, because members earn nothing until then.
* Improve  - The page that connects the app shows only its one question, without the WordPress toolbar or the chat button.
* Improve  - The Add-ons page lists what is on your site, what you can add, the Wbcom Assistant, our themes and the Wbcom Collection.
* Improve  - Wbcom Assistant and Wbcom Essential install from our store. Their GitHub release is used only when the store cannot deliver them.
* Improve  - A new Free vs Pro page shows what each edition does for you, and offers Activate when BuddyNext Pro is installed but not active.
* Improve  - Every settings screen has the same layout: clear rows, 40px fields and buttons, and a menu that fits a phone.
* Fix      - The setup wizard continues after it installs WB Gamification or WB Listora, instead of opening their own setup.
* Fix      - The Free vs Pro table lists private spaces and post scheduling as free, and names memberships, payments and push notifications under Pro.
* Fix      - Learn more on the MediaVerse, WB Listora and WB Gamification cards opens the product's own page.
* Fix      - Search finds forum topics, events, jobs and listings published before BuddyNext, or before their plugin or BuddyNext Pro was switched on; Rebuild search index includes them.
* Fix      - An article is found in search by its title and summary; run Rebuild search index once for older articles.
* Fix      - A member who has not finished the welcome steps is no longer sent away from a shop checkout or from job, event and listing pages.
* Fix      - The membership rule for a private community no longer applies while the community is open.
* Fix      - The Followers number on a profile changes as soon as you follow or unfollow.
* Fix      - People to follow on a profile no longer suggests the member whose profile is open.
* Fix      - The Sub-spaces box beside a Space shows each sub-space's picture instead of its first letter, and the Member of box on a profile shows each Space's picture.
* Fix      - Loading the demo community no longer makes the admin warn that BuddyNext email is failing to send.
* Fix      - A main button that is switched off looks grey on sites with an accent colour, like every other button.
* Fix      - Activating another plugin with WP-CLI right after BuddyNext works the first time.
* Fix      - With only organisers allowed to create albums in a Space, members can still add photos to its albums; Edit shows only to the album's maker and the organisers.
* Fix      - Messages show the day line at once for a new day, without a reload; Delete conversation moved from the header into Info.
* Fix      - An announcement in a paid Space reaches the members whose plan is active, and the Space's pictures and files follow the plan too.
* Fix      - With Private Community on, your theme's own search page shows community results to signed-in members only.
* Fix      - People > Profile Fields shows the whole Visible to choice, keeps Edit and Delete in view, and uses one name for the registration form setting.
* Fix      - Explore, Spaces and Community pulse show the same number of Spaces.
* Fix      - The WordPress side menu highlights the right BuddyNext entry on every tab.
* Fix      - After you send a reply, the emoji picker no longer opens on top of it.
* Fix      - A new profile photo shows in the Profile Preview card at once.
* Fix      - The Report box fits its panel on a phone, with any theme.
* Fix      - The setup wizard and settings name the People menu correctly.
* Fix      - The profile More menu has an icon on every row, and Edit Profile no longer crowds the settings button.
* Fix      - AI tools can set a number setting to 0 or 1, such as no Terms of Service page; it was refused before.
* Fix      - Demo members added by our other plugins no longer get a welcome email.
* Fix      - Removing the demo while it is still being built now asks you to wait, so nothing of it is left behind.
* Fix      - Names with & or an apostrophe are shown as typed in search results and people suggestions in the app.
* Fix      - Media search stays fast on a site with thousands of sign-ups waiting for approval.
* Fix      - Renaming an item of the account menu is kept when you save the Navigation screen again.
* Fix      - The short search address keeps a "<" in the search word.
* Fix      - With Admin Approval on, a sign-up through Career Board's or Jetonomy's own form, or WordPress's form, also waits for approval.
* Fix      - Text in BuddyNext blocks and shortcodes is printed exactly as it was typed.
* Fix      - Links in every email follow your brand colour, in dark mode too, a link colour you typed yourself is kept, and a light brand colour no longer makes the button text hard to read.
* Fix      - Search results in the app show the title of a topic, job, event or listing as it was typed, without codes such as "&lt;".
* Fix      - A space's name, description and rules keep text typed after a "<", when you create the space and when you edit it.
* Fix      - A bio, headline or other text field keeps everything you type, such as "if a<b and c>d", on the website and in the app.
* Fix      - The sign-in page shows the message another plugin adds above WordPress's own sign-in form, such as "email confirmed".
* Fix      - Signing in after WordPress's "log out" question goes to your After login page instead of back to that question, and the Log Out menu item follows After logout.
* Fix      - Featuring spaces no longer hides other spaces from the Spaces directory, and a featured space shows once.
* Fix      - Page 2 and later of My Spaces > Managed and Joined open instead of "Page not found".
* Fix      - An album's description shows "&" and "<" as typed, and Add media says that a photo moves out of its other album.
* Fix      - Picking people for a message or group chat offers everybody who can be messaged and nobody who would be refused.
* Fix      - The member count reads "1 member" and "2 members" right after joining or leaving a space.
* Fix      - Text typed after a "<" is no longer lost in website messages or on a discussion's feed card, and a new message shows "&" and "<" as typed without a reload.
* Fix      - The app is told the site's real limits for a connection note, a username and each profile field, and the website's note box follows a shorter limit.
* Fix      - On a phone, the Featured spaces row shows the right button for each space (Joined, Request to join, Manage, Log in to join) instead of always Join.
* Fix      - A reaction to your photo opens the post in the app, as a comment on it does.
* Fix      - A suspended member, one on hold, or one your private community's access rules keep out, who signs out of the app stops getting notifications on that phone.
* Fix      - On a phone, the chat button and pop-up messages no longer cover Save changes in a space's settings.
* Fix      - On a phone, the dismiss button of a notification sits in the row's top corner instead of on a line of its own.
* Fix      - The remove and cover buttons on your own photos, and the remove button on files you are adding, show a white icon in dark mode too.
* Fix      - The host's name on an Eventonomy event opens their BuddyNext profile, when the visitor may see it. Needs Eventonomy 2.2.0.
* Fix      - Events created by someone a member blocked, or who blocked them, stay out of that member's event lists. Needs Eventonomy 2.2.1.
* Fix      - Forum topics in search, the feed and spaces follow Jetonomy's Community Access setting.
* Fix      - The repair-discussion-visibility command also corrects who can join a forum, and no longer reopens the forum of a space whose Discussions are off.
* Fix      - A private community also closes Career Board, WB Listora and Jetonomy pages to signed-out visitors. Needs Career Board 1.8.7, WB Listora 2.2.0 and Jetonomy 2.2.2.
* Fix      - A private community also leaves members who do not write blog posts out of WordPress's own user list, author pages, sitemap, link previews and RSS feeds for signed-out visitors.
* Fix      - The spaces directory's Sort menu opens inside its own column and above theme side panels, and the search box lines up with the page.
* Fix      - A suspended member is no longer offered posting, uploads or Start a discussion in a space, and a member banned from a space can no longer be invited to it.
* Fix      - The app can tell which posts a suspended or banned member may not react to or comment on (`can_interact` and `can_comment` in a post's `viewer_state`).
* Fix      - A reaction to a message looks the same on the website and in the app, and a Like from each counts as 2. Needs WPMediaVerse 2.8.2.
* Fix      - Replying to a reply shows only that message above the text box, not the message it quoted as well.
* Fix      - The discard draft button stays while a draft exists.
* Fix      - Admin warnings that describe the current setup stay until dismissed, and notice text meets 4.5:1 contrast in light and dark mode.
* Fix      - The unread count drops when a reply to your photo comment is withdrawn.
* Fix      - Initials in a member's avatar are centred in the iPhone app.
* Fix      - The photo and video viewer shows the title and description, and an edit appears as soon as it is saved.
* Fix      - Media search finds photos and videos by their tag, and lists every match on a library of any size. Needs WPMediaVerse 2.8.2.
* Fix      - Choosing Specific People for a photo or video asks which members, and shows the list when you edit it again. Needs WPMediaVerse Pro 2.8.2.
* Fix      - A deleted message says "This message was deleted" instead of an empty row, also in a conversation someone has open and in replies that quote it. Live updates need WPMediaVerse 2.8.2.
* Fix      - A post with a document shows the file's name, type and size in the app too, for whoever may open it.
* Fix      - When several people share one alert from Learnomy, Eventonomy or Career Board, it names the newest person instead of the first, so a deleted member's name no longer stays in it.
* Fix      - Deleting a member no longer removes an alert that also names other people, such as "X and 3 others are going", and leaves no trace of the member's name in it.
* Fix      - A reply that arrives in an open conversation shows the message it answers.
* Fix      - The app can offer Delete on your own post at any time, as the website does, not only while the post can still be edited.
* Fix      - The dashboard's Recent Comments no longer show a member's picture on top of the text of a lesson or media comment.
* Fix      - A notice about work, such as a sale or a quiz to grade, reaches the owner or instructor even when they muted or blocked the member it names.
* Fix      - Where the site owner sets who can see uploads, a post with photos or videos is never shown to more people than that, and the upload box starts at the site's default.
* Fix      - The upload box on the Media tab takes as many files as one post may hold, and if the post cannot be shared it keeps the files and says why.
* Fix      - Articles on a profile show Edit and Manage articles only to a member who may still write.
* Fix      - Deleting a member and giving their content to someone else keeps the feed cards of their articles, jobs and listings, under the new author.
* Fix      - An invite link to the forum of a private or invitation-only space says what happened (your request was sent, or ask for an invite to the space) instead of saying you joined. Needs Jetonomy 2.2.2.
* Fix      - A name with & in it, such as Smith & Sons, reads the same in Edit Profile, messages, dialogs, member search and CSV exports, and typing it finds that member.
* Fix      - The question before you delete an edited post quotes your words only, without "(edited)".
* Fix      - An appeal leaves the Appeals list once its suspension is lifted or has ended, so the member is not told "denied" after "restored".
* Fix      - A sign-up stopped by a spam check can be tried again: the right answer to the sign-up question still counts, without reloading the page.
* Fix      - A space can no longer be handed to a suspended member, by its owner, in wp-admin or when the owner's account is deleted.
* Fix      - On sites with Redis, a second request for a deleted post now answers not found, instead of saying it was deleted again.
* Fix      - With the Sidebar feature switched off, the REST API answers that the feature is turned off when asked for the This week numbers, instead of a server error.
* Fix      - On sites with Redis, Trending Topics can no longer stop updating and keep showing a tag whose posts were deleted.
* Fix      - In the photo viewer a new message replaces the last one, so a solved error no longer stays over the buttons.
* Fix      - Announcements and new Space posts are no longer sent, by email or bell, to someone still waiting for approval.
* Fix      - On sites with Redis or Memcached, a post made private, deleted or hidden now leaves Explore at once instead of up to five minutes later. The same goes for private Spaces and suspended members.
* Fix      - Names that were always in English now follow the site language: the type of a search result, connection levels, Space types, document types and the reactions in messages.
* Security - An update to BuddyNext or BuddyNext Pro installs only when it carries our release signature; a changed or unsigned package is refused and the site stays on its version.
* Security - Update details from our store are read as plain data only.
* Security - An email confirmation or change-of-address link stops working once the account's address changes, and only the latest request counts.
* Security - The photos, videos, audio and documents of a members-only post open only for people who may read the post. They were listed in the space's Media tab and could be opened without access; files of existing posts are corrected in the background after the update.
* Security - A space of a type added with the buddynext_space_types filter keeps that type and its rules. It was saved without one, so anyone could join it and read its posts.
* Dev      - Posts in the REST API carry `reaction_counts`: every reaction type with its count, most used first.
* Dev      - The app config's posting block gains media_max_count, can_schedule and can_members_only.
* Dev      - New buddynext_block_also_hides filter adds a line to the question before a member is blocked.
* Dev      - Posts in the REST API can have the audience `members` (signed-in members only) when they hold photos or videos.
* Compat   - Aligned with BuddyNext Pro 1.3.5. Install both updates together.

= 1.3.4 - December 2026 =

* New      - Site admins can add existing members to a space when auto-join is switched on, from Space settings, REST or WP-CLI.
* New      - Pin a conversation to keep it at the top of your messages; each member's pins are their own.
* New      - Abilities for search, hashtags, Space invites, scheduled posts and drafts, announcements and onboarding status, so AI agents and automations can use them.
* Improve  - A sign-up refused for a blocked email domain now names the domain and asks for a different address, and blocking a domain also blocks its subdomains.
* Fix      - The Announcements admin tab is hidden while Announcements is switched off.
* Fix      - Explore cards no longer show a comment count while Comments is switched off.
* Fix      - Notification settings no longer show Unsaved changes after you undo a change; every control compares against what is saved.
* Fix      - Reset to defaults on notification settings now also saves each space back to All activity.
* Fix      - Route isolation no longer leaves its drop-in file in mu-plugins while it is switched off; switching it on or off adds or removes the file on save.
* Fix      - The invite-only sign-up screen now matches the sign-in card: a one-line title, one full-width Request an invitation button, and the admin email and Back to sign in as aligned links.
* Fix      - On the sign-up form a profile field group's help text now sits under the group's title instead of reading as help for the password, and the strength meter is announced as Password strength.
* Fix      - With MediaVerse inactive, a photo post in the feed and on Explore shows This media isn’t available right now instead of an empty card, and members see Messages aren’t available right now instead of being told the community turned messages off.
* Fix      - Settings > Features no longer shows an On by default or Off by default badge that read as the current state; the toggle shows the state, and a muted Default line appears only where you changed it.
* Fix      - In BuddyNext settings, options that only apply while another switch is on (cookie notice wording, sign-in panel text, sub-space limit, spam challenge, a custom page width, limit numbers) are hidden until that switch is on, and keep their saved values meanwhile; settings for a feature that is off are not shown.
* Fix      - Saving Navigation keeps every row the owner saved and adds none for untouched tabs, so renaming one tab no longer moves the others and a save with no change leaves the navigation as it was.
* Fix      - The setup wizard opens on Setup complete on a site that has finished setup, and shows the email verification switch only while Email Verification is on.
* Fix      - An event created from a private or secret space starts visible to Space members instead of Public.
* Fix      - Deleting a space says what happens to its Discussions in the confirmation, in wp-admin and on the space.
* Fix      - A media comment that is deleted, trashed or marked spam leaves the owner's notifications, and comes back if restored.
* Fix      - The Media tab of community search finds MediaVerse photos, videos and audio by their title or description, including items never shared in a post, showing each member only what MediaVerse lets them see.
* Fix      - Post and media results on the search page open the post or the item; the whole card is the link, where before it could not be clicked.
* Fix      - Open on a notification about a photo, video or audio file that was never posted shows that item on its owner's Media tab, and goes to the Explore page instead of a missing page when the Media tab is switched off.
* Fix      - In the admin Members list, each member's Member type and Community role sit under their own column headers.
* Fix      - On a laptop-width admin Members list, a moderator or admin community role shows under the member's name where the Community role column steps aside.
* Fix      - Demo members no longer get invented website and social links, which led to dead addresses or to strangers' real accounts.
* Fix      - A search tab with no results says so once instead of showing a blank area, links to all results when other tabs have matches, and hides filters with nothing to refine; Clear filters appears only when a filter emptied the tab, and keeps the search words and the tab.
* Fix      - The admin Activity list and Edit activity screen offer View only for published posts, so a scheduled or draft post no longer opens a This post is private or unavailable page.
* Fix      - A profile that is missing or hidden from you (a block, a suspension) shows This profile isn't available in the community layout with a link to the member directory, instead of the theme's 404 page; both cases look the same, so a hidden profile is never confirmed.
* Fix      - The Roles screen's Follow members, Send connection requests and Report content permissions each control only their own button on member cards, profiles, messages and the media lightbox, and the app gets the same answers (can_follow, can_connect, can_report, can_unfollow).
* Fix      - Onboarding no longer asks again for a name or username the member already gave at sign-up, and leaves out the Spaces and Follows steps when there is nothing to suggest; the suggestion lists line up with the step heading. Filter buddynext_onboarding_profile_fields.
* Fix      - A member whose uploaded photo file is gone shows the initials avatar instead of a broken image everywhere: profile, share previews, profile edit, onboarding and the admin member form; profile completion asks for a photo again. Filter buddynext_avatar_file_exists for sites that serve uploads from elsewhere.
* Fix      - Error toasts from partner plugins in wp-admin show as errors and are announced to screen readers; window.bnToast takes the same options in wp-admin as on the front end.
* Fix      - With registration closed or invite-only, guests are no longer offered Sign up, Register or Create an account anywhere (header, guest cards, hashtag pages, Listora's log-in dialog); they get Log in, and the app is told the real sign-up mode.
* Fix      - Social sign-up, the app's legal links and the cookie banner name only Terms and Privacy pages a visitor can open, matching the email sign-up form, which now shares one consent line with social sign-up.
* Fix      - A feature switched off leaves nothing behind: no trending hashtags block, widget or hashtag search wording with Hashtags off, no Scheduled tab with Scheduled posts off (unless a post is still queued), no Include sub-spaces with sub-spaces off (sub-spaces then list in the directory), no React button in messages with Reactions off, and This week counts only what is on.
* Fix      - Space settings show only integrations that are installed and on, child rows like Only organisers can add events follow their tab switch, and saving no longer turns off a space's Discussions while Discussions is off for the site.
* Fix      - Notification settings offer only what can happen: no rows for Reactions, Comments, Shares, Announcements, Scheduled posts, Onboarding, media or digests while they are off, no Daily or Weekly with digests off, and the onboarding email hint matches the digest setting. Members keep their earlier choices for when a feature comes back.
* Fix      - No PHP deprecation notices on admin screens under PHP 8.5 from the BuddyNext pages kept out of the menu.
* Fix      - The text size control in Settings > Appearance fits its three options instead of stretching across the page, and fills the width on phones.
* Fix      - On a phone, a guest's Follow or Log in to follow button on a hashtag page shows its words again instead of an empty button, and the icon-only Create post button is announced by name.
* Fix      - Delete conversation in a conversation's info panel opens its confirm on top, so the member can confirm the delete.
* Fix      - A badge card in the feed opens the badge from anywhere on the card, not only from its title, the same as article cards.
* Fix      - The Pinned label, the top three leaderboard ranks and every status message in amber, blue, green or red now meet 4.5:1 contrast in light and dark mode.
* Fix      - Moderation queue tables scroll sideways on a phone, so the Dismiss, Remove content and More buttons are no longer cut off.
* Fix      - With digests switched off, Notification settings no longer mentions digests in the Email channel or the Growth section.
* Fix      - Page titles on Members, Spaces, Notifications, Bookmarks, Leaderboard, Settings and Account status share one size and start at the same left edge.
* Fix      - Sidebar widget headings share one style on every page, instead of four styles including a hard to read 10px monospace label.
* Fix      - Cards keep the community card colour in a theme's dark mode instead of the theme's near-black page colour, and Media tab cards match post cards in padding and corner radius.
* Fix      - A post with no reactions no longer offers a See all 0 reactions link; the reactions count appears with the first reaction and goes again when the last one is removed, without a reload.
* Fix      - An account made while an administrator is signed in, such as a partner plugin's order or grant with email verification on, gets only the partner's email naming its community, not BuddyNext's welcome as well.
* Security - Markup that add-ons return through BuddyNext's display filters (member card and search meta, feed byline, profile badges, avatar overlays, typed feed cards, template output) is passed through one allow-list, so script and inline event handlers are removed while classes, icons and interactive attributes are kept; a form there may only post to this site and cannot ask for a password.
* Security - Sign-up, password reset and password change now require a password of at least medium strength, scored by WordPress's own meter, and refuse common passwords such as password and 12345678 on the server too.
* Dev      - New filters buddynext_space_delete_note (word the delete-space note for an integration), buddynext_onboarding_show_prompt (keep the profile prompt off a page) buddynext_public_signup_open (whether guests are offered sign-up), buddynext_sub_spaces_enabled and buddynext_privacy_rows (add a privacy row only while its feature runs) and buddynext_notification_pref_visible and buddynext_admin_field_visible (hide a settings row), buddynext_allowed_filtered_html (widen the allow-list for add-on display markup), buddynext_search_media_library (media library items for the search Media tab), buddynext_space_category_choices (reserve a space category for a plugin's own spaces); notification catalogue entries accept feature and available keys; settings fields accept show_if, feature and requires_plugin keys; buddynext_password_min_strength and buddynext_password_error set the password rule. The app config gains auth.register_mode.
* Compat   - Aligned with BuddyNext Pro 1.3.4. Install both updates together.

= 1.3.3 - December 2026 =

Meeting settings for each space, each page's own values for every major SEO plugin, clearer blocking and muting, and untouched emails that follow the site language.

* New      - A space's Integrations settings has a Meetings section: turn the Meetings tab on, choose the meeting style and who may schedule, and decide whether members are emailed about new meetings.
* New      - When a space is deleted, each member whose sub-space becomes a top-level space gets one notification saying so, and whether it arrived archived because they are at Max spaces per member; it can be turned off and follows their email settings.
* Improve  - Works with All in One SEO and SEOPress: profile, space, post and hashtag pages give the SEO plugin their own title, description, image and canonical link, as they already do with Yoast SEO and Rank Math.
* Improve  - Without an SEO plugin, each community page has one title, description, canonical link and set of Open Graph tags, and X reads the shared title, description and image from the Open Graph tags.
* Improve  - The notifications step of onboarding has Skip for now, which keeps your channels, and a page that opts out of the wizard shows a small Finish setting up your profile card with Continue and Not now instead.
* Fix      - With The SEO Framework or Slim SEO active, community pages have one canonical link and one set of social tags again, and profile, space, post and hashtag pages give the SEO plugin their own title, description, image and canonical link.
* Fix      - With any other SEO plugin, BuddyNext no longer prints a canonical link, description or social tag the plugin already printed.
* Fix      - A profile hidden from search engines, and community search results, keep one canonical link with Slim SEO active, as with every other SEO plugin.
* Fix      - With SmartCrawl active, a public member profile or space has its own canonical link instead of the Members or Spaces page, so it can be indexed.
* Fix      - With SmartCrawl active, a public member profile or space also has its own title, og:title, twitter:title and og:url, matching Yoast SEO and The SEO Framework, instead of the Members or Spaces page's.
* Fix      - An email type with no stored template (for example one added in an update) sends from its default text instead of being dropped while Email Templates showed it as enabled.
* Fix      - Max spaces per member counts only the spaces a member starts, so a member at the limit can still add sub-spaces to their own space; moving a sub-space to the top level, restoring an archived space, receiving one by transfer or deleting a parent whose sub-spaces become top-level all count toward it.
* Fix      - A photo post whose photos are all narrowed to Only me after posting is withdrawn for other members and guests instead of showing an empty card, and comes back when a photo is visible again.
* Fix      - The first member to register after onboarding is switched on is always asked to finish the welcome wizard.
* Fix      - Topics of a forum made private in Jetonomy no longer show in community search to people outside its Space.
* Fix      - The saved posts count matches the posts a member can still see.
* Fix      - With Sharing turned off, a share request says sharing is off instead of Post not found, like every other switchable feature.
* Fix      - BuddyNext no longer adds noindex to pages a search engine cannot open (login-only pages, not-found pages, a private space's join page, restricted posts), so WordPress and your SEO plugin decide indexing.
* Fix      - A single community post's browser title names the author and the post instead of reading Post.
* Fix      - A profile a logged-out visitor cannot see (Only me, Followers or My connections) is kept out of search engines, like a profile hidden from search engines.
* Fix      - The notifications page's This week figures count only the notifications your list shows, so a notification hidden from you no longer counts there.
* Fix      - A member you muted shows "You muted ..." with an Unmute button on their Posts tab, instead of saying they have not posted anything.
* Fix      - A member who turns off Show me in the member directory is also left out of community search, its suggestions and the online members widget, by the same rule as the directory.
* Fix      - A member who turns off Show me in the member directory, or sets their profile to Only me, is also left off the leaderboard, by the same rule as the directory, and the board updates when they change it.
* Fix      - In a space where only the owner may post, the posting notice says only the owner can post, instead of naming moderators too.
* Fix      - Admin confirm dialogs opened by add-ons (such as Learnomy's Publish) show their message and button label instead of an empty box.
* Fix      - A suspended member can no longer join a Learnomy space by link or invitation, whether or not the community is private.
* Fix      - The offline app cache no longer answers requests made by admin screens or the login page.
* Fix      - On phones, a post card's author name and time stay on compact lines and keep their 40px tap areas.
* Fix      - Filter links on People, Spaces and Invites tell screen readers which choice is current, and role badges meet contrast.
* Fix      - With MediaVerse messaging on, its chat button no longer covers the Save button on profile edit and notification preferences, on phones and desktop.
* Fix      - Each tab's visibility switch in Settings > Navigation is named Show <tab> tab, so a screen reader announces a shown tab as on instead of reading Hide tab.
* Fix      - Approving or denying an appeal logs Appeal approved or Appeal denied in the Moderation Log with the member, the appeal and the note, from wp-admin and the REST API alike, and an approval also logs the lifted suspension.
* Fix      - In a group message thread each incoming message shows its sender's name and avatar, on page load and as new messages arrive, instead of the group's initials.
* Fix      - Blocking a member from their profile replaces the profile with a You blocked page and a link to manage blocked members, so no Follow or Connect button is left to press, and opening that profile later shows the same page instead of Page not found.
* Fix      - The Plain and Preview tabs of an email template no longer show an empty bordered bar above the text and the email preview.
* Fix      - On the Features tab a feature whose required feature is off is locked with the reason and keeps your choice for when it is turned back on, and a feature others need names them, so switching Reactions off visibly turns off Custom reactions.
* Fix      - With WPMediaVerse, a media item whose comments are turned off shows no comment box in the lightbox, a post carrying it offers no Comment and refuses one, and a refused comment shows the reason instead of failing silently. The lightbox's Edit panel has the item's Allow comments switch too.
* Fix      - An email template you have not edited follows the site language: defaults are no longer stored, so switching the site to another language switches untouched emails with it, and the update and Tools > Repair remove stored copies that are still only a default.
* Fix      - On update, an untouched email copy stored by any earlier release is recognised and follows the site language, including copies of emails that were renamed or are no longer sent.
* Dev      - The Search engine indexing setting is removed and an existing choice there no longer applies: indexing is left to WordPress (Settings > Reading) and your SEO plugin. BuddyNext adds noindex only to community search results and to a member's profile when the member opted out.
* Dev      - The release build runs the unit tests, flow audit, cert and journeys once.
* Dev      - New filters buddynext_welcome_covered_by_sources and buddynext_linked_join_welcome_email let a partner whose order joins a member to a linked community send its one email in place of BuddyNext's welcome.
* Dev      - New action buddynext_space_subspaces_rehomed fires once per deleted space with the sub-spaces that became top-level spaces.
* Dev      - New BlockService::blocked_since() returns when each of a member's blocks was made.
* Dev      - New filter buddynext_email_default_templates lets an add-on register its default email templates, so its untouched copies follow the site language and are recognised in every feature state.
* Compat   - Aligned with BuddyNext Pro 1.3.3. Install both updates together.

= 1.3.2 - December 2026 =

MediaVerse's chat bubble alongside Messages, your own photos as profile picture or cover, and fixes for SEO plugins, group chats, Pages & URLs and phone layouts, with every new string translated in 10 languages.

* New      - People > Edit can email a member a password reset link or set a new password for them.
* New      - Use one of your own photos as your profile photo or cover from the media viewer, with the same crop and reposition windows and no new upload.
* New      - MediaVerse's chat bubble shows on every page for signed-in members, with the same conversations and unread count as Messages. To show, hide or move the chat bubble, go to MediaVerse > Settings > Messages.
* Improve  - With Yoast or Rank Math active, profile, space, post and hashtag pages give the SEO plugin their own title, description, image and canonical link, falling back to the community description and site image (after the SEO plugin's own default image), and BuddyNext no longer removes any of its tags.
* Improve  - Reposition sits next to Edit cover on your profile and on a space's page, and Edit cover there frames a new picture before it uploads.
* Improve  - A group chat's "X added Y" line is a centred note that notifies no one in the chat, and the member who was added is told once.
* Improve  - New group in Messages appears only for members whose plan allows group chats.
* Improve  - An author is told when their scheduled post is returned to drafts.
* Improve  - The member directory sorts the same way on the page, in the URL and through the REST API.
* Improve  - Buttons share one corner radius, and on BuddyX they follow the theme's button radius.
* Improve  - The dark primary button follows the site accent colour, and sticky sidebars pin below a sticky theme header.
* Improve  - The Pages & URLs slug check names the slug the save will store and refuses a slug with no letters or numbers.
* Improve  - Plugin isolation says when a skipped plugin still loads on BuddyNext pages because a kept plugin requires it.
* Improve  - The profile header names each detail it shows, for screen readers and when two details share an icon.
* Fix      - On another member's Edit Profile, Account & settings opens that member's People screen for an admin, instead of the admin's own settings, and is hidden for moderators.
* Fix      - Sign-up shows each missing or wrong entry under its own field and marks it, so on a phone the message is no longer hidden under a sticky theme header.
* Fix      - Every page under Settings sends a guest to log in first, including a tab an add-on adds, such as BuddyNext Pro's Membership tab.
* Fix      - With BuddyNext Pro's animated reactions, the reaction picker shows one emoji per reaction instead of the still image behind the animated one.
* Fix      - The header Messages count stays on its icon on Reign below 1024px instead of drifting to the edge of the icon row.
* Fix      - Profile field values in the Profile fields block line up under their labels instead of sitting indented.
* Fix      - With Rank Math active, profiles and spaces no longer point their canonical link at the Members or Spaces page, and single posts get one.
* Fix      - A missing profile, space or post, or a page past the end of a list, is noindex with or without an SEO plugin, and with Yoast or Rank Math active it has no canonical link and its title and social title read Page not found.
* Fix      - With Yoast or Rank Math active, pages BuddyNext keeps out of search engines (the indexing setting, a member's opt-out, private spaces and restricted posts) also tell the SEO plugin noindex, so the page has one robots tag.
* Fix      - With Rank Math active, a profile whose picture is a Gravatar keeps it as the shared image.
* Fix      - The buttons on a cover stay readable in dark mode.
* Fix      - A photo taken on a phone is stored upright as an avatar or cover, for members and spaces.
* Fix      - The space category setting "Show in the spaces directory" now says that turning it off also hides the category's spaces from the directory and spaces lists.
* Fix      - The Profile fields block shows a multi-choice field's labels, as the profile does, instead of "Array" or the stored values.
* Fix      - Linking an existing forum to a space brings its older topics into community search, not only the ones posted after the link.
* Fix      - A hub page swap keeps the hub's slug, and a slug conflict names the page or post that holds it.
* Fix      - A hidden Connections or Followers tab still opens its owner's pending requests, and answering the last one no longer reloads into a 404.
* Fix      - A licence activation failure shows in BuddyNext's own row on the Plugins screen.
* Fix      - License and Add-ons highlight their own admin menu entry and carry their own browser title, and every other tab keeps its section's entry highlighted.
* Fix      - Profile Fields > Add field opens even when the screen's script does not load.
* Fix      - The media viewer hides the per-item Allow downloads box while site media downloads are off.
* Fix      - A feature stored as "false", "0" or "off" reads as off.
* Fix      - Tapping the header avatar opens the profile, and the name chip opens the menu.
* Fix      - On a phone, sign-in fits the screen, the tab bar and Share panel paint a solid surface, the Messages header sits under the admin bar, and small avatars and names get a full tap area.
* Fix      - BuddyX's sticky header offset is read from the variable BuddyX actually sets.
* Fix      - Updating from the Dashboard runs the once-per-version upgrade steps even when no database change ships, including removing failed runs of retired cleanup tasks.
* Dev      - Store actions that cancel an event are wrapped in withSyncEvent(), so forms, menus and links keep working when WordPress runs store actions asynchronously.
* Dev      - New buddynext_member_link_meta_keys filter keeps an add-on's own link_meta keys on member posts; since 1.3.1 any other key is dropped, and now that is reported as a doing-it-wrong notice.
* Compat   - Aligned with BuddyNext Pro 1.3.2. Install both updates together.
* Compat   - The chat bubble and its shared unread count need WPMediaVerse 2.8.0 or newer.

= 1.3.1 - December 2026 =

New attached-item feed cards with a comment preview and Congratulate, boxed poll and schedule panels in the post box, and Noto Emoji reactions.

* New      - Search shows each person the posts they may read, including followers-only, connections-only, members-only and only-me posts, with result totals, tab counts and pages that match.
* New      - An AI assistant can run member, feed, Space, moderation and community-overview actions through the Abilities API, with the same permissions, privacy and holds as the app.
* New      - Owners can turn any profile field off, Core fields included, which hides it everywhere and keeps every stored answer.
* New      - A card can be for signed-in members only: no guest, held member or suspended member sees it in a feed, Explore or on the post page, and search matches.
* New      - A new post or repost appears at the top of the feed in place, without reloading the page or losing your scroll position.
* New      - A gallery uploaded to MediaVerse is one feed post with every public photo in gallery order, and a photo added to it later joins that post.
* New      - A public MediaVerse album is one feed card with its title, cover and item count, and its photos no longer get a post each.
* New      - Feed items in the mobile app carry the one comment worth previewing under the post, the most reacted or else the newest, under the same privacy rules as the comment list.
* New      - Badge, course and certificate cards tell the app whether the viewer may congratulate, whether they already did, and a greeting to start from.
* New      - A feed card shows the one comment worth reading under its action bar, with Reply and View all comments opening the thread.
* New      - Badge, course and certificate cards have a Congratulate button that opens the comment box with a greeting and never sends it.
* Improve  - The Features tab can show a tag beside a row, which Pro uses to mark the AI features that use your AI key.
* Improve  - Every card inside a post is the same grey box with an icon and label, a bold title and one picture size.
* Improve  - The six reactions are Noto Emoji stills everywhere they show, the pickers lift and name a reaction, choosing one gives a single burst, and reduced motion keeps everything still.
* Improve  - With BuddyNext Pro, your own reaction button, the reaction count you point at and a comment's reaction play their animation while hovered or focused, and stay still on touch screens and for reduced motion.
* Improve  - A discussion card on Explore opens the forum topic page, like the feed card, and shows the same unavailable line when the topic is gone.
* Improve  - A badge card is a round gold-ringed medal with a Badge earned label and the level as a small chip.
* Improve  - The whole attached card opens its item, and its buttons fill a row on a phone.
* Improve  - An unanswered discussion says Be the first to reply instead of 0 replies.
* Improve  - An Explore event card for someone outside its open Space shows the title, date and one join action instead of a refusal.
* Improve  - An open Space that asks owners to approve joins offers Request to join wherever a join button shows, as the join route already treats it.
* Improve  - Album Delete shows only where MediaVerse allows it, and album and Space deletes go through MediaVerse with its own permission and rate-limit rules.
* Improve  - The poll composer is one boxed panel with two options to start, up to five, and an Ends in choice shown in site time.
* Improve  - The schedule and announcement settings use the same boxed panel as the poll and say the site time zone.
* Improve  - A post is a poll, an announcement or has a document, never two, and the composer asks before it replaces one.
* Improve  - An audio file in the composer shows its name, its length and a small player.
* Improve  - A new poll card shows no 0% bars or 0 votes: it reads Be the first to vote until someone votes.
* Improve  - A video or audio upload from the MediaVerse library plays in its feed card, one clip at a time.
* Improve  - Audio and video in a post play in place like a MediaVerse upload, and a clip with no file no longer shows a dead play tile.
* Improve  - Load more on the feed prefetches the next page, so the click is near instant.
* Improve  - All ten shipped languages are fully translated, and each core term uses one word throughout.
* Improve  - A signed-in member who opens a Log in link goes to the page the link points to, and a specific return page wins over the After login and After onboarding settings.
* Improve  - Tracking and one-time link parameters such as utm_source, fbclid and invite keys are dropped from return links, and a Space invite survives sign-up and onboarding.
* Improve  - Deleting or renaming a large member type works through its members in background batches.
* Improve  - Space rosters update in one step when someone is hidden, blocked or suspended, and a suspension's expiry is honoured at once.
* Improve  - The Suspensions tab pages through every active suspension, and Notifications tabs and totals leave out what the list hides.
* Improve  - Explore's newest members and member count stay fast on large communities.
* Improve  - Tap targets reach 40px and faint text reads at 4.5:1 in light and dark mode, and toasts wrap long text.
* Improve  - Get Started tells the owner the truth on a fresh site, and the Community menu lands in the theme's primary location, including on Reign.
* Improve  - A page builder's theme builder can no longer replace a BuddyNext page.
* Improve  - A video with no preview picture is a compact play row, like audio, and a video with a real poster keeps the 16:9 card.
* Improve  - Profile and Space Media tiles show a 44px play circle and the length on video and play audio in the tile with a progress line, and chat audio plays in a row in the bubble while chat video opens the private viewer.
* Improve  - Search results on a phone start at the top of the screen, with filters one tap away under Refine.
* Improve  - Every Explore card uses the same frame and author line, with the right label for each type.
* Improve  - A link preview picture shows on Explore and in the feed only when it loads and is landscape and at least about 500 by 260; otherwise the card shows the words, title and domain.
* Fix      - An open Space that needs a paid plan offers See plans to a signed-in member who does not have the plan, on the directory, the Space and its event teasers.
* Fix      - The page of an open Space that needs a paid plan shows one card naming the plan, to guests and non-members alike, instead of a private-space card under the paywall.
* Fix      - A post can no longer be scheduled for a time that has passed, and an announcement can no longer end before it starts.
* Fix      - A draft written in a Space is kept to that Space, and a home feed draft stays on the home feed.
* Fix      - The lightbox header leaves a gap between the author's avatar and name.
* Fix      - The Comment button no longer jumps the page: a post with no comments opens straight to the box without a placeholder, and the box takes focus without scrolling a tall card.
* Fix      - A photo, video or audio file the composer rejects stays in the attachment row with its reason, and Post waits for it.
* Fix      - A composer tool or panel close button is now a 40px target, and the More button shows a dot and says which tool is on when schedule or announcement is folded into it on a phone.
* Fix      - A member's Space list for Eventonomy events loads in a few queries however many Spaces they belong to, and a deleted Space no longer counts.
* Fix      - Signing in with Google, Facebook, GitHub, Discord or Apple as a member with two-factor on now opens the code step instead of a plain password form.
* Fix      - A member's email address is never shown as their name or handle, and an address no longer finds them in search; existing members are repaired on upgrade.
* Fix      - The search index follows every name and handle change, and a topic, job, listing or event whose source is gone drops out of results with the total corrected.
* Fix      - A suspended member is told they are suspended, with the appeal link, instead of being asked to log in, including when messaging or enrolling in a Learnomy course.
* Fix      - The notification bell and the who-reacted popup no longer open empty and jump when the list arrives: they start loading when you point at, focus or touch them, show the last list at once on reopen, and hold their final height while loading.
* Fix      - A suspended member can still be enrolled by a completed paid order, and only an active, charged Learnomy plan counts as paid.
* Fix      - A guest's My Spaces is empty on every screen instead of listing the public directory.
* Fix      - MediaVerse content is never deleted by BuddyNext; an album MediaVerse keeps is detached from the deleted Space and closed, and a rate-limited delete retries later.
* Fix      - A member hidden from you no longer shows in directories, search, suggestions, mutual counts, comments, leaderboards or notifications.
* Fix      - Members report only what they can see, a block no longer stops a report, and removed content cannot be reported.
* Fix      - Space banned words also apply to comments, forum replies, edits and the text of link previews.
* Fix      - A private account's held photo is narrowed with the rest of its content, and media held for review shows Pending review to its owner and moderators.
* Fix      - Space bans by a stronger actor take over cleanly, and site moderators can lift suspensions and ban in any Space from Community Admin.
* Fix      - A deleted member's comments keep other people's replies visible, and an edit can no longer blank a post.
* Fix      - Hashtags clear when a post's text is cleared, and compact post lists no longer count post views.
* Fix      - Article cards name what the member did, and an article's comment count leaves out hidden comments.
* Fix      - Email tokens with no value no longer leave a stray space, so an unknown plan reads Your membership.
* Fix      - Only the plugin behind a card type, such as discussions, jobs, events and courses, can create cards of that type.
* Fix      - Admin Spaces keeps the chosen sort across paging and search.
* Fix      - Like and Love reaction icons load in the app and in the who-reacted list, which read icon files that did not exist.
* Fix      - On a phone, a message in a conversation shows its Reply, React, Unsend and Delete buttons only after you tap it, instead of four buttons under every bubble.
* Fix      - A video uploaded in a chat, an edited post or an album keeps its real poster, like the composer's.
* Fix      - An app or AI assistant asking whether it may take an action gets the same answer the action gives, including for moderators, Space roles and switched-off features.
* Fix      - A MediaVerse photo comment that is removed, marked spam or restored updates its feed copy, and is no longer posted twice.
* Fix      - Posts and comments keep everything you type, including text like &lt;3 or -&gt;.
* Fix      - Posts in a Space that needs a paid plan show only to members who hold the plan, in every feed.
* Fix      - A post with a content warning stays covered on Explore, in search and on hashtag feeds.
* Fix      - The Following tab tells a member who follows people but has nothing new to read "Nothing new from the people you follow." instead of saying they follow no one.
* Fix      - A member whose profile is set to Only me no longer appears in the directory, search or suggestions.
* Fix      - A member can no longer take a page's address, such as messages or notifications, or the name buddynext as their handle.
* Fix      - A reshared post keeps the original's content warning.
* Fix      - A member locked out by another plugin's sign-in limit is told so instead of being told the password is wrong.
* Fix      - Switching off the installable app removes its manifest at once instead of up to an hour later.
* Fix      - Explore, Community Admin and Insights count members, Spaces and posts the same way.
* Fix      - Removing an app password that does not exist answers not found instead of a server error.
* Fix      - The wp-admin menu lists the same sections, in the same words and order, as the bar at the top of the BuddyNext admin.
* Fix      - Spanish shows Iniciar sesión for Log in.
* Fix      - Muting a member you have restricted, or restricting one you have muted, now says why it cannot instead of reporting success.
* Fix      - A "<" typed in an email template subject arrives as typed instead of as "&lt;".
* Fix      - A scheduled post that is cancelled or abandoned after failed publishes stays on its author's Scheduled tab as a draft instead of disappearing.
* Fix      - Background jobs queued while an update finishes wait for the job queue to start, so the first page load after updating logs no Action Scheduler notice.
* Security - Hardened member visibility, report, repost and suspension checks across every screen, REST route and integration.
* Security - The app translation route refuses an oversized request and limits how often one address may call it.
* Dev      - Abilities register through one registry on buddynext_register_abilities, and the 28 permission-only abilities that did nothing are gone.
* Dev      - New buddynext_space_albums_delete job, Handle::reindex_on_identity_change() and the buddynext_space_delete_chunk_cards action; discovery_exclude_sql() is deprecated.
* Dev      - The OpenAPI document adds GET /community-admin/overview, can_delete on albums, offender_suspended_by and redirect_to, and the developer docs add an Abilities API page.
* Dev      - New filters buddynext_emoji_url, buddynext_emoji_animated_url and buddynext_album_item_gets_own_card, a congratulate flag on buddynext_integration_card_types, and REST fields preview_comment, card.congratulate, emoji_url and animated_url.
* Dev      - A composer panel hook, buddynext_composer_panels, lets an add-on print a boxed panel under the post box beside the tool it adds through buddynext_composer_tools.
* Dev      - Filters buddynext_login_after_form and buddynext_login_panels let another sign-in door print its entry point under the password form and its panels after the sign-in and two-step panels.
* Dev      - The buddynext_safeguard_check filter now receives a seventh argument, true when the duplicate-post or new-member gate will hold the post anyway.
* Dev      - The buddynext_search_viewable_ids filter lets an integration narrow search results per viewer.
* Dev      - CronScheduler adds is_scheduled(), next_run(), find() and cancel(), and every Action Scheduler lookup or cancel in BuddyNext and BuddyNext Pro goes through it.
* Compat   - Tested with Jetonomy 2.1.0, WPMediaVerse 2.7.1, WB Member Blog 4.6.0 and WB Gamification 1.7.1. Aligned with BuddyNext Pro 1.3.1. Install both updates together.

= 1.3.0 - November 2026 =

Cards from your partner plugins show live facts and buttons, Eventonomy 2.0 events respect Spaces and plans, and the feed, Space delete and big-Space delivery stay fast at scale. Lockstep with BuddyNext Pro 1.3.0 - install and test both together.

* New      - Cards from Jetonomy, MediaVerse, WB Gamification and other partner plugins show live facts and up to two buttons, loaded once per page: discussions with replies, votes, Solved or Closed and tags, badges with the badge name and the member's level (left off when the member hides it), and documents with type and size. Points are not shown on a badge card.
* New      - A Space's Discussions tab shows Pinned, Solved and Closed and up to two tags on each topic, pinned topics first, and links to the whole forum.
* New      - Eventonomy 2.0 events follow your Spaces: members-only and Space-members levels, a preview with the right button for people who may not open an event, and event cards only for the people who can see them.
* New      - A member held out of the community cannot register for or buy an event, and event pages stay closed while the community is private.
* New      - A Space can have an optional Location that Space search matches and the About tab shows.
* New      - The Space Media tab, the profile Media tab, albums and album pictures page with Load more so a large library is fully reachable.
* New      - The Members list and CSV export can be filtered by member type, and the export follows the Active or Suspended tab.
* New      - Forum topics created by an import get their feed cards afterwards, at their own dates, in chunks.
* New      - A Space page shows an N new posts pill from that Space's own count, only for members who may read it.
* New      - Unfollow and Mute show an Undo button, and banning a member from a Space can record a reason that shows in the Banned members list.
* Improve  - Posting in a big Space delivers to its members in fixed-size batches, so one post no longer costs a query per member.
* Improve  - Deleting a forum Space removes its topics' feed cards and search rows.
* Improve  - The For you feed stays fast for members with many connections or interests.
* Improve  - Typed confirmation is required before the uninstall data wipe is switched on, and a settings import cannot switch it on.
* Improve  - Add-ons can name their own Features tab groups.
* Improve  - Mail has a dark theme in clients that support it, and declares its language and direction.
* Improve  - The post confirmation survives the page reload, the reaction button reads Like until you react, and the save button reads Bookmark.
* Improve  - Mark all read clears notifications in place, and admin Save stays off until a setting changes.
* Improve  - The profile visibility setting explains that the Members directory still lists the member.
* Improve  - Admin Home, Tools and Add-ons each have one main button, and phone tables keep readable columns inside a sideways scroll.
* Improve  - The post composer is a rounded card with Post and Article text tabs, a Write article button, matching 40px audience and Post controls, tinted initials when you have no photo, a clearer keyboard focus ring and a Draft saved note, and on phones the extra tools fold behind one More button.
* Improve  - Notices show two at a time on a desktop and one on a phone, in one width with a labelled close button, Escape to dismiss and a counting-up points figure, and add-ons raise theirs through the same bnToast function.
* Improve  - Member Blog writing is called Articles everywhere: the Space tab, its heading, the settings and the write page.
* Improve  - Member search, the wp-admin Members list and the Email Log show each member's own avatar instead of initials.
* Improve  - Default email templates (verification, welcome, follows, connections, Spaces, moderation, digests, messages, media) are translated in all ten shipped languages.
* Improve  - A badge's feed card is withdrawn when its credential expires and comes back with the same card when the member earns and shares it again.
* Improve  - Translation-ready: all user-facing text is wrapped for translation and extracted, the language files are in step with the code, and new release checks catch unwrapped text, concatenated sentences, unordered placeholders and missing plurals.
* Fix      - A suspended member who has not finished onboarding reaches the account status page to read the reason and appeal.
* Fix      - A suspended member earns no gamification points, badges or levels and is left off the leaderboard (with WB Gamification 1.7.0 or later) while suspended; points earned before stay.
* Fix      - Nobody can suspend the site owner's account; administrators can still suspend other administrators.
* Fix      - A member banned from a Space before Discussions was switched on cannot post in the new forum.
* Fix      - A plan-gated Space's forum is private, and wp buddynext repair-discussion-visibility fixes forums linked before this release.
* Fix      - A suspended member sees one banner with the reason and a link to appeal, and Skip setup works with JavaScript off.
* Fix      - A guest no longer learns of private pictures over REST, and a suspended member's Media tab shows nothing.
* Fix      - The avatar cropper and the emoji picker work from the keyboard: focus moves in, the arrow keys move, Tab stays inside the cropper, and Tab or Escape closes the emoji picker, and Escape returns focus to the button that opened it.
* Fix      - Dialogs hold Tab correctly in Safari and on iPad, and a mistyped email setting is refused with a message instead of being emptied under "Settings saved".
* Fix      - A suspended member no longer gets an error toast on every page, and the Arabic sign-up page no longer scrolls sideways.
* Fix      - Buttons, switches and filter rows are 40px tall on a phone, and text longer than its field ends in an ellipsis.
* Fix      - Onboarding shows one step even while its script is still loading, and moderation emails carry no unsubscribe link.
* Fix      - Partner cards use one square thumbnail at every width and fall back to text when a picture fails.
* Fix      - Search no longer lists a switched-off partner's rows, and they return when the partner does.
* Fix      - The albums grid on a phone no longer scrolls sideways when a title is long, and album titles show apostrophes and dashes as typed.
* Fix      - Keyboard shortcuts do nothing while focus is in a form or a dialog.
* Fix      - Outlined buttons, form fields, chips, switches and muted text meet WCAG contrast in light and dark mode.
* Fix      - Emails are built in the recipient's language, and times are correct in every timezone.
* Fix      - A new member who signs up from a Space's invite link joins that Space when onboarding is off.
* Fix      - Forum joins, leaves and roles stay in step with the Space, and a forum linked to a Space cannot be edited away from it.
* Fix      - Background jobs that continue in chunks no longer queue the same next chunk twice, and the 1.3.0 upgrade clears duplicate jobs older versions left queued.
* Fix      - The post menu, the Posting to popover and the emoji sheet work from the keyboard, and Report and Restore defaults open on the safe choice.
* Fix      - The bulk bar no longer covers the table on a tablet, so Apply can be tapped.
* Fix      - A toast no longer lands on the cookie notice, and a malformed sign-up email says so.
* Fix      - A member who hides their level and points no longer shows the level on their badge card or in the app, and their points figure is left off the leaderboard for viewers who may not see it; administrators and moderators still see it.
* Fix      - A suspended or blocked member cannot send kudos by any route, and the owner of the site can never be suspended or struck.
* Fix      - A suspended member's albums are hidden, album titles show as typed, and a scheduled post from a suspended or banned author goes back to drafts instead of publishing.
* Fix      - The Space sidebar Members preview no longer lists suspended members.
* Fix      - Navigation switched off and on again no longer switches Articles in Spaces off, and the Integration Settings card follows the Navigation switch on screen.
* Fix      - Spam, trash or delete on an article comment now removes it from the article's feed card, edits and deletes on the card reach the article, replies keep their thread, and a held comment appears once approved.
* Fix      - Editing an article that is already public no longer posts it to the feed as new or brings back a deleted card, and a member who verifies their email gets cards for their 20 newest articles.
* Fix      - A suspended or pending member can no longer delete articles or upload article images, and an article started from Write for this Space keeps its Space when the draft is reopened.
* Fix      - A Space with no articles shows one Write for this Space button, and the reading dashboard's browser tab says My reading.
* Fix      - Editing or deleting an article comment can no longer rewrite the forum reply that happens to share its number.
* Fix      - Unsharing a badge hides its card even after the member changed their handle, and Gamification notices open the recipient's own profile tab, or the profile when the tabs are switched off.
* Fix      - A Space leaderboard shows Your position only to that Space's members, visitors no longer see the Your Badges and Your Streak widgets, and the Space leaderboard and settings use the site's own name for points.
* Fix      - The achievements API no longer returns a share link for a badge the member has not shared.
* Fix      - Pinned topics stay at the top of a Space's Discussions list, integration cards keep a valid third button such as Download, and a signed-out visitor on a private Space's event is asked to request to join.
* Fix      - Forum imports and partner card re-placing queue jobs that fit Action Scheduler's argument limit, so a big Space's cards are not refused.
* Fix      - Pending approval details show the account type the member chose, and account emails show sign-in and community links as clickable links.
* Fix      - A mistyped address in an empty Reply-To, From or alert email setting is refused and the field stays empty instead of saving the admin email.
* Fix      - The reason given for a Space ban is kept in the moderation log, and the report queues say what was reported (member, post, comment or space).
* Fix      - The Members screen Active tab no longer lists suspended members, and the member CSV export and the privacy export show dates in the site timezone and export every invitation.
* Fix      - Searching the Spaces page for a place finds the Spaces whose Location matches.
* Fix      - Admin textareas can be resized again, sortable column headings look like the others, and line breaks show in the cookie notice and the sign-up panel's featured quote.
* Fix      - The remaining default emails (follow request, comment reply, Space join and role messages, moderation notices, reinstated account) now arrive in the member's language in all ten shipped languages.
* Fix      - Renaming a course, or changing its picture or address, now updates the posts members already have in the feed, and a certificate issued afterwards upgrades the existing post instead of adding a second one.
* Fix      - Search no longer lists a blocked member's jobs, events, listings or discussions to the person who blocked them, and a member held back by approval or by a partner plugin is not found by name.
* Fix      - A sign-up that a partner plugin holds back, such as an unverified Career Board account, is no longer welcomed or listed in Members until it is released.
* Fix      - A suspended member can no longer start, reply to or send group text messages in direct messages and the send is refused, though the screen may show the private-community notice instead of the suspension reason; creating a group and sending an attachment-only group message still need a WPMediaVerse update.
* Fix      - Opening a post menu from the keyboard moves focus to the first item you can see, and Article re-sync and image crop jobs no longer queue twice.
* Fix      - A forum you pick under a Space's Integrations stays linked when you save, a forum you may not link says so, and deleting a linked forum in Jetonomy unlinks it from its Space.
* Fix      - A private Space's leaderboard total no longer shows members 0, or a non-member the member count, after the other loaded the board first.
* Fix      - A post you have reacted to shows its reaction icon next to the label again, instead of a blank gap.
* Fix      - The notification badge and tab counts no longer include notifications the bell hides, and blocking or muting someone refreshes them at once.
* Fix      - A member banned from a Space is no longer offered Request to join on that Space's event.
* Fix      - A feed photo whose large size is missing on the storage now shows from its WebP copy or the original instead of a broken image.
* Fix      - A suspended member no longer earns points from kudos, because kudos to a suspended member is refused.
* Fix      - A suspended member cannot create a group conversation once WPMediaVerse offers its group-create filter; it does nothing on older versions.
* Security - The privacy export lists invitations by email and the uninstall keeps the owner's settings unless the delete-data option is on.
* Security - Profile tabs from a partner are kept per kind of viewer (owner, signed-in member, visitor), so a login-only academy's course list is no longer shown to the wrong one when the site uses a persistent object cache.
* Dev      - Filter buddynext_card_live, buddynext_card_facts and buddynext_card_actions let a bridge supply live card values, and buddynext_safeguard_check passes what is being written as a sixth argument.
* Dev      - The release zip is built with every file compressed and the build fails on any stored PHP file, so the store upload firewall no longer blocks it.
* Dev      - Filter buddynext_member_hold_meta_keys lets a plugin hold a sign-up back, and IntegrationActivity::refresh_cards_by_meta() is the one door that brings every card of a partner object up to date in batches.
* Compat   - Space discussions need Jetonomy 2.1.0 or later: on an older Jetonomy they stay off, your forums and posts are kept, and Integrations says which version turns them on; a forum already linked to a Space cannot be opened up through Jetonomy's own edit there.
* Compat   - Tested with Jetonomy 2.1.0, WPMediaVerse 2.7.0, Eventonomy 2.0.0, WP Career Board 1.8.6, Learnomy 2.4.1 and WB Gamification 1.7.0; keeping suspended members off the leaderboard needs WB Gamification 1.7.0. Install BuddyNext Pro 1.3.0 together with this release.

= 1.2.9 - November 2026 =

Communities in Korean, Arabic and other non-Latin languages work end to end, removed posts are closed, and media privacy and reporting follow the owner. Lockstep with BuddyNext Pro 1.2.9 - install and test both together.

* Improve  - Integration Settings is one table, with a row per integration and a column per surface.
* Improve  - Main Navigation lists every rail item, marks items from other plugins as Add-on, and manages Media, Discussions, Events, Leaderboard and the My spaces switcher.
* Improve  - The setup wizard sets the site title from the community name, makes the feed the home page by default and adds a Community menu.
* Improve  - Community moderators can moderate media, and report queues offer Remove content on media reports.
* Improve  - The composer shows the site's story length and follows the Post stories permission, and Stories has its own row in settings.
* Improve  - Profile URL fields show the full path, not just the site.
* Improve  - Demo content sends no mail, keeps space albums out of Explore and removes only its own hashtags.
* Fix      - A removed post is closed to its author and to every reaction, comment and share.
* Fix      - Spaces with Korean or other non-Latin names open, can be deleted by typing their name, and their categories filter the spaces directory.
* Fix      - Hashtags in Korean, Japanese and accented letters open and can be followed.
* Fix      - The streak strip shows a whole, translated weekday letter in every language, one per day.
* Fix      - Messages tab counts show in full on desktop.
* Fix      - Turning off Member Reporting in MediaVerse removes the Report button from the media viewer.
* Fix      - A profile with only social links keeps its About tab.
* Fix      - The rail highlights Profile on your own profile, not Members.
* Fix      - The More menu on tab bars opens its links on iOS Safari.
* Fix      - Ending a story in its first two minutes leaves no broken post, and a photo a post also uses is kept.
* Fix      - A queued email whose sender's account was deleted is not sent.
* Fix      - A settings switch reached by keyboard near the bottom of a long settings tab is no longer hidden behind the Save bar.
* Security - A photo made private within two minutes of upload stays private instead of becoming public with its feed post.
* Security - Space invites no longer reveal which usernames exist, and login attempts are limited per account.
* Security - Choosing a space category requires permission to create spaces.
* Compat   - Aligned with BuddyNext Pro 1.2.9. Install both updates together.

= 1.2.8 - November 2026 =

Owners lay out the profile form, tab bars fold what does not fit into More, every tab is managed in Settings > Navigation, and two QA rounds of fixes. Lockstep with BuddyNext Pro 1.2.8 - install and test both together.

* New      - Each profile field has a Width (Auto, Half row, Full row), so short fields such as ZIP and City can share a row on the profile form and sign-up.
* New      - A profile field group can carry a short intro, shown above its fields on Edit Profile and sign-up.
* New      - Profile, space, settings and feed tab bars show every tab that fits and fold only the rest into a More menu.
* New      - Settings > Navigation lists every profile and space tab members can see, including tabs added by integrations, in the order members see them.
* New      - The stories bar sits at the top of the home feed, and the composer can also add a post to your story.
* New      - A space category can be limited to main spaces, subspaces or both.
* New      - A member type can be set so members pick it once, with a warning before they do.
* New      - Members can sign in with their @handle on every BuddyNext login form.
* Improve  - On phones the BuddyNext admin menu folds behind one Section and Tab button.
* Improve  - A feature with its own settings links to them from Platform > Features, inside the BuddyNext admin.
* Improve  - Bulk delete asks first and names the count, and Spaces and Members report what really happened, including failures.
* Improve  - Integration Settings name each companion's next step: Activate, Install or Needs BuddyNext Pro.
* Improve  - The brand colour flows into emails, the installed app and receipts; with none picked, everything uses the accent your site shows.
* Improve  - Send test in the email editor sends what is in the editor, even unsaved, and names the address it went to.
* Improve  - Accounts an administrator creates are verified, and the unverified-account cleanup only touches accounts made on BuddyNext's own sign-up.
* Improve  - The first page after signing in, signing up or a two-factor step is never served from a page cache.
* Improve  - Your own profile shows Share profile and Share to feed in the action row while they fit.
* Improve  - A locked profile says who can see it and offers the Follow, Connect or upgrade that opens it.
* Improve  - Editing a post keeps its paragraphs, mentions and hashtags, and @mention and #hashtag suggestions appear while editing and replying.
* Improve  - Leaving a space or withdrawing a join request asks first and says why when it cannot be done.
* Improve  - Turning In-app notifications off only clears the bell; email, push and digests keep working.
* Improve  - Unblock, unmute and unrestrict confirm the result.
* Improve  - The photo viewer keeps keyboard focus, online status reads without colour, and search announces how many results came back.
* Improve  - Translations are complete for 10 languages.
* Fix      - With Rank Math or Yoast active, a shared profile or post shows its own link, title and picture instead of the hub or home page.
* Fix      - A shared member profile uses the cover photo when the profile is public.
* Fix      - Every profile and space tab can be hidden, renamed and reordered, including Portfolio, About and Network.
* Fix      - The profile header has even spacing, and a pending connection request keeps the action buttons in place.
* Fix      - Sidebar Follow buttons are lighter and leave room for the member's name.
* Fix      - Ending an announcement removes that announcement's card, not the first one on the page.
* Fix      - The viewer's Delete and a tile's Remove both move media to the trash, and Allow downloads applies without a reload.
* Fix      - Directory labels and member-type badges stay on cards after a search, filter or page change.
* Fix      - The stories bar's script loads, so members can add and open stories.
* Fix      - A password reset that hits the rate limit stays on the form with an error.
* Security - Space email invites give one neutral answer and are rate limited.
* Security - Email editor previews run in a sandboxed frame.
* Security - Updates of BuddyNext and BuddyNext Pro are checked for Wbcom's release signature before they install; the result is logged and the update installs either way.
* Dev      - New filter `buddynext_max_media_per_post` sets how many files a post may carry (default 4).
* Dev      - Profile fields carry `width` and groups carry `intro` on the profile-field REST routes, the member profile response and `buddynext_register_profile_field()`.
* Dev      - Registered profile and space tabs appear in Settings > Navigation automatically; `integration` and `description` label the row.
* Dev      - Write APIs for joins, bookmarks, shares and last activity take an optional source time for importers.
* Dev      - Browser event `buddynext:post-counts` pushes new reaction, comment and share totals into post cards.
* Dev      - Schema updates apply on the first request of any kind, one request at a time, with data migrations queued.
* Compat   - Tested with WPMediaVerse 2.6.3.

= 1.2.7 - October 2026 =

Multisite support, an addon framework, hand-off moderation roles that hold up inside spaces, and a long list of fixes from two QA rounds. Lockstep with BuddyNext Pro 1.2.7 - install and test both together.

* New      - Multisite: one community runs on the network's main site, BuddyNext is Network Activated, and nothing of it loads on a subsite.
* New      - Addon framework: a partner addon lists its modules and BuddyNext wires each one behind a guard, with a Building an Addon guide and a public API table.
* New      - Profile panels and the Portfolio tab now live in BuddyNext itself, so any addon can add a panel to a member's profile.
* New      - A space can be linked to a partner object, such as a Learnomy course, with a Linked to tab in space settings and a Remove action that keeps every member.
* New      - Space owners can choose which of the space's tabs it opens on, including tabs added by addons.
* New      - Site owners can change a space's owner from the Spaces list.
* New      - Every optional email ends with a Stop emails like this link; welcome, verification and billing emails do not.
* Improve  - Post in spaces and Moderate spaces count a member's community role inside the spaces they belong to, so a community Admin who is a plain member can still post when the rule is Moderators and up.
* Improve  - Community Admin, its invites, report links and its menu entry follow Review the moderation queue, so a stricter Moderate spaces rule no longer locks community moderators out.
* Improve  - Who can create spaces is set in one place, Members > Roles & Capabilities, and the update moves a stricter earlier choice there.
* Improve  - Navigation Visibility closes a section everywhere it appears: header menu, theme page list, sidebar, profile, mobile bar and post bylines, with a clear not-available page.
* Improve  - Escalated reports show as escalated, escalating twice does nothing, and community admins get a bell notification.
* Improve  - Members can report a space, and every member who can decide appeals is told about a new one.
* Improve  - Emails name who did what and where, use the community name everywhere and fit a phone screen.
* Improve  - Announcement and new space post emails name the space and quote the post.
* Improve  - Settings export leaves out versions and setup state, covers Pro settings and keeps secrets out; import reports what it applied and skipped.
* Improve  - Each social login provider is one row with its keys collapsed, and the Save bar stays in view on long settings tabs.
* Improve  - With BuddyX, BuddyX Pro or Reign active, the colour mode setting says the theme's own setting wins and links to it.
* Improve  - Searching a member's exact handle in the directory lists that member first.
* Improve  - Dates follow the site language, and sign-in accepts a member's handle.
* Improve  - BuddyNext's inputs, links, buttons and lightbox keep their own look on Astra, GeneratePress, Kadence and Blocksy.
* Improve  - The members directory loads Jetonomy avatars in one query instead of one per member.
* Improve  - Update and licence requests go to updates.wbcomdesigns.com, and fall back to wbcomdesigns.com on their own if it cannot be reached.
* Fix      - A comment on a forum discussion card sends one email, not two, and mirrored writes between a feed card and a Jetonomy topic send no duplicate notification.
* Fix      - Divi Theme Builder headers keep their styling on BuddyNext pages.
* Fix      - A Terms page that is a draft, private, password protected or in the trash now warns the owner instead of breaking sign-up.
* Fix      - Settings warnings, such as a choice that is not available, now show after saving instead of a plain Settings saved.
* Fix      - Editing a member in the admin with an invalid email address now says so instead of silently keeping the old one.
* Fix      - Report retention counts from when a report was closed, not when it was filed.
* Fix      - Clearing the sign-in panel image shows the gradient instead of an empty image.
* Fix      - The upgrade link in the plan-limit error when creating a space opens the plans page.
* Fix      - Reporting from a single post page confirms the report and shows the post as reported.
* Fix      - Comment replies notify the parent comment's author once, and a member who cannot see a post gets no mention notification.
* Fix      - Scheduled posts clear their schedule when published, and the admin Cancel and Publish actions keep the page and show a real error.
* Fix      - The Articles tab lists published posts only, and co-written posts show a Co-written with badge.
* Fix      - The post editor has the emoji picker, poll option labels follow the live percentage, and Download follows the media's download setting.
* Fix      - The photo picker works in Safari.
* Fix      - A video without a poster shows as a playable tile in messages, and the picker offers audio files.
* Fix      - Moderation errors carry their proper status and never show database text to members.
* Fix      - The invite dialog can send another invite after a successful one, and banning an already banned member no longer errors.
* Fix      - Changing the role of someone who is not a member of the space is refused.
* Fix      - The retired bulk moderation admin page redirects to Automation instead of showing an empty page.
* Dev      - New hooks buddynext_register_addons, buddynext_addon_module_failed, buddynext_space_link_sources, buddynext_space_linked, buddynext_space_unlinked, buddynext_member_suite_panels and buddynext_export_option_prefixes.
* Dev      - New REST routes GET members/{id}/portfolio and GET and DELETE spaces/{id}/links, and /app/config adds profile panels and card types.
* Dev      - The Abilities catalog lists Interact with posts and Dismiss reports, matching Roles & Capabilities.
* Compat   - Requires WPMediaVerse 2.6.2 or later for messages. Aligned with BuddyNext Pro 1.2.7. Install the updates together.

= 1.2.6 - October 2026 =

Fixes for mentions, polls, Explore covers, linked forums and moderation reasons, plus a release gate that ties every change below to a test. Lockstep with BuddyNext Pro 1.2.6 - install and test both together.

* New      - Developers can send every BuddyNext Log in link and guest gate to their own login page with the buddynext_login_url filter.
* New      - Space owners can unlink a space's discussion; the forum and every space member stay, and Discussion can be turned on again later.
* New      - The installable app uses your WordPress Site Icon, with the BuddyNext icons as the fallback when none is set.
* Improve  - Community moderators can remove any comment and review posts from suspended or shadow-banned members without being WordPress administrators.
* Improve  - Open-ended suspensions, appeals, editing other members' posts and comments, site-wide announcements and role changes are now permissions you can hand to community admins or moderators under Roles & Capabilities.
* Improve  - Anyone you give "Edit anyone's profile" can now also change a member's self-chosen member type and open the profile editor from a page using the members shortcode.
* Improve  - Explore shows each integration activity as its own card: events with their date, place and cover, badges with their artwork, and jobs, listings, courses and "open to work" with their details.
* Improve  - The readme lists the minimum version of each integration plugin and what happens on an older one.
* Improve  - Every date and time stored in UTC now shows in the site timezone on member and admin screens, through one shared formatter.
* Fix      - Finishing a word while @mention or #hashtag suggestions are still loading no longer opens a stale list or inserts "null" into a post or comment.
* Fix      - Logged-out visitors see the real poll percentages instead of 0% on every option.
* Fix      - Opening an admin screen whose feature is switched off, such as AI Moderation, now says the feature is off and links to Features, instead of claiming the setting moved.
* Fix      - On sites using Redis or Memcached, new, deleted and pinned comments show in the comment thread right away instead of after several minutes.
* Fix      - On sites with an object cache, a member who votes, comments, reacts or edits a post sees the change straight away after reloading the feed, a space or a profile.
* Fix      - On sites with an object cache (Redis, Memcached), a blog post's card shows its edited title and a featured image added after publishing straight away, not hours later.
* Fix      - Explore space cards show the space cover, the same picture as the Spaces directory.
* Fix      - A shared badge shows its artwork and what it was awarded for in the feed, including badges shared before this update.
* Fix      - A space cover the owner repositioned shows the same part of the photo on Explore and in the Spaces directory as on the space page.
* Fix      - Initials on the generated picture for members without a photo are readable on every colour.
* Fix      - A private space's linked forum lets in members who joined the space before the forum was linked.
* Fix      - Warnings and strikes sent from the app, an integration or the API need a reason, the same as in the moderation dialog.
* Fix      - The Docs link on the Get Started, Automation and Integration Settings screens opens the matching help page.
* Fix      - On phones the Spaces directory shows featured spaces once, in the strip at the top, instead of again at the bottom of the page.
* Fix      - Changing your member type on the edit profile page no longer warns about unsaved changes when you leave; the type already saved.
* Fix      - With email verification on, a site administrator now reads as verified in the app and the verification status check, matching every page that already let them through.
* Fix      - Search no longer shows deleted members, including ones removed by another plugin, and the update clears search entries for members, posts and spaces deleted before this version.
* Fix      - Community moderators are told about new reports, and the notification opens the front-end moderation queue instead of a wp-admin screen they cannot open.
* Fix      - A post from a shadow-banned member, or a suspended member whose posts are hidden, no longer opens for other members by direct link or through the app.
* Fix      - Community admins are offered an open-ended suspension in the suspend dialog, as their role allows.
* Fix      - Space owners and moderators see the new-report setting in their notification preferences.
* Fix      - Birthdays and other date-only profile fields no longer show a day early or late on sites whose timezone is not UTC.
* Fix      - Profile Strength no longer counts a section as complete while a required field in it is empty.
* Fix      - A space moderator can no longer ban or remove a member who outranks them, and moderators can no longer warn, strike, suspend or shadow-ban one; those controls are hidden.
* Fix      - Notification types that only reach the site owner are no longer offered to members in notification settings or the app.
* Fix      - After a space unlinks its discussion, banning or removing a member still removes their forum access, and turning Discussion back on offers the old forum.
* Fix      - The Messages screen shows the standard empty state when you have no conversations.
* Dev      - The PHPUnit suite installs its tables before the first test, so it runs on a fresh test database.
* Dev      - New buddynext_integration_card_types and buddynext_integration_card_preview filters give an integration's activity one label, icon and set of details on the feed and on Explore.
* Dev      - The password reset email always opens the BuddyNext reset screen, and a login, signup or reset link filter that returns WordPress's own address no longer loops.
* Dev      - Integration notification types can declare an audience of owner or moderator so BuddyNext offers the setting only to the people who receive it.
* Compat   - Tested with Jetonomy 2.0.3, WB Gamification 1.6.7 and BuddyPress Member Blog 4.4.0. Aligned with BuddyNext Pro 1.2.6. Install the updates together.

= 1.2.5 - October 2026 =

Plans you can sell through Make, Zapier or n8n, tighter blocks and space bans, readable colours on every theme, and a long list of fixes. Lockstep with BuddyNext Pro 1.2.5 - install and test both together.

* New      - Select several notifications and delete them together.
* New      - Linking an existing forum to a space brings its members across, once.
* New      - Edit cover and Edit avatar are one click away on the profile.
* New      - Signing up returns the visitor to the page they came from.
* New      - The access webhook takes grant_plan, extend_plan and cancel_plan, so Make, Zapier or n8n can sell plans taken elsewhere (plans need BuddyNext Pro).
* New      - The access webhook can create the account for a buyer who has none yet, off by default.
* New      - The Webhooks screen shows the endpoint, a request to copy and the last ten inbound requests.
* Improve  - Joining a space turns on notifications for its new posts by default.
* Improve  - The new-follower email names the follower.
* Improve  - Search Date and Sort filters work, results link where they should, and filters show only when applied.
* Improve  - Trending Topics counts the posts in its window.
* Improve  - Moderation holds the daily work and Automation holds what is set once.
* Improve  - Warnings and strikes carry a reason, and administrators can resolve appeals.
* Improve  - Badges, state labels, letter avatars and small text are readable on every theme, light and dark.
* Improve  - Digests reach members on default preferences, follow each type's frequency and stop when switched off.
* Improve  - A replaced avatar or cover gets a new file name, the old file is removed after a day, and deleting a member or space removes its images.
* Improve  - Only a real page visit counts as a profile view.
* Improve  - The Moderation Log filters have visible labels and fit on phones.
* Improve  - The This week card reads its read rate as read (46%).
* Fix      - Editing a Multi-select (advanced) field saved in 1.2.4 no longer empties or wipes its choices, and choice labels survive an edit.
* Fix      - A member banned from a space can no longer comment, react, share, vote or bookmark there.
* Fix      - A blocked conversation turns read-only for both members, and the member who blocked can unblock from it or from the other member's Message link.
* Fix      - Editing a post no longer makes its old hashtags count as new in Trending, and updating repairs the dates an earlier update changed.
* Fix      - People to follow keeps saying Request sent after a reload on sites with an object cache.
* Fix      - Website and other address fields refuse a bare word on every screen.
* Fix      - Picking a space category no longer leaves All Spaces highlighted.
* Fix      - A document on a post opens for whoever may read the post.
* Fix      - Learnomy's private academy setting works again while BuddyNext is active.
* Fix      - Old profile addresses keep working, and handles accept hyphens and underscores.
* Fix      - Notification counters follow deletes, and bulk Hide and Restore count real changes.
* Fix      - The Registration and Login redirect hints show the current wording.
* Fix      - The spaces table can be created on MyISAM and older InnoDB hosts.
* Fix      - The schedule tool shows only to members whose plan includes scheduling.
* Fix      - A profile field that fails to save is announced to screen readers with its error.
* Fix      - The Explore header says 1 space, 1 member and 1 post instead of a plural.
* Security - Followers-only and connections-only media no longer open to every member, and a privacy sync never widens a file.
* Security - A pending follow is not a follow, and a private account stays out of discovery.
* Security - A member's moderation standing is shown to site staff only.
* Security - The access webhook refuses a replayed or concurrent copy of a signed request, and role changes through it are off unless the owner allows them.
* Security - Reports refuse a message or media id that does not exist.
* Security - An account the access webhook creates is always a plain member, whatever the site's default role is set to.
* Dev      - New filters buddynext_access_webhook_cancel_plan, buddynext_feed_image_variant, buddynext_integration_notification_payload and buddynext_trending_topics_hours, and the action buddynext_access_webhook_completed.
* Dev      - The REST API reference is regenerated for 1.2.5.
* Compat   - Tested with WPMediaVerse 2.6.2 and Jetonomy 2.0.1. Aligned with BuddyNext Pro 1.2.5. Install the updates together.

= 1.2.4 - October 2026 =

Paid membership rebuilt around one plan card and one checkout, a wider app API, faster pages and a long list of fixes. Lockstep with BuddyNext Pro 1.2.4 - install and test both together.

* New      - Members can add and remove photos on a post they already published.
* New      - The header bell opens a preview of recent notifications on desktop and tablet.
* New      - Public posts on a public site can be shared to social networks by members and guests.
* New      - The leaderboard can be browsed in full, page by page, and each space has its own Leaderboard tab.
* New      - Removed files can be restored from the Trash, not only folders.
* New      - Appearance > Layout sets community pages to full width, the theme's width or a custom width.
* New      - Tools can check and repair the database tables and restore the default email wording.
* New      - Email Log can be searched by recipient.
* New      - A new webhook endpoint shows its signing secret once, with a Copy button.
* New      - The app API covers the Explore deck, featured spaces, space header, tabs, team and roster, profile tabs, onboarding steps, notification badges, privacy settings, standing and sign-in accounts.
* Improve  - Uploads show how much of each file has been sent, several videos can be uploaded together, and Post waits until media is ready.
* Improve  - Logging in returns visitors to the page they came from, from every Log in link and from wp-login.php.
* Improve  - Finishing onboarding lands a new member on the activity feed.
* Improve  - Lists use WordPress's /page/N/ addresses, a page past the end answers Page not found with a way back, and profile tabs are paged.
* Improve  - See more expands a long post in place on the feed.
* Improve  - A member is notified once per person per post for reactions, and reactions are bell-only.
* Improve  - The bell number counts what is new since the bell was last opened and still unread.
* Improve  - Clicking the New posts pill puts the posts it counted at the top of the feed instead of reloading the page.
* Improve  - Toasts show one at a time on phones, never repeat a counter, and sit above the Save bar.
* Improve  - The Roles screen lists every ability an owner can grant, including reacting, sharing, bookmarking and voting.
* Improve  - New sites suspend a member at 5 strikes and never ban automatically; saved values on existing sites are kept.
* Improve  - Every suspension carries a reason the member is told.
* Improve  - The free licence is activated in the background, stops when the store refuses, and tells the owner why with a Retry button.
* Improve  - A sub-space names its parent on its page and in the Spaces sidebar.
* Improve  - On Plain permalinks the owner is told BuddyNext needs pretty links, with a one-click fix.
* Improve  - Site search stays with WordPress; ?s= is no longer redirected to community search.
* Improve  - Feed pages, the Members directory and every request run fewer database queries.
* Improve  - Admin screens use one save wording, sentence case and "members" throughout.
* Fix      - Nobody could register on a new site because consent was required with no checkbox shown.
* Fix      - Signup refusals that were not about a single field are shown to the visitor.
* Fix      - Registration redirects saved in settings are followed, including an off-site address.
* Fix      - Choosing Admin approval in the setup wizard holds new members for approval.
* Fix      - Setup wizard: Go to dashboard no longer adds sample content.
* Fix      - Every declared transactional email is delivered, not only verification and welcome.
* Fix      - Deleting posts lowers their hashtags' counts, and old counts are repaired once.
* Fix      - Guests see a member's public albums instead of No albums yet.
* Fix      - Invite-only spaces no longer offer a join request, and My Spaces filters by category.
* Fix      - Approving a join request runs the same checks as joining.
* Fix      - A missing post answers 404 on edit, delete, pin and unpin.
* Fix      - Photo alt text comes from WPMediaVerse, not the upload title.
* Fix      - Deleting a comment in the media lightbox removes its copy on the post.
* Fix      - The app's own files are cached correctly when their paths contain spaces, and a version update is never answered with the old copy.
* Fix      - Hiding Jetonomy from navigation also hides the Discussions link in the rail.
* Fix      - A reaction clicked in the photo lightbox right after it opens is saved on the post and stays highlighted.
* Fix      - The cookie notice button uses the site's accent colour on theme pages.
* Fix      - Deleting a post from its own page returns to the activity feed instead of leaving an empty page.
* Fix      - Opening the bell also clears the notification number on the side rail and the phone navigation.
* Fix      - Phone layouts of the directories line up, and the Members toolbar no longer leaves a lone view switch at tablet width.
* Security - Members-only posts no longer appear on Explore, in link previews or with their link preview over the API.
* Security - Posts in private and secret spaces stay out of Explore and profiles, and every route of a secret space answers a stranger like a missing space.
* Security - Profiles no longer reveal the secret spaces a member belongs to.
* Security - Albums list only the photos the viewer may see and never show a hidden cover.
* Security - React, share, bookmark and poll vote follow the member's ability on the server, not only in the page.
* Security - Unlisted membership plans stay out of the public API.
* Dev      - New filters buddynext_rest_space_item, buddynext_member_hold and buddynext_reaction_choices, and partner notifications can opt into BuddyNext email.
* Dev      - Integration cards can be rewritten in place (IntegrationActivity::rewrite), and bridges name the features that need a newer partner version.
* Dev      - The REST API reference is regenerated for 1.2.4.
* Compat   - Aligned with BuddyNext Pro 1.2.4 and WB Gamification 1.6.6. Install the updates together.

= 1.2.3 - October 2026 =

Bug-fix release: directory pagination, guest log-in return links, block theme support and a set of smaller fixes. Lockstep with BuddyNext Pro 1.2.3 - install and test both together.

* Improve  - Pages with document uploads read the documents settings once per request instead of up to three times.
* Fix      - Members and Spaces directory pages 2 and beyond open instead of showing Page not found.
* Fix      - The Members directory no longer prints a line of code under the member grid, and the buddynext_members_after hook now fires.
* Fix      - Log in links on the guest banner, the media lightbox, the profile editor and the login prompt return members to the page they were on.
* Fix      - On block themes such as Twenty Twenty-Five, community pages show the theme's own header and footer and no longer log a deprecation notice on every load.
* Fix      - Community pages expose a single main landmark when the theme already provides one, so screen reader skip links land in the right place.
* Fix      - Dropdowns on BuddyNext admin screens show their arrow again.
* Fix      - Report is no longer styled as a destructive action in the post options menu, matching the profile menu.
* Fix      - Removing a file no longer promises a 30-day restore that the Files tab does not offer.
* Fix      - The activity feed no longer fails on sites running an older WPMediaVerse.
* Security - The invite-link endpoints answer "not found" for a secret space the member cannot see, so its existence is not revealed.
* Dev      - The REST API reference documents the shared_post field on re-shared posts.

= 1.2.2 - September 2026 =

Moderation moves to Community Admin and each space's own tab, Files gain folders and a Trash, gamification and messaging follow their partner plugins more closely, and a broad accessibility and reliability sweep. Lockstep with BuddyNext Pro 1.2.2 - install and test both together.

* New      - Space owners and moderators can revoke a space's invite link, turning it off without issuing a new one.
* New      - Space owners and moderators can create, rename and trash folders in a space's Files tab, and restore them from a new Trash view.
* New      - The Files Trash shows who trashed each folder, when, how many items it holds and when it will be removed, with a Delete now action for people who can manage it.
* New      - Page cache and optimisation guide for site owners: what BuddyNext handles automatically, what was tested, and what to do after updates.
* Improve  - Community Admin moderation now pages through every open report, filters by type and sorts by most reported, so moderators without wp-admin access can work the whole queue.
* Improve  - Report rows show the first line of what was reported, and the More menu adds View reported item, Warn author and Reverse last strike.
* Improve  - A space's Moderation tab keeps Dismiss and Remove on each report and moves the rest into a More menu, with a working View reported item link.
* Improve  - The standalone /moderation/ page is retired; Community Admin is the front-end moderation home and each space keeps its own Moderation tab.
* Improve  - The Kudos tab follows WB Gamification 1.6.5: after you give kudos it shows "You gave X kudos" instead of the form, and the form is not offered when you have hit the daily ceiling.
* Improve  - Folder controls in Files follow WPMediaVerse's own rules: space owners and moderators manage every folder, and a member can rename or trash the folders they created.
* Improve  - Gamification screens use your site's own name for points (Points tab, Achievements, Leaderboard), the Achievements rank is labelled All-time rank, and the leaderboard no longer shows an invented next-milestone widget.
* Improve  - Earning categories on the Points tab use WB Gamification's own labels, so new categories read correctly without a BuddyNext update.
* Improve  - Messages are switched on or off in one place, WPMediaVerse Settings, Social, Messages; Platform, Features shows whether they are on and links there.
* Improve  - Document posts stay off the public Explore page, which is for things to look at; they still show in their space's feed and Files tab and on the author's profile. Developers can show them with the buddynext_explore_excluded_post_types filter.
* Fix      - When a community page is the site's front page, its deeper pages (Leaderboard, Explore, Account status, member profiles) open normally, with their own title and no home-page styling.
* Fix      - Profile Achievements list badges in ladder order (1-Year, 2-Year, 5-Year, 10-Year), and the leaderboard ribbon shows each member's latest badges with a correct "+N more" count.
* Fix      - The level-up notification names the level you reached instead of an internal number.
* Fix      - A member's profile privacy now also hides their points, badges, rank and kudos from people who cannot see their profile, including on the leaderboard.
* Fix      - Uploading a photo in WPMediaVerse earns its upload points once; the feed post it creates no longer pays again.
* Fix      - Switching Kudos off in WB Gamification removes the profile Kudos tab, and the Achievements tab no longer points at it.
* Fix      - With Messages off, the member directory, space member lists, the notifications Messages filter and the Add to Menu box no longer offer a Message link that leads nowhere, and message notifications are left out of the bell until Messages are on again.
* Fix      - The Messages page tells an administrator that Messages are switched off in WPMediaVerse (with a link) instead of asking them to install a plugin they already have, and tells members plainly that Messages are turned off.
* Fix      - The Message button on a space's member list opens a conversation with that member instead of the inbox.
* Fix      - Every community page a member is logged in on is now marked uncacheable, so a page cache that caches logged-in visitors no longer sends onboarding back to step 1 after Continue. Tested with WP Super Cache, W3 Total Cache, WP Rocket and LiteSpeed Cache; guest views of public pages stay cached.
* Fix      - With WP Rocket, guests now get cached and optimised profiles, posts and other community sub-pages; WP Rocket skipped them because their address differs from their page's permalink.
* Fix      - A photo trashed in WPMediaVerse takes its feed post with it, restoring the photo brings the same post back, and deleting it permanently removes the post instead of leaving an empty one.
* Fix      - The Achievements badge count is no longer capped at 24.
* Fix      - A full search reindex now includes spaces' searchable custom fields, as saving a space already did.
* Fix      - With WB Gamification active, the sidebar streak card's 7-day strip and best-this-month use the same activity as its streak number.
* Fix      - A message whose photo was deleted shows "This attachment is no longer available." instead of an empty row.
* Fix      - A message sent or received while a conversation is open now shows the same time as after a reload, in the site's timezone and time format.
* Fix      - Moderation queues: open-report counts drop as you act, Warn and Remove from space only show for members they can act on, profile reports offer member actions, and rows show a shared discussion's title.
* Fix      - Community Admin report rows stack on phones, and the row's More menu is no longer cut off by the card or the screen edge.
* Fix      - A space that stored an invalid field value before 1.2.1 no longer breaks its About tab or the space API; the update removes the bad value.
* Fix      - The drag handle in the Featured spaces picker shows again (its icon was missing).
* Fix      - The Files tab's Link a file panel closes on Escape or a click outside it, instead of staying open over the file list.
* Fix      - Confirmation messages for actions that refresh the page (invite link, space archive, restore and transfer, invitations, file uploads, unpinning, appeals) now show after the refresh instead of vanishing.
* Fix      - Opening a space through a revoked, expired or used-up invite link now says the link is no longer valid, instead of showing a join button with no explanation.
* Fix      - Delete, revoke and trash confirmations focus Cancel, so a stray Enter never removes anything.
* Fix      - Pressing Enter submits name prompts such as New folder, and an empty name shows an inline message instead of closing the dialog.
* Fix      - Folders in the Files list show a folder icon instead of "DIR".
* Fix      - The "This space is archived" notice and the kudos result messages show as styled notices instead of plain text.
* Fix      - Colours, sizes and shadows that pointed at design tokens which did not exist now use the real ones, so they follow your theme colour and dark mode.
* Fix      - A document attached to a post is shared with that post's audience, so everyone who can see the post can open the file; in a space it is added to the space's Files.
* Fix      - A document card in a space opens the file's page with a preview and Download when the space has Files turned on.
* Fix      - Files linked into a space open from the space's Files tab instead of showing "File not found".
* Fix      - Link a file accepts the address of a BuddyNext Files page.
* Fix      - A file linked into an open space can be opened by everyone, like the files uploaded there.
* Fix      - A discussion card whose discussion was deleted or made private no longer links to a missing page; it is withdrawn from the feed.
* Fix      - A space's moderation queue shows each reported author's real standing (owner, moderator, member or not a member), and explains "Remove from space" only where it is offered.
* Fix      - Reports on a space's posts and comments always reach that space's moderation queue, including comment reports and reports filed from the app; existing reports are re-filed on update.
* Fix      - A space's moderation, settings and admin pages tell a visitor why they can't use them: community moderators are pointed to Community Admin, and people who never held the role are no longer told they "no longer" do.
* Fix      - An archived space looks and acts archived: an Archived badge, no Invite, Join, Log in to join or Add sub-space, no contradictory posting panel, and invitations and new sub-spaces are refused.
* Fix      - When a community page is the site's front page, the home tab reads "Page - Site name" and its canonical and og:url point at the site root; Activity sub-pages such as Leaderboard use their own canonical URL.
* Fix      - On a host whose database clock is not set to UTC, new and edited posts, comments, follows, strikes and other records now store the correct time, so relative times, trending, digests and streaks line up.
* Fix      - For You no longer shows followers-only or connections-only posts from joined spaces to members outside that audience.
* Fix      - Dialogs: one Escape closes one layer (confirm, then menu, then lightbox), and Tab never leaves an open dialog, including after a button disables itself or a row is removed.
* Fix      - Search: Escape and the close button work from anywhere in the overlay, and closing returns you to where you were, including after the keyboard shortcut.
* Fix      - The album picker, feed composer and Media tab all use the site's real upload limit from WPMediaVerse and name it in the error.
* Fix      - Settings, Navigation shows an icon on every row, offers the Icon field only on custom links where it works, and describes Explore in plain words.
* Fix      - Restore defaults previews every setting in the words the settings screen uses: On and Off, dropdown labels, No limit and the real login-panel text.
* Fix      - Roles & Capabilities uses the same Restore defaults confirmation, layout and notices as every other settings tab.
* Fix      - Accent-coloured buttons pick black or white text by contrast, so any brand or theme colour stays readable in light and dark mode.
* Fix      - Create share link is hidden when WPMediaVerse link sharing is off, instead of failing when pressed.
* Fix      - Deleting a photo post also clears its media link in WPMediaVerse; the photo stays in the member's library.
* Fix      - Dropdowns show an arrow on every theme, in light and dark mode and right-to-left layouts.
* Fix      - The moderation content-warning control shows a post's current warning and offers Clear warning, in Community Admin and a space's Moderation tab.
* Fix      - BuddyNext runs safely next to older WB Gamification and WPMediaVerse versions: a feature that needs a newer partner stays hidden instead of causing an error.
* Fix      - Points and badge toasts use the success colour, and with a brand colour set in Appearance every accent shade follows it, WB Gamification popups included.
* Dev      - Mirrored follows, lightbox comments and forum replies run inside IntegrationActivity::as_mirror(), so reward listeners can skip them with IntegrationActivity::is_mirror() and never pay one action twice.
* Dev      - New buddynext_render_drive_files() shows a space's or member's Files UI on any page.
* Dev      - New buddynext_search_space_object_type filter lets a plugin list some spaces under their own search section and tab.
* Dev      - New buddynext_invite_link_dead_notice filter changes or removes the dead invite link notice.
* Dev      - New buddynext_document_card_url filter changes where a feed document card links.
* Dev      - New buddynext_discussion_card_url filter lets a bridge confirm a discussion card's link as it renders.
* Dev      - Removed the buddynext_mod_queue_columns filter with the retired page; buddynext_mod_queue_row_actions and buddynext_moderation_queue_before now fire in Community Admin.
* Dev      - The REST API reference documents the options on a poll post in the single post, Explore and hashtag feed responses.
* Compat   - Aligned with BuddyNext Pro 1.2.2. Install both updates together. Kudos, ranks and shared badges need WB Gamification 1.6.5 or later.

= 1.2.1 - September 2026 =

Featured spaces and shareable invite links to grow a community, an admin menu reorganised around the owner's journey, stronger privacy and security, and a broad reliability sweep. Lockstep with BuddyNext Pro 1.2.1 - install and test both together.

* New      - Featured spaces: an owner can feature spaces so new members see them first, from the wp-admin directory, the setup checklist, the onboarding wizard and a phone-only directory strip.
* New      - Shareable space invite links: one link lets people join a space directly, with a per-person single-use cap and an expiry, working for logged-in members, logged-out visitors and existing members alike.
* New      - Every settings tab has a "Restore defaults" that resets only that tab and leaves member data untouched.
* New      - Space owners can add their own analytics to the space admin screen through a new seam.
* Improve  - The wp-admin menu is reorganised to follow the owner's journey, Moderation Tools is merged into Moderation, and Integration Settings is promoted to its own section.
* Improve  - The spaces directory stays fast on large communities through indexed sorts and stable tie-breaks.
* Improve  - The update-available notice is shown only to users who can update plugins, and warns when BuddyNext Pro is older than BuddyNext.
* Improve  - Integration feed cards are withdrawn and restored when a partner item is unpublished or reinstated, instead of being deleted.
* Improve  - Member search accepts "q" as well as "search" on the members endpoint.
* Improve  - The onboarding wizard no longer reloads a step until the change has saved.
* Improve  - The moderation report row folds Resolve, Escalate, content warning and Strike/Suspend into a "..." menu, keeping only Dismiss and Remove inline, on both the wp-admin queue and the community admin panel.
* Fix      - A location profile field shows the address or area to other members and the API, never the member's exact coordinates.
* Fix      - Reported comments are auto-hidden the same way reported posts are.
* Fix      - A multi-select choice value that contains a comma is stored safely.
* Fix      - Repeater required sub-fields respect conditional logic and member-type visibility.
* Fix      - An open space no longer shows a lock badge on a members-only post.
* Fix      - An invalid space field value written through an import, WP-CLI or another plugin is stored as empty instead of breaking the space page.
* Fix      - The space feed leaves room between the post composer and the first post.
* Fix      - The community admin panel's Members, Spaces and Invites lists have styled page navigation, and the panel shows a proper browser tab title.
* Security - REST route matching is case-normalised so the private-community gate cannot be bypassed with a different-cased URL.
* Security - An invite record's email can be erased and ages out on its own, for GDPR.
* Security - An invalid invite to a secret space no longer confirms the space exists or names it.
* Security - The public member-type route is gated by profile visibility.
* Dev      - New extension points: buddynext_feed_allowed_post_types and buddynext_space_admin_after_stats.
* Compat   - Aligned with BuddyNext Pro 1.2.1. Install both updates together.

= 1.2.0 - September 2026 =

An audit-driven release: members-only posts, owner control over plugin isolation and uninstall data, stronger moderation tools, and a broad sweep of mobile, privacy and large-community fixes. Lockstep with BuddyNext Pro 1.2.0 - install and test both together.

* New      - Members-only posts: a member can address a post to logged-in members only from the composer, and it stays hidden from guests and from search.
* New      - Plugin isolation lets the site owner choose which other plugins load on community pages, and stays off by default so every plugin keeps running until you opt in.
* New      - An uninstall data policy lets the owner decide whether community data is kept or removed when the plugin is uninstalled, and data is kept by default.
* New      - Guests are invited to join from the landing and discovery pages, and links that previously dead-ended for a logged-out visitor now lead to the right place.
* New      - A community moderator can be given moderation authority across the whole site, not only inside the spaces they moderate.
* New      - The moderation log can be filtered, exported to CSV, and have its background jobs run on demand from the admin.
* New      - Background-job and data-retention status is shown in the admin hub.
* New      - Owners can set how much of a members-only post a non-member sees before the join prompt.
* Improve  - The members directory filters by member type from a compact dropdown in the toolbar, with an "All types" reset.
* Improve  - The members directory search field is capped to a readable width instead of stretching across the whole screen.
* Improve  - The composer footer is at most two rows on mobile with no stranded icon, and comment and reply actions collapse to an icon bar.
* Improve  - The activity hub is renamed Activity, the alerts area is renamed Notifications, and the notifications "People" filter is renamed "Follows".
* Improve  - Comment threads show six replies inline before paging, and a truncated thread says so.
* Improve  - The share dialog closes on Escape, keeps keyboard focus inside it, and returns focus to the trigger when it closes.
* Improve  - A guest's "View profile" link opens the profile directly instead of routing through the login page.
* Improve  - Sub-spaces show the same directory card as top-level spaces, including privacy and join controls.
* Improve  - Large communities load follower, following, connection and space-member lists faster through cursor-based paging.
* Improve  - The Privacy settings screen saves as one form and drops a toggle that did nothing.
* Improve  - Onboarding nudges are scheduled through Action Scheduler instead of a separate queue table.
* Improve  - Failed community emails are recorded and the owner is alerted, instead of the failure passing silently.
* Improve  - Tracking that was never consented to is cleared, the revoke control is always shown, and tracking is no longer forced on at activation.
* Improve  - Every community page ships a full set of relevant sidebar cards by default, so the spaces and members directories no longer thin out to a single card when a section has no data yet.
* Improve  - The member directory sidebar adds a New members list and a daily-rotating Member spotlight, and the spaces directory adds New spaces, Popular this week and a Community pulse, to keep the community front and centre.
* Fix      - The direct-message recipient picker no longer offers members who cannot be messaged, and its list pages correctly.
* Fix      - A long member handle no longer forces the members directory to scroll sideways.
* Fix      - The search button on a space feed no longer stretches full-width on mobile.
* Fix      - The messages, notifications and avatar controls in the header line up with the theme's own header icons.
* Fix      - BuddyNext form controls use the theme's own font again, including on pages shared with WPMediaVerse and Jetonomy, and the theme web font is no longer stripped on community pages.
* Fix      - The comment box shows the commenter's real avatar, top-aligned, and its text is the same size as the comments below it.
* Fix      - Comment and post text no longer shows a doubled "&amp;amp;" where an entity was encoded twice.
* Fix      - A year profile field renders as a bounded selector instead of an unlimited number spinner.
* Fix      - The sign-up terms checkbox is centered and the human check is ordered after it.
* Fix      - Member avatars and menus no longer paint over the "Create sub-space" dialog.
* Fix      - Audio uploads now have a path to their privacy and settings.
* Fix      - Per-type notification toggles are disabled when their channel's master switch is off, and moderator-only rows are hidden from ordinary members.
* Fix      - Search results highlight Explore in the navigation rail instead of Feed.
* Fix      - A suspended member no longer sees write controls across the feed, spaces and profile, and is shown the appeal path instead of a generic "try again".
* Fix      - Space member counts stay in step with the active filter, and the previous-page link points to the right page.
* Fix      - The "Create sub-space" dialog is no longer trapped behind the sticky sidebar.
* Fix      - Poll vote counts recount correctly, a vote is scoped to its own poll, and an option cannot be duplicated.
* Fix      - A post's reshares are removed from search and marked unavailable when the original post is deleted.
* Fix      - Deleting a post cleans up its comments, reactions and notifications in one safe pass.
* Fix      - Space configuration such as renaming, locking or archiving stays owner-only and is no longer available to moderators.
* Fix      - A space whose join requests are gated no longer loses its approval requirement by accident.
* Fix      - Plugin isolation no longer removes a plugin that a kept plugin depends on, which had caused an error on every community page.
* Fix      - Reported content is named by its text in the moderation screens instead of by a database id.
* Fix      - The spaces directory header count matches the filtered grid, and categories hidden from the directory stay hidden in search and in sub-space rails.
* Fix      - Admin help text no longer describes behaviour the plugin does not perform, feature dependencies are listed by name, and a feature badge can no longer be misread as a live toggle.
* Fix      - The Insights screen shows a single active-member figure instead of two.
* Fix      - Banned-word checks cover album titles and descriptions, poll options and space fields, and no longer flag the banned-word list against itself.
* Fix      - The albums integration toggle is honoured on a space's Media tab.
* Fix      - A hidden account-navigation item can still be toggled in the admin editor.
* Fix      - A dialog opened from the media lightbox is clickable, because modals now recognise both the hidden attribute and the is-hidden class.
* Fix      - The "awaiting approval" notice no longer flashes before the page settles.
* Security - Posts limited to connections, or narrowed to an audience inside a space, are enforced on the server so they cannot be seen by people outside that audience.
* Security - Reactions, comments and reports confirm that their target exists and is permitted before they are recorded.
* Dev      - New filter seams let a companion hub plugin coexist with the Spaces UI and read cross-space members and activity.
* Dev      - A combined Free and Pro OpenAPI specification is published with namespaced paths.
* Compat   - Tested up to WordPress 7.1.
* Compat   - Aligned with BuddyNext Pro 1.2.0. Install both updates together.

= 1.1.7 - September 2026 =

Fixes from a full audit of 1.1.6: the media lightbox now acts on the post a photo belongs to, externally billed members see the price they were actually charged, and several admin screens stop misreporting what they are showing. Lockstep with BuddyNext Pro 1.1.7 - install and test both together.

* Improve  - The Save control in the media lightbox now bookmarks the post the photo belongs to, so it lands in the same saved list as Save on the feed card. It previously saved to a WPMediaVerse Pro collection, and removed itself from the screen when that was unavailable.
* Improve  - A profile field group's visibility control now says that it is a ceiling: a field inside it can be more private, never more public, and setting a section to Public does not publish the fields inside it.
* Fix      - Reactions left in the media lightbox now apply to the post, so they appear on the feed card and are counted once. They previously went to a separate media store and were visible only inside the lightbox.
* Fix      - A member with a BuddyNext avatar is no longer asked to upload a profile picture on WPMediaVerse screens. Requires WPMediaVerse 2.4.0 or later.
* Fix      - Photos added to a space album appear in the activity post again instead of the post rendering as text only.
* Fix      - A space owner or space moderator clicking a reported-content notification now reaches that space's moderation panel instead of a 404. The emailed link is corrected too.
* Fix      - Deleting a profile field or group opens a confirmation dialog instead of expanding the table row, which made the warning about permanently deleting stored member values almost unreadable.
* Fix      - The invite list on Members > Invites uses the full width of the screen and scrolls sideways when it needs to, instead of being squeezed into a narrow form column.
* Fix      - The Realtime and Push settings section is hidden when neither feature is enabled. Webhooks moved to Platform, alongside Integrations and Tools.
* Fix      - The Explore sidebar's Browse card and the Insights daily-active tile render their icons instead of blank space.
* Fix      - The settings save bar no longer sits flush against the section below it.
* Fix      - Builder-generated CSS is kept on BuddyNext hub routes.
* Dev      - The icon gate reads array-key icon slugs and scans BuddyNext Pro, so a missing icon fails the build rather than rendering as nothing.
* Dev      - New filter buddynext_can_view_explore gates the Explore deck before it is built.
* Compat   - Aligned with BuddyNext Pro 1.1.7. Install both updates together.
* Compat   - Aligned with WPMediaVerse 2.4.0 for the avatar flag seam.

= 1.1.6 - September 2026 =

Documents come to Spaces and profiles, the media lightbox is rebuilt, and pinning, announcements, notifications and privacy all get sharper. Lockstep with BuddyNext Pro 1.1.6 - install and test both together.

* New      - Space Files tab (requires WPMediaVerse Pro): a space has its own document drive members can browse, search, preview and download, with a built-in reader for PDFs and inline previews for other file types.
* New      - Profile Files tab (requires WPMediaVerse Pro): each member gets a Files tab that shows their own documents inside BuddyNext's own interface.
* New      - Space Media tab: photos uploaded to a space are filed to that space and honour per-viewer visibility, and a moderator can remove one from the space without deleting the member's own copy.
* New      - Share a document with specific members at a chosen permission, or with anyone through a link, from its page in the Files tab (requires WPMediaVerse Pro).
* New      - Attach a document to a post from the composer, shown as a document card in the feed (requires WPMediaVerse Pro).
* New      - Choose which profile fields appear in the profile header, and in what order, from the field editor.
* New      - Change a profile field's type in place, for example a text location into an interactive map, without losing what members already entered.
* New      - The members directory can filter by member type with chips, matching Spaces.
* New      - Per-space brand colour, set by the space owner.
* New      - An admin can mark a member's email address as verified from the member editor, for the case a verification email never arrives.
* New      - A [buddynext_search] shortcode and a search-bar helper for themes.
* Improve  - The media lightbox is rebuilt with icon-only actions and an overflow menu, fullscreen, edit, and save-to-collection.
* Improve  - A comment made on a photo in the media lightbox now appears in the post's comment thread, and the comment count is accurate.
* Improve  - Post pinning is now profile-only; inside a space, feature a post with an Announcement instead.
* Improve  - Dismissing an announcement sticks after a reload, announcements notify members in the background, and a whole group of join requests can be decided in one action.
* Improve  - Notifications collapse repeats of the same event and show an accurate count.
* Improve  - Documents open in a clean built-in reader: a PDF renders as a readable single column instead of the browser's embedded viewer, and office and text files render inline.
* Improve  - The admin Activity screen browses, searches, filters, edits and deletes community activity with the standard paged control.
* Improve  - A post set to "Connections" is now visible to the author's connections on their profile.
* Fix      - Members can attach photos to a post again; the image picker no longer fails silently.
* Fix      - A confirmation dialog opened from the media lightbox is now clickable.
* Fix      - Photo posts reserve their tile space instead of flashing as blank cards, and the photo count is correct.
* Fix      - A document upload no longer announces itself as "shared a photo" in the feed.
* Fix      - "Only me" media is no longer published publicly; a media item's privacy follows its post.
* Fix      - A members-only post in a space now shows on its hashtag page to members of that space.
* Fix      - A private or secret space created through the API is saved with that privacy, not public.
* Fix      - Reported posts stay out of the reporter's feed, and moderation-queue counts, suspensions, appeals and report labels are corrected.
* Fix      - The document-attach control is hidden on a site whose document storage is read-only.
* Security - Inbound access-webhook calls must carry a replay-proof, timestamped signature by default; a site still sending the older body-only signature can re-enable it while it migrates its callers.
* Security - Closed a post-login open redirect and a route that ignored profile privacy, and the link-preview fetcher re-checks its SSRF guard on every redirect hop.
* Dev      - The end-to-end journey harness resolves the site and its test users from the local install instead of a hardcoded host.
* Dev      - New filters buddynext_profile_hero_fields (profile header fields) and buddynext_can_view_explore (gate the Explore feed), plus a schema-authority gate so a table cannot be defined in two places.
* Compat   - Aligned with BuddyNext Pro 1.1.6. Install both updates together.

= 1.1.5 - August 2026 =

Search inside a space, discovery that survives a phone screen, and space post emails that actually send. Lockstep with BuddyNext Pro 1.1.5 - install and test both together.

* New      - Search inside a space. A space's Feed tab now carries a search box that returns only that space's own posts, so a busy space stays findable past the first screenful. Results are paged, and the box follows the space's privacy: a member who cannot read the space is not offered it and matches nothing.
* New      - A member can verify their own email address from their profile.
* Improve  - Profile and space photos taken on a phone are accepted. Covers and avatars were capped at 1920x1080 and 1024x1024, so an ordinary 4032x3024 phone photo was refused and had to be cropped by hand first. The limit is now a pixel-count ceiling generous enough for any phone, and site owners can raise or lower it with the `buddynext_upload_max_megapixels`, `buddynext_upload_max_dimension` and `buddynext_upload_max_bytes` filters.
* Improve  - Settings that accept "no limit" now say so with a tick box instead of asking for a 0. Eleven settings across the admin - rate limits, space caps, retention, strike thresholds - no longer need a footnote explaining that zero means the opposite of what it reads.
* Improve  - The WordPress admin menu now lists entry points instead of every screen, each tab carries an icon that tells it apart, and no section exceeds the documented five-tab cap. Every screen stays reachable, and the menu highlights the section you are in.
* Fix      - The admin navigation rail now stops at the height of the window and scrolls itself, so expanding several sections no longer pushes the last one past the bottom of the page.
* Fix      - The Community Name now reaches the browser tab title on community pages and the name emails are sent under, which its own setting has always promised. The WordPress site title still applies everywhere else.
* Fix      - A banned word blocks that word and no longer blocks longer words containing it, so "ass" stops rejecting "class" and "passionate". Add * to an entry, as in "spam*", to catch variants on purpose.
* Fix      - A space gated behind a membership plan no longer prints its posts underneath the upgrade prompt.
* Fix      - A space the join gate will refuse no longer offers a join button, on the space page or in the directory.
* Fix      - The shared admin filter bar stacks correctly below 782px, where the search field previously rendered as a 256px-tall box and the select stayed a narrow stub.
* Fix      - The access-webhook audit log records its timestamps in UTC like every other record, so a call can be matched to what it changed.
* Fix      - Space new-post emails are delivered again. On any site running Action Scheduler the queued email job failed on every space post, so no member received one. The in-app notification arrived normally, which hid the failure from both the member and the site owner.
* Fix      - Discovery content is no longer hidden on phones and tablets. Trending topics, people to follow, spaces to discover and browse-by-category vanished entirely below 1025px on the feed, Explore, Members, Spaces and Hashtag screens, leaving a phone with no way to discover anything; they now render beneath the content.
* Fix      - The browser tab now names the screen on every community page. Notifications and Messages showed the site name twice, and the remaining hubs showed their page's name rather than the screen's.
* Fix      - The hub Pages table in Settings scrolls on a tablet, so its last column can be reached.
* Fix      - A missing database table is repaired on the next load. The installer treated a matching recorded schema version as proof the tables existed, so a table lost to a partial restore stayed missing.
* Fix      - The offline service worker follows the site's real login, admin and REST paths instead of assuming the defaults, so it no longer caches a screen it should leave alone.
* Fix      - The member editor reports a profile that failed to save instead of reporting success.
* Fix      - The verified badge no longer appears on sites that do not run email verification.
* Fix      - The Spaces directory set to List renders compact rows instead of stretched cards.
* Fix      - A visitor switching the members directory between grid and list no longer overwrites the layout the owner set on the block.
* Dev      - New filter `buddynext_can_view_space_content` lets an add-on withhold a space's content before it is rendered or cached.
* Dev      - New filter `buddynext_transactional_notification_types` lets an add-on declare a notification that must bypass member email preferences, for advance-notice obligations.
* Dev      - `SpaceMemberService::can_join()` answers whether the join gate would allow a member in, so a surface can ask before offering the action.
* Dev      - Search accepts a `scope_space_id` argument on the `buddynext_search_query_args` filter to restrict content results to a single space, narrowing the existing visibility rules rather than replacing them.
* Dev      - `PostService::get_many()` hydrates a batch of post IDs in one query, in the order asked for, skipping IDs with no row.
* Dev      - A sidebar widget can declare `mobile => false` when it already has a purpose-built mobile surface, so the same information does not render twice on one screen.
* Compat   - Aligned with BuddyNext Pro 1.1.5. Install both updates together.

= 1.1.4 - August 2026 =

Fixes a stale-cache regression that could blank the Activity page after an update.

* Fix      - Feed and media JavaScript modules are versioned through the import map, so a browser no longer runs a stale module against a newer one after an update, which could blank the Activity and composer page with a module export error.
* Dev      - Split feed and media sub-modules (composer, post card, share modal, shared helpers and upload core) are registered as first-class Script Modules with per-file cache-busting instead of unversioned relative imports.

= 1.1.3 - August 2026 =

Gutenberg block suite hardening, front-end plugin isolation fixes, and profile-field and reaction polish.

* New      - Community activity and Members showcase blocks, plus size, follow, stats and join-action options on the member and space cards.
* New      - Search bar block can scope what it searches, and hand-picked showcases can be curated by exact selection.
* New      - POST /auth/verify endpoint so a member can finish signing up from inside the app.
* Improve  - Every block previews live in the editor with the correct tokens, declares the styles it needs, and applies its block supports.
* Improve  - Member and space blocks render the shared cards instead of a private copy, so directory rows are styled consistently everywhere.
* Improve  - Person-scoped blocks follow the page's author, and member-context blocks are no longer offered as free-standing page content.
* Improve  - Long feed posts show a preview and open in full on their own page, and post text uses a readable line measure.
* Improve  - Interactive controls meet the 40px tap target on touch devices.
* Fix      - Join, Leave, Follow, Connect and kebab-menu buttons on the block cards now work, so the blocks declare their Interactivity store and view module.
* Fix      - Space Directory and Spaces Showcase blocks honour the List layout setting instead of always rendering as a grid.
* Fix      - Reaction summary and the React button never show a raw reaction slug; an unknown reaction shows a neutral label and glyph.
* Fix      - Third-party plugins that draw the front end (cookie-consent, header/footer, SEO) are kept on BuddyNext hub routes, discovered rather than allow-listed, with their styles and scripts intact from the first request.
* Fix      - Profile fields carry their required state into the form, new fields default to members-only, and a system field group can never be locked by a plan.
* Fix      - Saving a profile keeps the member on the edit screen, and the visibility control is tied to its label.
* Fix      - The composer draft no longer re-pins a panel type, so a dismissed poll stays dismissed.
* Fix      - Partner surface and border tokens resolve correctly instead of tinting against their own background.
* Fix      - Admin flash notices can be dismissed and success notices clear themselves.
* Dev      - Blocks declare their own editor and view assets; eight dead Interactivity stores were removed from the shared bundle.
* Dev      - Two-layer regression coverage: PHPUnit integration tests plus an effect-based Playwright browser-journey gate for blocks and shortcodes in CI.

= 1.1.2 - August 2026 =

Link posts were the headline problem: pasting a link could hang the composer on "Posting..." and no preview card ever appeared. Both had one cause, and it is fixed. Also a post permalink that opened with its comments hidden, member cards that ignored uploaded cover photos, and two privacy holes.

* New      - Composer media previews are real for images, video and audio, so you see what you are about to post rather than a generic tile.
* New      - Explore renders audio and video as typed cards with a real video poster, instead of a broken image frame.
* New      - A long profile bio collapses behind Show more rather than pushing the rest of the profile down the page.
* Improve  - The feed loads past 50 posts.
* Improve  - Link preview cards now appear while you type, and the post itself never waits on the linked site to answer.
* Improve  - The composer audience popover, the comment reaction picker and the mobile touch targets stay on screen at phone widths.
* Improve  - The hashtag sidebar works, and no longer offers Follow twice.
* Improve  - Demo content introduces the site owner to their own community, fills a whole profile, and gives spaces a believable membership spread.
* Improve  - The object-cache admin warning is sized to the site rather than shown to everyone.
* Fix      - Posting a link could hang forever on "Posting...". Saving a post no longer depends on the linked site answering; the preview is fetched in the background and fills in when it arrives.
* Fix      - Link preview cards never rendered in the composer. Same root cause as the hang: a DNS lookup that could block for 60 seconds per call.
* Fix      - Link cards lost the first letters of the domain, showing "bcomdesigns.com" for wbcomdesigns.com.
* Fix      - A post permalink opened with the entire comment thread hidden, including when a notification linked you straight to it.
* Fix      - Member directory cards showed a placeholder gradient instead of the member's uploaded cover photo.
* Fix      - Pressing n reloaded the page instead of focusing the composer already on it.
* Fix      - A zero-result search left the unfiltered pager sitting under the empty state.
* Fix      - Members could overwrite a member type the community had assigned them, and a profile could refuse to save when the type field was not submittable.
* Fix      - A failed embed no longer blanks the feed around it.
* Fix      - Offline mode no longer answers API requests with the offline page.
* Fix      - Turning on plugin isolation no longer silently deletes navigation menu items.
* Fix      - A one-to-one conversation with nobody on the other end renders instead of erroring.
* Fix      - Six REST defects found in mobile-app triage, covering fields the app reads on the profile and connection blocks.
* Fix      - Notification and digest frequency settings save the value you chose.
* Security - A discussion created for a private or secret space was world-readable. Existing discussions are realigned with their space's privacy by wp buddynext repair-discussion-visibility.
* Security - Logged-out visitors were granted every capability by a permission check that returned early.
* Dev      - German ships complete, and the shipped-languages claim is enforced by the build.
* Dev      - The REST catalogue takes its version from the plugin, so the published spec can no longer lag a release.
* Compat   - Ships in lockstep with BuddyNext Pro 1.1.2. Install and test both together.

= 1.1.1 - August 2026 =

Spaces can own photo albums, Sign in with Apple, an Articles tab for members who write, and integration cards that finally say what they are. Plus a large pass over the admin screens on phones, several privacy gaps closed, and a long list of things that looked finished but were not.

* New      - Spaces can own albums. Turn on a space's Media tab and it gains an Albums view: create a named album, upload into it, reorder it, remove items. The audience is the space, so a private or secret space's albums stay invisible to non-members and out of search.
* New      - Sign in with Apple, alongside the existing social providers, with the native-app connect bridge so a member signing in on the phone lands in the same account they use on the web.
* New      - An Articles tab on member profiles listing what that member has published, when WB Member Blog is active. Viewing your own tab also offers Write a new article, Manage articles, and an Edit link per row; your drafts and pending posts appear there, labelled, and nobody else sees them.
* New      - Two-factor enrolment shows a QR code to scan instead of only a 32-character key. The key is still shown for anyone entering it by hand.
* New      - The members directory can sort by Last Active.
* New      - Hashtag counts, and profile-field search across the directory and site-wide search.
* New      - WB Member Blog joins the companion catalogue, so it installs from inside BuddyNext like every other integration.
* Improve  - Job, listing and course cards in the feed now carry a short description and cover art when the source has one. A card with no image renders the compact text shape it always did, with no empty box reserved.
* Improve  - Integration cards say what happened again - "posted a new job", "completed a course". The verb was always passed and always dropped, which is why finishing a course produced two identical-looking cards instead of a completion and a certificate.
* Improve  - Integration cards use the same box as a reshared post rather than a bespoke one with a coloured edge; embedded content now looks like embedded content wherever it comes from.
* Improve  - Every admin listing becomes labelled cards on a narrow screen instead of a table with its columns cut off. Members, Spaces, Bulk Moderation, Announcements, Email Templates, Webhooks, Member Labels, Subscriptions, Invoices and the analytics tables were each broken at some width and are each fixed.
* Improve  - Every admin and profile control is named for assistive technology, and destructive bulk actions ask you to type a confirmation rather than accepting one click.
* Improve  - Moderation queues show when an offender is already suspended, and no longer invent report rows in an empty queue.
* Improve  - Failed video embeds show a designed fallback instead of an empty frame.
* Fix      - Media attached to a post now shows whatever the post's type. An announcement posted with a photo used to lose the photo.
* Fix      - An event card published straight from the create hook had no date on it. The card now resolves the event's real date, and existing cards repair themselves.
* Fix      - Choosing several Interests saved only the first, and saving again wiped the rest. The data was always correct; the edit form was prefilled with one value and faithfully saved what it had been shown.
* Fix      - The row actions menu in admin lists opened off-screen, which read as an unresponsive button.
* Fix      - Blocking now applies to comments. A block hid top-level comments but left replies and pinned comments visible.
* Fix      - Declining a connection request makes it stop, and the cooldown now covers declines made before this upgrade.
* Fix      - A private profile no longer tells visitors the member has never posted.
* Fix      - Forced two-factor enrolment dead-ended in a redirect loop when a verification hold was already in force.
* Fix      - Signup no longer wipes the email field after a failed validation.
* Fix      - Suspended members can reach the appeal page, and the reaction route is no longer a dead end.
* Fix      - Unknown member URLs answer 404 instead of a blank 200, and unknown space slugs answer 404 instead of 500.
* Fix      - The Notifications tab of Settings was narrower than the other three, so the page shifted as you moved along the tab strip.
* Fix      - An event with no cover image showed a blank block where the artwork belongs.
* Fix      - The account menu could not be closed by clicking the caret again.
* Fix      - Space owners can no longer strand their own space by changing their role; moderators manage a space, owners alone delete it or transfer it.
* Security - Closing a space left its posts publicly searchable.
* Security - Private and secret space content was fully searchable by anonymous visitors.
* Security - Account holds did not reach a partner plugin's REST surface, so a held member could still act through an integration.
* Security - Rate limiting was silently disabled on any site without Redis or Memcached, and the limit decision is now atomic rather than only the counter.
* Security - Space media over REST now applies the same three gates as the web Media tab.
* Perf     - The leaderboard ran 312 queries to draw 50 rows.
* Dev      - POST /app/strings serves the mobile app its translations from the catalogues already on the site, and /app/config carries a locale block.
* Dev      - IntegrationActivity::refresh() lets a bridge correct the snapshot on a card it already published, instead of a wrong payload being frozen onto every member's feed.
* Dev      - A resume post type, distinct from job.
* Dev      - The generated REST catalogue in docs/api/openapi.json covers all 208 free endpoints.

= 1.1.0 - July 2026 =

Continuous scrolling in the activity feed, a wider mobile layout on every screen, offline support, live message reactions, and a round of feed, composer, notification, profile and signup fixes.

* New      - The sign-up form subtitle is editable under Members > Registration & Login, so a paid-only community is not promised "Free forever".
* New      - A link preview can be removed while editing a post.
* New      - A Member type profile field can be shown on signup and profiles; the member's choice assigns their member type and is set once.
* New      - Losing your connection now shows a branded offline page with a retry, in your community's colours, instead of the browser's error screen.
* New      - The app config endpoint reports each installed integration with its on/off state and version, so a mobile client can hide a module the site does not run.
* Improve  - The onboarding stepper shows numbered dots with the current step labelled, on every screen size, so six steps never clip or scroll.
* Improve  - Messages runs edge-to-edge on phones, and the message field takes the full width with emoji, attachment and send on the line below.
* Improve  - Members with an imported profile address that breaks mentions can now be repaired with one click from BuddyNext > Members, not only from the command line.
* Improve  - The app now works offline as an app should: BuddyNext's styling is stored on the device, so an offline page looks like your community rather than an unstyled list of links.
* Improve  - Stylesheets, scripts and images are cached as they are used, capped so they cannot fill a member's device, and cleared automatically when the plugin updates.
* Improve  - The feed loads the next posts as you scroll, on the main feed, Explore and Bookmarks alike, without a page reload and without losing your place.
* Improve  - Community screens use the full width of a phone. Cards were running at about two thirds of the screen because three separate layers of spacing stacked up, and the width is now the same whichever theme is active.
* Improve  - The save bar on Edit profile and Notification preferences spans the width of a phone screen and shows its status there, so saving is confirmed instead of silent.
* Improve  - Announcement and pinned posts are marked by their label rather than a coloured card edge.
* Fix      - Everything past the first screen of the feed was inert: React, Comment, Share and Save did nothing on any post loaded after the first page.
* Fix      - Your own post now sits at the top of your feed for a few minutes after you publish it, instead of below every post from the people you follow.
* Fix      - Notification preferences could not be saved on any screen size. The Save bar was rendered at the far end of the page rather than pinned, and on phones the email frequency options were clipped by the card so "Off" was cut in half.
* Fix      - The count beside the Notifications heading went blank as the page finished loading, and dismissing an unread notification left the Unread tab still counting it.
* Fix      - Tapping Unread or Requests in Messages on a phone opened a conversation instead of showing the filtered list.
* Fix      - The announcement expiry and schedule fields in the post composer were pushed off the row on phones, so neither the date nor its clear button could be reached. Both now also name the site timezone they are read in.
* Fix      - Toasts, cookie notices and save bars could sit underneath the mobile navigation bar; every bottom-pinned surface now clears it from a single measurement.
* Fix      - The character counter in the composer kept the previous post's count after publishing.
* Fix      - The feed tab strip gave no hint that more tabs exist beyond the screen edge, a desktop-only instruction showed on phones, and a placeholder was clipped.
* Fix      - Onboarding kept the previous step's scroll position on Continue, so on phones the next step opened on blank space.
* Fix      - The settings tab strip gave no hint that more tabs exist beyond the screen edge; it now shows the same scroll chevrons as the main navigation on every browser.
* Fix      - A reaction on a message now appears for the other person live, instead of only after they reload the conversation.
* Fix      - Short pages like Notifications showed a large blank gap between the content and the footer on phones, and short lists now end with a clear end-of-list marker.
* Fix      - The onboarding steps were clipped at the right edge on phones; every input and step indicator now fits, and the step icon and heading share one line.
* Fix      - The mobile conversation list filled only part of the screen, which hid the All, Unread and Requests tabs and stopped the list scrolling.
* Fix      - Mobile navigation icons rendered far smaller than the centre button.
* Fix      - The mobile navigation bar covered the theme footer and copyright line.
* Fix      - Signing up behind a proxy that rewrote response headers reported a failure even though the account was created.
* Fix      - Activating the plugin could save the site's URL rules without BuddyNext's own, leaving community pages on 404 until permalinks were re-saved.
* Fix      - The signup form dropped the typed display name and used the email prefix instead.
* Fix      - Editing a choice profile field could replace its options with the word "Array" and discard its advanced settings.
* Fix      - The profile field editor hid the options and date settings when editing a Pro field type.
* Fix      - Delete account showed an error and never deleted the account.
* Fix      - Line breaks in a bio were lost, so a multi-line bio ran together on the profile.
* Fix      - The poll form kept its options and end date after posting, so the next post inherited them.
* Fix      - A space icon was clipped by the cover image on the settings page and showed square corners on the space page.
* Fix      - The profile photo edit button drifted away from the photo on phones and tablets, and the photo was too small for its own controls.
* Fix      - The profile header showed square bottom corners, and its tab strip drifted vertically on touch devices.
* Fix      - A Date profile field with a "Display as" option (Year only, Month and year, Age) showed a wrong full date on the profile instead of the chosen format.
* Fix      - Mentioning a member did not always notify them. The mention still linked to their profile, so nothing looked wrong, but no notification was sent when the member's username differed from their profile address - a space, a dot or an email in the username, or any member using a custom profile address.
* Fix      - Members whose profile address was imported with an email in it could not be mentioned, and did not appear in the mention suggestions. Run "wp buddynext handles check" to find them.
* Fix      - Registration warnings were hidden on BuddyNext's own Registration & Login screen - the screen you are on when configuring it, and the one BuddyNext's setup checklist sends you to. They now appear beside the setting they concern, and point to where the WordPress switch actually lives.
* Fix      - The admin member list and member edit screen showed each member's username where their public profile address belongs; the two differ when a username contains a space or a dot, and for members using a custom profile address.
* Security - Pages and API responses are never stored on the device by the offline cache, so nothing personal can be shown to whoever opens the browser next.
* Security - Marking the community private now also locks down the media/messaging REST API (WPMediaVerse), not only BuddyNext's own - closing a gap where media, tags and profiles stayed readable when logged out. Needs WPMediaVerse 2.2.0.
* Dev      - Addons can append onboarding wizard steps via the buddynext_onboarding_steps filter and render them with the buddynext_onboarding_render_extra_steps action.
* Dev      - Integrations can declare their plugin version when registering on the buddynext_integrations filter.
* Dev      - Content services accept a historical created_at from importers, so a migrated community keeps its original comment, space, connection, follow and reaction dates.
* Dev      - Added "wp buddynext handles check" and "wp buddynext handles repair" to report and normalise imported profile addresses. Repair reports only unless --yes is passed.
* Compat   - Ships in lockstep with BuddyNext Pro 1.1.0. Install and test both together.
* Compat   - The live-reaction fix needs WPMediaVerse 2.2.0, which adds the message-reaction updates to the messaging poll.

= 1.0.9 - July 2026 =

A redesigned admin with a Get Started home, sidebar widgets curated per surface, a profile About tab that renders any field, and the mobile app bootstrap endpoint.

* New      - A Get Started home greets you in wp-admin with a setup checklist, one-click demo data, theme suggestions, and quick links to every area.
* New      - The Features tab has a search box that filters the toggle list as you type.
* New      - The profile About tab renders any field group by its type, so custom groups and fields lay out cleanly without per-field code.
* New      - Every member upload now creates a feed post, so photos from the composer, the Media tab, or an album all appear on your feed.
* New      - GET /buddynext/v1/app/config gives the mobile app a single bootstrap handshake for site identity, feature flags, and the time contract.
* Improve  - Admin navigation reads clearer: Integrations is now Add-ons, Integration Display is now Integration Settings, and License and Add-ons have direct menu shortcuts.
* Improve  - Demo data can be loaded and removed right from the admin home, with the count of sample members, spaces, and posts shown.
* Improve  - Every admin list table shares one action-button style, one empty-state design, and an Actions column that stays visible when the table scrolls.
* Improve  - The members directory sorts by name and join date, admin tables show a consistent result count, and settings screens share one field-spacing rhythm and one bottom save bar.
* Improve  - Eventonomy joins the companion apps list, and a Recommended themes section presents BuddyX, BuddyX Pro, and Reign.
* Improve  - Sidebar widgets are organised per surface (feed, explore, members, spaces, profile, notifications, hashtags), each column curated for its page.
* Improve  - Upload progress spinners were added across every upload point: composer, DM attachment, avatar, cover, album picker, and onboarding.
* Improve  - Integration activity renders as a consistent, typed card in the feed for events, badges, and other connected apps.
* Improve  - Badge and level-up notifications from integrations are collected for display in one place and never send a duplicate email.
* Improve  - Member directories, the space roster, and the discovery asides are cached per viewer for large communities.
* Improve  - Profile fields render true to their type: paragraphs are multi-line, multiselect values are separate chips, and Work and Education show dates and admin-added sub-fields.
* Fix      - Members list action buttons are aligned, and the redundant Last Login column was removed in favour of Last Active.
* Fix      - Stray divider lines, duplicated section headings, and mismatched Edit and Delete buttons were cleaned up across admin screens.
* Fix      - Profile Replies and Likes tabs could show a private post's content to anyone.
* Fix      - A media item added to an album from the picker had no source post, so its single-media link bounced to the Media tab instead of the post.
* Fix      - A feed card was left behind after its source media or its event was deleted.
* Fix      - A profile field could not be created when its name matched an existing one, and renaming a field group from wp-admin did not stick.
* Fix      - GET /spaces/{id} now returns the viewer's membership block, and provisioning a space forum surfaces the Discussions tab.
* Fix      - The People to Follow widget overlapped names, and several wp-admin toolbars and row-action menus were misaligned.
* Dev      - App-facing REST timestamps carry a UTC ISO *_gmt sibling via one dispatch seam, filterable per namespace.
* Dev      - The members directory query is prepared in the model instead of the template.
* Compat   - Ships in lockstep with BuddyNext Pro 1.0.9. Install and test both together.

= 1.0.8 - July 2026 =

Abuse reporting for media, a manageable header menu, and a large pass over scale, moderation and privacy.

* New      - Report media and block its uploader directly from the media lightbox. Reports go to the media moderation queue.
* New      - Manage the header account dropdown from Settings - Navigation: hide, rename, reorder, and add your own links.
* New      - Reorder the mobile bottom navigation tabs by drag and drop. The centre Create button stays centred.
* New      - Reschedule a scheduled post. Editing it now lets you move its date instead of deleting and reposting.
* New      - wp buddynext qa-fixtures generates deterministic edge-case and scale data for testing.
* Improve  - Scheduling now reads and writes in the site's timezone (Settings - General), and the control names the zone.
* Improve  - "Require approval to join" is shown only on Open spaces, where it has an effect. Private and secret spaces explain their own join rules.
* Improve  - Search, directories, connections and the activity feed are indexed and paginated for large communities.
* Improve  - Outbound webhooks deliver one job per endpoint instead of one long blocking run.
* Improve  - Disabling an integration now removes its content from search instead of leaving it indexed.
* Improve  - Deleting a custom reaction no longer locks the reactions table.
* Fix      - A member at the hourly post limit could not edit any of their existing posts. Content rules still apply to edits.
* Fix      - Publish Now published at the time the post was composed rather than the moment you pressed it.
* Fix      - A published post could be pulled back out of the feed by rescheduling it.
* Fix      - The profile REST payload still returned a full date of birth when the field was set to show only an age or a year.
* Fix      - Nobody could register through the web signup form on a default install.
* Fix      - The Integrations tab reported "Changes saved successfully" when it had saved nothing.
* Fix      - Editing a profile field while its add-on was inactive destroyed the field's type.
* Fix      - The new-posts pill counted a member's entire backlog and printed an uncapped number.
* Fix      - The PWA service worker installed, reported active, and did nothing.
* Fix      - A member whose name contained non-ASCII characters could not be found in search.
* Fix      - An auto-suspend rule the owner had configured never fired.
* Fix      - Search reported a total it could not actually return.
* Security - The members directory no longer prints a member's WordPress username on the public "online now" list; it shows the public profile slug instead.
* Security - Deleting the free plugin destroyed the customer's invoices and other paid records.
* Security - An invitation is now bound to the address it was sent to and is no longer usable as a bearer token.
* Security - Hardened the outbound request guard that could abort an entire profile save.
* Dev      - The buddynext_safeguard_check filter now receives a $context argument ("create" or "edit") so create-time rules can skip edits.
* Dev      - The GDPR export is derived from the erasure registry, so a table that is erased is also exported.
* Compat   - Ships in lockstep with BuddyNext Pro 1.0.8. Install and test both together.

= 1.0.7 - July 2026 =

* New      - Private Community lockdown so the whole community can be members-only, with a buddynext_private_community_can_access filter to customise access.
* New      - "Get your community live" first-run setup checklist on the admin dashboard that auto-tracks your setup progress and dismisses when done.
* New      - Two-way discussion sync between the activity feed and Jetonomy forums, propagating edits and deletes both ways.
* New      - Unban control for members banned from a space, so an owner can reverse a ban from the space settings.
* New      - Unpin control on a space's pinned-posts strip.
* New      - Unread direct-message badge on the header Messages icon.
* New      - "Resend verification email" action in the composer when a member's email is not yet verified.
* Improve  - The add-field form now sets "Show on registration" directly and explains what each field type does.
* Improve  - The Skills profile group can now be removed, like the other starter groups.
* Improve  - The three gamification profile tabs are folded into a single Achievements tab.
* Improve  - Error toasts stay longer and are dismissible instead of auto-hiding early.
* Improve  - Space discussion buttons open the new-topic composer directly.
* Improve  - Members stay on the community front end after login and logout.
* Improve  - Dark mode now covers native form controls, skill chips, leaderboard badges, and the BuddyX and Reign mode toggle.
* Fix      - The delete-group confirmation in the profile-fields admin no longer overlaps the toolbar controls.
* Fix      - The profile "Edit avatar" and "Edit cover" links now open the matching picker.
* Fix      - Spaces filter pills no longer shrink or vibrate on hover, verified on BuddyX and Reign.
* Fix      - Reposting no longer fails silently and single-post comments toggle correctly.
* Fix      - Private images now display in the media lightbox for viewers allowed to see them.
* Fix      - The mobile bottom navigation no longer covers Save and Cancel on the Profile Edit and Settings screens.
* Fix      - Navigation and profile-tab labels now respect the active translation.
* Fix      - The post pin label no longer reads "Pin to profile" inside a space.
* Fix      - The gamification "on cooldown" points nag is suppressed; points are awarded silently.
* Fix      - Turning off the desktop sidebar rail no longer leaves an empty column on hub pages; content reflows to full width.
* Fix      - Member profiles with an empty sidebar no longer show a large blank gap on the right.
* Fix      - The Spaces directory count now matches the spaces shown instead of also counting hidden sub-spaces.
* Fix      - Profile action menus, the Share popover, and the Block and Report dialogs now close when you click outside them.
* Fix      - The "Remove Demo Data" button stays readable on hover instead of turning blank.
* Fix      - The media lightbox comment box now matches the BuddyNext style and centres its empty state instead of inheriting the theme's fonts and leaving a blank gap.
* Fix      - Linking an existing discussion in a space's settings now shows an error if the search request fails, instead of silently returning no results.
* Fix      - The License activation screen loads its styles and scripts correctly on live hosts with a symlinked or non-standard document root, instead of 404ing its assets.
* Security - Media lightbox actions are gated to logged-in viewers.
* Dev      - New buddynext_redirect_url filter for login and logout redirect control.
* Dev      - Notification and PageRouter audit fixes: removed dead code and corrected dependency wiring.
* Compat   - Aligned with BuddyNext Pro 1.0.7. Install both updates together.

= 1.0.5 - July 2026 =

Stability and integration hardening pass across auth, spaces, messaging, moderation, notifications, and search.

* New      - Media shared to the community links back to the activity it was posted in; a dedicated per-item media page is opt-in under Settings.
* New      - Direct messages gain per-conversation mute, load-older history, and in-thread search.
* New      - Scheduled posts get an hourly catch-up sweep so a missed cron never strands a post.
* New      - The member profile API exposes the Profile Strength checklist, and developers can reshape the checklist for custom profile schemas via a filter.
* Improve  - One navigation source powers both the web rail and the native app, so menus stay in sync.
* Improve  - Visiting Notifications clears the unread badge, and search adds a debounced typeahead with viewer-scoped visibility so members find only spaces they can see.
* Improve  - Onboarding can seed opt-in sample content from the setup wizard, and companion installs retry per row.
* Fix      - Authentication hardening: login rate-limiting, an email-verification gate before first sign-in, and an application-password token flow for the native app.
* Fix      - Spaces: a deleted space returns a proper 404 instead of a fatal, decline notifications send, and member avatars resolve in the API.
* Fix      - Followers and following lists respect connection visibility.
* Fix      - Auto-moderation matches on word boundaries (no false positives on substrings) and covers profiles and direct messages; bulk moderation runs asynchronously with progress.
* Fix      - Required profile fields are enforced on the full write path, and member-directory visibility honors the configured tier.
* Fix      - Search suggestions return grouped results and boost exact and prefix name matches.
* Fix      - Toggle switches keep a visible off-state track, the selected tab keeps its highlight, and modal close buttons keep their hover state under themed buttons.
* Fix      - Profile completion rewards fire only when the completion percentage actually changes, closing a refresh-to-farm-points loophole and a repeating cooldown notice.
* Fix      - Hashtag, mention, member, and space links resolve correctly on sites that renamed their community page slugs.
* Fix      - The profile completion reward milestone now follows the Profile Strength checklist members actually see, so finishing the visible tasks triggers it reliably.
* Fix      - Reshared posts cap their image and video preview height instead of filling the screen on wide layouts.
* Fix      - Email unsubscribe now shows a clear confirmation, digest unsubscribes actually stop digest emails, and digest emails carry working links instead of raw placeholders.
* Security - Registration and auth stay self-contained (in-house spam protection and optional TOTP two-factor); no third-party captcha is reintroduced.
* Dev      - Outbound webhooks cover membership events with a filterable catalogue, 30-day log retention, auto-disable on repeated failure, and PATCH updates.

= 1.0.4 - June 2026 =

* New      - Members can pick their interests from your space categories during onboarding and edit them any time on their profile, where each interest links to the matching spaces in the directory.
* New      - People and space suggestions are now personalized by the interests each member picks, so a brand-new member sees relevant members and spaces to follow and join from their very first session.
* New      - The For You feed ranks posts from spaces in a member's picked interests higher, and Explore suggests popular spaces from those interests instead of only the newest ones.
* New      - Developers can add their own per-space settings that appear on the space management screen, save automatically, and are available over the REST API - the same system the built-in space settings now use.
* New      - Profile sections can be limited to a member type, so each type gets its own profile fields - a restricted section appears only on profiles of members with that type and never on the signup form.
* New      - Every profile field can carry owner-written help text under its name and an example placeholder inside the input, shown on both the profile editor and the signup form.
* New      - A My Spaces view at /spaces/mine/ lists the spaces a member belongs to, with a friendly empty state.
* New      - Direct messages show a live typing indicator while the other person writes.
* New      - A read-only Email Log in the admin lists every message the community has sent, so owners can answer "did that email go out" without guesswork.
* New      - Connection request rows show the requester's headline and how many connections you share.
* New      - Space cards in the directory show how many sub-spaces a space has, counting only the ones the viewer is allowed to see.
* Improve  - Core profile fields (bio, headline, location) are now protected from accidental deletion, so search and member cards keep working no matter how the profile form is customized.
* Improve  - The Social Links, Work Experience, and Education profile sections can now be removed when they do not fit your community; profile pages simply hide a section that is gone.
* Improve  - Deleting a profile field or group that holds member data now shows exactly how many members are affected and asks you to type its name to confirm, and the cleanup runs in small background batches so large sites stay responsive.
* Improve  - Member lists inside a space and nested sub-spaces stay fast in very large communities.
* Improve  - Per-space settings no longer load on every page request, keeping large sites fast as the number of spaces grows.
* Fix      - Required profile fields are now enforced when saving: an empty value is rejected with a clear message next to the field instead of being silently accepted.
* Fix      - The setup wizard's profile sections now create the same real field types as a fresh install (URL inputs, date pickers, yes/no checkboxes) instead of plain text boxes with mismatched field names.
* Fix      - A photo added to the activity composer is shared only when you click Post; removing it or leaving the page no longer publishes it on its own.
* Fix      - Sharing a photo from the media viewer now opens the full Share menu with Repost and Copy link instead of silently copying the page link.
* Fix      - Deleting a space now keeps its sub-spaces by moving them to the top level, instead of leaving them stranded under a space that no longer exists.
* Fix      - The privacy choice on each Work Experience and Education entry is saved and shown correctly after you reload the profile editor.
* Fix      - The site-wide login redirect setting is now honored, so members land on the page you configured after signing in.
* Fix      - The after-login, after-logout, and after-onboarding redirect fields on Registration & Login now save, so the destinations you set are actually applied.
* Fix      - Signing in from a page a caching layer served stale no longer fails with "Cookie check failed" - the form retries with a freshly minted security token instead of re-sending the stale one baked into the cached page.
* Fix      - The email verification message is now actually sent when you require email verification; it was silently dropped, leaving new members waiting on the "check your inbox" screen forever.
* Fix      - The Welcome email now uses the template you edit in the admin; it previously sent built-in copy no matter what you wrote.
* Improve  - All email subject lines now follow one consistent style; your own customized subjects are left untouched.
* Fix      - The confirmation popup for removing media or deleting an album now explains what you are confirming; it previously opened with empty text.
* Fix      - Removed a repeated PHP notice about translations loading too early that filled the debug log on WordPress 6.7 and newer.
* Fix      - The community rail and mobile navigation toggles can now actually be turned off; unchecking them previously saved but silently reverted to on.
* Fix      - Changing a community page slug now takes effect immediately instead of returning "page not found" until permalinks were re-saved by hand.
* Fix      - Turning an integration menu off no longer silently disables its sub-tabs behind the scenes when you next save the screen.
* Fix      - Resetting an email template to default now restores the standard copy immediately; it previously left that email silently disabled until re-saved.
* Fix      - The media lightbox reaction bar now honors your enabled-reactions choice instead of always showing all six.
* Fix      - The email digest setting now reflects its real state; a fresh install previously displayed Disabled while digests were actually on.
* Fix      - The allowed email domains list is now enforced even when spam protection is switched off; it is an access policy, not a spam check.
* Fix      - The member data-export and account-deletion permissions can now actually be turned off on a fresh install.
* Fix      - New spaces now honor the default space type chosen in Spaces settings; the create dialog previously always preselected Open.
* Fix      - Deleting a member now also removes their pending email-verification tokens immediately.
* Fix      - Values saved in owner-created repeater profile groups now persist; they previously vanished after a success message.
* Fix      - Removed a PHP warning that fired on profiles whose fields hold multiple values, such as interests.
* Fix      - BuddyNext emails now always carry your configured sender identity, even when another plugin overrides the site-wide email sender.
* Improve  - The admin left navigation and stacked toggle rows now breathe with the same calm rhythm as the rest of the Wbcom admin family.
* Improve  - License moved to its own entry in the WordPress admin menu, so activating it no longer means hunting through tabs.
* Improve  - Every guest-facing login and register link routes through the community's branded auth pages instead of the bare WordPress form.
* Improve  - Members read as offline the moment they log out, and the feed's new-post check stops re-counting when nothing changed.
* Improve  - Choosing a member type at signup now shows each type's description, not just its name.
* Improve  - Integration Display is rebuilt as one card per integration with proper switches and descriptions instead of a plain checkbox list.
* New      - The admin spaces list shows each space's last activity and can sort by it, so you can tell active spaces from quiet ones at a glance.
* Fix      - Registration works out of the box: a fresh install now enables WordPress registration to match the plugin's default Open mode.
* Fix      - New members are searchable immediately in the members directory, messages, and site search, even on hosts where background jobs cannot run.
* Fix      - The onboarding wizard respects private spaces: joining one now sends a join request instead of granting instant membership, and the wizard only suggests open spaces.
* Fix      - Demo data files every space under a category so the directory's category filters work from the first click.
* Improve  - The admin works comfortably on iPad: the navigation keeps its sidebar layout instead of pushing content below the fold.
* Improve  - The Webhooks screen now uses the full panel width and lays event choices out as a comfortable grid.
* Improve  - Logo fields now use the WordPress media library with a preview and Remove button instead of a bare file input.
* Improve  - Settings cards fill the panel on every screen with inputs capped at a comfortable reading width, and the Custom CSS box gains syntax highlighting.
* Improve  - The Navigation screen leads with plain language; developer hook names and the capability field now live behind For developers and Advanced disclosures.
* Fix      - The Integrations screen no longer shows a Save button with nothing to save, drops a duplicate Connected label, and its description now matches the companion grid it shows.
* Fix      - Keyword rules set to Block now reject a new member's post instead of only holding it for review; a block always outranks a hold.
* Fix      - Posts using a banned hashtag are now rejected as the setting promises; previously the tag was silently dropped while the post published.
* Fix      - Blocked domains now also catch links pasted into the post text and subdomains of a blocked entry, not just the attached link field.
* Fix      - Moderation Log entries now record what was acted on and show correct times on hosts whose database timezone is not UTC.
* Fix      - Choosing a member type in the directory now filters the member list, and each type count matches the members shown when you open it.
* Fix      - A private space now shows a single join button instead of two.
* Fix      - The direct-message typing indicator clears as soon as you stop typing or send, instead of lingering.
* Fix      - The profile Media tab, albums, and other interactive profile sections load reliably, and album dialogs no longer flash open on page load.
* Fix      - The "loading more posts" indicator shows a clean loading bar instead of an empty bordered box.
* Fix      - Dragging a navigation tab by its handle in Settings > Navigation now reorders it; the drag was previously ignored, forcing you to edit each tab's position number by hand.
* Fix      - On your profile Activity tab, the post box now has a gap below it instead of sitting flush against the first post.
* Fix      - A secret space's name no longer appears in the browser tab title for members who cannot see the space.
* Fix      - Sharing works from the profile feed too; the share dialog previously opened only on the main feed.
* Dev      - Add-on plugins can register their own community hubs (pages, rules, templates) through the new HubRegistry, and their own template directories via buddynext_template_locations.
* Dev      - Bundled Action Scheduler updated to 4.0.0.
* Dev      - Every member-delete path funnels through one canonical purge event, including the WordPress GDPR eraser.
* Compat   - Requires PHP 8.1. Pairs with BuddyNext Pro 1.0.4 - install both updates together.

= 1.0.3 - June 2026 =

Member media uploads and albums on the profile, plus large-community scale and stability hardening.

* New      - Members can upload photos and videos from their profile Media tab, choose who can see each upload, and the media appears in the activity feed right away.
* New      - Albums on the profile Media tab: create albums, add and remove media, set a cover, drag to reorder, rename, change privacy, and delete.
* New      - Links you paste into a post or comment now turn into clickable links.
* New      - Object-cache health indicator on the Tools screen so owners can confirm a persistent cache is active.
* Improve  - Community pages, the home feed, search, widgets, and polls are cached and free of per-row queries, so they stay fast as membership grows.
* Improve  - Photo and video previews now generate a fast downscaled thumbnail, so uploads on the Media tab, the feed composer, and direct messages feel instant.
* Improve  - Online presence reads from an indexed table with object-cache throttling, so the online-members list stays accurate without loading the database.
* Improve  - Background jobs run through Action Scheduler with automatic retention pruning, keeping scheduled-task tables small.
* Improve  - Direct-message threads stop polling when the tab is hidden or closed, reducing battery and server load.
* Improve  - The following count is capped to keep the home feed fast for highly-followed accounts.
* Improve  - Member-directory results refresh immediately after a block or unblock instead of serving a stale cached list.
* Improve  - The mobile bottom navigation bar is taller with larger tap targets, and the center Create button opens the composer ready to type.
* Improve  - Admin settings fields, sidebar icons, and Explore result cards are visually consistent across every screen.
* Fix      - The profile display-name field no longer reverts to the login name when you click away, so members can change their name.
* Fix      - A video without a poster image now shows a generated thumbnail instead of a black tile.
* Fix      - Posting a poll without a question now shows a prompt to add one, instead of the Post button doing nothing.
* Fix      - The emoji button in the comment box now lines up with the send button.
* Fix      - The profile editor no longer warns about unsaved changes after you have already saved.
* Fix      - If the bundled licensing and update SDK is ever incomplete, the site stays up with a notice instead of a critical error.
* Fix      - Editing or deleting a comment you do not own returns a clear permission message instead of a server error.
* Fix      - Ending or dismissing an announcement updates the home feed straight away.
* Fix      - Type-scoped search for members, spaces, and posts returns results whether the type is named in singular or plural form.
* Fix      - Appeal decisions and member warnings are now recorded correctly in the moderation audit log.
* Fix      - The Online Members widget now lists members who are actually online.
* Fix      - Deleting a space clears its member and ban caches immediately.
* Fix      - Hardened activity hooks so a third-party listener can no longer trigger a fatal error when a post is created.
* Dev      - Removed legacy presence dual-writes, a dead database table, and unused cache methods; per-space settings and custom CSS no longer autoload.
* Compat   - Pairs with BuddyNext Pro 1.0.3. Install both updates together.

= 1.0.2 - June 2026 =

Theme-adaptive styling, an accordion admin nav, and a round of community fixes.

* New      - The admin left navigation collapses into an accordion that opens the active section and remembers your last open section.
* New      - Delete and Unsend actions in the direct-message menu.
* Improve  - BuddyNext adopts the host theme's colour scheme and font family (BuddyX, BuddyX Pro, Reign), so community pages match your theme; header icons follow the theme's header menu colour.
* Improve  - Sign-up Terms and Privacy links are admin-configurable instead of guessed from slugs.
* Improve  - Notification rows polished with a system-icon avatar and a clean fallback for unknown types.
* Fix      - Hashtag search returns results again, hashtags are indexed for every post type, and hashtag voting registers correctly.
* Fix      - The favourite toggle in the media lightbox now responds.
* Fix      - Removed the blank gap below the footer on BuddyX and BuddyX Pro auth pages, and fixed the header chrome layout inside the BuddyX header.
* Fix      - Host-theme button fill no longer leaks into message action buttons.
* Fix      - A deleted user's profile values and bookmarks are now purged.
* Dev      - Composer is no longer required at runtime (hand-written autoloader, vendor is dev-only).
* Compat   - Aligned with the WordPress 6.9+ and 7.0 Abilities API (ability category plus execute and permission callbacks).
* Compat   - Pairs with BuddyNext Pro 1.0.2. Install both updates together.

= 1.0.1 - June 2026 =

* New      - Media shared from the WPMediaVerse upload surface now appears in the community activity feed. Images post inline; audio and video link to the media page. A deferred, attached-to-post guard prevents duplicating media that was posted through the BuddyNext composer.
* New      - Link posts to supported providers (YouTube, Vimeo, and other oEmbed sources) now render an embedded player instead of a plain link card.
* Improve  - Link previews use the provider's real oEmbed title instead of a placeholder such as "- YouTube".
* Fix      - Resharing a photo or a video/link post now previews the original's image or thumbnail instead of rendering an empty quote.
* Fix      - The companion installer retries a transient store timeout once, so onboarding no longer fails to install a companion when the store is briefly slow to respond.
* Dev      - The admin hub name and logo resolve through the buddynext_brand_name and buddynext_brand_logo_url filters, and a shared logo-upload helper backs both Appearance and Pro white-label.
* Compat   - Pairs with BuddyNext Pro 1.0.1. Install both together.

= 1.0.0 - June 2026 =

The first stable release of BuddyNext - the community operating system for WordPress. A complete social layer in one plugin.

* New      - Activity feed with posts, polls, reactions, threaded comments, bookmarks, hashtags, and site-wide announcements.
* New      - Spaces: public, private, and hidden communities with membership, roles, and per-space feeds.
* New      - Member profiles with customizable field groups, a social graph (follows and connections), and a member directory.
* New      - Direct messaging with media, a conversation info panel with shared media and safety actions, and a full-bleed media lightbox.
* New      - Moderation suite: reporting, a review queue, strikes, suspensions, and appeals backed by an immutable audit log.
* New      - Onboarding wizard, gamification achievements, notifications, and a Progressive Web App with branded install icons.
* New      - Full translation readiness: every template, admin label, and JavaScript module is internationalized with a complete buddynext.pot.
* Compat   - Pairs with BuddyNext Pro 1.0.0. Direct messaging and media are powered by the WPMediaVerse companion plugin.

= 0.6.0-beta1 =

QA hardening across moderation, email, and navigation, membership enforcement seams for BuddyNext Pro, and a front-end plugin-isolation fix. Pairs with BuddyNext Pro 0.6.0-beta1.

* New      - Membership enforcement seams (entitlement gates) that BuddyNext Pro plans hook into.
* New      - Custom navigation tabs can now be deleted.
* Improve  - Moderation: full audit trail; the admin queue now surfaces action failures instead of false-success notices.
* Improve  - Email: every seeded template is shown in the editor; Preview Text is applied as the inbox preheader; sends are logged.
* Improve  - Navigation: Messages and integration-bridge options are gated on their required plugin being active.
* Improve  - Appearance logo and default theme reflect on the front end; pin/unpin updates the feed without a reload.
* Improve  - Settings: hide Connect for unconfigured social providers; gate Direct Messaging on WPMediaVerse.
* Fix      - Duplicate transactional emails on moderation actions (2-3 copies) reduced to one.
* Fix      - Social-login verified email is now recognized (meta key mismatch).
* Fix      - Isolation mu-plugin no longer strips BuddyNext Pro on front-end routes, and matches route segments exactly so pages like /membership/ are not mis-isolated.
* Fix      - Allow assigning an existing page whose slug matches a hub.
* Security - Masked secret input fields for admin credentials.
* Compat   - Pairs with BuddyNext Pro 0.6.0-beta1. Install both together.
