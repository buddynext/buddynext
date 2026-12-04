# Login

Login is how returning members sign back in to your community. Like the sign-up form, BuddyNext gives you a branded login form that lives on your own site instead of the plain WordPress login screen. Members sign in with the same look and feel as the rest of your community and land straight back where they belong, not in a WordPress dashboard.

![BuddyNext branded member login form with Remember me and Forgot password](../images/login.webp)

![Members - Registration & Login admin tab where the site owner configures the login panel and registration mode](../images/admin-registration.webp)

## Why use it

- **On-brand sign-in.** The login form picks up your community's colors, fonts, and spacing automatically, and on BuddyNext Pro it carries your white-label branding. It can sit beside the same welcome panel as the sign-up form.
- **Lands members in the community.** After signing in, members go to the activity feed by default, or to a destination you set - never to a WordPress dashboard. Signing out sends them back to your branded login page, not the plain WordPress login screen, so they can sign back in without ever seeing the WordPress admin.
- **Everything in one place.** Remember-me, the forgot-password link, and any social sign-in buttons all live on the one form, so members never hunt for an option.
- **Secure by default.** Sign-in runs through WordPress's own trusted authentication, so password rules, the pending-approval gate, and two-factor verification (where a member has enabled it, or where you require it) all apply.
- **Your blocked-IP list applies at the door.** An address on your blocked-IP list is refused at sign-in, not just when it tries to post. Someone on that list cannot get into the community at all, including into accounts they already hold. See Content Safeguards for where the list lives.


## How it works for members

1. **Open the login page.** A member visits your login page - your community's built-in login hub, or any page where you added the `[buddynext_auth]` shortcode.
2. **Enter credentials.** They type their email address, username or @handle and their password. A show/hide control lets them check the password as they type.
3. **Choose Remember me.** Ticking **Remember me** keeps them signed in across browser sessions on that device, so they do not have to log in every visit.
4. **Sign in.** On success, BuddyNext sends them to the activity feed by default, or to the redirect you configured.

### Forgot your password

The login form has a **Forgot password** link that opens the branded password-reset screen. The member enters their email or username, and BuddyNext sends a reset link by email. For privacy, the same confirmation message is shown whether or not an account matches, so the form never reveals which addresses are registered. The reset email is branded to match your community, and its link opens your branded "set a new password" screen. Every password reset uses this same branded email and screen, no matter where the member started it.

If too many reset requests come in, the form stays open and shows the reason as an error, so the member knows to wait and try again later.

> **Note:** If an account has two-factor authentication switched on, signing in asks for a one-time code (from an authenticator app, an emailed code, or a backup code) before the session is created. The password is checked first, and the member is only fully signed in once the code is verified.

## Setting it up (for owners)

### Place the login form

You can publish the login form two ways:

- **The built-in login hub.** Your community already has a login page, so members can sign in there with no extra setup.
- **The `[buddynext_auth]` shortcode.** Add the shortcode to any page to embed the same branded form wherever you want it. The same form carries both sign-in and create-account, so one page covers login and sign-up.

To place it: edit a page, add a shortcode block (or type it directly), enter `[buddynext_auth]`, and publish. Where members land after signing in is set globally under **BuddyNext > Members > Registration & Login** (blank = the activity feed), not per page.

### Where members land after signing in

- **Default.** After a successful sign-in, members go to the activity feed. This applies no matter which login form they used - the built-in login hub, a theme login form, or any other way they signed in - a member never lands on a WordPress dashboard they have no reason to see.
- **Custom destination.** Set **After login** in the Redirects section under **BuddyNext > Members > Registration & Login** to send members to a specific page (for example `/spaces/`) or a full address instead of the feed. A link a member was sent to, such as a gated page, always takes priority.
- **After signing out**, members return to your branded login page, ready to sign back in, instead of the default WordPress "you are logged out" screen. You can set a different destination with **After logout** in the same section.
- **Welcome panel.** The login and sign-up forms share the same branded side panel. Control it under **BuddyNext > Members > Registration & Login**, in the Login & Sign-up Panel section (show or hide it, plus the heading, tagline, featured quote, and banner image). Those settings apply to both screens.

There is no separate login settings tab - login shares the welcome panel and the same pages as sign-up, and it honors the same account states (a member awaiting admin approval or with an unconfirmed email is gated exactly as the registration flow describes).

## Connecting a mobile app

When a member signs in from a BuddyNext mobile app, the app sends them to a connect screen on your site. The screen shows the account they are signed in as and asks **Connect the app to your account?** Choosing **Yes, connect the app** gives that app its own access key (a WordPress application password) for the account and returns them to the app. The member's password is never shared with the app. If the screen says the connection link is not valid, the link did not come from an app the site recognises, and the member should go back to the app and try again.

## Good to know

- **Email, username or @handle all work.** Members can sign in with any of them; BuddyNext resolves an email to the matching account automatically. The @handle works on every login form, including the standard WordPress one, and only a member's current handle signs in. New sign-ups get a login that matches their handle. The failed sign-in message reads "That email, username or password is not right." and never reveals which part was wrong.
- **A blank password is refused straight away.** The form asks for both fields before it checks anything.
- **Refusals tell the truth only to the right person.** A member who is awaiting approval and types the correct password is told the account cannot sign in yet. Anyone who gets the password wrong sees the same generic message, so the form never confirms that an account exists or what state it is in.
- **The first page after signing in is always logged in.** After a BuddyNext sign-in, sign-up or two-factor step, members land on a one-time address that page caches do not hold. See [Page cache and optimisation](../getting-started/09a-page-cache-and-optimisation.md).
- **Pending and unverified members.** A member awaiting admin approval cannot sign in until approved. A member with email verification required can sign in only as far as the verification screen until they confirm.
- **Sign out everywhere.** From their account settings, a member can end every active session on all devices at once - useful if they signed in on a shared or lost device.
- **Social sign-in.** If you enable social login, the matching provider buttons appear on the login form too. See the Social Login page.

## What changed in 1.3.1

- **Where the member goes next follows one rule.** A page they were heading to (a Space, a post, a profile, a gated page) wins. A generic return, such as the home page or the Activity, People, Spaces, Notifications or Messages page, goes to your **After login** setting instead. Administrators always go to the page they asked for. A page address that carries a filter or a post number counts as a specific page.
- **Opening a Log in link while signed in** takes the member to where the link points, not always to the feed, including a Log in link from an email or an old browser tab.
- **Log in links no longer pile up.** A Log in or Sign up button on the login page itself (in a theme header, for example) returns the member to the page they came from, instead of back to the login page.
- **Notices never become the destination.** The "you are signed in" and other one-time notices BuddyNext adds to a link, and tracking tags such as `utm_` and `fbclid`, are ignored when it decides where to send the member.
- **Suspended members are told so.** A suspended member who tries to post, message or join sees that their account is suspended, with a **Review your account status** link to appeal, instead of being asked to log in again.

## Related

- [Registration](01-registration.md) - the create-account side of the same form
- [Social Login](03-social-login.md) - the provider sign-in buttons on the login form
- [Two-Factor Authentication](05-two-factor-authentication.md) - the one-time code step at sign-in
- [Content Safeguards](../moderation/05-content-safeguards.md) - where the blocked-IP list lives
