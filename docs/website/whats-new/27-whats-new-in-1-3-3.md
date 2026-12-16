# What's New in 1.3.3

This release adds tax and billing to BuddyNext Pro, meeting settings for each space, and works with every major SEO plugin, SmartCrawl included. It also tightens who appears in member lists, search and the leaderboard.

> **Note:** BuddyNext free and BuddyNext Pro are released together. Update both at the same time and test them together.

## Headline features

- **Tax and invoices (Pro).** A **Tax and invoices** tab under Monetization holds your business details and tax rules. BuddyNext works out the tax once and every gateway charges that total. Rates can be set by country and state, a region can have several taxes (each on its own line), and prices can include tax. See [Coupons and Tax](../pro/23-coupons-and-tax.md).
- **Business buyers (Pro).** Checkout asks **Buying for a business?** for a company and tax number, and Settings > Membership has a **Billing details** section. An EU business in another EU country pays no VAT once the VAT number passes a format check and the EU's VIES service; if VIES is down the sale goes through and is recorded Not verified. You can mark a customer tax exempt.
- **Order page and Edit billing details (Pro).** Orders open to a page with the invoice, billing details, refund and **Edit billing details**, which re-issues the invoice as Revised and logs the change.
- **Tax report (Pro).** Subscriptions has a **Tax report** view by region and tax, with CSV export. The privacy exporter and eraser cover the saved billing details.
- **Meetings in spaces (Pro).** A space's **Settings > Integrations** has a Meetings section: the Meetings tab, the meeting style, who may schedule and whether members are emailed. See [ConnectPress Meetings](../integrations/12-connectpress-meetings.md).

## Better for site owners

- **SEO plugins.** All in One SEO and SEOPress receive each profile, space, post and hashtag page's title, description, image and canonical link, as Yoast SEO and Rank Math already did. With SmartCrawl a public profile or space has its own canonical, title, og:title and og:url. The Search engine indexing setting is gone: indexing is left to WordPress and your SEO plugin. See [SEO Plugins](../integrations/11-seo-plugins.md).
- **Plans and coupons (Pro).** The Plans screen has status views with counts, search and paging, and a coupon's Plan scope is a plan search with chips.
- **Onboarding invites, it does not trap.** The notifications step has **Skip for now**, and a page that opts out of the wizard shows a **Finish setting up your profile** card. Learnomy's pages and actions pass through. See [Member Onboarding](../accounts-access/06-member-onboarding.md).
- **Max spaces per member** counts only top-level spaces a member starts, so a member at the limit can still add sub-spaces. When a space is deleted, owners of sub-spaces that become top-level spaces get one notification.
- **Moderation Log** records Appeal approved and Appeal denied.

## Better for members

- **Member lists agree.** A member who turns off **Show me in the member directory**, or sets the profile to Only me, is also left out of search, suggestions, the online members widget and the leaderboard.
- **Blocking and muting.** A blocked member's profile becomes a **You blocked** page, and a muted member's Posts tab says so with an Unmute button.
- **Group messages** show each sender's name and avatar.
- **Space notices.** Where only the owner may post, the notice says so.
