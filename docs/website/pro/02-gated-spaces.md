# Gating Spaces Behind a Membership

A gated space is a space only members on a particular plan can join. When someone without the right membership tries to enter, BuddyNext shows a paywall - a friendly upgrade prompt with your call to action - instead of letting them in.

![A gated space as a member without the plan sees it: the space header, then "This space is available to members only" with the plan it needs and a See plans button](../images/space-gated.webp)

![The Monetization > Paywall tab where the upgrade prompt for gated spaces is configured](../images/admin-paywall.webp)

> **Before you start:** Gated spaces come with BuddyNext Pro and build on Membership Plans. You need BuddyNext Pro active and at least one membership plan set up before you can gate a space. To sell access through checkout you also need a payment gateway connected (see Membership Plans).

## Why use it

Open spaces help members find each other. Gated spaces let you give paying members something special the rest of the community cannot get, which is one of the clearest reasons for someone to upgrade.

Use a gated space when you want:

- A members-only area - a mastermind, a paid course cohort, a VIP lounge - that only subscribers of a specific plan can enter.
- A reason to upgrade that members can see. The paywall on a locked space is the most direct nudge you have: a member who wants in is one click from your pricing page.
- One purchase that unlocks several premium spaces at once, by selling a plan that carries the **All members-only spaces** perk.

For the member, a gated space is a clear boundary: this is part of what your membership includes. For you, it is access control that looks after itself - once a space requires a plan, every join attempt is checked automatically, on the website and in any connected app, with no per-member work.

## How it works

### What gates a space

A space is gated when you tie it to one or more membership plans. Any member holding one of those plans can join it. For example, a space opened by both your Basic and Premium plans can be joined by Basic members and Premium members alike, while a space opened only by Premium is Premium-only.

This works both ways: one plan can unlock several spaces, and one space can be opened by several plans. You set the same relationship from either direction (see Setting it up), and the two screens always agree.

When a space is gated:

- A member on any of the plans that open it (or on a plan that grants the All members-only spaces perk) can join normally.
- A member without any of them is blocked, and the join is never recorded.

The All members-only spaces perk is the all-access pass. A plan that grants it lets its subscribers into any gated space, whatever specific plans each space asks for. Use it when you want one plan to unlock everything, instead of listing spaces on the plan.

A member holds one paid plan at a time. If you sell a Space's plan on its own, buying it replaces the member's current plan, so they keep only what the new plan includes. To let members keep their plan and add a Space, put that Space on the plans they already buy, or use the All members-only spaces perk.

Only the Paywall and plan screens change which plans open a Space. A Space owner or moderator editing the Space cannot add, change or remove its plan.

### What a blocked member sees

When a logged-in member who lacks access opens a gated space, BuddyNext shows the paywall in place of the space content: a heading ("This space is available to members only."), your description, and an upgrade button. Unless you set a CTA URL, the upgrade button needs a payment gateway switched on; without one the member sees "Membership purchase is not configured yet. Please check back soon." instead. When a space is opened by more than one plan, the prompt names them cheapest-first (for example "Available on Basic or Premium"), so the member sees the most affordable way in. A member who already holds any plan that opens the space - or an all-access plan - is never shown the paywall. The button points to the call-to-action link you set. With no link set, it goes to the plan's own page when one plan is on offer, Unlisted plans included, or to your pricing page when several listed plans are. A hidden Unlisted plan is not named or linked while a listed plan opens the same space. When none of the space's plans can be bought, only a listed all-access plan can stand in; otherwise there is no button. The same paywall content is also returned through the API when a join is declined, so a headless or third-party front end can show its own version.


### Where a gated space shows up

A space that needs a plan keeps its content and its member list to people the plan admits, everywhere, not only on the space page:

- **Member list.** The space's member list (the Members page, the app and the leaderboard) is shown only to people who may read the space. A guest or a member without the plan gets a "not allowed" answer.
- **Feeds.** Posts from a gated space do not appear in the site-wide activity feed, Explore or the hashtag feeds for people who have not joined it. A member who joined it and still holds the plan sees them in their own feed. If the plan lapses, the member stays on the member list but the space's posts leave their feed and the space page shows the paywall, until they renew. New posts in the space do not notify them either.
- **Events (with Eventonomy 2.0).** An event open only to the space's members shows a preview to someone without the plan. The preview uses the space's own wording: "This event is for (space name) members", your paywall description, and your paywall button. With no CTA URL set, the button is **See plans** when the site can sell a plan, and there is no button when it cannot. A member whose plan lapsed sees "Your membership has ended" with **Renew membership**. A secret space shows no preview.
- **The way back.** A member who goes from the space or an event to buy a plan gets a **Continue where you left off** button on the purchase confirmation, which returns them to that page.
- **Search.** A member who holds the plan but has not joined still finds the space's posts through search.

## Setting it up (for owners)

Gating a space is a two-part setup: mark the space as gated, then configure the paywall prompt members see.

### Step 1: Choose which plans open the space

You can set this from either direction - both edit the same relationship, so whichever you use, the other screen shows the result.

**From the space (Monetization > Paywall).** Below the paywall prompt settings you'll find the space gate: pick a space, then tick every plan that should open it (a space can list more than one), and select **Apply gate**. To open a space back up, clear all the plans and apply. Spaces that are already gated are marked in the picker. The picker shows 50 spaces at a time with a **search box** next to it - on a community with hundreds or thousands of spaces, search rather than scroll. The table of already-gated spaces below is paginated, showing the page you are on and the total number of gated spaces.

**From the plan (Monetization > Plans > Edit).** Each plan's edit screen has a **Spaces this plan unlocks** field: search for a space by name and add it as a chip; the members on that plan can then enter it. Adding a space that is currently open warns you first, since it puts that space behind the plan. When the plan carries the **All members-only spaces** perk, this field is turned off (the plan already opens every gated space) and your existing choices are kept.

Once a space is linked to the plans you want, everything else - the join check, the paywall, and the per-space settings row on the Paywall tab - works automatically.

One limitation to know about:

- Gated spaces are not visually badged. A space set to Secret cannot show the upgrade prompt to people who cannot see it, and the picker marks it as such. A space does not show a lock icon or "members only" label in space directories or listings. The gate is enforced when someone tries to join, and the paywall appears when a blocked member opens the space, but there is no badge marking the space as gated from the outside.

### Step 2: Configure the paywall prompt

Open BuddyNext in wp-admin, go to the Monetization section, and choose the Paywall tab. Here you set the upgrade prompt members see when they hit a gated space.

#### Global defaults

These apply to every gated space unless a space overrides them.

| Setting | What it does | Default |
|---|---|---|
| CTA URL | Where the upgrade button points: your own pricing page, a WooCommerce product, or any checkout URL. Leave blank to link the plan that opens the space or the membership pricing page, or no button at all when nothing that opens it is on sale. | (empty) |
| Button label | The text on the upgrade button. | See plans |
| Description | The copy shown under the paywall heading. | (empty) |
| Show annual savings badge | Shows members how much they save by paying annually, on the pricing page. | On |

#### Per-space overrides

Below the global defaults, the Paywall tab lists every gated space with the plans that open it and its own CTA URL, Button label, and Description fields. Fill any of these to override the global default for that one space; leave them blank to inherit the global values. This lets you point each premium space at a different upgrade page or word its prompt differently while keeping one shared default for the rest.


> **Tip:** Set a sensible CTA URL and description in the global defaults first - usually a link to your pricing page. Then add a per-space override only where a particular space needs its own wording or destination.

## Good to know

- The gate works everywhere. Once a space is gated, the join check runs on the website and in any connected app alike. A blocked member is never added, even from an app.
- Access can come from a plan or the all-access perk. A member gets in if they are on the plan the space requires, or if their active plan grants the All members-only spaces perk.
- Losing the subscription re-locks the space. When a subscription expires or is revoked, access is removed and the member can no longer enter the gated space.
- The paywall handles half-finished setups gracefully. A CTA URL you set always gets a button. With no CTA URL, the button appears only when a payment gateway is switched on and a plan that opens the space can be bought. Otherwise the prompt says "Membership purchase is not configured yet. Please check back soon." rather than failing - so a partial setup never breaks the page.
- No badge yet. Because gated spaces are not marked in directories, tell members which spaces are premium in your space description or pricing copy until a visible badge ships.

## Free vs Pro

Gating spaces behind a membership, the paywall prompt, and the per-space override settings are all BuddyNext Pro and depend on Membership Plans. BuddyNext Free has open and request-to-join spaces but no membership-based gating.

Within Pro, both linking a space to a plan and the paywall prompt are managed from the admin Paywall tab. A visible badge on gated spaces is planned but not part of the current release.

## What changed in 1.3.1

- **See plans.** An open Space that needs a paid plan offers **See plans** to a signed-in member who does not have the plan, in the Spaces directory, on the Space and on its event teasers.
- **One card on the Space page.** The page of such a Space shows a single card naming the plan, to guests and non-members alike, instead of a private-Space card under the paywall. Below it the Space's upcoming event teasers are listed.
- **A plan can stop members creating Spaces.** Each plan has a **Can create Spaces** perk, on for every existing plan. When it is off, the member sees the plan's own message and upgrade link instead of a refusal.

## What changed in 1.3.0

- A guest or a free member who opens a plan-gated space sees the plan prompt and a button to the pricing page (a guest also sees Log in).
- The prompt and its pricing button need a payment gateway switched on. Without one, a guest or free member sees "Membership purchase is not configured yet. Please check back soon." and no button (unless you set a CTA URL).
- A post in the space does not notify a member whose plan has ended.
- An event preview for a plan-gated space uses the space's membership wording, and a buyer gets a way back to the page they came from.

## Related

- [Membership Plans](01-membership-plans.md) - define the plans a gated space can require.
- [Content Protection](04-content-protection.md) - lock individual posts with the same memberships.
- [Spaces Overview](../spaces/01-spaces-overview.md) - how spaces work before you gate one.
- [Stripe Payments](03-stripe-payments.md) - take payment when a member hits the paywall.
