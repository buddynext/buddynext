# Privacy and Data

BuddyNext gives members real control over their personal information and gives site owners the tools to run a community that respects that control. Members can download a copy of their data or delete their account at any time. Owners decide whether a cookie consent banner appears, how long inactive data is kept, and whether the self-service export and deletion tools are available.

![Privacy settings: who can see your profile, follow you, send requests, message you and mention you](../images/settings-privacy.webp)

![Members - Privacy & Data admin tab for consent, retention, export, and deletion settings](../images/admin-privacy.webp)

These tools exist so your community can be trustworthy by default and so you can meet privacy obligations such as the GDPR without bolting on a separate plugin.

## Why it matters

People share more freely when they trust that they can get their data back and walk away cleanly. Privacy regulations such as the GDPR treat that as a right, not a courtesy: the right to access your data and the right to be forgotten. By wiring export and deletion into the member experience - and giving owners a single place to set retention and consent - BuddyNext keeps your community compliant and your members confident.


## Owner settings

These live in the admin area under **BuddyNext > People > Privacy & Data**.

| Setting | What it controls | Default |
|---|---|---|
| Show cookie consent notice | Shows a cookie consent notice to visitors. Turn on where local law requires a consent prompt. | Off |
| Delete records after a set time / Data retention (days) | Automatically deletes records older than this many days: closed moderation reports (counted from when they were closed) and (with Pro) analytics events. Open reports and the moderation log are never deleted. It does not delete member profiles or posts. | 365 |
| Notification and email log retention | How long read notifications and email-log entries are kept: 30, 60 or 90 days. Unread notifications are always kept for 90 days, whatever you choose. This permanently deletes the older entries. | 60 days |
| Allow members to export their data | Lets members download a copy of their own data from their settings. Turning this off removes the Export control for members. | On |
| Allow members to delete their account | Lets members delete their own account from their settings, after a 7-day paused wait they can cancel. Turning this off removes the Delete account control for members, and MediaVerse's app refuses a delete request too. Admins can always delete accounts. An app that offers sign-up must offer deletion (App Store rule), so leave it on if you have an app. | On |

With MediaVerse active, **Online status and uploads** on the same screen shows two of its settings, each with a **Change in MediaVerse** button: who can see online status, and who can see a new upload. BuddyNext follows both, so there is nothing to set twice.

> **Note:** Export and deletion are member rights under privacy law. Leave them on unless you have a specific reason and an alternative process for handling member requests. If you turn them off, make sure members know how else to reach you with a data request.

> **Note:** Search engine indexing is left to WordPress (**Settings > Reading**) and your SEO plugin; BuddyNext has no indexing setting of its own. Members can keep their own profile out of search engines with **Show my profile to search engines** in their privacy settings. See [SEO Plugins](../integrations/11-seo-plugins.md).

## Private Community

Some communities are not meant to be seen by the public - an internal team space, a paid community, or a group that should only be visible to its own members. The Private Community setting puts your whole community behind a login screen.

**Where to find it:** in the admin area, open BuddyNext, then Members, then the Privacy & Data tab, and look under Private community. Turn on "Require login to view the community."

**What happens when it is on:** a visitor who is not signed in is sent to your login page instead of seeing the feed, member directory, spaces, or any other community page. The login, registration, password-reset, and email-verification screens stay reachable, so a new visitor can still sign up or sign in. Once someone logs in, they see the community normally.

Your other plugins follow the same switch:

- **Career Board:** jobs, companies and resumes ask for login. Needs Career Board 1.8.7.
- **WB Listora:** listings, categories and the map ask for login. Needs WB Listora 2.2.0.
- **Eventonomy:** events, places and calendars ask for login.
- **Learnomy and WPMediaVerse:** courses and media ask for login.
- **Jetonomy:** forums, topics and forum blocks ask for login. Needs the latest download of Jetonomy 2.2.2. If you are on 2.2.2 and a signed-out visitor can still open the forum, download Jetonomy 2.2.2 again and reinstall it. With an older version, also change Community Access in Jetonomy's settings.

**What stays public:** your normal WordPress pages and blog, with the names of the people who write blog posts. Other members are left out of WordPress's own user list, author pages and sitemap, and its link previews and RSS feeds name your site instead of them.

**When to use it:** turn this on if you are running a members-only or invite-only community and do not want any content visible to logged-out visitors, including search engines and people following a shared link. Leave it off for a community that is open to the public, where visitors can browse before deciding to join.

> **Note:** This setting is off by default, so your community stays public unless you turn it on.

## Cookie consent banner

If your community needs to ask visitors for cookie consent - for example under EU or GDPR rules - BuddyNext can show a small cookie notice at the bottom of the screen on a visitor's first visit.

**Where to find the cookie banner setting:** in the admin area, open BuddyNext, then Members, then the Privacy & Data tab, and look under Cookie consent. Turn on "Show cookie consent notice."

**Change the cookie notice text:** once the banner is on, a "Notice text" box appears right below the toggle. Type your own wording there and save. Leave it blank to use the built-in message. Line breaks you type in the notice text show in the banner. If your site has a Privacy Policy page set (under the WordPress Settings, Privacy screen), the banner links to it automatically.

**Change the button and link labels:** below "Notice text" you can also set the "Accept button label" (the text on the dismiss button - default "Got it") and the "Privacy-policy link label" (the text of the link to your privacy policy - default "Privacy policy"). Leave either blank to keep its default. Every part of the banner's wording is editable from admin - no translation plugin needed.

**How the notice behaves:** it appears once. When a visitor clicks the accept button, their choice is remembered and the banner is not shown again. BuddyNext itself only sets essential cookies, such as the one that keeps members signed in.

> **Tip:** can't find it from a search? The cookie banner lives on the Privacy & Data tab. You can also press Cmd/Ctrl + K anywhere in the BuddyNext admin and type "cookie" to jump straight to it.

## What members control on their own Privacy tab

Under **Settings > Privacy**, each change saves as soon as a member makes it. The controls are **Who can see my profile**, **Who can follow me**, **Who can send me connection requests**, **Who can notify me with an @mention** (Members, My connections or Nobody), **Private account** (only approved followers see posts; new follows arrive as requests), **Show when I'm online**, **Show me in the member directory**, **Show my profile to search engines** and **Hide my profile views**. **Who can message me** is shown here too, but it is set in MediaVerse and BuddyNext only displays it. With a current MediaVerse, a one-line explanation under the row says what the selected choice allows and changes when the choice changes. Older MediaVerse versions show the row without the explanation.

**Who can see my profile** controls who can open the profile page. A member set to "Only me" still appears by name and photo in the Members directory, in search and on posts they share, because the directory only shows that a member exists. Use **Private account** to limit who sees their posts.

**Show when I'm online** is on by default. Turned off, the member's green dot and online status disappear from the member directory, the Online only filter, the Online now list, profiles, feed cards and Messages, and from Jetonomy pages when Jetonomy is active. It works both ways: while it is off, the member does not see anyone else's status either. The same choice covers the read mark in one-to-one messages. If the site limits online status in MediaVerse to followers or nobody, BuddyNext follows it. Site moderators and admins still see the status, with a **Hidden from members** label on the profile. With Jetonomy active the choice is the same one Jetonomy's own setting stores, so a member who already hid their status in Jetonomy stays hidden.

## Export my data

Members can download their own information at any time when the owner has left export enabled.

1. Open your account and go to the Privacy or Your data section.
2. Choose Export under "Export my data".
3. A file downloads with a copy of your profile, activity, and connections.

The file is a portable copy you can keep or move elsewhere. Exporting does not change or remove anything in the community - it is read-only.


## Delete my account

Members can delete their own account when the owner has left deletion enabled. The account is paused first, so a change of mind costs nothing.

1. Open Settings and go to Privacy.
2. Under "Delete my account", enter your account password and choose **Delete my account**.
3. No password (for example, you signed up with a social login)? Choose **I don't know my password**. WordPress emails you a confirmation link, and opening it starts the same wait.

Your account is then paused for 7 days. While it is paused you can still sign in and read, but you cannot post, others cannot see you, and you get no notifications. You get one email with the date and a link to cancel. When the 7 days end, BuddyNext deletes your community data in small batches and then removes your account. Paid memberships stop renewing at once; you keep access until the paid period ends.

To keep your account, choose **Cancel deletion** in the same place, in the app, or from the link in the email. Everything comes back as it was, and you get an email saying the deletion was cancelled.

Site owners see paused members under **Users > Deletion pending**, with the date and a **Cancel deletion** link on each row.

## What deleting an account removes

Deleting a member account is a full erasure - there is no "keep my content" option:

- Your personal profile data, preferences, follows, connections, and blocks are erased.
- Your posts and comments are permanently deleted along with the account - genuinely removed, not just hidden from view. Once the deletion runs, they are gone.

Messages and uploaded media live in WPMediaVerse, so they are exported and erased by MediaVerse's own privacy tools, not by BuddyNext.

This matches the standard expectation that deleting an account removes the person and their content, rather than keeping it under another name.

## Good to know

- **Invitations are found by email.** A WordPress privacy export (**Tools > Export Personal Data**) lists every BuddyNext invitation sent to that email address, however many there are, with the date (shown in the site timezone), Space, status, expiry and the first name the inviter typed, even for a person who never joined. A privacy erasure removes those invitations too.
- **GDPR alignment.** The export tool supports the right of access (members get a copy of their data), and the deletion tool supports the right to erasure (members can be forgotten). Retention and consent give owners the policy controls that privacy regimes expect.
- **What gets removed.** Deletion erases everything tied to the member: profile, preferences, follows, connections, blocks, and their own posts and comments. It is a complete erasure, not a hide, with no option to retain the content.
- **Administrators are protected.** A site administrator cannot delete their own account through the member-facing tool, so you cannot accidentally lock yourself out of your own community. Instead of a button, an administrator sees a note under **Delete my account** saying another administrator can remove the account from **Users** in the WordPress dashboard.
- **Consent is community-wide.** The cookie banner applies to the whole community. Individual members can still choose to hide their own profile from search engines in their Privacy settings.

## Memberships and invoices (BuddyNext Pro)

A member's WordPress privacy export includes their memberships and invoices. A privacy erase request does not remove invoices or the subscriptions behind them: they are financial records the site must keep for tax purposes, and the erase report says so.

## What changed in 1.3.1

- **Private accounts cover held photos.** When a member makes their account private, every photo in their library is narrowed with the rest, including a photo still waiting for review. When a moderator approves it later, it does not become public.

## Related

- [The Guest Experience](09-guest-experience.md) - what a logged-out visitor sees, and Private Community
- [Account Settings](07-account-settings.md) - the login and access side of a member's account
- [Post Privacy and Visibility](../community/03-post-privacy-and-visibility.md) - how per-post audience is enforced
