# Members and Login Issues

Problems around email verification, two-factor authentication, profile handles, and avatars.

## A new member never receives the verification email

**Symptom:** A member signed up, but the confirmation email never arrives, or they're stuck on the verification screen.

**Likely causes and fixes:**

- **The site can't send mail reliably.** Before turning on email verification, confirm the site can actually send email - test it from **BuddyNext > Messaging > Email Templates**, which can send a test email. A site that can't send mail leaves new members stuck: Full strictness holds every unverified member on the verification screen until they confirm.
- **The email landed in spam.** Ask the member to check spam or promotions folders first, then use the **Resend** button on their verification screen for a fresh link.
- **The link expired.** A confirmation link is valid only for a limited time. An expired link tells the member so and offers **Resend**, which issues a fresh link and invalidates the old one - always use the newest email.
- **The member is stuck with no way to tell you.** If your setup is **Restricted** (the default), they can still browse and reach you while unverified. If it's set to **Full**, they cannot use the community at all until verified, and can't message you to say so - if this keeps happening, consider switching to Restricted, or verify them by hand as an admin (see below).

See [Email Verification](../accounts-access/04-email-verification.md).

## I need to manually confirm a member's email because the message never arrived

**Fix:** Open the member in **BuddyNext > People > Members directory** (edit the member), and next to View Profile you'll see a **Mark email verified** button (only shown when email verification is on and the member isn't verified yet). Clicking it runs the same verification the member would trigger themselves - but be aware it bypasses proof of ownership, asserting the address belongs to that member on your say-so. Use it when you have another reason to trust the address, not as a way to clear a backlog.

See [Email Verification](../accounts-access/04-email-verification.md).

## A member cannot sign in with their @handle

**Symptom:** A member types their @handle on a login form and is told the email, username or password is not right.

**Likely causes and fixes:**

- **It is not their current handle.** Only a member's current handle signs in. An old handle, or the system address `user-` followed by a number, does not.
- **The password is wrong.** The message is the same for every failure, on purpose: "That email, username or password is not right." It never says which part was wrong.
- **The account is not allowed in yet.** A member awaiting approval who types the right password is told the account cannot sign in right now. Approve them from **BuddyNext > People > Members directory > Pending**.

See [Login](../accounts-access/02-login.md).

## Login says you are not authorized

**Symptom:** Members cannot sign in, sign up or reset a password on the community screens. The login form says "You are not authorized to perform this action", or a message from a security plugin, or it sends members to the standard WordPress sign-in with a note that your site's security settings blocked the community sign-in. The standard WordPress login (wp-login.php) still works.

**Cause:** The community login, sign-up and password reset screens talk to your site through its REST API, at `/wp-json/buddynext/v1/auth/`. Some security plugins and hosts block the REST API for visitors who are not signed in, which blocks those screens too.

**What members see:** BuddyNext notices the block. Sign-in and password reset hand over to the standard WordPress forms with a short message, so members can still get in. Sign-up tells the member the site's security settings blocked it, and links to the standard WordPress sign-up form only when you allow it. Allowing the route below brings back the community screens.

**Check it:** Go to **Tools > Site Health**. The **BuddyNext sign-in route** test tries the login route as a visitor who is not signed in (it never sends a password). If something blocks it, the test names the security plugin it found and the setting to change.

**Fix:** Allow visitors who are not signed in to reach `/wp-json/buddynext/v1/auth/`:

- **All In One Security:** in **WP Security**, open the firewall settings for the REST API and add `buddynext` to the whitelisted REST routes. Or turn off **Disallow unauthorized REST requests**.
- **Wordfence:** check its firewall and login security rules, and allow `/wp-json/buddynext/v1/auth/` for visitors who are not signed in.
- **Solid Security:** in **Security > Settings > Advanced > WordPress Tweaks**, set the REST API option so visitors who are not signed in can reach `/wp-json/buddynext/v1/auth/`.
- **Disable REST API:** in **Settings > Disable REST API**, allow the `buddynext/v1` auth routes for unauthenticated users.
- **No security plugin, or the block persists:** a host or firewall rule (a web application firewall, Cloudflare rule or server config) is blocking it. Ask your host to allow requests from visitors to `/wp-json/buddynext/v1/auth/`.

After the change, run the Site Health test again. It should say visitors can reach the BuddyNext sign-in route.

See [Login](../accounts-access/02-login.md).

## A member forgot their password and the reset email is not enough

Open **BuddyNext > People > Members directory**, choose the member, and use either tool on their edit screen:

- **Send password reset link** (top of the screen) emails them the same branded reset link they would get from the login page. A member can be sent 3 in 15 minutes; after that the screen says to wait.
- **New password** (Account tab) sets a password for them when you click **Save changes**. It needs at least 8 characters. Saving it signs the member out everywhere and emails them that their password changed.

Both need permission to edit that member. Your own password is changed in your account settings, not here. See [Editing a Member from the Admin](../members/14-admin-editing-a-member.md#helping-a-member-with-their-password).

## I cannot find the approval queue

**Fix:** The **Pending** tab under **BuddyNext > People > Members directory** stays available while anyone is waiting, even after you switch the registration mode away from Admin Approval. Switching the mode does not approve anyone, so a notice links to the queue. Approve each member from the tab, or with **Approve** on their row.

See [Registration](../accounts-access/01-registration.md).

## A member looks logged out right after signing in

**Likely cause:** A page cache served the guest copy. Members land on a one-time address after sign-in so caches do not hold it. If your cache ignores unknown query strings, add `bn_signed_in` to its list of query strings that must not be cached. See [Page Cache and Optimisation Plugins](../getting-started/09a-page-cache-and-optimisation.md).

## A member lost access to their authenticator app and can't sign in

**Symptom:** 2FA is on for the member's account, and they no longer have the device with the authenticator app.

**Fix:** At the sign-in challenge, they can enter one of their saved **backup codes** instead of the app code, or choose **email a code** to have BuddyNext send a one-time code to their account's email address. Once back in, they should go to **Settings > Account** to regenerate backup codes or re-enroll a new device. If they have no backup codes left and can't receive the email either, an administrator cannot bypass 2FA for them directly through the plugin - direct database-level 2FA reset is outside the documented member-facing flow.

See [Two-Factor Authentication](../accounts-access/05-two-factor-authentication.md).

## Every member is suddenly forced into a 2FA setup screen

**Symptom:** Members report being stuck on an account-setup screen they can't get past.

**Likely cause:** **Require two-factor authentication** (**BuddyNext > People > Registration & Login**, in Spam & Abuse Protection) was set to **Everyone**, or to **Administrators** or **Administrators and editors** for a role that includes them, and they had not set up 2FA yet.

**Fix:** This is working as designed - a member in a required role who hasn't set up 2FA is held on **Settings > Account** until they finish setup; their account itself is not locked, just held at that screen. If this wasn't intended for regular members, change the setting back to **Administrators** or **Nobody: members can still switch it on themselves**, and give members advance notice before requiring it again - an unannounced mandatory setup screen reads as the site being broken rather than being careful.

See [Two-Factor Authentication](../accounts-access/05-two-factor-authentication.md).

## A member's profile handle/URL isn't what they expected, or says "taken"

**Symptom:** A member tries to set a custom handle and it's rejected, or their profile link looks auto-generated.

**Likely causes and fixes:**

- **It's genuinely taken**, or it's a reserved system address belonging to a different member. Handles are unique across the whole community - try a different one.
- **It is a reserved word.** Words such as `support`, `staff`, `moderator` or `admin` cannot be claimed by members. The availability check shows **Not available**, and saving says the handle is reserved, so the member knows to pick a different word rather than a variant. If a real staff account needs one, an administrator can assign it from **BuddyNext > People > Members directory > Edit Member**. Words BuddyNext uses in its own addresses (`me`, `settings`, `edit`, `search`, `new`, `all`, `page`, `admin`) stay blocked for everyone.
- **They haven't set one yet.** By default a member's handle comes from their username. When the username is an email address, BuddyNext never uses it: the handle comes from the member's display name, then their first and last name, and otherwise is the system address `user-` followed by a number. A name is used even when it matches the start of their email address (Jane Doe with jane.doe@company.com gets @jane-doe). Members who join through BuddyNext's own signup, social login or a provisioned account get the same name-based handle; their username, which they can still sign in with, stays as it was made. A member claims a custom handle from their profile settings, with live availability checking as they type.
- **Their name shows as `user-` followed by a number.** BuddyNext never shows an email address as a member's name. When an account is made with an email as the username and no name (imports and some shop plugins do this), the name becomes the member's first and last name, or their handle until they set a name in their profile. The 1.3.1 update does the same, once, for existing members whose name was an email address.
- **It changed after the 1.3.1 update.** Members whose handle had been built from an email username were moved to a name-based handle once, in the background. Old @mentions and links that used a handle they chose still reach them. The old address-shaped handle no longer opens their profile, so nobody can find a member by typing an email address into a profile link; it stays reserved, so nobody else can take it. Handles members chose themselves were not changed.
- **The handle contains characters that don't survive conversion.** Handles are converted to a clean, URL-safe form automatically (lowercase; spaces and periods turned into hyphens; anything other than letters, numbers, underscores and hyphens removed) - what gets saved may look different from what was typed, which is expected.

See [Member Profiles](../members/01-member-profiles.md).

## A member's avatar isn't showing, or shows the wrong fallback image

**Symptom:** A member with no uploaded avatar sees an unexpected image, or an admin-removed avatar doesn't reset properly.

**Likely cause:** The site's **Default avatar style** setting (**BuddyNext > People > Members directory > Avatar & cover**) controls what shows for members with no uploaded avatar - Initials, a Default image, or Gravatar - and that's what's rendering, not a bug.

**Fix:**
1. Check **BuddyNext > People > Members directory > Avatar & cover** to see which default style is active.
2. If the style is **Default image** and no image is set (or the wrong one is), upload or replace it there.
3. A member's own uploaded avatar always overrides the default - if they've uploaded one and still see the fallback, ask them to re-upload; an admin can also remove it and let them re-upload from **BuddyNext > People > Members directory** (Edit Member).

See [Member Profiles](../members/01-member-profiles.md).

## Social login says my email is already registered

**Symptom:** A member tries "Continue with Google" (or another provider) and is told to sign in with a password instead.

**Explanation, not a bug:** This is a deliberate safeguard against account takeover. If the provider's email is **not** confirmed as verified by the provider and it matches an existing account, BuddyNext asks the member to sign in with their password first and link the provider from profile settings, rather than silently merging the accounts.

**Fix:** Sign in with the original password, then go to profile settings to link the social provider for next time.

See [Social Login](../accounts-access/03-social-login.md).

## A member can't unlink their only sign-in method

**Symptom:** Trying to unlink a social provider fails with a message about setting a password first.

**Explanation, not a bug:** If a member signed up with a provider and never set a password, that provider is their only way in - BuddyNext refuses the unlink until they set a password (which they can do without entering a "current" password, since they never had one). This prevents someone from accidentally locking themselves out of their own account.

See [Social Login](../accounts-access/03-social-login.md).

### A member is not sent back to where they were after logging in

**Likely cause:** Only a same-site address is followed, and a generic page (the home page, the login page itself) gives way to the **After login** setting. A member who is sent to log in from a Space, a post or a profile returns there.

**Fix:** Check **After login** under **BuddyNext > People > Registration & Login**. If the link a member used pointed to another site, they land on the After login destination instead.

## Related

- [Registration](../accounts-access/01-registration.md)
- [Email Verification](../accounts-access/04-email-verification.md)
- [Two-Factor Authentication](../accounts-access/05-two-factor-authentication.md)
- [Social Login](../accounts-access/03-social-login.md)
- [Member Profiles](../members/01-member-profiles.md)
