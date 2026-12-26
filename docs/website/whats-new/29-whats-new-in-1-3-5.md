# What's New in 1.3.5

This release connects BuddyNext more closely with the plugins around it: listing updates in the bell, one private community across every plugin, and a way for a member who waits for approval to buy a course. Site administrators can set up and run the community through AI tools, and Pro coupons can cover one payment or all of them. It also prepares the website for the mobile app and closes several privacy gaps.

> **Nothing to install first.** BuddyNext updates and runs on its own. Messages, photos and files come from the free WPMediaVerse plugin, forums from Jetonomy, and points and badges from WB Gamification. To add any of them to a community you already run, open **BuddyNext > Home > Add-ons and themes** and click **Install free**.

> **Note:** BuddyNext free and BuddyNext Pro are released together. Update both at the same time and test them together. Some items need a newer version of a partner plugin; the version is named beside each one.

## Headline features

- **Listings in the bell.** An approved listing, a new review, an owner's reply and a claim result appear in the bell, with a switch for each kind. Needs WB Listora 2.2.0. See [WB Listora](../integrations/07-listora.md).
- **Requests you sent.** Your connections page lists every request that is still waiting, with a **Cancel request** action. See [Connections](../members/07-connections.md).
- **Not now.** Skip a member under People to follow and the choice is remembered on your account. See [Following](../members/06-following.md).

- **Run the community with an AI assistant.** An administrator's AI tools can read and change every setting, finish the setup, load the demo and do the everyday admin work. Only administrators can use them, and anything that removes or overwrites asks for a confirm. Refunds stay with a person.
- **Coupons for renewing plans (Pro).** A coupon can discount the first payment, a number of payments or every payment. The member sees what each payment costs before paying. See [Coupons and Tax](../pro/23-coupons-and-tax.md).

## Better for site owners

- **A shorter first hour.** The setup wizard starts with WPMediaVerse, Jetonomy and WB Gamification ticked, then offers the free BuddyX theme or keeps yours. Untick what you do not want. See [Admin Setup Wizard](../getting-started/03-admin-setup-wizard.md).
- **Add-ons and Free vs Pro.** The Add-ons page shows what is on your site and what you can add, with our themes and the Wbcom Assistant. The Free vs Pro page shows what each edition does for you.
- **One look for every settings screen.** Clear rows, larger fields and buttons, and a menu that fits a phone.
- **A private community covers more plugins.** Career Board, WB Listora and Jetonomy pages also ask visitors to log in. Needs a matching version of each plugin. See [Privacy and Data](../accounts-access/08-privacy-and-data.md).
- **Admin Approval covers every sign-up form.** An account made through Career Board's, Jetonomy's or WordPress's own form also waits for approval. See [Registration](../accounts-access/01-registration.md).
- **Selling while you approve.** A member who waits for approval can log in to buy and take a Learnomy course. The community stays closed to them until you approve. Needs Learnomy 2.5.0.
- **Jetonomy setup.** Activating Jetonomy on a BuddyNext site no longer opens a second setup wizard. See [Jetonomy](../integrations/03-jetonomy.md).
- **Search finds older content.** Forum topics, events, jobs and listings published before BuddyNext, or before you switched their plugin on, are now searchable. The update adds them in the background. See [Tools and Maintenance](../getting-started/08-tools-and-maintenance.md).
- **Checkout stays open.** A new member who has not finished the welcome steps can still pay, apply for a job or add a listing. See [Onboarding](../accounts-access/06-member-onboarding.md).
- **Coupons once per member (Pro).** Limit a coupon to one use per member. New coupons start with this on.
- **A demo that looks real.** Members, Spaces and albums have photos, and posts, polls, messages and join requests are spread over three months. It sends no email and no notification to your real members.
- **Auto-join is for administrators.** Only a site administrator can turn on auto-join for a Space or change who it adds. Spaces that already use it keep it.
- **Admin warnings** that describe the current setup stay until you dismiss them.

## Better for members

- **Drafts follow you.** A post started on the website continues in the app, and the reverse. See [Post Composer](../community/02-post-composer.md).
- **Media search** shows a preview with the title, description and member, finds photos and videos by tag, and has pages. Finding by tag needs WPMediaVerse 2.8.2. See [Search](../community/12-search.md).
- **Text after a "<"** is no longer lost in website messages, and "&" shows as typed.
- **Deleted messages** say "This message was deleted" instead of leaving an empty row.
- **Blocking** also covers listings, jobs, companies and resumes, and the question before you block says what will be hidden. See [Blocking and Muting](../members/08-blocking-and-muting.md).

- **Not in the way on a phone.** Courses, events, listings, jobs, media, blogs and forums have the same bottom bar as the community, and no button covers Save changes.
- **Same words everywhere.** "Listings" and "Save" replace "Businesses", "Bookmark" and "Favorite".

## Security and privacy

- An update to BuddyNext or BuddyNext Pro installs only when it carries our release signature.
- Photos, videos, audio and documents of a members-only post open only for people who may read the post. Files of existing posts are corrected in the background after the update.
- A space of a type added by another plugin keeps that type and its rules.
- An email confirmation link stops working once the account's address changes.
- With a private community, members who do not write blog posts are left out of WordPress's own user list, author pages, sitemap, link previews and RSS feeds.

## For developers

New filters include `buddynext_pending_member_page`, `buddynext_pending_member_request`, `buddynext_block_also_hides`, `buddynext_follow_suggestion_dismiss_days`, `buddynext_app_legal` and `buddynext_notification_product`. New routes: `POST /follow-suggestions/{user_id}/dismiss`, `DELETE /follow-suggestions/dismissed` and `POST /me/account/erasure-request`. See [Members and Social Hooks](../developer-guide/28-hooks-members-profiles-social.md) and [Social Graph REST](../developer-guide/18-rest-social-graph.md).

## After you update

- Run **Rebuild search index** once so that older articles are found by their title and summary. See [Tools and Maintenance](../getting-started/08-tools-and-maintenance.md).
- Photos and videos that were already shared with more people than your upload setting allows stay as they are. The rule applies to new posts.
