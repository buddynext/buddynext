# SEO Plugins (Yoast SEO and Rank Math)

BuddyNext gives every community page a title, description, share image, canonical link and search-engine hint. With no SEO plugin it prints these tags itself. With Yoast SEO or Rank Math active, it hands the same values to that plugin, so each page has one set of tags and you keep managing SEO in the plugin you already use.

## Why it matters

Profiles, spaces and posts are the links your members share most. Each one should show its own name, description and picture when it is shared or found in search, and point search engines at one address. Two plugins printing their own tags on the same page give search engines and social sites conflicting answers.

## What happens on each kind of page

| Page | Title | Description | Image |
|---|---|---|---|
| Profile | The member's name | "Name on Community" | The member's cover when logged-out visitors may see it, then their profile photo or Gravatar |
| Space | The space name | The space description (a private space says only that it is private) | The space cover, then its avatar |
| Post | The post | The post's own text | The post's attached media, then its link preview picture |
| Hashtag | The hashtag, such as #design | The community description | The site image |

When a page has no description or picture of its own, it falls back to the community description, and the picture to your SEO plugin's own default image, then the site image. With Rank Math, a profile whose picture is a Gravatar keeps it as the share image.

Each of these pages gets its own canonical link. With Rank Math active, profiles and spaces no longer point their canonical link at the Members or Spaces page, and single posts get one.

## Pages kept out of search engines

BuddyNext tells your SEO plugin **noindex** on every page it keeps out of search engines, so the page has one robots tag:

- pages your **Allow search engines to index** setting excludes (see [Privacy and Data](../accounts-access/08-privacy-and-data.md))
- a member's profile when the member has opted out of search engines
- private spaces and restricted posts
- a missing profile, space or post, and a page past the end of a list. These pages also have no canonical link, and their title and social title read **Page not found**.

## Setting it up

There is nothing to set up. BuddyNext detects Yoast SEO, Rank Math, All in One SEO, SEOPress and The SEO Framework and steps back from printing its own description and social tags. The title, description, image and canonical hand-off described above is built for Yoast SEO and Rank Math.

## For developers

The `buddynext_seo_plugin_active` filter decides whether BuddyNext treats the page head as owned by an SEO plugin. Return `true` for an SEO plugin BuddyNext does not detect, or `false` to have BuddyNext print its own tags.

## Related

- [Privacy and Data](../accounts-access/08-privacy-and-data.md) - the community-wide indexing setting
- [Member Profiles](../members/01-member-profiles.md) - what a profile shows
