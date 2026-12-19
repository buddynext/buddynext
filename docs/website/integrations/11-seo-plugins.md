# SEO Plugins (Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, Slim SEO)

BuddyNext does not replace your SEO plugin. With Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework or Slim SEO active, the plugin prints every SEO tag on your community pages and you keep managing SEO there. With any other SEO plugin, or none, BuddyNext prints a small set of tags so every page still has a title, description and share card, and never prints a tag the other plugin already printed.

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

## With SmartCrawl

SmartCrawl prints every SEO tag on your community pages. On its own it describes the Members or Spaces page that a profile or space is served from: the title reads "Members", og:url is /members/, and the canonical link names the Members or Spaces page, which tells search engines to drop the profile or space. On a **public member profile** and a **public space** BuddyNext hands SmartCrawl the page's own values through SmartCrawl's own filters, the same values Yoast SEO and The SEO Framework get: the title (for example "Ada · Profile - Your Site"), og:title and twitter:title (the member or space name), and og:url (the page's own address). It switches SmartCrawl's canonical off for that page, through SmartCrawl's `wds_process_canonical` setting, and prints the page's own canonical link instead. Descriptions, images, the robots tag and the sitemap stay SmartCrawl's, and every other page keeps all of SmartCrawl's values.

A profile hidden from search engines, a private space and community search results keep SmartCrawl's values and their noindex, so each page still has exactly one canonical link.

## With another SEO plugin

An SEO plugin not listed above prints its own tags, and BuddyNext has no way to pass it a profile's or a space's values. BuddyNext checks the whole page head before it prints and leaves out every tag that plugin already printed: a page never has two canonical links, two descriptions or two Open Graph sets. Tags the plugin did not print (often the X card type or the Open Graph site name) still come from BuddyNext. BuddyNext never changes or removes the other plugin's tags, so on a profile or space page that plugin's canonical and title are its own, usually the Members or Spaces page. To have a profile point at itself, use one of the plugins listed above.

When a page must stay out of search engines (see below) and the other plugin printed no robots tag saying so, BuddyNext adds one.

## Pages kept out of search engines

Search engine indexing belongs to WordPress (**Settings > Reading**) and your SEO plugin. BuddyNext adds **noindex** to two kinds of page only, through WordPress or your SEO plugin, so the page has one robots tag:

- community search results, the same way WordPress keeps its own search results out of search engines
- a member's profile when the member turned off **Show my profile to search engines** in their privacy settings, or when a logged-out visitor cannot see it (**Who can see my profile** set to Followers, My connections or Only me), since the page then shows only "This profile is private"

Either page keeps exactly one canonical link, its own, whichever SEO plugin is active: if the plugin prints none on a noindex page (Slim SEO), BuddyNext adds it.

BuddyNext adds no sitemap of its own. The Activity, Members and Spaces pages are WordPress pages, so they are in your SEO plugin's sitemap or WordPress's.

Pages a logged-out visitor cannot open need no robots tag. Messages, notifications, settings and every page of a private community send a logged-out visitor to log in. A missing profile, space or post, a secret space, a restricted post and a page past the end of a list answer **404 Not Found**, with no canonical address and the title **Page not found**. A missing or hidden profile and a page past the end show BuddyNext's own page in the community layout, so a person has a way back.

## For developers

The `buddynext_seo_plugin_active` filter decides whether an SEO plugin prints the head. Return `true` to have BuddyNext print nothing (item values are still passed to the filters of the six supported plugins), or `false` to have BuddyNext print its own tags (still leaving out any tag already in the head).

The SEO Framework receives the values through `the_seo_framework_meta_render_data` and `the_seo_framework_pre_get_document_title`; Slim SEO through `slim_seo_meta_title`, `slim_seo_meta_description`, `slim_seo_canonical_url`, its `slim_seo_open_graph_*` filters and `slim_seo_robots_index`.

## Related

- [Privacy and Data](../accounts-access/08-privacy-and-data.md) - members' own privacy settings
- [Member Profiles](../members/01-member-profiles.md) - what a profile shows
