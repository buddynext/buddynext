# Post Composer

The post composer is the box at the top of the feed where members write and publish posts. It handles plain text, photos and media, links with a preview card, polls, and scheduling, and it lets members edit, delete, pin, and save drafts of their own posts.

![The BuddyNext post composer card at the top of the home activity feed, with Post and Article tabs, the audience choice and the Post button](../images/community-activity-feed.webp)

## Why use it

Posting has to be effortless or members will not do it. The composer is always visible at the top of the feed so writing a post is one click away, and it grows to fit whatever the member is sharing, a quick thought, a photo, a poll, or a link, without sending them to a separate page.

For members, the value is reach and control in one place: they write once, choose who sees it, and it lands in the right feeds. Drafts mean a half-written post is never lost, and the edit window lets them fix a typo without deleting and re-posting.

For owners, the composer is where you set the tone and the guardrails. Rate limits and review thresholds keep spam and drive-by accounts from flooding the feed, while link previews and the emoji picker keep posts rich and readable. You can tune all of it without touching code, so the same composer suits a tight professional network or a busy public community.

## How it works (for members)

### Writing and publishing a post

A member types into the composer and clicks **Post**. The post is created and appears in the feed. The composer supports several post types from one box:

- **Text** - the default. Just type and share. @mentions in the text notify the people named.
- **Photo and media** - attach photos, videos or audio from the **Add photo, video or audio** button. A member can only attach their own media. A post carries at most 4 files; the composer stops at that number and the server holds the same limit. Developers can change it with the `buddynext_max_media_per_post` filter.
- **Document** - attach a file with the **Attach a document** button. It posts as a document card. Documents are stored by MediaVerse.
- **Link** - paste a URL into the post. The community fetches the page's title, description, and thumbnail in the background and attaches a preview card. The preview may take a moment to appear after posting.
- **Poll** - turn the post into a poll. The **Poll** tool opens one boxed panel with two options to start, **Add option** up to five, and an **Ends in** choice. See [Polls](06-polls.md).
- **Also add to my story** - with MediaVerse Pro stories on, a public photo or video post from the home feed shows this option. Once the post is live, each photo or video is also added to the member's story. See [MediaVerse](../integrations/02-wpmediaverse.md#stories-on-the-home-feed).
- **Schedule** - the **Schedule for later** tool opens a boxed **Schedule** panel with a **Publish on** date and time. The post is held and published when that time arrives. The panel names your site's timezone (for example "Times are site time (Europe/Berlin)"), so the time you type is the time the post card will show. A time that has already passed is refused.
- **Announcement** - the **Post as announcement** tool (for members allowed to pin) opens a boxed panel with the same look and the site timezone. An announcement cannot end before it starts.
- **Help me write** (Pro) - with Pro and AI turned on, a writing helper appears beside the tools. See [Help Me Write](../pro/15a-help-me-write.md).


### One tool at a time

A post is a poll, an announcement or a document, never two of them. If a member opens a second one while the first is in use, the composer asks first, for example "A post can have a poll, an announcement or a document, not two of them. Remove the poll to add the announcement?" with **Keep the poll** and **Remove and add the announcement**. Nothing is thrown away until they choose.

![The composer asking whether to replace a poll with an announcement](../images/composer-replace-tool.webp)

A schedule can sit beside any of them, because it only decides when the post goes out.

![The Schedule panel in the composer, showing Publish on and the site time zone](../images/composer-schedule-panel.webp)

### The composer card

The composer is one card with a soft border and rounded corners. When a member can write articles, **Post** and **Article** sit on the card's top line as text tabs, and the selected tab has a 2px accent underline. The submit button reads **Post** in Post mode and **Write article** in Article mode.

A member with a profile photo sees it beside the box. A member with no photo sees their initials on a soft tinted disc instead. Keyboard focus on a tab, tool, audience control or button shows one 2px accent ring.

On a phone, the document, poll, schedule, announcement, members-only and partner tools fold behind one **More** button (the three dots). When a folded tool is in use, the **More** button shows a small dot and names which tool is on, so a poll or schedule is never hidden. Tap it to open the tools on their own row. Press Escape or tap outside to close it; focus returns to the **More** button. On a desktop all the tools stay in the row and there is no **More** button.

### Writing an article

Members who can write articles see two tabs at the top of the What's New composer: **Post** (the composer described above) and **Article**. Switching tabs never loses what you typed in the post box.

The Article tab gives a one-line prompt for a longer piece, a title box with the placeholder **Article title**, and the **Write article** button, which opens the article editor with the title already filled in. The panel is one row, the same height as the Post box, so the feed below does not move when you switch tabs. **My drafts** and **My articles** sit beside the tabs and show how many of each you have; an unfinished draft is one click away under **My drafts**: My drafts counts drafts, My articles counts published and private articles. While you have an article waiting for review, a third link, **Pending**, shows how many and opens that list; with nothing waiting it is not shown.

The Article tab does not save or report a draft itself. Drafts of an article live in the article editor, and the **Draft saved** note you see in the composer belongs to a post draft in Post mode.

The editor is WB Member Blog when it is active (see [WB Member Blog](../integrations/09-member-blog.md)), otherwise the WordPress editor for members who can use it. Members who cannot write, and logged-out visitors, see the composer with no tabs. Space composers and the composer on a profile have no Article tab. A published article reaches the feed as one article card.

Owners turn the tab off with the **Navigation** switch on the **Articles** card in **BuddyNext > Connect > Integration Settings**. The switch is there whether or not WB Member Blog is active; with Member Blog active it also controls the profile Articles tab. Developers can offer the tab in space or profile composers with the `buddynext_composer_article_tab` filter (see the developer guide's Integration Bridges page).

### Choosing who sees a post

Before posting, a member picks an audience from the audience control in the composer. On a desktop it shows just the current choice (for example **Public**) and a small arrow. On a phone it is a quiet line that reads **Posting to Public**. The choices are Public, Followers, Connections, or Only me. Site admins and space managers get a fifth option, Members only, which keeps the post publicly listed but shows logged-out visitors only a short teaser and a prompt to join. When posting inside a space, the audience is the space's members. The full meaning of each level and how it is enforced is covered in Post Privacy and Visibility.


### Editing and deleting your own posts

A member can edit their own post to fix or update the text, change its audience, and add or remove photos and videos, as long as the edit window is still open (see the settings below). In the edit form, **Add photo or video** uploads more, and the **×** on a thumbnail takes it off the post; a text post that gains a photo becomes a photo post, and one that loses its last photo becomes a text post again. Taking a photo off a post does not delete it: it stays in the member's media library. After saving, the post card keeps its paragraphs, @mentions and hashtag links without a reload. Typing `@` or `#` in the edit box shows the same member and hashtag suggestions as the composer. Posts that were published without a caption (a photo, file or link on its own) also offer **Edit**, and the editor adds the caption box. If an older post carries more than 4 files, it stays editable; you just cannot add more. Edited content is re-scanned by the same content checks that run on a new post, so an edit cannot slip banned words or a blocked link past moderation. A member can delete their own post at any time.

### Rescheduling a post you have queued

While a post is still scheduled and has not gone live, editing it also lets you move its slot. Open the post's edit form and you will find a **Scheduled for** control, prefilled with the time you picked and labelled with your site's timezone. Change the date and time, save, and the post publishes at the new moment instead. You no longer have to delete a scheduled post and write it again just to move it.

Two rules apply:

- The new time must be in the future. A time that has already passed is refused.
- Only a post that is still scheduled can be moved. Once a post has published, its edit form has no schedule control - editing cannot pull a live post back out of the feed.

### Pinning a post

A member can pin one of their own posts to the top of their profile so visitors see it first. Pinning is profile-only: inside a space, important content is featured through **Announcements** instead (admin-controlled, dismissible, and able to expire on their own - see Activity Feed). Free allows one pin on a profile; Pro raises this (see Free vs Pro).

### Drafts

As a member writes in Post mode, the composer saves the in-progress post as a draft so nothing is lost if they navigate away or close the tab, and shows a **Draft saved** note beside the button. A draft belongs to the place it was written: a draft started in a Space comes back only in that Space, and a draft started on the home feed stays on the home feed. The draft is saved on your account, so a post started on the website continues in the app, and the reverse. Article mode makes no draft claim of its own; the article editor keeps article drafts.

## Setting it up (for owners)

The composer's behavior is controlled from three admin tabs, shown in the **Where** column below. All work in Free.

| Setting | Where | What it does | Default |
|---------|-------|--------------|---------|
| Post edit window (minutes) | Engagement > Social (Activity Feed) | How many minutes after posting a member can still edit their post. Untick the box for no limit. Administrators are never limited. | 60 |
| Enable link previews | Engagement > Social (Activity Feed) | Whether pasted links get an auto-fetched preview card. Turn off to stop the community from fetching external pages. | On |
| Enable emoji picker | Engagement > Social (Activity Feed) | Whether the emoji picker is available in the composer. | On |
| Polls | Settings > Features | Whether members can create poll posts. | On |
| Post rate limit (per minute) | Automation > Controls | Maximum posts one member may publish per minute, to stop flooding. Untick the box to disable. Administrators and moderators are exempt. | 10 |
| Comment rate limit (per minute) | Automation > Controls | Maximum comments one member may publish per minute. | 30 |
| Duplicate post window (minutes) | Automation > Controls | If a member re-posts identical text within this many minutes, the duplicate is published but flagged into the moderation queue for review. Untick the box to disable. | 0 (off) |
| New member review threshold | Automation > Controls | New members whose total post count is below this number have their posts flagged into the moderation queue for review (the post still publishes). Untick the box to disable. | 0 (off) |

> **Note:** BuddyNext uses reactive moderation, the same model as mainstream social platforms. The duplicate and new-member thresholds do not hold a post back; the post publishes and a report is filed so a moderator can review it after the fact. BuddyNext has no admin setting for holding every post for approval; a developer can switch that on with a filter (see Content Safeguards).

> **Tip:** Leave the duplicate and new-member thresholds at 0 for an established, trusted community. Turn them on when you start seeing spam from fresh sign-ups; the new-member threshold is the most effective single setting against drive-by spam.

## Good to know

- **The schedule tool is in the Free composer.** A Free member can pick a future time and the post stays hidden until then, because the feed never shows future-dated posts. What Pro adds is a place to see and manage scheduled posts, not the clock itself.
- **Scheduling is a capability you can withdraw.** "Schedule posts" is one of the role capabilities under BuddyNext > People > Roles & Capabilities. It is granted to members by default; clear it for a role and that role gets no schedule control in the composer, and cannot reschedule an existing post either.
- **Schedule times are site times.** Every schedule control reads and writes in the timezone set at WordPress **Settings > General**, and names that zone in its label. An author in a different timezone sees the same digits on the control and on the published post card, rather than two numbers for the same instant.
- **Polls have 2 to 5 options.** The panel starts with two and **Add option** adds up to five; fewer than two filled-in options is rejected with a clear message. Each member gets one vote per poll, and a vote can be switched or removed but not stacked. By default a poll closes after 3 days.
- **Announcements need permission.** The megaphone (**Post as announcement**) button shows only for administrators, and for space owners and moderators inside their own space. The post pins to the top of the feed as the announcement banner described in Activity Feed, with an optional **Auto-expire at** time.
- **Suspended members cannot post.** A suspended account is blocked from creating posts, comments, and reactions until the suspension ends.
- **Unverified members are prompted to verify.** If your community enforces email verification, a member who has not confirmed their address sees a prompt in the composer instead of the post going through, with a **Resend verification email** button right there. Once they verify, posting works normally. When email verification is not enforced, this never appears.
- **Archived spaces are read-only.** Once a space is archived it stops accepting new posts. So do its sub-spaces, until it is restored.

## Free vs Pro

The composer itself, including the schedule clock, link previews, emoji picker, polls, drafts, editing, deleting, rescheduling a queued post, and single-post pinning, is fully available in Free.

Pro adds two things on top:

- **Scheduled posts management** - a queue view of everything a member has lined up, plus an admin screen (BuddyNext > Messaging > Scheduled Posts) where the owner can see every scheduled post on the site and cancel it or publish it immediately. Free schedules and reschedules a post from the composer and the post's own edit form; Pro is where the queue is managed as a whole.
- **Multi-pin** - pin more than one post to a profile at a time. Free allows a single profile pin.

## Related

- [Post Privacy and Visibility](03-post-privacy-and-visibility.md) - the audience menu in the composer
- [Polls](06-polls.md) - the poll post type the composer creates
- [Scheduled posts](../pro/05-scheduled-posts.md) - the Pro queue for managing scheduled posts
- [Multiple pinned posts](../pro/06-multi-pin-posts.md) - pinning more than one post on a profile
