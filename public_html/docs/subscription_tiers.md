# Subscription Tier System Documentation

## Overview

The subscription tier system manages user subscriptions with feature-based access control. Users get assigned to tiers by purchasing products, and each tier grants access to specific features and limits.

Tiers are sold through any of four billing sources — Stripe, PayPal, the
Apple App Store, or Google Play (the mobile apps' in-app purchases). Each
subscription order item stores its source in `odi_payment_source`, and a
user has at most one active source at a time (see
[Mobile Billing](mobile_billing.md) for the source model and exclusivity
rules). All four drive the same grant path:
`TierBilling::handleProductPurchase()` → `SubscriptionTier::addUser()` on
purchase/renewal, and `TierBilling::settleTier()` on expiry, cancellation,
or refund: the member keeps the highest tier their other current plans pay
for, or that they bought once and were not refunded in full, and is in none
when neither is left. The provider paths go through
`TierBilling::handleSubscriptionExpired()`, which also tells the member when
the tier ended or dropped. A plan moved to another, by the member or by its
provider, asks the same question (`TierBilling::settlePlanChange()`): the member
gets the new plan's tier, or keeps a higher one that something else they bought
grants. A tier an admin gave by hand counts beside what the member pays for: a
plan they pay for that ends or moves never takes it, and when it is the highest
one left they fall back to it. A tier bought once goes when
its whole price is refunded, here or at the payment provider, or lost to a
chargeback (`TierBilling::settleRefund()`), unless the member's tier is one that purchase
did not give.

## How It Works

### 1. Creating Subscription Tiers (Admin)

**Navigate:** Products → Subscription Tiers → Create New Tier

**Configure the tier:**
- **Tier Name**: Internal identifier (e.g., "basic", "premium", "pro")
- **Display Name**: What users see (e.g., "Basic Plan", "Premium Member")
- **Tier Level**: Numeric hierarchy - higher numbers = better tiers (e.g., 10, 20, 30)
- **Description**: Rich text shown to users describing the tier
- **Features**: Configure limits and access for this tier (see below)
- **Active**: Toggle to enable/disable the tier

**Example Tier Setup:**
```
Tier Name: premium
Display Name: Premium Plan
Tier Level: 20
Description: Full access with up to 10 devices
Features:
  - Maximum Devices: 10
  - Custom Rules: Enabled
  - Advanced Filters: Enabled
```

### 2. Configuring Tier Features

Features are automatically discovered from JSON definition files:

**Plugin Features:** Each plugin defines its features in `/plugins/{plugin}/tier_features.json`

Example: `/plugins/controld/tier_features.json`
```json
{
  "max_devices": {
    "type": "integer",
    "label": "Maximum Devices",
    "description": "Maximum number of devices allowed for this tier",
    "default": 1,
    "min": 0,
    "max": 999
  }
}
```

When you edit a tier, the admin UI automatically shows all available features from all plugins. Simply set the values for each tier.

**Note:** Plugin features are automatically prefixed with the plugin name (e.g., `max_devices` becomes `controld_max_devices`).

The mailbox plugin's `mailbox_fleet_slot` (boolean) and
`mailbox_fleet_max_domains` (integer) gate the hosted relay fleet
(`plugins/mailbox/docs/overview.md` § Hosted relay fleet): the fleet service
validates `mailbox_fleet_slot` against the enrolling customer's tier at
enrollment and on a periodic re-check, with a grace window before a lapsed
slot is suspended.

**Core Features:** Core (non-plugin) features live in `/includes/core_tier_features.json`
and are not prefixed. The member Drive defines four:

| Key | Type | Meaning |
|-----|------|---------|
| `drive_storage_bytes` | integer | Storage per member, counting every file they own. `0` means no limit. |
| `drive_max_file_bytes` | integer | Largest single file a member may upload. `0` means no limit. |
| `drive_share_links` | boolean | Whether the member may mint public share links. |
| `drive_versioning_depth` | integer | Prior versions kept per file, default `50`. `0` keeps only the current version. |
| `drive_large_file_versioning_depth` | integer | Prior versions kept of a file larger than the site's `drive_large_file_bytes` setting (100 MiB), default `5`. The smaller of this and `drive_versioning_depth` applies. |

Read at runtime with `SubscriptionTier::getUserFeature($user_id, $key, $default)`,
which returns the default for a tierless member. A tierless member — the owner
of a self-hosted site — therefore stores without limit, mints no share links,
and keeps the declared default number of versions (50, or 5 for a large file).

### 3. Linking Tiers to Products

**Navigate:** Products → Edit Product

**Assign the tier:**
1. Select a subscription tier from the dropdown
2. Save the product

**What happens:** When a user purchases this product, they're automatically assigned to the selected tier.

### 4. User Assignment

**Automatic Assignment (Purchase):**
- User purchases a product with an assigned tier
- User is removed from their current tier (if any)
- User is assigned to the new tier
- If the new tier is lower level than current, assignment is skipped (upgrade-only)

**Manual Assignment (Admin):**
- Open the user's admin page and press [change] beside Current Tier
- The tier chosen is given by hand (`SubscriptionTier::giveByHand()`), and the user's page says so. It is remembered on their membership (`SubscriptionTier::GetGivenTier()`), so they keep it when a plan they pay for ends, and fall back to it when a higher one does
- To take it away, choose the plan they bought (marked in the list) or, with none, *Free (No tier)*
- Useful for promotions, migrations, or support cases

### 5. Viewing Tier Members

**Navigate:** Products → Subscription Tiers → View Members

**See:**
- All users in the tier
- When they were assigned
- How they got the tier (purchase, manual, etc.)
- Current subscription status

### 6. Admin Settings

Five settings control subscription management behaviors (Products → Settings):

1. **subscription_downgrades_enabled** - Allow users to downgrade to lower tiers
2. **subscription_downgrade_timing** - When downgrades take effect (`immediate` or `end_of_period`)
3. **subscription_cancellation_enabled** - Allow users to cancel subscriptions
4. **subscription_cancellation_timing** - When cancellations take effect (`immediate` or `end_of_period`)
5. **subscription_reactivation_enabled** - Allow users to reactivate cancelled subscriptions

## User Experience

Users manage their subscriptions from a dedicated subscription management page:

The page, the app stores' one-source rule and a lapse act only on a **tier
subscription**: an order line whose product grants a tier
(`pro_sbt_subscription_tier_id`, the `grants_tier` collection option). A buyer
can hold other subscriptions beside it (hosting, our services); those are never
re-priced or cancelled here, never block a tier bought in an app, and never
revoke the tier when they end. Whether a line is a tier line is read from its
product at the time: clearing the tier on a product means its subscribers keep
their tier when their subscription lapses, so move them off the tier first.

**View Current Tier:**
- See their current subscription tier and features
- View billing information and renewal date
- When the tier they have is not the one their subscription is for (they were given a higher one, or bought it another way), the page names both

**Upgrade:**
- Always available
- See higher tiers and their features
- Purchase immediately with prorated billing
- Takes back a cancellation that waits for the end of the period, in the same Stripe request as the new price; the plan's card says so before the button is pressed. A downgrade that takes effect at once does the same

**Downgrade:**
- Only if `subscription_downgrades_enabled = true`
- Takes effect based on `subscription_downgrade_timing` setting

**Cancel:**
- Only if `subscription_cancellation_enabled = true`
- Takes effect based on `subscription_cancellation_timing` setting
- Refunds nothing by itself; an admin refunds a line from its order page

**Reactivate:**
- Only if `subscription_reactivation_enabled = true`
- Available for cancelled subscriptions before they expire

### Native App Read Access

The iOS member app's Subscriptions screen
(`ios/joinery-kit/Sources/JoineryMemberKit/SubscriptionsScreen.swift`) reads
the same subscription data through `POST /api/v1/action/subscription_summary`
(session key). The payload returns active and cancelled subscriptions
(order-item id, product/tier name, price, period, status, renewal-or-end
date, `can_cancel`), the current tier from the user record, and a
`payment_source` marker (`stripe` / `paypal` / `app_store` / `play_store` /
`none`) so the client knows which management affordances to show.

The screen is read-only plus Cancel, which calls the existing
`orders_recurring_action` — the same action the web page's Cancel button
posts to. The action accepts only a POST (the web button also carries a CSRF
token), and cancels with the provider that bills the subscription: Stripe as
asked, PayPal at once (PayPal's cancel takes no timing). `can_cancel` and the
web page's button follow `OrderItem::subscription_cancel_blocker()`. Upgrade, downgrade, reactivate, and billing management are routed by
source: web-billed subscriptions open the existing web pages in the app's
authenticated webview ("Change Plan" / "Manage Billing"), while store-billed
subscriptions (`app_store` / `play_store`) deep-link to the store's own
subscription management and report `can_cancel: false`. Selling inside the
apps is the billing kits' job — see [Mobile Billing](mobile_billing.md).

---

## Developer Reference

### Key Files

**Models:**
- `/data/subscription_tiers_class.php` - `SubscriptionTier` and `MultiSubscriptionTier`

**Admin Pages:**
- `/adm/admin_subscription_tiers.php` - List tiers (under Users in the admin menu)
- `/adm/admin_subscription_tier_edit.php` - Create/edit tier
- `/adm/admin_subscription_tier_members.php` - View members

**Billing (store plugin):**
- `plugins/store/includes/TierBilling.php` - Purchase-driven tier grants, the plans page's offers (`tierOffers()`), renewal/expiry
- `plugins/store/views/profile/change-tier.php` + `plugins/store/logic/change_tier_logic.php` - Self-serve plan change, at the store's account area (`/profile/billing/change-tier`)

**Plans page (core):**
- `views/pricing.php` + `logic/pricing_logic.php` - `/pricing`, every active tier with what is on offer for it
- `includes/TierOfferRegistry.php` - where the plugin that sells tiers supplies those offers

**Feature Definitions:**
- `/includes/core_tier_features.json` - Core features
- `/plugins/{plugin}/tier_features.json` - Plugin features

### Core/Billing Split (the TierBilling seam)

Tiers themselves are **core**: the model, tier levels, group membership (`grp_category = 'subscription_tier'`), feature flags, and content gating all work with no store present. What *sells* tiers is the **store plugin**: purchase-driven tier assignment, upgrades, renewals, and expiry live behind `TierBilling` in `plugins/store/includes/`.

### The plans page and the offers registry

`/pricing` is core's page. It lists every active tier, and for each one asks the offers provider what is on offer. Core never names the plugin that sells tiers: the store declares the provider in its `plugin.json`, and it is the provider only while `products_active` and `subscriptions_active` are on (its `live` method).

```json
"contracts": {
  "tier_offers": [
    { "class": "TierBilling", "offers": "tierOffers", "notice": "tierNotice", "live": "sellsTiers", "paid": "paidTier" }
  ]
}
```

Each names a public static method of the class: `offers(SubscriptionTier $tier, string $period, ?int $user_id): array`, the optional `notice(): ?string` (HTML above the plans), the optional `live(): bool` and the optional `paid(int $user_id): ?SubscriptionTier` (the highest tier the member pays for or bought, which `SubscriptionTier::giveByHand()` asks through `TierOfferRegistry::paidTier()`).

Each offer is an array: `name`, `summary` (HTML), `description` (HTML), `price` (formatted, no period), `period_suffix` (e.g. `/month`), `url` and `action`. `$period` is `month` or `year` (the page's `?page=year`). The `action` depends on who is looking: a visitor, or a member with no tier subscription, gets `buy`, with `url` naming the chosen price (the product page with `?product_version_id=`). A subscriber (a paid tier subscription, one cancelled at period end included) gets `current` for their own tier and `switch` for the others, whose `url` is the store's change-tier page with `?period=`; the member chooses the new tier there.

The page answers only while the core `pricing_page` setting is on and a provider is live; otherwise it is 404. `TierOfferRegistry::plansUrl()` returns `/pricing` while the page is shown and null otherwise, for any code that wants to link it. `TierOfferRegistry::plans($period, $user_id)` returns every active tier's offers, each with `tier` and `tier_name` added, whether or not the page is shown: for another page that lists plans (scrolldaddy's home page does). A theme replaces the page with its own `views/pricing.php`, reading the same page variables (`period`, `plans`, `notice`).

### Where the upgrade prompt links

The gate prompt's "upgrade" link is, in order:

1. the core `tier_upgrade_url` setting, when set (point it at any external or custom purchase flow);
2. otherwise the plans page, while it is shown;
3. otherwise a contact-us message.

Core code never names the store; everything core needs from billing flows through the registry, that setting and the gate prompt component.

### Database Structure

**Main table:** `sbt_subscription_tiers`
- Links to groups system via `sbt_grp_group_id`
- Features stored as JSONB in `sbt_features`
- Integrates with products via `pro_sbt_subscription_tier_id`

### Common Code Patterns

**Check user's feature value:**
```php
// Get max devices for user (default to 1 if no tier)
$max_devices = SubscriptionTier::getUserFeature($user_id, 'controld_max_devices', 1);

// Check boolean feature
$has_premium = SubscriptionTier::getUserFeature($user_id, 'controld_advanced_filters', false);

// Use in logic
if ($device_count >= $max_devices) {
    return "You've reached your device limit. Upgrade to add more.";
}
```

**Check minimum tier level:**
```php
// Require tier level 20 or higher
if (!SubscriptionTier::UserHasMinimumTier($user_id, 20)) {
    header('Location: /upgrade-required');
    exit;
}

// Or use helper that redirects automatically:
SubscriptionTier::requireMinimumTier($user_id, 20, '/change-subscription');
```

**Get user's tier:**
```php
$tier = SubscriptionTier::GetUserTier($user_id);

if ($tier) {
    echo "Your plan: " . $tier->get('sbt_display_name');
    echo "Tier level: " . $tier->get('sbt_tier_level');
}
```

**Get what is on offer for a tier:**
```php
foreach (TierOfferRegistry::plans('month', $user_id) as $plan) {
    // $plan['tier_name'], $plan['name'], $plan['price'], $plan['url'], $plan['action'] ...
}
```

### Creating Plugin Features

Create `/plugins/{yourplugin}/tier_features.json`:

```json
{
  "your_feature_name": {
    "type": "integer",
    "label": "Feature Display Name",
    "description": "Help text for admins",
    "default": 1,
    "min": 0,
    "max": 100
  },
  "another_feature": {
    "type": "boolean",
    "label": "Enable Premium Feature",
    "description": "Allow access to premium features",
    "default": false
  }
}
```

**Feature types:**
- `integer` - Numeric limits (shows number input with optional min/max)
- `boolean` - True/false flags (shows checkbox)
- `string` - Text values (shows text input)

Features are automatically prefixed with plugin name to prevent collisions.

### Rolling Out a New Feature to Existing Tiers

Adding a tier-gated feature is **three** steps. Skipping any of them silently breaks the feature for the wrong audience.

1. **Schema** — declare the key in `tier_features.json` (or core `settings.json`-equivalent).
2. **Code** — gate the UI/logic via `$tier->getFeature('feature_key', $default)` or `SubscriptionTier::getUserFeature(...)`.
3. **Per-tier values** — explicitly set the flag on every existing tier row in `sbt_subscription_tiers.sbt_features` via the admin Subscription Tiers UI (`/admin/admin_subscription_tier_edit?id=N`).

The `default` in the schema is **not** a per-tier default — it's a fallback used when a tier row has no entry for the key. So if you ship a `boolean` feature with `default: false` and forget step 3, *every paying tier silently gets `false`* until an admin manually toggles it on. The feature looks broken from the user's side, but the only "bug" is missing per-tier values.

For brand-new tiers, the same rule applies — when creating a tier, set every relevant feature explicitly rather than relying on schema defaults.

### Important: MultiGroup Filter Keys

When querying for groups, use the correct option keys:

```php
// ❌ WRONG - Uses column names directly
$groups = new MultiGroup([
    'grp_name' => 'Basic Plan',
    'grp_category' => 'subscription_tier'
]);

// ✅ CORRECT - Uses MultiGroup option keys
$groups = new MultiGroup([
    'group_name' => 'Basic Plan',
    'category' => 'subscription_tier'
]);
```

**MultiGroup option keys:**
- `group_name` → `grp_name`
- `category` → `grp_category`
- `group_id` → `grp_group_id`
- `user_id` → `grp_usr_user_id`
- `deleted` → `grp_delete_time` (bool)

Always check `/data/[table]_class.php` to see which option keys each Multi class accepts.

### Automatic Integration

The system automatically:
- Creates a group for each tier in `grp_groups` with `grp_category = 'subscription_tier'`
- Assigns users to tier groups when they purchase products
- Removes users from old tiers when upgrading
- Tracks all changes in the `change_tracking` table
- Prevents downgrades via purchase (upgrade-only)

### Troubleshooting

**"Tier already exists" error when creating new tier:**
- Check you're using correct MultiGroup option keys (see above)
- Verify no existing tier has that name

**Features not showing in admin UI:**
- Check JSON file exists and has valid syntax
- Ensure file is readable by web server

**User not getting tier after purchase:**
- Verify product has `pro_sbt_subscription_tier_id` set
- Check error logs for assignment failures

**Feature returning null:**
- Always provide default value in `getUserFeature()`
- Verify feature key matches JSON definition
- Check user has a tier assigned

**Feature returning the schema default (e.g. `false`) for paying customers:**
- The per-tier value was never set on `sbt_subscription_tiers.sbt_features` for that tier — the schema `default` is filling in.
- Open `/admin/admin_subscription_tier_edit?id=N` for each affected tier and toggle the feature on. See "Rolling Out a New Feature to Existing Tiers" above.

---

## Tier Gating (Content Access Control)

Tier gating restricts access to any entity based on the viewer's subscription tier. When a user lacks the required tier, they see a prompt to subscribe or upgrade.

### How It Works

Each gatable entity has a `{prefix}_tier_min_level` field. When set to a tier level value (e.g., 10, 20, 30), only users at that tier or higher can see the full content. Admins (permission 5+) always bypass the gate.

### Making an Entity Tier-Gatable

1. Add the field to `$field_specifications`:
```php
'{prefix}_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
```

2. For early access support (optional), also add:
```php
'{prefix}_tier_public_after_hours' => array('type'=>'int4', 'is_nullable'=>true),
```

3. Call `authenticate_tier()` in the view, before `public_header()`: the body goes to the header as `entity_body_html` only when access is allowed. A theme's own copy of the view does the same.
```php
$session = SessionControl::get_instance();
$access = $entity->authenticate_tier($session);

$page->public_header(['entity_body_html' => $access['allowed'] ? $entity->get('..._body') : null]);

if ($access['allowed']) {
    // Render full content
} else {
    require_once(PathHelper::getIncludePath('includes/tier_gate_prompt.php'));
    render_tier_gate_prompt($access);
}
```

4. For entities with an `is_viewable($session)` visibility gate (files, videos), add inside that method:
```php
if ($this->get('{prefix}_tier_min_level')) {
    $tier_access = $this->authenticate_tier($session);
    if (!$tier_access['allowed']) return false;
}
```

5. Draw and save the fields on the admin edit page with `AccessFields` (`includes/AccessFields.php`):
```php
AccessFields::drawTier($formwriter, $entity, '{prefix}', 'post');   // in the form; the last argument is what the help line calls it
AccessFields::applyTier($entity, '{prefix}', $_POST);               // in the save
```
`drawTier()` draws the level and, where the model has the early access column, the delay. A stored level whose tier is switched off stays in the list, so saving the form keeps it. `applyTier()` stores an empty choice as NULL and leaves a field the form did not send as it was.

6. Name the gated columns in the model, so the REST API and AI queries hold them back as the page does:
```php
public static $tier_gated_fields = array('{prefix}_body');
```
Anything else that shows the body, such as a listing's excerpt, asks `authenticate_tier()` itself (`Post::bodyExcerpt()`).

7. Register the entity so the tier admin page's gated-content summary counts it. Core entity types register in `TierGatedContentRegistry::registerCoreDefaults()` (bottom of `includes/TierGatedContentRegistry.php`); a plugin declares its types in `plugin.json` under `contracts.tier_gated_content`:
```json
"contracts": {
    "tier_gated_content": [
        { "label": "Events", "class": "Event" }
    ]
}
```
`label` is the name the summary shows and `class` the model. The summary reads the model's own table, its `{prefix}_tier_min_level` column and its `{prefix}_delete_time` column, so the model declares both. The contract is internal: it is for Joinery's own plugins ([Plugin Developer Guide](plugin_developer_guide.md#declaring-what-a-plugin-implements)).

### Gate Prompt Component

`includes/tier_gate_prompt.php` provides two functions:

- `render_tier_gate_prompt($access, $options)` — Renders the paywall prompt. Pass `['preview_html' => $html]` in options to show a preview before the gate.
- `get_tier_gate_preview_html($body_text)` — Returns truncated preview HTML based on the `tier_gate_preview_length` setting.

### authenticate_tier() Return Value

Returns an array with:
- `allowed` (bool) — Whether access is granted
- `reason` (string|null) — `'not_logged_in'` or `'tier_too_low'`
- `required_level` (int|null) — The tier level needed
- `user_level` (int|null) — The user's current tier level
- `required_tier` (SubscriptionTier|null) — The required tier object
- `upgrade_options` (array) — Available upgrade products

### What Each Entity Keeps for the Tier

| Entity | Kept | Notes |
|---|---|---|
| Post | The body, and its excerpt in listings | The title and short description stay public |
| Page | The blocks | |
| Event | The description, and the registration links | A date of a recurring event with no record of its own is kept for the series' tier; an occurrence with its own record has its own |
| Product | The description, and buying it from its page | The name, price and short description stay public |

### Multi-Class Filtering

Use `max_visible_tier_level` in Multi class queries to filter by user's tier:
```php
$user_tier_level = 0;
$tier = SubscriptionTier::GetUserTier($session->get_user_id());
if ($tier) $user_tier_level = $tier->get('sbt_tier_level');

$posts = new MultiPost(['published' => true, 'deleted' => false, 'max_visible_tier_level' => $user_tier_level]);
```

Supported on: `MultiPost`, `MultiEvent`, `MultiProduct`.

### Interaction with Other Access Controls

Tier gating is additive. The precedence is: soft delete > published state > visibility > permission level > group membership > tier requirement. Tier is always the last check.

### Site Settings

- `tier_gate_preview_length` — Characters of body text to show before the paywall (0 = no preview)
- `tier_gate_hide_from_listings` — Hide gated content from listings for users who lack the tier (RSS feeds always hide gated items)

### Plugin Developer Usage

Plugin developers can use tier gating in plugin views by calling `authenticate_tier()` on any entity that has the `{prefix}_tier_min_level` field. The gate prompt component renders correctly in any theme context.

---

## Related Documentation

- `/specs/subscription_tiers.md` - Full specification and implementation details
- `CLAUDE.md` - System architecture and patterns