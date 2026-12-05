# Email Me a Login Link

> **PRO** - The emailed login link requires BuddyNext Pro. It is off by default.

Members can sign in without remembering a password. They ask for a one-time link, receive it by email and select it to sign in.

![The login form with the Email me a login link button under Sign in](../images/login-email-link.webp)

## How it works (for members)

1. On the login page, enter your email or username and select **Email me a login link**.
2. Open the email, **Your sign-in link for (your site)**, and select **Sign in**.
3. A page asks "Sign in to (your site)?". Confirm, and you are signed in.

The link works once and expires after 15 minutes. A member can ask for another after 60 seconds, and at most two links are live at a time; a new request makes room by replacing the oldest. An old or used link says it is invalid or expired and offers a new request.

Two-factor authentication still applies: a member with it on is asked for their code after the link. Administrators and members held for approval never get a link.

## Setting it up (for owners)

1. Open **BuddyNext > Settings > Features**.
2. Switch on **Email me a login link**. It is off by default, so the button does not appear until you do.
3. Optional: edit the email under **Messaging > Email Templates**. The template is named **Login link** and sits in the **Sign-in** group.

## Good to know

- The button appears beside the sign-in options on the login page. Other sign-in doors, such as social login, are unaffected.
- A member who is already signed in and opens a Log in link goes straight to the page the link points to.
- The email goes through your normal email setup, so make sure it is delivering. See [Email System](../messaging-notifications/04-email-system.md).

## Related

- [Login and Registration](../accounts-access/02-login.md)
- [Two-Factor Authentication](../accounts-access/05-two-factor-authentication.md)
