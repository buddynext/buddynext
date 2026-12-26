# Installing BuddyNext

This page walks you through installing the free BuddyNext plugin, adding BuddyNext Pro, and choosing the optional companion plugins that extend specific features. The whole process takes a few minutes and ends at the setup wizard.

![Platform - Features admin tab showing the feature on/off toggles and integration bridges available after installation](../images/admin-features.webp)

![The Settings → Pages & URLs tab mapping BuddyNext screens to pages](../images/admin-pages.webp)

## Why this matters

A clean install is what makes BuddyNext work the moment you switch it on. Activating the plugin creates your community pages with readable links, so members can reach the feed, spaces, directory, and messages straight away. Getting the order right - free plugin first, then Pro, then any companions you need - means every feature lights up correctly the first time, and you avoid broken links or missing tabs.

## Requirements

| Requirement | Minimum |
|-------------|---------|
| WordPress | 6.9 or newer |
| PHP | 8.1 or newer |
| PHP memory_limit | 512 MB recommended (128 MB can be exhausted with the full family active) |
| Database | MySQL 5.7+ or MariaDB 10.3+ (standard WordPress) |
| Permalinks | Pretty permalinks enabled (any setting other than Plain) |
| MediaVerse | Optional. Free plugin that runs messages, photos and files. The setup wizard offers it |

> **Note:** BuddyNext uses pretty-permalink URLs for its community pages and cannot run on Plain links (`?p=123`). If your site is set to Plain, BuddyNext shows a notice across wp-admin with a **Use Post name permalinks** button that switches it in one click, plus a link to Settings > Permalinks if you prefer another structure. The Setup Checklist lists the same step.

> **Memory:** With BuddyNext, its Pro layer and the media/integration plugins all active, PHP's 128 MB default can run out mid-request. Set `memory_limit` to at least 512 MB in `php.ini` or `wp-config.php` (`define( 'WP_MEMORY_LIMIT', '512M' );`). **Tools > Site Health** shows a recommendation when your limit is below this.

## Steps: install the free plugin

1. In wp-admin, go to **Plugins > Add New** and upload the BuddyNext zip, or install it from your download.
2. Click **Activate**. The setup wizard opens.
3. The first step has **MediaVerse**, **Jetonomy** and **WB Gamification** ticked. Click **Continue** to install and activate them, or untick any you do not want. The next step offers the free **BuddyX** theme, or keeps your own. See [Admin Setup Wizard](03-admin-setup-wizard.md).
4. On activation, BuddyNext sets everything up for you automatically:
   - Prepares the storage it needs for the feed, spaces, members, messaging, notifications, and moderation.
   - Creates the community pages (Activity, Members, Spaces, Notifications and Login, plus Messages when MediaVerse is active) with clean, readable links. Profiles, search and onboarding live under these addresses and need no page of their own.
   - Makes sure every community link works immediately.
5. The free plugin activates itself, so it is fully working the moment it is active. There is no key to enter for the free version.

> **Tip:** If a community link ever shows a "not found" page right after install, go to **Settings > Permalinks** and click **Save Changes** once. That refreshes the links and clears the issue.

## Steps: install BuddyNext Pro

Pro is a separate plugin that you install on top of the free one. It is not in the Add-ons list.

1. Buy a BuddyNext Pro license from wbcomdesigns.com. You will receive a license key and a download.
2. Make sure the free BuddyNext plugin is active.
3. In wp-admin, go to **Plugins > Add New > Upload Plugin**, choose the BuddyNext Pro zip, and click **Install Now**.
4. Click **Activate**.
5. Go to **BuddyNext > Settings > License**, paste your Pro license key, and activate it. The License tab appears only once Pro is active.

Licence checks and update checks go to `updates.wbcomdesigns.com` and fall back to `wbcomdesigns.com` on their own if that address cannot be reached. If your firewall limits outgoing requests, allow both addresses.

Before an update of BuddyNext or BuddyNext Pro installs, BuddyNext checks that the package carries Wbcom's release signature. From version 1.3.5, an update that is changed or carries no valid signature is refused and your site stays on its current version. If you see "Update stopped: the package signature could not be verified", try again later, and contact support if it continues. There is nothing for you to set up.

> **Note:** The license key gates **updates only**. It never unlocks or locks features. Pro is fully functional after activation, and the key simply lets your site receive Pro updates. Keep it active so you get security and feature updates.

## Optional companion plugins

These companion plugins extend specific BuddyNext features. They are all optional - install only the ones whose features you want. If your community was set up before the wizard offered them, open **Add-ons and themes** on **BuddyNext > Home**: it is the same one-click list. Each installs with the **Install free** button under **BuddyNext > Connect > Add-ons** (the same catalog the setup wizard's Addons step offers). A plugin that is already installed shows **Activate** instead.

| Companion | What it adds | Required for |
|-----------|--------------|--------------|
| **MediaVerse** | Direct messaging engine and photo/file uploads | Messages, photos and files. The rest of the community runs without it |
| **Jetonomy** | Discussions and forums | The optional Forum tab inside spaces |
| **WB Gamification** | Points, badges, and levels | Member rewards and reputation |
| **WP Career Board** | A jobs and applications board | Posting and applying to jobs in your community |
| **Learnomy** | Courses, lessons, and quizzes (a full LMS) | Completed courses and certificates shown on member profiles |
| **WB Listora** | Directory listings members can publish | Member listings surfaced in the feed and on profiles |
| **Eventonomy** | Events, RSVPs, and calendars | Events as feed cards and attended events on member profiles |
| **WB Member Blog** | Front-end post publishing without wp-admin | The Articles tab on member profiles and article cards in the feed |

> **Note:** WP Career Board, WB Listora, Learnomy and Eventonomy work on their own as plugins, but their community surfacing (feed cards, profile tabs, search) comes from bridges that ship in BuddyNext Pro. MediaVerse, Jetonomy, WB Gamification and WB Member Blog surface with BuddyNext Free.

> **Tip:** MediaVerse is the one most communities add first, because it powers both private messaging and photo posts. Its free version is enough to get started. BuddyNext Pro does not bundle MediaVerse; it is a separate plugin with its own editions.

## Language

BuddyNext and BuddyNext Pro are fully translated into ten languages: German, Spanish, French, Italian, Japanese, Korean, Dutch, Brazilian Portuguese, Russian and Simplified Chinese. Set your language under **Settings > General > Site Language** (or a member's own language on their WordPress profile) and the screens, emails and notices follow it, the same word for the same thing throughout. For any other language, add a translation with a plugin such as Loco Translate.

![The Site Language setting on the WordPress Settings > General screen](../images/admin-site-language.webp)

## Good to know

- **Order matters.** Install and activate the free plugin first, then Pro, then any companions. Pro requires the free plugin to be active.
- **No build step.** BuddyNext and Pro ship with everything they need. You never have to run a build command or install developer dependencies.
- **Companions are independent.** Removing a companion only disables the feature it powered (for example, deactivating MediaVerse hides the Messages tab). The rest of BuddyNext keeps working.
- **Updates.** Free updates arrive like any WordPress plugin. Pro updates require an active license key entered under Settings > License.

## What's next

Not sure which theme to use with BuddyNext - BuddyX, BuddyX Pro, or Reign? BuddyNext works with any theme, so this is a quick, no-wrong-answer decision: see [Choosing Your Theme](02a-choosing-a-theme.md).

After activation, the **Setup Wizard** runs on first visit and walks you through naming your community, choosing default pages, and configuring member registration and onboarding. Reopen it any time at `wp-admin/admin.php?page=buddynext-setup` to revisit those choices. If you leave it unfinished, a **Run the setup wizard** reminder shows on the Dashboard and on BuddyNext screens until you finish it or choose **Hide this message**.

