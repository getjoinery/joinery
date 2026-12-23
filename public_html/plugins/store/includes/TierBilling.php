<?php
/**
 * TierBilling — the billing-facing half of subscription tiers.
 *
 * SubscriptionTier (core) owns tier gating: who is in which tier, feature
 * resolution, and the group membership that enforces access. TierBilling owns
 * the money side: granting a tier when its product is purchased, revoking it
 * when a subscription lapses, and the tier offers core's plans page shows. It reaches into the
 * core tier primitives (GetUserTier, addUser, removeUserFromAllTiers) only
 * through those public methods — the only place grant/revoke crosses the
 * gating/billing boundary.
 *
 * Store-owned. Callers (cart_charge_logic, change_tier_logic, the
 * Stripe/PayPal/App Store/Play webhooks, and the mobile claim actions) are all
 * store-side.
 *
 * @version 1.11.0 - inRefundOf(): a refund made here tells its buyer in one email, so a tier of theirs it ends gets none
 *                of its own
 * @version 1.10.0 - a tier an admin gave by hand is kept: a plan that ends or moves leaves the member the higher of it and
 *                what they pay for; paidTier(), for core's admin page; giveBackTier(): a suspended plan runs again
 * @version 1.9.2 - settleRefund() (was handleRefund()) settles and leaves the telling to its caller, so it can run in
 *                the write that marks the line
 * @version 1.9.1 - whether a line's whole price went back is asked of the line (OrderItem::refunded_in_full())
 * @version 1.9.0 - handleRefund(): a tier bought once goes when its whole price goes back
 * @version 1.8.0 - settlePlanChange(): a plan moved to another leaves the member at the highest tier they pay for or
 *                bought once, not always at the new plan's
 * @version 1.7.0 - a tier bought once, by a one-time product, is still paid for when a plan ends
 * @version 1.6.0 - noNewBuyerWarning(): why a product that asks for the tier it gives finds no new buyer
 * @version 1.5.0 - settleTier(): when a plan ends the member keeps the highest tier their other plans pay for, and is
 *                emailed only when the tier ended or dropped; chosenPlan(): the plan and price a change is to
 * @version 1.4.1 - an offer whose product is kept for a tier the viewer lacks carries no description
 * @version 1.4.0 - sellsTiers() and tierNotice(), named with tierOffers() in plugin.json (contract tier_offers)
 * @version 1.3.0 - tierOffers(): the offers core's plans page lists (TierOfferRegistry); getUpgradeOptions() is gone; a subscriber is one change-tier acts on (cancelled at period end included)
 * @version 1.2.0 - every reading of 'the user's subscription' here is a tier subscription (grants_tier);
 *                a hosting or service subscription ending never revokes the tier (hosting_paid_launch B10)
 * @version 1.1.0
 */
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));

class TierBilling {

    /** @var int the member whose refund's own email tells what ended, while inRefundOf() runs; 0 for none */
    private static $refund_of = 0;
    /** @var array what ended or dropped for them meanwhile, each as settleTier() returns it */
    private static $refund_changes = array();

    /**
     * Grant the product's subscription tier to the buyer on purchase.
     * Returns true if a tier was granted, false otherwise.
     */
    public static function handleProductPurchase($user, $product, $order_item, $order) {
        // Check if product has a subscription tier
        if (!$product->get('pro_sbt_subscription_tier_id')) {
            return false;
        }

        try {
            $tier = new SubscriptionTier($product->get('pro_sbt_subscription_tier_id'), TRUE);

            // Add user to tier with purchase context
            $result = $tier->addUser(
                $user->key,
                'purchase',
                'order',
                $order->key,
                null  // No admin user for purchases
            );

            return true;

        } catch (Exception $e) {
            // Log error but don't break checkout
            return false;
        }
    }

    /**
     * Whether the user has at least one active tier subscription.
     */
    public static function userHasActiveSubscription($user_id) {
        require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
        $subscriptions = new MultiOrderItem(
            array('user_id' => $user_id, 'is_active_subscription' => true, 'grants_tier' => true)
        );
        $subscriptions->load();

        if ($subscriptions->count() > 0) {
            foreach ($subscriptions as $subscription) {
                if ($subscription->check_subscription_status()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The billing system the user's active tier subscription runs through:
     * 'stripe', 'paypal', 'app_store', or 'play_store' — null when the user
     * has none. A hosting or service subscription is not a tier, so it never
     * stands in the way of buying one in an app. Reads stored state only (no
     * provider API calls), so it is safe on request paths.
     */
    public static function getActiveSubscriptionSource($user_id) {
        require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
        $subscriptions = new MultiOrderItem(
            array('user_id' => $user_id, 'is_active_subscription' => true, 'grants_tier' => true),
            array('order_item_id' => 'DESC')
        );
        $subscriptions->load();

        foreach ($subscriptions as $subscription) {
            $source = $subscription->get_payment_source();
            if ($source !== 'none') {
                return $source;
            }
        }
        return null;
    }

    /**
     * Exclusivity gate: a user with an active subscription from one source
     * cannot start one from another. Returns the conflicting source name when
     * the user's active subscription is billed somewhere other than
     * $new_source, or null when the purchase may proceed.
     */
    public static function sourceConflict($user_id, $new_source) {
        $active_source = self::getActiveSubscriptionSource($user_id);
        if ($active_source !== null && $active_source !== $new_source) {
            return $active_source;
        }
        return null;
    }

    /** Whether an order line's product grants a subscription tier. */
    public static function lineGrantsTier($order_item): bool {
        if (!$order_item || !$order_item->get('odi_pro_product_id')) {
            return false;
        }
        // Asked in SQL: a product removed for good leaves its lines, and
        // loading the model for a missing row throws.
        $q = DbConnector::get_instance()->get_db_link()->prepare(
            'SELECT pro_sbt_subscription_tier_id FROM pro_products WHERE pro_product_id = ?');
        $q->execute(array((int)$order_item->get('odi_pro_product_id')));
        return (bool)$q->fetchColumn();
    }

    /**
     * Human-readable name for a payment source value.
     */
    public static function sourceLabel($source) {
        $labels = array(
            'stripe'     => 'this website',
            'paypal'     => 'PayPal',
            'app_store'  => 'the App Store',
            'play_store' => 'Google Play',
        );
        return isset($labels[$source]) ? $labels[$source] : $source;
    }

    /**
     * The product and subscription version a plan change is to: the version named,
     * which must be an active subscription version of the product. A caller that
     * names a product alone gets its only one.
     *
     * @return array{0:Product, 1:ProductVersion}
     */
    public static function chosenPlan(array $input): array {
        $version_id = (int)($input['product_version_id'] ?? 0);
        $product_id = (int)($input['product_id'] ?? 0);
        if (!$product_id && $version_id) {
            // The page's list of plans names the version alone.
            $named = ProductVersion::GetByColumn('prv_product_version_id', $version_id);
            $product_id = $named ? (int)$named->get('prv_pro_product_id') : 0;
        }
        if (!$product_id) {
            throw new Exception('Please choose a plan.');
        }
        $product = Product::GetByColumn('pro_product_id', $product_id);
        if (!$product || !$product->get('pro_is_active')) {
            throw new Exception('The selected plan could not be found. Please try again or contact support.');
        }

        $versions = array();
        foreach ($product->get_product_versions() as $version) {
            if ($version->is_subscription()) {
                $versions[(int)$version->key] = $version;
            }
        }
        if (!$versions) {
            throw new Exception('The selected plan does not have any active pricing versions. Please contact support.');
        }
        if ($version_id) {
            if (!isset($versions[$version_id])) {
                throw new Exception('That price of ' . $product->get('pro_name') . ' is not for sale. Please choose a plan again.');
            }
            return array($product, $versions[$version_id]);
        }
        if (count($versions) > 1) {
            throw new Exception($product->get('pro_name') . ' is sold at more than one price. Say which one with product_version_id.');
        }
        return array($product, reset($versions));
    }

    /**
     * A plan line has ended, or a tier bought once was refunded, and that was
     * saved: set the member's tier to the highest one they still pay for or
     * have bought (highestTierStillPaidFor()) or that an admin gave them by
     * hand (SubscriptionTier::GetGivenTier()), or to none when there is
     * neither. A line whose product grants no tier (hosting, our services)
     * changes nothing.
     *
     * Every place that marks a plan line ended calls this, itself or through
     * handleSubscriptionExpired(); a second call finds the tier settled and
     * changes nothing. The right to it is the caller's: whoever may end the
     * line, or the provider that did.
     *
     * @param string   $reason the change log's reason ('subscription_expired', 'subscription_cancelled', 'refunded')
     * @param int|null $by     the person who ended it, for the change log
     * @return array{from:?SubscriptionTier, to:?SubscriptionTier}|null null when the tier stays
     */
    public static function settleTier($user_id, $ended_line, string $reason, ?int $by = null): ?array {
        if (!$user_id || !self::lineGrantsTier($ended_line)) {
            return null;
        }
        $from = SubscriptionTier::GetUserTier($user_id);
        $to = self::higher(self::highestTierStillPaidFor((int)$user_id, (int)$ended_line->key, (string)$ended_line->get('odi_stripe_subscription_id')),
            SubscriptionTier::GetGivenTier($user_id));
        if (($from ? (int)$from->key : 0) === ($to ? (int)$to->key : 0)) {
            return null;
        }
        SystemBase::rule_checked_write(function () use ($user_id, $ended_line, $reason, $by, $from, $to) {
            if ($to) {
                $to->addUser($user_id, $reason, 'order_item', $ended_line->key, $by);
                return;
            }
            SubscriptionTier::removeUserFromAllTiers($user_id);
            ChangeTracking::logChange(
                'subscription_tier', null, $user_id, 'tier_removed',
                $from->get('sbt_tier_level'), null, $reason,
                'order_item', $ended_line->key, $by
            );
        });
        return array('from' => $from, 'to' => $to);
    }

    /**
     * A member's plan line was moved to the plan that grants $plan_tier, up or
     * down, by them or by its provider: set their tier to that one, or to a
     * higher one that something else of theirs pays for
     * (highestTierStillPaidFor()) or that an admin gave them by hand. The right
     * to it is the caller's: the member's own request, or the provider that
     * moved the plan.
     *
     * @param OrderItem $line the line that holds the new plan
     * @param string    $reference_type what the change log points at ('order', 'order_item'), with $reference_id
     * @return SubscriptionTier the tier the member holds after it
     */
    public static function settlePlanChange($user_id, $line, SubscriptionTier $plan_tier, string $reference_type, $reference_id): SubscriptionTier {
        $to = self::higher($plan_tier, self::higher(self::highestTierStillPaidFor((int)$user_id, (int)$line->key),
            SubscriptionTier::GetGivenTier($user_id)));
        $from = SubscriptionTier::GetUserTier($user_id);
        if (!$from || (int)$from->key !== (int)$to->key) {
            // 'subscription_change' is the reason that permits a move in
            // either direction; 'purchase' would refuse a lower tier.
            SystemBase::rule_checked_write(function () use ($user_id, $to, $reference_type, $reference_id) {
                $to->addUser($user_id, 'subscription_change', $reference_type, $reference_id);
            });
        }
        return $to;
    }

    /**
     * PayPal took up again a plan line it had suspended: give its member the
     * tier the line grants, unless they hold one as high. Throws when it could
     * not, so the save it belongs to is undone and tried again.
     */
    public static function giveBackTier($line): void {
        $user_id = (int)$line->get('odi_usr_user_id');
        $tier = self::lineTier($line);
        $held = $user_id ? SubscriptionTier::GetUserTier($user_id) : null;
        if (!$user_id || !$tier || ($held && $held->get('sbt_tier_level') >= $tier->get('sbt_tier_level'))) {
            return;
        }
        SystemBase::rule_checked_write(function () use ($tier, $user_id, $line) {
            $tier->addUser($user_id, 'subscription_resumed', 'order_item', $line->key);
        });
    }

    /** The highest tier a member's current plans pay for or they bought once, or null: what is theirs without a gift. */
    public static function paidTier(int $user_id): ?SubscriptionTier {
        return self::highestTierStillPaidFor($user_id, 0);
    }

    /** The tier an order line's product grants, or null. */
    public static function lineTier($line): ?SubscriptionTier {
        $product = Product::GetByColumn('pro_product_id', (int)$line->get('odi_pro_product_id'), true);
        return $product ? SubscriptionTier::GetByColumn('sbt_subscription_tier_id', (int)$product->get('pro_sbt_subscription_tier_id')) : null;
    }

    /** The higher of two tiers, the first when they are as high; null when neither is one. */
    private static function higher(?SubscriptionTier $one, ?SubscriptionTier $other): ?SubscriptionTier {
        return !$one || ($other && $other->get('sbt_tier_level') > $one->get('sbt_tier_level')) ? $other : $one;
    }

    /**
     * The highest tier the member's paid lines grant, apart from line
     * $except_line and every line of Stripe subscription $except_subscription
     * (one that ended ends all it pays for): their current plans, leaving out
     * any line a tier change replaced; and what they bought once, which has no
     * end, unless its price went back whole.
     */
    private static function highestTierStillPaidFor(int $user_id, int $except_line, string $except_subscription = ''): ?SubscriptionTier {
        $highest = null;
        $lines = new MultiOrderItem(array('user_id' => $user_id, 'odi_status' => OrderItem::STATUS_PAID, 'grants_tier' => true));
        foreach ($lines as $line) {
            if (self::boughtOnceAndRefunded($line)) {
                continue;
            }
            $subscription = (string)$line->get('odi_stripe_subscription_id');
            if ((int)$line->key === $except_line || $line->subscription_has_ended()
                || ($subscription !== '' && $subscription === $except_subscription)) {
                continue;
            }
            if ($subscription !== '') {
                $paid_for = array_map(function ($l) { return (int)$l->key; }, StripeHelper::subscription_current_lines($subscription));
                if (!in_array((int)$line->key, $paid_for, true)) {
                    continue;
                }
            }
            $highest = self::higher($highest, self::lineTier($line));
        }
        return $highest;
    }

    /** Whether $line is a one-time purchase whose whole price has gone back. */
    private static function boughtOnceAndRefunded($line): bool {
        return !$line->get('odi_is_subscription') && $line->refunded_in_full();
    }

    /**
     * A refund was recorded that may cover $line: when it is a one-time
     * purchase whose whole price has gone back, the tier it gave goes too
     * (settleTier()). A member whose tier is another one than the line's
     * product gives keeps it: this purchase did not give it. A subscription's
     * tier follows the subscription, not its refunds. The caller tells the
     * member (tellTierEnded()) once what it wrote is committed.
     *
     * @param int|null $by the person who made the refund, for the change log
     * @return array{from:?SubscriptionTier, to:?SubscriptionTier}|null null when the tier stays
     */
    public static function settleRefund($line, ?int $by = null): ?array {
        if (!self::lineGrantsTier($line) || !self::boughtOnceAndRefunded($line)) {
            return null;
        }
        $user_id = (int)$line->get('odi_usr_user_id');
        $holds = $user_id ? SubscriptionTier::GetUserTier($user_id) : null;
        $product = new Product((int)$line->get('odi_pro_product_id'), TRUE);
        return $holds && (int)$holds->key === (int)$product->get('pro_sbt_subscription_tier_id')
            ? self::settleTier($user_id, $line, 'refunded', $by) : null;
    }

    /**
     * A member's tier subscription expired or was cancelled by its provider:
     * settle their tier (settleTier()) and tell them when it ended or dropped.
     * Called from the Stripe, PayPal and app store paths with the line that
     * ended, already saved. A cancel made on this site tells its member
     * itself, so it calls settleTier().
     */
    public static function handleSubscriptionExpired($user_id, $order_item) {
        self::tellTierEnded($user_id, self::settleTier($user_id, $order_item, 'subscription_expired'));
    }

    /**
     * Run $fn, a refund made here that tells member $user_id of it in one
     * email: a tier of theirs that ends or drops meanwhile, by the refund or
     * by the cancel that goes with it, gets no email of its own. Anybody else
     * whose tier ends is told as ever.
     *
     * @return array{0: mixed, 1: array} what $fn answered, and each such change as settleTier() returns it
     */
    public static function inRefundOf(int $user_id, callable $fn): array {
        self::$refund_of = $user_id;
        self::$refund_changes = array();
        try {
            $answer = $fn();
            return array($answer, self::$refund_changes);
        } finally {
            self::$refund_of = 0;
            self::$refund_changes = array();
        }
    }

    /**
     * Tell the member and the operator what settleTier() did, when the tier
     * ended or dropped. Never throws. Apart from settleTier() so a webhook can
     * settle in the transaction that saves the ended lines, and tell after it.
     */
    public static function tellTierEnded($user_id, ?array $change): void {
        if ($change === null || !$change['from']
            || ($change['to'] && $change['to']->get('sbt_tier_level') >= $change['from']->get('sbt_tier_level'))) {
            return;
        }
        $was = $change['from'];
        $now = $change['to'];
        $refund_tells = self::$refund_of > 0 && (int)$user_id === self::$refund_of;
        if ($refund_tells) {
            self::$refund_changes[] = $change;
        }

        try {
            $user = new User($user_id, TRUE);
            if ($refund_tells) {
                // One email for one refund (RefundEmail).
            } elseif ($user->key && $now) {
                EmailSender::sendTemplate('subscription_downgraded', $user->get('usr_email'), [
                    'recipient' => $user->export_as_array(),
                    'tier_name' => $now->get('sbt_display_name'),
                    'previous_tier_name' => $was->get('sbt_display_name'),
                    'effective_date' => 'Immediately',
                ]);
            } elseif ($user->key) {
                EmailSender::sendTemplate('subscription_expired', $user->get('usr_email'), [
                    'recipient' => $user->export_as_array(),
                    'tier_name' => $was->get('sbt_display_name'),
                ]);
            }
        } catch (Throwable $e) {
            error_log('Subscription expiration email failed: ' . $e->getMessage());
        }

        // In-app notification: subscription expired
        try {
            Notification::create_notification(
                $user_id,
                'subscription',
                'Your ' . $was->get('sbt_name') . ' subscription has expired',
                $now ? 'Your plan is ' . $now->get('sbt_name') . '.' : 'Your subscription tier access has been removed.',
                '/pricing',
                null
            );
        } catch (Throwable $e) { /* notification system not available */ }

        // Admin alert: a subscription lapsed.
        SignalBus::dispatch('subscription.expired', array(
            'user_id'   => $user_id,
            'tier_id'   => $was->key,
            'tier_name' => $was->get('sbt_name'),
        ));
    }

    /**
     * Whether the store sells tiers right now: products and subscriptions are
     * both on. Core's plans page is a page only while it does.
     */
    public static function sellsTiers(): bool {
        $settings = Globalvars::get_instance();
        return (bool)$settings->get_setting('products_active') && (bool)$settings->get_setting('subscriptions_active');
    }

    /** The notice above the plans (HTML): a coupon waiting to be used, or null. */
    public static function tierNotice() {
        return ShoppingCart::pending_coupon_flash();
    }

    /**
     * The offers for one tier on core's plans page (TierOfferRegistry): each
     * active product granting the tier, at its highest-priority public
     * version for the period. A visitor, or a member with no tier
     * subscription, buys; a subscriber (one cancelled at period end
     * included, still entitled) sees their tier as current and switches to
     * any other on the change-tier page.
     *
     * @param string   $period  'month' or 'year'
     * @param int|null $user_id the viewer, or null for a visitor
     */
    public static function tierOffers(SubscriptionTier $tier, string $period, ?int $user_id): array {
        static $subscribed = array();
        $current_tier_id = null;
        if ($user_id) {
            if (!array_key_exists($user_id, $subscribed)) {
                $subscribed[$user_id] = self::holdsCurrentTierSubscription($user_id);
            }
            if ($subscribed[$user_id]) {
                $current = SubscriptionTier::GetUserTier($user_id);
                $current_tier_id = $current ? (int)$current->key : 0;
            }
        }

        $offers = array();
        $products = new MultiProduct(array(
            'pro_sbt_subscription_tier_id' => $tier->key,
            'is_active' => true,
            'deleted' => false,
        ));
        foreach ($products as $product) {
            $versions = new MultiProductVersion(array(
                'product_id' => $product->key,
                'prv_display_priority' => '> 0',
                'is_active' => true,
            ), array('prv_display_priority' => 'DESC'));
            $version = null;
            foreach ($versions as $candidate) {
                if ($candidate->get('prv_price_type') == $period) {
                    $version = $candidate;
                    break;
                }
            }
            if (!$version) {
                continue;
            }
            if ($current_tier_id === null) {
                $action = 'buy';
                $url = $product->get_url() . '?product_version_id=' . $version->key;
            } else {
                $action = ((int)$tier->key === $current_tier_id) ? 'current' : 'switch';
                $url = StoreAddress::get('account', 'change_tier', array('period' => $period));
            }
            $offers[] = array(
                'name'          => (string)$product->get('pro_name'),
                'summary'       => (string)$product->get('pro_short_description'),
                'description'   => PublicRows::heldBack($product, SessionControl::get_instance())['tier_locked'] ? '' : (string)$product->get('pro_description'),
                'price'         => (string)$product->get_readable_price($version->key),
                'period_suffix' => (string)$version->price_period_suffix(),
                'url'           => $url,
                'action'        => $action,
            );
        }
        return $offers;
    }

    /**
     * Why a product that asks its buyers for a tier finds no new buyer, or null
     * when it does. A warning, not a refusal: a shop may give that tier by hand.
     *
     * The page of a product with a Minimum Tier Required sells only to people
     * who have that tier. When the product itself gives that tier, or a higher
     * one, someone new can get there only through another product on sale. So
     * this works out how high a person with no tier can buy their way without
     * this product. An upgrade sold to the holders of a lower tier passes, as
     * long as the lower tier is on sale.
     */
    public static function noNewBuyerWarning(Product $product): ?string {
        $needs = (int)$product->get('pro_tier_min_level');
        $tier_id = (int)$product->get('pro_sbt_subscription_tier_id');
        $gives = $tier_id ? (int)(new SubscriptionTier($tier_id, TRUE))->get('sbt_tier_level') : 0;
        if ($needs <= 0 || $gives < $needs) {
            return null;
        }

        $name = 'level ' . $needs;
        $others = array();
        foreach (MultiSubscriptionTier::GetAllActive() as $tier) {
            $level = (int)$tier->get('sbt_tier_level');
            if ($level === $needs) {
                $name = '"' . $tier->get('sbt_display_name') . '"';
            }
            foreach (new MultiProduct(array('pro_sbt_subscription_tier_id' => $tier->key, 'is_active' => true, 'deleted' => false)) as $other) {
                if ((int)$other->key !== (int)$product->key) {
                    $others[] = array('needs' => (int)$other->get('pro_tier_min_level'), 'gives' => $level);
                }
            }
        }

        // Each tier bought may open the next product.
        $reached = 0;
        do {
            $before = $reached;
            foreach ($others as $other) {
                if ($other['needs'] <= $reached) {
                    $reached = max($reached, $other['gives']);
                }
            }
        } while ($reached > $before);
        if ($reached >= $needs) {
            return null;
        }

        return 'Minimum Tier Required asks buyers to have the ' . $name . ' tier already, and no other product on sale gives it '
            . 'to someone without it. Only people you gave the tier by hand can buy this. To sell it to everyone, set Minimum Tier '
            . 'Required to "No tier required".';
    }

    /**
     * Whether the member holds a tier subscription the change-tier page acts
     * on: the lines it reads (paid, a cancel at period end still counting,
     * its product granting a tier). Read only: no billing provider is asked
     * here, so a line past its period end still counts, and change-tier
     * settles it when the member gets there.
     */
    private static function holdsCurrentTierSubscription(int $user_id): bool {
        $lines = new MultiOrderItem(
            array('user_id' => $user_id, 'is_current_subscription' => true, 'grants_tier' => true)
        );
        return $lines->count() > 0;
    }
}
