# White-label branding

White-label branding replaces BuddyNext's identity with your own across the WordPress admin - a brand name and a logo in place of "BuddyNext." Your team (or your client, if you run an agency) sees their own name in the menu and their own logo in the admin header and in every BuddyNext email, not the name of a plugin they have never heard of.

![The White-label settings where you set the brand name and logo](../images/admin-white-label.webp)

> **Changed in 1.0.7:** White-label is now backend-only - a brand name and a logo. Brand color, fonts, custom CSS, and per-space branding overrides have been removed; the community front end always follows your active theme. See Per-space branding for what changed there.

## Why use it

For an agency building communities for clients, white-labeling is the difference between handing over "a BuddyNext site" and handing over "your client's own platform." The client logs into wp-admin and sees their brand name in the menu and on the plugin row, and their own logo in the admin header - not BuddyNext's. The product becomes invisible in the parts of the site only an admin sees.

The same logic applies to any business running a community as part of its own product internally. Whoever manages the site day to day works inside an admin that carries their own name, and the automated emails BuddyNext sends carry their logo instead of BuddyNext's.

## How it works (for members)

White-labeling has no effect on the community front end at all. Members see the site exactly as your active theme presents it - no admin-only branding leaks through to them. Branding is configured by the site owner and applies only inside wp-admin and in outgoing emails.

## Setting it up (for owners)

The White-label settings live in the BuddyNext admin under **Settings > White-label**, in a single **Brand identity** section. White-label also has its own switch in the Features catalogue, **White-label branding**, which is on by default; turn it off and the BuddyNext name and logo return everywhere. Set your values and save.

| Setting | What it does | Default |
|---|---|---|
| Brand name | The name shown in place of "BuddyNext" in wp-admin - the top-level menu item, the plugin row on the Plugins screen, dashboard widget titles, and admin page titles. Maximum 60 characters. Leave it blank to keep the BuddyNext name. | Empty (shows "BuddyNext") |
| Logo | Pick an image with **Select logo**, or paste an image URL directly (it must be a valid absolute URL). Shown in the BuddyNext admin header and used as the logo in every BuddyNext email. Leave it blank to fall back to the Settings > Appearance logo. | Empty |

The logo field uses the standard WordPress media picker, so you can select, preview, and remove a logo the same way you would anywhere else in wp-admin.

## Good to know

- **The BuddyNext admin header follows your brand.** With a brand name or logo set, it shows yours and no BuddyNext name or version number.
- **The admin name swap needs a brand name.** The "BuddyNext" name in wp-admin is replaced only when you set the Brand name field. If you set a logo but leave the name blank, the menu, plugin row and page titles still read "BuddyNext" (the logo still applies in the admin header and in emails).
- **Emails keep your site name.** Outgoing community emails are built around your WordPress site name. The white-label logo, when set, replaces the default logo in the email header; the brand name is not inserted into email text. Without a logo, emails fall back to your Settings > Appearance logo.
- **The front end is never touched.** No brand name, no logo, and no color change from this screen ever reaches the community front end - it always follows your active theme.

## Free vs Pro

White-label branding is a Pro feature in its entirety - free BuddyNext always runs its admin under the BuddyNext name.

| | Free | Pro |
|---|---|---|
| Admin brand name and logo | No | Yes |
| Branded email header | No | Yes |

## Related

- [Per-space Branding](21-space-branding.md) - what changed for per-space overrides in 1.0.7.
- [Appearance and Branding](../getting-started/07-appearance-and-branding.md) - the front-end branding the theme controls.
- [White-label Your Community](../recipes/07-white-label-your-community.md) - the agency setup recipe.
