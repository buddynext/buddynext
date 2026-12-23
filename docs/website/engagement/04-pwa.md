# Install as a Progressive Web App

BuddyNext ships your community as an installable Progressive Web App (PWA). Members can add it to a phone or desktop home screen and launch it in a standalone, app-like window, complete with an offline shell so the app opens even with no connection.

## Why use it

Most communities lose people in the gap between visits. A bookmark is easy to forget; an app icon on the home screen is not. A PWA puts your community one tap away on the home screen, so members come back more often, without you building, submitting, or maintaining a native app in any store.

When members install the community, it opens in its own window without the browser address bar and toolbars, which feels like a dedicated app rather than a web page. The offline shell means tapping the icon always opens something instead of a connection error, which keeps the experience smooth on flaky mobile networks. For the owner, this is return-visit and retention value at no extra cost: it is built from the same site you already run.

## How it works (for members)

The PWA experience is driven by the browser. There is nothing for a member to download from an app store.

### Installing to a home screen

When a member visits the community in a supported browser (Chrome, Edge, Safari, and other modern browsers), the browser offers to install it. On a phone this is "Add to Home Screen"; on desktop Chrome or Edge it is an install icon in the address bar. After installing, the community gets its own home-screen or app-launcher icon.

### App-like navigation

Launched from the installed icon, the community opens in standalone mode: a full-window, app-style view in portrait orientation, without the usual browser chrome. Members move through the feed, spaces, profiles, and messages the same way they do on the web, but in a focused window that feels like a native app.

### The offline shell

The first time the app loads, it caches the home shell. If a member opens the app while offline, that shell still loads instead of a browser error page. Content that was loaded earlier may also be available from the cache. A cold launch with no connection shows the home shell; deeper pages that were never loaded need a connection to fetch.

## Setting it up (for owners)

The app experience is active by default on the front end and needs no admin action to turn on. The only admin control is an on/off switch, **Installable app (PWA)**, under **BuddyNext > Settings > Features**. There is no settings screen to configure the app itself: it works the moment your community is live, using sensible defaults drawn from your existing site.

| What it covers | What it does | Default |
|---|---|---|
| App name and details | The name, description, and colours members see when they install and launch the app. | Your community name and tagline. The theme colour follows your brand colour, and the splash background follows your default colour scheme (dark for Dark, light otherwise) |
| App icon | The home-screen icon members tap to open the community. | Your WordPress Site Icon, or a BuddyNext icon shipped with the plugin when none is set |
| Launch window | How the app opens once installed. | Its own full-screen window, in portrait |
| Offline shell | Whether the app opens to a cached home screen when there is no connection. | On |

The defaults are ready to go: the app name is your WordPress site title, and it launches in its own portrait window. The theme colour is not taken from your brand colour setting; a developer can change it with the `buddynext_pwa_manifest` filter. The icon is your WordPress Site Icon, at the two sizes phones and desktops ask for. Until you set one, a BuddyNext icon is used.

**Setting the app icon** is worth doing before you tell members to install the community, because it is the icon they will see on their home screen every day. Upload a square image of at least 512 x 512 pixels under Settings > General > Site Icon. There is no separate field to maintain. A custom app name or colour, or turning the offline behaviour off, is done by your developer from your site's code. Members who already installed the app may need to remove it and add it again to see a new icon.

## Good to know

- The install prompt and offline behaviour are evaluated by the browser, not by BuddyNext. Browsers require the site to be served over HTTPS (or localhost during development) before they offer to install. The PWA is intended for the front-end community surface and does not apply in the WordPress admin.
- The app icon is served at 192 and 512 pixels. The shipped BuddyNext icon is also marked "maskable", so it crops cleanly into the rounded or circular shapes different phones use; your Site Icon is not, so leave a little padding around your mark if you want it to look right on a phone that crops to a circle.
- Offline coverage is the home shell plus pages a member has already visited. A first-time, fully-offline visit to a deep page will not have cached content to show.
- The app only keeps copies of BuddyNext's own files (its styles, scripts and the offline page). Your theme's files, other plugins' files and uploads are left to the browser as if the app were not installed, so updating any of them shows up on the very next page view. After a BuddyNext update the new files are used straight away too; a saved copy is only used when there is no connection. Developers can add another plugin's directory with the `buddynext_pwa_asset_paths` filter.
- Installability depends on the member's browser and device. Some browsers show the prompt automatically; others require the member to choose "Install" or "Add to Home Screen" from a menu.

## Free vs Pro

The installable PWA, the standalone app-like window, and the offline shell are all part of the free plugin.

A native mobile app, a separate app built for the Apple App Store and Google Play with native push notifications and store distribution, is a distinct Pro deliverable. It is **in testing and not yet released** - there is no BuddyNext app in either store today, and no date is being announced. It is a different delivery vehicle from the PWA described here, not an upgrade of it. The PWA gives members an app-like, installable experience today without an app store; the native app is tracked separately for owners who need a true store presence. Do not switch on the strength of it.

## Related

- [Push Notifications](../pro/17-push-notifications.md) - the Pro web-push alerts an installed app can receive
- [Near-Real-Time Updates](03-realtime-updates.md) - how the community stays current without a refresh
- [Notifications](../messaging-notifications/02-notifications.md) - the in-app alerts the app surfaces
