# REST: Pro namespace

The Pro plugin registers its own REST namespace, `buddynext-pro/v1`, with over 70 registered routes (across the controllers under `includes/`) and growing - read `/wp-json/buddynext-pro/v1` on a live install rather than trusting a count in prose. This page is the route reference for developers building on the Pro surfaces: membership and billing, analytics, drip and broadcast campaigns, member labels and plans, moderation rules, AI assistance, scheduled posts, push, saved searches, Learnomy course links, and the realtime + payment-gateway (Stripe / PayPal) webhook endpoints.

![The Pro admin settings backed by the buddynext-pro/v1 REST routes documented here](../images/admin-general.webp)

![The BuddyNext admin dashboard the Pro REST namespace populates and reads](../images/admin-overview.webp)

## Contract

`buddynext-pro/v1` follows the same envelope, error shape, pagination, and `wp_rest` nonce rules as Free - see the REST contract page (14-rest-contract) for the cross-surface conventions, and REST: Auth and Account (21-rest-auth-account) for the auth flows. Pro-specific points:

- **The namespace is `buddynext-pro/v1`**, not `buddynext/v1`. All paths below are prefixed with `/wp-json/buddynext-pro/v1`.
- **Most routes are admin- or owner-gated.** Campaign, moderation-rule, label-admin, analytics-overview, and AI-classify routes require an admin capability. Member-scoped routes (anything under `/me/...`, own subscriptions, saved searches, push) require login. A few are public reads.
- **The payment-webhook routes are open at the permission layer but signed at the payload layer:** `/stripe/membership-webhook` and `/paypal/membership-webhook` register `permission_callback => __return_true` and are authorised entirely by verifying the provider's signature on the payload. `/realtime/auth` is login-gated and additionally enforces per-channel access. See the highlight below - "open" does not mean "unauthenticated trust".

Source of truth: the controllers under `includes/` in the Pro plugin - grep `register_rest_route(` for the `buddynext-pro/v1` namespace.

## Open-but-signed routes (read this first)

| Method | Path | Permission gate | How it is actually authorised |
|---|---|---|---|
| POST | `/stripe/membership-webhook` | `none` (public) | Verifies the `Stripe-Signature` header against the configured webhook secret via `\Stripe\Webhook::constructEvent()`; rejects with `stripe_invalid_signature` on mismatch and `stripe_webhook_secret_missing` when no secret is set. Registered by `Payments/Gateways/Stripe/StripeGateway::register_webhook_route()`; certain invoice event types are delegated internally to `Stripe/WebhookController`'s dispatch logic rather than being a separate route. |
| POST | `/paypal/membership-webhook` | `none` (public) | The membership gateway's PayPal webhook receiver; verifies the event via PayPal's `verify-webhook-signature` API before processing. Handled in `Payments/Gateways/PayPal/PayPalGateway`. |
| POST | `/realtime/auth` | `require_logged_in` | Mints a Soketi/Pusher channel auth signature `key:hmac_sha256(socket_id:channel, secret)` - but only after confirming the current user may access the requested private channel. Handled in `Realtime/AuthController`. |

`/stripe/membership-webhook` has no WordPress capability check because Stripe calls it server-to-server with no session; its trust comes entirely from the HMAC signature on the payload. `/realtime/auth` is login-gated and additionally enforces per-channel access before returning the signature, so a logged-in user cannot subscribe to a channel they are not entitled to.

## Routes by domain

### Membership: plans, checkout, subscriptions

Plans are the membership plans. Plan CRUD lives under `/tiers`; the buyer-facing checkout flow (plan list, gateway list, checkout, quote) lives under `/membership/*` in `Membership/CheckoutController`; subscriptions and the billing portal live in `Membership/Controllers/SubscriptionsController`.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/tiers` | Public (GET) / Admin (POST) | List plans in your plan order; create a plan. GET query: `status` (`current` for every plan not archived, `active`, `unlisted`, `inactive`, `archived` or `all`, the default) `search` (name contains), `page` and `per_page` (1-100, default 100); the response is the array of plans, with `X-WP-Total` and `X-WP-TotalPages` headers (a page past the last returns `400 rest_post_invalid_page_number`, as core routes do); the public sees only active plans whatever the filter. POST body: `slug` and `name` (required), `description`, `sort_order`, `price`, `billing_type` (`recurring`, `one_time`), `billing_interval` (`month`, `year`, `once`), `annual_price`, `annual_enabled`, `trial_days`, `is_free`, `points_price`, `status`, `entitlements` (by key, see `/admin/plan-features`; a wrong key or value returns `400`) and `space_ids` (every Space the plan opens). |
| GET, PUT, DELETE | `/tiers/{id}` | Public (GET) / Admin (PUT, DELETE) | Get a plan (an administrator also gets `space_ids`); change a plan, with the same body as POST except `slug`, where what you leave out stays as it is; delete a plan. |
| GET | `/membership/plans` | Public | List purchasable plans. Since 1.2.4 each plan also carries the viewer's state: `owned` (they have access now, including a cancelled plan until it ends), `access_until` (UTC ISO 8601, `null` for lifetime or not owned) and `can_purchase` (`buyable` and not owned). Logged out, `owned` is always `false`. |
| GET | `/membership/gateways` | Public | List enabled payment gateways. |
| POST | `/membership/checkout` | Logged in | Start a checkout for a plan (`plan_id`, optional `gateway`, `mode`, `coupon`, `country`, `state`). `country` must be one the order summary offers (`422 invalid_country`); in a country with state tax rates `state` is required: a ruled state code or `-` for elsewhere in that country (`422 state_required` / `invalid_state`). Buying a plan the member still has (active, trialing, past due, or cancelled before its end date) returns `409 already_has_access` with `data.access_until`; the one exception is switching between a plan's monthly and annual prices while still billing. |
| GET | `/membership/checkout-nonce` | Public | Mint a checkout CSRF nonce for an anonymous visitor. Public by design: a nonce is session-bound CSRF protection, not a secret, and anonymous checkout (which registers the account on submit) needs to work while logged out. |
| POST | `/membership/register` | Public | Register + buy in one call, for the native app's paid-signup funnel where `/membership/checkout` (which requires a session) has no account to attach to. Re-dispatches into Free's `POST /auth/register` first - so the spam guard, registration policy, approval hold, 2FA, and session issuer all still run with no second copy - then hands the new member to the same `run_checkout()` the web form uses. Body: `plan_id` (required), optional `gateway`, `mode`. |
| POST | `/membership/quote` | Logged in | Return a price quote (subtotal, tax, discount, total) for a plan without charging. Optional `coupon`, `country`, `state`, `plan_interval`. Adds `tax_inclusive`, `tax_line_label` ("VAT" or "Includes VAT"), `recurring_total` and, in `order`, `countries` and `states` (country code => its ruled state codes). Without a state it prices the country rate. |
| POST | `/me/billing-portal` | Logged in | Create a billing-portal session for the current user. Optional body: `return_url`. |
| GET | `/me/subscriptions` | Logged in | Current user's subscriptions. Each row carries a `capabilities` block - see below. |
| POST | `/me/subscriptions/{id}/cancel` | Logged in | Cancel one of the current user's subscriptions. |
| GET | `/me/plan-change/quote` | Logged in | Price a plan change (upgrade/downgrade proration) for the caller's own subscription. Body/query: `plan_id`. Distinct from `/membership/quote`, which prices a NEW purchase, not a change to an existing subscription. |
| POST | `/me/plan-change` | Logged in | Move the caller's own subscription onto a different plan. Body: `plan_id` (required), `plan_interval` (`month` / `year`, default `month` - honoured only when the target plan sells that interval). |
| GET | `/users/{id}/subscriptions` | Admin | A user's subscription history. |
| GET | `/membership/overview` | Admin | The numbers on Membership > Subscriptions, read-only (since 1.3.1): `plans` (each `{ id, name, active_members }`), `paying_members`, `mrr` and `received_last_30_days` (both an object of amounts keyed by currency). The `buddynext-membership/get-overview` ability runs this route. |
| POST | `/users/{id}/subscriptions` | Admin | Grant a member a plan (a comp). Body: `tier_id` (required), `expires_at`. Goes through the same subscription-creation path as a paid checkout with source `manual`. |
| POST | `/users/{id}/subscriptions/{sub_id}/cancel` | Admin | End one of a member's subscriptions now: the payment provider is told to stop charging, access closes, nothing is refunded. |
| GET | `/me/invoices` | Logged in | The caller's billing history, newest first. Query: `cursor`, `per_page` (default 20, max 50). Returns `{ items, next_cursor, total }`. |
| GET | `/me/invoices/{id}` | Logged in | One of the caller's invoices with the amount, tax and discount lines; `404 bnpro_invoice_not_found` for anyone else's. |

Every invoice carries `is_test` (true for an order placed through the Test gateway, which took no money) and `test_note` (the translated label to show beside its amount, `''` for a real payment). Show the note wherever the order's amount appears; never present a test order as a payment.

#### The `capabilities` block on `/me/subscriptions`

Every row carries `capabilities`, and **any client rendering a membership control should read it
rather than deriving the rules again**. That is not style advice: the same rules exist in the
cancel endpoint, the plan-change service and the gateway registry, and every time a surface has
re-derived them it has drifted - a Cancel button that 409'd on click, a Switch button that worked
for a member billed by WooCommerce.

The response is a bare array (typed `MySubscription[]` by the mobile app), so the block is a key on
each element rather than a sibling of the list; wrapping the list would break every installed copy.

| Key | Type | Means |
|---|---|---|
| `can_buy` | bool | The **site** has something for sale. The one site-level answer in the block, so it is identical on every row. False on a free-only site or one whose gateway was never credentialed - render no Buy CTA at all rather than a link to an empty pricing page. |
| `can_change` | bool | This member may move to another plan. False for anything billed elsewhere. |
| `can_cancel` | bool | The cancel endpoint will accept. When false, `reason` says why. |
| `can_update_payment` | bool | `POST /me/billing-portal` will return somewhere to go - a minted provider portal, or the partner's own account page. **False for a comped member and for Offline**, both of which have an active subscription and no billing to manage. |
| `billed_by` | string | `gateway` (billed here), `external` (billed by a connected system), `manual` (comped), `none` (no subscription). |
| `source` | string | Raw source slug, e.g. `stripe`, `woocommerce`. For logic, prefer `billed_by`. |
| `source_label` | string | The system's own spelling, for display: `WooCommerce`, not `Woocommerce`. |
| `manage_url` | string | Where an externally-billed member manages their billing. **May be empty** - a source with nowhere to send them. Show the explanation without a link; a wrong link is worse than none. |
| `reason` | string | Member-facing, already translated. Non-empty whenever a control is missing. |

Two rules that make the difference between a correct client and a plausible one:

- **If a control is hidden, show `reason`.** Silence reads as a broken screen. The string is the
  same sentence the endpoint would return if the member forced the request, so the explanation and
  the refusal cannot describe different rules.
- **Never infer one key from another.** `can_update_payment` is the clearest case: Offline is
  `billed_by: gateway` and still has no portal, so `billed_by === 'gateway'` is not a substitute.

### Membership screens for administrators

The buttons of the Membership screens as routes, since 1.3.5, while Monetization is on. Lists send `X-WP-Total`. Times are UTC.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/admin/plan-features` | Admin (`manage_options`) | Every key `entitlements` takes: `key`, `label`, `about`, `group`, `type` (`boolean`, `number`, `list`), `max` and `choices`. |
| GET | `/admin/subscriptions` | Admin (`manage_options`) | Every member's subscriptions, newest first. Query: `plan_id`, `status`, `search`, `page`, `per_page` (1-100). |
| POST | `/admin/subscriptions/{id}/end-date` | Admin (`manage_options`) | Move the day a subscription ends or renews. Body: `days` (1-3650) or `date` (`Y-m-d`, site time zone), one of the two. The next charge at the payment provider moves too. |
| GET, POST | `/admin/orders` | Admin (`manage_options`) | List orders (query: `status`, `search`, `page`, `per_page`); record a payment received outside the site (`user_id`, `plan_id`, `amount`, `reference`, optional `billing_region`), which puts the member on the plan and emails the receipt. The same member, plan, amount and reference again within 10 minutes is refused with 409. |
| GET | `/admin/billing-export` | Admin (`manage_options`) | CSV text of `what` (`subscriptions` or `orders`), 500 rows a page. Send `next_offset` back as `offset` while `has_more` is true. |
| GET, DELETE | `/admin/billing-alerts` | Admin (`manage_options`) | Members a provider still charges, and refunds that fit no order; clear one list (`kind`: `still_charged` or `refunds`; `through` is required for refunds). |
| GET, POST | `/admin/coupons` | Admin (`manage_options`) | List coupons; create one (`code`, `type`, `value`, optional `plan_ids`, `max_redemptions`, `expires_on`, `active`). |
| PUT, DELETE | `/admin/coupons/{id}` | Admin (`manage_options`) | Change a coupon, where what you leave out stays; delete it. |
| PUT | `/admin/spaces/{id}/plans` | Admin (`manage_options`) | Set which plans open a Space (`plans`: plan slugs, empty for none). |
| GET, PUT, DELETE | `/admin/tax-rates` | Admin (`manage_options`) | List rates; set the taxes of a `region` (`DE` or `US:CA`; `taxes`: `name`, `rate`, `compound`), replacing what it had; delete a region's rate. |
| POST | `/admin/pricing-page/restore` | Admin (`manage_options`) | Put the plans block back on the pricing page when its text has none. |
| GET, PUT | `/admin/plans/{id}/courses` | Admin (`manage_options`) | With Learnomy: the courses and Learnomy Space a plan gives (`course_ids`, `learnomy_space_id`). Current members get them only with `give_to_current_members`. |

### Member plans vs labels

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/labels` | Mixed (GET public / POST admin) | List member labels; create a label. |
| GET, PUT, DELETE | `/labels/{id}` | Mixed (GET public / PUT, DELETE admin `manage_options`) | Get, update, or delete a label. |
| GET | `/users/{user_id}/labels` | Public | Get a user's labels. |
| POST, DELETE | `/users/{user_id}/labels/{slug}` | Admin (`manage_options`) | Assign / unassign a label to a user. |

The `labels` array on a member's profile payload carries `slug`, `name`, `color`, `icon`, `text_color` and `icon_svg`. `text_color` is the readable text colour for the chip (empty when the label has no colour). `icon_svg` is the icon markup, empty when the icon slug is not a real icon. A client can draw the same chip the server draws from these two fields.

### Admin member search

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/admin/plan-space-search` | Admin (`manage_options`) | Space typeahead for the plan editor's "Spaces this plan unlocks" field. Query: `q` (required, at least 2 characters); returns at most 10 rows. |
| GET | `/admin/member-search` | Admin (`manage_options`) | Member lookup for the wp-admin "Add order" screen. Query: `q` (required). A search-and-return-matches picker rather than a `<select>` of every member, which would ship tens of megabytes of markup on a large community. |

### Analytics

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/analytics/overview` | Admin | Site DAU/WAU/MAU + growth. |
| GET | `/analytics/content/top` | Admin | Top content by engagement. Query: `object_type` (default `post`), `limit` (default 10), `from`. |
| GET | `/analytics/members/top` | Admin | Top members by activity. Query: `limit` (default 10), `from`. |
| GET | `/analytics/spaces/{space_id}/health` | Admin or space moderator | Space health metrics. Query: `window_days` (default 30). Site admins and owners/moderators of that space (`buddynext-moderate-space`) pass. |
| GET | `/analytics/me/profile-views` | Logged in | Current user's own profile-view data. Query: `window_days` (default 30), `page`, `per_page`. |
| GET | `/analytics/users/{user_id}/profile-views` | Admin | Any user's profile-view data. Same query as the own-views route. |
| GET | `/analytics/cohorts` | Admin | Retention cohort data. Query: `start`, `period` (`day`, `week`, `month`; default `week`), `count` (default 8). |
| GET | `/analytics/funnel` | Admin | Conversion-funnel data. Query: `start`, `end`. |

### Drip sequences

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/drip-sequences` | Admin | List drip sequences; create one. Body: `name`, `trigger` (`user_register`, `onboarding_completed` or `manual`), `enabled`. |
| GET, PUT, DELETE | `/drip-sequences/{id}` | Admin | Get, update, delete a drip sequence. |
| POST | `/drip-sequences/{id}/steps` | Admin | Add a step to a sequence. |
| PUT | `/drip-sequences/{id}/steps/{index}` | Admin | Update a step at a given index. Body: `subject`, `body_html`, `delay_days`, `template_slug`. |
| DELETE | `/drip-sequences/{id}/steps/{index}` | Admin | Remove one step from a sequence. |
| POST | `/drip-sequences/{id}/enroll` | Admin | Enroll a user in a sequence. |

### Broadcasts

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/broadcasts` | Admin | List broadcast campaigns (`X-WP-Total` has the count); create one. Body: `name`, `subject`, `body_html`, `segment_filter` (object), `scheduled_at`. |
| GET, PUT, DELETE | `/broadcasts/{id}` | Admin | Get, update, or delete a broadcast. |
| POST | `/broadcasts/{id}/dispatch` | Admin | Send a broadcast now. |
| POST | `/broadcasts/{id}/cancel` | Admin | Cancel a broadcast that is queued or mid-send. |
| GET | `/broadcasts/{id}/stats` | Admin | Delivery / engagement stats for a broadcast. |
| GET | `/broadcasts/{id}/preview` | Admin | Render a preview of the broadcast. |
| POST | `/broadcasts/{id}/test-send` | Admin | Send a test copy of the broadcast. |

### Email preferences

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/me/email-preferences` | Logged in | Read and update the current user's email unsubscribe settings. Body: `unsubscribed_all_broadcasts` (boolean). |

### Moderation rules and AI

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/mod-rules` | Admin | List moderation rules; create one. Body: `name`, `rule_type` (`keyword_block`, `link_block`, `rate_limit` or `threshold_remove`), `config` (object), `priority` (integer). |
| GET, PUT, DELETE | `/mod-rules/{id}` | Admin | Get, update, delete a rule. |
| POST | `/mod-rules/{id}/toggle` | Admin | Toggle a rule's enabled state. |
| GET | `/mod-rules/defaults` | Admin | List the built-in default rule definitions. |
| PUT | `/mod-rules/defaults/{id}` | Admin | Update a built-in default rule (id is a slug). |
| POST | `/moderation/bulk` | Admin | Run a bulk moderation action. Body: `action` (`dismiss`, `remove`, `warn`, `suspend`) and `ids` (required), `reason`, `duration_days` (default 7), `hide_content` (default true). |
| GET | `/moderation/bulk/{batch_id}` | Admin | Poll the status of a bulk moderation batch. |
| POST | `/ai/classify` | Admin | Classify content (moderation signal). Registered only while the `ai-moderation` feature is on. |
| POST | `/ai/reply-suggestions` | Commenter | AI smart-reply suggestions for a thread. Body: `post_id`, optional `parent_comment_id` (reply under that comment) and `count`. Registered only while the `ai` feature is on. Answers 409 `bnpro_ai_feature_off` when smart replies are switched off and 409 `bnpro_ai_not_available` when there is no AI provider. |
| POST | `/ai/write` | Poster | Help me write. Body: `mode` (`ideas`, `improve`, `shorten` or `friendlier`), optional `draft` and `space_id`. Only the first 2,000 characters of the draft are used. Counts against the per-member and site daily limits. Registered only while the `ai` feature is on. Answers 409 `bnpro_ai_feature_off` or `bnpro_ai_not_available`, as above. |
| GET | `/ai/usage` | Admin | AI requests for the site: today against the site daily limit, and per day for the last `days` (1 to 30, default 30). |

### Scheduled posts

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST, DELETE | `/posts/{id}/schedule` | Post owner | Schedule a post; DELETE unschedules it. |
| GET | `/me/scheduled-posts` | Logged in | Current user's scheduled posts. |
| GET | `/posts/scheduled` | Admin | All scheduled posts across the site. |

### Admin: scheduled posts, reactions and AI

Since 1.3.5, each while its feature is on.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/admin/scheduled-posts` | Admin (`manage_options`) | Every member's scheduled posts, the next one first. |
| POST | `/admin/scheduled-posts/{id}/cancel` | Admin (`manage_options`) | Stop a post; it becomes its author's draft and the author is told. |
| POST | `/admin/scheduled-posts/{id}/publish` | Admin (`manage_options`) | Publish a post now. |
| POST | `/admin/scheduled-posts/publish-due` | Admin (`manage_options`) | Publish every post whose time has passed. |
| GET, POST | `/admin/reactions` | Admin (`manage_options`) | List the reactions the site added; add one (`slug` of a Fluent emoji, `label`). |
| PUT | `/admin/reactions/order` | Admin (`manage_options`) | Put them in order (`slugs`). |
| DELETE | `/admin/reactions/{slug}` | Admin (`manage_options`) | Remove one, with every use of it. |
| POST | `/admin/ai/test` | Admin (`manage_options`) | Ask the AI service for one tiny answer: `text` and `embeddings`, each `ok` and `message`. |
| POST | `/admin/ai/review-reports` | Admin (`manage_options`) | Start the AI review of waiting reports; `409` when it is off. |

### Push notifications

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/me/push-tokens` | Logged in | List and register the current user's device tokens. Body for POST: `token` (required), `platform` (`web`, `ios`, `android`; default `web`), `device_label`. |
| DELETE | `/me/push-tokens/{id}` | Logged in | Delete a push token. |
| POST | `/me/push-tokens/test` | Admin | Send a test push notification. |
| GET, PUT | `/me/push-prefs` | Logged in | Read and update push notification preferences. |

### Saved searches

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET, POST | `/me/saved-searches` | Logged in | List and create saved searches. |
| GET, PUT, DELETE | `/me/saved-searches/{id}` | Logged in | Get, update, or delete a saved search. |
| POST | `/me/saved-searches/{id}/run` | Logged in | Execute a saved search. |

Errors carry an HTTP status: `404 buddynextpro_not_found` for a search that does not exist, `403 buddynextpro_forbidden` for one that belongs to someone else, `400` for an empty name (`buddynextpro_invalid_name`) or one over 120 characters (`buddynextpro_name_too_long`), and `409` when the member has reached the per-member limit. A storage failure answers `500`.

### Profile field conditional logic

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/profile-conditions` | Public | Every field's show/hide rule (`field_id`, `field_key`, `condition {key, kind, op, values}`, `summary`). Rules that no longer apply are left out for visitors; administrators also get them with a `problem`. Read-only; rules are edited in the Profile Fields screen. See [Conditional Logic for Profile Fields](../pro/27-conditional-profile-fields.md). |

### Learnomy course links

Course-space linking for the Learnomy integration (`Integrations/Learnomy/LearnomyLinkController`). Registered only when Learnomy is active.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/learnomy-link/spaces` | Logged in | List communities the caller can link a course to: private or secret communities they own (every private or secret community for an administrator) that are not already linked, plus any open community the `buddynext_pro_learnomy_link_allow_open` filter allows for this object. Query: `q`, `type` and `id` (the course, Learnomy Space or cohort being linked). |
| GET | `/learnomy-link` | Logged in | List the communities linked to a course, cohort or Learnomy Space (query `type` and `id`, both required). Only communities the caller can manage are returned. |
| POST | `/learnomy-link` | Logged in | Link a community to a course, cohort or Learnomy Space and back-fill its members (body `bn_space_id`, `type`, `id`, all required). |
| POST | `/learnomy-link/create` | Administrator | Create a new private community space named after the course or Learnomy Space, link it and backfill the current members (body `type`, `id`; `409` when already linked; requires the create capability). |
| DELETE | `/learnomy-link/{space}` | Logged in | Remove the link for a community. The caller must be able to manage that community. Managing the community is enough, because removing a link grants nothing. |

Error responses on `/learnomy-link`:

| Status | When |
|---|---|
| `401` | The caller is not logged in. |
| `403` | The caller cannot manage the community (POST, DELETE), or is not the course's author, the cohort's instructor, the Learnomy Space's owner or an administrator (GET, POST). Managing the community alone never allows linking. |
| `400` | The type is not supported (`space` needs Learnomy Pro), or the community is open. Only a private or secret community can be linked. |
| `409` | The course, cohort or Learnomy Space already feeds another community. Unlink it there first. |

### Eventonomy bridge: events

The member/space Events surface for the native app (`Integrations/Eventonomy/EventsRestController`), mirroring what the profile/space Events tabs render server-side so web and app draw the same buckets from the same `EventBuckets` source. BN-namespaced (`buddynext-pro/v1`) deliberately, not eventonomy-pro's BuddyPress-only `eventonomy/v1/member-events` route, which never registers without BuddyPress. Registered only when Eventonomy is active. Routes are public at the permission layer; privacy is enforced inside `EventBuckets` by viewer id (owner-only buckets self-hide for other viewers), matching the tab behaviour.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/events/member/{id}` | Public (privacy in handler) | A member's event buckets (upcoming/past, hosting/attending). Query: `bucket`, `page`, `per_page` (default 12). |
| GET | `/events/space/{id}` | Public (privacy in handler) | A space's linked events. |
| GET | `/events/{id}/rsvp` | Public | Read the caller's RSVP state for one event. |
| POST | `/events/{id}/rsvp` | Logged in | Set the caller's RSVP. Body: `action` (`going`, `maybe`, `retract`; required). |
| GET | `/events/headcounts` | Public | Batch RSVP headcounts for a set of event ids. Query: `ids` (required). |
| POST | `/spaces/{space_id}/events/link` | Logged in | Link an existing event to a space. Body: `event` (required). |
| POST | `/spaces/{space_id}/events/{event_id}/unbind` | Logged in | Remove an event's link to a space. |

### Realtime and payment webhooks

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/realtime/auth` | Logged in (+ per-channel check) | Mint a realtime channel auth signature. Body: `socket_id`, `channel_name`. See open-but-signed above. |
| POST | `/realtime/test-connection` | Admin | Test the realtime connection. |
| POST | `/stripe/membership-webhook` | Public (signature-verified) | Membership gateway Stripe webhook receiver (`Payments/Gateways/Stripe/StripeGateway`). See open-but-signed above. |
| POST | `/paypal/membership-webhook` | Public (signature-verified) | Membership gateway PayPal webhook receiver (`Payments/Gateways/PayPal/PayPalGateway`). |

## Example: create a checkout session

```bash
curl -X POST https://example.com/wp-json/buddynext-pro/v1/membership/checkout \
  -H 'Content-Type: application/json' \
  -H 'X-WP-Nonce: <wp_rest nonce>' \
  --cookie 'wordpress_logged_in_...=...' \
  -d '{ "plan_id": 12, "gateway": "stripe" }'
```

The handler (`Membership/CheckoutController::handle_checkout`) takes a required `plan_id` (plus optional `gateway`, `mode`, `coupon`, `country`, `state`) and returns a gateway checkout URL for the current user to redirect to. After payment, the gateway calls back into its membership webhook (`POST /stripe/membership-webhook` or `POST /paypal/membership-webhook`), which verifies the signature and updates the user's subscription. The user can later open the billing portal with `POST /me/billing-portal`.

## Notes

- **Mixed-permission routes.** `/tiers`, `/tiers/{id}`, and `/labels` register more than one method with different gates - the GET read is public or member-facing, the write (POST/PUT/DELETE) is admin. Treat the "Auth" column as per-method.
- **Pro requires Free.** These routes only register when Pro is active, and they read Free data (spaces, posts, follows, analytics tables) through Free services. The namespaces stay separate: Free is `buddynext/v1`, Pro is `buddynext-pro/v1`.
- **Webhook secret is a setup precondition.** `/stripe/membership-webhook` returns `stripe_webhook_secret_missing` until the Stripe webhook secret is configured in the membership settings - that is required setup, not a fault.
