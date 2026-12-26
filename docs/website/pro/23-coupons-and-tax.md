# Coupons and Tax

BuddyNext Pro lets you run discount codes and apply a flat tax to membership purchases. Both are worked out by BuddyNext itself before any payment gateway is called, so a coupon or tax line produces the same final charge whichever gateway a member uses, and both appear as clear lines on the member's checkout and invoice.

![The Monetization section, where coupons have their own tab and tax settings have the Tax and invoices tab](../images/admin-coupons.webp)

![The member-facing pricing page; a coupon's discount and any tax show on the order summary at checkout](../images/membership-pricing.webp)

> **Before you start:** Coupons and tax come with BuddyNext Pro. You need Pro active and the Monetization layer turned on (Settings > Features, "Memberships & monetization"). Both are configured in the Monetization section: coupons on the **Coupons** tab, and your business details, tax settings and rates on the **Tax and invoices** tab. Neither is on Paywall, which is about the upgrade prompt.

## Why use it

Discounts and tax are the two most common things owners need on top of a plain price. A coupon runs a launch offer, rewards a group, or wins back a lapsing member. Tax keeps you compliant where you have to charge it, and shows members a price they can trust.

Because BuddyNext computes both before calling the gateway, you get one consistent behaviour across every gateway you offer - the discount and the tax are BuddyNext's, not Stripe's or PayPal's, so switching gateway never changes the maths. The member sees the discount and the tax spelled out, and the gateway is charged the final figure.

## Coupons

A coupon is a code a member enters at checkout to reduce the price. You create and manage codes on the **Coupons** tab, which is its own screen under Monetization because the list grows.

### Create a coupon

![The Add a coupon form with Plan scope set to the Pro plan as a removable chip, and a search field to add another plan by name](../images/pro-coupon-plan-search.webp)

*Plan scope is a plan search: pick a plan and it becomes a chip. Leave it empty for every paid plan.*


Each coupon has these settings:

| Setting | What it does | Default |
|---|---|---|
| Code | The code the member types. Case-insensitive: it is saved in capitals, so "save20" and "SAVE20" are the same code. | (empty - required) |
| Discount | Type (Percent (%) or Fixed amount) and the Amount. | Percent, 10 |
| Redemptions | Tick "Limit how many times this coupon can be used" and enter a number to cap total uses across all members. Leave it unticked for unlimited. | Unlimited |
| Discount applies to | Which payments of a renewing plan get the discount: **First payment only**, **A number of payments** (type how many, up to 60), or **Every payment**. | First payment only |
| Per member | "Each member can use this coupon once". A member who has used the code sees "You have already used this coupon." On for a new coupon; coupons made before 1.3.5 keep it off until you tick it. | On |
| Expires | An optional date after which the code stops working. Leave blank for no expiry. | (none) |
| Plan scope | Which plans the code applies to. Leave it empty to apply to every paid plan, or search for a plan by name and pick it to limit the code to those plans; each pick becomes a chip you can remove. Archived plans are marked. The search stays quick however many plans you have. | All paid plans |
| Active | "Coupon can be used": whether the code can be used right now. Uncheck to switch a code off without deleting it. | On |

The Coupons table lists each code with its discount, scope (All plans or Specific plans), how many times it has been redeemed against its limit, its expiry, and whether it is active. Edit changes a code in place, so its redemption history is kept. Delete removes a code permanently.

### Which payments the discount covers

"A number of payments" counts payments, not months: 3 payments is 3 months on a monthly plan and 3 years on a yearly plan. The first payment counts. A free trial does not, so a coupon for 3 payments after a 14-day trial discounts the three payments that follow the trial.

What the member agreed to at checkout is kept with their membership:

- **Editing, switching off or deleting the coupon** changes nothing for members who already used it. It only decides who can use it next.
- **Changing plan** takes the payments that are left along, when the coupon also covers the new plan. When it does not, the order summary says that the discount ends with the change before the member pays.
- **Cancelling** ends the discount. Joining again later starts at the normal price.

The order summary says what each payment costs before the member pays, for example "$5.00 for each of the first 3 payments. Then $10.00 every month." The same line, with the date the full price starts, shows on the member's Settings > Membership page and beside the member in your Subscriptions list. The renewal reminder email gives the amount that will really be charged, and each renewal invoice shows the discount.

### How members use a coupon

At checkout, a member enters the code. If it is valid - active, not expired, within its redemption limit, and in scope for the plan they are buying - the discount is applied to the price and the reduced amount carries through to the gateway. An invalid or out-of-scope code is not applied: the member sees the normal price and a message saying what is wrong (for example "That coupon has reached its redemption limit."). The coupon field is marked as invalid, so a screen reader announces the error on the field.

> **Note:** A money coupon cannot reduce a Gamification Points redemption. Points are not a cash rail, so a percentage or fixed amount-off has nothing to come out of. Coupons apply to money purchases (Stripe, PayPal). See Payment Gateways.

## Tax

Tax adds the tax that applies to the buyer's region at checkout, one line per tax, and prints the same lines on the receipt email and the invoice. It is built to be simple to run, not to be a full tax engine.

### Business details

![The Business details card on the Tax and invoices tab, with business name, address, country, tax registration number, email, phone and logo](../images/pro-tax-invoices.webp)

*Monetization > Tax and invoices: the business details printed on every invoice, shared with Learnomy and ConnectPress.*


The **Business details** card on the **Tax and invoices** tab is the seller block printed at the top of every invoice:

| Setting | What it does |
|---|---|
| Business name | Printed as the seller. Blank uses the site title. |
| Address | Your registered address, one line per row. |
| Country | Where your business is registered. Decides the EU reverse charge (below). Blank uses WooCommerce's store country when WooCommerce is active. |
| Tax registration number | Your VAT, GST or sales tax number. Printed on invoices and receipt emails whenever tax is charged or a reverse charge applies. |
| Email, Phone | Contact lines on the invoice. Email blank uses the site admin email. |
| Logo | Printed on the invoice. Blank uses the logo from Appearance. |

Learnomy and ConnectPress read the same business details and tax rates. When either is active the tab says so: a change here changes their invoices too.

### Configure tax

![The Tax card with the shared-rates switch, Enable tax, default rate and tax name, and the Country and state rates table where British Columbia is GST 5% plus PST 7%](../images/pro-tax-rates.webp)

*The Tax card and the Country and state rates table, where a region can hold several taxes.*


| Setting | What it does | Default |
|---|---|---|
| Use different rates for memberships | Shown when another plugin shares the site's tax rates. Ticked, the settings and rates on this tab apply to memberships only. | Off |
| Enable tax | "Charge tax at checkout". While off, no tax is applied or shown. | Off |
| Default rate (%) | Charged where no country or state rate applies. 0 to 100. | 0 |
| Tax name | The name of the default tax, for example VAT. | Tax |
| Prices include tax | Ticked, the tax is the part of the plan price already shown; unticked, tax is added on top. | Off |

**Country and state rates.** Add a rate for a country, or for a state or province in it, picked from lists by name. A region can charge several taxes: add a row per tax with its name and rate, for example GST 5% and PST 7% for British Columbia. Tick **Compound** only where the law charges a tax on the price plus the taxes before it. For a region you do not tax, add one tax at 0%: buyers there pay no tax, whatever your default rate. Edit changes a region's taxes in place; Delete removes the region.

A buyer's rate is chosen in this order: the state rate, then the country rate, then the default rate.

### What the buyer sees

- **Country and state.** When you have country or state rates, or your business is in the EU, the order summary asks for the billing country from the full list. A country with state rates asks for the state from that country's full list, labelled the way the country says it ("Province" in Canada). A state without its own rate pays the country rate.
- **Buying for a business?** A tick box opens Company and Tax number fields. The tax number is saved and printed on the invoice. An EU VAT number is also checked (see Reverse charge below); a number from outside the EU is saved as entered and never checked.
- **Each tax on its own line.** 100.00 in British Columbia shows GST (5%) 5.00 and PST (7%) 7.00, 112.00 in all. Stripe and PayPal show the same taxes by name on their payment page; the amount charged is the one total BuddyNext worked out.

### Billing details

![The Billing details section under Settings > Membership with name, company, country, address, province and postal code](../images/pro-billing-details.webp)

*Settings > Membership > Billing details, as a member sees it.*


A member's billing details (name, company, address, email, phone, tax number) are saved once on their account and prefilled at the next checkout. Members edit them in **Settings > Membership > Billing details**; you edit them on the WordPress user screen. The keys are WooCommerce's own, so a site running WooCommerce shares one copy. Changes apply to new invoices only.

The card shows only to members who can be billed: someone who already holds an invoice, or any member while you sell a paid plan and a payment gateway is on. On a site with free plans only, members never see it. Company and tax number are asked for only while tax is on, the same as **Buying for a business?** at checkout; a number saved earlier is kept. Developers can change who sees the card with the `buddynext_pro_billing_details_applies` filter, and `GET /buddynext-pro/v1/me/billing-details` returns `applies` and `business_fields` so an app shows the same card.

The personal data export lists the saved billing details, and each invoice lists the details printed on it. The eraser removes the saved details; invoices keep the copy they were issued with as financial records, and the eraser says so.

### Reverse charge and tax-exempt buyers

- **Reverse charge (EU).** When your business country is in the EU and a buyer in a different EU country gives a VAT number that checks out, no VAT is charged. The invoice and receipt say "Reverse charge: VAT to be accounted for by the customer" with their number. A buyer with no number, in your own country, or outside the EU pays tax as usual.
- **How the VAT number is checked.** First on the page, with no call: spaces, dots and dashes are ignored, the number must start with the buyer's billing country (Greece is EL) and match that country's VAT format. A number that fails shows "The VAT number is not valid, so tax is charged." while the buyer types. A well-formed number is shown as the reverse charge with "Your VAT number is checked when you pay." When the buyer pays, BuddyNext asks the EU's free VIES service whether the number is registered (a wait of up to 10 seconds). The answer is kept for 24 hours per number; a failed call is kept for 1 minute, so a retry does not wait again. This is the only call your site makes to an outside service for tax. A number VIES says is not registered is charged VAT. If VIES is down or too slow the sale is never blocked: the reverse charge is allowed and the number is recorded as **Not verified**. The order page has a **VAT number** row with the number, the result (Valid, Not valid, tax charged, or Not verified) and the time of the check, so you can check it yourself before you file. The result is kept on the invoice and renewals keep it.
- **Tax-exempt buyers.** Tick **Tax exempt** on a member's edit screen (or the WordPress user screen) for a charity, school or other buyer you hold an exemption for. They pay no tax and the invoice says "Tax exempt".

Renewals keep the treatment and the taxes the member signed up with.

### The invoice

The member's **View invoice** link opens the invoice page in the same tab. It is the document: seller, Billed to, one line per tax, totals, and the reverse-charge or exempt note. **Print or save as PDF** uses the browser's print dialog with a print layout; the Back and Print buttons are left out of the printout. A site that wants its own PDF can supply one with the `buddynextpro_invoice_pdf` filter.

Every invoice freezes the buyer and seller details at the moment of payment, so editing a profile or the business details never rewrites an issued invoice.

### Orders, corrections and the tax report

![An order page showing the sale with GST and PST on their own lines, the billed-to block, and the View invoice, Refund and Edit billing details buttons](../images/pro-order-page.webp)

*An order page: the sale, the billing details it was paid with, and the buttons to view the invoice, refund or edit billing details.*

![The Tax report view under Subscriptions, one row per region and tax with orders, net sales, tax charged, tax refunded and tax due](../images/pro-tax-report.webp)

*Subscriptions > Tax report: tax by region and tax for the period, with a CSV export.*


- **Orders.** Each row shows one line per tax and its region. Click the invoice number to open the order: the sale, each tax, Billed to, View invoice and Refund.
- **Edit billing details.** On an order, correct the name, address or tax number printed on the invoice. The amount and tax never change. The invoice then shows "Revised" with the date, and the order lists who made each correction and when.
- **Tax report.** Monetization > Subscriptions > **Tax report** sums the tax for a period by region and tax: orders, net sales, tax charged, tax refunded and tax due. Test orders are left out; reverse-charge and exempt sales are listed with no tax. **Export CSV** gives one row per sale with these columns: Invoice, Date, Customer, Company, Tax number, Country, State, Net, one column per tax, Tax, Total, Refunded, Tax refunded, Currency, Status, Revised.

### How tax is charged

BuddyNext works out the tax and the total itself, and every gateway is charged that one number. Stripe, PayPal, the Test sandbox and an offline order all charge the total the order summary showed; no gateway adds its own tax.

- **Renewals keep the tax they signed up with.** Each order stores its taxes, whether prices included tax, the billing country and state, and any reverse charge or exemption. A later change to your rates applies to new purchases only.
- **Stripe subscriptions started before 1.3.3** keep the Stripe tax rate they were created with.
- **Offline orders** you record on the Add order screen split the amount received into price and tax at the rate checkout would charge.
- **Refunds** give back each tax in proportion.
- **Upgrading from an earlier version.** Your tax settings and country rates carry over the first time the Tax and invoices tab or a checkout reads them. If another plugin had already set different shared rates, memberships keep yours ("Use different rates for memberships" is ticked) and a notice asks you to review them.

> **Note:** This is a deliberately simple tax. EU VAT numbers are checked with VIES as described above; other tax numbers are not checked, and no provider's tax service is called. A developer can change the rate for some buyers with the `buddynextpro_tax_rate` filter, or supply a list of taxes with the `buddynextpro_tax_components` filter - see the developer guide.

> **Note:** For a three-decimal currency such as KWD, amounts are charged in steps of 0.010, as Stripe does.

## How a member experiences it

1. The member picks a plan and reaches checkout.
2. If they have a code, they enter it and the discount is applied to the price.
3. If tax is enabled, a labelled tax line is added on the discounted amount.
4. The gateway is charged the final figure, and both the discount and the tax appear on the member's invoice in their Settings → Membership area.

## Good to know

- **One consistent result across gateways.** Because BuddyNext computes the discount and tax before the gateway is called, the same code and the same tax rate produce the same final charge on Stripe, PayPal, or any other gateway.
- **PayPal and coupons on renewing plans.** On a plan that renews, PayPal takes a coupon only when it covers **every payment** and leaves something to pay. It cannot take a coupon on the first payment or on a number of payments. The order summary says so as soon as the coupon is applied: the PayPal button is switched off with the reason under it, and removing the coupon gives it back. Card payment is not affected, and neither are one-time plans. Tax added on top works on PayPal renewing plans since 1.3.3: the subscription is created at the price with tax.
- **Coupons switch off without deleting.** Uncheck Active to pause a code and keep its redemption history; delete only when you want it gone for good.
- **Max redemptions is a total.** It counts every use of the code across your whole community. To limit each member, tick "Each member can use this coupon once".
- **Tax follows the discount.** Tax is always calculated on the post-discount price, never the list price.
- **Both show on the invoice.** The discount and each tax appear on the invoice the member can print or save as PDF (see Membership Plans).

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
