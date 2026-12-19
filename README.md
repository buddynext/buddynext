<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/brand/buddynext-logo-dark.png">
    <img src=".github/brand/buddynext-logo.png" width="440" alt="BuddyNext - Community engine for WordPress">
  </picture>
</p>

<h1 align="center">BuddyNext</h1>

<p align="center"><strong>The community engine for WordPress, and the hub of the <a href="https://wbcomdesigns.com/downloads/wbcom-collection/">Wbcom Collection</a>.</strong><br>
Activity feed, Spaces, profiles, messaging and moderation, on your own site, with your own members and data.</p>

<p align="center">
  <a href="https://github.com/buddynext/buddynext/releases/latest"><img src="https://img.shields.io/github/v/release/buddynext/buddynext?label=release&color=2563eb" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.9%2B-21759b" alt="WordPress 6.9+">
  <img src="https://img.shields.io/badge/PHP-8.1%2B-777bb4" alt="PHP 8.1+">
  <img src="https://img.shields.io/badge/license-GPLv2%2B-4c9a2a" alt="License GPLv2+">
</p>

<p align="center">
  <a href="https://wbcomdesigns.com/downloads/buddynext/">Download</a> ·
  <a href="https://buddynext.com/">Website</a> ·
  <a href="https://docs.wbcomdesigns.com/products/buddynext/">Docs</a> ·
  <a href="https://buddynext.com/free-vs-pro/">Free vs Pro</a> ·
  <a href="https://wbcomdesigns.com/downloads/wbcom-collection/">Wbcom Collection</a>
</p>

---

BuddyNext turns a WordPress site into an online community: a social feed, Spaces for groups and teams, member profiles and a directory, messaging, notifications and moderation. It is a self-hosted alternative to Skool, Circle, Mighty Networks and BuddyBoss, where you own the members, the data and the domain.

BuddyNext is free. [BuddyNext Pro](https://wbcomdesigns.com/downloads/buddynext-pro/) adds paid memberships, email campaigns, analytics, AI and real-time delivery. Other plugins in the Wbcom Collection plug into it: forums, courses, job boards, directories, events and bookings show up in the same feed, profile, search and notification bell.

## The BuddyNext approach

- **One engine, many plugins.** BuddyNext owns the member, the feed, the profile, search and notifications. Forums, courses, jobs and events from the Collection plug into those surfaces instead of each building its own.
- **Interactive without page reloads.** The front end is built on the WordPress Interactivity API: posting, reacting, following, joining a Space and paging the feed happen in place, and pages still render on the server for SEO and page caches.
- **One API for web, app and automation.** The web UI, the mobile app and your integrations use the same REST API (`buddynext/v1`), outbound webhooks, and signed incoming requests from Make, Zapier or n8n.
- **Ready for AI agents.** Community actions are registered with the WordPress Abilities API, so an AI agent or automation can post, moderate and manage Spaces under the same permissions as a person.
- **The owner decides what shows.** Every feature has a switch. A feature that is off leaves no menu, button or empty tab behind, for members or in wp-admin.
- **Built for large communities.** Lists are paged and indexed, counts are real counts, and heavy work runs in the background, so it stays fast at 100k members.
- **Fits your site.** It works in any theme and on multisite, lets a theme override any template, follows the site's colours with light and dark mode, and ships in ten languages.

## What you can build

A member community or club, an alumni or customer network, a creator's fan community, a WordPress intranet with a Space per team, a support community, or a paid membership with gated Spaces. Add a plugin from the Collection when you also need forums, courses, a job board, a directory, events or bookings.

## Feature catalog

Free is complete on its own. Pro adds what most sites pay for. Open a section to see the detail.

<details open>
<summary><strong>Activity feed</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| Posts with text, links, images, video and polls, with link previews and emoji | ✓ | ✓ |
| Who can see each post, content warnings, drafts kept in the composer | ✓ | ✓ |
| Reactions, comments and replies, @mentions, hashtags you can follow | ✓ | ✓ |
| Bookmarks, reshares, pinned posts and pinned comments | ✓ | ✓ |
| Scheduled posts and time-limited announcements | ✓ | ✓ |
| Long-form articles written from the feed | ✓ | ✓ |
| Custom reaction emoji | | ✓ |
| AI-ranked feed and AI writing assistant | | ✓ |
| Live updates over websockets, browser and app push notifications | | ✓ |

</details>

<details>
<summary><strong>Spaces (groups, teams, cohorts)</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| Public, private and secret Spaces, with categories and sub-spaces | ✓ | ✓ |
| Roles, ownership transfer, join requests, bans from one Space | ✓ | ✓ |
| Shareable invite links, auto-join for new and existing members | ✓ | ✓ |
| Space photo albums, files in folders, search inside a Space | ✓ | ✓ |
| Per-Space notification settings, archive and restore | ✓ | ✓ |
| Paid and gated Spaces through membership plans | | ✓ |
| Space health analytics for owners | | ✓ |

</details>

<details>
<summary><strong>Members and profiles</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| Profiles with custom fields, avatar, cover photo and headline | ✓ | ✓ |
| Member directory, member types, online status, private profiles | ✓ | ✓ |
| Follow, connect, mute, block and restrict | ✓ | ✓ |
| Messaging, when [MediaVerse](https://wbcomdesigns.com/downloads/mediaverse/) is active (pin conversations to the top) | ✓ | ✓ |
| In-app notifications with per-type preferences, a notification bell in any theme | ✓ | ✓ |
| Onboarding wizard for new members | ✓ | ✓ |
| Member labels, profile views | | ✓ |

</details>

<details>
<summary><strong>Sign-up, accounts and access</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| Own sign-up and login pages, email verification, password strength rules | ✓ | ✓ |
| Social login with Google, Facebook, GitHub, Discord or Apple | ✓ | ✓ |
| Two-factor authentication, approval before joining, blocked email domains | ✓ | ✓ |
| Invitations, installable web app (PWA), mobile app sign-in | ✓ | ✓ |
| Sign-in link by email, no password | | ✓ |
| Membership plans, Stripe and PayPal, tax, invoices, content protection | | ✓ |

</details>

<details>
<summary><strong>Moderation and safety</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| Reports, a review queue in wp-admin and on the front end | ✓ | ✓ |
| Warnings, suspensions, shadow bans and appeals | ✓ | ✓ |
| Banned words, rate limits, a moderation log | ✓ | ✓ |
| Automatic moderation rules, bulk moderation | | ✓ |
| AI moderation of posts, comments, edits and messages | | ✓ |

</details>

<details>
<summary><strong>Running the community</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| One admin menu, a front-end community admin, a setup wizard | ✓ | ✓ |
| Feature switches, page slugs, design without CSS, template overrides | ✓ | ✓ |
| Editable emails, community numbers, Site Health checks | ✓ | ✓ |
| Member and moderation-log exports, a cookie notice | ✓ | ✓ |
| Plugin isolation on community pages, SEO plugin support | ✓ | ✓ |
| Broadcast email and drip sequences | | ✓ |
| Analytics: cohorts, funnels, top content | | ✓ |
| White label | | ✓ |

</details>

<details>
<summary><strong>Developers and integration</strong></summary>

| Feature | Free | Pro |
|---|:---:|:---:|
| REST API, outbound webhooks, signed incoming requests | ✓ | ✓ |
| Abilities API for AI agents and automations | ✓ | ✓ |
| 19 blocks and 8 shortcodes, WP-CLI commands | ✓ | ✓ |
| Hooks and filters on every flow, partner add-on API, multisite | ✓ | ✓ |
| Integrations with Learnomy, Listora, WP Career Board, Eventonomy and ConnectPress | | ✓ |

</details>

The full list, checked against the code, is in [CAPABILITIES.md](CAPABILITIES.md).

## AI and the Abilities API

BuddyNext registers its community actions with the [WordPress Abilities API](https://docs.wbcomdesigns.com/products/buddynext/developer-guide/24b-abilities-api/), so AI agents and automation tools can use them. Every ability runs the same permission checks as the web UI.

- **Free, 58 abilities:** feed (create, schedule, comment, react, bookmark, announce), members (profile, follow, connect, block, mute, search), Spaces (join, invite, roles, bans, join requests), moderation (reports, suspensions, appeals), notifications, hashtags, search and onboarding.
- **Pro, 19 more:** memberships and subscriptions, broadcasts and drip sequences, analytics, member labels and moderation rules.

List them on your site at `/wp-json/wp-abilities/v1/abilities`.

BuddyNext Pro also adds AI features that run on your own AI provider key. Each is a separate switch:

- **Writing assistant** in the post composer, and **suggested replies** on comments.
- **Semantic search** that matches meaning, not only keywords.
- **AI-ranked feed** that puts the posts each member is likely to care about first.
- **AI moderation** that reviews posts, comments, edits and messages before they reach the queue.

## Part of the Wbcom Collection

The [Wbcom Collection](https://wbcomdesigns.com/downloads/wbcom-collection/) is a family of self-hosted WordPress plugins and themes from one team, with one design language, one account and one set of docs. BuddyNext is the hub: each plugin works on its own, and when it runs next to BuddyNext its content appears on the member profile, in the feed, in search and in the bell. When a partner plugin is not installed, that part of BuddyNext stays hidden.

### Start free

| Free piece | What it gives you | Get it |
|---|---|---|
| BuddyNext | The community engine | [Download](https://wbcomdesigns.com/downloads/buddynext/) |
| BuddyX theme | A free community theme with light and dark mode | [WordPress.org](https://wordpress.org/themes/buddyx/) |
| Wbcom Demo Installer | A working demo in minutes, removed cleanly | [Download](https://wbcomdesigns.com/downloads/wbcom-demo-installer/) |
| Wbcom Essential | Blocks and widgets that match the theme | [Download](https://wbcomdesigns.com/downloads/wbcom-essential/) |
| WB Gamification | Points, badges and levels | [Download](https://wbcomdesigns.com/downloads/wordpress-gamification-plugin/) |

### The family

Rows marked Pro also need [BuddyNext Pro](https://wbcomdesigns.com/downloads/buddynext-pro/) active.

| Use | Product | What it is | Inside BuddyNext |
|---|---|---|---|
| Community | [Jetonomy](https://wbcomdesigns.com/downloads/jetonomy/) | Forums and Q&A with accepted answers | A forum per Space, discussion cards in the feed, a profile tab. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/03-jetonomy/) |
| Community | [MediaVerse](https://wbcomdesigns.com/downloads/mediaverse/) | Photo, video and audio sharing, messaging | Media in posts, messaging in the BuddyNext inbox. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/02-wpmediaverse/) |
| Community | [WB Gamification](https://wbcomdesigns.com/downloads/wordpress-gamification-plugin/) (free) | Points, badges and levels | Achievements tab, badges in the feed, a leaderboard. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/04-gamification-addon/) |
| Courses | [Learnomy](https://wbcomdesigns.com/downloads/learnomy/) | Courses, quizzes and certificates | Pro. Completions and certificates in the feed, a Portfolio tab. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/08-learnomy/) |
| Courses | [MediaShield](https://wbcomdesigns.com/downloads/mediashield/) | Protected video for members and students | |
| Directory | [Listora](https://wbcomdesigns.com/downloads/listora/) | Business directories with claims and reviews | Pro. Listings and reviews in the feed and search, a profile panel. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/07-listora/) |
| Jobs | [WP Career Board](https://wbcomdesigns.com/downloads/wp-career-board/) | Job boards for employers and candidates | Pro. Jobs and resumes in the feed and search, on the profile. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/05-career-board/) |
| Events | [Eventonomy](https://wbcomdesigns.com/downloads/eventonomy/) | Events, RSVPs and tickets | Pro. Event cards in the feed and Spaces, an Events tab. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/10-eventonomy/) |
| Bookings | [ConnectPress](https://wbcomdesigns.com/downloads/connectpress/) | Appointments with Zoom, Meet and Teams | Pro. Meetings in each Space, a Calendar tab. [Guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/12-connectpress-meetings/) |
| Client work | [Kanbanomy](https://wbcomdesigns.com/downloads/kanbanomy/) | Client boards, portals and approvals | |
| Marketplace | [WP Sell Services](https://wbcomdesigns.com/downloads/wp-sell-services/) | A marketplace for services | |
| Ads | [WB Ad Manager](https://wbcomdesigns.com/downloads/wb-ad-manager/) | Sell ad space and run campaigns | |
| Feedback | [Product Roadmap](https://wbcomdesigns.com/downloads/product-roadmap/) | A public roadmap with voting | |
| Themes | [Reign](https://wbcomdesigns.com/downloads/reign-buddypress-theme/) and [BuddyX Pro](https://wbcomdesigns.com/downloads/buddyx-pro-theme/) | Community themes with light and dark mode | [Choosing a theme](https://docs.wbcomdesigns.com/products/buddynext/getting-started/02a-choosing-a-theme/) |

Also supported: [Member Blog](https://wbcomdesigns.com/downloads/buddypress-member-blog/) adds an Articles tab ([guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/09-member-blog/)), and Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework and Slim SEO get each community page's own values ([guide](https://docs.wbcomdesigns.com/products/buddynext/integrations/11-seo-plugins/)). Switching from BuddyPress, BuddyBoss, PeepSo, FluentCommunity or Ultimate Member? [BuddyNext Importer](https://github.com/buddynext/buddynext-importer) moves members, groups and activity across.

## Get it

BuddyNext and the rest of the Collection are published by Wbcom Designs, not on WordPress.org.

- Download: [wbcomdesigns.com/downloads/buddynext](https://wbcomdesigns.com/downloads/buddynext/), or the latest `buddynext-<version>.zip` on [GitHub releases](https://github.com/buddynext/buddynext/releases/latest)
- Pro: [wbcomdesigns.com/downloads/buddynext-pro](https://wbcomdesigns.com/downloads/buddynext-pro/)
- Product site: [buddynext.com](https://buddynext.com/)

## Requirements

- WordPress 6.9 or newer (tested up to 7.2)
- PHP 8.1 or newer (CI runs 8.1 to 8.5)
- MySQL 5.7.8 or newer, or MariaDB 10.2.7 or newer
- A PHP `memory_limit` of at least 512 MB is recommended with Pro and the companion plugins active

## Installation

1. Download the zip.
2. In wp-admin go to **Plugins > Add New > Upload Plugin**, upload the zip and activate.
3. The setup wizard opens. It sets the community name, registration, profile and Space defaults, and creates the community pages.
4. Optional: add BuddyNext Pro and the Collection plugins you need.

## Documentation

- [BuddyNext docs](https://docs.wbcomdesigns.com/products/buddynext/)
- [Developer API overview](https://buddynext.com/developers/api/)
- [Release notes](https://wbcomdesigns.com/release-notes/buddynext/)
- [Free vs Pro](https://buddynext.com/free-vs-pro/)

## For developers

| | |
|---|---|
| Plugin file | `buddynext.php` |
| PHP namespace | `BuddyNext\` (PSR-4, `includes/`) |
| Text domain | `buddynext` |
| Hook prefix | `buddynext_` |
| REST namespace | `buddynext/v1` |
| Blocks | `buddynext/*`, sources in `blocks/` |

- **REST API.** Cookie authentication with the `X-WP-Nonce` header. Route groups include `/me`, `/users`, `/spaces`, `/posts`, `/feed`, `/comments`, `/reactions`, `/hashtags`, `/reports`, `/appeals`, `/auth`, `/account`, `/search`, `/webhooks` and `/member-types`. List the live surface at `/wp-json/buddynext/v1`. See the [REST contract](https://docs.wbcomdesigns.com/products/buddynext/developer-guide/14-rest-contract/).
- **Hooks.** Every flow has actions and filters. See the [hooks overview](https://docs.wbcomdesigns.com/products/buddynext/developer-guide/25-hooks-overview/).
- **Template overrides.** Copy a file from `templates/` to `your-theme/buddynext/`.
- **WP-CLI.** `wp buddynext demo`, `auto-join-apply`, `handles`, `bridge-status` and the repair commands. See the [WP-CLI reference](https://docs.wbcomdesigns.com/products/buddynext/developer-guide/38-wp-cli/).
- **Development setup.** No build step. See [CONTRIBUTING.md](CONTRIBUTING.md) for `composer install`, linting, tests and the branch workflow.

## Support

Open a ticket at [wbcomdesigns.com/support](https://wbcomdesigns.com/support/). Report bugs and feature requests on [GitHub issues](https://github.com/buddynext/buddynext/issues). To report a vulnerability, see [SECURITY.md](SECURITY.md).

## License

GPLv2 or later. See [LICENSE](LICENSE).
