# SEO Plugins (Yoast SEO, Rank Math, All in One SEO, SEOPress)

BuddyNext does not replace your SEO plugin. With Yoast SEO, Rank Math, All in One SEO or SEOPress active, the plugin prints every SEO tag on your community pages and you keep managing SEO there. Without one, BuddyNext prints a small set of tags so every page still has a title, description and share card.

## Why it matters

Profiles, spaces and posts are the links your members share most. Each one should show its own name, description and picture when it is shared or found in search, and point search engines at one address. Two plugins printing tags on the same page give search engines and social sites conflicting answers, so only one of them prints.

## With an SEO plugin

BuddyNext prints no title, description, canonical, social or robots tag of its own, and never overrides the plugin's settings.

- **Pages you can edit** (the Activity, Members and Spaces pages, and every other WordPress page) keep the values you set in your SEO plugin.
- **Pages your SEO plugin cannot know about** (a member profile, a space, a single community post, a hashtag page) are not WordPress posts, so BuddyNext passes their own values to the plugin and the plugin prints them:

| Page | Title | Description | Image |
|---|---|---|---|
| Profile | The member's name | "Name on Community" | The member's cover when logged-out visitors may see it, then their profile photo or Gravatar |
| Space | The space name | The space description (a private space says only that it is private) | The space cover, then its avatar |
| Post | The author and the start of the post | The post's own text | The post's attached media, then its link preview picture |
| Hashtag | The hashtag, such as #design | The community description | Your SEO plugin's default image |

Each of these pages also gets its own canonical address. A page without a picture of its own keeps your SEO plugin's default image. Sections of a community page, such as Explore or page 2 of the member directory, get their own canonical address and otherwise keep your SEO plugin's values.

## Without an SEO plugin

BuddyNext sets the browser title through WordPress, the canonical address through WordPress where the page has one, and prints a meta description, the Open Graph tags (type, address, site name, title, description, image) and the X card type. X reads the title, description and image from the Open Graph tags.

Any other SEO plugin counts as no SEO plugin. If it prints its own tags, use the developer filter below.

## Pages kept out of search engines

Search engine indexing belongs to WordPress (**Settings > Reading**) and your SEO plugin. BuddyNext adds **noindex** to two kinds of page only, through WordPress or your SEO plugin, so the page has one robots tag:

- community search results, the same way WordPress keeps its own search results out of search engines
- a member's profile when the member turned off **Show my profile to search engines** in their privacy settings

Pages a logged-out visitor cannot open need no robots tag. Messages, notifications, settings and every page of a private community send a logged-out visitor to log in. A missing profile, space or post, a secret space, a restricted post and a page past the end of a list answer **404 Not Found**, with no canonical address and the title **Page not found**.

## For developers

The `buddynext_seo_plugin_active` filter decides whether an SEO plugin prints the head. Return `true` to have BuddyNext print nothing (item values are still passed to the filters of the four supported plugins), or `false` to have BuddyNext print its own tags.

## Related

- [Privacy and Data](../accounts-access/08-privacy-and-data.md) - members' own privacy settings
- [Member Profiles](../members/01-member-profiles.md) - what a profile shows
