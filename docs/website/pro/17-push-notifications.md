# Push Notifications

Push Notifications (Pro) delivers your community's notifications to a member's browser through Firebase Cloud Messaging, so a member sees a banner even when they are not on the site. This is **web push**, and it reaches desktop browsers and mobile browsers alike - including a member who has installed your community to their phone's home screen as an app (see the PWA page).

> **About the native mobile app:** Everything on this page works in the browser and needs no app. The BuddyNext mobile app registers its own push tokens with your site, and the same push switch and per-type preferences cover it. App tokens are delivered through Expo's push service, which needs no Firebase fields on this screen. The Firebase fields below are for browser push.

> **The mobile app is for people aged 16 or older.** The first time it opens, it asks the phone for an age range, or asks for a month and year of birth. Anyone younger cannot use the app. The rule is the same for every site, and there is no setting for it. The app does not send the date of birth to your site. Your website has no such limit, so younger members can keep using it in a browser.

![Community notifications that can be delivered as push banners](../images/notifications.webp)

![The Push admin tab where you connect Firebase and configure web and mobile push](../images/admin-push.webp)

## Why use it

Most members do not keep a community tab open. Without push, a new follow, a reply, or a space invite waits silently until the member happens to come back, which can be hours or days. By then the moment to respond has passed and engagement drops.

Push closes that gap. The instant a notification is created for a member, it can land as a banner on their phone or laptop, the same way a message from a mainstream social app would. That is the single most effective way to pull lapsed members back into the conversation and keep a community feeling active.

For the site owner this is a one-time setup: create a free Firebase project, paste a few values, and every existing notification type can reach members off-site. For the member it is opt-in and granular - they choose to allow browser push, then mute the notification types they do not care about.

> **Note:** Push needs a Firebase project and the member granting their browser permission. It is off until both are in place. If a member has not allowed notifications, nothing is sent to them - this is expected, not a fault.

## How it works (for members)

The member-facing controls live on the notification preferences page (Settings > Notifications). Push appears there as a "Browser push" panel.

### Opt in to browser push

1. Open your notification preferences page.
2. In the Browser push panel, select **Enable browser push**.
3. Your browser asks for permission to show notifications. Choose Allow.

That registers this browser or device. From then on, notifications created for you can arrive as banners even when the BuddyNext tab is closed.

If your browser blocks notifications, the panel tells you so and explains that you need to allow them in your browser settings before trying again. On a browser that does not support push at all, the panel says so and the enable button is not shown.

### Choose which notifications push

Below the enable control is a list of notification types with a toggle each - new follower, connection request, reaction on your post, comment, mention, space activity, moderation notices, and the rest. Turn a type off and that type stops pushing to your devices while still showing in your in-app notifications. Each toggle saves on its own the moment you change it. A push about a follow request or a connection request opens the recipient's own **Followers** or **Connections** tab, where the request is accepted or declined, not the sender's profile.

### Mute or turn off push on a device

To stop push on the current browser, use **Turn off on this device** in the panel. You can re-enable it later from the same place. Muting a single type uses the per-type toggles above.

> **Tip:** The per-type toggles are saved per member, so muting a type applies to every device you have enabled. They do not change your in-app notifications or your email preferences - those are separate.

## Setting it up (for owners)

Push settings live in the BuddyNext admin under **Messaging > Push**. The page opens with a short setup guide. Push also has its own switch in the Features catalogue, **Push notifications**, which is off by default. Turn it on first; once it is on, its Features row links here with **Open its settings**. A screen status line then tells you whether push is off, on but not yet configured, or on and configured.

### Requirements

- A Firebase project. Firebase Cloud Messaging is free, and one project will cover web push today and the native app when it is released.

### Firebase setup steps

1. Create or open a project at the Firebase console.
2. In Project Settings, General, copy the **Project ID**.
3. In Project Settings, Service accounts, generate a new private key and download the JSON file.
4. Paste the Project ID and the full JSON into the fields described below, then save.

Those two fields connect your site to Firebase. **To deliver push to your members, you also need the Web push fields** - that is the part that actually reaches a browser today. Copy the web app values from Firebase console, Project Settings, General, under "Your apps" (the web app config), and copy the VAPID key pair from Cloud Messaging, under Web Push certificates.

### Settings

| Setting | What it does | Default |
|---|---|---|
| Firebase project ID | Your Firebase project's ID, from Project Settings, General. | Empty |
| Service-account JSON | The contents of the private-key file you downloaded from Firebase. This is what lets your site authenticate with Firebase to send. A saved value is masked, so leave the mask untouched to keep existing credentials. | Empty |
| Web API key | Your web app's API key, copied from the Firebase web app config. Lets a member's browser register for push. | Empty |
| Messaging sender ID | Your web app's messaging sender ID, from the same Firebase web app config. | Empty |
| Web app ID | Your web app's app ID, from the same Firebase web app config. | Empty |
| VAPID key pair (public) | The public Web Push (VAPID) key pair from Firebase Cloud Messaging, under Web Push certificates. Required for browser push. | Empty |

> **Note:** The Web API key, sender ID, web app ID, and VAPID key are public values meant for the browser - they are not secrets. The service account JSON is a secret and is never sent to the browser. Leaving the four web fields blank disables browser push.

### The self-test

The Push page has a **Send test push** button. It sends a hello-world push to every device registered to your own admin account, which is the fastest way to confirm your credentials work.

The result message tells you what happened:

- Delivered to a number of devices - your setup is working; check the device for the banner.
- Sent, but you have no registered devices - credentials are fine, but you have not enabled web push on your own preferences page yet, so there is nowhere to deliver. Enable browser push for yourself first, then test again.
- Push is not configured - set the Firebase project ID and service-account JSON first.
- Push delivery is currently disabled - turn on the Push notifications capability on the Features tab first.

> **Tip:** The "delivered to N devices" count is the metric to watch during setup. It is the count from your last test send, not a long-term log. If it reports zero devices, enable browser push on your own preferences page and re-run the test.

![The Push Prefs tab where an admin manages their own devices](../images/admin-push-prefs.webp)

## Good to know

- The Push notifications switch also covers the members' own per-type push toggles; the older separate push-preferences switch was folded into it.
- Turning a notification type's **In-app** switch off clears only the bell. Email, push and digests for that type keep working, and a push still goes out for it.
- Push is layered on top of your existing notifications. It does not create new notification types - it delivers the ones you already have to off-site devices.
- Delivery respects each member's per-type push preferences. A member who muted a type will not get a push for it, even though it still appears in their in-app notifications.
- Registered devices that have gone stale (uninstalled, permission revoked) are pruned automatically when Firebase or Expo reports them as gone, so the device list stays clean over time.
- Web push requires the site to be served over HTTPS, because browsers only allow push on secure origins.
- If a member already enabled push in a browser, returning to the preferences page may show the panel in its idle state until they interact with it again. Re-enabling is harmless - it does not create a duplicate device.
- All push delivery is per member: each member only ever receives pushes for their own notifications, on their own registered devices.
- A push banner is written in the member's own site language, with the same sentence and link the bell shows. A notification from a partner plugin (for example Jetonomy) uses that plugin's own sentence and opens its own link.
- A partner plugin that can send its own push for the same event (for example Jetonomy Pro) asks BuddyNext first, through the `buddynext_push_reaches_user` filter. BuddyNext says yes only when Push is on for that member and they hold a device this site can really send to, so the member gets one push, not none and not two.

## Free vs Pro

Push Notifications are a Pro feature. The free plugin shows in-app notifications and can send notification emails, but it cannot deliver to a browser or mobile device when the member is off-site. Pro adds the delivery layer (Firebase for browsers, Expo for the mobile app), the web push enrollment panel, the per-type push toggles, and the admin self-test. There is no separate switch for the per-type toggles: they come with **Push notifications**. An admin also has a **Push prefs** tab next to Push, with the same per-type toggles for their own account.

For the related real-time transport that updates the notification bell and feed live while a member is on the site, see Real-time WebSocket.

## Related

- [Real-time WebSocket](18-realtime-websocket.md) - live updates while a member is on the site.
- [PWA](../engagement/04-pwa.md) - installing the community to a phone home screen.
- [Notification Preferences](../messaging-notifications/03-notification-preferences.md) - where members opt in and choose types.
