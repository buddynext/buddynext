# Admin Setup Wizard

The Setup Wizard is the first thing BuddyNext shows you after the plugin is active, and it is the fastest way to a working community. In a few minutes it walks you through the handful of decisions that turn a fresh install into a real place to invite people: which plugins and theme it runs on, what to call it, how people join, what profiles look like, how spaces are organized, and which pages members visit. Every choice comes with a sensible default, so you can click straight through and still end up with a complete, usable community - then fine-tune later if you want to.

![Step 3 of the Setup Wizard: community name and brand colour, with the progress bar](../images/setup-wizard-branding.webp)

## What it is

The wizard is a guided setup of eight built-in steps (BuddyNext Pro and add-ons can add their own) that opens automatically the first time BuddyNext is active. Until you finish it, a **Run the setup wizard** reminder shows on the Dashboard and on BuddyNext screens. Choose **Hide this message** to stop seeing it (it hides for you only; other admins still see it). You can also reach it directly at `wp-admin/admin.php?page=buddynext-setup`. It is built for the community owner, not for developers. Each step asks one plain-language question, shows a short hint, and tells you exactly where the setting lives afterward so you never feel locked in.

You stay in control of the pace:

- **Continue** saves the current step and moves on.
- **Back** returns to the previous step without saving the current one.
- **Skip this step** moves on without changing anything on that step.
- **Save & exit** saves the current step, as Continue does, and returns you to the dashboard with a confirmation. You can come back any time and pick up on the same step.

> **Note:** Nothing on this wizard is permanent. Every step names the admin section where you can change that setting later, and re-running the wizard never creates duplicate pages, categories, or profile groups.

## Why use it

A community has a lot of moving parts - registration rules, profile fields, notification defaults, core pages, companion plugins. The wizard collects all of them into one short flow with safe defaults, so you do not have to hunt through the admin menu before your first member signs up. Finishing it gives you a community that is ready to invite people into, not a blank shell you still have to wire together.

## Step by step

| Step | Screen | What you decide |
|------|--------|-----------------|
| 1 | **Addons** | Review the companion plugins that extend BuddyNext. On a new community three are already ticked: **MediaVerse** (messages, photos and files), **Jetonomy** (forums) and **WB Gamification** (points and badges). Untick any you do not want and tick any others you do; **Continue** installs and activates just the ticked ones. Already-active plugins need no action. |
| 2 | **Theme** | Install the free **BuddyX** theme from WordPress.org, or keep the theme you have. BuddyX is chosen for you only while the site still runs a default WordPress theme. If BuddyNext already works closely with your theme, this step says so. You can switch back any time under Appearance > Themes. |
| 3 | **Branding** | Your community name and a single brand color. The name appears in headers, emails, and the browser tab. The color drives primary buttons, links, and focus states. The swatch starts on the color your theme uses; leave it and nothing is stored, so your theme's accent stays in charge. |
| 4 | **Registration** | How new members get in (see the registration modes below) and whether to require email verification before a member can post or react. |
| 5 | **Profile Fields** | A review of the profile groups your community will start with - Headline, bio, location, website, and pronouns, plus extras such as Social Links, Work Experience, Education, and Skills. This step lists them so you know what members will fill in; you shape the actual fields later under People > Members directory > Profile Fields. (Interests are added automatically from your space categories.) |
| 6 | **Spaces** | Starter categories for organizing spaces. Comes pre-filled with General, Announcements, Help & Support, and Off-topic. Edit the comma-separated list or clear it to set categories up later. |
| 7 | **Pages** | Creates the core community pages - Community Feed, Members, and Spaces - with editable URL slugs. Pages that already exist are shown with a **Created** badge and are skipped, so nothing is duplicated. If your site is still showing the default blog as its front page, this step also offers a **Make the community feed my home page** switch, which is on by default (switch it off to keep your blog as the home page); it never appears, and never touches your front page, once you have already set one. |
| 8 | **Done** | Confirms your community is ready. If the community has no content yet, an **Add sample content** button seeds demo members, spaces, and posts so you can see the layout populated (removable later from Settings > Tools > Demo data). From here you can go to the dashboard to start inviting members, or open the front end to see what members will see. |

![Step 1 of the Setup Wizard: MediaVerse, Jetonomy and WB Gamification ticked](../images/setup-wizard-addons.webp)

![Step 2 of the Setup Wizard: install BuddyX or keep your theme](../images/setup-wizard-theme.webp)

### Registration modes (Step 4)

![Step 4 of the Setup Wizard: registration mode, email verification and private community](../images/setup-wizard-registration.webp)

This is your main lever for who can join. Pick one:

| Mode | Who gets in | Best for |
|------|-------------|----------|
| **Open registration** | Anyone can sign up directly. | Public communities. |
| **Invite only** | New members need an invite link. | Private circles. |
| **Admin approval** | Anyone can apply, and admins review each request. | Communities where curation matters. |

The same step has a **Require email verification** switch. With it on, members must confirm their email before they can post or react. Only turn this on if the site can actually send email - the wizard links to a real test send (Notifications > Email Templates) so you can confirm delivery first, because a site that cannot send mail would lock every new member out at signup with no way in.

Step 4 also has a separate **Private community** switch, distinct from the registration mode above: registration controls who can *join*, this controls who can *view*. Turned on, every BuddyNext page and its REST data require login, and logged-out visitors are sent to the login page - only login, register, and password-reset stay public. It defaults off (public), and lives afterward under **People > Privacy & Data**.

> **Note:** The wizard starts on whichever mode matches WordPress's own "Anyone can register" setting (Open when it is on). If you choose Invite only or Admin approval and want to be sure walk-in signups are fully closed, also turn off WordPress core registration under **Settings - General** in wp-admin.

![Step 5 of the Setup Wizard: the profile field groups your community starts with](../images/setup-wizard-profile-fields.webp)

### What finishing does

Reaching Step 8 and choosing **Finish setup** / **Go to dashboard** marks the wizard complete and applies everything you chose: your branding and registration options are saved, the starter profile groups are created, your space categories are added, and the core pages are published with the links you set, ready to use straight away.

## Re-running the wizard and where settings live afterward

You can re-open the wizard at any time at `wp-admin/admin.php?page=buddynext-setup` (the page stays available even after you finish, though it is hidden from the menu once setup is complete). It is safe to re-run: existing pages, categories, and profile groups are detected and left untouched rather than duplicated.

After setup, every choice has a permanent home in the admin:

| What you set in the wizard | Where to change it later |
|----------------------------|--------------------------|
| Community name | Settings > General |
| Brand color | Settings > Appearance |
| Registration mode and email verification | People > Registration & Login |
| Private community switch | People > Privacy & Data |
| Profile field groups | People > Members directory > Profile Fields |
| Space categories | Spaces > Directory, Categories sub-tab |
| Page slugs | Settings > Pages & URLs (renaming a slug later redirects the old address; see [Rename Members and Spaces](../recipes/08-rename-members-and-spaces.md)) |
| Companion plugins | Connect > Add-ons, and the WordPress Plugins screen |
| Theme | Appearance > Themes (the WordPress screen) |

For the full map of the admin and where each of those sections lives, see the Admin Overview.

## Related

- [Installation](02-installation.md) - getting BuddyNext active before the wizard runs.
- [Admin Overview](04-admin-overview.md) - the full map of where each setting lives afterward.
- [Appearance and Branding](07-appearance-and-branding.md) - refine the name and brand color the wizard set.
- [Integrations Overview](../integrations/01-overview.md) - configure the companion plugins the Addons step offers.
