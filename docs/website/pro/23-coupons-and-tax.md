# Coupons and Tax

BuddyNext Pro lets you run discount codes and apply a flat tax to membership purchases. Both are worked out by BuddyNext itself before any payment gateway is called, so a coupon or tax line produces the same final charge whichever gateway a member uses, and both appear as clear lines on the member's checkout and invoice.

![The Monetization section, where coupons have their own tab and tax settings sit with the payment gateways](../images/admin-coupons.webp)

![The member-facing pricing page; a coupon's discount and any tax show on the order summary at checkout](../images/membership-pricing.webp)

> **Before you start:** Coupons and tax come with BuddyNext Pro. You need Pro active and the Monetization layer turned on (Settings > Features, "Memberships & monetization"). Both are configured in the Monetization section, but on two different tabs: coupons have their own **Coupons** tab, and tax settings live on the **Payment Gateways** tab. Neither is on Paywall, which is about the upgrade prompt.

## Why use it

Discounts and tax are the two most common things owners need on top of a plain price. A coupon runs a launch offer, rewards a group, or wins back a lapsing member. Tax keeps you compliant where you have to charge it, and shows members a price they can trust.

Because BuddyNext computes both before calling the gateway, you get one consistent behaviour across every gateway you offer - the discount and the tax are BuddyNext's, not Stripe's or PayPal's, so switching gateway never changes the maths. The member sees the discount and the tax spelled out, and the gateway is charged the final figure.

## Coupons

A coupon is a code a member enters at checkout to reduce the price. You create and manage codes on the **Coupons** tab, which is its own screen under Monetization because the list grows.

### Create a coupon

Each coupon has these settings:

| Setting | What it does | Default |
|---|---|---|
| Code | The code the member types. Case-insensitive: it is saved in capitals, so "save20" and "SAVE20" are the same code. | (empty - required) |
| Discount | Type (Percent (%) or Fixed amount) and the Amount. | Percent, 10 |
| Redemptions | Tick "Limit how many times this coupon can be used" and enter a number to cap total uses across all members. Leave it unticked for unlimited. | Unlimited |
| Expires | An optional date after which the code stops working. Leave blank for no expiry. | (none) |
| Plan scope | Which plans the code applies to. Leave every plan unchecked to apply it to all paid plans, or tick specific plans to limit it to those. | All plans |
| Active | "Coupon can be used": whether the code can be used right now. Uncheck to switch a code off without deleting it. | On |

The Coupons table lists each code with its discount, scope (All plans or Specific plans), how many times it has been redeemed against its limit, its expiry, and whether it is active. Edit changes a code in place, so its redemption history is kept. Delete removes a code permanently.

### How members use a coupon

At checkout, a member enters the code. If it is valid - active, not expired, within its redemption limit, and in scope for the plan they are buying - the discount is applied to the price and the reduced amount carries through to the gateway. An invalid or out-of-scope code is not applied: the member sees the normal price and a message saying what is wrong (for example "That coupon has reached its redemption limit."). The coupon field is marked as invalid, so a screen reader announces the error on the field.

> **Note:** A money coupon cannot reduce a Gamification Points redemption. Points are not a cash rail, so a percentage or fixed amount-off has nothing to come out of. Coupons apply to money purchases (Stripe, PayPal). See Payment Gateways.

## Tax

Tax adds a flat charge on top of the plan price at checkout, shown as its own labelled line. It is designed to be simple to run, not to be a full tax engine.

### Configure tax

The Tax section on the **Payment Gateways** tab has these settings:

| Setting | What it does | Default |
|---|---|---|
| Enable tax | "Apply a flat tax at checkout". While off, no tax is applied or shown. | Off |
| Default rate (%) | The site-wide tax percentage applied when no country or state rate matches. 0 to 100. | 0 |
| Label | The name the tax line shows, for example VAT or GST. | Tax |
| Prices include tax | "Plan prices already contain tax (inclusive)". Ticked, the tax is the part of the price already shown; unticked, tax is added on top. | Off (exclusive) |
| Add country or state rate | Optional rates for a country or for a state in it. Enter a two-letter Country code (for example US), an optional State code (for example CA), a Rate % from 0 to 100, and an optional Label. A blank label uses the default label. Saved with the rest of the tax form; the Country and state rates table below it lists them, each with Delete. To charge two taxes in one region (Canada's GST 5% and PST 7% in British Columbia), add the region twice with a different label for each; each label is used once per region. To change a rate, delete it and add it again. | (none) |

When you have added at least one country or state rate, the order summary shows members a Billing country field listing those countries plus "Another country", which uses the default rate. Checkout only accepts a country from that list.

### State and province rates

Some countries charge a different rate per state or province. Add a state rate with the country code and the state code, for example US and CA for California. A buyer's rate is chosen in this order:

1. the state rate, when the buyer picked that state;
2. the country rate, for the rest of that country (add one, for example US at 0, if buyers elsewhere in the country should not pay the site default);
3. the site default rate, for every other country.

When a country has state rates, choosing it on the order summary shows a State or province field with the states you set rates for and "Elsewhere in" that country. The member must choose one before paying. Countries without state rates never ask for a state.

The country and state a member picks are kept with that order only, for its tax record and its renewals. They are not saved on the member's profile. Administrators see them on the Orders screen and in the CSV export, and a member's personal data export includes them.

Tax is applied to the price after any coupon discount, so a member who uses a code is taxed on the discounted amount, not the original. The tax line shows on the checkout summary, the receipt email and the printable invoice, under the label you set. With **Prices include tax** on, the line reads "Includes VAT" (or your label), so Subtotal, the tax and Total still add up for the reader.

### How tax is charged

BuddyNext works out the tax and the total itself, and every gateway is charged that one number. Stripe, PayPal, the Test sandbox and an offline order all charge the total the order summary showed; no gateway adds its own tax. That is why the total a member sees is exactly what they pay, whichever gateway they choose.

- **Renewals keep the tax they signed up with.** Each order stores its rate, label, whether prices included tax, and the billing country and state. Every renewal is split into price and tax with those stored values, on every gateway, so a later change to your rates or to "Prices include tax" applies to new purchases only. Existing subscribers renew at the tax they agreed to.
- **Stripe subscriptions started before 1.3.3** keep the Stripe tax rate they were created with. They renew as before, and their renewal orders show the tax at that rate.
- **Offline orders** you record on the Add order screen split the amount received into price and tax at the rate checkout would charge (pick the member's billing region when you have country or state rates).
- **Refunds** give back tax in proportion. The CSV export of orders has a "Tax refunded" column, plus "Tax included in price", "Billing country" and "Billing state", so you can file tax per country and state.

- **Several taxes on one sale.** When a region has two or more rates (GST and PST), each is worked out on the price after any coupon and rounded once, and the tax line is their sum, labelled with both names ("GST + PST"). On a 100.00 plan in British Columbia that is 5.00 GST and 7.00 PST, 112.00 in all. Each order stores the amount of every tax beside the total, refunds give back each one in proportion, and renewals keep the taxes the member signed up with.

> **Note:** This is a deliberately simple tax. It does not validate VAT IDs or call a provider's tax service. If you need a different rate for some buyers, your site's developer can change it with the `buddynextpro_tax_rate` filter, or supply a list of taxes (a county and city rate, or a tax charged on top of another) with the `buddynextpro_tax_components` filter - see the developer guide.

> **Note:** Order amounts are stored with two decimal places. For a three-decimal currency such as KWD the third decimal is rounded off (BuddyNext and Stripe both charge these currencies in steps of 0.010).

## How a member experiences it

1. The member picks a plan and reaches checkout.
2. If they have a code, they enter it and the discount is applied to the price.
3. If tax is enabled, a labelled tax line is added on the discounted amount.
4. The gateway is charged the final figure, and both the discount and the tax appear on the member's invoice in their Settings → Membership area.

## Good to know

- **One consistent result across gateways.** Because BuddyNext computes the discount and tax before the gateway is called, the same code and the same tax rate produce the same final charge on Stripe, PayPal, or any other gateway.
- **PayPal and coupons on renewing plans.** PayPal cannot discount only the first payment of a renewing plan, so it cannot take a coupon on a plan that renews. The order summary says so as soon as the coupon is applied: the PayPal button is switched off with the reason under it, and removing the coupon gives it back. Card payment is not affected, and neither are one-time plans. Tax added on top works on PayPal renewing plans since 1.3.3: the subscription is created at the price with tax.
- **Coupons switch off without deleting.** Uncheck Active to pause a code and keep its redemption history; delete only when you want it gone for good.
- **Redemption limits are total, not per member.** Max redemptions counts every use of the code across your whole community.
- **Tax follows the discount.** Tax is always calculated on the post-discount price, never the list price.
- **Both show on the invoice.** The discount and the tax line appear on the printable invoice the member can save or print (see Membership Plans).

## Free vs Pro

Coupons and tax are part of BuddyNext Pro's Monetization layer. BuddyNext Free has no checkout, so it has no discount or tax layer. Within Pro, both apply to money purchases through any connected gateway. See Membership Plans for plans and invoices, Payment Gateways for the gateways they apply to, and Stripe Payments for the Stripe setup.

## Requirements

- BuddyNext Pro active alongside BuddyNext, with the Monetization layer turned on.
- At least one paid membership plan for a coupon to discount or tax to apply to.
- A connected payment gateway to take the final charge (see Payment Gateways).

## Related

- [Membership Plans](01-membership-plans.md) - the plans a coupon discounts or tax applies to.
- [Payment Gateways](22-payment-gateways.md) - the gateways the final amount is charged through.
- [Stripe Payments](03-stripe-payments.md) - the Stripe setup that takes the charge.
