# REST: Auth and Account

The authentication and account-management routes under `buddynext/v1`. They cover front-end login, registration, two-factor verification, email verification, member approval, and the self-service account flows (change password, change email, sign out everywhere, manage 2FA, mint/revoke application passwords, and unlink social providers). This page is for developers building a custom login UI, a mobile client, or any client that drives these flows over REST.

![The front-end login UI driven by the auth and account REST routes documented on this page](../images/login.webp)

## Contract

These routes follow the same envelope, error shape, and nonce rules as the rest of the API - see the REST contract page (14-rest-contract) for the cross-surface conventions. Two things are specific to this surface:

- **Permission model is unusual here.** Most BuddyNext routes gate on a capability or login state. The auth routes intentionally do not: the pre-login routes are public (`permission_callback => __return_true`) because the caller has no session yet. The account routes and the post-login auth routes gate on "logged in" only. Per-route detail is in the tables below.
- **Authenticated calls still need the cookie + `wp_rest` nonce.** "Public" means no capability check, not "no authentication needed for state to be correct". A logged-in client calls these with the standard `X-WP-Nonce` header. If the nonce goes stale, mint a fresh one from `GET /auth/nonce` (see Notes).

Source: `includes/Auth/AuthController.php` (auth + app-password routes), `includes/Auth/TwoFactorController.php` (account/2fa routes), and `includes/Auth/SocialLogin.php` (the social-unlink route).

## Auth routes

All paths below are prefixed with `/wp-json/buddynext/v1`.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/auth/login` | Public | Log a user in by email/username + password. Returns a 2FA challenge token instead of a session when 2FA is enabled. |
| POST | `/auth/2fa` | Public | Complete a 2FA challenge with `twofa_token` + `code`, finishing the login. |
| POST | `/auth/2fa/email-code` | Public | Send a one-time 2FA code by email for the pending challenge (`twofa_token`). |
| GET | `/auth/register/config` | Public | The signup contract plus a fresh guard bundle. **Call this before `/auth/register`.** See below. |
| POST | `/auth/register` | Public | Create a new user account (`email`, `password`, optional `user_login`, `name`, `terms_agreed`, `invite`, and the guard fields from `/auth/register/config`: `reg_token`, `challenge_token`, `challenge_answer`). |
| POST | `/auth/register/complete` | Public | Finish a parked social sign-up: supply `pending_token` plus the things OAuth cannot (`terms_agreed`, required profile fields), then the account is created. |
| POST | `/auth/lost-password` | Public | Start a password reset for `user_login` (email or username). Optional `redirect_to` (same site only) rides the emailed link. The answer is the same whether or not the account exists. `403` with code `bn_reset_on_website` means a CAPTCHA or login-limit plugin wants its own step: open the website's lost password form (BuddyNext's own page does this by itself). WordPress's `lostpassword_post` hook runs twice per request, so a plugin that counts attempts counts two. |
| POST | `/auth/reset-password` | Public | Complete a reset with `key` + `login` + new `password`. |
| POST | `/auth/approve/{id}` | Admin | Approve a pending member (manual-approval registration mode). |
| POST | `/auth/verify` | Public | Complete email verification with a `token` from the verification email/link. |
| POST | `/auth/verify/resend` | Logged in | Resend the email-verification message for the current user. |
| GET | `/auth/verify/status` | Logged in | Return the current user's email-verification status. |
| POST | `/auth/verify/self` | `manage_options` | Admin-only bypass: mark the current (admin) session verified without an email round-trip, for local/staging setup. |
| POST | `/auth/change-password` | Logged in | Set a new password (`new_password`) after verifying `current_password`. `current_password` is not required for a member who signed up through a social provider and has never had a known password (that call sets the first one). Returns 422 with field-keyed errors on failure. |
| POST | `/auth/change-email` | Logged in | Change the current user's email (`email`). |
| POST | `/auth/sign-out-everywhere` | Logged in | Destroy all of the current user's sessions on every device. |
| POST | `/auth/app-password` | Logged in | Mint a WordPress Application Password for the current user (optional `name`). The plaintext password is returned once (201). |
| GET | `/auth/app-password` | Logged in | List the current user's Application Passwords (metadata only, never the secret). |
| DELETE | `/auth/app-password/{uuid}` | Logged in | Revoke one of the current user's Application Passwords. |
| POST | `/auth/app-connect` | Logged in | The connect-app bridge's mint step: the browser-side approve screen (`{auth}/connect-app/`) POSTs here over the member's cookie session and gets back an Application Password credential plus the deep link that returns it to the native app. Body: `scheme`, `bridge_token` (required); `app_name`, `app_id`, `state` (optional). |
| GET | `/auth/nonce` | Public | Mint a fresh `wp_rest` nonce for the current session (stale-nonce recovery). |

> The login, register, 2FA, lost-password, reset-password, and verify routes register with `permission_callback => __return_true`. They are reachable by anyone, by design, because the caller is pre-session. `/auth/approve/{id}` checks an admin capability in its own callback; `/auth/verify/self` requires `manage_options`; the remaining verify/change/sign-out/app-password/app-connect routes check `require_auth` (logged in).

### `GET /auth/register/config` - read this before you register

A non-browser client (a native app, a headless front end) **cannot register without calling this first.** The anti-bot guard bundle - the time-trap token, the human-check question, the honeypot field name - is otherwise only minted inside the signup template. A client that posts straight to `/auth/register` without those values is scored as a bot and rejected.

The route is public and returns the signup contract plus a freshly minted guard bundle:

| Key | Type | Meaning |
|---|---|---|
| `mode` | `string` | The site's registration mode. |
| `terms` | `bool` | Whether terms consent is required. |
| `terms_url` | `string` | Where the terms document lives. |
| `fields` | `array` | The required profile fields, each `{ key, label, type, required, options, description }`. |
| `reg_token` | `string` | The time-trap token. Post it back on `/auth/register`. |
| `honeypot_field` | `string` | The name of the honeypot input. Send it **empty**. |
| `challenge` | `array` | `{ question, token }` when the human check is enabled; an empty array when it is not. |

Mint the bundle fresh per signup attempt - the tokens are single-use.

### `POST /auth/register/complete` - finish a parked social sign-up

An OAuth provider can hand back an identity but not terms consent, and not the site's required profile fields. When that happens the sign-up is **parked** rather than failed, and the client is given a `pending_token`. Post it back here with `terms_agreed` and the outstanding fields, and the account is created.

## Account (2FA) routes

Two-factor enrollment and management for the signed-in user. Every route here requires login (`require_auth`); there is no public or capability variant.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/account/2fa` | Logged in | Return the current user's 2FA status (enabled, method, backup-codes remaining). |
| POST | `/account/2fa/setup` | Logged in | Begin TOTP enrollment; returns the secret/QR provisioning data to confirm against. |
| POST | `/account/2fa/confirm` | Logged in | Confirm enrollment with a `code` from the authenticator app, activating 2FA. |
| POST | `/account/2fa/disable` | Logged in | Disable 2FA after re-verifying the account `password`. |
| POST | `/account/2fa/backup` | Logged in | Regenerate backup codes after re-verifying the account `password`. |

## Social account linking

Social login itself runs over browser rewrite routes (`/oauth/{provider}/` and `/oauth/{provider}/callback/`), not JSON REST. The one REST route on this surface unlinks a provider from the signed-in user.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| DELETE | `/me/social/{provider}` | Logged in | Unlink a linked social provider (e.g. `google`, `facebook`, `github`, `discord`) from the current user. Returns `{"unlinked": true}`. |

## Examples

### Log in

A successful login with 2FA off returns the session result. With 2FA on, the response carries a `twofa_token` and the client must follow up with `POST /auth/2fa`.

`POST /auth/2fa` answers `422 rest_2fa_failed` for a wrong code and `429 rest_2fa_locked` after 5 wrong codes on one sign-in, or 5 wrong codes for the member within 15 minutes across sign-ins (a fresh password does not reset it; the lock ends 15 minutes after the first wrong code, and a right code clears the count). The locked answer reads "Too many incorrect codes. Try again in 15 minutes." on every door. The same limit applies on the wp-login.php code screen. An authenticator code is accepted once: the same code, or an earlier one, is refused after it has been used.

```bash
curl -X POST https://example.com/wp-json/buddynext/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{
    "user": "ada@example.com",
    "password": "correct horse battery staple",
    "remember": true
  }'
```

Parameters: `user` (required, email or username), `password` (required), `remember` (optional boolean, default `false`), `redirect_to` (optional URL, a declared argument on login, 2FA and register; only a same-site address is followed, and a generic page gives way to the After login setting). When the account has 2FA enabled, complete the challenge:

```bash
curl -X POST https://example.com/wp-json/buddynext/v1/auth/2fa \
  -H 'Content-Type: application/json' \
  -d '{ "twofa_token": "<token-from-login>", "code": "123456" }'
```

### Register

```bash
curl -X POST https://example.com/wp-json/buddynext/v1/auth/register \
  -H 'Content-Type: application/json' \
  -d '{
    "email": "grace@example.com",
    "user_login": "grace",
    "password": "a strong passphrase",
    "terms_agreed": true,
    "invite": "ABCD-1234"
  }'
```

Required: `email`, `password`. Optional: `user_login`, `name`, `reg_token`, `challenge_token`, `challenge_answer` (the guard bundle from `GET /auth/register/config`), `terms_agreed` (boolean, default `false`), `invite` (string, used when the community runs invite-gated or referral registration). Registration honours the site's `users_can_register` setting and the configured approval mode - when manual approval is on, the new account stays pending until an admin calls `POST /auth/approve/{id}`.

### Change password (validation envelope)

State-changing account calls send the cookie + nonce and return field-keyed 422 errors on validation failure:

```bash
curl -X POST https://example.com/wp-json/buddynext/v1/auth/change-password \
  -H 'Content-Type: application/json' \
  -H 'X-WP-Nonce: <wp_rest nonce>' \
  --cookie 'wordpress_logged_in_...=...' \
  -d '{ "current_password": "old-pass", "new_password": "new-pass-8+chars" }'
```

```json
{
  "code": "rest_invalid_param",
  "message": "Current password does not match.",
  "data": {
    "status": 422,
    "fields": { "current_password": "Current password does not match." }
  }
}
```

### Where login and sign-up send the member (`redirect_to`)

`POST /auth/login`, `POST /auth/2fa` and `POST /auth/register` answer with a `redirect_to` the client should open next. One rule picks it, on the login page, in the app and for a signed-in member who opens a Log in link:

- A specific page wins: a Space, a post, a profile, any page the member was heading to. The value must be on your own site (`wp_validate_redirect()`); an off-site or malformed value is dropped and the owner's **After login** setting is used.
- A generic return (the home page, or the activity, people, spaces, notifications or messages hub) gives way to the **After login** setting. Administrators keep the page they asked for.
- `PageRouter::login_url()` and `signup_url()` build every Log in and Sign up link (theme headers, emails, the private-community gate, `wp_login_url()`). They unwrap a destination that is itself a login, sign-up, reset or `wp-login.php` URL, so `redirect_to` never nests inside `redirect_to`. The connect-app and verify screens stay real destinations.
- A member who has not finished onboarding is sent to the wizard; the page they came to reach is remembered and handed back once when they finish or skip it. A pending Space invite still comes first.
- One-shot arguments never make a return page specific. The notice, status, error and token flags BuddyNext adds to a URL (`bn_signed_in`, `bn_notice`, `bn_error`, `bn_verified`, `bn_invite` and the others in `PageRouter::ONE_SHOT_ARGS`), tracking keys (`utm_*`, `fbclid`, `gclid`, `msclkid`, `ref`) and WordPress's own one-shot keys are stripped before a remembered page is judged generic or specific. A deep link to a Space or post still wins.

## Notes

- **Stale-nonce recovery.** `GET /auth/nonce` mints a fresh `wp_rest` nonce for the current session and sends `Cache-Control: no-store`. The shared front-end REST client uses it to recover from a 403 on a stale nonce without a full page reload. It re-validates the auth cookie directly, so it never returns an anonymous nonce to a logged-in caller, and the minted nonce is usable only by the same session.
- **The password field takes the account password only.** An application password sent as `password` to `POST /auth/login` is refused like a wrong password, as `wp-login.php` refuses it. Since 1.3.5.
- **App credentials need the app turned on.** `POST /auth/login` with `issue_app_password`, `POST /auth/app-password` and `POST /auth/app-connect` answer `403 app_disabled_no_license` while `/app/config` reports `app_enabled: false` (no BuddyNext Pro, or no valid licence). Listing and revoking app passwords stay open. Since 1.3.5.
- **Some members sign in on the website.** `POST /auth/login` with `issue_app_password` answers `409 bn_second_factor`, before any session exists and without minting, for administrators and editors and for members whose second factor comes from BuddyNext, Two Factor, Wordfence Login Security, WP 2FA, Solid Security, Simba (AIOS) two-factor or Shield, and every member of a site running miniOrange or Loginizer two-factor. For any other plugin, use the filter or turn password sign-in off. Filter: `buddynext_app_password_requires_interactive` (`$needs`, `$user`). A role that must enrol a second factor (`buddynext_2fa_required`) also signs in on the website. BuddyNext's own second factor still answers with its challenge. An app sign-in creates no web session or cookie, answers a minting failure with its error, sends a minted credential `no-store`, and a blank login or password answers the same 401 as a wrong one. Sign-in counts failures only, for every login on the route: 30 per IP address (filter `buddynext_auth_rate_limit`, action `login_ip`) and 5 per login as typed (action `login`) in 15 minutes, answering `429`. A success never counts and clears the typed login only, so members behind one address cannot lock each other out, and an account that exists and one that does not answer alike. A login that core would rewrite (HTML entities, percent octets) or that is over 100 characters answers the same `401 rest_login_failed` as a wrong password, before any account lookup.
- **2FA login is a two-step flow.** `POST /auth/login` does not always return a session - if the account has 2FA on, it returns a `twofa_token`. The client then calls `POST /auth/2fa` (TOTP/backup code) or requests an email code first via `POST /auth/2fa/email-code`. Build clients to expect either outcome.
- **Re-authentication on sensitive 2FA changes.** Disabling 2FA and regenerating backup codes both require the account `password` in the request body, not just an active session.
- **Free vs Pro.** All routes on this page are part of Free (`buddynext/v1`). Pro adds its own account-scoped routes under `buddynext-pro/v1` (billing, subscriptions, push preferences) - see REST: Pro namespace (24-rest-pro).

## Two-step sign-in on other forms

BuddyNext's two-step check follows the core-team Two Factor plugin: it runs on WordPress's `wp_login` action, which every form that signs in with `wp_signon()` fires (wp-login.php, WooCommerce My Account, most social logins). For a member with two-step on, the session token that sign-in just issued is destroyed, its auth cookies are taken back (including any already queued on the response) and the member goes to BuddyNext's code screen. On wp-login.php the code form is shown in place; on any other form the member is redirected to `wp-login.php?action=bn_2fa` with a single-use ticket and the original `redirect_to`. A valid code issues the real session and redirects to `redirect_to` (validated with `wp_validate_redirect()`). A request that cannot show a screen (AJAX, REST, XML-RPC) is refused with `409 bn_second_factor` instead of a redirect. Flows that do not fire `wp_login`, such as a direct `wp_set_auth_cookie()` or a user-switching plugin, are left alone, as Two Factor leaves them. A member changing their own password stays signed in.
