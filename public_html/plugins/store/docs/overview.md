# Store

## Overview

The Store plugin (`/plugins/store/`) is the platform's commerce subsystem: products, the shopping cart, checkout, orders, coupons, subscriptions, and payment-provider integration (Stripe and PayPal). It owns every "money" surface — with the plugin inactive, the platform runs as a pure membership/content site: no cart in the header, store URLs hard-404, and tier gating falls back to its contact-us prompt.

The plugin is free for noncommercial use (`license: PolyForm-Noncommercial-1.0.0`, terms in its `LICENSE.md`); business use is covered by the Joinery Business License. A product that runs `mint_license_key_product_script` on purchase issues the buyer a license key by email, also listed with the buyer's order history on their profile.

**Owns:** `pro_products` (+ versions, groups, details), `ord_orders` / `odi_order_items`, coupon codes, product requirements, `stc_stripe_customers`.

**Pages:** three areas (plugin.json `areas`), routed in the store's `serve.php` at their internal addresses and answering at the words the site gave them: `products` (`/products`, `/products/{slug}`; fallback `shop`), `cart` (`/cart`, `/cart/checkout`, `/cart/charge`, `/cart/confirm`, `/cart/clear`; fallback `basket`) and the member's `account` (`/profile/billing`, `/profile/billing/orders`, `/profile/billing/subscriptions`, `/profile/billing/orders_recurring_action`, `/profile/billing/change-tier`). The store's own code builds these with `StoreAddress::get(area, page)`; other plugins with `PluginHelper::url('store', ...)`. `/pricing` is core's plans page; the store supplies each tier's offers to it (`TierBilling::tierOffers()`, declared in `plugin.json` under `contracts.tier_offers`, while products and subscriptions are on). The addresses below are the words a site gets when they are free. Admin pages live at `/plugins/store/admin/*`.

**Webhooks:** `/ajax/stripe_webhook` and `/ajax/paypal_subscription_webhook` (URLs registered with the payment providers; files live in `plugins/store/ajax/`). The Stripe endpoint handles `checkout.session.completed`, `customer.subscription.updated`, `customer.subscription.deleted`, `invoice.paid`, `invoice.payment_succeeded`, `invoice.payment_failed`, `charge.refunded`, `charge.dispute.created` and `charge.dispute.closed`; subscribe it to those nine in Stripe (a site on card fields, `checkout_type` `stripe_regular`, may leave out `checkout.session.completed`), on an API version older than 2025-03-31 (2020-08-27 works). Payment Settings' Run All Validations reads each mode's endpoints with that mode's key and says whether this site's URL has one, enabled, with those events and an API version the webhook can read (`StripeHelper::webhook_endpoint_report()`); a restricted key needs Webhook Endpoints: Read for it. The page's checks are `StoreValidations` (each Stripe key and endpoint, live on the live side and test on the test side whatever the session says, the signing secrets, each PayPal credential), shared with the `site_validations` agent word through core's `SiteValidations`. Every Stripe call through `StripeHelper` is retried twice when Stripe says to retry (a lock on an object another request holds, a conflict, a 5xx, a dropped connection); the library sends a retried POST with one idempotency key. Stripe never shows a signing secret again, so only a delivered event proves the saved secret matches. A live site that takes superadmin test purchases has two endpoints at the same URL, one made in the live dashboard and one in test mode, and holds both signing secrets (`stripe_endpoint_secret`, `store_stripe_endpoint_secret_test`); an event verifies against either, and a test-mode event (`livemode` false) is handled on the test side with the test keys (`TestMode::on_test_side()`). `invoice.paid` covers an invoice marked paid by hand in Stripe's dashboard, which sends no `invoice.payment_succeeded`. An invoice for an earlier period than the line is in leaves the line's state, paid or failed, since Stripe goes by the newest invoice: paid, it sends its receipt; failed, it emails nobody and sends no signal. `charge.refunded` records a refund of an order's own charge made anywhere, Stripe's dashboard included, on its order and settles what it paid for (Refunds, below); without it, the order page folds the refund in when an admin opens it, and offers to settle it. A `charge.dispute.closed` that says the dispute on an order's own charge is lost does the same. The PayPal webhook is made by hand in PayPal's developer dashboard, with these events: `BILLING.SUBSCRIPTION.*`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`, `PAYMENT.SALE.REFUNDED` and `PAYMENT.SALE.REVERSED`. `customer.subscription.updated` to `incomplete_expired` ends the line as `.deleted` does, and only one of the two sends `subscription.cancelled`.

**An event that fails, and one that comes late.** An event whose handling failed is answered 500 and is not counted as seen, so the provider sends it again (Stripe and PayPal for three days). What a handler writes is written whole before anything is announced, so a second try says nothing twice. An event is left alone when a newer one about the same subscription, invoice, dispute or refunded charge has been handled (`WebhookLog::overtaken()`): it would undo the newer one. Newer is by the provider's own time for each event, which the endpoint keeps as `event_time` in the payload it logs, not by the order they arrive in. No event brings back a line whose subscription is over.

**A provider's state on a line.** Every writer of a subscription's state (the webhooks, the daily check, a page that looks) saves through `OrderItem::save_provider_state()`, which sends `subscription.payment_recovered` once when a failed charge has been paid, whichever of them writes it first. A check saves through `save_checked_state()`, which also tells what no webhook has: the first to find a charge failed sends `subscription.payment_failed` and the buyer's email, and the first to find a subscription over settles its tier and sends its ended email. A failed charge's event that arrives after the check signals again, as each of a provider's retries does, and sends no second email. An ending is announced once: whichever save takes the line from running to over sends `subscription.cancelled` (`OrderItem::save_ended()` and `tell_ended()`), be it an event, a check or a cancel made here. A provider that cannot be asked, or answers without a state, stores nothing, and the next check asks again. A plan line that a tier change replaced takes no state from its subscription, which pays for the newer line. PayPal keeps a subscription `ACTIVE` while its payments fail; `PaypalHelper::line_state()` reads its `failed_payments_count`, so such a line is `past_due` until PayPal counts none. A subscription PayPal suspends (`SUSPENDED`, after failed payments) ends as a cancelled one does: its line gets an end time, its tier is settled and `subscription.cancelled` is sent, by the event or by the daily check. PayPal can take it up again: whichever save first records it as running takes the end time off and gives the tier back in the same write (`TierBilling::giveBackTier()`). Until then PayPal could still charge for it, so whoever must be sure it never charges again cancels a suspended one too (`OrderItem::is_suspended()`). Its buyer can as well: their subscriptions page, the apps and the admin's user page list it as suspended, with Cancel (the `with_suspended` option of `MultiOrderItem`), and `subscription_is_cancelled()` says no to it.

**A subscription bought for nothing** (a coupon took the whole price) is made at no payment provider. Its line is paid and active until it is cancelled, which ends it at once (`OrderItem::is_free_subscription()`).

**Refunds:** the order page's [refund] on a line opens `admin_order_refund`, which refunds through `OrderItem::refund_payment()` from the payment that paid that line: a subscription line from its subscription's latest invoice, any other line from the order's charge (`StripeHelper::refundable_charge_for_item()`). A test-mode line whose payment Stripe's test account no longer holds (its test data cleared, or the test keys moved to another account) cannot be refunded at Stripe: the page offers Record as refunded, or Record as ended for a subscription line, which closes it here with nothing asked of Stripe and nobody emailed (`StripeHelper::close_gone_test_payment()`), so what waits on the line, such as a hosted site's provision, is free. A live payment Stripe cannot find is an error and is never closed so. A line refunds at most its own price and what is left on that charge (`OrderItem::refundable_amount()`). A subscription line's refund can cancel the subscription at once, through the same cancel as everywhere else, which sends `subscription.cancelled`. A refused cancel is reported beside the refund, which stands. When all that was left of that payment goes back and the subscription is over, `subscription.refunded` follows, so a service paid through the period's end stops counting as paid that day (server_manager's services lines); a part refund, or a refund of a subscription that runs on, sends nothing. A line refunded in full revokes the ownerships it granted, ends what its fulfillment provider gave (an event's registration, below) and, bought once, ends the tier it gave (`OrderItem::settle_refund()`); a part refund leaves them all. Money that goes back away from this site takes the same path (`Order::money_went_back()`, from the webhooks): a refund of the order's charge in Stripe's dashboard, a chargeback lost on it, a refund or a reversal at PayPal. Settling a line whose refund only the order records writes the whole price on the line too, so what a person restores afterwards stays, whatever event comes next. The order page's own look at Stripe is a page view and settles nothing: a line it leaves unsettled (`OrderItem::refund_unsettled()`) shows [Take back what it gave]. An order's charge can pay for several lines, and a dashboard refund names none: with more than one paid one-time line, it counts for them only when it covers them all (`OrderItem::amount_given_back()`). `OrderItem::refund_in_full()` gives back all that is left of a line and cancels its subscription, for an order that will not be fulfilled. `ord_refund_amount` is the order's total refunded: its lines' recorded refunds, with the order charge's part never below what Stripe says went back on it (`Order::refresh_refund_amount()`). Stripe counts a refund and a lost chargeback apart, and `StripeHelper::amount_gone_back()` adds them: everything that acts on how much of a charge is gone asks it, and what a chargeback took cannot be refunded again. (The Stripe orders page lists Stripe's charges as Stripe states them, with its own refunded figure.) A PayPal order is refunded in PayPal, whose event names the payment; the webhook asks PayPal which order (a capture) or subscription (a sale) that was for. A refund made in Stripe's dashboard of a subscription's invoice, or a chargeback lost on one, is on no line; the subscription's own state decides its tier.

**What a refund ends.** A provider whose fulfillment gives something the store cannot take back itself also implements `FulfillmentTakesBack`: `givenBy($order_item)` names what the line still gives, and `takeBack($order_item)` ends it, inside the refund's transaction, and returns what ended with the signal to send once that is kept. event_manager's ends the registrations the line made. The refund page names what will end beside a box, ticked at first; unticked, the refund leaves it, and so does the payment provider's own event about that refund. Below it the page names what stays and until when (`staysAfter($order_item)`), such as a registration paid for again since. A subscription line's ends when its subscription has ended. The refund and what it ends are recorded in one write. When ending fails, the money that went back is still recorded, on the order where the order can say which line it was for and on the line otherwise, the page says what did not end, and the provider's event about the refund, or the order page's button, ends it.

**The refund email.** A refund made on this site sends the order's buyer one email (`RefundEmail`, template `order_refunded`): the amount, what it was for, and what ends with it, a plan included (`TierBilling::inRefundOf()` keeps the plan's own email back). It is a send-once email about the line with the key `refund:<refund id>`. The provider's event about the same refund waits until the refund is recorded and then finds nothing to do. `refund_in_full()` sends none: its caller tells the buyer.

## Key Pieces

| Piece | Role |
|-------|------|
| `includes/ShoppingCart.php` | Cart state. Session storage is plain array data only (`ShoppingCart::current()` rehydrates; mutators persist) — never a serialized object |
| `includes/TierBilling.php` | The billing half of subscription tiers: purchase-driven tier grants, upgrade options, renewal/expiry. Tiers themselves are core — see [Subscription Tiers](../../../docs/subscription_tiers.md) |
| `includes/FulfillmentRegistry.php` | Post-purchase fulfillment providers. A product carries `pro_fulfillment_provider` + `pro_fulfillment_ref`; checkout resolves the provider at charge time. A plugin offers a provider by declaring it in its `plugin.json` under `contracts` as `store.fulfillment` (`{ "key": ..., "class": ... }`, a class implementing `FulfillmentProvider`); the store declares that contract, and `store.checkout_requirement`, under `ownContracts` in its own. event_manager declares `event_registration`. A provider's `fulfill()` may return `after_purchase_message` (HTML): what the buyer is told about that line on the confirmation page and in its receipt, in place of the product's fixed message, for a purchase that needs something next (a hosting site waiting for its Linode connection says to connect first) |
| `includes/StripeHelper.php` / `PaypalHelper.php` | Payment provider clients |
| `includes/requirements/` | Product requirements (data collected from buyers at checkout) — see [Product Requirements](product_requirements.md) |
| `includes/StripeAccountIds.php` | Keeps the Stripe ids in use with the account the keys belong to — see [The Stripe account behind the ids](#the-stripe-account-behind-the-ids) |
| `data/stripe_customers_class.php` | User ↔ Stripe customer mapping (`StripeCustomer::GetForUser()`). One account has one customer: a customer found at Stripe by address is taken only by an account that confirmed the address and only when no other account has it. A changed address is passed on to the customer (`StripeHelper::on_account_updated()`, on the `account.updated` signal) |
| `includes/SubscriptionEmails.php` | Every email the store sends a subscriber about a subscription — see [Subscription emails](#subscription-emails) |
| `tasks/` | `ReconcileSubscriptions` (daily backstop against the payment providers), `SubscriptionRenewalReminders` scheduled tasks |

## Extension-Point Registrations (serve.php)

The plugin registers its providers with core registries at load time: SEO metadata (`product`), tier-gated content summary (`Products`), entity photos (`product`), the header cart menu provider, profile-dashboard sections (recent orders, subscriptions), and admin-user panels (Orders, Subscriptions).

## Checkout callers and guest checkout

Checkout page JS drives the cart and charge through `/api/v1` actions using the
browser-session credential (session cookie + the `X-Joinery-Csrf` header), the
same as the rest of the platform — see [API § Authentication](../../../docs/api.md).

Checkout does not require an account. The charge-side actions declare
`allow_guest`, so an **anonymous browser session** — a visitor with a session
cookie but no login — can complete a purchase. Guest-reachable page JS reads its
CSRF token from the `joinery_api_csrf` cookie (falling back to the
`joinery-api-csrf` meta tag) rather than the meta tag alone, because product and
checkout pages may be cached and the meta tag cannot be baked into a cached page.
Everything else stays locked down: an anonymous caller is denied by default and
reaches only the actions that opt in with `allow_guest`. See
[API § Authentication](../../../docs/api.md) for the anonymous-principal contract.

A guest's checkout makes a new account from the billing email, and a line for
somebody else makes one from theirs. Neither is mailed before the order has gone
through (paid, or completed for nothing): then the buyer gets the welcome and the
link that proves their address, and the others the link. A declined card or a
checkout that was left mails nobody (`_cart_charge_account_mail()`). Where the site
takes no sign-ups, paying is what lets these people sign in: once a payment has gone
through, the buyer and each person a line that cost money is for (`User::let_in()`). Each of them
gets the welcome, which says how to choose a password.
A free order lets nobody in, and mails its receipt alone; its buyer checks out again
with the same address as a guest (see
[Account Security](../../../docs/account_security.md), "Sign-ups are their own
switch"). Paying as an account that already exists needs that account's sign-in: the checkout page
asks for it before it offers payment, and `cart_charge` refuses a charge to an
existing account other than the one signed in. A free order completes when the
billing form posts to `/cart/charge`; a GET there persists something only when
it is a payment gateway's verified return.

**Free orders have a limit.** One costs nothing to place, and it makes an account
for, and mails, whatever addresses it names. So free orders from one network reach
at most twenty people in fifteen minutes (`ShoppingCart::FREE_ORDER_PEOPLE`,
`free_order_refusal()`): the billing address and each person a line is for, but not
a signed-in buyer whose address is proven, so a member ordering for themselves never
meets it. An address nobody has proven counts even when its account is signed in,
because a guest's checkout signs them in as the address they typed. The check comes
before any account is made. An order with something to pay is not counted.

**So do accounts nobody has paid for.** The accounts an order needs are made before
the card is charged, so a declined card leaves them. Checkouts from one network may
make 50 in an hour (`ShoppingCart::UNPAID_ACCOUNTS`); one over it is refused before
any account is made. Once an order goes through, the accounts it needed count no
more, and a second try with another card finds those of the first and makes none.

### The card form (`stripe_regular`)

The card is entered on the checkout page itself. Stripe.js turns it into a
PaymentMethod in the browser and the form posts only its id to `/cart/charge`
(`StripeHelper::output_stripe_regular_form()`); a posted token is made into a
PaymentMethod (`StripeHelper::payment_method_from_token()`). The charge then
asks whether everything can still be supplied, holding what it takes of a
limited supply until its lines are written ([The last of a limited
supply](#the-last-of-a-limited-supply)), and runs one sequence in
`cart_charge_logic`:

1. the card is saved on the buyer's Stripe customer as the card their
   invoices are charged to (`attach_card()`);
2. the one-time lines are **authorized**, not charged
   (`authorize_card_payment()`, a manually captured PaymentIntent); with a
   subscription in the cart, the authorization also covers charging the card
   again without the buyer, so the subscription is not confirmed a second time;
3. the subscription is made (off-session after step 2) and kept only when
   live: Stripe answers a declined first invoice with an `incomplete`
   subscription, not an error;
4. the authorization is **captured**, last (`capture_card_payment()`), so the
   one-time lines are paid only when the subscription went through.

Where the buyer's bank asks them to confirm a payment (3-D Secure), what was
made is kept in the session (`StripeHelper::CARD_PENDING_KEY`, for an hour)
and the buyer is sent back to `/cart/checkout`, where the card form runs the bank's
confirmation as the page loads and posts `card_payment_confirm` back to
`/cart/charge`. The checkout carries on with the same order, reading the
outcome from Stripe, provided the cart is the one it paid for. Nothing is held
for a buyer who is at their bank, so a cart whose one-time lines are only
authorized is asked again whether it can be supplied; a refusal releases the
authorization. A buyer who
never confirms is charged nothing: an authorization never captured lapses,
and an incomplete subscription expires.

A buyer who confirms and whose browser never posts back is charged by Stripe
all the same, so the stop for the bank also records the cart outside the
session (`ShoppingCart::record_payment()`, gateway `stripe_regular`, keyed by
the subscription the bank was asked about, without the client secret). When
`invoice.paid` arrives for a subscription no order line names, the webhook
completes the order from that record
(`cart_charge_complete_card_from_webhook()`), carrying on exactly as the
buyer's return would. The return and the webhook share that payment's lock
(`Order::with_payment_lock()`): whichever arrives second finds the order made,
and the buyer who comes back later is shown its receipt. A completion that
throws is emailed to the operator.

Any refusal takes back what the sequence made (an authorization released, a
subscription cancelled and its first payment refunded), records the reason on
the order, and tells the buyer what happened to their money. A take-back that
fails is emailed to the operator. The card form takes one subscription per
checkout (`ShoppingCart::card_checkout_refusal()`).

### Gateway returns

A hosted payment (a Stripe Checkout session, a PayPal order or subscription)
is paid on the gateway's page and completed later. What it was for is a
`GatewayPaymentRecord` (`gpr_gateway_payment_records`): the cart's items,
prices, coupons and billing details and who was signed in, keyed by the
gateway's reference (the Stripe session id, or the `custom_id` the PayPal order
or subscription carries), written by `ShoppingCart::record_payment()`. A
checkout page view writes none and makes nothing at a gateway; a record is
written by the buyer's own POST:

- **Stripe Checkout:** the Pay button posts `start_hosted_checkout` to
  `/cart/charge`, which checks the cart as the page did
  (`ShoppingCart::payment_start_refusal()`; a cart changed since the page was
  shown is shown again), makes the session, records it, and sends the buyer to
  Stripe's page.
- **PayPal:** the button's `createOrder` / `createSubscription` first calls
  `store/checkout_record_paypal`, which makes the same checks, records the cart
  and answers the `custom_id` (and, for a subscription, the plan).

The return (`/cart/charge?session_id=`, or PayPal's `?id=` / `?subscription=`):

1. verifies the payment with the gateway before writing anything (paid, and
   its Stripe `client_reference_id` the recorded signed-in user);
2. finds the open record by that reference, from whatever browser session it
   lands in, and checks the payment against it, since the buyer's browser is
   what asks PayPal for the payment. A PayPal order is one payment, taken (each
   capture `COMPLETED`), of the recorded cart's amount; an order whose money is
   only held, or was declined, is not a payment and the buyer is told it could
   not be verified. A PayPal subscription is `ACTIVE` (one PayPal still calls
   `APPROVED` is asked about twice more, a second apart), its plan is the
   recorded one with nothing changed for it, quantity one, starting now, for a
   recorded cart of exactly one subscription line of quantity one;
3. completes the order from the record, never from the live cart, under a lock
   on the payment reference (`Order::with_payment_lock()`), and marks the
   record completed with its order and receipt.

A record can be completed for two days (`GatewayPaymentRecord::MAX_AGE`) and
is kept a week. Only the browser session that started the payment
(`gpr_session_hash`) is acted on: a new account is signed in there and its cart
emptied of what was paid for; a return that lands in another browser session
completes the order and shows its receipt, signing nothing in and leaving that
session's cart as it is.

Stripe's `checkout.session.completed` webhook completes the order itself when
the buyer has not come back (`cart_charge_complete_from_webhook()`), with its
receipts, fulfilment and emails; the buyer's later return finds the order
complete, shows its receipt, empties the cart, and signs in the account the
completion made for a guest (the record's `made_user_id`). A paid session it
cannot complete (no open record, made for someone else, a line that no longer
loads) is kept as a paid order with no lines and emailed to the operator with
the reason. A test-mode session with no order and no checkout record here was
started by another site on the same Stripe account (each keeps a test
endpoint, and each gets every test event), so it is logged and makes nothing.

A payment that was taken but cannot be completed as recorded (billing as an
account the buyer was not signed in to when they paid, a coupon gone invalid,
an ownership conflict) keeps its order in error with the reason and the cart,
marks its record refused, and emails the operator; the refund is theirs to
decide; a PayPal payment whose amount or plan is not the record's, or that
PayPal still holds as pending, and a subscription it has not started, are kept
the same way. A payment that matches no record is emailed to the operator. The
buyer lands on `/cart/confirm`, which shows that the payment was received and
offers no second payment; a reload shows the same and emails nobody again.

The PayPal buttons send the cart hash the page was shown with, and the record
action refuses a cart changed since, before PayPal is asked for anything. A
PayPal payment is captured in the buyer's browser, and only the return
completes it: no PayPal webhook completes a one-time order.

### The last of a limited supply

`ShoppingCart::supply_refusal()` is the one question whether a cart can still
be supplied: a product sold in a limited number (`pro_max_purchase_count`), a
coupon code with a limit (`ccd_max_num_uses`), then each line's fulfillment
provider (`checkAvailability()`). The checkout
page, the start of a hosted payment and the charge ask it, always before any
money moves.

**Lines that share one supply.** A provider whose lines can draw on the same
finite supply (two tickets to one event, or a ticket and a bundle that holds
the event) also implements `FulfillmentSharedSupply`. Once each line has passed
`checkAvailability()` alone, `checkLinesTogether($lines)` is asked about all of
the provider's lines at once and answers the sentence the buyer is shown, or
null. `limitedSupplies($lines)` names what those lines take that can run out,
and how many of each (`event:34`, 2).

**Two buyers paying at once.** A purchase is counted once its lines are written,
which is after its payment, so the charge holds what its cart takes from the
question until then (`LimitedSupply::hold()`, `release()`). The question counts
what others hold as taken, and refuses the second buyer before their card is
tried: "Someone else is paying for the last of Yoga Day right now. Please try
again in a minute." Nobody waits for a hold: while there is enough for both,
both buy, and a payment that hangs holds back only its own places. A hold is a
PostgreSQL advisory lock shared by the request's connection, so it ends with
the request whatever happens to it. A cart that takes nothing limited holds
nothing. A provider counts what others hold with
`LimitedSupply::held_by_others($name)`, asked before it counts what was bought.
A free order goes through the same question and hold.

**A code with a limit.** A use is written for each line the code is for, so a
cart holds that many (`coupon:56`, 2). It is refused only when no use is left
that nobody else holds: a code for one use takes its discount off every line of
one cart. A buyer back from their bank is asked about the uses again, never
about the code's dates.

**Paid after the question.** A hosted payment (Stripe Checkout, PayPal) is paid
on the gateway's page, minutes or hours after it was asked about, and nothing is
held for it. The buyer has paid, so they keep what they bought. When that leaves
an event over its limit, `fulfill()` answers a `problem` sentence; when it leaves
a product over its `pro_max_purchase_count`, `ShoppingCart::sold_past_limit()`
does, and so it does for a code whose last use was gone by then. The store
writes them on the order (`ord_error`, shown on the Orders page) and emails them
to the operator, once per order. Nothing is refunded.

## Subscription emails

`SubscriptionEmails` (`plugins/store/includes/SubscriptionEmails.php`) is the one place the store writes to a subscriber about a subscription it bills. Each email is a template on the site's email templates page.

| When | Template | Sent from | Switch |
|---|---|---|---|
| A renewal is charged | `subscription_renewal_receipt` | the Stripe webhook's paid-invoice case | `store_renewal_receipts` |
| The buyer cancels on the Billing page | `subscription_cancelled`, naming every line the subscription pays for | `orders_recurring_action_logic` | always |
| The buyer takes a cancel back | `subscription_reactivated` | `orders_recurring_action_logic` | always |
| The subscription ends | `subscription_expired` | the Stripe webhook's `customer.subscription.deleted`; PayPal's `CANCELLED` (a cancel made at PayPal), `EXPIRED` and `SUSPENDED`; a check that finds it over before either | `store_subscription_ended_emails` |
| A charge fails | `subscription_payment_failed` | Stripe's `invoice.payment_failed`; PayPal's `PAYMENT.FAILED`; a check that finds it failed before either | always |
| A renewal is a few days off | `subscription_renewal_reminder` | the `SubscriptionRenewalReminders` task, daily | `store_renewal_reminders`: never, yearly plans only, every plan |

The three settings are on the store's settings page under Subscriptions. A tier change's emails are sent where it happens and have no switch.

**Once each.** The failed-payment and ended emails are send-once emails on the outbox, so an event and a check that find the same thing send one between them. `SubscriptionEmails::payment_failed()` writes `payment_failed:<when>` on the subscription's oldest line and sends nothing for 24 hours after one; `SubscriptionEmails::ended()` writes `ended:<subscription id>` on the line that ended, with the time after it for one PayPal suspended, which can run again and end again.

**The renewal receipt.** Stripe marks each invoice with why it was made (`billing_reason`). `subscription_cycle` is a renewal and is receipted; `subscription_create` is the first payment, which the order's own receipt covers; `subscription_update` is a plan change, receipted unless the subscription has a tier line (a tier change sends its own email). An invoice that charged nothing, or was marked paid by hand, sends nothing. The amount is the invoice's `amount_paid`, so a coupon shows. Stripe sends two events for one paid invoice; the receipt goes once because it is a send-once email on the outbox (`EmailSender::sendTemplateOnce()`, docs/email_system.md *The outbox*), about the subscription's oldest line with the key `receipt:<invoice id>`: both events pick that line and meet at its key, and only one sends. A PayPal renewal gets no receipt from the store: PayPal emails its own for every payment. With `store_renewal_receipts` on, leave the payment provider's own "successful payments" email off, or each renewal brings two.

**Several lines on one subscription.** One checkout can put several lines on one Stripe subscription (a hosted site and its services). A paid or failed invoice is applied to every current line (`StripeHelper::subscription_current_lines()`), each line's listeners hear `subscription.payment_failed` and `subscription.payment_recovered`, and the receipt and the reminder name all of them in one email.

**The reminder.** `SubscriptionEmails::remind_due()` reads the store's own lines, not the provider: an active subscription billed by Stripe or PayPal, not cancelled, whose `odi_subscription_period_end` falls within the task's `days_ahead` (7 unless set). One email per subscription, a send-once email about its oldest line with the key `renewal:<period end>` (`SubscriptionEmails::period_key()`), so each renewal is reminded once and the task's preview leaves out one already reminded. For a Stripe subscription the amount is what Stripe will charge next (`StripeHelper::upcoming_invoice_amount()`); where that cannot be read the email names no amount. A PayPal line's next payment date comes from PayPal's `RENEWED` event and from the daily `ReconcileSubscriptions` task, which copies PayPal's `next_billing_time` onto every line that is active, past due or suspended. App Store and Google Play subscriptions are not reminded; those stores tell their own buyers.

**A product that tells its buyer itself.** A fulfillment provider that implements `FulfillmentTellsBuyer` and answers true from `tellsBuyerOfEnding($order_item)` keeps the store's cancel, failed-payment and ended emails off its lines, so the buyer is told once. A failed payment on a subscription that also pays for other lines sends the store's email for those lines, with the invoice's amount. A hosted site's line does (`CustomerCloudFulfillment`): hosting's own notices cover the cancel, the grace and the shutdown, and a site that was refused, discarded or moved is told by that flow. A line that grants a tier gets its ended email from `TierBilling::tellTierEnded()`, when the tier ended or dropped. A line already recorded as ended when the provider's ended event arrives gets none: a cancel at once, a refund, or a site refused or discarded on this site told the buyer, or the check that recorded it did.

An email that fails never undoes the payment, the cancel or the ending it reports. A receipt or reminder that could not be sent waits on the outbox for its retries; one that fails for good is tried again by the next daily run (a reminder; a receipt has no next pass).

## Test mode

Every test-or-live choice the store makes (the Stripe and PayPal keys, the
webhook ids, the coupon list and test-card notice on cart and checkout)
asks `StripeHelper::isTestMode()`, which is the core `TestMode::active()`.
Two things turn it on: the site's `debug` setting, for every visitor, and
a superadmin's own browser session, from **Admin → System → Test Mode**
(`/test_mode`). The session switch lets a live site take a test purchase
while every other visitor pays for real; a banner on every page shows it
is on, with a Turn off button, and it ends at sign-out. An order paid in
test mode carries `ord_test_mode`, and a hosted site bought in it is named
with `test_` at the cloud and mail providers. Code acting on something that
lives on the test side, such as a test-mode order's subscription, runs it
inside `TestMode::on_test_side()`, which turns test mode on for that call
alone, whatever the session and the setting say.

## Activation

`activate.php` is idempotent and self-guarded. It backfills `stc_stripe_customers` from the pre-extraction user columns and product fulfillment columns where those still exist, claims the plugin's scheduled-task rows, and drops the superseded columns. On upgrade, `update_database` runs a one-time auto-activation: the store activates when the install shows store evidence (product/order rows, or a Stripe/PayPal key configured); a store-less install stays inactive. It runs only on the upgrade where the store first registers as a plugin; on a site that already had the store as a plugin, whether it is on is left to the operator.

Settings keep their pre-extraction core names (`products_active`, `checkout_type`, `stripe_api_key`, ...) via the per-setting `legacy_core: true` flag in `plugin.json`. Declaring them there is also what puts them on **Admin → Settings → Plugin Settings**; the payment credentials additionally appear on the store's own Payment Settings tab, which wraps them with live connection tests.

## How a cart line gets its price

A cart line is a **product version, a quantity, and the form data the buyer's
submission produced**. Every price on the receipt comes out of that tuple, and
this is the whole of it.

### Price resolution

`Product::get_price($version, $form_data)` answers in one of three ways:

- **The version's own price** (`prv_version_price`) — the ordinary case. The
  version also carries the recurrence: a `prv_price_type` of `day`, `week`,
  `month` or `year` makes the line a subscription.
- **A price carried in the line's form data** — a version with
  `prv_price_type = 'user'` reads `user_price_override` from the form data
  rather than from the version row. That is how a line can cost something the
  product row could not know in advance. The version's optional
  `prv_min_price` and `prv_max_price` bound that amount: `get_price()` and the
  product page's `validate_form()` both refuse an amount outside them, with
  wording that names the range ("Enter an amount from $5 to $500"). A version
  with neither takes any amount above zero. The range is set in the version
  editor, which shows the two fields only when Pricing is "User Chooses", and
  stays editable after orders reference the version.
- **An amount the buyer typed** — the optional-donation product prices itself
  from `user_price` (`Product::is_optional_donation()`) and shows no fixed
  price in listings.

On the product page a user-priced version gets an **Amount to pay** box, its
range as help text and its length sized to the maximum (10 characters with no
maximum). A product with several versions lists a user-priced one in the
version dropdown as "you choose the amount", and the dropdown reveals the box
(`visibility_rules`) only while such a version is picked; a fixed-price pick
needs no amount and drops any typed one. The cart shows the typed amount as
**Amount**, and the optional donation as **Donation Amount** on the donation
line only.

Because the price lives in the form data, **coupon repricing is free of side
effects**: `ShoppingCart::update_items_for_coupon()` re-calls `get_price()`
with the persisted form data and derives the same number, with no lookup and
no second call to anything external. `ShoppingCart::add_coupon()` refuses a
code that no line in the cart accepts (neither global nor tied to a product in
it), so a cart never shows a code beside an unchanged total. A code a visitor
types and one in a `?coupon=` link are tried the same way: twenty wrong ones from
one network in fifteen minutes (`ShoppingCart::WRONG_CODES`) and none is looked up
until the wait is over, so codes cannot be found by trying them.

### The version's Stripe price

A version's Stripe price id (`prv_stripe_price_id`, or `prv_stripe_price_id_test`
in test mode) is the plan's price: a tier change, the billing page and the
Stripe webhook read it back to know what a subscription bills at.
`StripeHelper::get_or_create_price($version)` finds or creates it at the
version's own amount (`prv_version_price`), interval and trial, and stores it.
Called with any other amount (a coupon-discounted or buyer-priced line), it
finds or creates a Stripe price at that amount for that one charge and never
writes the version.

### The Stripe account behind the ids

Every Stripe id the site keeps (`pro_stripe_product_id`, `prv_stripe_price_id`,
`stc_customer_id`, the `store_stripe_portal_configuration_*` settings, and the
`_test` one of each) is known only to the Stripe account that made it.
`StripeAccountIds::settle()` runs before one is used: when a mode's keys belong
to another account than the ids in use, it files those ids under their own
account in `ski_stripe_kept_ids` and puts back any kept for the new one.
While Stripe does not answer whose keys they are, a kept id is still used and no
new one is made. Whatever has no id in the new account gets one at its next checkout, so a site's
Stripe account is changed by saving the new keys, and going back finds the old
account's products and customers. Subscriptions do not move: one started in an
account is billed there, and the site reaches it only with that account's keys.

The settings `store_stripe_account_live` and `_test` record the account the ids
in use belong to and a fingerprint of the key it was read with, so Stripe is
asked once for each key. With ids in use and no account on record, Stripe is
asked about the newest of each kind with the new key: when its account knows none
of them, they are filed under `unknown` and the new account starts with its own
(the account that made them has them back when its key is entered);
otherwise they stay and that account is recorded. A restricted key has to be able to read its account;
one that may not leaves the ids as they are and says so in the error log.

### Requirement-contributed companion lines

A product requirement may contribute **additional cart lines whose price it
derives server-side, from the buyer's validated answers, at the moment the
item is added to the cart**. `AbstractProductRequirement::extra_cart_lines(
$form_data, $product)` returns `['product_id' => int, 'form_data' => array]`
entries, and `product_logic` adds each one beside the parent line (resolving
the companion product's active version when the requirement did not name one).

Two examples of the same shape: a buyer who enters a donation amount gets the
site's donation product as a second line; a buyer who asks for a managed
domain gets a "Domain registration (1 year)" line priced at the live registrar
quote their name came back with (see
[Server Manager](../../server_manager/docs/overview.md)).

The scope is deliberately narrow:

- **Not a parent-price modifier.** A requirement cannot discount or surcharge
  the product it is attached to.
- **Not a fees engine.** Every contributed line is a real product with a real
  version — visible in orders, reports and refunds like any other. The product
  stays the platform's unit of sale.
- **Not buyer-priceable.** The contributed line's form data is constructed by
  the requirement, never taken from the POST.

Editing a cart item replaces its companion lines rather than leaving them:
`product_logic` recomputes them from the answers being replaced, removes those
exact lines, and adds the new ones — otherwise the cart would go on charging
for the buyer's previous answer. That makes determinism part of the contract:
the same form data must always produce the same lines.

A product goes into the cart with all its lines or not at all: when the product,
a companion line or the donation is refused, the cart is left as it was
(`ShoppingCart::all_or_nothing()`).

The cart's own Edit and Remove still reach a companion line directly, so a
buyer can delete or reprice one after it is added. Requirements whose line
authorizes something expensive must therefore verify the ORDER, not the
answers — the managed-domain pipeline refuses to register a name unless the
order holds a paid domain-year line worth the quote.

Why a line rather than a fold-in: a line carries its own product version and
therefore its own recurrence. A one-time fee folded into a parent line that
happens to be a subscription would be billed every cycle; as a separate
non-recurring line, "one charge, once" is structurally true and the receipt
shows exactly what each part cost.

The optional-donation piggyback is wired directly in `product_logic` rather
than through the hook: a buyer entering an amount in a `UserPriceRequirement`
field ("User Chooses Price" on the product edit page) gets the site's donation
product as a second line. The product is named by
`store_optional_donation_product_id` (the "Optional donation product" dropdown
on the settings page), never by a hardcoded ID; blank turns the feature off,
and an entered amount is then logged and skipped rather than charged.

### What pricing never does

Ownership refuses a sale; it does not zero-price or discount (see below).
Nothing derives a price from a value the buyer posted directly — a
`user_price` a buyer types is the price *by design*, and every other number
is derived server-side.

## Own-once products (ownership)

Some products can only sensibly be owned once: a course, a lifetime unlock, a
software license, an all-access bundle. Give such a product an **ownership
tag** and the store guarantees one purchase per buyer per tag — the buy button
reads "You already own this", and checkout refuses to charge for it again.

An operator who never tags a product never meets the feature.

### Tagging a product

The **Ownership** dropdown on the admin product edit page offers six
meanings, and writes the single `pro_ownership_tag` column:

| Choice | Stored tag |
| --- | --- |
| No limit — can be purchased repeatedly | empty |
| Own once | `product-{id}`, derived |
| Own once, shared with other products… | the tag the operator names |
| Bundle — owning this grants every own-once product | `*` |
| Each purchase is one more | `each-product-{id}`, derived |
| Each purchase is one more, and its owner owns every own-once product | `each-all-product-{id}`, derived |

Products sharing a tag count as the same thing, which is how a second product
joins an existing group: pick its tag from the list of tags already in use.
`*` is the all-access tag — a buyer holding it owns every tag in the store.

**Each purchase is one more** is for a thing bought per use, such as a business
licence that covers one site. Every paid purchase records its own ownership
row (so a key-minting script stamps one key per purchase), and none of the
three guards below refuses a buyer who already holds one. The bundle tag does
not cover it, and a manual grant of it may be repeated.
`Ownership::is_each_tag()` answers whether a tag is one of these.

**Each purchase is one more, and its owner owns every own-once product** is the
same thing with the bundle's reach: a per-site licence that includes
everything. Each purchase records its own row and none is refused, and a buyer
holding one live row owns every own-once tag in the store, on their account.
The cart will not hold it beside a product it covers for the same recipient;
two of it together are two licences. `Ownership::covers_all()` answers whether
a tag has that reach (`*` or `each-all-product-{id}`).

Ownership applies to **one-time purchases only**, enforced from both
directions: saving a tag on a product with a subscription version fails
validation, and adding a subscription version to a tagged product fails the
same way (on the product edit page and the version edit page alike). The
payment-time recorder additionally skips a subscription order item and logs
it, as a backstop.

### The ownership rule

User U owns tag T when a row exists in `own_ownerships` with
`own_usr_user_id = U`, `own_tag` T or a tag that covers all (`*`,
`each-all-product-{id}`), no revoke time and no delete time. `Ownership::user_owns($user_id, $tag)` is the single authority; every
guard calls it.

The store writes the row itself when a tagged order item is paid, in
`cart_charge_logic`'s post-payment work and before any purchase script, so
fulfillment finds it already there. The owner recorded is the user fulfillment
is for — the recipient on a buy-for-someone-else line, the buyer otherwise.
Recording is idempotent per order item, so a webhook replay is safe.

### The three guard points

- **Product page** — an owner sees a "You already own this" notice with a link
  to their purchases, in place of the buy controls. Anonymous viewers see the
  normal buy button; identity is unknown.
- **Add to cart** — `ShoppingCart::add_item()` checks the account the line is
  *for* (the recipient on a line carrying an email, the signed-in buyer
  otherwise — the same account the recorder credits, so an owner can still buy
  a gift). It refuses a line whose recipient already owns the tag, a second
  copy for the same recipient (own-once caps a line at quantity 1; two
  recipients make two lines), and a bundle sharing a cart with a product it
  covers for the same recipient. Unknown identity passes.
- **Charge time** — the authoritative guard, in the pre-charge region of
  `cart_charge_logic`, beside the fulfillment-availability pass. It checks the
  user each line would be credited to and returns a checkout error naming the
  product. No payment call happens, so a replayed URL or a guest resolving to an
  existing account mid-checkout is still caught before money moves.

Ownership never touches pricing. It refuses a sale; it does not zero-price,
discount, or interact with coupons.

The buyer's profile lists what they own under "What you own", labeled with the
product name(s) carrying each tag — the raw tag shows only when no live
product carries it, and `*` reads "All products".

### The Ownership admin page

**Products → Ownership** lists who owns what: owner, tag, originating order
(blank for hand-granted rows), created date, and active/revoked status,
filterable by tag, owner, and status. A row's detail view adds the license key
if one was issued and lists the products the tag covers.

**Revoking** an ownership re-opens purchase for that buyer, since the guards
exclude revoked rows. A full refund of the line revokes on its own; the
Ownership page revokes by hand (a chargeback) and restores one revoked by a
goodwill refund. **Granting** by hand mints a row with no order attached, for comps and
support; a grant to someone who already owns the tag is refused, so revocation
always means what it says — one live row per person per tag. There is no
reissue: a key string is written once.

### Optional: selling license keys

`mint_license_key_product_script` (in `plugins/store/hooks/product_purchase.php`)
is one optional fulfillment script among the purchase scripts. It stamps a
`JNRY-XXXX-XXXX-XXXX-XXXX` string onto the ownership the store recorded and
emails it to the owner; a re-run keeps the key already issued. Core never reads
`own_license_key` — it is the operator's artifact for proving an ownership to a
machine elsewhere. A product with no ownership tag has no ownership row, so the
script mints nothing.

Keys identify a purchase and nothing more: there is no activation step, no
install registry, and no runtime check. The one-production-instance scope lives
in the commercial license terms stated at checkout and in the key email.

## Related Docs

- [Product Requirements](product_requirements.md) — collecting data from buyers at checkout
- [Product Purchase Hooks](product_purchase_hooks.md) — post-purchase hook convention
- [Subscription Tiers](../../../docs/subscription_tiers.md) — the core/billing split
