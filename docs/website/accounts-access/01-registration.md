# Registration

Registration is how people create an account and join your community. BuddyNext gives you a branded sign-up form that lives on your own site, so newcomers never land on the plain WordPress sign-up screen. The form matches your community's look, collects the profile details you care about, and drops each new member straight into the experience you set up. It is the welcome mat for your community, and a good first impression keeps more people around.

![Members - Registration & Login admin tab showing registration mode, the login panel, spam protection, and social-login fields](../images/admin-registration.webp)

## Why use it

- **On-brand, on-site.** The sign-up form picks up your site's colors, fonts, and spacing automatically, and on BuddyNext Pro it carries your white-label branding. Newcomers see your community, not generic WordPress chrome.
- **Stays inside your community.** People sign up and land on your feed, the welcome wizard, or a page you choose - they are never bounced out to a WordPress dashboard.
- **Collects the right details up front.** Show selected profile fields right on the sign-up form, so members arrive with a filled-in profile instead of an empty one.
- **Keeps spam out without a captcha service.** Built-in protections quietly screen out bots and fake sign-ups, with no third-party captcha to set up or pay for.
- **Fits how you run the community.** Open sign-up, invite-only, and admin-approval modes are all supported, plus optional email verification - so you can be as open or as selective as you like.

## How it works for members

1. **Open the sign-up page.** A member visits your sign-up page - your community's built-in login and sign-up hub, or any page where you added the `[buddynext_auth]` shortcode.
2. **Fill in the form.** By default the form asks for an email address, a name, and a password. It also shows any profile fields you chose to collect at sign-up, plus a Terms of Service checkbox. It does **not** ask for a username unless you switch that on - see below.
3. **Submit.** BuddyNext validates everything inline before creating the account. Errors (for example, a weak password) show next to the field they belong to, so nothing is created on a bad submission.
4. **Arrive in the community.** What happens next depends on your registration mode and whether email verification is on - see the states below.

### Field rules members see

| Field | Requirement | Shown by default? |
|---|---|---|
| Email | A valid address that is not already in use. | Always |
| Password | At least 8 characters and at least medium strength: the meter under the field shows it, and a common password or one made of the member's name or email is refused. | Always |
| Name | The name other members see. | Yes - you can turn it off |
| Username | At least 3 characters, valid characters only, not already taken. | **No** - off by default |
| Terms of Service | Must be checked to continue. | Yes, when you have set a Terms page |
| Profile fields | Any field you marked to show at registration. Required ones must be filled. | Only the ones you chose |

> **Note on usernames:** BuddyNext does not ask a new member to invent a username. It generates a unique one from their email address (a reserved word such as `support` or `me` gets a number added, so `support@` becomes `support2`), and the member can change it later in their settings. This is deliberate: "that username is taken" is one of the most common reasons someone abandons a sign-up form, and most people do not care what their handle is at the moment they join. If your community *is* about handles, switch **Let members choose their own username** on and the field appears.

> **Note:** If you restrict registration to certain email domains, an address outside those domains is rejected at sign-up.

> **Note:** The Terms of Service checkbox only appears if you have both switched **Require members to accept your terms** on (it is on by default) **and** chosen a published Terms page. BuddyNext will not ask a member to agree to a document they cannot open, so a draft, private, password-protected or trashed page counts as no page, and a warning tells you so.

## What happens after submit

The new member's path depends on two settings: your **Registration Mode** and whether **email verification** is required.

- **Instant access (Open mode, verification off).** The account is created and the member is signed in immediately. They land on the onboarding wizard if onboarding is enabled, otherwise on the activity feed.
- **Verification required.** The account is created and the member is sent to a verification screen. They must click the link in the confirmation email before getting full access. (See the Email Verification page for the full flow.)
- **Admin approval (Approval mode).** The account is created but held. The member sees a message that their account is awaiting administrator approval, and they cannot sign in until an admin approves them. This also covers sign-ups through Career Board's and Jetonomy's own forms and WordPress's own form. Accounts you create yourself, or that an import or an order creates, are not held. Learnomy's own sign-up form is separate: see the note below.
- **Invite only (Invite mode).** A valid invitation is required. Without one, sign-up is refused with a message that the community is invite-only. When someone opens their invitation link, the sign-up form already has their email address filled in, so they only need to choose a password. An invitation link can also drop the new member straight into the space they were invited to.
- **Closed.** Nobody can create an account, invitation or not. Use this to pause sign-ups entirely.

> **Note:** Learnomy's own sign-up form does not follow these settings, so a student who wants to buy a course is never left waiting. To put it under your registration mode, allowed domains, email confirmation and onboarding, a developer can add `add_filter( 'learnomy_follow_community_flow', '__return_true' );`. It needs Learnomy 2.5.0 or later. Buying a course as a guest is not affected.
>
> A member who signed up here and still waits for your approval can also buy. They log in from the course, the checkout or, once they have a course, the normal login page, and are signed in on Learnomy's pages only. The community, messages and notifications stay closed to them until you approve them. The switch above turns this off too. On a WordPress network they wait as before.

> **Important:** WordPress has its own "Anyone can register" setting, under Settings > General, and another plugin (or a hosting default) can flip it behind your back. If it disagrees with your BuddyNext registration mode, sign-ups break silently: BuddyNext can show registration as open while WordPress refuses every single person who tries to join, and you would never know unless someone told you. BuddyNext watches for this and shows an admin notice with a one-click fix when the two disagree. If you see that notice, act on it - it means people are being turned away right now.

## Setting it up (for owners)

### Place the registration form

You have two ways to publish the sign-up form:

- **The built-in login and sign-up hub.** Out of the box, your community already has a login and sign-up page. New members can sign up there with no extra setup.
- **The `[buddynext_auth]` shortcode.** Add the shortcode to any page to embed the same branded form wherever you want it. It renders the combined login and sign-up form (the same one the hub uses), so a single page handles both signing in and signing up.

To place it: edit a page, add a shortcode block (or type it directly), enter `[buddynext_auth]`, and publish. Signed-out visitors see the branded login and sign-up forms; signed-in members see a short line with a link to the activity feed. On the built-in login page they are sent there directly. Where members land after sign-up is set globally under **BuddyNext > People > Registration & Login**, not per page.

### Registration settings

These live under **BuddyNext > People > Registration & Login**.

| Setting | What it does | Default |
|---|---|---|
| Registration Mode | Chooses who can create an account: **Open** (anyone), **Invite Only** (a valid invitation is required), **Admin Approval** (an admin reviews each request), or **Closed** (nobody can create an account). | Follows WordPress: Open when "Anyone can register" is on, otherwise closed |
| Require members to accept your terms | Shows a consent checkbox on every sign-up route. Only takes effect once you have chosen a Terms page. | On |
| Ask new members for their name | Collects the name other members will see. Turn it off only if your community wants handles rather than names. | On |
| Let members choose their own username | Adds a username field to the sign-up form. With this off, a username is generated from the member's email and they can change it later in their settings. | Off |
| Also allow the WordPress sign-up form | With this off, anyone landing on the WordPress `wp-login.php` sign-up form is sent to your BuddyNext sign-up page instead. Turn it on only if another plugin depends on the WordPress form. Your registration rules apply either way. | Off |
| Require email verification | New members must confirm their email. How strictly is a separate setting - see below. Only appears when the Email Verification feature is enabled under Features. | Off |
| How strictly to enforce verification | **Restricted** (recommended): unverified members can look around but cannot post or comment. **Full**: they cannot use the community at all until they confirm. Only appears when verification is on. | Restricted |
| Require two-factor authentication | Who must use 2FA: Nobody, Administrators, Administrators and editors, or Everyone. See Two-Factor Authentication. | Nobody |
| Show the branding panel | Shows a branded side panel next to the login and sign-up forms. Turn off for a centered form only. | On |
| Panel heading | Large heading on the branding panel. | Your site title |
| Panel tagline | A short line beneath the heading. | Your site tagline |
| Featured quote | A short quote shown prominently on the panel. Line breaks you type in the quote show on the panel. | A built-in welcome line |
| Panel banner image | A full-width banner image behind the panel. | Built-in gradient artwork |
| Protect the sign-up form | Turns on the built-in spam protection, which quietly screens out bots and fake sign-ups without a captcha service. | On |
| Show a human-verification question | Adds a simple "what is three plus five?" question to the form. No images, no cookies, no external captcha. Requires spam protection to be on. | On |
| Sign-ups per hour per IP | The most sign-up attempts allowed from a single IP address per hour. Untick the box to remove this limit. Behind a proxy or CDN that hides visitor addresses, the whole site shares one limit; see the note below. | 5 |
| Allowed email domains | One domain per line. When set, only addresses from these domains can register. Leave blank to allow all. | Blank (all domains) |
| Blocked email domains | One domain per line. Addresses from these domains cannot register, and blocking a domain also blocks its subdomains (blocking `example.com` blocks `mail.example.com`). A refused sign-up names the domain, for example "Sign-ups from @example.com are not accepted. Please use a different email address.", so the person knows to try another address. | Blank |
| Terms of Service page | The page the sign-up consent line links to. | None |
| Sign-up form subtitle | The line shown under the sign-up form heading. | A built-in line |
| After login / After logout / After onboarding | Where members go after each step. Leave blank for the activity feed, the login page, and the activity feed. | Blank |

> **Sign-up behind a proxy or CDN:** the per-IP limit and the blocked-IP list both use the visitor address WordPress sees. If your site sits behind Cloudflare or a load balancer that does not pass the real address on, every visitor looks the same, so the limit trips for the whole site. Tools > Site Health shows a warning when this is happening, and [System Requirements](../getting-started/01a-system-requirements.md) lists the host-side fix. Sign-up, sign-in, password reset and social sign-in all read the same address as the blocklist.

> **Reserved usernames:** a username such as `support`, `staff` or `admin` is refused at sign-up (typed on the BuddyNext form or the WordPress registration form). An email address like `support@` is never refused: the member simply gets `support2` as their handle. See [Member Profiles](../members/01-member-profiles.md#setting-a-username-your-profile-handle).

> **Note:** Registration Mode also respects the core WordPress "Anyone can register" setting. If registration is closed in WordPress, sign-up is closed too, and visitors see a "Registration is currently closed" message. A fresh BuddyNext install (1.0.4+) turns the core setting on to match its default Open mode, so registration works out of the box; changing the Registration Mode keeps the two in sync from then on.

### The default role for new members

BuddyNext does not add its own role picker for sign-up. New members are created with your site's standard WordPress **default role** (set under **Settings > General > New User Default Role** in wp-admin), which is **Subscriber** on a typical install. Set that role before opening registration if you want newcomers to start with different capabilities.

### Choose which profile fields appear at registration

You decide which profile fields show on the sign-up form. Go to **BuddyNext > People > Members directory > Profile Fields**, edit a field, and turn on **Ask for this on the registration form**. Mark a field **Required** if a member must fill it in to sign up. Required registration fields are validated inline alongside the core fields, and their answers are saved to the new member's profile automatically.

### Manage invitations and approvals

- **Invitations.** When using Invite Only mode, manage invites under **BuddyNext > People > Members directory > Invites** - create, resend, and revoke them there. (There is a shortcut button on the Registration & Login settings tab.) For the full walkthrough, including bulk CSV invites and tracking, see [Inviting People to Your Community](10-invitations.md).
- **Approvals.** In Admin Approval mode, pending accounts wait for review. Approve them from the **Pending** tab on the Members admin screen, or with **Approve** on the member's row; until then they cannot sign in. Each approval runs once, so a double click does not send the welcome email twice. The **Pending** tab stays available while anyone is waiting, even if you switch the registration mode away from Admin Approval. Switching the mode does not approve anyone, and a notice with a link to the queue reminds you.

![The Invites manager where owners send and track invitations](../images/admin-invites.webp)

### Multisite

On a multisite network, a logged-out visitor who opens `wp-signup.php` goes to the BuddyNext sign-up form, the same as `wp-login.php?action=register`. If you chose the core WordPress form for sign-up, it stays. Logged-in members still use `wp-signup.php` to create a site.

## Good to know

- **Account states members may hit:**
  - *Pending approval* - the account exists but sign-in is blocked until an admin approves it. The pending approval details show the account type the member chose at sign-up.
  - *Verification required* - the account exists and is signed in only to a verification screen until the email is confirmed.
- **Spam guards never get in a real person's way.** A genuine member always sees normal field errors first; the spam protections only kick in on suspicious submissions, so they stay invisible to legitimate sign-ups.
- **Domain allow-list is exact.** Only addresses ending in a listed domain can register when the allow-list is set, which is handy for a company or campus community.
- **Social sign-up.** If you enable social login, people can create an account with a provider like Google instead of filling in the form. See the Social Login page.

## Related

- [Login](02-login.md) - the returning-member side of the same branded form
- [Social Login](03-social-login.md) - letting people sign up with Google, Facebook, and others
- [Email Verification](04-email-verification.md) - the confirm-your-address step after sign-up
- [New-Member Onboarding Wizard](06-member-onboarding.md) - where new members land once registered
