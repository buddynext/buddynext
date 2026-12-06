# What's New in 1.3.1

This release gives the feed one shared card look with a comment preview and Congratulate, adds audio and video players, a boxed Poll panel in the post box, event teasers, and one Settings > AI screen with Help me write and daily limits. It also makes search, names and profiles follow who is looking and lets an assistant run community actions through the Abilities API.

> **Note:** BuddyNext free and BuddyNext Pro are released together. Update both at the same time and test them together.

## Headline features

- **Feed cards.** Badges, courses, certificates, discussions, jobs and events share one grey card with a label, a bold title and one picture. Each can show the one comment worth reading, with **Reply** and **View all comments**, and badge, course and certificate cards have a **Congratulate** button that opens the comment box with a greeting and never sends it. See [Feed Cards](../community/15-feed-cards.md).
- **Galleries and albums.** A MediaVerse gallery is one feed post with every public photo, and a public album is one card with its title, cover and count.
- **Audio and video players.** Clips play in place in the feed, on profile and Space Media tiles and in chat, one at a time. See [Audio and Video Players](../community/16-audio-and-video-players.md).
- **Post box.** The Poll panel is one boxed panel with two options to start, **Add option** up to five, and **Ends in** choices (No end, 1 day, 3 days, 1 week, Pick date) shown in site time. Schedule and announcement use the same boxed panel. A post is a poll, an announcement or a document, never two, and the composer asks before it replaces one. A draft stays in the place it was written, and the **More** button on a phone shows a dot when a folded tool is on. A post cannot be scheduled in the past. See [Post Composer](../community/02-post-composer.md) and [Polls](../community/06-polls.md).
- **Noto Emoji reactions, animated with Pro.** The six reactions are Noto Emoji stills, and with Pro the pickers and your own reaction animate, staying still for reduced motion. See [Reactions](../community/04-reactions.md).
- **Event teasers.** An event for people outside its Space shows its title, date, time and one action: **Join**, **Request to join** or **See plans**, on Explore and on a paid Space's own page. With Pro an event card shows who is going. Members-only events are found in search only by the people who may open them. See [Eventonomy](../integrations/10-eventonomy.md).
- **Settings > AI (Pro).** One screen replaces **Campaigns > AI Feed** and the separate AI Moderation tab: your provider, Suggested replies, Help me write, AI search, AI moderation per kind of content, a site daily limit (1,000) and a daily limit per member (50, administrators not limited), and the Smart feed, which needs no AI key. See [AI Settings](../pro/15-ai-feed-and-moderation.md) and [Help Me Write](../pro/15a-help-me-write.md).
- **Email me a login link (Pro).** Members can sign in with a one-time emailed link. It is off by default and has its own switch in Settings > Features. See [Email Me a Login Link](../pro/29-email-login-link.md).

> **Upgrade note:** AI moderation no longer reads comments, edits or direct messages by default. Posts are still checked. Turn any of them back on under **Settings > AI**.

## Better for site owners

- **Abilities for assistants.** BuddyNext registers 54 real actions with the WordPress Abilities API (47 in Free, 7 in Pro): read the home feed, post and comment, follow and connect, manage Space join requests and bans, work the reports queue, suspend members and decide appeals, and read the community and membership overviews. Each one gives a member exactly what the app would, so an assistant never sees or does more than the member could. This needs WordPress 6.9 or newer. See the Abilities API page in the Developer Guide.
- **AI provider status and Test connection.** The AI screen (Settings > AI) opens with an AI provider box that shows whether a provider is connected, the model that last answered and the last failure in the provider's own words. **Test connection** checks one short text request and one search request and tells you in plain words which worked. A failing key is no longer silent (BuddyNext Pro).
- **Semantic search uses the OpenAI connector.** The separate embedding key and model settings are gone. Semantic search reads the OpenAI key from Settings > Connectors, and a notice appears if search is on and the key is missing. Only public and members-only posts are sent, and a post that stops being one of those loses its stored data. A privacy paragraph for your policy is added under Settings > Privacy (BuddyNext Pro).
- **Community and membership overview numbers** are available to administrators and moderators as read-only data, matching the numbers on the Community Admin and Membership screens.
- **Search follows who is searching.** Members find members-only, followers-only, connections-only and only-me posts they are allowed to open, visitors and locked members do not, and the counts and pages agree. New command `wp buddynext repair-search-index` clears search rows whose content is gone.
- **Site moderators.** Moderators in Community Admin can unsuspend, list suspended members and ban in any Space, with rank rules that stop them acting on peers or above.
- **Profile fields.** You can turn any field Off, Core fields included. Answers are kept and come back when it is On again.
- **Member types.** Renaming or deleting a type with many members now works through them in background batches.
- **Return pages.** After login and after onboarding, a specific page the member was going to wins, and a generic one goes to your After login or After onboarding setting.
- **Ten languages.** BuddyNext and BuddyNext Pro are fully translated in German, Spanish, French, Italian, Japanese, Korean, Dutch, Brazilian Portuguese, Russian and Simplified Chinese, with the same word for the same thing throughout.
- **Plans.** Deleting a plan cancels billing at the provider without refunds, plan profile groups read as ticked meaning included, and the Personal Analytics switch is explained (BuddyNext Pro).
- **PeepSo import.** The free BuddyNext Importer now reads a PeepSo community as well as BuddyPress and BuddyBoss: profile fields, VIP icons as member types, groups and pages as Spaces, posts, comments, reactions, polls, journal posts, friends, follows, blocks, albums, photos and private messages, each with its original date. Stories, file attachments, scheduled and pending posts and a few group settings are listed before the run and not carried. See Moving Your Existing Members and Content.

## Better for members

- **Names are never email addresses.** A member created with only an email shows their name or handle, and an address never finds anyone in search.
- **Suspended members are told what to do.** A refusal says the account is suspended and links to Review your account status, in the app, on the site and for direct messages.
- **Pending review.** A photo or video held for moderation shows a Pending review label to its owner and to moderators.
- **Private accounts cover held photos.** A photo waiting for review is narrowed with the rest when an account goes private.
- **Links keep their destination.** A Log in link opened while signed in, a Log in button on the login page and a Space invite through sign-up and onboarding all lead where the link points.
- **Cleaner counts.** Mutual connection numbers, the leaderboard, notification totals and comment counts leave out members and comments you cannot see.
- **New posts in place.** A new post or repost appears on top of the feed without a reload, and Load more is near instant.
- **Comments and replies.** A reply under a hidden comment is refused the same way as a reply under a missing one, and a deleted member's comments keep other people's replies visible.
- **Smart replies.** Smart reply suggestions only use comments the member can read (BuddyNext Pro).

## Faster and safer on large sites

- Comment threads cut hidden authors in the database query, and bell counts no longer scan per row.
- The Explore pulse reads members from WordPress's stored count, newest members page by keyset, and the Suspensions tab pages through every active suspension.
- Notices, toasts, tap targets and colours follow the design tokens, in light and dark.

## Polish in this release

- **Mobile bar.** The bottom tab bar no longer covers the end of your theme's footer on any theme, including Divi and Twenty Twenty-Five.
- **Toasts** wrap long text and put a long message's button under it.
- **Login and sign-up panel.** Your banner photo keeps its own colours.
- **Emails.** An unknown plan reads "Your membership" instead of leaving a gap.
- **Link previews.** Only the preview text the server resolved is kept, and a banned word in a preview drops the preview, not the post.
- **Dates** everywhere use your site's time zone through one shared formatter, with no change to what you see.

## Related

- [Abilities API](../developer-guide/24b-abilities-api.md)
- [AI Settings](../pro/15-ai-feed-and-moderation.md)
- [Search](../community/12-search.md)
